<?php
/**
 * Withdrawing a post removes its cached pages.
 *
 * An edit renames a cached page to .needs-rebuild so it can be served briefly
 * while a new copy is built. Unpublishing did the same, but nothing rebuilds a
 * withdrawn post, so the old page stayed on disk under the cache directory,
 * readable by anyone who requested the file directly, until garbage collection
 * removed it. The post's feed/ and embed/ pages weren't touched at all.
 *
 * Integration tier: needs posts, permalinks, terms and a real filesystem.
 *
 * @package automattic/wp-super-cache
 */
class UnpublishPostCacheTest extends WP_UnitTestCase {

	use Wpsc_Cache_Fixture;

	/**
	 * Fixture directories created by cache_files(), removed in tear_down().
	 *
	 * @var string[]
	 */
	private $created_dirs = array();

	public static function set_up_before_class() {
		parent::set_up_before_class();
		self::establish_cache_path( 'wpsc-unpublish-post-cache-test' );
	}

	public static function tear_down_after_class() {
		self::remove_cache_path();
		parent::tear_down_after_class();
	}

	public function set_up() {
		parent::set_up();

		$this->override_globals(
			array(
				'cache_path'              => self::$cache_path,
				'file_prefix'             => 'wp-cache-',
				'blog_cache_dir'          => self::$cache_path . 'blogs-unpublish-test/',
				// The default. With it on, an edit renames cached pages instead of deleting them.
				'cache_rebuild_files'     => 1,
				'wp_cache_mutex_disabled' => 1,
			)
		);

		$this->set_permalink_structure( '/%postname%/' );
		create_initial_taxonomies();

		// Only someone who can publish can withdraw a published post. Without a user, WordPress blanks a pending post's slug.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
	}

	public function tear_down() {
		$this->restore_globals();

		foreach ( array_reverse( $this->created_dirs ) as $dir ) {
			if ( is_dir( $dir ) ) {
				self::rmdir_recursive( $dir );
			}
		}
		$this->created_dirs = array();

		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * Hook the plugin in as a live site does, so a test sees all the clearing a
	 * save does, not only wpsc_post_transition()'s. Called after the fixtures are
	 * made: the handlers skip a post they've already handled in the same request,
	 * and on a live site the save under test is a request of its own.
	 * WP_UnitTestCase removes the hooks after each test.
	 */
	private function hook_into_saves() {
		wpsc_add_post_hooks();
	}

	/**
	 * Write cached files for a URL in the directory the serving side would use.
	 *
	 * @param string   $url   Absolute URL of the cached page.
	 * @param string[] $files Paths relative to the page's directory.
	 * @return string The page's cache directory.
	 */
	private function cache_files( $url, array $files ) {
		$path = wpsc_clean_supercache_path( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$dir  = trailingslashit( untrailingslashit( get_supercache_dir() ) . $path );

		foreach ( $files as $file ) {
			$target = $dir . $file;
			if ( ! is_dir( dirname( $target ) ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- test fixture.
				mkdir( dirname( $target ), 0777, true );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents -- test fixture.
			file_put_contents( $target, '<html>cached</html>' );
		}
		$this->created_dirs[] = $dir;

		return $dir;
	}

	/**
	 * Every file left under a directory, relative to it.
	 *
	 * @param string $dir Directory to list.
	 * @return string[]
	 */
	private function files_under( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return array();
		}

		$found    = array();
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			$found[] = substr( $file->getPathname(), strlen( $dir ) );
		}
		sort( $found );

		return $found;
	}

	/**
	 * A published post's cached page, its compressed copy, the wp-cache page and
	 * meta file served to logged-in visitors and when supercache is off, and the
	 * other pages cached under it: feed, embed, AMP, a second page and a comment page.
	 *
	 * @return array{0:int,1:string} Post ID and the post's cache directory.
	 */
	private function cached_post() {
		$post_id = self::factory()->post->create(
			array(
				'post_name'   => 'withdrawn-post',
				'post_status' => 'publish',
			)
		);
		$dir     = $this->cache_files(
			get_permalink( $post_id ),
			array(
				'index-https.html',
				'index-https.html.gz',
				'wp-cache-0123abcd.php',
				'meta-wp-cache-0123abcd.php',
				'feed/index.html',
				'embed/index-https.html',
				'amp/index-https.html',
				'2/index-https.html',
				'comment-page-2/index-https.html',
			)
		);

		return array( $post_id, $dir );
	}

	/**
	 * Switching a post back to Draft, Pending or Private leaves none of its cached pages behind.
	 *
	 * @dataProvider withdrawn_statuses
	 *
	 * @param string $status The status the post is switched to.
	 */
	public function test_withdrawing_a_post_deletes_its_cached_pages( $status ) {
		list( $post_id, $dir ) = $this->cached_post();

		$this->hook_into_saves();

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => $status,
			)
		);

		$this->assertSame( array(), $this->files_under( $dir ) );
		$this->assertDirectoryDoesNotExist( $dir );
	}

	/**
	 * Statuses that take a post off the site.
	 *
	 * @return array
	 */
	public function withdrawn_statuses() {
		return array(
			'draft'   => array( 'draft' ),
			'pending' => array( 'pending' ),
			'private' => array( 'private' ),
		);
	}

	/**
	 * Cron and WP-CLI save without a user who can read a private post, and
	 * WordPress gives such a user a ?p=N link instead of the post's own URL.
	 */
	public function test_making_a_post_private_without_a_user_deletes_its_cached_pages() {
		list( $post_id, $dir ) = $this->cached_post();
		wp_set_current_user( 0 );

		$this->hook_into_saves();

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'private',
			)
		);

		$this->assertSame( array(), $this->files_under( $dir ) );
		$this->assertDirectoryDoesNotExist( $dir );
	}

	/** Trashing a post leaves none of its cached pages behind. */
	public function test_trashing_a_post_deletes_its_cached_pages() {
		list( $post_id, $dir ) = $this->cached_post();

		$this->hook_into_saves();

		wp_trash_post( $post_id );

		$this->assertSame( array(), $this->files_under( $dir ) );
		$this->assertDirectoryDoesNotExist( $dir );
	}

	/**
	 * On a site with /index.php/ permalinks the post's pages are cached in a
	 * folder without "index.php" in its name, and served to logged-out visitors from there.
	 */
	public function test_withdrawing_a_post_deletes_its_cached_pages_on_index_php_permalinks() {
		$this->set_permalink_structure( '/index.php/%postname%/' );
		list( $post_id, $dir ) = $this->cached_post();
		$this->assertStringContainsString( '/index.php/', get_permalink( $post_id ) );

		$this->hook_into_saves();

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			)
		);

		$this->assertSame( array(), $this->files_under( $dir ) );
	}

	/** The pages are cached under the old slug, so changing it in the same save must not hide them. */
	public function test_withdrawing_a_post_and_changing_its_slug_deletes_the_old_pages() {
		list( $post_id, $dir ) = $this->cached_post();

		$this->hook_into_saves();

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
				'post_name'   => 'renamed-post',
			)
		);

		$this->assertSame( array(), $this->files_under( $dir ) );
	}

	/**
	 * A post filed in a category whose archive is cached.
	 *
	 * @param string   $status The post's status.
	 * @param string[] $files  Files to cache under the archive.
	 * @return array{0:int,1:string} Post ID and the archive's cache directory.
	 */
	private function post_with_cached_archive( $status, array $files = array( 'index-https.html' ) ) {
		$term_id = self::factory()->category->create( array( 'slug' => 'news' ) );
		$post_id = self::factory()->post->create(
			array(
				'post_status'   => $status,
				'post_category' => array( $term_id ),
			)
		);
		$archive = $this->cache_files( get_term_link( $term_id, 'category' ), $files );

		return array( $post_id, $archive );
	}

	/**
	 * Logged-in visitors who could read a private post saw it on its archives,
	 * so switching it to Draft must clear their copies there, as well as the post's own pages.
	 */
	public function test_withdrawing_a_private_post_clears_its_category_archive_for_logged_in_visitors() {
		$name                      = 'wp-cache-' . md5( 'news-archive' ) . '.php';
		list( $post_id, $archive ) = $this->post_with_cached_archive( 'private', array( $name, 'meta-' . $name ) );
		$dir                       = $this->cache_files( get_permalink( $post_id ), array( 'index-https.html' ) );

		$this->hook_into_saves();

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			)
		);

		$this->assertSame( array(), $this->files_under( $dir ) );
		$this->assertSame( array(), $this->files_under( $archive ) );
	}

	/**
	 * Logged-in visitors get wp-cache files, kept in the archive's own supercache
	 * folder, and one who can read private posts sees the post on its archives,
	 * so saving a private post must clear those.
	 */
	public function test_saving_a_private_post_clears_its_category_archive_for_logged_in_visitors() {
		$name                      = 'wp-cache-' . md5( 'news-archive' ) . '.php';
		list( $post_id, $archive ) = $this->post_with_cached_archive( 'private', array( $name, 'meta-' . $name ) );

		$this->hook_into_saves();

		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => 'Edited.',
			)
		);

		$this->assertFileDoesNotExist( $archive . $name );
		$this->assertFileDoesNotExist( $archive . 'meta-' . $name );
	}

	/**
	 * The front page is cached at the site root, where feed/, numbered and
	 * other directories belong to the whole site, not to the page.
	 */
	public function test_withdrawing_the_front_page_keeps_the_site_feed() {
		$page_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $page_id );
		$root = $this->cache_files( home_url( '/' ), array( 'index-https.html', 'feed/index.html', '2024/index-https.html' ) );

		$this->hook_into_saves();

		wp_update_post(
			array(
				'ID'          => $page_id,
				'post_status' => 'draft',
			)
		);

		$this->assertSame( array( '2024/index-https.html', 'feed/index.html' ), $this->files_under( $root ) );
	}

	/**
	 * The archive is still live and gets rebuilt, so it keeps a stale copy to
	 * serve meanwhile, as on an edit, rather than going cold.
	 */
	public function test_withdrawing_a_post_keeps_a_stale_copy_of_its_category_archive() {
		list( $post_id, $archive ) = $this->post_with_cached_archive( 'publish' );

		$this->hook_into_saves();

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			)
		);

		$this->assertSame( array( 'index-https.html.needs-rebuild' ), $this->files_under( $archive ) );
	}

	/**
	 * The home page and its later pages list the post, so withdrawing it must
	 * clear them as an edit does: the home page keeps a stale copy to serve
	 * while it's rebuilt, and the later pages are deleted.
	 *
	 * @dataProvider withdrawn_statuses
	 *
	 * @param string $status The status the post is switched to.
	 */
	public function test_withdrawing_a_post_keeps_a_stale_copy_of_the_home_page( $status ) {
		list( $post_id, $dir ) = $this->cached_post();
		$root                  = $this->cache_files( home_url( '/' ), array( 'index-https.html', 'page/2/index-https.html' ) );

		$this->hook_into_saves();

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => $status,
			)
		);

		$this->assertDirectoryDoesNotExist( $dir );
		$this->assertSame( array( 'index-https.html.needs-rebuild' ), $this->files_under( $root ) );
	}

	/**
	 * Logged-in visitors who could read a private post saw it on the home
	 * page, so switching it to Draft refreshes the home page too.
	 */
	public function test_withdrawing_a_private_post_keeps_a_stale_copy_of_the_home_page() {
		$post_id = self::factory()->post->create( array( 'post_status' => 'private' ) );
		$root    = $this->cache_files( home_url( '/' ), array( 'index-https.html', 'page/2/index-https.html' ) );

		$this->hook_into_saves();

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			)
		);

		$this->assertSame( array( 'index-https.html.needs-rebuild' ), $this->files_under( $root ) );
	}

	/**
	 * Archives paginate under page/, so a numbered directory under one is
	 * other content, here a child category with a numeric slug.
	 */
	public function test_withdrawing_a_post_keeps_the_cached_pages_under_its_archive() {
		list( $post_id, $archive ) = $this->post_with_cached_archive( 'publish', array( '2024/index-https.html' ) );

		$this->hook_into_saves();

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			)
		);

		$this->assertSame( array( '2024/index-https.html' ), $this->files_under( $archive ) );
	}

	/**
	 * A multilingual plugin can put a translated front page at a language
	 * home such as /es/, where feed/ and the numbered directories belong to
	 * that language's whole site, as at the site root.
	 */
	public function test_withdrawing_a_language_home_page_keeps_that_languages_feed() {
		$page_id  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$language = home_url( '/es/' );
		add_filter(
			'page_link',
			function ( $link, $id ) use ( $page_id, $language ) {
				return $id === $page_id ? $language : $link;
			},
			10,
			2
		);
		add_filter(
			'wpsc_post_change_home_urls',
			function ( $urls ) use ( $language ) {
				$urls[] = $language;
				return $urls;
			}
		);
		$home = $this->cache_files( $language, array( 'index-https.html', 'feed/index.html', '2024/index-https.html' ) );

		$this->hook_into_saves();

		wp_update_post(
			array(
				'ID'          => $page_id,
				'post_status' => 'draft',
			)
		);

		$this->assertSame( array( '2024/index-https.html', 'feed/index.html' ), $this->files_under( $home ) );
	}

	/** A child page lives under its parent's directory and stays cached when the parent is withdrawn. */
	public function test_withdrawing_a_parent_page_keeps_its_childs_cached_page() {
		$parent_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'parent-page',
				'post_status' => 'publish',
			)
		);
		$child_id  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'child-page',
				'post_parent' => $parent_id,
				'post_status' => 'publish',
			)
		);
		$parent    = $this->cache_files( get_permalink( $parent_id ), array( 'index-https.html' ) );
		$this->cache_files( get_permalink( $child_id ), array( 'index-https.html' ) );

		$this->hook_into_saves();

		wp_update_post(
			array(
				'ID'          => $parent_id,
				'post_status' => 'draft',
			)
		);

		$this->assertSame( array( 'child-page/index-https.html' ), $this->files_under( $parent ) );
	}
}
