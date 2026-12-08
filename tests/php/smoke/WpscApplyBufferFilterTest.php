<?php
/**
 * Smoke tests for wpsc_apply_buffer_filter().
 *
 * The page buffer passes through wp_cache_ob_callback_filter and
 * wpsupercache_buffer before it is sent and cached. A callback that failed and
 * returned null or an empty string used to replace the page, so visitors got a
 * blank response. A broken callback must not blank the page.
 *
 * @package automattic/wp-super-cache
 */

// wp-cache-phase2.php is loaded by the smoke bootstrap (tests/php/bootstrap-smoke.php).

use PHPUnit\Framework\TestCase;

/**
 * @covers ::wpsc_apply_buffer_filter
 */
class WpscApplyBufferFilterTest extends TestCase {

	const HOOK = 'wpsc_test_buffer_hook';

	protected function tearDown(): void {
		remove_all_filters( self::HOOK );
	}

	/** A callback's changes reach the page. */
	public function test_a_callback_can_change_the_page(): void {
		add_filter(
			self::HOOK,
			function ( $buffer ) {
				return str_replace( 'old', 'new', $buffer );
			}
		);

		$this->assertSame( '<p>new</p>', wpsc_apply_buffer_filter( self::HOOK, '<p>old</p>' ) );
	}

	/**
	 * A callback that returns nothing usable leaves the page as it was.
	 *
	 * @dataProvider unusable_results
	 *
	 * @param mixed $result What the broken callback returns.
	 */
	public function test_a_callback_cannot_blank_the_page( $result ): void {
		add_filter(
			self::HOOK,
			function () use ( $result ) {
				return $result;
			}
		);

		$this->assertSame( '<p>page</p>', wpsc_apply_buffer_filter( self::HOOK, '<p>page</p>' ) );
	}

	/**
	 * Results a failed callback returns.
	 *
	 * @return array
	 */
	public function unusable_results(): array {
		return array(
			'null'         => array( null ),
			'empty string' => array( '' ),
			'false'        => array( false ),
		);
	}
}
