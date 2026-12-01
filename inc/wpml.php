<?php
/**
 * WPML support: clear a language's home page when a post in that language
 * changes.
 *
 * With languages in directories, a Spanish post is listed on /es/ (and on the
 * Spanish posts page when the front page is static), not on the site root that
 * wp_cache_post_change() clears by default. See #1122.
 *
 * Uses only WPML's public filters, so it does nothing when WPML is not active:
 * wpml_element_language_code then returns null. Languages passed as a
 * parameter need nothing (query-string pages have no supercache file), and
 * languages on their own domain are skipped by wpsc_post_change_home_urls.
 *
 * @package automattic/wp-super-cache
 */

/**
 * Add the home page, and the posts page, of the post's language.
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
	if ( ! $lang || apply_filters( 'wpml_default_language', null ) === $lang ) {
		return $urls;
	}

	$urls[] = apply_filters( 'wpml_permalink', home_url( '/' ), $lang );

	$posts_page = (int) get_option( 'page_for_posts' );
	if ( 'page' === get_option( 'show_on_front' ) && $posts_page ) {
		$translated = (int) apply_filters( 'wpml_object_id', $posts_page, 'page', false, $lang );
		if ( $translated ) {
			$urls[] = apply_filters( 'wpml_permalink', get_permalink( $translated ), $lang );
		}
	}

	return $urls;
}
add_filter( 'wpsc_post_change_home_urls', 'wpsc_wpml_post_change_home_urls', 10, 2 );
