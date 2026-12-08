<?php
/**
 * Smoke tests for wpsc_cache_write_blocker().
 *
 * A cache file is looked up by a normalized form of the request, but WordPress
 * renders the request as sent. When the two differ, one request could write a
 * file that visitors of a different URL are later served (cache poisoning).
 *
 * @package automattic/wp-super-cache
 */

// wp-cache-phase2.php is loaded by the smoke bootstrap (tests/php/bootstrap-smoke.php).

use PHPUnit\Framework\TestCase;

/**
 * @covers ::wpsc_cache_write_blocker
 */
class WpscCacheWriteBlockerTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['wpsc_ignore_tracking_parameters'], $GLOBALS['wpsc_tracking_parameters'] );
		$_GET = array();
		unset( $_SERVER['REQUEST_URI'] );
	}

	/**
	 * Request URIs that must keep being cached.
	 *
	 * @return array<string, array{string}>
	 */
	public function canonical_uris(): array {
		return array(
			'page'                           => array( '/foo/' ),
			'home page'                      => array( '/' ),
			'query string'                   => array( '/?s=foo' ),
			'subdirectory install'           => array( '/blog/foo/' ),
			'percent-encoded non-ASCII slug' => array( '/%E2%80%A6/' ),
			// WordPress writes slug escapes in lowercase, and links are followed as written.
			'lowercase percent escapes'      => array( '/category/%d2%b1lytau/' ),
			// Installs in /Blog/ and bases like /News/ are supported (#1081). The
			// folder is lowercased, and WordPress routes paths case-insensitively.
			'uppercase install folder'       => array( '/Blog/foo/' ),
			'uppercase permalink base'       => array( '/News/hello-world/' ),
			'segment starting with a dot'    => array( '/.well-known/foo/' ),
			// Sites without mod_rewrite. These write legacy files only.
			'index.php permalink'            => array( '/index.php/foo/' ),
			'index.php in the query'         => array( '/?s=a/index.phpb' ),
			'index.php and parentheses'      => array( '/index.php/search/x()/' ),
		);
	}

	/**
	 * The supercache folder drops "index.php", so /index.php/foo/ would share the
	 * folder of /foo/. Those URIs use only legacy files, keyed by the whole URI.
	 */
	public function test_index_php_uris_may_not_use_supercache(): void {
		$this->assertFalse( wpsc_uri_may_use_supercache( '/index.php/foo/' ) );
		$this->assertFalse( wpsc_uri_may_use_supercache( '/index.php' ) );
		// The folder is lowercased before "index.php" is dropped.
		$this->assertFalse( wpsc_uri_may_use_supercache( '/Index.php/foo/' ) );
		$this->assertTrue( wpsc_uri_may_use_supercache( '/foo/' ) );
		// Only the path names the folder.
		$this->assertTrue( wpsc_uri_may_use_supercache( '/foo/?r=/index.php' ) );
	}

	/**
	 * Sanitizing encodes [ and ] in the query, as in WooCommerce filters
	 * (?filter[color]=red). PHP decodes both forms into the same $_GET, so the
	 * page is the same and the request may still write.
	 */
	public function test_brackets_encoded_by_sanitizing_still_write(): void {
		$uri = '/shop/?filter[color]=red&tags[]=a';
		$this->assertSame( '', wpsc_cache_write_blocker( $uri, $uri, '/shop/?filter%5Bcolor%5D=red&tags%5B%5D=a' ) );
	}

	/**
	 * @dataProvider canonical_uris
	 *
	 * @param string $uri Request URI.
	 */
	public function test_canonical_uris_may_write( string $uri ): void {
		$this->assertSame( '', wpsc_cache_write_blocker( $uri, $uri, $uri ) );
	}

	/**
	 * Request URIs whose cache file would be served for a different URL, and
	 * the rule that has to catch each one.
	 *
	 * @return array<string, array{string, string, string, string}>
	 */
	public function colliding_uris(): array {
		return array(
			// Cut from the cache key and folder, but WordPress routes on it.
			'fragment in the path'      => array( '/#/feed/', '/#/feed/', '/#/feed/', 'fragment' ),
			// The supercache folder drops "index.php" that doesn't follow a slash too.
			'index.php inside a slug'   => array( '/fooindex.php/', '/fooindex.php/', '/fooindex.php/', 'path' ),
			// /index.php in the query doesn't change the folder, so the path is still checked.
			'index.php only in a query' => array( '/foo()/?r=/index.php', '/foo()/?r=/index.php', '/foo()/?r=/index.php', 'path' ),
			// esc_url_raw() removed the newline, so the key is the one for ?feed=rss2.
			'URI changed by sanitizing' => array( "/?feed\n=rss2", "/?feed\n=rss2", '/?feed=rss2', 'sanitized' ),
			// Only query brackets are known to render the same page when encoded.
			'brackets in the path'      => array( '/a[b]/', '/a[b]/', '/a%5Bb%5D/', 'sanitized' ),
			// The supercache folder strips or folds these.
			'parentheses in the path'   => array( '/search/x()/', '/search/x()/', '/search/x()/', 'path' ),
			'quote in the path'         => array( "/search/x'/", "/search/x'/", "/search/x'/", 'path' ),
			'backslash in the path'     => array( '/search/x\\/', '/search/x\\/', '/search/x\\/', 'path' ),
			'dot-dot in the path'       => array( '/search/x../', '/search/x../', '/search/x../', 'path' ),
			'space in the path'         => array( '/search/x /', '/search/x /', '/search/x /', 'path' ),
			'double slash in the path'  => array( '/search//x/', '/search//x/', '/search//x/', 'path' ),
			// The folder for /search/foo/./ resolves to /search/foo/.
			'dot segment'               => array( '/search/foo/./', '/search/foo/./', '/search/foo/./', 'path' ),
			'dot segment at the start'  => array( '/./foo/', '/./foo/', '/./foo/', 'path' ),
			'trailing dot segment'      => array( '/search/foo/.', '/search/foo/.', '/search/foo/.', 'path' ),
		);
	}

	/**
	 * @dataProvider colliding_uris
	 *
	 * @param string $raw_uri    Request URI as received.
	 * @param string $uri        Request URI after tracking parameters are removed.
	 * @param string $stored_uri Request URI the cache key and folder are built from.
	 * @param string $rule       The rule that must refuse it.
	 */
	public function test_uris_that_would_share_another_urls_cache_file_may_not_write( string $raw_uri, string $uri, string $stored_uri, string $rule ): void {
		$this->assertSame( $rule, wpsc_cache_write_blocker( $raw_uri, $uri, $stored_uri ) );
	}

	/**
	 * Removing tracking parameters rebuilds the URI from its path and query,
	 * which drops a fragment. The fragment check has to see the URI as received.
	 */
	public function test_a_fragment_is_refused_when_tracking_removal_drops_it(): void {
		$GLOBALS['wpsc_ignore_tracking_parameters'] = 1;
		$GLOBALS['wpsc_tracking_parameters']        = array( 'utm_source' );
		$raw_uri                                    = '/search/evil#/';
		$_SERVER['REQUEST_URI']                     = $raw_uri;

		$uri = wpsc_remove_tracking_params_from_uri( $raw_uri );

		$this->assertSame( 'fragment', wpsc_cache_write_blocker( $raw_uri, $uri, $uri ) );
	}

	/** Removing tracking parameters is not a reason to refuse the write. */
	public function test_removed_tracking_parameters_still_write(): void {
		$GLOBALS['wpsc_ignore_tracking_parameters'] = 1;
		$GLOBALS['wpsc_tracking_parameters']        = array( 'utm_source' );
		$raw_uri                                    = '/foo/?utm_source=x';
		$_SERVER['REQUEST_URI']                     = $raw_uri;
		$_GET                                       = array( 'utm_source' => 'x' );

		$uri = wpsc_remove_tracking_params_from_uri( $raw_uri );

		$this->assertSame( '', wpsc_cache_write_blocker( $raw_uri, $uri, $uri ) );
	}
}
