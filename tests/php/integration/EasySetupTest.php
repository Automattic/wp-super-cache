<?php
/**
 * Tests for saving the Easy settings page.
 *
 * Integration tier: writes a real config file in a temporary directory.
 *
 * @package WP_Super_Cache
 */
class EasySetupTest extends WP_UnitTestCase {

	use Wpsc_Cache_Fixture;

	/** @var string Temporary directory holding the document root and config file. */
	private $base;

	/** @var array Superglobals to put back. */
	private $saved_superglobals;

	/** @var bool Whether the test created the default cache directory. */
	private $created_default_cache = false;

	public function set_up() {
		parent::set_up();

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';

		$this->saved_superglobals = array( $_SERVER, $_POST, $_REQUEST, $_GET ); // phpcs:ignore WordPress.Security.NonceVerification

		$this->base = realpath( get_temp_dir() ) . '/wpsc-easy-' . wp_generate_password( 8, false );
		// phpcs:disable WordPress.WP.AlternativeFunctions -- test fixture.
		mkdir( $this->base . '/public', 0777, true );
		file_put_contents( $this->base . '/public/.htaccess', "# BEGIN WordPress\nRewriteRule . /index.php [L]\n# END WordPress\n" );
		file_put_contents( $this->base . '/wp-cache-config.php', "<?php\n\$cache_path = '';\n" );
		if ( ! is_dir( WP_CONTENT_DIR . '/cache/' ) ) {
			mkdir( WP_CONTENT_DIR . '/cache/', 0777, true );
			$this->created_default_cache = true;
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions

		$_SERVER['DOCUMENT_ROOT'] = $this->base . '/public';
		unset( $_SERVER['PHP_DOCUMENT_ROOT'] );

		$this->override_globals(
			array(
				'cache_path'             => WP_CONTENT_DIR . '/cache/',
				'wp_cache_config_file'   => $this->base . '/wp-cache-config.php',
				'wp_cache_mod_rewrite'   => 0,
				'wp_cache_not_logged_in' => 2,
				'wp_cache_shutdown_gc'   => 1,
			)
		);
	}

	public function tear_down() {
		$this->restore_globals();
		list( $_SERVER, $_POST, $_REQUEST, $_GET ) = $this->saved_superglobals;
		self::rmdir_recursive( $this->base );
		if ( $this->created_default_cache ) {
			self::rmdir_recursive( WP_CONTENT_DIR . '/cache/' );
		}
		parent::tear_down();
	}

	/**
	 * Turning caching on from the Easy page keeps the Advanced settings it doesn't show.
	 *
	 * @dataProvider provide_settings
	 *
	 * @param int $enabled 1 if mobile support, cached headers and locking are on.
	 */
	public function test_easy_page_keeps_mobile_headers_and_locking( $enabled ) {
		$this->override_globals(
			array(
				'wp_cache_mobile_enabled' => $enabled,
				'wpsc_save_headers'       => $enabled,
				'wp_cache_mutex_disabled' => 1 - $enabled,
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['page']         = 'wpsupercache';
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'wp-cache' );
		$_POST                = array(
			'action'           => 'easysetup',
			'wp_cache_easy_on' => 1,
		);

		wp_cache_manager_updates();

		$config = file_get_contents( $this->base . '/wp-cache-config.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertStringContainsString( "\$wp_cache_mobile_enabled = $enabled;", $config );
		$this->assertStringContainsString( "\$wpsc_save_headers = $enabled;", $config );
		$this->assertStringContainsString( '$wp_cache_mutex_disabled = ' . ( 1 - $enabled ) . ';', $config );
	}

	public function provide_settings() {
		return array(
			'on'  => array( 1 ),
			'off' => array( 0 ),
		);
	}
}
