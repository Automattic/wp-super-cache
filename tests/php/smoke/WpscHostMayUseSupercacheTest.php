<?php
/**
 * Smoke tests for wpsc_host_may_use_supercache().
 *
 * @package automattic/wp-super-cache
 */

// wp-cache-phase2.php is loaded by the smoke bootstrap (tests/php/bootstrap-smoke.php).

use PHPUnit\Framework\TestCase;

/**
 * @covers ::wpsc_host_may_use_supercache
 */
class WpscHostMayUseSupercacheTest extends TestCase {

	/**
	 * The supercache folder is named after the Host with the port cut off, and
	 * the Host can't be trusted to say which port is the real one. So only a
	 * Host without a port shares supercache files; the rest use the wp-cache
	 * files, whose key keeps the whole Host.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public function hosts(): array {
		return array(
			'hostname'              => array( 'example.com', true ),
			'IPv4'                  => array( '127.0.0.1', true ),
			'non-default port'      => array( 'example.com:8080', false ),
			'explicit default port' => array( 'example.com:443', false ),
			'IPv6 literal'          => array( '[2001:db8::1]', false ),
		);
	}

	/**
	 * @dataProvider hosts
	 *
	 * @param string $host     Host header, lowercased.
	 * @param bool   $expected Whether the request may read and write supercache files.
	 */
	public function test_only_a_host_without_a_port_shares_supercache_files( string $host, bool $expected ): void {
		$this->assertSame( $expected, wpsc_host_may_use_supercache( $host, 0 ) );
	}

	/**
	 * A site served on a port names it in WPSC_SUPERCACHE_PORT. That port then
	 * replaces "no port" as the one that shares supercache files: a Host without
	 * the port names the same folder, so it must stay out too. IPv6 literals
	 * stay out because every one of them maps to the folder "[".
	 *
	 * @return array<string, array{string, bool}>
	 */
	public function hosts_when_a_port_is_set(): array {
		return array(
			'the set port'          => array( 'localhost:2022', true ),
			'no port'               => array( 'localhost', false ),
			'another port'          => array( 'localhost:9999', false ),
			'port with the set one' => array( 'localhost:12022', false ),
			'IPv6 with the set one' => array( '[2001:db8::1]:2022', false ),
		);
	}

	/**
	 * @dataProvider hosts_when_a_port_is_set
	 *
	 * @param string $host     Host header, lowercased.
	 * @param bool   $expected Whether the request may read and write supercache files.
	 */
	public function test_only_the_set_port_shares_supercache_files( string $host, bool $expected ): void {
		$this->assertSame( $expected, wpsc_host_may_use_supercache( $host, 2022 ) );
	}
}
