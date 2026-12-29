<?php
/**
 * Tests for wp_supercache_cache_for_admins().
 *
 * @package automattic/wp-super-cache
 */

// wp-cache-phase2.php is loaded by the smoke bootstrap (tests/php/bootstrap-smoke.php).

use PHPUnit\Framework\TestCase;

/**
 * Every test runs in its own process: wpsc_is_backend() and
 * wpsc_get_auth_cookies() keep their results in statics.
 *
 * @covers ::wp_supercache_cache_for_admins
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class WpSupercacheCacheForAdminsTest extends TestCase {

	private const LOGIN_COOKIE = 'wordpress_logged_in_abc123';

	protected function setUp(): void {
		$_SERVER['PHP_SELF']       = '/index.php';
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI']    = '/';
		$_COOKIE                   = array( self::LOGIN_COOKIE => 'admin' );
		$_GET                      = array();
	}

	public function test_login_cookie_is_removed_from_a_normal_page(): void {
		wp_supercache_cache_for_admins();

		$this->assertArrayNotHasKey( self::LOGIN_COOKIE, $_COOKIE );
	}

	/**
	 * WordPress needs the login to show a draft or an unpublished customization.
	 *
	 * @dataProvider provide_previews
	 *
	 * @param array<string,string> $get Query parameters.
	 */
	public function test_login_cookie_is_kept_on_a_preview( array $get ): void {
		$_GET = $get;

		wp_supercache_cache_for_admins();

		$this->assertArrayHasKey( self::LOGIN_COOKIE, $_COOKIE );
	}

	/**
	 * Preview requests.
	 *
	 * @return array<string,array{array<string,string>}>
	 */
	public function provide_previews(): array {
		return array(
			'draft'      => array(
				array(
					'p'       => '5',
					'preview' => 'true',
				),
			),
			'customizer' => array( array( 'customize_changeset_uuid' => '00000000-0000-4000-8000-000000000000' ) ),
		);
	}
}
