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

	/**
	 * Language the fake WPML is in.
	 *
	 * @var string
	 */
	private $current_language;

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
	 * Stand in for WPML switching language: wpml_switch_language sets the
	 * current language, the post's terms are adjusted to their translation in
	 * that language, and author and term links get its directory.
	 *
	 * @param int            $post_id      Spanish post.
	 * @param array<int,int> $translations English term ID for each Spanish term ID.
	 * @param string         $current      Language the request starts in.
	 */
	private function fake_wpml_switching( $post_id, array $translations, $current ) {
		$this->fake_wpml( array( $post_id => 'es' ) );
		$this->current_language = $current;
		add_filter(
			'wpml_current_language',
			function () {
				return $this->current_language;
			}
		);
		add_action(
			'wpml_switch_language',
			function ( $lang ) {
				$this->current_language = $lang;
			}
		);
		add_filter(
			'get_the_terms',
			function ( $terms ) use ( $translations ) {
				if ( 'en' !== $this->current_language || ! is_array( $terms ) ) {
					return $terms;
				}
				foreach ( $terms as $i => $term ) {
					if ( isset( $translations[ $term->term_id ] ) ) {
						$terms[ $i ] = get_term( $translations[ $term->term_id ] );
					}
				}
				return $terms;
			}
		);
		$to_current = function ( $url ) {
			return 'en' === $this->current_language ? $url : self::in_language( $url, $this->current_language );
		};
		add_filter( 'author_link', $to_current );
		add_filter( 'term_link', $to_current );
	}

	/**
	 * A Spanish post published by WP-Cron, which runs in English, clears its
	 * Spanish author and category archives. The category's Spanish slug
	 * differs from its English one, so the archive URL has to be built in
	 * Spanish, not mapped afterward. Reported by the WPML team on #1136.
	 */
	public function test_wpml_cron_clears_the_spanish_archives_of_a_translated_category() {
		$post_id = $this->make_post();
		$news    = self::factory()->category->create( array( 'slug' => 'news' ) );
		$this->fake_wpml_switching( $post_id, array( get_category_by_slug( 'noticias' )->term_id => $news ), 'en' );

		$this->assert_spanish_archives_cleared( $post_id );
	}

	/**
	 * The rest of the save runs in the language it started in.
	 */
	public function test_wpml_language_is_restored_after_clearing_archives() {
		$post_id = $this->make_post();
		$this->fake_wpml_switching( $post_id, array(), 'en' );

		wpsc_delete_post_archives( $post_id );

		$this->assertSame( 'en', $this->current_language );
	}

	/**
	 * Saving a Spanish post in the Spanish editor clears the Spanish archives.
	 * The wpml_permalink stand-in adds /es/ even to a URL that has it, so
	 * converting the URLs again would fail this test.
	 */
	public function test_wpml_editor_save_clears_the_spanish_archives() {
		$post_id = $this->make_post();
		$this->fake_wpml_switching( $post_id, array(), 'es' );

		$this->assert_spanish_archives_cleared( $post_id );
	}
}
