<?php
/**
 * Smoke tests for wp_cache_is_rejected() and wpsc_escape_tilde_delimiter().
 *
 * @package automattic/wp-super-cache
 */

// wp-cache-phase2.php is loaded by the smoke bootstrap (tests/php/bootstrap-smoke.php).

use PHPUnit\Framework\TestCase;

/**
 * @covers ::wp_cache_is_rejected
 * @covers ::wpsc_escape_tilde_delimiter
 */
class WpCacheIsRejectedTest extends TestCase {

	/**
	 * Restores the rejected URL strings.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['cache_rejected_uri'] );
		parent::tearDown();
	}

	/**
	 * Rejected URL strings and URIs they reject.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function rejected(): array {
		return array(
			'plain path'                    => array( '/my-account/', '/my-account/' ),
			'anchored path'                 => array( '^/my-account/', '/my-account/orders/' ),
			'tilde in path'                 => array( '/~bob/', '/~bob/page/' ),
			'escaped tilde'                 => array( '/\~bob/', '/~bob/page/' ),
			'tilde after escaped backslash' => array( '\\\\~', '\\~' ),
		);
	}

	/**
	 * @dataProvider rejected
	 *
	 * @param string $expr A rejected URL string.
	 * @param string $uri  A request URI.
	 */
	public function test_rejects_matching_uri( string $expr, string $uri ): void {
		$GLOBALS['cache_rejected_uri'] = array( $expr );
		$this->assertTrue( wp_cache_is_rejected( $uri ) );
	}

	public function test_does_not_reject_other_uri(): void {
		$GLOBALS['cache_rejected_uri'] = array( '/~bob/' );
		$this->assertFalse( wp_cache_is_rejected( '/~alice/' ) );
	}

	public function test_escapes_only_unescaped_tildes(): void {
		$this->assertSame( '/\~bob/', wpsc_escape_tilde_delimiter( '/~bob/' ) );
		$this->assertSame( '/\~bob/', wpsc_escape_tilde_delimiter( '/\~bob/' ) );
		$this->assertSame( '\\\\\~', wpsc_escape_tilde_delimiter( '\\\\~' ) );
		$this->assertSame( '/no-tilde/', wpsc_escape_tilde_delimiter( '/no-tilde/' ) );
	}
}
