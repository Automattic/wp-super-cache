<?php
/**
 * WPML support: clear a language's home page when a post in that language
 * changes.
 *
 * With languages in directories, a Spanish post is listed on /es/, not on the
 * site root that wp_cache_post_change() clears by default. See #1122. The
 * translated posts page of a static front page is not covered.
 *
 * Uses only WPML's public filters, so it does nothing when WPML is not active:
 * wpml_element_language_code then returns null. For the other WPML URL formats,
 * see PostChangeHomeUrlsTest.
 *
 * @package automattic/wp-super-cache
 */

/**
 * Add the home page of the post's language.
 *
 * These are the WPML calls the WPML team tested in the #1122 report. Their
 * version skipped posts in the default language, which misses /en/ when WPML
 * puts the default language in a directory too; when it doesn't,
 * wpml_permalink returns the root, which is already on the list.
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
		$urls[] = apply_filters( 'wpml_permalink', home_url( '/' ), $lang );
	}
	return $urls;
}
add_filter( 'wpsc_post_change_home_urls', 'wpsc_wpml_post_change_home_urls', 10, 2 );
