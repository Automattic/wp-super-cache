<?php
/**
 * Tests for logging a full cache clear on hosts set up in ways the integration
 * tests can't recreate.
 *
 * @package automattic/wp-super-cache
 */

use PHPUnit\Framework\TestCase;

/**
 * Clears a cache in a PHP process of its own: disable_functions can only be set
 * when PHP starts, and the cache directory's real path is only looked up once.
 * See #1115.
 *
 * @covers ::wpsc_log_full_clear
 * @covers ::wpsc_get_active_debug_log_files
 */
class WpscLogFullClearTest extends TestCase {

	/** @var string Temp directory, with the cache in real/ and a symlink to that at link/. */
	private string $dir;

	protected function setUp(): void {
		parent::setUp();
		$this->dir = realpath( sys_get_temp_dir() ) . '/wpsc-log-full-clear-' . uniqid( '', true ) . '/';
		mkdir( $this->dir . 'real/supercache', 0777, true );
		symlink( $this->dir . 'real', $this->dir . 'link' );
		file_put_contents( $this->dir . 'real/supercache/page.html', 'cached page' );
		file_put_contents( $this->dir . 'real/log.php', '' );
	}

	protected function tearDown(): void {
		foreach ( array( 'real/supercache/page.html', 'real/log.php', 'real/log-target.php', 'link' ) as $file ) {
			if ( file_exists( $this->dir . $file ) ) {
				unlink( $this->dir . $file );
			}
		}
		foreach ( array( 'real/supercache', 'real', '' ) as $dir ) {
			if ( is_dir( $this->dir . $dir ) ) {
				rmdir( $this->dir . $dir );
			}
		}
		parent::tearDown();
	}

	/**
	 * Clear the cache from a function called clear_from_a_plugin().
	 *
	 * @param string $cache_path Cache directory.
	 * @param string $php_args   Arguments for PHP.
	 * @return string[] What the process printed: errors, then whether debug_backtrace() was enabled.
	 */
	private function clear_cache( $cache_path, $php_args = '' ) {
		// phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_var_export -- quotes paths for the script.
		$script = 'require ' . var_export( dirname( __DIR__ ) . '/bootstrap-smoke.php', true ) . ';'
			. 'function do_action() {}'
			. 'function trailingslashit( $path ) { return rtrim( $path, "/" ) . "/"; }'
			. '$_SERVER["REQUEST_URI"] = "/";'
			. '$cache_path = $blog_cache_dir = ' . var_export( $cache_path, true ) . ';'
			. '$wp_super_cache_debug = 1; $wp_cache_debug_log = "log.php";'
			. 'function clear_from_a_plugin() { wp_cache_clear_cache(); }'
			. 'clear_from_a_plugin();'
			. 'echo function_exists( "debug_backtrace" ) ? "enabled" : "disabled";';
		// phpcs:enable WordPress.PHP.DevelopmentFunctions.error_log_var_export

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- a PHP process of its own.
		exec( escapeshellarg( PHP_BINARY ) . " $php_args -r " . escapeshellarg( $script ) . ' 2>&1', $output );
		return $output;
	}

	/** The cached page is gone, and the log says what cleared it. */
	private function assert_cleared_and_logged() {
		$this->assertFileDoesNotExist( $this->dir . 'real/supercache/page.html' );
		$this->assertFileExists( $this->dir . 'real/log.php' );
		$this->assertStringContainsString( 'Cache cleared by: clear_from_a_plugin > wp_cache_clear_cache', file_get_contents( $this->dir . 'real/log.php' ) );
	}

	/** Some hosts disable debug_backtrace(), and calling it there is a fatal error. */
	public function test_the_cache_is_cleared_and_logged_when_debug_backtrace_is_disabled(): void {
		$output = $this->clear_cache( $this->dir . 'real/', '-d disable_functions=debug_backtrace' );

		$this->assertSame( array( 'disabled' ), $output );
		$this->assert_cleared_and_logged();
	}

	/** On some hosts wp-content is a symlink, and files are deleted by their real path. */
	public function test_the_log_survives_when_the_cache_directory_is_reached_through_a_symlink(): void {
		$output = $this->clear_cache( $this->dir . 'link/' );

		$this->assertSame( array( 'enabled' ), $output );
		$this->assert_cleared_and_logged();
	}

	/**
	 * Files are deleted by their real path, so the log has to be protected by its
	 * own. A symlinked log shows that here; on Windows every log is affected,
	 * because real paths there have backslashes.
	 */
	public function test_the_log_survives_when_its_real_path_is_not_the_one_the_plugin_builds(): void {
		rename( $this->dir . 'real/log.php', $this->dir . 'real/log-target.php' );
		symlink( $this->dir . 'real/log-target.php', $this->dir . 'real/log.php' );

		$output = $this->clear_cache( $this->dir . 'real/' );

		$this->assertSame( array( 'enabled' ), $output );
		$this->assert_cleared_and_logged();
	}
}
