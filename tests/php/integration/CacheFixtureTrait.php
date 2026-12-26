<?php
/**
 * Shared setup for integration tests that write cache files or set the
 * plugin's globals.
 *
 * @package automattic/wp-super-cache
 */

/**
 * A cache directory the deletion functions will accept, globals that are put
 * back after each test, and recursive directory removal.
 */
trait Wpsc_Cache_Fixture {

	/** @var string Cache directory the class works in, established once. */
	private static $cache_path;

	/** @var bool Whether establish_cache_path() created self::$cache_path itself. */
	private static $created_cache_path = false;

	/**
	 * Globals overwritten by override_globals(), put back by restore_globals().
	 *
	 * @var array<string,mixed>
	 */
	private $saved_globals = array();

	/**
	 * Establish a cache directory that the deletion functions will accept.
	 *
	 * The function wpsc_is_in_cache_directory() resolves $cache_path once and keeps it in a
	 * static with no way to reset it, so whichever test class calls it first
	 * decides what counts as "inside the cache directory" for the rest of the
	 * process. Rather than guard against that and fail, work inside whatever path
	 * has already been established, and only pick our own when the static is
	 * still empty.
	 *
	 * @param string $name Directory name under the system temp dir, if one is needed.
	 */
	private static function establish_cache_path( $name ) {
		$statics  = ( new ReflectionFunction( 'wpsc_is_in_cache_directory' ) )->getStaticVariables();
		$memoised = isset( $statics['rp_cache_path'] ) ? $statics['rp_cache_path'] : '';

		self::$cache_path = ( is_string( $memoised ) && '' !== $memoised )
			? trailingslashit( $memoised )
			: sys_get_temp_dir() . '/' . $name . '/';

		if ( ! is_dir( self::$cache_path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- temp dir for a test fixture.
			mkdir( self::$cache_path, 0777, true );
			self::$created_cache_path = true;
		}
	}

	/**
	 * Remove the cache directory, but only if establish_cache_path() created it.
	 * An adopted one may be the site's real wp-content/cache under wp-env.
	 */
	private static function remove_cache_path() {
		if ( self::$created_cache_path && is_dir( self::$cache_path ) ) {
			self::rmdir_recursive( self::$cache_path );
		}
	}

	/**
	 * Set globals for this test, remembering their previous values.
	 *
	 * @param array<string,mixed> $overrides Global name => value.
	 */
	private function override_globals( array $overrides ) {
		foreach ( $overrides as $key => $value ) {
			if ( ! array_key_exists( $key, $this->saved_globals ) ) {
				$this->saved_globals[ $key ] = array_key_exists( $key, $GLOBALS ) ? $GLOBALS[ $key ] : null;
			}
			$GLOBALS[ $key ] = $value;
		}
	}

	/** Put back the globals changed by override_globals(). */
	private function restore_globals() {
		foreach ( $this->saved_globals as $key => $value ) {
			if ( null === $value ) {
				unset( $GLOBALS[ $key ] );
			} else {
				$GLOBALS[ $key ] = $value;
			}
		}
		$this->saved_globals = array();
	}

	/**
	 * Remove a directory and everything under it, without following symlinks.
	 *
	 * @param string $dir Directory to remove.
	 */
	private static function rmdir_recursive( $dir ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- test fixture cleanup.
		foreach ( iterator_to_array( new FilesystemIterator( $dir ) ) as $entry ) {
			if ( $entry->isDir() && ! $entry->isLink() ) {
				self::rmdir_recursive( $entry->getPathname() );
			} else {
				unlink( $entry->getPathname() );
			}
		}
		rmdir( $dir );
		// phpcs:enable WordPress.WP.AlternativeFunctions
	}
}
