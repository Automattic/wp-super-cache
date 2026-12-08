<?php
/**
 * Saving the static front page clears the front page, not the whole site.
 *
 * The front page's cache directory is the site root, with every other cached
 * page below it. wp_cache_post_id_gc() cleared a post's directory recursively,
 * so saving the front page marked every cached page on the site for rebuild
 * (or deleted them all with rebuild off), and the site went cold.
 *
 * Integration tier: needs pages, permalinks, options and a real filesystem.
 *
 * @package automattic/wp-super-cache
 */
class FrontPageSaveTest extends WP_UnitTestCase {

	use Wpsc_Cache_Fixture;

	/**
	 * Fixture directories created by cache_page(), removed in tear_down().
	 *
	 * @var string[]
	 */
	private $created_dirs = array();

	public static function set_up_before_class() {
		parent::set_up_before_class();
		self::establish_cache_path( 'wpsc-front-page-save-test' );
	}

	public static function tear_down_after_class() {
		self::remove_cache_path();
		parent::tear_down_after_class();
	}

	public function set_up() {
		parent::set_up();

		$this->set_permalink_structure( '/%postname%/' );

		$this->override_globals(
			array(
				'cache_path'          => self::$cache_path,
				'file_prefix'         => 'wp-cache-',
				'cache_rebuild_files' => 1,
				'WPSC_HTTP_HOST'      => (string) wp_parse_url( get_option( 'home' ), PHP_URL_HOST ),
				'wp_cache_home_path'  => '/',
				'cached_direct_pages' => array(),
			)
		);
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

	/**
	 * Write a cached page for a URL in the directory the serving side would use.
	 *
	 * @param string $url Absolute URL of the page.
	 * @return string Path of the cached file.
	 */
	private function cache_page( $url ) {
		$dir = trailingslashit( untrailingslashit( get_supercache_dir() ) . (string) wp_parse_url( $url, PHP_URL_PATH ) );

		if ( ! is_dir( $dir ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- test fixture.
			mkdir( $dir, 0777, true );
		}
		$this->created_dirs[] = untrailingslashit( get_supercache_dir() );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents -- test fixture.
		file_put_contents( $dir . 'index.html', '<html>cached</html>' );

		return $dir . 'index.html';
	}

	/**
	 * A static front page, cached, and another cached post.
	 *
	 * @return array{0:int,1:string,2:string} Front page ID, its cached file, the other post's cached file.
	 */
	private function cached_front_page_and_post() {
		$front_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front_id );

		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$this->assertSame( trailingslashit( home_url() ), get_permalink( $front_id ), 'The front page has to be the site root.' );

		return array( $front_id, $this->cache_page( get_permalink( $front_id ) ), $this->cache_page( get_permalink( $post_id ) ) );
	}

	/**
	 * Saving the front page leaves the rest of the site's cache alone.
	 *
	 * @dataProvider all_modes
	 *
	 * @param mixed $all wp_cache_post_id_gc()'s second argument.
	 */
	public function test_saving_the_front_page_keeps_other_cached_pages( $all ) {
		list( $front_id, , $other ) = $this->cached_front_page_and_post();

		wp_cache_post_id_gc( $front_id, $all );

		$this->assertFileExists( $other, 'Another post\'s cached page was cleared.' );
	}

	/**
	 * Saving the front page still clears the front page.
	 *
	 * @dataProvider all_modes
	 *
	 * @param mixed $all wp_cache_post_id_gc()'s second argument.
	 */
	public function test_saving_the_front_page_clears_it( $all ) {
		list( $front_id, $front ) = $this->cached_front_page_and_post();

		wp_cache_post_id_gc( $front_id, $all );

		$this->assertFileDoesNotExist( $front );
	}

	/**
	 * Both values of wp_cache_post_id_gc()'s $all argument.
	 *
	 * @return array
	 */
	public function all_modes() {
		return array(
			'all'       => array( 'all' ),
			'post only' => array( 0 ),
		);
	}
}
