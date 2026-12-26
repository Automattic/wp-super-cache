<?php
/**
 * Expert mode follows the cache location (#1174).
 *
 * The rewrite rules always pointed at wp-content/cache/supercache/, so on a site
 * with another cache location Apache never found the cached files, or kept
 * serving old ones left in the default location. Rules in .htaccess can only
 * serve files inside the document root, so with a cache outside it the plugin
 * uses simple mode and takes its rules out of .htaccess.
 *
 * Integration tier: writes a real .htaccess and config file in a temporary
 * document root. The plugin's check of the front page is answered by a filter.
 *
 * @package automattic/wp-super-cache
 */
class ExpertModeCacheLocationTest extends WP_UnitTestCase {

	use Wpsc_Cache_Fixture;

	/** Lines in .htaccess that don't belong to the plugin. */
	const OTHER_RULES = "Options -Indexes\n\n# BEGIN WordPress\nRewriteRule . /index.php [L]\n# END WordPress\n";

	/** @var string Temporary directory holding the document root and a directory outside it. */
	private $base;

	/** @var string Document root, no trailing slash. */
	private $root;

	/** @var array<string,string> Front page to load while .htaccess has rules for a path: path => body. */
	private $front_pages = array();

	/** @var array Superglobals to put back. */
	private $saved_superglobals;

	/** @var bool Whether a test created the default cache directory. */
	private $created_default_cache = false;

	public function set_up() {
		parent::set_up();

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		// The forms on the settings page need it.
		if ( ! defined( 'SUBMITDISABLED' ) ) {
			define( 'SUBMITDISABLED', ' ' );
		}

		$this->saved_superglobals = array( $_SERVER, $_POST, $_REQUEST, $_GET ); // phpcs:ignore WordPress.Security.NonceVerification

		$this->base = realpath( get_temp_dir() ) . '/wpsc-expert-' . wp_generate_password( 8, false );
		$this->root = $this->base . '/public';
		// phpcs:disable WordPress.WP.AlternativeFunctions -- test fixture.
		mkdir( $this->root . '/super-cache', 0777, true );
		mkdir( $this->base . '/private', 0777, true );
		mkdir( $this->base . '/public-cache', 0777, true );
		file_put_contents( $this->root . '/.htaccess', "# BEGIN WordPress\nRewriteRule . /index.php [L]\n# END WordPress\n" );
		file_put_contents( $this->base . '/wp-cache-config.php', "<?php\n\$wp_cache_mod_rewrite = 0;\n\$cache_path = '';\n" );
		// phpcs:enable WordPress.WP.AlternativeFunctions

		$_SERVER['DOCUMENT_ROOT'] = $this->root;
		unset( $_SERVER['PHP_DOCUMENT_ROOT'] );

		$this->override_globals(
			array(
				'cache_path'               => $this->root . '/super-cache/',
				'wp_cache_config_file'     => $this->base . '/wp-cache-config.php',
				'wp_cache_mod_rewrite'     => 1,
				'super_cache_enabled'      => true,
				'cache_enabled'            => true,
				'is_nginx'                 => false,
				'htaccess_path'            => null,
				'wp_cache_mobile_enabled'  => 0,
				'wp_cache_mobile_browsers' => '',
				'wp_cache_mobile_prefixes' => '',
				'wp_cache_disable_utf8'    => 0,
			)
		);
		$this->set_permalink_structure( '/%postname%/' );

		add_filter( 'pre_http_request', array( $this, 'front_page_response' ) );
	}

	public function tear_down() {
		$this->restore_globals();
		list( $_SERVER, $_POST, $_REQUEST, $_GET ) = $this->saved_superglobals;

		self::rmdir_recursive( $this->base );
		if ( $this->created_default_cache ) {
			self::rmdir_recursive( WP_CONTENT_DIR . '/cache/' );
		}

		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * Stands in for the front page the plugin loads before and after it edits .htaccess.
	 *
	 * @return array
	 */
	public function front_page_response() {
		$body = 'front page';
		foreach ( $this->front_pages as $path => $page ) {
			if ( str_contains( $this->htaccess(), $path ) ) {
				$body = $page;
			}
		}

		return array(
			'body'     => $body,
			'response' => array( 'code' => 200 ),
			'headers'  => array(),
			'cookies'  => array(),
		);
	}

	/** The site's .htaccess. */
	private function htaccess() {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local test file.
		return file_get_contents( $this->root . '/.htaccess' );
	}

	/**
	 * Updating the rules points Apache at the chosen cache location.
	 */
	public function test_rules_point_at_a_custom_cache_location_in_the_document_root() {
		$this->assertTrue( add_mod_rewrite_rules() );

		$htaccess = $this->htaccess();
		$this->assertStringContainsString( 'RewriteCond %{DOCUMENT_ROOT}/super-cache/supercache/%{SERVER_NAME}/$1/index.html -f', $htaccess );
		$this->assertStringContainsString( 'RewriteRule ^(.*) "/super-cache/supercache/%{SERVER_NAME}/$1/index-https.html.gz" [L]', $htaccess );
	}

	/**
	 * A space in the cache location doesn't end a condition early, which would break the whole .htaccess file.
	 */
	public function test_a_space_in_the_cache_location_is_escaped_in_conditions() {
		mkdir( $this->root . '/my cache' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- test fixture.
		$GLOBALS['cache_path'] = $this->root . '/my cache/';

		$this->assertTrue( add_mod_rewrite_rules() );

		$htaccess = $this->htaccess();
		$this->assertStringContainsString( 'RewriteCond %{DOCUMENT_ROOT}/my\\ cache/supercache/%{SERVER_NAME}/$1/index.html -f', $htaccess );
		$this->assertStringContainsString( 'RewriteRule ^(.*) "/my cache/supercache/%{SERVER_NAME}/$1/index.html" [L]', $htaccess );
	}

	/**
	 * A tab stays a tab after the backslash. Apache would read "\t" as the letter t.
	 */
	public function test_a_tab_in_the_cache_location_is_escaped_in_conditions() {
		mkdir( $this->root . "/my\tcache" ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- test fixture.
		$GLOBALS['cache_path'] = $this->root . "/my\tcache/";

		$this->assertTrue( add_mod_rewrite_rules() );
		$this->assertStringContainsString( "RewriteCond %{DOCUMENT_ROOT}/my\\\tcache/supercache/%{SERVER_NAME}/$1/index.html -f", $this->htaccess() );
	}

	/**
	 * The document root and the cache location can name the same place in different ways.
	 */
	public function test_rules_are_right_when_the_document_root_is_a_symlink() {
		symlink( $this->root, $this->base . '/current' );
		$_SERVER['DOCUMENT_ROOT'] = $this->base . '/current';

		add_mod_rewrite_rules();

		$this->assertStringContainsString( '"/super-cache/supercache/%{SERVER_NAME}/$1/index.html"', $this->htaccess() );
	}

	/**
	 * Apache follows a cache folder symlinked into the document root, so expert mode keeps working.
	 */
	public function test_rules_are_written_for_a_cache_folder_symlinked_into_the_document_root() {
		symlink( $this->base . '/private', $this->root . '/linked-cache' );
		$GLOBALS['cache_path'] = $this->root . '/linked-cache/';

		add_mod_rewrite_rules();

		$this->assertStringContainsString( '"/linked-cache/supercache/%{SERVER_NAME}/$1/index.html"', $this->htaccess() );
	}

	/**
	 * Updating the rules with the cache outside the document root removes them, so
	 * Apache stops serving old files left in the previous location (#950).
	 *
	 * @dataProvider locations_outside_the_document_root
	 *
	 * @param string $location Cache location, relative to the test's temporary directory.
	 */
	public function test_updating_the_rules_removes_them_when_the_cache_is_outside_the_document_root( $location ) {
		add_mod_rewrite_rules();
		$GLOBALS['cache_path'] = $this->base . $location;

		$this->assertTrue( add_mod_rewrite_rules() );

		$this->assertStringNotContainsString( 'supercache/', $this->htaccess() );
		$this->assertStringContainsString( 'RewriteRule . /index.php [L]', $this->htaccess() );
	}

	/**
	 * Cache locations Apache can't serve from.
	 *
	 * @return array
	 */
	public function locations_outside_the_document_root() {
		return array(
			'another directory'             => array( '/private/' ),
			'written with the root in it'   => array( '/public/../private/' ),
			'name starts like the web root' => array( '/public-cache/' ),
		);
	}

	/**
	 * While the old rules are active Apache serves an old front page from the previous
	 * location. That isn't a sign that the new rules break the site.
	 */
	public function test_an_old_page_in_the_previous_location_does_not_stop_the_rules_moving() {
		$this->move_cache_in_document_root();
		$this->front_pages = array( '/super-cache/supercache/' => 'old front page' );

		$this->assertTrue( add_mod_rewrite_rules() );

		$this->assertStringContainsString( '"/moved/supercache/%{SERVER_NAME}/$1/index.html"', $this->htaccess() );
	}

	/**
	 * If the new rules break the front page, the ones for the previous location don't come back.
	 */
	public function test_rules_for_the_previous_location_are_not_restored_when_the_new_ones_break_the_site() {
		$this->move_cache_in_document_root();
		$this->front_pages = array( '/moved/supercache/' => 'Internal Server Error' );

		$this->assertFalse( add_mod_rewrite_rules() );

		$this->assertStringNotContainsString( 'supercache/', $this->htaccess() );
		$this->assertStringContainsString( 'RewriteRule . /index.php [L]', $this->htaccess() );
	}

	/** Write the rules, then move the cache to another directory in the document root without updating them. */
	private function move_cache_in_document_root() {
		add_mod_rewrite_rules();
		mkdir( $this->root . '/moved' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- test fixture.
		$GLOBALS['cache_path'] = $this->root . '/moved/';
	}

	/** Stop the plugin changing .htaccess. */
	private function make_htaccess_read_only() {
		chmod( $this->root . '/.htaccess', 0444 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- test fixture.
		clearstatcache();
		if ( is_writable( $this->root . '/.htaccess' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- test fixture.
			$this->markTestSkipped( 'This user can write to read-only files.' );
		}
	}

	/**
	 * The plugin won't add rules to an .htaccess with no WordPress rules, but taking them out is safe.
	 */
	public function test_rules_are_removed_when_htaccess_has_no_wordpress_rules() {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- local test file.
		file_put_contents( $this->root . '/.htaccess', "# BEGIN WPSuperCache\nRewriteRule ^(.*) \"/wp-content/cache/supercache/$1/index.html\" [L]\n# END WPSuperCache\n" );
		$GLOBALS['cache_path'] = $this->base . '/private/';

		add_mod_rewrite_rules();

		$this->assertStringNotContainsString( 'supercache/', $this->htaccess() );
	}

	/**
	 * A cache location can't end the rewrite rule early and add flags or directives of its own.
	 *
	 * @dataProvider locations_that_break_out_of_a_rule
	 *
	 * @param string $name Name of the cache directory.
	 */
	public function test_a_cache_location_cannot_inject_into_htaccess( $name ) {
		mkdir( $this->root . '/' . $name ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- test fixture.
		$GLOBALS['cache_path'] = $this->root . '/' . $name . '/';

		add_mod_rewrite_rules();

		$this->assertStringNotContainsString( 'injected', $this->htaccess() );
	}

	/**
	 * Directory names that would end the rule they're written into.
	 *
	 * @return array
	 */
	public function locations_that_break_out_of_a_rule() {
		return array(
			'line break' => array( "x\ninjected" ),
			'quote'      => array( 'x" [H=injected] ' ),
		);
	}

	/** Sign in as an administrator on the plugin's settings page. */
	private function visit_settings_page() {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $user_id );
		}
		wp_set_current_user( $user_id );
		$_GET['page'] = 'wpsupercache';
	}

	/**
	 * Save the Advanced settings form with expert mode selected.
	 *
	 * @param string $location Cache location.
	 */
	private function save_expert_mode_with_location( $location ) {
		$this->visit_settings_page();
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'wp-cache' );
		$_POST                = array(
			'action'               => 'scupdates',
			'wp_cache_enabled'     => 1,
			'wp_cache_mod_rewrite' => 1,
			'wp_cache_location'    => $location,
		);
		wp_cache_manager_updates();
	}

	/** Admin notices shown on the current page. */
	private function notices() {
		ob_start();
		do_action( 'all_admin_notices' );
		return ob_get_clean();
	}

	/** The delivery method saved in the config file: 1 for expert, 0 for simple. */
	private function saved_delivery_method() {
		$wp_cache_mod_rewrite = null;
		include $this->base . '/wp-cache-config.php';
		return $wp_cache_mod_rewrite;
	}

	/**
	 * Expert mode can't serve a cache outside the document root, so simple mode is
	 * saved, the rules go, and the user is told why.
	 */
	public function test_saving_expert_mode_with_a_cache_outside_the_document_root_saves_simple_mode() {
		add_mod_rewrite_rules();

		$this->save_expert_mode_with_location( $this->base . '/private/' );

		$this->assertSame( 0, $this->saved_delivery_method() );
		$this->assertStringNotContainsString( 'supercache/', $this->htaccess() );
		$this->assertStringContainsString( 'Simple mode was saved instead', $this->notices() );
	}

	/**
	 * Apache goes on serving old files when the rules can't be removed, so the owner
	 * is told how to remove them, not that PHP is serving the cache.
	 */
	public function test_the_owner_is_told_to_remove_rules_the_plugin_cannot() {
		add_mod_rewrite_rules();
		$this->make_htaccess_read_only();

		$this->save_expert_mode_with_location( $this->base . '/private/' );

		$notices = $this->notices();
		$this->assertStringNotContainsString( 'served by PHP', $notices );
		$this->assertStringContainsString( $this->root . '/.htaccess', $notices );
		$this->assertStringContainsString( 'delete the lines from # BEGIN WPSuperCache to # END WPSuperCache', $notices );
	}

	/**
	 * Nginx doesn't read .htaccess, and its own rules can serve a cache from anywhere.
	 */
	public function test_nginx_keeps_expert_mode_with_a_cache_outside_the_document_root() {
		$GLOBALS['is_nginx'] = true;

		$this->save_expert_mode_with_location( $this->base . '/private/' );

		$this->assertSame( 1, $this->saved_delivery_method() );
		$this->assertSame( '', $this->notices() );
	}

	/**
	 * A site already in this state is told about it, and nothing changes until its owner acts.
	 */
	public function test_a_site_already_in_expert_mode_with_a_cache_outside_the_document_root_sees_a_notice() {
		$GLOBALS['cache_path'] = $this->base . '/private/';
		wp_cache_setting( 'wp_cache_mod_rewrite', 1 );
		$this->visit_settings_page();

		$this->assertStringContainsString( 'outside your site', $this->notices() );
		$this->assertSame( 1, $this->saved_delivery_method() );
	}

	/**
	 * The notice stops warning about old rules once they're gone.
	 */
	public function test_the_notice_only_mentions_old_rules_while_there_are_some() {
		add_mod_rewrite_rules();
		$GLOBALS['cache_path'] = $this->base . '/private/';
		$this->visit_settings_page();
		$this->assertStringContainsString( 'old rules', $this->notices() );

		add_mod_rewrite_rules();

		$this->assertStringNotContainsString( 'old rules', $this->notices() );
	}

	/**
	 * Rules written for another cache location have to be updated, and the owner is told.
	 */
	public function test_the_owner_is_told_when_the_rules_point_at_another_location() {
		$this->visit_settings_page();
		add_mod_rewrite_rules();
		$this->assertSame( '', $this->notices() );

		$this->move_cache_in_document_root();

		$this->assertStringContainsString( 'Rewrite rules must be updated', $this->notices() );
	}

	/**
	 * Apache follows rules left behind in simple mode even while caching is off, as it
	 * is after a reset, so the owner goes on being told until they're gone.
	 */
	public function test_the_owner_is_told_about_rules_left_behind_while_caching_is_off() {
		add_mod_rewrite_rules();
		$GLOBALS['cache_enabled']        = false;
		$GLOBALS['wp_cache_mod_rewrite'] = 0;
		$this->visit_settings_page();
		$this->assertStringContainsString( 'old rules are still in ' . $this->root . '/.htaccess', $this->notices() );

		remove_mod_rewrite_rules();

		$this->assertSame( '', $this->notices() );
	}

	/**
	 * With an expired nonce nothing is reset, so the notice about the rules still shows.
	 */
	public function test_a_reset_with_an_expired_nonce_does_not_hide_the_notice() {
		add_mod_rewrite_rules();
		$this->move_cache_in_document_root();
		$this->visit_settings_page();
		$_REQUEST['_wpnonce']          = 'expired';
		$_REQUEST['wp_restore_config'] = '';

		$this->assertStringContainsString( 'Rewrite rules must be updated', $this->notices() );
	}

	/**
	 * Save settings over the REST API.
	 *
	 * @param array $settings Settings to change.
	 * @return mixed Response data: the settings, or a list of errors.
	 */
	private function save_over_rest( array $settings ) {
		$this->visit_settings_page();
		$request = new WP_REST_Request( 'POST', '/wp-super-cache/v1/settings' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $settings ) );
		return rest_do_request( $request )->get_data();
	}

	/**
	 * The REST API falls back to simple mode as well, whichever setting puts the two at odds.
	 *
	 * @dataProvider rest_settings_that_need_a_fallback
	 *
	 * @param string $location Cache location to start from, relative to the test's temporary directory.
	 * @param array  $settings Settings to save. A cache_path is relative too.
	 */
	public function test_rest_api_saves_simple_mode_with_a_cache_outside_the_document_root( $location, $settings ) {
		add_mod_rewrite_rules();
		wp_cache_setting( 'wp_cache_mod_rewrite', 1 );
		$GLOBALS['cache_path'] = $this->base . $location;
		if ( isset( $settings['cache_path'] ) ) {
			$settings['cache_path'] = $this->base . $settings['cache_path'];
		}

		// The response has a null for each setting saved without an error.
		$errors = array_values( array_filter( $this->save_over_rest( $settings ) ) );

		$this->assertSame( 0, $this->saved_delivery_method() );
		$this->assertStringNotContainsString( 'supercache/', $this->htaccess() );
		$this->assertCount( 1, $errors );
		$this->assertStringContainsString( 'outside your site', $errors[0] );
	}

	/**
	 * Starting location and the settings saved.
	 *
	 * @return array
	 */
	public function rest_settings_that_need_a_fallback() {
		return array(
			'choosing expert mode' => array( '/private/', array( 'cache_type' => 'mod_rewrite' ) ),
			'moving the cache out' => array( '/public/super-cache/', array( 'cache_path' => '/private/' ) ),
			'both at once'         => array(
				'/public/super-cache/',
				array(
					'cache_type' => 'mod_rewrite',
					'cache_path' => '/private/',
				),
			),
		);
	}

	/**
	 * Moving the cache over the REST API moves the rules with it, or Apache would
	 * go on serving old files from the previous location.
	 */
	public function test_moving_the_cache_over_rest_updates_the_rules() {
		mkdir( $this->root . '/moved' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- test fixture.
		add_mod_rewrite_rules();

		$this->save_over_rest( array( 'cache_path' => $this->root . '/moved/' ) );

		$this->assertStringContainsString( '"/moved/supercache/%{SERVER_NAME}/$1/index.html"', $this->htaccess() );
		$this->assertStringNotContainsString( '/super-cache/', $this->htaccess() );
	}

	/**
	 * The REST API doesn't report success when the rules are left as they were.
	 *
	 * @dataProvider rest_settings_that_change_the_rules
	 *
	 * @param array $settings Settings to save. A cache_path is relative to the test's temporary directory.
	 */
	public function test_rest_api_reports_rules_it_could_not_change( $settings ) {
		mkdir( $this->root . '/moved' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- test fixture.
		add_mod_rewrite_rules();
		$this->make_htaccess_read_only();
		if ( isset( $settings['cache_path'] ) ) {
			$settings['cache_path'] = $this->base . $settings['cache_path'];
		}

		$errors = array_values( array_filter( $this->save_over_rest( $settings ) ) );

		$this->assertCount( 1, $errors );
		$this->assertStringContainsString( $this->root . '/.htaccess', $errors[0] );
	}

	/**
	 * Settings that need the rules updated or removed.
	 *
	 * @return array
	 */
	public function rest_settings_that_change_the_rules() {
		return array(
			'moving the cache'         => array( array( 'cache_path' => '/public/moved/' ) ),
			'moving it in expert mode' => array(
				array(
					'cache_type' => 'mod_rewrite',
					'cache_path' => '/public/moved/',
				),
			),
			'moving the cache out'     => array( array( 'cache_path' => '/private/' ) ),
			'choosing simple mode'     => array( array( 'cache_type' => 'PHP' ) ),
		);
	}

	/**
	 * Resetting the settings turns expert mode off, so the rules go too, or Apache
	 * would keep serving the files already in the cache (#1180).
	 *
	 * @dataProvider cache_locations_to_reset_from
	 *
	 * @param string $location Cache location, relative to the document root.
	 */
	public function test_resetting_over_rest_removes_the_rules( $location ) {
		$this->use_expert_mode_with_other_rules( $location );

		$response = $this->save_over_rest( array( 'reset' => true ) );

		$this->assert_only_our_rules_are_gone();
		$this->assertSame( 0, $this->saved_delivery_method() );
		$this->assertSame( 'PHP', $response['cache_type'] );
	}

	/**
	 * The settings are reset even if the rules can't be removed, and the response says so.
	 */
	public function test_resetting_over_rest_reports_rules_it_could_not_remove() {
		$this->use_expert_mode_with_other_rules( '/super-cache/' );
		$this->make_htaccess_read_only();

		$errors = $this->save_over_rest( array( 'reset' => true ) );

		$this->assertSame( 0, $this->saved_delivery_method() );
		$this->assertCount( 1, $errors );
		$this->assertStringContainsString( 'old rules are still in ' . $this->root . '/.htaccess', $errors[0] );
	}

	/**
	 * With no rules to remove, a reset doesn't report an error.
	 */
	public function test_resetting_over_rest_without_an_htaccess_file_reports_no_error() {
		unlink( $this->root . '/.htaccess' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- local test file.

		$response = $this->save_over_rest( array( 'reset' => true ) );

		$this->assertSame( 'PHP', $response['cache_type'] );
	}

	/**
	 * "Restore Default Configuration" removes the rules as well.
	 *
	 * @dataProvider cache_locations_to_reset_from
	 *
	 * @param string $location Cache location, relative to the document root.
	 */
	public function test_restoring_the_default_configuration_removes_the_rules( $location ) {
		$this->use_expert_mode_with_other_rules( $location );

		$page = $this->restore_default_configuration();

		$this->assert_only_our_rules_are_gone();
		$this->assertFileDoesNotExist( $this->base . '/wp-cache-config.php' );
		$this->assertStringNotContainsString( 'Mod Rewrite Rules', $page );
	}

	/**
	 * The configuration is restored even if the rules can't be removed, and the page says what to do.
	 */
	public function test_restoring_the_default_configuration_reports_rules_it_could_not_remove() {
		$this->move_cache_in_document_root();
		$this->make_htaccess_read_only();

		$page = $this->restore_default_configuration();

		$this->assertFileDoesNotExist( $this->base . '/wp-cache-config.php' );
		$this->assertStringContainsString( 'old rules are still in ' . $this->root . '/.htaccess', $page );
		// They don't match the cache location either, but updating them is no longer the fix.
		$this->assertStringNotContainsString( 'Rewrite rules must be updated', $page );
	}

	/**
	 * Click "Restore Default Configuration" on the settings page.
	 *
	 * @return string The page shown, with its notices.
	 */
	private function restore_default_configuration() {
		$this->visit_settings_page();
		$_GET['tab']                   = 'settings';
		$_REQUEST['_wpnonce']          = wp_create_nonce( 'wp-cache' );
		$_POST['wp_restore_config']    = '';
		$_REQUEST['wp_restore_config'] = '';

		$this->load_other_default_settings();
		// The page stops if the plugin isn't fully installed, and WP_CACHE isn't set in the test site.
		remove_all_filters( 'wp_super_cache_error_checking' );

		$notices = $this->notices();
		ob_start();
		wp_cache_manager();
		return $notices . ob_get_clean();
	}

	/**
	 * The default cache location and another one.
	 *
	 * @return array
	 */
	public function cache_locations_to_reset_from() {
		return array(
			'default location' => array( '/wp-content/cache/' ),
			'custom location'  => array( '/super-cache/' ),
		);
	}

	/**
	 * Put the plugin's rules in an .htaccess that has rules from elsewhere too.
	 *
	 * @param string $location Cache location, relative to the document root.
	 */
	private function use_expert_mode_with_other_rules( $location ) {
		if ( '/wp-content/cache/' === $location ) {
			$GLOBALS['cache_path'] = WP_CONTENT_DIR . '/cache/';
			if ( ! is_dir( $GLOBALS['cache_path'] ) ) {
				wp_mkdir_p( $GLOBALS['cache_path'] );
				$this->created_default_cache = true;
			}
		}
		$rule = "RewriteRule ^(.*) \"{$location}supercache/%{SERVER_NAME}/$1/index.html\" [L]";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- local test file.
		file_put_contents( $this->root . '/.htaccess', "# BEGIN WPSuperCache\n{$rule}\n# END WPSuperCache\n\n" . self::OTHER_RULES );
		wp_cache_setting( 'wp_cache_mod_rewrite', 1 );
	}

	/** Give the settings page the default for each setting this class doesn't set itself. */
	private function load_other_default_settings() {
		include $GLOBALS['wp_cache_config_file_sample'];
		$this->override_globals( array_diff_key( get_defined_vars(), $this->saved_globals ) );
	}

	/** Check that .htaccess has lost the plugin's rules and nothing else. */
	private function assert_only_our_rules_are_gone() {
		$this->assertStringNotContainsString( 'supercache/', $this->htaccess() );
		$this->assertStringEndsWith( "# END WPSuperCache\n\n" . self::OTHER_RULES, $this->htaccess() );
	}

	/**
	 * Saving the location a site already has doesn't move its cache to the default one.
	 */
	public function test_saving_the_same_cache_location_over_rest_keeps_it() {
		$location = $GLOBALS['cache_path'];

		$this->save_over_rest( array( 'cache_path' => $location ) );

		$this->assertSame( $location, $GLOBALS['cache_path'] );
	}

	/**
	 * The manual instructions name the file the plugin itself writes the gzip rules to.
	 */
	public function test_manual_instructions_put_the_gzip_rules_in_the_cache_location() {
		ob_start();
		wpsc_update_htaccess_form( false );
		$instructions = ob_get_clean();

		$this->assertStringContainsString( 'Rules must be added to ' . $this->root . '/super-cache/.htaccess too:', $instructions );
	}
}
