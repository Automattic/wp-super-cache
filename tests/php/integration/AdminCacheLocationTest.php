<?php
/**
 * The settings page saves the cache location as it was typed (#1097).
 *
 * The page used to delete spaces, quotes, brackets and a few other characters
 * from the location after it had moved the cache there. The saved path then
 * named a directory that didn't exist, and the REST endpoint, which writes the
 * setting with wp_cache_setting(), saved something else for the same input.
 *
 * Integration tier: needs a signed-in administrator, a nonce and a real filesystem.
 *
 * @package automattic/wp-super-cache
 */
class AdminCacheLocationTest extends WP_UnitTestCase {

	use Wpsc_Cache_Fixture;

	/** @var string Temporary directory holding the cache and the config file, no trailing slash. */
	private $base;

	/** @var array Superglobals to put back. */
	private $saved_superglobals;

	public function set_up() {
		parent::set_up();

		$this->saved_superglobals = array( $_POST, $_REQUEST, $_GET ); // phpcs:ignore WordPress.Security.NonceVerification

		$this->base = realpath( get_temp_dir() ) . '/wpsc-location-' . wp_generate_password( 8, false );
		// phpcs:disable WordPress.WP.AlternativeFunctions -- test fixture.
		mkdir( $this->base . '/cache', 0777, true );
		file_put_contents( $this->base . '/cache/cached-page.html', 'cached' );
		file_put_contents( $this->base . '/wp-cache-config.php', "<?php\n\$cache_path = '';\n" );
		// phpcs:enable WordPress.WP.AlternativeFunctions

		$this->override_globals(
			array(
				'cache_path'           => $this->base . '/cache/',
				'wp_cache_config_file' => $this->base . '/wp-cache-config.php',
			)
		);
	}

	public function tear_down() {
		$this->restore_globals();
		list( $_POST, $_REQUEST, $_GET ) = $this->saved_superglobals;
		self::rmdir_recursive( $this->base );
		parent::tear_down();
	}

	/**
	 * Directory names holding characters that the settings page used to delete.
	 *
	 * @return array
	 */
	public function directory_names() {
		return array(
			'plain'               => array( 'new-cache' ),
			'space'               => array( 'my cache' ),
			'brackets and dollar' => array( 'cache (old) [$1]' ),
			'apostrophe'          => array( "bob's cache" ),
			'comment and end'     => array( 'cache; #1' ),
		);
	}

	/**
	 * The cache moves to the new location, and that location is what gets saved.
	 *
	 * @dataProvider directory_names
	 *
	 * @param string $name Name of the new cache directory.
	 */
	public function test_the_saved_location_is_where_the_cache_was_moved( $name ) {
		$location = $this->base . '/' . $name . '/';

		$this->save_location( $location );

		$this->assertFileExists( $location . 'cached-page.html' );
		$this->assertSame( $location, $GLOBALS['cache_path'] );
		$this->assertSame( $location, $this->saved_location() );
	}

	/**
	 * Whitespace pasted around the path isn't part of the directory name.
	 */
	public function test_whitespace_around_the_location_is_ignored() {
		$location = $this->base . '/new-cache/';

		$this->save_location( " $location \n" );

		$this->assertFileExists( $location . 'cached-page.html' );
		$this->assertSame( $location, $this->saved_location() );
	}

	/**
	 * Save the Advanced settings form.
	 *
	 * @param string $location Cache location.
	 */
	private function save_location( $location ) {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $user_id );
		}
		wp_set_current_user( $user_id );

		$_GET['page']         = 'wpsupercache';
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'wp-cache' );
		$_POST                = array(
			'action'            => 'scupdates',
			'wp_cache_location' => wp_slash( $location ),
		);
		wp_cache_manager_updates();
	}

	/** The cache location that the plugin will read from the config file. */
	private function saved_location() {
		$cache_path = null;
		include $this->base . '/wp-cache-config.php';
		return $cache_path;
	}
}
