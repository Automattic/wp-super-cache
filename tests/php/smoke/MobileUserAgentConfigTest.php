<?php
/**
 * Tests for the mobile user agent settings written to the config file.
 *
 * @package automattic/wp-super-cache
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/inc/htaccess.php';
require_once dirname( __DIR__, 3 ) . '/plugins/wptouch.php';

/** The user agents WPtouch leaves on the desktop theme (test double). */
function bnc_wptouch_get_exclude_user_agents() {
	return $GLOBALS['wpsc_test_exclude_agents'];
}

/** The user agents WPtouch treats as mobile (test double). */
function bnc_wptouch_get_user_agents() {
	return array( 'iPhone' );
}

/**
 * The config file must give back the same user agents that were saved.
 *
 * @covers ::update_cached_mobile_ua_list
 * @covers ::wp_cache_mobile_group
 * @covers ::wp_super_cache_wptouch_browsers
 */
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed -- The functions above stand in for WPtouch's.
class MobileUserAgentConfigTest extends TestCase {

	private const GROUPS = array(
		'apple' => array( 'ipod', 'iphone' ),
		'nokia' => array( 'nokia5800', 'symbianos' ),
	);

	/**
	 * Directory holding the config file and the writer's temp files.
	 *
	 * @var string
	 */
	private string $dir;

	protected function setUp(): void {
		parent::setUp();

		$this->dir = sys_get_temp_dir() . '/wpsc-mobile-' . uniqid( '', true );
		mkdir( $this->dir );

		$GLOBALS['cache_path']           = $this->dir . '/';
		$GLOBALS['wp_cache_config_file'] = $this->dir . '/wp-cache-config.php';

		// 'Array, Array' is what older versions stored for two groups.
		file_put_contents(
			$GLOBALS['wp_cache_config_file'],
			"<?php\n\$wp_cache_mobile_groups = 'Array, Array';\n\$wptouch_exclude_ua = '';\n"
		);
	}

	protected function tearDown(): void {
		foreach ( (array) glob( $this->dir . '/*' ) as $file ) {
			unlink( $file );
		}
		rmdir( $this->dir );

		unset(
			$GLOBALS['cache_path'],
			$GLOBALS['wp_cache_config_file'],
			$GLOBALS['wp_cache_mobile_browsers'],
			$GLOBALS['wp_cache_mobile_prefixes'],
			$GLOBALS['wp_cache_mobile_groups'],
			$GLOBALS['wptouch_exclude_ua'],
			$GLOBALS['wpsc_test_exclude_agents']
		);

		parent::tearDown();
	}

	/**
	 * Include the written config, as the next request would.
	 *
	 * @return array<string, mixed> The variables the config file defines.
	 */
	private function read_config(): array {
		include $GLOBALS['wp_cache_config_file'];

		return get_defined_vars();
	}

	/** Groups replace the value an older version stored, and come back as they were given. */
	public function test_mobile_groups_are_stored_as_given(): void {
		update_cached_mobile_ua_list( 'iPhone, Android', 'noki', self::GROUPS );

		$this->assertSame( self::GROUPS, $this->read_config()['wp_cache_mobile_groups'] );
	}

	/** The groups read from the config file separate a grouped browser from the other mobile browsers. */
	public function test_stored_mobile_groups_are_matched(): void {
		update_cached_mobile_ua_list( 'iPhone, Android', 'noki', self::GROUPS );
		$GLOBALS['wp_cache_mobile_groups'] = $this->read_config()['wp_cache_mobile_groups'];

		$this->assertSame( 'mobile', wp_cache_mobile_group( 'mozilla/5.0 (linux; android 14)' ) );
		$this->assertNotSame( 'mobile', wp_cache_mobile_group( 'mozilla/5.0 (iphone; cpu iphone os 17_0 like mac os x)' ) );
	}

	/** Without groups, every mobile browser shares one cache file. */
	public function test_no_mobile_groups_share_one_cache_file(): void {
		update_cached_mobile_ua_list( 'iPhone, Android', 'noki', array() );
		$GLOBALS['wp_cache_mobile_groups'] = $this->read_config()['wp_cache_mobile_groups'];

		$this->assertSame( 'mobile', wp_cache_mobile_group( 'mozilla/5.0 (iphone; cpu iphone os 17_0 like mac os x)' ) );
	}

	/** Quotes and backslashes in the WPtouch exclude list don't end the string early. */
	public function test_wptouch_exclude_list_is_stored_as_given(): void {
		$GLOBALS['wptouch_exclude_ua']       = '';
		$GLOBALS['wpsc_test_exclude_agents'] = array( "Bob's Browser", 'Tablet\\' );

		$this->assertSame( array( 'iPhone' ), wp_super_cache_wptouch_browsers( array() ) );

		$this->assertSame( "Bob's Browser,Tablet\\", $GLOBALS['wptouch_exclude_ua'] );
		$this->assertSame( "Bob's Browser,Tablet\\", $this->read_config()['wptouch_exclude_ua'] );
	}
}
