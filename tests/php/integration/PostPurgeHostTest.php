<?php
/**
 * A post's cached page is cleared under the site's home host, whatever host the
 * request that changed the post came in on.
 *
 * Visitors' pages are cached under the host they asked for, normally the home
 * host. The post purge built its directory from the current request's Host, so
 * an edit made on another host (www vs the bare domain, a separate admin domain,
 * the cron loopback to site_url()) cleared a directory nobody was served from,
 * and visitors kept the old page until garbage collection. Copies cached under
 * the request's own host are still cleared too.
 *
 * Integration tier: needs posts, permalinks and a real filesystem.
 *
 * @package automattic/wp-super-cache
 */
class PostPurgeHostTest extends WP_UnitTestCase {

	use Wpsc_Cache_Fixture;

	/** The editor's host, different from the test site's home host. */
	const OTHER_HOST = 'www.example.org';

	/**
	 * Fixture directories created by cache_page(), removed in tear_down().
	 *
	 * @var string[]
	 */
	private $created_dirs = array();

	public static function set_up_before_class() {
		parent::set_up_before_class();
		self::establish_cache_path( 'wpsc-post-purge-host-test' );
	}

	public static function tear_down_after_class() {
		self::remove_cache_path();
		parent::tear_down_after_class();
	}

	public function set_up() {
		parent::set_up();

		$this->override_globals(
			array(
				'cache_path'          => self::$cache_path,
				'file_prefix'         => 'wp-cache-',
				'cache_rebuild_files' => 1,
				'WPSC_HTTP_HOST'      => self::OTHER_HOST,
				'wp_cache_home_path'  => '/',
				'cached_direct_pages' => array(),
			)
		);

		$this->set_permalink_structure( '/%postname%/' );
	}

	public function tear_down() {
		$this->restore_globals();

		foreach ( array_reverse( $this->created_dirs ) as $dir ) {
			if ( is_dir( $dir ) ) {
				self::rmdir_recursive( $dir );
			}
		}
		$this->created_dirs = array();

		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/** @return string The test site's home host. */
	private function home_host() {
		return (string) wp_parse_url( get_option( 'home' ), PHP_URL_HOST );
	}

	/**
	 * Write a cached page for a post under a host's supercache directory.
	 *
	 * @param int    $post_id The post.
	 * @param string $host    Host directory to cache it under.
	 * @return string Path of the cached file.
	 */
	private function cache_page( $post_id, $host ) {
		$path = (string) wp_parse_url( get_permalink( $post_id ), PHP_URL_PATH );
		$dir  = self::$cache_path . 'supercache/' . $host . $path;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- test fixture.
		mkdir( $dir, 0777, true );
		$this->created_dirs[] = self::$cache_path . 'supercache/' . $host;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents -- test fixture.
		file_put_contents( $dir . 'index.html', '<html>cached</html>' );

		return $dir . 'index.html';
	}

	/** @return int A published post. */
	private function publish() {
		return self::factory()->post->create( array( 'post_status' => 'publish' ) );
	}

	/** A post changed from another host clears the page visitors get on the home host. */
	public function test_post_change_from_another_host_clears_the_home_host_copy() {
		$this->assertNotSame( self::OTHER_HOST, $this->home_host(), 'The fixture needs two different hosts.' );

		$post_id = $this->publish();
		$cached  = $this->cache_page( $post_id, $this->home_host() );

		wp_cache_post_id_gc( $post_id );

		$this->assertFileDoesNotExist( $cached );
	}

	/** The copy cached under the request's own host is still cleared. */
	public function test_post_change_from_another_host_still_clears_that_hosts_copy() {
		$post_id = $this->publish();
		$cached  = $this->cache_page( $post_id, self::OTHER_HOST );

		wp_cache_post_id_gc( $post_id );

		$this->assertFileDoesNotExist( $cached );
	}

	/** Preload clears a post through clear_post_supercache(), which has to find the home host copy too. */
	public function test_clear_post_supercache_from_another_host_clears_the_home_host_copy() {
		$post_id = $this->publish();
		$cached  = $this->cache_page( $post_id, $this->home_host() );

		clear_post_supercache( $post_id );

		$this->assertFileDoesNotExist( $cached );
	}
}
