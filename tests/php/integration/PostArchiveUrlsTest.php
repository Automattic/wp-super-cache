<?php
/**
 * Archive pages wpsc_delete_post_archives() clears, in the post's language.
 *
 * See #1135.
 *
 * @package automattic/wp-super-cache
 */
class PostArchiveUrlsTest extends WP_UnitTestCase {

	use Wpsc_Cache_Fixture;
	use Wpsc_Language_Pages_Fixture;

	public static function set_up_before_class() {
		parent::set_up_before_class();
		self::establish_cache_path( 'wpsc-post-archive-urls-test' );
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
			)
		);

		$this->set_permalink_structure( '/%postname%/' );
		// WP_Rewrite::init() drops the taxonomy permastructs; without them
		// get_term_link() returns ?cat=N.
		create_initial_taxonomies();
	}

	public function tear_down() {
		$this->restore_globals();
		$this->remove_cache_fixtures();
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * A published post by the author 'ana' in the category 'noticias'.
	 *
	 * @return int Post ID.
	 */
	private function make_post() {
		return self::factory()->post->create(
			array(
				'post_status'   => 'publish',
				'post_author'   => self::factory()->user->create( array( 'user_nicename' => 'ana' ) ),
				'post_category' => array( self::factory()->category->create( array( 'slug' => 'noticias' ) ) ),
			)
		);
	}

	/**
	 * Cache the post's Spanish author and category archives, clear the post's
	 * archives, and assert both Spanish pages are gone.
	 *
	 * @param int $post_id Post from make_post().
	 */
	private function assert_spanish_archives_cleared( $post_id ) {
		$author   = $this->cache_page( '/es/author/ana/' );
		$category = $this->cache_page( '/es/category/noticias/' );

		wpsc_delete_post_archives( $post_id );

		$this->assertFileDoesNotExist( $author, 'The Spanish author archive was left in place.' );
		$this->assertFileDoesNotExist( $category, 'The Spanish category archive was left in place.' );
	}

	/**
	 * A plugin can move each archive URL of a post, and the moved URL is the
	 * one cleared. This is what lets a multilingual plugin point the purge at
	 * the post's language.
	 */
	public function test_archive_urls_go_through_the_purge_url_filter() {
		$post_id = $this->make_post();
		add_filter(
			'wpsc_post_purge_url',
			static function ( $url, $id ) use ( $post_id ) {
				return $id === $post_id ? self::in_language( $url, 'es' ) : $url;
			},
			10,
			2
		);

		$this->assert_spanish_archives_cleared( $post_id );
	}

	/**
	 * A filter callback that returns something that isn't a URL on this site,
	 * such as another language's domain or an array, doesn't stop the archive
	 * being cleared or break the save. The URL it was given is cleared instead.
	 */
	public function test_archive_url_is_cleared_when_the_filter_returns_something_unusable() {
		$post_id = $this->make_post();
		foreach ( array( 'https://es.example.org/category/noticias/', array( 'not', 'a', 'url' ) ) as $unusable ) {
			$filter = static function () use ( $unusable ) {
				return $unusable;
			};
			add_filter( 'wpsc_post_purge_url', $filter );
			$author   = $this->cache_page( '/author/ana/' );
			$category = $this->cache_page( '/category/noticias/' );

			wpsc_delete_post_archives( $post_id );

			remove_filter( 'wpsc_post_purge_url', $filter );
			$type = gettype( $unusable );
			$this->assertFileDoesNotExist( $author, "The author archive was left in place when the filter returned a {$type}." );
			$this->assertFileDoesNotExist( $category, "The category archive was left in place when the filter returned a {$type}." );
			$this->remove_cache_fixtures();
		}
	}

	/**
	 * With WPML, a Spanish post clears the Spanish archives even when the
	 * request runs in the default language, as WP-Cron does when it publishes
	 * a scheduled post. Reported by the WPML team on #1123.
	 */
	public function test_wpml_spanish_post_clears_the_spanish_archives() {
		$post_id = $this->make_post();
		$this->fake_wpml( array( $post_id => 'es' ) );

		$this->assert_spanish_archives_cleared( $post_id );
	}

	/**
	 * Saving a Spanish post in the Spanish editor already builds Spanish
	 * archive URLs, and they are cleared as they are. The wpml_permalink
	 * stand-in adds /es/ even to a URL that has it, so converting them again
	 * would fail this test.
	 */
	public function test_wpml_leaves_urls_alone_when_the_current_language_is_the_posts() {
		$post_id = $this->make_post();
		$this->fake_wpml( array( $post_id => 'es' ) );
		add_filter(
			'wpml_current_language',
			static function () {
				return 'es';
			}
		);
		$to_spanish = static function ( $url ) {
			return self::in_language( $url, 'es' );
		};
		add_filter( 'author_link', $to_spanish );
		add_filter( 'term_link', $to_spanish );

		$this->assert_spanish_archives_cleared( $post_id );
	}
}
