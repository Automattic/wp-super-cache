<?php
/**
 * Smoke tests for wpsc_get_request_uri_of_url().
 *
 * @package automattic/wp-super-cache
 */

// wp-cache-phase2.php is loaded by the smoke bootstrap (tests/php/bootstrap-smoke.php).

use PHPUnit\Framework\TestCase;

/**
 * @covers ::wpsc_get_request_uri_of_url
 */
class WpscGetRequestUriOfUrlTest extends TestCase {

	/**
	 * Restores the rejected URL strings.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['cache_rejected_uri'] );
		parent::tearDown();
	}

	/**
	 * URLs and the request URI they are requested with.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function urls(): array {
		return array(
			'path'               => array( 'https://example.com/my-account/', '/my-account/' ),
			'path and query'     => array( 'https://example.com/?p=12', '/?p=12' ),
			'home without slash' => array( 'https://example.com', '/' ),
			'subdirectory'       => array( 'https://example.com/blog/my-account/', '/blog/my-account/' ),
			'fragment dropped'   => array( 'https://example.com/post/#comments', '/post/' ),
			'port'               => array( 'http://localhost:8080/post/', '/post/' ),
		);
	}

	/**
	 * @dataProvider urls
	 *
	 * @param string $url A URL.
	 * @param string $uri The request URI.
	 */
	public function test_returns_path_and_query( string $url, string $uri ): void {
		$this->assertSame( $uri, wpsc_get_request_uri_of_url( $url ) );
	}

	public function test_anchored_rule_rejects_a_permalink_as_it_does_a_request(): void {
		$GLOBALS['cache_rejected_uri'] = array( '^/my-account/' );

		$this->assertTrue( wp_cache_is_rejected( '/my-account/' ) );
		$this->assertTrue( wp_cache_is_rejected( wpsc_get_request_uri_of_url( 'https://example.com/my-account/' ) ) );
		$this->assertFalse( wp_cache_is_rejected( wpsc_get_request_uri_of_url( 'https://example.com/shop/my-account/' ) ) );
	}
}
