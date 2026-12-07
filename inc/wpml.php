<?php
/**
 * WPML support: clear a language's pages when a post in that language
 * changes.
 *
 * With languages in directories, a Spanish post is listed on /es/, not on the
 * site root that wp_cache_post_change() clears by default. See #1122. With a
 * static front page, the posts page of that language, such as /es/noticias/,
 * is cleared too. Its author and category archives are cleared in Spanish even
 * when WP-Cron publishes it in the default language. See #1135.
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
 * Move an archive URL to the post's language.
 *
 * The URL was built in the current language, which is the default language
 * when WP-Cron publishes a scheduled post. See #1135. When the current
 * language is already the post's, as in the editor, the URL is left as it is
 * rather than converted again.
 *
 * @since $$next-version$$
 *
 * @param string $url     Absolute URL.
 * @param int    $post_id The post that changed.
 * @return string
 */
function wpsc_wpml_post_purge_url( $url, $post_id ) {
	$lang = wpsc_wpml_post_language( $post_id );
	if ( ! $lang || apply_filters( 'wpml_current_language', null ) === $lang ) {
		return $url;
	}
	return apply_filters( 'wpml_permalink', $url, $lang );
}
add_filter( 'wpsc_post_purge_url', 'wpsc_wpml_post_purge_url', 10, 2 );
