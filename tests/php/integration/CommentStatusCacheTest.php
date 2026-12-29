<?php
/**
 * With "Only refresh current page when comments made" on, taking down a
 * published comment clears the page it was on.
 *
 * Integration tier: needs posts, comments, hooks and a real filesystem.
 *
 * @package automattic/wp-super-cache
 */
class CommentStatusCacheTest extends WP_UnitTestCase {

	use Wpsc_Cache_Fixture;

	public static function set_up_before_class() {
		parent::set_up_before_class();
		self::establish_cache_path( 'wpsc-comment-status-cache-test' );
	}

	public static function tear_down_after_class() {
		self::remove_cache_path();
		parent::tear_down_after_class();
	}

	public function set_up() {
		parent::set_up();

		$this->override_globals(
			array(
				'cache_path'                   => self::$cache_path,
				'file_prefix'                  => 'wp-cache-',
				'blog_cache_dir'               => self::$cache_path . 'blogs-comment-status-test/',
				'cache_rebuild_files'          => 1,
				'wp_cache_mutex_disabled'      => 1,
				'wp_cache_refresh_single_only' => 1,
				'wp_cache_request_uri'         => '/wp-admin/admin-ajax.php',
				'wpsc_visible_comment_changes' => array(),
			)
		);
		$_SERVER['HTTP_REFERER'] = admin_url( 'edit-comments.php' );

		$this->set_permalink_structure( '/%postname%/' );
	}

	public function tear_down() {
		unset( $_SERVER['HTTP_REFERER'] );
		$this->restore_globals();
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * A published post with a cached page.
	 *
	 * @return array{0:int,1:string} Post ID and its cached page.
	 */
	private function cached_post() {
		$post_id = self::factory()->post->create();
		$file    = get_supercache_dir() . get_post( $post_id )->post_name . '/index.html';

		wp_mkdir_p( dirname( $file ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents -- test fixture.
		file_put_contents( $file, '<html>cached</html>' );

		return array( $post_id, $file );
	}

	/**
	 * Add a comment to a post.
	 *
	 * @param int $post_id  The post.
	 * @param int $approved 1 if visitors can see it, 0 if it waits for approval.
	 * @return int Comment ID.
	 */
	private function comment( $post_id, $approved ) {
		return self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_approved' => $approved,
			)
		);
	}

	/**
	 * @dataProvider provide_take_down
	 *
	 * @param callable $take_down Function that takes the comment down.
	 */
	public function test_taking_down_an_approved_comment_clears_its_page( $take_down ) {
		list( $post_id, $file ) = $this->cached_post();
		$comment_id             = $this->comment( $post_id, 1 );
		wpsc_add_post_hooks();

		$take_down( $comment_id );

		$this->assertFileDoesNotExist( $file );
	}

	public static function provide_take_down() {
		return array(
			'trash' => array( 'wp_trash_comment' ),
			'spam'  => array( 'wp_spam_comment' ),
		);
	}

	public function test_trashing_a_pending_comment_keeps_the_page() {
		list( $post_id, $file ) = $this->cached_post();
		$comment_id             = $this->comment( $post_id, 0 );
		wpsc_add_post_hooks();

		wp_trash_comment( $comment_id );

		$this->assertFileExists( $file );
	}

	public function test_an_approved_comment_trashed_after_a_pending_one_clears_the_page() {
		list( $post_id, $file ) = $this->cached_post();
		$pending                = $this->comment( $post_id, 0 );
		$approved               = $this->comment( $post_id, 1 );
		wpsc_add_post_hooks();

		wp_trash_comment( $pending );
		$this->assertFileExists( $file );

		wp_trash_comment( $approved );
		$this->assertFileDoesNotExist( $file );
	}

	/** The Comments screen puts off comment counts until the end of a bulk action. */
	public function test_bulk_trash_clears_only_the_posts_that_lost_a_visible_comment() {
		list( $pending_post, $pending_file )   = $this->cached_post();
		list( $approved_post, $approved_file ) = $this->cached_post();
		$pending                               = $this->comment( $pending_post, 0 );
		$approved                              = $this->comment( $approved_post, 1 );
		wpsc_add_post_hooks();

		wp_defer_comment_counting( true );
		wp_trash_comment( $pending );
		wp_trash_comment( $approved );
		wp_defer_comment_counting( false );

		$this->assertFileExists( $pending_file );
		$this->assertFileDoesNotExist( $approved_file );
	}
}
