<?php
/**
 * Smoke tests for get_wp_cache_key().
 *
 * Exercises cache-key composition from the request globals/superglobals without a
 * WordPress runtime. The accept-header classification embedded in the key is
 * covered in depth by WpscParseAcceptHeaderTest; here we only assert the key
 * incorporates it.
 *
 * @package automattic/wp-super-cache
 */

// wp-cache-phase2.php is loaded by the smoke bootstrap (tests/php/bootstrap-smoke.php).

use PHPUnit\Framework\TestCase;

/**
 * @covers ::get_wp_cache_key
 */
class GetWpCacheKeyTest extends TestCase {

	protected function setUp(): void {
		// Globals get_wp_cache_key() (and its helpers) read; all must be defined
		// to satisfy the suite's failOnWarning policy.
		$GLOBALS['WPSC_HTTP_HOST']          = 'example.com';
		$GLOBALS['wp_cache_request_uri']    = '/from-global/';
		$GLOBALS['wp_cache_gzip_encoding']  = '';
		$GLOBALS['wp_cache_mobile_enabled'] = false;

		unset( $_SERVER['SERVER_PORT'], $_SERVER['HTTP_ACCEPT'] );
		$_COOKIE = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpsc_unsanitized_request_uri'] );
	}

	/**
	 * Phase 1 looks a page up before wp_cache_postload() runs esc_url_raw() on
	 * the request URI, and the page is written after. Both have to use the same
	 * key, or a URL that esc_url_raw() changes, like ?filter[color]=red, is
	 * written but never served.
	 */
	public function test_key_is_the_same_before_and_after_the_uri_is_sanitized(): void {
		$GLOBALS['wp_cache_request_uri']         = '/?filter[color]=red';
		$GLOBALS['wpsc_unsanitized_request_uri'] = '/?filter[color]=red';
		$lookup_key                              = get_wp_cache_key();

		$GLOBALS['wp_cache_request_uri'] = '/?filter%5Bcolor%5D=red';

		$this->assertSame( $lookup_key, get_wp_cache_key() );
	}

	/** With no URL argument the request-uri global is used. */
	public function test_uses_request_uri_global_when_no_url(): void {
		$key = get_wp_cache_key();

		$this->assertStringContainsString( 'example.com', $key );
		$this->assertStringContainsString( '/from-global/', $key );
	}

	/** An explicit URL argument overrides the request-uri global. */
	public function test_explicit_url_overrides_global(): void {
		$key = get_wp_cache_key( '/explicit/page/' );

		$this->assertStringContainsString( '/explicit/page/', $key );
		$this->assertStringNotContainsString( '/from-global/', $key );
	}

	/**
	 * A URI with /index.php in it writes a legacy file, so it must be keyed as
	 * sent: folding it into another URI's key would let it replace that page.
	 */
	public function test_index_php_uri_does_not_share_another_uris_key(): void {
		$this->assertNotSame( get_wp_cache_key( '/' ), get_wp_cache_key( '/index.php' ) );
		$this->assertNotSame( get_wp_cache_key( '/?p=1' ), get_wp_cache_key( '/index.php?p=1' ) );
	}

	/** A URL fragment is stripped before the key is built. */
	public function test_fragment_is_stripped(): void {
		$key = get_wp_cache_key( '/page/#section' );

		$this->assertStringNotContainsString( '#section', $key );
		$this->assertStringContainsString( '/page/', $key );
	}

	/** The key always embeds the accept-header classification. */
	public function test_key_includes_accept_classification(): void {
		$this->assertStringContainsString( '-' . wpsc_get_accept_header(), get_wp_cache_key( '/x/' ) );
	}

	/** The key is deterministic for identical request state. */
	public function test_key_is_deterministic(): void {
		$this->assertSame( get_wp_cache_key( '/stable/' ), get_wp_cache_key( '/stable/' ) );
	}
}
