<?php
/**
 * Smoke tests for wp_cache_is_rejected().
 *
 * @package automattic/wp-super-cache
 */

// wp-cache-phase2.php is loaded by the smoke bootstrap (tests/php/bootstrap-smoke.php).

use PHPUnit\Framework\TestCase;

/**
 * @covers ::wp_cache_is_rejected
 */
class WpCacheIsRejectedTest extends TestCase {

	/**
	 * The rejected URL strings in place before each test.
	 *
	 * @var mixed
	 */
	private $saved_rejected_uri;

	/**
	 * Save the global setting so each test can set its own.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->saved_rejected_uri = $GLOBALS['cache_rejected_uri'] ?? null;
	}

	/**
	 * Restore the global setting.
	 */
	protected function tearDown(): void {
		$GLOBALS['cache_rejected_uri'] = $this->saved_rejected_uri;
		parent::tearDown();
	}

	/**
	 * The supercache directory is named after the lowercased path (see
	 * wpsc_normalize_uri_case()), so /Register/ and /register/ share one cache
	 * file. A rejected string has to match both, whatever case it is typed in.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function rejected_in_any_case(): array {
		return array(
			'lowercase rule, lowercase URL' => array( 'register', '/register/' ),
			'lowercase rule, uppercase URL' => array( 'register', '/Register/' ),
			'lowercase rule, mixed URL'     => array( 'register', '/REGISTER/' ),
			'uppercase rule, lowercase URL' => array( 'Register', '/register/' ),
			'regex rule, uppercase URL'     => array( '^/my-account/', '/My-Account/orders/' ),
		);
	}

	/**
	 * @dataProvider rejected_in_any_case
	 *
	 * @param string $rule A rejected URL string as entered in the settings.
	 * @param string $uri  The request URI.
	 */
	public function test_rejected_strings_match_regardless_of_case( string $rule, string $uri ): void {
		$GLOBALS['cache_rejected_uri'] = array( $rule );

		$this->assertTrue( wp_cache_is_rejected( $uri ) );
	}

	/**
	 * The built-in exclusions match in any case too.
	 *
	 * @return array<string, array{string}>
	 */
	public function auto_rejected_in_any_case(): array {
		return array(
			'wp-admin'           => array( '/wp-admin/options.php' ),
			'uppercase wp-admin' => array( '/WP-Admin/options.php' ),
			'uppercase xmlrpc'   => array( '/XMLRPC.php' ),
			'uppercase wp-app'   => array( '/WP-App.php' ),
		);
	}

	/**
	 * @dataProvider auto_rejected_in_any_case
	 *
	 * @param string $uri The request URI.
	 */
	public function test_auto_rejected_urls_match_regardless_of_case( string $uri ): void {
		$GLOBALS['cache_rejected_uri'] = array();

		$this->assertTrue( wp_cache_is_rejected( $uri ) );
	}

	/**
	 * Other URLs are still cached.
	 */
	public function test_other_urls_are_not_rejected(): void {
		$GLOBALS['cache_rejected_uri'] = array( 'register' );

		$this->assertFalse( wp_cache_is_rejected( '/about/' ) );
	}

	/**
	 * "~" is the pattern delimiter. A rule with one in it has to work whether
	 * or not the "~" is escaped.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function rules_with_a_tilde(): array {
		return array(
			'tilde'                    => array( '/~bob/', '/~bob/about/' ),
			'escaped tilde'            => array( '/\\~bob/', '/~bob/about/' ),
			'anchored rule with tilde' => array( '^/~bob/', '/~bob/' ),
			'two tildes'               => array( '~a~', '/x~a~y/' ),
		);
	}

	/**
	 * @dataProvider rules_with_a_tilde
	 *
	 * @param string $rule A rejected URL string as entered in the settings.
	 * @param string $uri  The request URI.
	 */
	public function test_rules_with_a_tilde_are_matched( string $rule, string $uri ): void {
		$GLOBALS['cache_rejected_uri'] = array( $rule );

		$this->assertTrue( wp_cache_is_rejected( $uri ) );
	}

	/**
	 * A rule with a "~" still only matches URLs that contain it.
	 */
	public function test_rule_with_a_tilde_does_not_match_other_urls(): void {
		$GLOBALS['cache_rejected_uri'] = array( '/~bob/' );

		$this->assertFalse( wp_cache_is_rejected( '/bob/' ) );
	}
}
