<?php
/**
 * WPML support: clear a language's pages when a post in that language
 * changes.
 *
 * With languages in directories, a Spanish post is listed on /es/, not on the
 * site root that wp_cache_post_change() clears by default. See #1122. With a
 * static front page, the posts page of that language, such as /es/noticias/,
 * is cleared too. Its author and category archives are built in Spanish, with
 * translated slugs, even when WP-Cron publishes it in the default language.
 * See #1135.
 *
 * Uses only WPML's public filters, so it does nothing unless something answers
 * wpml_element_language_code. Besides WPML, plugins that implement WPML's
 * filters, such as Polylang, will trigger it too; that is untested. For the
 * other WPML URL formats, see PostChangeHomeUrlsTest.
 *
 * @package automattic/wp-super-cache
 */

/**
 * The language of a post, if WPML or a plugin implementing its filters knows it.
 *
 * @since $$next-version$$
 *
 * @param int $post_id Post ID.
 * @return string|null Language code, such as 'es'.
 */
function wpsc_wpml_post_language( $post_id ) {
	return apply_filters(
		'wpml_element_language_code',
		null,
		array(
			'element_id'   => $post_id,
			'element_type' => get_post_type( $post_id ),
		)
	);
}

/**
 * Add the home page of the post's language, and its posts page when the front
 * page is static.
 *
 * Posts in the default language are included too, so /en/ is cleared when
 * WPML puts the default language in a directory. When it doesn't,
 * wpml_permalink returns the root, which is already on the list.
 *
 * @since $$next-version$$
 *
 * @param array $urls           Absolute URLs to clear.
 * @param int   $post_id        The post that changed.
 * @param int   $page_for_posts The posts page of a static front page, or 0.
 * @return array
 */
function wpsc_wpml_post_change_home_urls( $urls, $post_id, $page_for_posts ) {
	$lang = wpsc_wpml_post_language( $post_id );
	if ( ! $lang ) {
		return $urls;
	}

	// The option, not home_url(): see wpsc_post_change_home_urls().
	$urls[] = apply_filters( 'wpml_permalink', trailingslashit( get_option( 'home' ) ), $lang );

	if ( $page_for_posts ) {
		$translated = apply_filters( 'wpml_object_id', $page_for_posts, 'page', false, $lang );
		if ( $translated ) {
			$urls[] = apply_filters( 'wpml_permalink', get_permalink( $translated ), $lang, true );
		}
	}
	return $urls;
}
add_filter( 'wpsc_post_change_home_urls', 'wpsc_wpml_post_change_home_urls', 10, 3 );

/**
 * Switch to the post's language while its archive URLs are built.
 *
 * WP-Cron publishes a scheduled post in the default language, and there
 * the post's terms come back in that language, with their slugs. Building
 * the URLs in the post's language gives its translated terms and slugs.
 * See #1135.
 *
 * @since $$next-version$$
 *
 * @param int $post_id The post that changed.
 */
function wpsc_wpml_switch_to_post_language( $post_id ) {
	global $wpsc_wpml_switch_back_to;

	$wpsc_wpml_switch_back_to = null;
	$lang                     = wpsc_wpml_post_language( $post_id );
	$current                  = apply_filters( 'wpml_current_language', null );
	if ( $lang && $current && $current !== $lang ) {
		$wpsc_wpml_switch_back_to = $current;
		wp_cache_debug( "wpsc_wpml_switch_to_post_language: building the archive URLs of post $post_id in $lang, not $current" );
		do_action( 'wpml_switch_language', $lang );
	}
}
add_action( 'wpsc_build_post_archive_urls', 'wpsc_wpml_switch_to_post_language' );

/**
 * Switch back to the language wpsc_wpml_switch_to_post_language() left.
 *
 * @since $$next-version$$
 */
function wpsc_wpml_switch_back_language() {
	global $wpsc_wpml_switch_back_to;

	if ( $wpsc_wpml_switch_back_to ) {
		do_action( 'wpml_switch_language', $wpsc_wpml_switch_back_to );
		$wpsc_wpml_switch_back_to = null;
	}
}
add_action( 'wpsc_post_archive_urls_built', 'wpsc_wpml_switch_back_language' );
