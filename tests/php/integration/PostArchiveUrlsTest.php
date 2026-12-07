<?php
/**
 * Tests for the archive pages cleared when a post changes, in the post's
 * language.
 *
 * wpsc_delete_post_archives() builds its URLs with get_term_link() and
 * get_author_posts_url(), which multilingual plugins filter to the current
 * language. A scheduled post published by cron runs in the default language,
 * so a Spanish post cleared the English archives and left /es/ stale. Each URL
 * now goes through the wpsc_post_purge_url filter. See #1135.
 *
 * @package automattic/wp-super-cache
 */
class PostArchiveUrlsTest extends WP_UnitTestCase {

	use Wpsc_Cache_Fixture;

	/**
	 * Topmost directories created by cache_page(), removed in tear_down().
	 *
	 * @var string[]
	 */
	private $created_dirs = array();

	public static function set_up_before_class() {
		parent::set_up_before_class();
		self::establish_cache_path( 'wpsc-post-archive-urls-test' );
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
				'cache_rebuild_files' => 1,
			)
		);

		$this->set_permalink_structure( '/%postname%/' );
		// WP_Rewrite::init() drops the taxonomy permastructs; without them
		// get_term_link() returns ?cat=N.
		create_initial_taxonomies();
	}

	public function tear_down() {
		$this->restore_globals();

		// Only what this test made: under wp-env the cache path is the site's own.
		foreach ( $this->created_dirs as $dir ) {
			if ( is_dir( $dir ) ) {
				self::rmdir_recursive( $dir );
			}
		}
		$this->created_dirs = array();

		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * Write a cached index.html for a site-relative path, where the serving side
	 * would have put it.
	 *
	 * @param string $path Path below the home URL, such as '/es/author/ana/'.
	 * @return string Path of the cached file.
	 */
	private function cache_page( $path ) {
		$dir = trailingslashit( get_supercache_dir() . ltrim( $path, '/' ) );
		$top = untrailingslashit( $dir );
		while ( ! is_dir( dirname( $top ) ) ) {
			$top = dirname( $top );
		}
		if ( ! is_dir( $top ) ) {
			$this->created_dirs[] = $top;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- test fixture.
		mkdir( $dir, 0777, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents -- test fixture.
		file_put_contents( $dir . 'index.html', '<html>cached</html>' );
		return $dir . 'index.html';
	}

	/**
	 * A published post by the author 'ana' in the category 'noticias'.
	 *
	 * @return int Post ID.
	 */
	private function make_post() {
		return self::factory()->post->create(
			array(
				'post_status'   => 'publish',
				'post_author'   => self::factory()->user->create( array( 'user_nicename' => 'ana' ) ),
				'post_category' => array( self::factory()->category->create( array( 'slug' => 'noticias' ) ) ),
			)
		);
	}

	/**
	 * Put a language directory after the home URL, as WPML does with
	 * languages in directories.
	 *
	 * @param string $url  Absolute URL.
	 * @param string $lang Language code.
	 * @return string
	 */
	private static function in_language( $url, $lang ) {
		$home = trailingslashit( get_option( 'home' ) );
		return $home . $lang . '/' . substr( $url, strlen( $home ) );
	}

	/**
	 * A plugin can move each archive URL of a post, and the moved URL is the
	 * one cleared. This is what lets a multilingual plugin point the purge at
	 * the post's language.
	 */
	public function test_archive_urls_go_through_the_purge_url_filter() {
		$post_id = $this->make_post();
		add_filter(
			'wpsc_post_purge_url',
			static function ( $url, $id ) use ( $post_id ) {
				return $id === $post_id ? self::in_language( $url, 'es' ) : $url;
			},
			10,
			2
		);
		$author   = $this->cache_page( '/es/author/ana/' );
		$category = $this->cache_page( '/es/category/noticias/' );

		wpsc_delete_post_archives( $post_id );

		$this->assertFileDoesNotExist( $author, 'The author archive the filter returned was left in place.' );
		$this->assertFileDoesNotExist( $category, 'The category archive the filter returned was left in place.' );
	}

	/**
	 * With WPML, a Spanish post clears the Spanish archives even when the
	 * request runs in the default language, as WP-Cron does when it publishes
	 * a scheduled post. Reported by the WPML team on #1123.
	 */
	public function test_wpml_spanish_post_clears_the_spanish_archives() {
		$post_id = $this->make_post();
		add_filter(
			'wpml_element_language_code',
			static function ( $lang, $args ) use ( $post_id ) {
				return $post_id === $args['element_id'] ? 'es' : 'en';
			},
			10,
			2
		);
		add_filter(
			'wpml_permalink',
			static function ( $url, $lang ) {
				return 'en' === $lang ? $url : self::in_language( $url, $lang );
			},
			10,
			2
		);
		$author   = $this->cache_page( '/es/author/ana/' );
		$category = $this->cache_page( '/es/category/noticias/' );

		wpsc_delete_post_archives( $post_id );

		$this->assertFileDoesNotExist( $author, 'The Spanish author archive was left in place.' );
		$this->assertFileDoesNotExist( $category, 'The Spanish category archive was left in place.' );
	}

	/**
	 * Saving a Spanish post in the Spanish editor already builds Spanish
	 * archive URLs, and they are cleared as they are, without asking WPML to
	 * convert them again. Whether wpml_permalink leaves a URL that has its
	 * language alone is untested on real WPML, so this stand-in does not.
	 */
	public function test_wpml_leaves_urls_alone_when_the_current_language_is_the_posts() {
		$post_id = $this->make_post();
		add_filter(
			'wpml_element_language_code',
			static function ( $lang, $args ) use ( $post_id ) {
				return $post_id === $args['element_id'] ? 'es' : 'en';
			},
			10,
			2
		);
		add_filter(
			'wpml_current_language',
			static function () {
				return 'es';
			}
		);
		add_filter(
			'wpml_permalink',
			static function ( $url, $lang ) {
				return self::in_language( $url, $lang );
			},
			10,
			2
		);
		$to_spanish = static function ( $url ) {
			return self::in_language( $url, 'es' );
		};
		add_filter( 'author_link', $to_spanish );
		add_filter( 'term_link', $to_spanish );
		$author   = $this->cache_page( '/es/author/ana/' );
		$category = $this->cache_page( '/es/category/noticias/' );

		wpsc_delete_post_archives( $post_id );

		$this->assertFileDoesNotExist( $author, 'The Spanish author archive was left in place.' );
		$this->assertFileDoesNotExist( $category, 'The Spanish category archive was left in place.' );
	}
}
