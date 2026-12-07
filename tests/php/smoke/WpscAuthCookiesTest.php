<?php
/**
 * Tests for wpsc_get_auth_cookies().
 *
 * @package automattic/wp-super-cache
 */

// wp-cache-phase2.php is loaded by the smoke bootstrap (tests/php/bootstrap-smoke.php).

use PHPUnit\Framework\TestCase;

/**
 * Every test runs in its own process: the function keeps its result in a
 * static, and COOKIEHASH is a process-wide constant.
 *
 * @covers ::wpsc_get_auth_cookies
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class WpscAuthCookiesTest extends TestCase {

	/**
	 * A commenter who left the name blank holds only the email or URL cookie,
	 * and WordPress pre-fills the comment form from it. It must mark them as a
	 * known user, so "Don't cache pages for known users" skips them and "Make
	 * known users anonymous" strips the cookie.
	 *
	 * @dataProvider provide_commenter_detail_cookies
	 *
	 * @param string $name       Cookie name.
	 * @param string $cookiehash COOKIEHASH to define, or '' for none, as in advanced-cache.php.
	 */
	public function test_commenter_detail_cookie_marks_known_user( string $name, string $cookiehash ): void {
		if ( '' !== $cookiehash ) {
			define( 'COOKIEHASH', $cookiehash );
		}
		$_COOKIE = array( $name => 'a@example.com' );

		$this->assertContains( $name, wpsc_get_auth_cookies() );
	}

	/**
	 * The cookies WordPress sets for a commenter besides the name, with and
	 * without COOKIEHASH defined.
	 *
	 * @return array<string,array{string,string}>
	 */
	public function provide_commenter_detail_cookies(): array {
		return array(
			'email, hash defined' => array( 'comment_author_email_abc123', 'abc123' ),
			'url, hash defined'   => array( 'comment_author_url_abc123', 'abc123' ),
			'email, no hash'      => array( 'comment_author_email_abc123', '' ),
			'url, no hash'        => array( 'comment_author_url_abc123', '' ),
		);
	}
}
