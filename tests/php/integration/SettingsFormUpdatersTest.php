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
	 * The front page text keeps its spaces and other characters when it is
	 * saved, and is stored HTML-escaped.
	 *
	 * @dataProvider data_front_page_text
	 *
	 * @param string $posted   Text posted from the form, slashed as WordPress does.
	 * @param string $expected Text stored in the setting and the config file.
	 */
	public function test_update_debug_settings_keeps_front_page_text( $posted, $expected ) {
		$config = $this->make_config_file( array( "\$wp_super_cache_front_page_text = '';" ) );

		$GLOBALS['wp_cache_debug_log']      = 'debug.php';
		$GLOBALS['wp_cache_debug_username'] = 'someuser';

		$_POST['wp_cache_debug']                  = '1';
		$_POST['wp_super_cache_front_page_check'] = '1';
		$_POST['wp_super_cache_front_page_text']  = $posted;

		wpsc_update_debug_settings();

		$this->assertSame( $expected, $GLOBALS['wp_super_cache_front_page_text'] );

		// The config file holds the same value when it is read back.
		$wp_super_cache_front_page_text = null;
		include $config;
		$this->assertSame( $expected, $wp_super_cache_front_page_text );
	}

	/**
	 * Data provider for test_update_debug_settings_keeps_front_page_text().
	 *
	 * @return array[]
	 */
	public function data_front_page_text() {
		return array(
			'spaces'                        => array( 'auf unserer Seite', 'auf unserer Seite' ),
			'characters once removed'       => array( 'Suite #5 (Main St); $10 [sale]', 'Suite #5 (Main St); $10 [sale]' ),
			// Storage only: the front page check doesn't match quotes or & yet (see #1175).
			'slashed quotes stored escaped' => array( addslashes( 'Rachel\'s "best" shop' ), 'Rachel&#039;s &quot;best&quot; shop' ),
			'ampersand stored escaped'      => array( 'Fish & Chips', 'Fish &amp; Chips' ),
			'tags removed'                  => array( '<strong>Welcome</strong> home', 'Welcome home' ),
			'line breaks removed'           => array( "Welcome\r\nhome", 'Welcome home' ),
			'percent-encoded space kept'    => array( 'docs/My%20Page', 'docs/My%20Page' ),
			'percent before letters kept'   => array( '100%Baumwolle', '100%Baumwolle' ),
		);
	}

	/**
	 * Saving debug settings through the REST API keeps backslashes in the
	 * front page text, whether the text is sent in the request or kept from
	 * the stored setting.
	 */
	public function test_rest_debug_settings_keep_backslashes_in_front_page_text() {
		require_once __DIR__ . '/../../../rest/class.wp-super-cache-rest-update-settings.php';

		$this->make_config_file( array( "\$wp_super_cache_front_page_text = '';" ) );

		$GLOBALS['wp_cache_debug_log']      = 'debug.php';
		$GLOBALS['wp_cache_debug_username'] = 'someuser';

		$controller = new WP_Super_Cache_Rest_Update_Settings();

		// Text sent in the request.
		$controller->set_debug_settings(
			array(
				'wp_super_cache_front_page_check' => 1,
				'wp_super_cache_front_page_text'  => 'C:\temp',
			)
		);
		$this->assertSame( 'C:\temp', $GLOBALS['wp_super_cache_front_page_text'] );

		// Text not in the request, so the stored setting is saved again.
		$_POST = array();
		$controller->set_debug_settings( array( 'wp_super_cache_front_page_check' => 1 ) );
		$this->assertSame( 'C:\temp', $GLOBALS['wp_super_cache_front_page_text'] );
	}

	/**
	 * Saving other debug settings through the REST API saves the stored front
	 * page text again without escaping it a second time.
	 */
	public function test_rest_debug_settings_do_not_escape_stored_front_page_text_again() {
		require_once __DIR__ . '/../../../rest/class.wp-super-cache-rest-update-settings.php';

		$this->make_config_file( array( "\$wp_super_cache_front_page_text = '';" ) );

		$GLOBALS['wp_cache_debug_log']             = 'debug.php';
		$GLOBALS['wp_cache_debug_username']        = 'someuser';
		$GLOBALS['wp_super_cache_front_page_text'] = 'Rachel&#039;s &amp; Co';

		$controller = new WP_Super_Cache_Rest_Update_Settings();

		// Save twice: the value must not grow each time, e.g. to Rachel&#039;s &amp;amp; Co.
		$controller->set_debug_settings( array( 'wp_super_cache_front_page_check' => 1 ) );
		$_POST = array();
		$controller->set_debug_settings( array( 'wp_super_cache_front_page_check' => 1 ) );

		$this->assertSame( 'Rachel&#039;s &amp; Co', $GLOBALS['wp_super_cache_front_page_text'] );
	}
}
