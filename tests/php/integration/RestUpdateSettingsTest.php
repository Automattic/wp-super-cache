<?php
/**
 * Tests for the REST endpoint that saves the settings.
 *
 * @package automattic/wp-super-cache
 */
class RestUpdateSettingsTest extends WP_UnitTestCase {

	/**
	 * Temp directory for the cache and config file, removed in tear_down().
	 *
	 * @var string
	 */
	private $dir;

	public function set_up() {
		parent::set_up();
		require_once __DIR__ . '/../../../rest/class.wp-super-cache-rest-update-settings.php';

		$this->dir = trailingslashit( get_temp_dir() ) . 'wpsc-rest-' . uniqid() . '/';
		mkdir( $this->dir, 0700, true );
		file_put_contents( $this->dir . 'wp-cache-config.php', "<?php\n\$wp_cache_mod_rewrite = 0;\n" );

		$GLOBALS['cache_path']           = $this->dir;
		$GLOBALS['wp_cache_config_file'] = $this->dir . 'wp-cache-config.php';
	}

	public function tear_down() {
		foreach ( glob( $this->dir . '*' ) as $file ) {
			unlink( $file );
		}
		rmdir( $this->dir );
		parent::tear_down();
	}

	/**
	 * A setting that saves without an error returns the settings, not a list of nulls.
	 */
	public function test_saving_a_setting_returns_the_settings() {
		$request = new WP_REST_Request( 'POST', '/wp-super-cache/v1/settings' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'cache_max_time' => 1800 ) ) );

		$controller = new WP_Super_Cache_Rest_Update_Settings();
		$data       = rest_ensure_response( $controller->callback( $request ) )->get_data();

		$this->assertArrayHasKey( 'cache_max_time', $data );
		$this->assertSame( 1800, (int) $data['cache_max_time'] );
	}
}
