<?php
/**
 * Smoke tests for wpsc_is_url_rejected(): preload must reject the same pages a
 * live request rejects (#1140).
 *
 * @package automattic/wp-super-cache
 */

// wp-cache-phase2.php is loaded by the smoke bootstrap (tests/php/bootstrap-smoke.php).

use PHPUnit\Framework\TestCase;

/**
 * @covers ::wpsc_is_url_rejected
 */
class WpscIsUrlRejectedTest extends TestCase {

	/**
	 * Rejected strings before the test.
	 *
	 * @var mixed
	 */
	private $saved_rejected_uri;

	protected function setUp(): void {
		$this->saved_rejected_uri = $GLOBALS['cache_rejected_uri'] ?? null;
	}

	protected function tearDown(): void {
		$GLOBALS['cache_rejected_uri'] = $this->saved_rejected_uri;
	}

	/**
	 * A rule anchored to the start of the path rejects the full permalink, as
	 * it rejects the live request for that page. #1140: preload passed the
	 * whole URL, so `^/my-account/` never matched and preload cached the page.
	 */
	public function test_rule_anchored_to_the_path_rejects_the_permalink() {
		$GLOBALS['cache_rejected_uri'] = array( '^/my-account/' );

		$this->assertTrue( wpsc_is_url_rejected( 'https://example.com/my-account/' ) );
		$this->assertFalse( wpsc_is_url_rejected( 'https://example.com/shop/my-account/' ) );
	}

	/**
	 * A live request URI includes the query string, so rules written against it
	 * must still match a permalink that has one.
	 */
	public function test_rule_on_the_query_string_rejects_the_permalink() {
		$GLOBALS['cache_rejected_uri'] = array( '\?add-to-cart=' );

		$this->assertTrue( wpsc_is_url_rejected( 'https://example.com/shop/?add-to-cart=5' ) );
	}

	/**
	 * The host is not part of a live request URI, so a rule must not match it.
	 */
	public function test_rule_does_not_match_the_host() {
		$GLOBALS['cache_rejected_uri'] = array( 'example' );

		$this->assertFalse( wpsc_is_url_rejected( 'https://example.com/hello-world/' ) );
	}

	/**
	 * A URL with no path is the home page, which a live request sees as `/`.
	 */
	public function test_url_without_a_path_is_the_home_page() {
		$GLOBALS['cache_rejected_uri'] = array( '^/$' );

		$this->assertTrue( wpsc_is_url_rejected( 'https://example.com' ) );
	}
}
