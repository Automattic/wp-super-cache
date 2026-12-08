<?php
/**
 * Smoke tests for scossdl_off_filter(), the CDN URL rewriter.
 *
 * A long run of dot-separated text after the site URL, with no closing quote or
 * parenthesis, exhausts PCRE's backtrack limit. preg_replace_callback() then
 * returns null, and that null became the page: visitors got an empty response
 * until the text was removed.
 *
 * @package automattic/wp-super-cache
 */

use PHPUnit\Framework\TestCase;

// Keep the file's top-level code from hooking into WordPress, which isn't loaded here.
$ossdlcdn = 0; // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- read by ossdl-cdn.php.
require_once dirname( __DIR__, 3 ) . '/ossdl-cdn.php';

/**
 * @covers ::scossdl_off_filter
 */
class ScossdlOffFilterTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['ossdl_off_blog_url']     = 'https://example.com';
		$GLOBALS['ossdl_off_cdn_url']      = 'https://cdn.example.com';
		$GLOBALS['ossdl_off_include_dirs'] = array( 'wp-content', 'wp-includes' );
		$GLOBALS['ossdl_off_excludes']     = array();
		$GLOBALS['ossdl_arr_of_cnames']    = array();
		$GLOBALS['ossdl_https']            = 0;
	}

	/** Asset URLs on the site are pointed at the CDN. */
	public function test_asset_urls_are_rewritten_to_the_cdn(): void {
		$page = '<img src="https://example.com/wp-content/uploads/a.jpg">';

		$this->assertSame(
			'<img src="https://cdn.example.com/wp-content/uploads/a.jpg">',
			scossdl_off_filter( $page )
		);
	}

	/** Text the rewriter can't get through leaves the page as it was, not empty. */
	public function test_a_page_the_regex_cannot_finish_is_returned_unchanged(): void {
		$page = '<p>(https://example.com/' . str_repeat( 'a.', 5000 ) . '</p>'
			. '<img src="https://example.com/wp-content/uploads/a.jpg">';

		$this->assertSame( $page, scossdl_off_filter( $page ) );
	}
}
