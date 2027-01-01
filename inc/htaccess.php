<?php
/**
 * .htaccess and mod_rewrite rule management for Super Cache expert mode.
 *
 * Relocated from wp-cache.php (issue #1061) as a pure move: identical function
 * signatures and hook registrations, no behaviour change.
 *
 * @package WP_Super_Cache
 */

function wpsc_remove_marker( $filename, $marker ) {
	if (!file_exists( $filename ) || is_writeable_ACLSafe( $filename ) ) {
		if (!file_exists( $filename ) ) {
			return '';
		} else {
			$markerdata = explode( "\n", implode( '', file( $filename ) ) );
		}

		$f = fopen( $filename, 'w' );
		$state = true;
		foreach ( $markerdata as $n => $markerline ) {
			if ( strpos( $markerline, '# BEGIN ' . $marker ) !== false ) {
				$state = false;
			}
			if ( $state ) {
				if ( $n + 1 < count( $markerdata ) ) {
					fwrite( $f, "{$markerline}\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				} else {
					fwrite( $f, "{$markerline}" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				}
			}
			if ( strpos( $markerline, '# END ' . $marker ) !== false ) {
				$state = true;
			}
		}
		return true;
	} else {
		return false;
	}
}

function update_cached_mobile_ua_list( $mobile_browsers, $mobile_prefixes = 0, $mobile_groups = 0 ) {
	global $wp_cache_config_file, $wp_cache_mobile_browsers, $wp_cache_mobile_prefixes, $wp_cache_mobile_groups;
	wp_cache_setting( 'wp_cache_mobile_browsers', $mobile_browsers );
	wp_cache_setting( 'wp_cache_mobile_prefixes', $mobile_prefixes );
	if ( is_array( $mobile_groups ) ) {
		$wp_cache_mobile_groups = $mobile_groups;
		wp_cache_replace_line('^ *\$wp_cache_mobile_groups', "\$wp_cache_mobile_groups = '" . implode( ', ', $mobile_groups ) . "';", $wp_cache_config_file);
	}

	return true;
}

function wpsc_update_htaccess() {
	extract( wpsc_get_htaccess_info() ); // $document_root, $apache_root, $home_path, $home_root, $home_root_lc, $inst_root, $wprules, $scrules, $condition_rules, $rules, $gziprules
	// @phan-suppress-next-line PhanTypeSuspiciousStringExpression -- $home_path is set via extract()
	wpsc_remove_marker( $home_path.'.htaccess', 'WordPress' ); // remove original WP rules so SuperCache rules go on top
	// @phan-suppress-next-line PhanTypeSuspiciousStringExpression -- $home_path is set via extract()
	if( insert_with_markers( $home_path.'.htaccess', 'WPSuperCache', explode( "\n", $rules ) ) && insert_with_markers( $home_path.'.htaccess', 'WordPress', explode( "\n", $wprules ) ) ) {
		return true;
	} else {
		return false;
	}
}

function wpsc_update_htaccess_form( $short_form = true ) {
	global $wpmu_version, $cache_path;

	$admin_url = admin_url( 'options-general.php?page=wpsupercache' );
	extract( wpsc_get_htaccess_info() ); // $document_root, $apache_root, $home_path, $home_root, $home_root_lc, $inst_root, $wprules, $scrules, $condition_rules, $rules, $gziprules
	// @phan-suppress-next-line PhanTypeSuspiciousStringExpression -- $home_path is set via extract()
	if( !is_writeable_ACLSafe( $home_path . ".htaccess" ) ) {
		echo "<div style='padding:0 8px;color:#9f6000;background-color:#feefb3;border:1px solid #9f6000;'><h5>" . __( 'Cannot update .htaccess', 'wp-super-cache' ) . "</h5><p>" . sprintf( __( 'The file <code>%s.htaccess</code> cannot be modified by the web server. Please correct this using the chmod command or your ftp client.', 'wp-super-cache' ), $home_path ) . "</p><p>" . __( 'Refresh this page when the file permissions have been modified.' ) . "</p><p>" . sprintf( __( 'Alternatively, you can edit your <code>%s.htaccess</code> file manually and add the following code (before any WordPress rules):', 'wp-super-cache' ), $home_path ) . "</p>";
		echo "<p><pre># BEGIN WPSuperCache\n" . esc_html( $rules ) . "# END WPSuperCache</pre></p></div>";
	} else {
		if ( $short_form == false ) {
			echo "<p>" . sprintf( __( 'To serve static html files your server must have the correct mod_rewrite rules added to a file called <code>%s.htaccess</code>', 'wp-super-cache' ), $home_path ) . " ";
			_e( "You can edit the file yourself. Add the following rules.", 'wp-super-cache' );
			echo __( " Make sure they appear before any existing WordPress rules. ", 'wp-super-cache' ) . "</p>";
			echo "<div style='overflow: auto; width: 800px; height: 400px; padding:0 8px;color:#9f6000;background-color:#feefb3;border:1px solid #9f6000;'>";
			echo "<pre># BEGIN WPSuperCache\n" . esc_html( $rules ) . "# END WPSuperCache</pre></p>";
			echo "</div>";
			echo "<h5>" . sprintf( __( 'Rules must be added to %s too:', 'wp-super-cache' ), esc_html( $cache_path . '.htaccess' ) ) . "</h5>";
			echo "<div style='overflow: auto; width: 800px; height: 400px; padding:0 8px;color:#9f6000;background-color:#feefb3;border:1px solid #9f6000;'>";
			echo "<pre># BEGIN supercache\n" . esc_html( $gziprules ) . "# END supercache</pre></p>";
			echo "</div>";
		}
		if ( !isset( $wpmu_version ) || $wpmu_version == '' ) {
			echo '<form name="updatehtaccess" action="' . esc_url_raw( add_query_arg( 'tab', 'settings', $admin_url ) . '#modrewrite' ) . '" method="post">';
			echo '<input type="hidden" name="updatehtaccess" value="1" />';
			echo '<div class="submit"><input class="button-primary" type="submit" ' . SUBMITDISABLED . 'id="updatehtaccess" value="' . __( 'Update Mod_Rewrite Rules', 'wp-super-cache' ) . '" /></div>';
			wp_nonce_field('wp-cache');
			echo "</form>\n";
		}
	}
}

/**
 * Show the "Mod Rewrite Rules" section for a cache outside the document root.
 *
 * There are no rules to add, so "Update Mod_Rewrite Rules" removes any old ones.
 *
 * @since $$next-version$$
 *
 * @param string $home_path Directory of the .htaccess file, with a trailing slash.
 * @param string $scrules   The plugin's rules in that file now, or an empty string.
 */
function wpsc_remove_htaccess_rules_form( $home_path, $scrules ) {
	global $valid_nonce, $update_mod_rewrite_rules_error;

	echo '<p>' . esc_html( wpsc_get_expert_mode_obstacle() ) . ' ' . esc_html__( 'There are no rules to add.', 'wp-super-cache' ) . '</p>';

	if ( $valid_nonce && isset( $_POST['updatehtaccess'] ) ) {
		if ( remove_mod_rewrite_rules() ) {
			/* translators: %s is the directory of the .htaccess file. */
			echo '<p><strong>' . sprintf( esc_html__( 'The plugin&#8217;s rules were removed from %s.htaccess.', 'wp-super-cache' ), esc_html( $home_path ) ) . '</strong></p>';
		} else {
			/* translators: 1: the directory of the .htaccess file, 2: error message. */
			echo '<p><strong>' . sprintf( esc_html__( 'The plugin could not remove its rules from %1$s.htaccess: %2$s.', 'wp-super-cache' ), esc_html( $home_path ), esc_html( $update_mod_rewrite_rules_error ) ) . '</strong></p>';
		}
	} elseif ( '' !== $scrules ) {
		if ( is_writeable_ACLSafe( $home_path . '.htaccess' ) ) {
			wpsc_update_htaccess_form();
		} else {
			/* translators: %s is the directory of the .htaccess file. */
			echo '<p>' . sprintf( esc_html__( 'The file %s.htaccess cannot be modified by the web server. Please edit it and delete the lines from # BEGIN WPSuperCache to # END WPSuperCache.', 'wp-super-cache' ), esc_html( $home_path ) ) . '</p>';
		}
	}
}

/*
 * Return LOGGED_IN_COOKIE if it doesn't begin with wordpress_logged_in
 * to avoid having people update their .htaccess file
 */
function wpsc_get_logged_in_cookie() {
	$logged_in_cookie = 'wordpress_logged_in';
	if ( defined( 'LOGGED_IN_COOKIE' ) && substr( constant( 'LOGGED_IN_COOKIE' ), 0, 19 ) != 'wordpress_logged_in' )
		$logged_in_cookie = constant( 'LOGGED_IN_COOKIE' );
	return $logged_in_cookie;
}

/**
 * The cookie names in the .htaccess rule that sends known users to PHP.
 *
 * mod_rewrite matches anywhere in the Cookie header, so a prefix that starts
 * with another one in the list is left out.
 *
 * @return string Cookie names joined with "|", e.g. `comment_author_|wordpress_logged_in|wp-postpass_`.
 */
function wpsc_get_known_user_cookie_pattern() {
	$names = array();
	foreach ( wpsc_get_known_user_cookies() as $role => $cookie ) {
		$names[] = 'logged_in_cookie' === $role ? wpsc_get_logged_in_cookie() : $cookie['prefix'];
	}

	$names = array_filter(
		$names,
		function ( $name ) use ( $names ) {
			foreach ( $names as $other ) {
				if ( $other !== $name && 0 === strpos( $name, $other ) ) {
					return false;
				}
			}
			return true;
		}
	);

	return implode( '|', $names ) . wpsc_get_extra_cookies();
}

/**
 * Get the document root as PHP sees it, which isn't always how Apache does.
 *
 * On 1and1, Apache's paths start with an extra '/kunden'. See wpsc_get_htaccess_info().
 *
 * @since $$next-version$$
 *
 * @return string Path, or an empty string if the server doesn't report one.
 */
function wpsc_get_php_document_root() {
	$document_root = $_SERVER['PHP_DOCUMENT_ROOT'] ?? $_SERVER['DOCUMENT_ROOT'] ?? ''; // phpcs:ignore WordPress.Security -- Set by the server.

	return strpos( $document_root, '/kunden/homepages/' ) === 0 ? substr( $document_root, 7 ) : $document_root;
}

/**
 * Get the URL path Apache would serve the cache location from.
 *
 * Rules in .htaccess rewrite a request to a URL path under the document root, so
 * expert mode can only serve a cache that has one. A symlink can put the cache
 * in the document root under one spelling and outside it under another, so the
 * real path is tried first, then the paths as they're configured.
 *
 * @since $$next-version$$
 *
 * @return string|false Path with leading and trailing slashes, or false if the cache is outside the document root or can't be written in a rule.
 */
function wpsc_get_cache_url_path() {
	global $cache_path;

	$document_root = wpsc_get_php_document_root();

	$location = empty( $cache_path ) ? WP_CONTENT_DIR . '/cache/' : $cache_path;

	$real_location = realpath( $location );
	$locations     = array( $real_location );
	if ( ! in_array( '..', explode( '/', wp_normalize_path( $location ) ), true ) ) {
		$locations[] = $location;
	}
	// The location is saved as a real path, which hides a wp-content symlinked into the document root.
	$in_content_dir = $real_location ? wpsc_path_below( $real_location, (string) realpath( WP_CONTENT_DIR ) ) : false;
	if ( false !== $in_content_dir ) {
		$locations[] = WP_CONTENT_DIR . '/' . $in_content_dir;
	}

	// Without a document root there's nothing to compare with, so don't call the cache outside it.
	// realpath( '' ) is the current directory.
	$roots = '' === $document_root ? array( '/' ) : array_filter( array( realpath( $document_root ), $document_root ) );

	foreach ( array_filter( $locations ) as $path ) {
		foreach ( $roots as $root ) {
			$url_path = wpsc_path_below( $path, $root );
			// A line break or a quote would end the rewrite rule early, and what follows would be read as directives or flags.
			if ( false !== $url_path && ! preg_match( '/[\r\n"]/', $url_path ) ) {
				return '/' . $url_path;
			}
		}
	}

	return false;
}

/**
 * Whether expert mode can serve files from the current cache location.
 *
 * Nginx doesn't read .htaccess. Its rules are written by hand and can serve
 * files from anywhere, so the location doesn't matter there.
 *
 * @since $$next-version$$
 *
 * @return bool
 */
function wpsc_expert_mode_can_serve_cache() {
	global $is_nginx;

	return $is_nginx || false !== wpsc_get_cache_url_path();
}

/**
 * Explain why expert mode can't serve files from the current cache location.
 *
 * Only call this when wpsc_expert_mode_can_serve_cache() is false.
 *
 * @since $$next-version$$
 *
 * @return string Plain text.
 */
function wpsc_get_expert_mode_obstacle() {
	global $cache_path;

	if ( preg_match( '/[\r\n"]/', $cache_path . realpath( $cache_path ) ) ) {
		/* translators: %s is the path to the cache directory. */
		$obstacle = __( "The cache location %s has a double quote or a line break in it, which can't be used in mod_rewrite rules.", 'wp-super-cache' );
	} else {
		/* translators: %s is the path to the cache directory. */
		$obstacle = __( "The cache location %s is outside your site's document root, so mod_rewrite rules in .htaccess can't serve files from it.", 'wp-super-cache' );
	}

	return sprintf( $obstacle, $cache_path );
}

/**
 * Get the directories that a set of rewrite rules serves cached files from.
 *
 * @since $$next-version$$
 *
 * @param string $rules The plugin's rewrite rules.
 * @return string[] URL paths, sorted.
 */
function wpsc_get_rewrite_rule_paths( $rules ) {
	preg_match_all( '~^\s*RewriteRule\s+\S+\s+"?([^"\r\n]*?/supercache/)%\{~m', $rules, $matches );

	// Older versions could write a double slash, which Apache treats as one.
	$paths = array_unique( preg_replace( '~/+~', '/', $matches[1] ) );
	sort( $paths );

	return $paths;
}

/**
 * Explain what to do about rules in .htaccess that don't match the saved settings.
 *
 * Apache follows the rules whatever the settings say, so old ones go on serving
 * out of date files. If there are no rules PHP serves the cache, so that is only
 * reported when the plugin has just failed to add them.
 *
 * @since $$next-version$$
 *
 * @return string Plain text, or an empty string if there's nothing to do.
 */
function wpsc_get_rewrite_rules_problem() {
	global $is_nginx, $wp_cache_mod_rewrite, $update_mod_rewrite_rules_error;

	if ( $is_nginx ) {
		return '';
	}

	$htaccess_info = wpsc_get_htaccess_info();
	$installed     = wpsc_get_rewrite_rule_paths( $htaccess_info['scrules'] );
	$needed        = $wp_cache_mod_rewrite ? wpsc_get_rewrite_rule_paths( $htaccess_info['rules'] ) : array();

	if ( $installed === $needed || ( ! $installed && ! $update_mod_rewrite_rules_error ) ) {
		return '';
	}

	$htaccess = $htaccess_info['home_path'] . '.htaccess';
	if ( $needed ) {
		/* translators: %s is the path to an .htaccess file. */
		$problem = sprintf( __( 'The plugin\'s rules in %s are missing or point at another cache location, and old rules can serve out of date pages. Click "Update Mod_Rewrite Rules" on the Advanced Settings page. If that fails, replace the lines from # BEGIN WPSuperCache to # END WPSuperCache with the rules it shows.', 'wp-super-cache' ), $htaccess );
	} else {
		/* translators: %s is the path to an .htaccess file. */
		$problem = sprintf( __( 'The plugin\'s old rules are still in %s, so visitors may see out of date pages. Please edit that file and delete the lines from # BEGIN WPSuperCache to # END WPSuperCache.', 'wp-super-cache' ), $htaccess );
	}

	if ( $update_mod_rewrite_rules_error ) {
		$reason = wp_strip_all_tags( str_replace( '<br />', ' ', $update_mod_rewrite_rules_error ) );
		/* translators: %s is an error message. */
		$problem .= ' ' . sprintf( __( 'The plugin could not change the file: %s', 'wp-super-cache' ), $reason );
	}

	return $problem;
}

/**
 * Save the cache delivery method and add or remove the rewrite rules to match.
 *
 * Simple mode is saved if expert mode can't serve the cache from where it is.
 * Call wpsc_get_rewrite_rules_problem() afterwards to find out if the rules couldn't be changed.
 *
 * @since $$next-version$$
 *
 * @param bool $expert True for expert mode, false for simple mode.
 * @return bool False if expert mode was asked for and simple mode was saved instead.
 */
function wpsc_save_delivery_method( $expert ) {
	global $wp_cache_mod_rewrite, $wpsc_expert_mode_refused;

	$use_expert               = $expert && wpsc_expert_mode_can_serve_cache();
	$wpsc_expert_mode_refused = $expert && ! $use_expert;

	if ( $use_expert ) {
		$wp_cache_mod_rewrite = 1;
		add_mod_rewrite_rules();
	} else {
		$wp_cache_mod_rewrite = 0; // cache files served by PHP
		remove_mod_rewrite_rules();
	}
	wp_cache_setting( 'wp_cache_mod_rewrite', $wp_cache_mod_rewrite );

	return ! $wpsc_expert_mode_refused;
}

/**
 * Get the part of a path below a directory.
 *
 * @since $$next-version$$
 *
 * @param string $path      Path to a file or directory.
 * @param string $directory Directory it may be in.
 * @return string|false Path relative to the directory, or false if it isn't in there.
 */
function wpsc_path_below( $path, $directory ) {
	$path      = trailingslashit( wp_normalize_path( $path ) );
	$directory = trailingslashit( wp_normalize_path( $directory ) );

	return strpos( $path, $directory ) === 0 ? substr( $path, strlen( $directory ) ) : false;
}

/**
 * Load the WordPress functions that find and read .htaccess. Only admin pages load them by default.
 *
 * @since $$next-version$$
 */
function wpsc_load_htaccess_functions() {
	require_once ABSPATH . 'wp-admin/includes/file.php'; // get_home_path()
	require_once ABSPATH . 'wp-admin/includes/misc.php'; // extract_from_markers(), insert_with_markers()
}

function wpsc_get_htaccess_info() {
	global $wp_cache_mobile_enabled, $wp_cache_mobile_prefixes, $wp_cache_mobile_browsers, $wp_cache_disable_utf8;
	global $htaccess_path;

	wpsc_load_htaccess_functions();

	if ( isset( $_SERVER[ "PHP_DOCUMENT_ROOT" ] ) ) {
		$document_root = $_SERVER[ "PHP_DOCUMENT_ROOT" ];
		$apache_root = $_SERVER[ "PHP_DOCUMENT_ROOT" ];
	} else {
		$document_root = $_SERVER[ "DOCUMENT_ROOT" ];
		$apache_root = '%{DOCUMENT_ROOT}';
	}
	$content_dir_root = wpsc_get_php_document_root();
	if ( strpos( $document_root, '/kunden/homepages/' ) === 0 ) {
		// https://wordpress.org/support/topic/plugin-wp-super-cache-how-to-get-mod_rewrite-working-on-1and1-shared-hosting?replies=1
		// On 1and1, PHP's directory structure starts with '/homepages'. The
		// Apache directory structure has an extra '/kunden' before it.
		// Also 1and1 does not support the %{DOCUMENT_ROOT} variable in
		// .htaccess files.
		// This prevents the $inst_root from being calculated correctly and
		// means that the $apache_root is wrong.
		//
		// e.g. This is an example of how Apache and PHP see the directory
		// structure on	1and1:
		// Apache: /kunden/homepages/xx/dxxxxxxxx/htdocs/site1/index.html
		// PHP:           /homepages/xx/dxxxxxxxx/htdocs/site1/index.html
		// Here we fix up the paths to make mode_rewrite work on 1and1 shared hosting.
		$apache_root = $document_root;
	}
	$home_path = get_home_path();
	$home_root = parse_url(get_bloginfo('url'));
	$home_root = isset( $home_root[ 'path' ] ) ? trailingslashit( $home_root[ 'path' ] ) : '/';
	if ( isset( $htaccess_path ) ) {
		$home_path = $htaccess_path;
	} elseif (
		$home_root == '/' &&
		$home_path != $_SERVER[ 'DOCUMENT_ROOT' ]
	) {
		$home_path = $_SERVER[ 'DOCUMENT_ROOT' ];
	} elseif (
		$home_root != '/' &&
		$home_path != str_replace( '//', '/', $_SERVER[ 'DOCUMENT_ROOT' ] . $home_root ) &&
		is_dir( $_SERVER[ 'DOCUMENT_ROOT' ] . $home_root )
	) {
		$home_path = str_replace( '//', '/', $_SERVER[ 'DOCUMENT_ROOT' ] . $home_root );
	}

	$home_path = trailingslashit( $home_path );
	// The rewrite rules point at supercache directories, so the home root has to
	// be spelled the way those directories are. See #1081.
	$home_root_lc = str_replace( '//', '/', wpsc_normalize_uri_case( $home_root ) );
	$inst_root = str_replace( '//', '/', '/' . trailingslashit( str_replace( $content_dir_root, '', str_replace( '\\', '/', WP_CONTENT_DIR ) ) ) );
	$wprules = implode( "\n", extract_from_markers( $home_path.'.htaccess', 'WordPress' ) );
	$wprules = str_replace( "RewriteEngine On\n", '', $wprules );
	$wprules = str_replace( "RewriteBase $home_root\n", '', $wprules );
	$scrules = implode( "\n", extract_from_markers( $home_path.'.htaccess', 'WPSuperCache' ) );

	if( substr( get_option( 'permalink_structure' ), -1 ) == '/' ) {
		$condition_rules[] = "RewriteCond %{REQUEST_URI} !^.*[^/]$";
		$condition_rules[] = "RewriteCond %{REQUEST_URI} !^.*//.*$";
	}
	$condition_rules[] = "RewriteCond %{REQUEST_METHOD} !POST";
	$condition_rules[] = "RewriteCond %{QUERY_STRING} ^$";
	// Supercache folders are read by %{SERVER_NAME}, which has no port. See wpsc_host_may_use_supercache().
	$condition_rules[] = wpsc_supercache_port() ? 'RewriteCond %{HTTP_HOST} ^[^:\[]+:' . wpsc_supercache_port() . '$' : 'RewriteCond %{HTTP_HOST} !:';
	$condition_rules[] = 'RewriteCond %{HTTP:Cookie} !^.*(' . wpsc_get_known_user_cookie_pattern() . ').*$';
	$condition_rules[] = "RewriteCond %{HTTP:X-Wap-Profile} !^[a-z0-9\\\"]+ [NC]";
	$condition_rules[] = "RewriteCond %{HTTP:Profile} !^[a-z0-9\\\"]+ [NC]";
	if ( $wp_cache_mobile_enabled ) {
		if ( isset( $wp_cache_mobile_browsers ) && "" != $wp_cache_mobile_browsers )
			$condition_rules[] = "RewriteCond %{HTTP_USER_AGENT} !^.*(" . addcslashes( str_replace( ', ', '|', $wp_cache_mobile_browsers ), ' ' ) . ").* [NC]";
		if ( isset( $wp_cache_mobile_prefixes ) && "" != $wp_cache_mobile_prefixes )
			$condition_rules[] = "RewriteCond %{HTTP_USER_AGENT} !^(" . addcslashes( str_replace( ', ', '|', $wp_cache_mobile_prefixes ), ' ' ) . ").* [NC]";
	}
	$condition_rules = apply_filters( 'supercacherewriteconditions', $condition_rules );

	$cache_url_path = wpsc_get_cache_url_path();

	$rules = "<IfModule mod_rewrite.c>\n";
	$rules .= "RewriteEngine On\n";
	$rules .= "RewriteBase $home_root\n"; // props Chris Messina
	$rules .= "#If you serve pages from behind a proxy you may want to change 'RewriteCond %{HTTPS} on' to something more sensible\n";
	if ( isset( $wp_cache_disable_utf8 ) == false || $wp_cache_disable_utf8 == 0 ) {
		$charset = get_option('blog_charset') == '' ? 'UTF-8' : get_option('blog_charset');
		$rules .= "AddDefaultCharset {$charset}\n";
	}

	$rules .= "CONDITION_RULES";
	$rules .= "RewriteCond %{HTTP:Accept-Encoding} gzip\n";
	$rules .= "RewriteCond %{HTTPS} on\n";
	$rules .= "RewriteCond {$apache_root}{$cache_url_path}supercache/%{SERVER_NAME}{$home_root_lc}$1/index-https.html.gz -f\n";
	$rules .= "RewriteRule ^(.*) \"{$cache_url_path}supercache/%{SERVER_NAME}{$home_root_lc}$1/index-https.html.gz\" [L]\n\n";

	$rules .= "CONDITION_RULES";
	$rules .= "RewriteCond %{HTTP:Accept-Encoding} gzip\n";
	$rules .= "RewriteCond %{HTTPS} !on\n";
	$rules .= "RewriteCond {$apache_root}{$cache_url_path}supercache/%{SERVER_NAME}{$home_root_lc}$1/index.html.gz -f\n";
	$rules .= "RewriteRule ^(.*) \"{$cache_url_path}supercache/%{SERVER_NAME}{$home_root_lc}$1/index.html.gz\" [L]\n\n";

	$rules .= "CONDITION_RULES";
	$rules .= "RewriteCond %{HTTPS} on\n";
	$rules .= "RewriteCond {$apache_root}{$cache_url_path}supercache/%{SERVER_NAME}{$home_root_lc}$1/index-https.html -f\n";
	$rules .= "RewriteRule ^(.*) \"{$cache_url_path}supercache/%{SERVER_NAME}{$home_root_lc}$1/index-https.html\" [L]\n\n";

	$rules .= "CONDITION_RULES";
	$rules .= "RewriteCond %{HTTPS} !on\n";
	$rules .= "RewriteCond {$apache_root}{$cache_url_path}supercache/%{SERVER_NAME}{$home_root_lc}$1/index.html -f\n";
	$rules .= "RewriteRule ^(.*) \"{$cache_url_path}supercache/%{SERVER_NAME}{$home_root_lc}$1/index.html\" [L]\n";
	$rules .= "</IfModule>\n";
	// No rule can serve a cache outside the document root, so updating the rules removes them.
	$rules = false === $cache_url_path ? '' : apply_filters( 'supercacherewriterules', $rules );

	$rules = str_replace( "CONDITION_RULES", implode( "\n", $condition_rules ) . "\n", $rules );

	$gziprules =  "<IfModule mod_mime.c>\n  <FilesMatch \"\\.html\\.gz\$\">\n    ForceType text/html\n    FileETag None\n  </FilesMatch>\n  AddEncoding gzip .gz\n  AddType text/html .gz\n</IfModule>\n";
	$gziprules .= "<IfModule mod_deflate.c>\n  SetEnvIfNoCase Request_URI \.gz$ no-gzip\n</IfModule>\n";

	// Default headers.
	$headers = array(
		'Vary'          => 'Accept-Encoding, Cookie',
		'Cache-Control' => 'max-age=3, must-revalidate',
	);

	// Allow users to override the Vary header with WPSC_VARY_HEADER.
	if ( defined( 'WPSC_VARY_HEADER' ) && ! empty( WPSC_VARY_HEADER ) ) {
		$headers['Vary'] = WPSC_VARY_HEADER;
	}

	// Allow users to override Cache-control header with WPSC_CACHE_CONTROL_HEADER
	if ( defined( 'WPSC_CACHE_CONTROL_HEADER' ) && ! empty( WPSC_CACHE_CONTROL_HEADER ) ) {
		$headers['Cache-Control'] = WPSC_CACHE_CONTROL_HEADER;
	}

	// Allow overriding headers with a filter.
	$headers = apply_filters( 'wpsc_htaccess_mod_headers', $headers );

	// Combine headers into a block of text.
	$headers_text = implode(
		"\n",
		array_map(
			function ( $key, $value ) {
				return "  Header set $key '" . addcslashes( $value, "'" ) . "'";
			},
			array_keys( $headers ),
			array_values( $headers )
		)
	);

	// Pack headers into gziprules (for historic reasons) - TODO refactor the values
	// returned to better reflect the blocks being written.
	if ( $headers_text != '' ) {
		$gziprules .= "<IfModule mod_headers.c>\n$headers_text\n</IfModule>\n";
	}

	// Deafult mod_expires rules.
	$expires_rules = array(
		'ExpiresActive On',
		'ExpiresByType text/html A3',
	);

	// Allow overriding mod_expires rules with a filter.
	$expires_rules = apply_filters( 'wpsc_htaccess_mod_expires', $expires_rules );

	$gziprules .= "<IfModule mod_expires.c>\n";
	$gziprules .= implode(
		"\n",
		array_map(
			function ( $line ) {
				return "  $line";
			},
			$expires_rules
		)
	);
	$gziprules .= "\n</IfModule>\n";

	$gziprules .= "Options -Indexes\n";

	return array(
		'document_root'   => $document_root,
		'apache_root'     => $apache_root,
		'home_path'       => $home_path,
		'home_root'       => $home_root,
		'home_root_lc'    => $home_root_lc,
		'inst_root'       => $inst_root,
		'wprules'         => $wprules,
		'scrules'         => $scrules,
		'condition_rules' => $condition_rules,
		'rules'           => $rules,
		'gziprules'       => $gziprules,
	);
}

function add_mod_rewrite_rules() {
	return update_mod_rewrite_rules();
}

function remove_mod_rewrite_rules() {
	return update_mod_rewrite_rules( false );
}

function update_mod_rewrite_rules( $add_rules = true ) {
	global $cache_path, $update_mod_rewrite_rules_error;

	$update_mod_rewrite_rules_error = false;

	if ( defined( "DO_NOT_UPDATE_HTACCESS" ) ) {
		$update_mod_rewrite_rules_error = ".htaccess update disabled by admin: DO_NOT_UPDATE_HTACCESS defined";
		return false;
	}

	wpsc_load_htaccess_functions();
	$home_path = trailingslashit( get_home_path() );
	$home_root = parse_url( get_bloginfo( 'url' ) );
	$home_root = isset( $home_root[ 'path' ] ) ? trailingslashit( $home_root[ 'path' ] ) : '/';
	if (
		$home_root == '/' &&
		$home_path != $_SERVER[ 'DOCUMENT_ROOT' ]
	) {
		$home_path = $_SERVER[ 'DOCUMENT_ROOT' ];
	} elseif (
		$home_root != '/' &&
		$home_path != str_replace( '//', '/', $_SERVER[ 'DOCUMENT_ROOT' ] . $home_root ) &&
		is_dir( $_SERVER[ 'DOCUMENT_ROOT' ] . $home_root )
	) {
		$home_path = str_replace( '//', '/', $_SERVER[ 'DOCUMENT_ROOT' ] . $home_root );
	}
	$home_path = trailingslashit( $home_path );

	if ( ! file_exists( $home_path . ".htaccess" ) ) {
		$update_mod_rewrite_rules_error = ".htaccess not found: {$home_path}.htaccess";
		return false;
	}

	$generated_rules = wpsc_get_htaccess_info();
	$existing_rules  = implode( "\n", extract_from_markers( $home_path . '.htaccess', 'WPSuperCache' ) );

	$rules = $add_rules ? $generated_rules[ 'rules' ] : '';

	if ( $existing_rules == $rules ) {
		$update_mod_rewrite_rules_error = "rules have not changed";
		return true;
	}

	// Rules for another cache location serve out of date files. They have to go before the page test below,
	// or it would compare an old page with a new one, and a failed test mustn't bring them back.
	$existing_paths = wpsc_get_rewrite_rule_paths( $existing_rules );
	$rules_are_old  = $existing_paths && wpsc_get_rewrite_rule_paths( $rules ) !== $existing_paths;

	if ( empty( $rules ) || $rules_are_old ) {
		$removed = insert_with_markers( $home_path . '.htaccess', 'WPSuperCache', array() );
		if ( ! $removed ) {
			$update_mod_rewrite_rules_error = "problem removing old rules from {$home_path}.htaccess";
		}
		if ( empty( $rules ) || ! $removed ) {
			return $removed;
		}
	}

	if ( $generated_rules[ 'wprules' ] == '' ) {
		$update_mod_rewrite_rules_error = "WordPress rules empty";
		return false;
	}

	$url = trailingslashit( get_bloginfo( 'url' ) );
	$original_page = wp_remote_get( $url, array( 'timeout' => 60, 'blocking' => true ) );
	if ( is_wp_error( $original_page ) ) {
		$update_mod_rewrite_rules_error = "Problem loading page";
		return false;
	}

	$backup_filename      = $cache_path . 'htaccess.' . wp_rand() . '.php';
	$backup_file_contents = file_get_contents( $home_path . '.htaccess' );
	file_put_contents( $backup_filename, "<" . "?php die(); ?" . ">" . $backup_file_contents );
	$existing_gzip_rules = implode( "\n", extract_from_markers( $cache_path . '.htaccess', 'supercache' ) );
	if ( $existing_gzip_rules != $generated_rules[ 'gziprules' ] ) {
		insert_with_markers( $cache_path . '.htaccess', 'supercache', explode( "\n", $generated_rules[ 'gziprules' ] ) );
	}
	$wprules = extract_from_markers( $home_path . '.htaccess', 'WordPress' );
	wpsc_remove_marker( $home_path . '.htaccess', 'WordPress' ); // remove original WP rules so SuperCache rules go on top
	if ( insert_with_markers( $home_path . '.htaccess', 'WPSuperCache', explode( "\n", $rules ) ) && insert_with_markers( $home_path . '.htaccess', 'WordPress', $wprules ) ) {
		$new_page = wp_remote_get( $url, array( 'timeout' => 60, 'blocking' => true ) );
		$restore_backup = false;
		if ( is_wp_error( $new_page ) ) {
			$restore_backup = true;
			$update_mod_rewrite_rules_error = "Error testing page with new .htaccess rules: " . $new_page->get_error_message() . ".";
			wp_cache_debug( 'update_mod_rewrite_rules: failed to update rules. error fetching second page: ' . $new_page->get_error_message() );
		} elseif ( $new_page[ 'body' ] != $original_page[ 'body' ] ) {
			$restore_backup = true;
			$update_mod_rewrite_rules_error = "Page test failed as pages did not match with new .htaccess rules.";
			wp_cache_debug( 'update_mod_rewrite_rules: failed to update rules. page test failed as pages did not match. Files dumped in ' . $cache_path . ' for inspection.' );
			wp_cache_debug( 'update_mod_rewrite_rules: original page: 1-' . md5( $original_page[ 'body' ] ) . '.txt' );
			wp_cache_debug( 'update_mod_rewrite_rules: new page: 1-' . md5( $new_page[ 'body' ] ) . '.txt' );
			file_put_contents( $cache_path . '1-' . md5( $original_page[ 'body' ] ) . '.txt', $original_page[ 'body' ] );
			file_put_contents( $cache_path . '2-' . md5( $new_page[ 'body' ] ) . '.txt', $new_page[ 'body' ] );
		}

		if ( $restore_backup ) {
			global $wp_cache_debug;
			file_put_contents( $home_path . '.htaccess', $backup_file_contents );
			unlink( $backup_filename );
			if ( $wp_cache_debug ) {
				$update_mod_rewrite_rules_error .= "<br />See debug log for further details";
			} else {
				$update_mod_rewrite_rules_error .= "<br />Enable debug log on Debugging page for further details and try again";
			}

			return false;
		}
	} else {
		file_put_contents( $home_path . '.htaccess', $backup_file_contents );
		unlink( $backup_filename );
		$update_mod_rewrite_rules_error = "problem inserting rules in .htaccess and original .htaccess restored";
		return false;
	}

	return true;
}
