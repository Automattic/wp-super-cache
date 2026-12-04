<?php
/**
 * WPML support: clear a language's home page when a post in that language
 * changes.
 *
 * With languages in directories, a Spanish post is listed on /es/, not on the
 * site root that wp_cache_post_change() clears by default. See #1122. With a
 * static front page, the posts page of that language, such as /es/noticias/,
 * is cleared too.
 *
 * Uses only WPML's public filters, so it does nothing unless something answers
 * wpml_element_language_code. Besides WPML, plugins that implement WPML's
 * filters, such as Polylang, will trigger it too; that is untested. For the other WPML URL formats,
 * see PostChangeHomeUrlsTest.
 *
 * @package automattic/wp-super-cache
 */

/**
 * Add the home page of the post's language, and its posts page when the front
 * page is static.
 *
 * These are the WPML calls the WPML team tested in the #1122 report, except
 * that the home URL comes from the option rather than home_url(). Their version
 * skipped posts in the default language, which misses /en/ when WPML puts the
 * default language in a directory too; when it doesn't, wpml_permalink returns
 * the root, which is already on the list.
 *
 * @since $$next-version$$
 *
 * @param array $urls    Absolute URLs to clear.
 * @param int   $post_id The post that changed.
 * @return array
 */
function wpsc_wpml_post_change_home_urls( $urls, $post_id ) {
	$lang = apply_filters(
		'wpml_element_language_code',
		null,
		array(
			'element_id'   => $post_id,
			'element_type' => get_post_type( $post_id ),
		)
	);
	if ( $lang ) {
		// The option, not home_url(), which WPML has already filtered to the
		// current language.
		$urls[] = apply_filters( 'wpml_permalink', trailingslashit( get_option( 'home' ) ), $lang );

		// Suggested and tested by the WPML team on #1123.
		$page_for_posts = (int) get_option( 'page_for_posts' );
		if ( $page_for_posts && 'page' === get_option( 'show_on_front' ) ) {
			$translated = apply_filters( 'wpml_object_id', $page_for_posts, 'page', false, $lang );
			if ( $translated ) {
				$urls[] = apply_filters( 'wpml_permalink', get_permalink( $translated ), $lang, true );
			}
		}
	}
	return $urls;
}
add_filter( 'wpsc_post_change_home_urls', 'wpsc_wpml_post_change_home_urls', 10, 2 );
