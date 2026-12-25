<?php
/**
 * Characterization tests for the settings-form updaters in wp-cache.php.
 *
 * These pin the CURRENT parse/sanitise/persist behaviour of the settings-form
 * handlers before the settings-forms cluster is relocated to
 * inc/settings-forms.php (issue #1061). The binding contract is: given posted
 * input (with a valid nonce), what values are parsed into the runtime globals
 * and written to the config file.
 *
 * Integration tier: the cluster lives in wp-cache.php and the updaters call
 * WordPress functions and write to a real config file via wp_cache_replace_line
 * / wp_cache_setting.
 *
 * @package automattic/wp-super-cache
 */
class SettingsFormUpdatersTest extends WP_UnitTestCase {

	/**
	 * Temp directories created per test, removed in tear_down().
	 *
	 * @var string[]
	 */
	private $temp_dirs = array();

	/**
	 * Globals saved by run_debug_settings_update(), restored in tear_down().
	 *
	 * @var array
	 */
	private $saved_globals = array();

	public function set_up() {
		parent::set_up();

		// Updaters gate on a valid nonce; default to true and override where the
		// no-nonce path is the behaviour under test.
		$GLOBALS['valid_nonce'] = true;

		// Reset request superglobals so each test starts clean.
		$_POST    = array();
		$_REQUEST = array();
	}

	public function tear_down() {
		foreach ( $this->saved_globals as $name => $value ) {
			if ( null === $value ) {
				unset( $GLOBALS[ $name ] );
			} else {
				$GLOBALS[ $name ] = $value;
			}
		}
		$this->saved_globals = array();
		foreach ( $this->temp_dirs as $dir ) {
			$this->rrmdir( $dir );
		}
		$this->temp_dirs = array();
		$_POST           = array();
		$_REQUEST        = array();
		parent::tear_down();
	}

	/**
	 * Create a writable temp config file seeded with the given PHP lines and
	 * point $wp_cache_config_file / cache_path (used for the atomic temp write)
	 * at it.
	 *
	 * @param string[] $lines Config lines (without the opening PHP tag).
	 * @return string Absolute path to the config file.
	 */
	private function make_config_file( array $lines ) {
		$dir = trailingslashit( get_temp_dir() ) . 'wpsc-cfg-' . uniqid();
		mkdir( $dir, 0700, true );
		$this->temp_dirs[] = $dir;

		$config = trailingslashit( $dir ) . 'wp-cache-config.php';
		file_put_contents( $config, "<?php\n" . implode( "\n", $lines ) . "\n" );

		$GLOBALS['cache_path']           = trailingslashit( $dir );
		$GLOBALS['wp_cache_config_file'] = $config;

		return $config;
	}

	private function rrmdir( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( scandir( $dir ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $dir . '/' . $entry;
			is_dir( $path ) ? $this->rrmdir( $path ) : unlink( $path );
		}
		rmdir( $dir );
	}

	/**
	 * Characterizes wp_cache_sanitize_value(): HTML-strips/escapes the input,
	 * splits on whitespace and commas into the by-reference array, and returns a
	 * whitespace-collapsed var_export of that array.
	 */
	public function test_wp_cache_sanitize_value_splits_and_escapes() {
		$array = array();
		$text  = wp_cache_sanitize_value( "foo, bar  baz\nqux", $array );

		$this->assertSame( array( 'foo', 'bar', 'baz', 'qux' ), $array );
		$this->assertSame( "array ( 0 => 'foo', 1 => 'bar', 2 => 'baz', 3 => 'qux', )", $text );
	}

	/**
	 * Characterizes wp_cache_sanitize_value() HTML handling: tags are stripped
	 * and entities escaped before splitting.
	 */
	public function test_wp_cache_sanitize_value_strips_tags_and_escapes_entities() {
		$array = array();
		wp_cache_sanitize_value( '<b>keep</b> a&b', $array );

		$this->assertSame( array( 'keep', 'a&amp;b' ), $array );
	}

	/**
	 * Characterizes wp_cache_update_rejected_strings(): posted URIs are parsed
	 * into $cache_rejected_uri and the parsed array is written to the config
	 * file.
	 */
	public function test_update_rejected_strings_parses_and_persists() {
		$config = $this->make_config_file( array( '$cache_rejected_uri = array();' ) );

		$_REQUEST['wp_rejected_uri'] = 'wp-admin, feed';

		wp_cache_update_rejected_strings();

		$this->assertSame( array( 'wp-admin', 'feed' ), $GLOBALS['cache_rejected_uri'] );
		$this->assertStringContainsString(
			"\$cache_rejected_uri = array ( 0 => 'wp-admin', 1 => 'feed', );",
			file_get_contents( $config )
		);
	}

	/**
	 * Characterizes wp_cache_update_rejected_pages(): each known page type is
	 * set to 1 when its checkbox is posted, otherwise 0.
	 */
	public function test_update_rejected_pages_sets_flags_from_checkboxes() {
		$this->make_config_file( array( '// pages' ) );

		$_POST['wp_edit_rejected_pages'] = '1';
		$_POST['wp_cache_pages']         = array(
			'single' => '1',
			'feed'   => '1',
		);

		wp_cache_update_rejected_pages();

		$this->assertSame( 1, $GLOBALS['wp_cache_pages']['single'] );
		$this->assertSame( 1, $GLOBALS['wp_cache_pages']['feed'] );
		$this->assertSame( 0, $GLOBALS['wp_cache_pages']['archives'] );
		$this->assertSame( 0, $GLOBALS['wp_cache_pages']['search'] );
	}

	/**
	 * Characterizes wpsc_update_tracking_parameters(): posted parameters are
	 * parsed into $wpsc_tracking_parameters and the ignore flag is stored.
	 */
	public function test_update_tracking_parameters_parses_and_sets_ignore_flag() {
		$this->make_config_file( array( '$wpsc_tracking_parameters = array();' ) );

		$_POST['tracking_parameters']             = 'utm_source, fbclid';
		$_POST['wpsc_ignore_tracking_parameters'] = 'on';

		wpsc_update_tracking_parameters();

		$this->assertSame( array( 'utm_source', 'fbclid' ), $GLOBALS['wpsc_tracking_parameters'] );
		$this->assertSame( 1, $GLOBALS['wpsc_ignore_tracking_parameters'] );
	}

	/**
	 * Characterizes wpsc_update_debug_settings() without a valid nonce: it makes
	 * no changes and returns a snapshot of the current debug-related settings.
	 */
	public function test_update_debug_settings_without_nonce_returns_snapshot() {
		$GLOBALS['valid_nonce']                            = false;
		$GLOBALS['wp_super_cache_debug']                   = 1;
		$GLOBALS['wp_cache_debug_log']                     = 'log.php';
		$GLOBALS['wp_cache_debug_ip']                      = '203.0.113.5';
		$GLOBALS['wp_super_cache_comments']                = 1;
		$GLOBALS['wp_super_cache_front_page_check']        = 0;
		$GLOBALS['wp_super_cache_front_page_clear']        = 0;
		$GLOBALS['wp_super_cache_front_page_text']         = '';
		$GLOBALS['wp_super_cache_front_page_notification'] = 0;
		$GLOBALS['wp_super_cache_advanced_debug']          = 0;
		$GLOBALS['wp_cache_debug_username']                = 'someuser';

		$snapshot = wpsc_update_debug_settings();

		$this->assertSame( 1, $snapshot['wp_super_cache_debug'] );
		$this->assertSame( 'log.php', $snapshot['wp_cache_debug_log'] );
		$this->assertSame( '203.0.113.5', $snapshot['wp_cache_debug_ip'] );
		$this->assertSame( 'someuser', $snapshot['wp_cache_debug_username'] );
	}

	/**
	 * Run wpsc_update_debug_settings() with the given posted checkbox values.
	 *
	 * The REST settings endpoint copies stored values into $_POST for settings
	 * absent from the request, so an "off" checkbox arrives here as 0 rather
	 * than being absent as it is from the admin form.
	 *
	 * @param array $posted Checkbox values to post, keyed by setting name.
	 * @return array Snapshot returned by wpsc_update_debug_settings().
	 */
	private function run_debug_settings_update( array $posted ) {
		foreach ( array( 'cache_path', 'wp_cache_config_file', 'wp_cache_debug_log', 'wp_cache_debug_username', 'wp_cache_debug_ip', 'wp_super_cache_debug', 'wp_super_cache_comments', 'wp_super_cache_front_page_check', 'wp_super_cache_front_page_clear', 'wp_super_cache_front_page_text', 'wp_super_cache_front_page_notification' ) as $name ) {
			if ( ! array_key_exists( $name, $this->saved_globals ) ) {
				$this->saved_globals[ $name ] = $GLOBALS[ $name ] ?? null;
			}
		}

		$config = $this->make_config_file(
			array(
				'$wp_super_cache_debug = 0;',
				"\$wp_cache_debug_log = 'debug-log.php';",
				"\$wp_cache_debug_username = 'someuser';",
				"\$wp_cache_debug_ip = '';",
				'$wp_super_cache_comments = 0;',
				'$wp_super_cache_front_page_check = 0;',
				'$wp_super_cache_front_page_clear = 0;',
				"\$wp_super_cache_front_page_text = '';",
				'$wp_super_cache_front_page_notification = 0;',
			)
		);

		// Point at an existing debug log so the updater does not create one
		// (and its viewer file) as a side effect.
		file_put_contents( dirname( $config ) . '/debug-log.php', "<?php\n" );
		$GLOBALS['wp_cache_debug_log']      = 'debug-log.php';
		$GLOBALS['wp_cache_debug_username'] = 'someuser';
		$GLOBALS['wp_super_cache_debug']    = 0;
		$GLOBALS['wp_super_cache_comments'] = 0;

		$_POST = array_merge( array( 'wp_cache_debug' => 1 ), $posted );

		return wpsc_update_debug_settings();
	}

	/**
	 * Regression test for #1185: checkbox values of 0/'0' (as copied into
	 * $_POST by the REST endpoint for settings absent from the request) must
	 * save as 0, not be treated as ticked checkboxes.
	 */
	public function test_update_debug_settings_zero_checkboxes_stay_off() {
		$snapshot = $this->run_debug_settings_update(
			array(
				'wp_super_cache_comments'                => 0,
				'wp_super_cache_front_page_check'        => '0',
				'wp_super_cache_front_page_clear'        => 0,
				'wp_super_cache_front_page_notification' => '0',
			)
		);

		$this->assertSame( 0, $snapshot['wp_super_cache_comments'] );
		$this->assertSame( 0, $snapshot['wp_super_cache_front_page_check'] );
		$this->assertSame( 0, $snapshot['wp_super_cache_front_page_clear'] );
		$this->assertSame( 0, $snapshot['wp_super_cache_front_page_notification'] );

		$config = file_get_contents( $GLOBALS['wp_cache_config_file'] );
		$this->assertStringContainsString( '$wp_super_cache_front_page_clear = 0;', $config );
		$this->assertStringContainsString( '$wp_super_cache_front_page_notification = 0;', $config );
	}

	/**
	 * Ticked checkboxes post '1' from the admin form and must still save as 1.
	 */
	public function test_update_debug_settings_ticked_checkboxes_turn_on() {
		$snapshot = $this->run_debug_settings_update(
			array(
				'wp_super_cache_comments'                => '1',
				'wp_super_cache_front_page_check'        => '1',
				'wp_super_cache_front_page_clear'        => '1',
				'wp_super_cache_front_page_notification' => '1',
			)
		);

		$this->assertSame( 1, $snapshot['wp_super_cache_comments'] );
		$this->assertSame( 1, $snapshot['wp_super_cache_front_page_check'] );
		$this->assertSame( 1, $snapshot['wp_super_cache_front_page_clear'] );
		$this->assertSame( 1, $snapshot['wp_super_cache_front_page_notification'] );

		$config = file_get_contents( $GLOBALS['wp_cache_config_file'] );
		$this->assertStringContainsString( '$wp_super_cache_comments = 1;', $config );
		$this->assertStringContainsString( '$wp_super_cache_front_page_check = 1;', $config );
		$this->assertStringContainsString( '$wp_super_cache_front_page_clear = 1;', $config );
		$this->assertStringContainsString( '$wp_super_cache_front_page_notification = 1;', $config );

		// Turning the front page check on schedules its cron event.
		wp_clear_scheduled_hook( 'wp_cache_check_site_hook' );
	}
}
