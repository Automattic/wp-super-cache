<?php
/**
 * The wp-env loopback fix (tests/dev/mu-plugins/wpsc-loopback-fix.php) must
 * follow the site's own port. A second checkout runs on other ports, set in
 * .wp-env.override.json, and its preloader, WP-Cron and REST loopbacks broke
 * when the fix only handled http://localhost:8888.
 *
 * The mu-plugins folder is mapped into the wp-env test site, so WordPress loads
 * the real filter here. The test site's WP_HOME is http://localhost:<port>,
 * 8889 or an override, never the development site's 8888.
 *
 * @package automattic/wp-super-cache
 */
class DevLoopbackFixTest extends WP_UnitTestCase {

	/**
	 * Requests that reached the HTTP transport stand-in, as [ url, args ].
	 *
	 * @var array
	 */
	private $sent = array();

	public function set_up() {
		parent::set_up();
		$this->sent = array();

		// Runs after the loopback fix (priority 10), so it sees only what the
		// fix lets through or sends itself, and stops anything going out. A
		// request the fix already answered arrives with $preempt set; pass it on.
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) {
				if ( false !== $preempt ) {
					return $preempt;
				}
				$this->sent[] = array( $url, $args );
				return array(
					'headers'  => array(),
					'body'     => '',
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
				);
			},
			20,
			3
		);
	}

	public function test_loopback_to_the_sites_own_port_goes_to_the_wordpress_container() {
		$port = wp_parse_url( home_url(), PHP_URL_PORT );
		$this->assertNotEmpty( $port, 'The wp-env test site should have a port in WP_HOME.' );
		$this->assertNotSame( 8888, $port, 'Run this on the test site, not on 8888.' );

		wp_remote_get( "http://localhost:$port/wp-cron.php?doing_wp_cron" );

		$this->assertCount( 1, $this->sent );
		$this->assertSame( 'http://wordpress/wp-cron.php?doing_wp_cron', $this->sent[0][0] );
		$this->assertSame( "localhost:$port", $this->sent[0][1]['headers']['Host'] );
	}

	public function test_requests_to_other_origins_are_left_alone() {
		$other_port = wp_parse_url( home_url(), PHP_URL_PORT ) + 1;

		wp_remote_get( "http://localhost:$other_port/" );
		wp_remote_get( 'https://example.com/' );

		$this->assertSame( "http://localhost:$other_port/", $this->sent[0][0] );
		$this->assertSame( 'https://example.com/', $this->sent[1][0] );
	}
}
