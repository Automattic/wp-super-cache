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
	 * The rejected URL strings before the test.
	 *
	 * @var mixed
	 */
	private $saved_rejected_uri;

	protected function setUp(): void {
		parent::setUp();
		$this->saved_rejected_uri = $GLOBALS['cache_rejected_uri'] ?? null;
	}

	/**
	 * Restores the rejected URL strings.
	 */
	protected function tearDown(): void {
		$GLOBALS['cache_rejected_uri'] = $this->saved_rejected_uri;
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

	/** A rule with a ~ doesn't reject other URIs. */
	public function test_does_not_reject_other_uri(): void {
		$GLOBALS['cache_rejected_uri'] = array( '/~bob/' );
		$this->assertFalse( wp_cache_is_rejected( '/~alice/' ) );
	}
}
