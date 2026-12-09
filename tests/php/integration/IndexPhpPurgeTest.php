<?php
/**
 * Cache deletion on sites with /index.php/ permalinks.
 *
 * A page at /index.php/category/news/ is written into the supercache folder
 * category/news/, because the folder name drops "index.php". The deletion
 * paths build their folder from a URL WordPress generates, which keeps it. If
 * they don't drop it too, they look in a folder that doesn't exist and the
 * page stays stale until it expires.
 *
 * Fixtures are put where the write path puts them, wpsc_clean_supercache_path(),
 * so these tests break if the write and delete sides stop agreeing.
 *
 * Integration tier: needs terms, permalinks and a real filesystem.
 *
 * @package automattic/wp-super-cache
 */
class IndexPhpPurgeTest extends WP_UnitTestCase {

	use Wpsc_Cache_Fixture;

	/**
	 * Fixture directories created by cache_page(), removed in tear_down().
	 *
	 * @var string[]
	 */
	private $created_dirs = array();

	public static function set_up_before_class() {
		parent::set_up_before_class();
		self::establish_cache_path( 'wpsc-index-php-purge-test' );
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
				'cache_rebuild_files' => 0,
			)
		);

		$this->set_permalink_structure( '/index.php/%postname%/' );
		create_initial_taxonomies();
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
	 * Write a legacy cache file for a URL into the folder the write path uses.
	 *
	 * @param string $url Absolute URL of the cached page.
	 * @return string Path of the cached file.
	 */
	private function cache_page( $url ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$this->assertStringContainsString( '/index.php/', $path, "Expected an /index.php/ URL, got {$url}." );

		$dir = trailingslashit( untrailingslashit( get_supercache_dir() ) . wpsc_clean_supercache_path( $path ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- test fixture.
		mkdir( $dir, 0777, true );
		$this->created_dirs[] = $dir;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents -- test fixture.
		file_put_contents( $dir . 'wp-cache-index-php-test.php', '<html>cached</html>' );

		return $dir . 'wp-cache-index-php-test.php';
	}

	/** Saving a post clears the category archive it appears on. */
	public function test_saving_a_post_clears_its_category_archive() {
		$term_id = self::factory()->category->create( array( 'name' => 'News' ) );
		$cached  = $this->cache_page( get_term_link( $term_id, 'category' ) );
		$post_id = self::factory()->post->create(
			array(
				'post_status'   => 'publish',
				'post_category' => array( $term_id ),
			)
		);

		wpsc_delete_post_archives( $post_id );

		$this->assertFileDoesNotExist( $cached );
	}

	/**
	 * Preload deletes the folder this returns and then refetches the URL, so if it
	 * names the wrong folder the refetch is served the stale page.
	 */
	public function test_preload_deletes_the_folder_the_page_was_written_to() {
		$term_id = self::factory()->category->create( array( 'name' => 'News' ) );
		$url     = get_term_link( $term_id, 'category' );
		$cached  = $this->cache_page( $url );

		$this->assertSame( realpath( dirname( $cached ) ), realpath( wpsc_supercache_dir_for_url( $url ) ) );
	}

	/** The admin bar Delete Cache button, clicked on an /index.php/ page. */
	public function test_delete_cache_button_clears_the_page() {
		$post_id = self::factory()->post->create(
			array(
				'post_name'   => 'button-test',
				'post_status' => 'publish',
			)
		);
		$url     = get_permalink( $post_id );
		$cached  = $this->cache_page( $url );
		$path    = (string) wp_parse_url( $url, PHP_URL_PATH );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$_POST['path']  = $path;
		$_POST['admin'] = 0;
		$_POST['nonce'] = wp_create_nonce( 'delete-cache-' . $path . '_0' );

		wpsc_delete_cache_directory();

		unset( $_POST['path'], $_POST['admin'], $_POST['nonce'] );

		$this->assertFileDoesNotExist( $cached );
	}
}
