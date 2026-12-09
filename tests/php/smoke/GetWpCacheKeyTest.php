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

	/** Requests with and without gzip never share a key. */
	public function test_gzip_and_plain_requests_do_not_share_a_key(): void {
		$GLOBALS['wp_cache_gzip_encoding'] = 'gzip';
		$gzip_key                          = get_wp_cache_key( '/?s=foo' );

		$GLOBALS['wp_cache_gzip_encoding'] = '';
		$this->assertNotSame( $gzip_key, get_wp_cache_key( '/?s=foogzip' ) );
	}

	/**
	 * The newline added to an ambiguous URI can't be produced by a URI that
	 * already ends in one.
	 */
	public function test_trailing_newline_does_not_share_a_key(): void {
		$this->assertNotSame( get_wp_cache_key( '/?s=foogzip' ), get_wp_cache_key( "/?s=foogzip\n" ) );
	}

	/**
	 * Headers a mobile visitor can use to name their device profile.
	 *
	 * @return array<string, array{string}>
	 */
	public function profile_headers(): array {
		return array(
			'X-Wap-Profile' => array( 'HTTP_X_WAP_PROFILE' ),
			'Profile'       => array( 'HTTP_PROFILE' ),
		);
	}

	/**
	 * The profile header a mobile visitor sends can't make their key the
	 * same as another visitor's.
	 *
	 * @runInSeparateProcess
	 * @dataProvider profile_headers
	 *
	 * @param string $header Profile header as it appears in $_SERVER.
	 */
	public function test_mobile_profile_header_does_not_share_a_key( string $header ): void {
		$GLOBALS['wp_cache_mobile_enabled']  = true;
		$GLOBALS['wp_cache_mobile_browsers'] = 'iphone';
		$_SERVER['HTTP_USER_AGENT']          = 'Desktop';

		$GLOBALS['wp_cache_gzip_encoding'] = 'gzip';
		$gzip_key                          = get_wp_cache_key( '/?s=foo-text/html-' );

		$GLOBALS['wp_cache_gzip_encoding'] = '';
		$_SERVER[ $header ]                = 'gzip-text/html';
		$this->assertNotSame( $gzip_key, get_wp_cache_key( '/?s=foo' ) );
	}

	/**
	 * A commenter's cookie hash is guessable from their name, so a request
	 * without cookies must not get the commenter's key by appending it.
	 *
	 * @runInSeparateProcess
	 */
	public function test_commenter_and_cookieless_requests_do_not_share_a_key(): void {
		$cookieless_key = get_wp_cache_key( '/?s=foo' . md5( 'Alice,' ) );

		$_COOKIE = array( 'comment_author_x' => 'Alice' );
		$this->assertNotSame( $cookieless_key, get_wp_cache_key( '/?s=foo' ) );
	}

	/**
	 * Existing cache files must keep being found after an update.
	 *
	 * @runInSeparateProcess
	 */
	public function test_keys_for_other_uris_do_not_change(): void {
		$this->assertSame( 'example.com0/foo/-text/html', get_wp_cache_key( '/foo/' ) );

		$GLOBALS['wp_cache_gzip_encoding'] = 'gzip';
		$this->assertSame( 'example.com0/foo/gzip-text/html', get_wp_cache_key( '/foo/' ) );
		$this->assertSame( 'example.com0/?s=foogzipgzip-text/html', get_wp_cache_key( '/?s=foogzip' ) );
		$token = md5( 'token' );
		$this->assertSame( "example.com0/dl/?t={$token}gzip-text/html", get_wp_cache_key( "/dl/?t={$token}" ) );

		$_COOKIE = array( 'comment_author_x' => 'Alice' );
		$this->assertSame( 'example.com0/foo/gzip' . md5( 'Alice,' ) . '-text/html', get_wp_cache_key( '/foo/' ) );
	}

	/**
	 * Existing cache files for JSON, mobile and non-default port requests must
	 * keep being found too.
	 *
	 * @runInSeparateProcess
	 */
	public function test_keys_for_json_mobile_and_port_requests_do_not_change(): void {
		$_SERVER['SERVER_PORT']              = '8080';
		$_SERVER['HTTP_ACCEPT']              = 'application/json';
		$GLOBALS['wp_cache_mobile_enabled']  = true;
		$GLOBALS['wp_cache_mobile_browsers'] = 'iphone';
		$_SERVER['HTTP_USER_AGENT']          = 'iPhone';

		$this->assertSame( 'example.com8080/foo/-application/json-application/json-mobile', get_wp_cache_key( '/foo/' ) );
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
