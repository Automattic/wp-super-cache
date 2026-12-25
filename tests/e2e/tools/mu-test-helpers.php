<?php
/**
 * Helper tools for testing WP Super Cache.
 *
 * @package none. This line exists to stop the linter wasting even more of my time.
 */

/**
 * Inject a random / time sensitive value into the footer.
 */
function wpsc_test_inject_footer() {
	$rand = wp_rand( 0, 1000000 );
	$time = microtime();

	echo '<!-- ' . esc_html( $time ) . ' ' . esc_html( $rand ) . ' -->';
}
add_action( 'wp_footer', 'wpsc_test_inject_footer' );
add_action( 'admin_footer', 'wpsc_test_inject_footer' );

/**
 * Render a request-derived form action, matching the boundary used by Gravity Forms.
 */
function wpsc_test_request_uri_form() {
	$action = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';

	echo '<form id="wpsc-request-uri-form" method="post" action="' . esc_url( $action ) . '"></form>';
}
add_action( 'wp_footer', 'wpsc_test_request_uri_form' );

/**
 * Allow per-request login via HTTP header for a single request. Makes testing easier.
 */
function wpsc_test_header_login() {
	if ( ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
		$auth = sanitize_text_field( wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) );
		if ( 0 === stripos( $auth, 'test ' ) ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			list( $user, $pass ) = explode( ':', base64_decode( substr( $auth, 5 ) ) );

			$user = wp_signon(
				array(
					'user_login'    => $user,
					'user_password' => $pass,
				)
			);

			wp_set_current_user( $user->ID, $user->user_login );
			do_action( 'wp_login', $user->user_login, $user );
		}
	}
}
add_action( 'init', 'wpsc_test_header_login' );

/**
 * When the X-WPSC-Test-Reflect-Host header is sent, build the home and site URLs
 * from the Host header, like a wp-config.php that sets WP_HOME from HTTP_HOST.
 * WordPress then renders the page for that Host instead of redirecting it.
 */
if ( ! empty( $_SERVER['HTTP_X_WPSC_TEST_REFLECT_HOST'] ) && ! empty( $_SERVER['HTTP_HOST'] ) ) {
	$wpsc_test_home = 'http://' . sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) );
	add_filter(
		'option_home',
		function () use ( $wpsc_test_home ) {
			return $wpsc_test_home;
		}
	);
	add_filter(
		'option_siteurl',
		function () use ( $wpsc_test_home ) {
			return $wpsc_test_home;
		}
	);
}
