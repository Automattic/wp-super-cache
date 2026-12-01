<?php
/**
 * Which home pages wp_cache_post_change() clears when a post is saved.
 *
 * A post appears on the site's home page, and on the posts page when the front
 * page is static, so saving it has to clear those as well as its own page. A
 * multilingual site has one of each per language: with WPML or Polylang putting
 * languages in directories, a Spanish post is listed on /es/, not /. Those extra
 * homes come in through the wpsc_post_change_home_urls filter. Before it existed
 * only the site root was cleared and /es/ kept serving the old title until the
 * cache expired. See #1122.
 *
 * Languages passed as a parameter (/?lang=es) need no filter: a URL with a query
 * string never gets a supercache file, only a legacy wp-cache file, and those
 * are cleared for every non-post page on a post change.
 *
 * Integration tier: needs posts, options, permalinks and a real filesystem.
 *
 * @package automattic/wp-super-cache
 */
class PostChangeHomeUrlsTest extends WP_UnitTestCase {

	/** @var string Cache directory this class works in, established once. */
	private static $cache_path;

	/** @var bool Whether set_up_before_class() created self::$cache_path itself. */
	private static $created_cache_path = false;

	/**
	 * Globals this class overwrites, snapshotted per test and put back afterwards.
	 *
	 * @var array<string,mixed>
	 */
	private $saved_globals = array();

	/**
	 * Fixture files created by cache_page(), removed in tear_down().
	 *
	 * @var string[]
	 */
	private $created_files = array();

	/**
	 * Fixture directories created by cache_page(), removed in tear_down() if empty.
	 *
	 * @var string[]
	 */
	private $created_dirs = array();

	/**
	 * Work inside whatever cache directory wpsc_is_in_cache_directory() has
	 * already memoised. See DeleteUrlCacheCaseTest::set_up_before_class().
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		$statics  = ( new ReflectionFunction( 'wpsc_is_in_cache_directory' ) )->getStaticVariables();
		$memoised = isset( $statics['rp_cache_path'] ) ? $statics['rp_cache_path'] : '';

		self::$cache_path = ( is_string( $memoised ) && '' !== $memoised )
			? trailingslashit( $memoised )
			: sys_get_temp_dir() . '/wpsc-post-change-home-test/';

		if ( ! is_dir( self::$cache_path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- temp dir for a test fixture.
			mkdir( self::$cache_path, 0777, true );
			self::$created_cache_path = true;
		}
	}

	public static function tear_down_after_class() {
		if ( self::$created_cache_path && is_dir( self::$cache_path ) ) {
			self::rmdir_recursive( self::$cache_path );
		}

		parent::tear_down_after_class();
	}

	public function set_up() {
		parent::set_up();

		$overrides = array(
			'cache_path'              => self::$cache_path,
			'file_prefix'             => 'wp-cache-',
			'blog_cache_dir'          => self::$cache_path . 'blogs-post-change-home-test/',
			'cache_rebuild_files'     => 1,
			'wp_cache_mutex_disabled' => 1,
		);

		$this->saved_globals = array();
		foreach ( $overrides as $key => $value ) {
			$this->saved_globals[ $key ] = array_key_exists( $key, $GLOBALS ) ? $GLOBALS[ $key ] : null;
			$GLOBALS[ $key ]             = $value;
		}

		$this->set_permalink_structure( '/%postname%/' );
	}

	public function tear_down() {
		foreach ( $this->saved_globals as $key => $value ) {
			if ( null === $value ) {
				unset( $GLOBALS[ $key ] );
			} else {
				$GLOBALS[ $key ] = $value;
			}
		}
		$this->saved_globals = array();

		// Only what this test made: the root fixture lives in the site's real
		// supercache directory when running under wp-env.
		foreach ( $this->created_files as $file ) {
			foreach ( array( $file, $file . '.needs-rebuild' ) as $path ) {
				if ( is_file( $path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test fixture cleanup.
					unlink( $path );
				}
			}
		}
		foreach ( array_reverse( $this->created_dirs ) as $dir ) {
			if ( is_dir( $dir ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- only removed if empty.
				@rmdir( $dir );
			}
		}
		$this->created_files = array();
		$this->created_dirs  = array();

		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * Remove a directory and everything under it.
	 *
	 * @param string $dir Directory to remove.
	 */
	private static function rmdir_recursive( $dir ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- test fixture cleanup.
		foreach ( (array) glob( trailingslashit( $dir ) . '*' ) as $entry ) {
			if ( is_dir( $entry ) ) {
				self::rmdir_recursive( $entry );
			} else {
				unlink( $entry );
			}
		}
		rmdir( $dir );
		// phpcs:enable WordPress.WP.AlternativeFunctions
	}

	/**
	 * Write a cached index.html for a site-relative path, where the serving side
	 * would have put it.
	 *
	 * @param string $path Path below the home URL, such as '/es/'.
	 * @return string Path of the cached file.
	 */
	private function cache_page( $path ) {
		$dir = trailingslashit( get_supercache_dir() . ltrim( $path, '/' ) );

		$missing = array();
		$d       = untrailingslashit( $dir );
		while ( ! is_dir( $d ) ) {
			$missing[] = $d;
			$d         = dirname( $d );
		}
		if ( $missing ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- test fixture.
			mkdir( $dir, 0777, true );
			$this->created_dirs = array_merge( $this->created_dirs, array_reverse( $missing ) );
		}

		$file = $dir . 'index.html';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents -- test fixture.
		file_put_contents( $file, '<html>cached</html>' );
		$this->created_files[] = $file;

		return $file;
	}

	/**
	 * Assert a cached file was cleared, whether rebuilt or deleted.
	 *
	 * @param string $file Path returned by cache_page().
	 */
	private function assertCacheCleared( $file ) {
		$this->assertFileDoesNotExist( $file, "Cached file was left in place: {$file}" );
	}

	/**
	 * A published post that wp_cache_post_change() will still act on.
	 *
	 * Creating a post runs the purge through several hooks, and the function
	 * skips the post it processed last. A second post takes that slot.
	 */
	private function make_post() {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		self::factory()->post->create( array( 'post_status' => 'publish' ) );
		return $post_id;
	}

	/**
	 * Stand in for WPML's public filters, with English as the default language
	 * and Spanish in the /es/ directory.
	 *
	 * @param int[] $spanish      Post IDs whose language is Spanish.
	 * @param int[] $translations Spanish translation for each English post ID.
	 */
	private function fake_wpml( array $spanish, array $translations = array() ) {
		add_filter(
			'wpml_element_language_code',
			static function ( $lang, $args ) use ( $spanish ) {
				return in_array( (int) $args['element_id'], $spanish, true ) ? 'es' : 'en';
			},
			10,
			2
		);
		add_filter(
			'wpml_default_language',
			static function () {
				return 'en';
			}
		);
		add_filter(
			'wpml_permalink',
			static function ( $url, $lang ) {
				if ( 'es' !== $lang ) {
					return $url;
				}
				$home = home_url( '/' );
				return str_starts_with( $url, $home . 'es/' ) ? $url : $home . 'es/' . substr( $url, strlen( $home ) );
			},
			10,
			2
		);
		add_filter(
			'wpml_object_id',
			static function ( $id, $type, $return_original, $lang ) use ( $translations ) {
				return ( 'es' === $lang && isset( $translations[ $id ] ) ) ? $translations[ $id ] : null;
			},
			10,
			4
		);
	}

	/**
	 * The site's own home page is cleared on every post change. This is what
	 * the plugin always did; it moved onto the filter's default list.
	 */
	public function test_site_home_is_cleared_when_a_post_changes() {
		$post_id = $this->make_post();
		$home    = $this->cache_page( '/' );

		wp_cache_post_change( $post_id );

		$this->assertCacheCleared( $home );
	}

	/**
	 * The reported bug: a language home added by a multilingual plugin is
	 * cleared too, along with its paginated pages, and an unrelated page beside
	 * it is left alone.
	 */
	public function test_language_home_added_by_filter_is_cleared() {
		$post_id = $this->make_post();
		$es_home = $this->cache_page( '/es/' );
		$es_page = $this->cache_page( '/es/page/2/' );
		$other   = $this->cache_page( '/es/about/' );

		$filter = static function ( $urls ) {
			$urls[] = home_url( '/es/' );
			return $urls;
		};
		add_filter( 'wpsc_post_change_home_urls', $filter );
		wp_cache_post_change( $post_id );
		remove_filter( 'wpsc_post_change_home_urls', $filter );

		$this->assertCacheCleared( $es_home );
		$this->assertCacheCleared( $es_page );
		$this->assertFileExists( $other, 'A page that merely sits under the language home was cleared.' );
	}

	/**
	 * With a static front page the latest posts are listed on the posts page,
	 * so that is cleared as well.
	 */
	public function test_posts_page_is_cleared_when_front_page_is_static() {
		$front = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'front',
				'post_status' => 'publish',
			)
		);
		$blog  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'news',
				'post_status' => 'publish',
			)
		);
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front );
		update_option( 'page_for_posts', $blog );

		$post_id    = $this->make_post();
		$posts_page = $this->cache_page( '/news/' );

		wp_cache_post_change( $post_id );

		$this->assertCacheCleared( $posts_page );
	}

	/**
	 * A language home in parameter mode (/?lang=es) is cleared without the
	 * filter. Query-string pages are cached only as legacy wp-cache files, and
	 * the post change clears every one that is not tied to a post.
	 */
	public function test_language_home_in_parameter_mode_is_cleared() {
		$post_id = $this->make_post();

		$blog_dir = $GLOBALS['blog_cache_dir'];
		foreach ( array( $blog_dir, $blog_dir . 'meta/' ) as $dir ) {
			if ( ! is_dir( $dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- test fixture.
				mkdir( $dir, 0777, true );
				$this->created_dirs[] = $dir;
			}
		}

		$name  = 'wp-cache-' . md5( 'localhost/?lang=es' ) . '.php';
		$page  = $blog_dir . $name;
		$meta  = $blog_dir . 'meta/' . $name;
		$entry = array(
			'uri'     => 'localhost/?lang=es',
			'blog_id' => $GLOBALS['blog_id'],
			'post'    => 0,
			'key'     => 'localhost/?lang=es',
		);
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_put_contents -- test fixture.
		file_put_contents( $page, '<?php die(); ?><html>cached</html>' );
		file_put_contents( $meta, '<?php die(); ?>' . wp_json_encode( $entry ) );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_put_contents
		$this->created_files[] = $page;
		$this->created_files[] = $meta;

		wp_cache_post_change( $post_id );

		$this->assertFileDoesNotExist( $page, 'The cached /?lang=es page was left in place.' );
		$this->assertFileDoesNotExist( $meta, 'The meta file for /?lang=es was left in place.' );
	}

	/**
	 * With WPML installed, saving a Spanish post clears the Spanish home page.
	 * This is the bug in the WPML report, fixed without any code on their side.
	 */
	public function test_wpml_spanish_post_clears_the_spanish_home() {
		$post_id = $this->make_post();
		$this->fake_wpml( array( $post_id ) );
		$es_home = $this->cache_page( '/es/' );

		wp_cache_post_change( $post_id );

		$this->assertCacheCleared( $es_home );
	}

	/**
	 * With a static front page, WPML lists Spanish posts on the Spanish
	 * translation of the posts page, under its own slug.
	 */
	public function test_wpml_spanish_post_clears_the_translated_posts_page() {
		$page     = function ( $slug ) {
			return self::factory()->post->create(
				array(
					'post_type'   => 'page',
					'post_name'   => $slug,
					'post_status' => 'publish',
				)
			);
		};
		$front    = $page( 'front' );
		$news     = $page( 'news' );
		$noticias = $page( 'noticias' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front );
		update_option( 'page_for_posts', $news );

		$post_id = $this->make_post();
		$this->fake_wpml( array( $post_id, $noticias ), array( $news => $noticias ) );
		$es_posts_page = $this->cache_page( '/es/noticias/' );

		wp_cache_post_change( $post_id );

		$this->assertCacheCleared( $es_posts_page );
	}
}
