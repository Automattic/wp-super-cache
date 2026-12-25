<?php
/**
 * Tests that get_supercache_dir() strips only the port from the home URL.
 *
 * The write side, get_current_url_supercache_dir(), drops the port from the host
 * and then appends the request URI, so a page on http://localhost:8888/blog is
 * written under supercache/localhost/blog/. The directory the deletion paths
 * start from has to keep the /blog segment too, or they look in
 * supercache/localhost/ and miss every page.
 *
 * Integration tier: get_supercache_dir() reads the home option.
 *
 * @package automattic/wp-super-cache
 */
class SupercacheDirPortTest extends WP_UnitTestCase {

	use Wpsc_Cache_Fixture;

	public function set_up() {
		parent::set_up();

		$this->override_globals(
			array(
				'cache_path' => '/tmp/wpsc-supercache-dir-port-test/',
			)
		);
	}

	public function tear_down() {
		$this->restore_globals();
		parent::tear_down();
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public function home_url_provider() {
		return array(
			'port and subdirectory' => array( 'http://localhost:8888/blog', 'localhost/blog/' ),
			'port, nested path'     => array( 'https://Example.org:8443/a/b', 'example.org/a/b/' ),
			'port only'             => array( 'http://localhost:8888', 'localhost/' ),
			'subdirectory only'     => array( 'http://example.org/blog', 'example.org/blog/' ),
			'plain host'            => array( 'http://example.org', 'example.org/' ),
		);
	}

	/**
	 * @dataProvider home_url_provider
	 *
	 * @param string $home     Value of the home option.
	 * @param string $expected Expected path below supercache/.
	 */
	public function test_only_the_port_is_removed( $home, $expected ) {
		update_option( 'home', $home );

		$this->assertSame( '/tmp/wpsc-supercache-dir-port-test/supercache/' . $expected, get_supercache_dir() );
	}
}
