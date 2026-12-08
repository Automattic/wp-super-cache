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
				'cache_path'          => self::$cache_path,
				'file_prefix'         => 'wp-cache-',
				// The default. With it on, an edit renames cached pages instead of deleting them.
				'cache_rebuild_files' => 1,
			)
		);

		$this->set_permalink_structure( '/%postname%/' );
		create_initial_taxonomies();

		// Only someone who can publish can withdraw a published post. Without a user, WordPress blanks a pending post's slug.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		if ( ! has_action( 'transition_post_status', 'wpsc_post_transition' ) ) {
			add_action( 'transition_post_status', 'wpsc_post_transition', 10, 3 );
		}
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
	 * Write cached files for a URL in the directory the serving side would use.
	 *
	 * @param string   $url   Absolute URL of the cached page.
	 * @param string[] $files Paths relative to the page's directory.
	 * @return string The page's cache directory.
	 */
	private function cache_files( $url, array $files ) {
		$path = wpsc_normalize_uri_case( (string) wp_parse_url( $url, PHP_URL_PATH ) );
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
	 * A published post's cached page, its compressed copy, and its feed and embed pages.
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
			array( 'index-https.html', 'index-https.html.gz', 'feed/index.html', 'embed/index-https.html' )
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

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => $status,
			)
		);

		$this->assertSame( array(), $this->files_under( $dir ) );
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

	/** Trashing a post leaves none of its cached pages behind. */
	public function test_trashing_a_post_deletes_its_cached_pages() {
		list( $post_id, $dir ) = $this->cached_post();

		wp_trash_post( $post_id );

		$this->assertSame( array(), $this->files_under( $dir ) );
	}

	/** The category archive the withdrawn post was listed on is deleted, not kept as a stale copy. */
	public function test_withdrawing_a_post_deletes_its_category_archive() {
		$term_id = self::factory()->category->create( array( 'slug' => 'withdrawn-news' ) );
		$post_id = self::factory()->post->create(
			array(
				'post_status'   => 'publish',
				'post_category' => array( $term_id ),
			)
		);
		$archive = $this->cache_files( get_term_link( $term_id, 'category' ), array( 'index-https.html' ) );

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			)
		);

		$this->assertSame( array(), $this->files_under( $archive ) );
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

		wp_update_post(
			array(
				'ID'          => $parent_id,
				'post_status' => 'draft',
			)
		);

		$this->assertSame( array( 'child-page/index-https.html' ), $this->files_under( $parent ) );
	}
}
