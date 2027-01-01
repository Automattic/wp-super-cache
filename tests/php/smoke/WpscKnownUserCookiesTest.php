<?php
/**
 * Tests for wpsc_get_known_user_cookies() and the checks built from it.
 *
 * @package automattic/wp-super-cache
 */

// wp-cache-phase2.php is loaded by the smoke bootstrap (tests/php/bootstrap-smoke.php).

use PHPUnit\Framework\TestCase;

/**
 * Every test runs in its own process: wpsc_get_auth_cookies() keeps its result
 * in a static, and COOKIEHASH and LOGGED_IN_COOKIE are process-wide constants.
 *
 * @covers ::wpsc_get_known_user_cookies
 * @covers ::wpsc_get_auth_cookie_values
 * @covers ::wpsc_get_auth_cookies
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class WpscKnownUserCookiesTest extends TestCase {

	/**
	 * The cache key and the known-user check must agree on every cookie in the
	 * list. Otherwise a visitor with a cookie only the cache key sees is still
	 * served cached pages with "Don't cache pages for known users" on, and one
	 * with a cookie only the known-user check sees gets the anonymous page.
	 *
	 * @dataProvider provide_known_user_cookies
	 *
	 * @param string $role        The cookie's key in wpsc_get_known_user_cookies().
	 * @param string $prefix      The cookie's prefix.
	 * @param bool   $define_hash Whether to define COOKIEHASH and LOGGED_IN_COOKIE, as
	 *                            WordPress does. advanced-cache.php runs without them.
	 */
	public function test_cache_key_and_known_user_check_agree( string $role, string $prefix, bool $define_hash ): void {
		if ( $define_hash ) {
			define( 'COOKIEHASH', 'abc123' );
			define( 'LOGGED_IN_COOKIE', 'wordpress_logged_in_abc123' );
		}
		$_COOKIE = array( $prefix . 'abc123' => 'value' );

		$this->assertSame( 'value,', wpsc_get_auth_cookie_values( $_COOKIE ), 'the cache key includes it' );
		$this->assertSame( array( $role => $prefix . 'abc123' ), wpsc_get_auth_cookies(), 'it marks a known user' );
	}

	/**
	 * Every cookie in the list, with and without the WordPress cookie constants.
	 *
	 * @return array<string,array{string,string,bool}>
	 */
	public function provide_known_user_cookies(): array {
		$cases = array();
		foreach ( wpsc_get_known_user_cookies() as $role => $cookie ) {
			$cases[ "$role, WordPress loaded" ]   = array( $role, $cookie['prefix'], true );
			$cases[ "$role, advanced-cache.php" ] = array( $role, $cookie['prefix'], false );
		}
		return $cases;
	}
}
