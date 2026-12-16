<?php
/**
 * Shared setup for integration tests that cache pages by path and stand in
 * for WPML.
 *
 * @package automattic/wp-super-cache
 */

/**
 * Cached pages that are cleaned up after each test, without touching files the
 * test didn't make, and stand-ins for WPML's public filters. Use it alongside
 * Wpsc_Cache_Fixture, which provides rmdir_recursive().
 */
trait Wpsc_Language_Pages_Fixture {

	/**
	 * Fixture files written in directories that already existed, removed in
	 * remove_cache_fixtures() along with any .needs-rebuild copy.
	 *
	 * @var string[]
	 */
	private $created_files = array();

	/**
	 * Topmost directories created by make_dir(), removed recursively.
	 *
	 * @var string[]
	 */
	private $created_dirs = array();

	/**
	 * Contents of files that existed before write_file() overwrote them, put
	 * back in remove_cache_fixtures(). Under wp-env the root fixture is the
	 * site's real cached home.
	 *
	 * @var array<string,string>
	 */
	private $backups = array();

	/** Remove what make_dir() and write_file() made, and restore what they overwrote. */
	private function remove_cache_fixtures() {
		foreach ( $this->created_files as $file ) {
			foreach ( array( $file, $file . '.needs-rebuild' ) as $path ) {
				if ( is_file( $path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test fixture cleanup.
					unlink( $path );
				}
			}
		}
		foreach ( $this->created_dirs as $dir ) {
			if ( is_dir( $dir ) ) {
				self::rmdir_recursive( $dir );
			}
		}
		foreach ( $this->backups as $path => $content ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents -- restoring a file the test overwrote.
			file_put_contents( $path, $content );
		}
		$this->created_files = array();
		$this->created_dirs  = array();
		$this->backups       = array();
	}

	/**
	 * Create a directory, remembering the topmost one that did not exist.
	 *
	 * @param string $dir Directory to create.
	 */
	private function make_dir( $dir ) {
		$top = untrailingslashit( $dir );
		if ( is_dir( $top ) ) {
			return;
		}
		while ( ! is_dir( dirname( $top ) ) ) {
			$top = dirname( $top );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- test fixture.
		mkdir( $dir, 0777, true );
		$this->created_dirs[] = $top;
	}

	/**
	 * Write a file, remembering it for remove_cache_fixtures().
	 *
	 * @param string $file    Path.
	 * @param string $content Contents.
	 */
	private function write_file( $file, $content ) {
		foreach ( array( $file, $file . '.needs-rebuild' ) as $path ) {
			if ( is_file( $path ) && ! isset( $this->backups[ $path ] ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- backing up a file the test will overwrite.
				$this->backups[ $path ] = file_get_contents( $path );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents -- test fixture.
		file_put_contents( $file, $content );
		$this->created_files[] = $file;
	}

	/**
	 * Write a cached index.html for a site-relative path, where the serving side
	 * would have put it.
	 *
	 * @param string $path Path below the home URL, such as '/es/'.
	 * @return string Path of the cached file.
	 */
	private function cache_page( $path ) {
		$dir = trailingslashit( get_supercache_dir() . ltrim( $path, '/' ) );
		$this->make_dir( $dir );
		$this->write_file( $dir . 'index.html', '<html>cached</html>' );
		return $dir . 'index.html';
	}

	/**
	 * Put a language directory after the home URL, as WPML does with
	 * languages in directories.
	 *
	 * @param string $url  Absolute URL on this site.
	 * @param string $lang Language code.
	 * @return string
	 */
	private static function in_language( $url, $lang ) {
		$home = trailingslashit( get_option( 'home' ) );
		return $home . $lang . '/' . substr( $url, strlen( $home ) );
	}

	/**
	 * Stand in for WPML's public filters, with English as the default language
	 * and other languages in directories, such as /es/.
	 *
	 * The wpml_permalink stand-in adds the directory whether or not the URL
	 * already has one.
	 *
	 * @param array<int,string> $languages              Language code for each post ID; others are English.
	 * @param bool              $default_in_a_directory Whether English lives in /en/ rather than at the root.
	 */
	private function fake_wpml( array $languages, $default_in_a_directory = false ) {
		add_filter(
			'wpml_element_language_code',
			static function ( $lang, $args ) use ( $languages ) {
				return isset( $languages[ $args['element_id'] ] ) ? $languages[ $args['element_id'] ] : 'en';
			},
			10,
			2
		);
		add_filter(
			'wpml_permalink',
			static function ( $url, $lang ) use ( $default_in_a_directory ) {
				if ( 'en' === $lang && ! $default_in_a_directory ) {
					return $url;
				}
				return self::in_language( $url, $lang );
			},
			10,
			2
		);
	}
}
