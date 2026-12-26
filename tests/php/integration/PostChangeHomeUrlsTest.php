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
 * Languages passed as a parameter (/?lang=es) need no filter, see
 * test_language_home_in_parameter_mode_is_cleared(). Languages on their own
 * domain are not covered: wpsc_home_relative_path() skips other hosts.
 *
 * Integration tier: needs posts, options, permalinks and a real filesystem.
 *
 * @package automattic/wp-super-cache
 */
class PostChangeHomeUrlsTest extends WP_UnitTestCase {

	use Wpsc_Cache_Fixture;
	use Wpsc_Language_Pages_Fixture;

	public static function set_up_before_class() {
		parent::set_up_before_class();
		self::establish_cache_path( 'wpsc-post-change-home-test' );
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
				'blog_cache_dir'          => self::$cache_path . 'blogs-post-change-home-test/',
				'cache_rebuild_files'     => 1,
				'wp_cache_mutex_disabled' => 1,
			)
		);

		$this->set_permalink_structure( '/%postname%/' );
	}

	public function tear_down() {
		$this->restore_globals();

		// Only what this test made: the root fixture lives in the site's real
		// supercache directory when running under wp-env.
		$this->remove_cache_fixtures();

		$this->set_permalink_structure( '' );
		parent::tear_down();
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
	 * A published page with the given slug.
	 *
	 * @param string $slug Page slug.
	 * @return int Page ID.
	 */
	private function make_page( $slug ) {
		return self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => $slug,
				'post_status' => 'publish',
			)
		);
	}

	/**
	 * Show a static front page, with the latest posts on a page of their own.
	 *
	 * @return int ID of the posts page.
	 */
	private function use_static_front_page() {
		$posts_page = $this->make_page( 'news' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->make_page( 'front' ) );
		update_option( 'page_for_posts', $posts_page );
		return $posts_page;
	}

	/**
	 * With no request URI, postload skips phase 2. Only init wires up the
	 * invalidation hooks used when cron publishes a scheduled post. See #1166.
	 */
	public function test_scheduled_publish_clears_home_without_a_request_uri() {
		$this->override_globals(
			array(
				'cache_enabled'        => true,
				'wp_cache_request_uri' => '',
			)
		);
		$this->assertFalse( wp_cache_postload() );

		// Replaying all of init would register core blocks and icons twice.
		$this->assertNotFalse( has_action( 'init', 'wp_super_cache_init_action' ) );
		wp_super_cache_init_action();

		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'future',
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		$this->assertSame( 'future', get_post_status( $post_id ) );
		$home = $this->cache_page( '/' );
		$this->assertFileExists( $home );

		wp_publish_post( $post_id );

		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$this->assertFileDoesNotExist( $home );
	}

	/**
	 * The site's own home page is cleared on every post change. This is what
	 * the plugin always did; it moved onto the filter's default list.
	 */
	public function test_site_home_is_cleared_when_a_post_changes() {
		$post_id = $this->make_post();
		$home    = $this->cache_page( '/' );

		wp_cache_post_change( $post_id );

		$this->assertFileDoesNotExist( $home );
	}

	/**
	 * WPML filters home_url() to the current language, so during a save in a
	 * Spanish context it returns /es/. The site root is still cleared.
	 */
	public function test_site_home_is_cleared_when_home_url_is_in_another_language() {
		$post_id = $this->make_post();
		$home    = $this->cache_page( '/' );

		add_filter(
			'home_url',
			static function ( $url, $path ) {
				return '/' === $path ? $url . 'es/' : $url;
			},
			10,
			2
		);
		wp_cache_post_change( $post_id );

		$this->assertFileDoesNotExist( $home );
	}

	/**
	 * Listeners on gc_cache, such as the domain-mapping plugin, clear the same
	 * pages on other hosts. They hear about an extra home's paginated pages too.
	 */
	public function test_extra_home_pagination_is_reported_to_gc_cache() {
		$post_id = $this->make_post();
		$pruned  = array();
		add_action(
			'gc_cache',
			static function ( $action, $dir ) use ( &$pruned ) {
				$pruned[] = $action . ' ' . $dir;
			},
			10,
			2
		);
		add_filter(
			'wpsc_post_change_home_urls',
			static function ( $urls ) {
				$urls[] = home_url( '/es/' );
				return $urls;
			}
		);

		wp_cache_post_change( $post_id );

		$this->assertContains( 'prune /es/', $pruned );
		$this->assertContains( 'prune /es/page/', $pruned );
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

		add_filter(
			'wpsc_post_change_home_urls',
			static function ( $urls ) {
				$urls[] = home_url( '/es/' );
				return $urls;
			}
		);
		wp_cache_post_change( $post_id );

		$this->assertFileDoesNotExist( $es_home );
		$this->assertFileDoesNotExist( $es_page );
		$this->assertFileExists( $other, 'A page that merely sits under the language home was cleared.' );
	}

	/**
	 * Filter callbacks are given the posts page, so a multilingual plugin can
	 * translate it without repeating the static front page checks. It is 0
	 * when the front page lists the posts itself.
	 */
	public function test_filter_is_given_the_posts_page_only_when_front_page_is_static() {
		$given = array();
		add_filter(
			'wpsc_post_change_home_urls',
			static function ( $urls, $post_id, $page_for_posts = null ) use ( &$given ) {
				$given[] = $page_for_posts;
				return $urls;
			},
			10,
			3
		);

		$post_id = $this->make_post();
		$given   = array();
		wp_cache_post_change( $post_id );
		$this->assertSame( array( 0 ), $given, 'A front page listing the latest posts has no posts page.' );

		$posts_page = $this->use_static_front_page();
		$post_id    = $this->make_post();
		$given      = array();
		wp_cache_post_change( $post_id );
		$this->assertSame( array( $posts_page ), $given );
	}

	/**
	 * With a static front page the latest posts are listed on the posts page,
	 * so that is cleared as well.
	 */
	public function test_posts_page_is_cleared_when_front_page_is_static() {
		$this->use_static_front_page();

		$post_id    = $this->make_post();
		$posts_page = $this->cache_page( '/news/' );

		wp_cache_post_change( $post_id );

		$this->assertFileDoesNotExist( $posts_page );
	}

	/**
	 * With /index.php/ permalinks the posts page is at /index.php/news/, but it's
	 * cached in the folder news/, because folder names drop "index.php". See #1161.
	 */
	public function test_posts_page_is_cleared_on_index_php_permalinks() {
		$this->set_permalink_structure( '/index.php/%postname%/' );
		$this->assertStringContainsString( '/index.php/', get_permalink( $this->use_static_front_page() ) );

		$post_id    = $this->make_post();
		$posts_page = $this->cache_page( '/news/' );

		wp_cache_post_change( $post_id );

		$this->assertFileDoesNotExist( $posts_page );
	}

	/**
	 * A language home in parameter mode (/?lang=es) is cleared without the
	 * filter. Query-string pages are cached only as legacy wp-cache files, and
	 * the post change clears every one that is not tied to a post.
	 */
	public function test_language_home_in_parameter_mode_is_cleared() {
		$post_id = $this->make_post();

		$blog_dir = $GLOBALS['blog_cache_dir'];
		$this->make_dir( $blog_dir . 'meta/' );

		$name = 'wp-cache-' . md5( 'localhost/?lang=es' ) . '.php';
		$page = $blog_dir . $name;
		$meta = $blog_dir . 'meta/' . $name;
		$this->write_file( $page, '<?php die(); ?><html>cached</html>' );
		$this->write_file(
			$meta,
			'<?php die(); ?>' . wp_json_encode(
				array(
					'uri'     => 'localhost/?lang=es',
					'blog_id' => $GLOBALS['blog_id'],
					'post'    => 0,
					'key'     => 'localhost/?lang=es',
				)
			)
		);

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
		$this->fake_wpml( array( $post_id => 'es' ) );
		$es_home = $this->cache_page( '/es/' );

		wp_cache_post_change( $post_id );

		$this->assertFileDoesNotExist( $es_home );
	}

	/**
	 * With a static front page, the Spanish posts page lists Spanish posts, so
	 * saving one clears it. Reported by the WPML team on #1123.
	 */
	public function test_wpml_spanish_post_clears_the_spanish_posts_page() {
		$posts_page    = $this->use_static_front_page();
		$es_posts_page = $this->make_page( 'noticias' );
		$post_id       = $this->make_post();
		$this->fake_wpml( array( $post_id => 'es' ) );
		add_filter(
			'wpml_object_id',
			static function ( $id, $type, $return_original, $lang ) use ( $posts_page, $es_posts_page ) {
				return ( $posts_page === (int) $id && 'es' === $lang ) ? $es_posts_page : $id;
			},
			10,
			4
		);
		$cached = $this->cache_page( '/es/noticias/' );

		wp_cache_post_change( $post_id );

		$this->assertFileDoesNotExist( $cached );
	}

	/**
	 * WPML can put the default language in a directory too, /en/. Saving an
	 * English post then clears /en/.
	 */
	public function test_wpml_default_language_post_clears_its_directory_home() {
		$post_id = $this->make_post();
		$this->fake_wpml( array(), true );
		$en_home = $this->cache_page( '/en/' );

		wp_cache_post_change( $post_id );

		$this->assertFileDoesNotExist( $en_home );
	}

	/**
	 * WPML filters home_url() to the editor's language. Saving a German post
	 * while working in Spanish still clears /de/, not /de/es/ or /es/.
	 */
	public function test_wpml_clears_the_post_language_home_whatever_the_current_language() {
		$post_id = $this->make_post();
		$this->fake_wpml( array( $post_id => 'de' ) );
		$de_home = $this->cache_page( '/de/' );
		add_filter(
			'home_url',
			static function ( $url, $path ) {
				return '/' === $path ? $url . 'es/' : $url;
			},
			10,
			2
		);

		wp_cache_post_change( $post_id );

		$this->assertFileDoesNotExist( $de_home );
	}

	/**
	 * The site home is cleared even if a callback on the filter drops it.
	 */
	public function test_site_home_is_cleared_when_a_filter_drops_it() {
		$post_id = $this->make_post();
		$home    = $this->cache_page( '/' );
		add_filter( 'wpsc_post_change_home_urls', '__return_empty_array' );

		wp_cache_post_change( $post_id );

		$this->assertFileDoesNotExist( $home );
	}

	/**
	 * A URL that appears twice is cleared once, so gc_cache listeners don't
	 * repeat their work. WPML returns the root for default-language posts.
	 */
	public function test_a_home_on_the_list_twice_is_cleared_once() {
		$post_id = $this->make_post();
		$this->fake_wpml( array() );
		$homepage_prunes = 0;
		add_action(
			'gc_cache',
			static function ( $action, $dir ) use ( &$homepage_prunes ) {
				if ( 'homepage' === $dir ) {
					++$homepage_prunes;
				}
			},
			10,
			2
		);

		wp_cache_post_change( $post_id );

		$this->assertSame( 1, $homepage_prunes );
	}

	/** A home option with no host matches nothing, without PHP warnings. */
	public function test_home_relative_path_rejects_everything_when_home_has_no_host() {
		add_filter(
			'pre_option_home',
			static function () {
				return '/';
			}
		);

		$this->assertFalse( wpsc_home_relative_path( 'http://localhost/es/' ) );
	}

	/**
	 * Cache folders are lowercase, so a subdirectory install matches its home
	 * path whatever its case.
	 */
	public function test_home_relative_path_ignores_the_case_of_the_home_path() {
		add_filter(
			'pre_option_home',
			static function () {
				return 'http://localhost/Blog';
			}
		);

		$this->assertSame( '/es/', wpsc_home_relative_path( 'http://localhost/blog/es/' ) );
	}
}
