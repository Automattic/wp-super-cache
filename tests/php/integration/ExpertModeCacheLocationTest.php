<?php
/**
 * Expert mode follows the cache location (#1174).
 *
 * The rewrite rules always pointed at wp-content/cache/supercache/, so on a site
 * with another cache location Apache never found the cached files, or kept
 * serving old ones left in the default location. Rules in .htaccess can only
 * serve files inside the document root, so with a cache outside it the plugin
 * uses simple mode and takes its rules out of .htaccess.
 *
 * Integration tier: writes a real .htaccess and config file in a temporary
 * document root. The plugin's check of the front page is answered by a filter.
 *
 * @package automattic/wp-super-cache
 */
class ExpertModeCacheLocationTest extends WP_UnitTestCase {

	use Wpsc_Cache_Fixture;

	/** @var string Temporary directory holding the document root and a directory outside it. */
	private $base;

	/** @var string Document root, no trailing slash. */
	private $root;

	/** @var array Superglobals to put back. */
	private $saved_superglobals;

	public function set_up() {
		parent::set_up();

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';

		$this->saved_superglobals = array( $_SERVER, $_POST, $_REQUEST, $_GET );

		$this->base = realpath( get_temp_dir() ) . '/wpsc-expert-' . wp_generate_password( 8, false );
		$this->root = $this->base . '/public';
		// phpcs:disable WordPress.WP.AlternativeFunctions -- test fixture.
		mkdir( $this->root . '/super-cache', 0777, true );
		mkdir( $this->base . '/private', 0777, true );
		file_put_contents( $this->root . '/.htaccess', "# BEGIN WordPress\nRewriteRule . /index.php [L]\n# END WordPress\n" );
		file_put_contents( $this->base . '/wp-cache-config.php', "<?php\n\$wp_cache_mod_rewrite = 0;\n\$cache_path = '';\n" );
		// phpcs:enable WordPress.WP.AlternativeFunctions

		$_SERVER['DOCUMENT_ROOT'] = $this->root;
		unset( $_SERVER['PHP_DOCUMENT_ROOT'] );

		$this->override_globals(
			array(
				'cache_path'               => $this->root . '/super-cache/',
				'wp_cache_config_file'     => $this->base . '/wp-cache-config.php',
				'wp_cache_mod_rewrite'     => 1,
				'super_cache_enabled'      => true,
				'cache_enabled'            => true,
				'is_nginx'                 => false,
				'htaccess_path'            => null,
				'wp_cache_mobile_enabled'  => 0,
				'wp_cache_mobile_browsers' => '',
				'wp_cache_mobile_prefixes' => '',
				'wp_cache_disable_utf8'    => 0,
			)
		);
		$this->set_permalink_structure( '/%postname%/' );

		add_filter( 'pre_http_request', array( $this, 'front_page_response' ) );
	}

	public function tear_down() {
		$this->restore_globals();
		list( $_SERVER, $_POST, $_REQUEST, $_GET ) = $this->saved_superglobals;

		$entries = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $this->base, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		// phpcs:disable WordPress.WP.AlternativeFunctions -- test fixture cleanup.
		foreach ( $entries as $entry ) {
			if ( $entry->isDir() && ! $entry->isLink() ) {
				rmdir( $entry->getPathname() );
			} else {
				unlink( $entry->getPathname() );
			}
		}
		rmdir( $this->base );
		// phpcs:enable WordPress.WP.AlternativeFunctions

		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * Stands in for the front page the plugin loads before and after it edits .htaccess.
	 *
	 * @return array
	 */
	public function front_page_response() {
		return array(
			'body'     => 'front page',
			'response' => array( 'code' => 200 ),
			'headers'  => array(),
			'cookies'  => array(),
		);
	}

	/** The site's .htaccess. */
	private function htaccess() {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local test file.
		return file_get_contents( $this->root . '/.htaccess' );
	}

	/**
	 * Updating the rules points Apache at the chosen cache location.
	 */
	public function test_rules_point_at_a_custom_cache_location_in_the_document_root() {
		$this->assertTrue( add_mod_rewrite_rules() );

		$htaccess = $this->htaccess();
		$this->assertStringContainsString( 'RewriteCond %{DOCUMENT_ROOT}/super-cache/supercache/%{SERVER_NAME}/$1/index.html -f', $htaccess );
		$this->assertStringContainsString( 'RewriteRule ^(.*) "/super-cache/supercache/%{SERVER_NAME}/$1/index-https.html.gz" [L]', $htaccess );
	}
}
