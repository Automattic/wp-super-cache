<?php
/**
 * With debug logging on, the debug log says what cleared the whole cache.
 *
 * The log is kept in the cache directory, so a full clear used to delete it,
 * with the line saying that the cache was being cleared. See #1115. Garbage
 * collection deleted it too, if nothing had been logged for a while. See #1187.
 *
 * Integration tier: needs real hooks, posts and a real filesystem.
 *
 * @package automattic/wp-super-cache
 */
class FullCacheClearLogTest extends WP_UnitTestCase {

	use Wpsc_Cache_Fixture;

	/** @var string Name of the debug log. */
	private const LOG = 'wpsc-debug-log-test.php';

	/** @var string Name of a debug log left over from an earlier setting. */
	private const OLD_LOG = 'wpsc-old-debug-log-test.php';

	public static function set_up_before_class() {
		parent::set_up_before_class();
		self::establish_cache_path( 'wpsc-full-cache-clear-log-test' );
	}

	public static function tear_down_after_class() {
		self::remove_cache_path();
		parent::tear_down_after_class();
	}

	public function set_up() {
		parent::set_up();

		$this->override_globals(
			array(
				'cache_path'                  => self::$cache_path,
				'blog_cache_dir'              => self::$cache_path,
				'supercachedir'               => '',
				'file_prefix'                 => 'wp-cache-',
				'wp_cache_config_file'        => get_temp_dir() . 'wpsc-full-cache-clear-config.php',
				'wp_cache_mutex_disabled'     => 1,
				'wp_cache_clear_on_post_edit' => 0,
				'wp_super_cache_debug'        => 1,
				'wp_cache_debug_ip'           => '',
				'wp_cache_debug_log'          => self::LOG,
				'wp_cache_debug_username'     => 'viewer',
			)
		);

		// phpcs:disable WordPress.WP.AlternativeFunctions -- test fixture.
		file_put_contents( $GLOBALS['wp_cache_config_file'], "<?php\n" );
		wpsc_create_debug_log( self::LOG, 'viewer' );
		file_put_contents( self::$cache_path . self::OLD_LOG, 'old log' );
		wp_mkdir_p( dirname( $this->cached_page() ) );
		file_put_contents( $this->cached_page(), 'cached page' );
		// phpcs:enable WordPress.WP.AlternativeFunctions
	}

	public function tear_down() {
		foreach ( array( self::LOG, 'view_' . self::LOG, self::OLD_LOG, 'view_' . self::OLD_LOG, 'wp-cache-page.html' ) as $file ) {
			if ( file_exists( self::$cache_path . $file ) ) {
				unlink( self::$cache_path . $file );
			}
		}
		if ( is_dir( self::$cache_path . 'supercache' ) ) {
			self::rmdir_recursive( self::$cache_path . 'supercache' );
		}
		unlink( $GLOBALS['wp_cache_config_file'] );

		$this->restore_globals();
		parent::tear_down();
	}

	/** Path of a page cached for this site. */
	private function cached_page() {
		return get_supercache_dir() . 'a-page/index.html';
	}

	/** The debug log, or an empty string if there isn't one. */
	private function log() {
		$log = self::$cache_path . self::LOG;
		return file_exists( $log ) ? file_get_contents( $log ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
	}

	/** Entries written before a full clear are still there after it, and so is the viewer. */
	public function test_the_debug_log_survives_a_full_clear() {
		wp_cache_debug( 'an entry from before the clear' );

		wp_cache_clear_cache();

		$this->assertStringContainsString( 'an entry from before the clear', $this->log() );
		$this->assertFileExists( self::$cache_path . 'view_' . self::LOG );
		$this->assertFileDoesNotExist( $this->cached_page() );
		$this->assertFileDoesNotExist( self::$cache_path . self::OLD_LOG );
	}

	/** The log's lines about full clears, without the time, process and URL before each. */
	private function clear_lines() {
		preg_match_all( '/Cache cleared.*$/m', $this->log(), $matches );
		return $matches[0];
	}

	/** Clears the cache the way a theme does, through a method of its own. */
	public static function clear_like_a_theme() {
		wp_cache_clear_cache_on_menu();
	}

	/**
	 * Clears the cache from a hook that passes an argument, as activated_plugin does.
	 *
	 * @param string $plugin Plugin that was activated.
	 */
	public static function on_plugin_change( $plugin ) {
		if ( $plugin ) {
			self::clear_like_a_theme();
		}
	}

	/** The line names the hook and the functions it led to, and nothing that was passed to them. */
	public function test_a_full_clear_logs_the_hook_and_the_functions_that_led_to_it() {
		add_action( 'activated_plugin', array( __CLASS__, 'on_plugin_change' ) );

		do_action( 'activated_plugin', 'secret-plugin/secret-plugin.php' );

		$this->assertSame(
			array( 'Cache cleared during activated_plugin by: FullCacheClearLogTest::on_plugin_change > FullCacheClearLogTest::clear_like_a_theme > wp_cache_clear_cache_on_menu > wp_cache_clear_cache' ),
			$this->clear_lines()
		);
	}

	/** PHP 8.4 puts the file's path in a closure's name, and an anonymous class has one in every version. */
	public function test_closures_and_anonymous_classes_are_logged_without_their_file() {
		$plugin = new class() {
			public function clear() {
				wp_cache_clear_cache();
			}
		};
		add_action(
			'deactivated_plugin',
			static function () use ( $plugin ) {
				$plugin->clear();
			}
		);

		do_action( 'deactivated_plugin' );

		$lines = $this->clear_lines();
		$this->assertCount( 1, $lines );
		$this->assertMatchesRegularExpression( '/^Cache cleared during deactivated_plugin by: \S*\{closure\} > class@anonymous::clear > wp_cache_clear_cache$/', $lines[0] );
	}

	/**
	 * Each way of clearing the whole cache is logged once.
	 *
	 * @dataProvider full_clears
	 *
	 * @param callable $clear    Clears the cache.
	 * @param string   $function The function the line should end with.
	 */
	public function test_each_kind_of_full_clear_is_logged_once( $clear, $function ) {
		$clear();

		$lines = $this->clear_lines();
		$this->assertCount( 1, $lines );
		$this->assertStringEndsWith( ' ' . $function, $lines[0] );
		$this->assertFileDoesNotExist( $this->cached_page() );
	}

	public static function full_clears() {
		return array(
			'every site'                         => array(
				static function () {
					wp_cache_clear_cache();
				},
				'wp_cache_clear_cache',
			),
			'a menu update'                      => array(
				static function () {
					wpsc_add_post_hooks();
					do_action( 'wp_update_nav_menu', 1 );
				},
				'wp_cache_clear_cache',
			),
			'settings page, admin bar, REST API' => array(
				static function () {
					wp_cache_clean_cache( 'wp-cache-' );
				},
				'wp_cache_clean_cache',
			),
			'the same, for every site'           => array(
				static function () {
					wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
					wp_cache_clean_cache( 'wp-cache-', true );
				},
				'wp_cache_clean_cache',
			),
			'a post published, if set to'        => array(
				static function () {
					$GLOBALS['wp_cache_clear_on_post_edit'] = 1;
					wpsc_add_post_hooks();
					self::factory()->post->create();
				},
				'wp_cache_post_edit',
			),
			'the cache directory emptied'        => array(
				static function () {
					prune_super_cache( $GLOBALS['cache_path'], true );
				},
				'prune_super_cache',
			),
			'this site\'s directory emptied'     => array(
				static function () {
					prune_super_cache( get_supercache_dir(), true );
				},
				'prune_super_cache',
			),
		);
	}

	/** Clearing the pages related to one post isn't a full clear, and neither is garbage collection. */
	public function test_clearing_one_post_or_expired_pages_is_not_logged_as_a_full_clear() {
		$this->set_permalink_structure( '/%postname%/' );
		wpsc_add_post_hooks();

		self::factory()->post->create();
		wp_cache_phase2_clean_expired( 'wp-cache-' );

		$this->assertStringContainsString( 'Clearing cache for post', $this->log() );
		$this->assertSame( array(), $this->clear_lines() );
	}

	/** Runs garbage collection, with every file in the cache last written to two hours ago. */
	private function collect_garbage_two_hours_later() {
		$this->override_globals(
			array(
				'cache_max_time'      => HOUR_IN_SECONDS,
				'wp_cache_preload_on' => 0,
			)
		);
		// phpcs:disable WordPress.WP.AlternativeFunctions -- test fixture.
		file_put_contents( self::$cache_path . 'wp-cache-page.html', 'legacy cached page' );
		file_put_contents( self::$cache_path . 'view_' . self::OLD_LOG, 'old viewer' );
		foreach ( array_merge( glob( self::$cache_path . '*.*' ), array( $this->cached_page() ) ) as $file ) {
			touch( $file, time() - 2 * HOUR_IN_SECONDS );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions

		wp_cache_phase2_clean_expired( 'wp-cache-' );
	}

	/** Limited to one IP address, the log can go unused for hours. Garbage collection leaves it alone. */
	public function test_garbage_collection_keeps_a_debug_log_that_has_been_idle() {
		wp_cache_debug( 'an entry from hours ago' );
		$GLOBALS['wp_cache_debug_ip'] = '192.0.2.1';

		$this->collect_garbage_two_hours_later();

		$this->assertStringContainsString( 'an entry from hours ago', $this->log() );
		$this->assertFileExists( self::$cache_path . 'view_' . self::LOG );
		$this->assertFileDoesNotExist( self::$cache_path . self::OLD_LOG );
		$this->assertFileDoesNotExist( self::$cache_path . 'view_' . self::OLD_LOG );
		$this->assertFileDoesNotExist( self::$cache_path . 'wp-cache-page.html' );
		$this->assertFileDoesNotExist( $this->cached_page() );
	}

	/** With logging off, garbage collection deletes an expired debug log, as it always has. */
	public function test_with_logging_off_garbage_collection_deletes_an_expired_debug_log() {
		$GLOBALS['wp_super_cache_debug'] = 0;

		$this->collect_garbage_two_hours_later();

		$this->assertFileDoesNotExist( self::$cache_path . self::LOG );
	}

	/** With logging off, a full clear deletes the debug log, as it always has. */
	public function test_with_logging_off_a_full_clear_deletes_the_debug_log() {
		$GLOBALS['wp_super_cache_debug'] = 0;

		wp_cache_clear_cache();

		$this->assertFileDoesNotExist( self::$cache_path . self::LOG );
		$this->assertFileDoesNotExist( self::$cache_path . 'view_' . self::LOG );
	}

	/** Deactivating the plugin removes the debug log, even while logging is on. */
	public function test_deactivating_the_plugin_removes_the_debug_log() {
		// Leave the test site's wp-config.php and advanced-cache.php alone.
		add_filter( 'wpsc_enable_wp_config_edit', '__return_false' );
		$this->override_globals( array( 'wpsc_advanced_cache_filename' => get_temp_dir() . 'wpsc-no-advanced-cache.php' ) );

		wpsupercache_deactivate();

		$this->assertFileDoesNotExist( self::$cache_path . self::LOG );
		$this->assertFileDoesNotExist( self::$cache_path . 'view_' . self::LOG );
	}
}
