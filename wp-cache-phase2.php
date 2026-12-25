<?php
/*
 * WP Super Cache Phase 2 file.
 * This file is included by the files wp-cache.php and wp-cache-phase1.php
 * It has all the code for caching and serving requests.
 */

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- TODO: Fix or determine for sure that these should not be fixed.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- TODO: Fix or determine for sure that these should not be fixed.

function gzip_accepted() {
	if ( 1 == ini_get( 'zlib.output_compression' ) || 'on' == strtolower( ini_get( 'zlib.output_compression' ) ) ) { // don't compress WP-Cache data files when PHP is already doing it
		return false;
	}

	if ( ! isset( $_SERVER['HTTP_ACCEPT_ENCODING'] ) || ( isset( $_SERVER['HTTP_ACCEPT_ENCODING'] ) && strpos( $_SERVER['HTTP_ACCEPT_ENCODING'], 'gzip' ) === false ) ) {
		return false;
	}
	return 'gzip';
}

function setup_blog_cache_dir() {
	global $blog_cache_dir, $cache_path;
	if ( false == @is_dir( $blog_cache_dir ) ) {
		@mkdir( $cache_path . 'blogs' );
		@mkdir( $blog_cache_dir );
	}

	if ( false == @is_dir( $blog_cache_dir . 'meta' ) ) {
		@mkdir( $blog_cache_dir . 'meta' );
	}
}

function get_wp_cache_key( $url = false ) {
	global $wp_cache_request_uri, $wp_cache_gzip_encoding, $WPSC_HTTP_HOST;
	if ( ! $url ) {
		// The URI as phase 1 looked the page up, before wp_cache_postload() ran
		// esc_url_raw() on it.
		$url = $GLOBALS['wpsc_unsanitized_request_uri'] ?? $wp_cache_request_uri;
	}
	$server_port = isset( $_SERVER['SERVER_PORT'] ) ? intval( $_SERVER['SERVER_PORT'] ) : 0;

	$url = preg_replace( '/#.*$/', '', $url );
	// Nothing separates the URI from the gzip marker or cookie hash after it, so
	// an ambiguous URI is made to end in a newline, which a real request URI
	// can't contain. A URI already ending in a newline gets another, so it can't
	// produce one of those keys. When the gzip marker is present it separates
	// them already, so those keys are left alone.
	if ( empty( $wp_cache_gzip_encoding ) && ( str_ends_with( $url, 'gzip' ) || preg_match( '/[0-9a-f]{32}$/', $url ) || str_ends_with( $url, "\n" ) ) ) {
		$url .= "\n";
	}

	// Prepare a tag to include in the cache key if the request is anything other than text/html
	$accept = wpsc_get_accept_header();
	if ( $accept === 'text/html' ) {
		$accept_tag = '';
	} else {
		$accept_tag = '-' . $accept;
	}

	return do_cacheaction(
		'wp_cache_key',
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		wp_cache_check_mobile( $WPSC_HTTP_HOST . $server_port . preg_replace( '/#.*$/', '', $url ) . $wp_cache_gzip_encoding . wp_cache_get_cookies_values() . '-' . wpsc_get_accept_header() . $accept_tag )
	);
}

/**
 * Parse a partial URL (only the path and query components).
 *
 * @param string $partial_uri - The path and query component of a URI to parse.
 */
function wpsc_parse_partial_url( $partial_uri ) {
	global $WPSC_HTTP_HOST;

	$scheme = wpsc_is_https() ? 'https://' : 'http://';
	return parse_url( $scheme . $WPSC_HTTP_HOST . $partial_uri );
}

function wpsc_remove_tracking_params_from_uri( $uri ) {
	global $wpsc_tracking_parameters, $wpsc_ignore_tracking_parameters;

	if ( ! isset( $wpsc_ignore_tracking_parameters ) || ! $wpsc_ignore_tracking_parameters ) {
		return $uri;
	}

	if ( ! isset( $wpsc_tracking_parameters ) || empty( $wpsc_tracking_parameters ) ) {
		return $uri;
	}

	$parsed_url = wpsc_parse_partial_url( $uri );
	if ( false === $parsed_url ) {
		wp_cache_debug( 'wpsc_remove_tracking_params_from_uri: could not parse URL. Leaving it unchanged.' );
		return $uri;
	}
	$query = array();

	if ( isset( $parsed_url['query'] ) ) {
		parse_str( $parsed_url['query'], $query );
		foreach ( $wpsc_tracking_parameters as $param_name ) {
			unset( $query[ $param_name ] );
			unset( $_GET[ $param_name ] );
		}
	}
	$path  = isset( $parsed_url['path'] ) ? $parsed_url['path'] : '';
	$query = ! empty( $query ) ? '?' . http_build_query( $query ) : '';

	if ( empty( $_GET ) ) {
		$_SERVER['REQUEST_URI'] = strtok( $_SERVER['REQUEST_URI'], '?' );
	}

	if ( $uri !== $path . $query ) {
		wp_cache_debug( 'Removed tracking parameters from URL. Returning ' . $path . $query );
	}

	return $path . $query;
}

function wp_super_cache_init() {
	global $wp_cache_key, $key, $blogcacheid, $file_prefix, $blog_cache_dir, $meta_file, $cache_file, $cache_filename, $meta_pathname;

	$wp_cache_key = get_wp_cache_key();
	$key          = $blogcacheid . md5( $wp_cache_key );
	$wp_cache_key = $blogcacheid . $wp_cache_key;

	$cache_filename = $file_prefix . $key . '.php';
	$meta_file      = $file_prefix . $key . '.php';

	$cache_file = wpsc_get_realpath( $blog_cache_dir );

	if ( $cache_file ) {
		$cache_file .= '/' . $cache_filename;
	}

	$meta_pathname = wpsc_get_realpath( $blog_cache_dir . 'meta/' );

	if ( $meta_pathname ) {
		$meta_pathname .= '/' . $meta_file;
	}

	return compact( 'key', 'cache_filename', 'meta_file', 'cache_file', 'meta_pathname' );
}

/**
 * Whether this Host may read and write supercache files.
 *
 * Supercache folders are named after the Host with everything from the first
 * colon cut off, and mod_rewrite reads them by %{SERVER_NAME}, which has no
 * port either. A Host with a port would share the folder of the Host without
 * one. The home URL can't settle which port is the real one, because the sites
 * that are hurt are the ones that build it from the Host. So a Host with a port,
 * or an IPv6 literal, uses only wp-cache files, whose key keeps the whole Host.
 *
 * A site served on a port can name it in WPSC_SUPERCACHE_PORT. Only a Host with
 * exactly that port then uses supercache files. A Host without a port is left
 * out, because it names the same folder.
 *
 * @param string   $host Host header, lowercased.
 * @param int|null $port The one port that uses supercache files, 0 for none. Null reads WPSC_SUPERCACHE_PORT.
 * @return bool
 */
function wpsc_host_may_use_supercache( $host, $port = null ) {
	if ( null === $port ) {
		$port = wpsc_supercache_port();
	}

	if ( $port > 0 ) {
		return 1 === preg_match( '/^[^:\[]+:' . $port . '$/D', $host );
	}

	return false === strpos( $host, ':' );
}

/**
 * The port named in WPSC_SUPERCACHE_PORT.
 *
 * @return int The port, or 0 if none or not a valid port.
 */
function wpsc_supercache_port() {
	if ( ! defined( 'WPSC_SUPERCACHE_PORT' ) ) {
		return 0;
	}

	$port = filter_var(
		WPSC_SUPERCACHE_PORT,
		FILTER_VALIDATE_INT,
		array(
			'options' => array(
				'min_range' => 1,
				'max_range' => 65535,
			),
		)
	);
	return false === $port ? 0 : $port;
}

function wp_cache_serve_cache_file() {
	global $key, $blogcacheid, $wp_cache_request_uri, $file_prefix, $blog_cache_dir, $meta_file, $cache_file, $cache_filename, $meta_pathname, $wp_cache_gzip_encoding, $meta;
	global $cache_compression, $wp_cache_slash_check, $wp_supercache_304, $wp_cache_home_path, $wp_cache_no_cache_for_get;
	global $wp_cache_disable_utf8, $wp_cache_mfunc_enabled, $wpsc_served_header;

	if ( wpsc_is_backend() ) {
		wp_cache_debug( 'Not serving wp-admin requests.', 5 );
		return false;
	}

	if ( $wp_cache_no_cache_for_get && wpsc_is_get_query() ) {
		wp_cache_debug( 'Non empty GET request. Caching disabled on settings page. ' . wpsc_dump_get_request(), 1 );
		return false;
	}

	if ( defined( 'WPSC_SERVE_DISABLED' ) ) {
		wp_cache_debug( 'wp_cache_serve_cache_file: WPSC_SERVE_DISABLED defined. Not serving cached files.' );
		return false;
	}

	if ( wpsc_get_accept_header() !== 'text/html' ) {
		wp_cache_debug( 'wp_cache_serve_cache_file: visitor does not accept text/html. Not serving cached file.' );
		return false;
	}

	extract( wp_super_cache_init() ); // $key, $cache_filename, $meta_file, $cache_file, $meta_pathname

	// Look for wp-cache file + meta file for the current URL
	// If we can't find them, we will look for supercache html files. These files don't have any meta data
	// which is why the code below does more work setting up the headers, etc.
	if (
		! defined( 'WPSC_SUPERCACHE_ONLY' ) &&
		(
			( $cache_file && file_exists( $cache_file ) ) ||
			file_exists( get_current_url_supercache_dir() . 'meta-' . $cache_filename )
		)
	) {
		if ( file_exists( get_current_url_supercache_dir() . 'meta-' . $cache_filename ) ) {
			$cache_file    = get_current_url_supercache_dir() . $cache_filename;
			$meta_pathname = get_current_url_supercache_dir() . 'meta-' . $cache_filename;
		} elseif ( ! file_exists( $cache_file ) ) {
			wp_cache_debug( 'wp_cache_serve_cache_file: found cache file but then it disappeared!' );
			return false;
		}

		if ( ! $meta_pathname ) {
			wp_cache_debug( 'wp_cache_serve_cache_file: meta pathname is empty. Could not load wp-cache meta file.' );
			return true;
		}

		wp_cache_debug( "wp-cache file exists: $cache_file", 5 );
		if ( ! ( $meta = json_decode( wp_cache_get_legacy_cache( $meta_pathname ), true ) ) ) {
			wp_cache_debug( "couldn't load wp-cache meta file", 5 );
			return true;
		}
		if ( is_array( $meta ) == false ) {
			wp_cache_debug( "meta array corrupt, deleting $meta_pathname and $cache_file", 1 );
			@unlink( $meta_pathname );
			@unlink( $cache_file );
			return true;
		}
	} else { // no wp-cache file, look for a supercache file
		global $wpsc_save_headers;
		global $cache_max_time;
		// last chance, check if a supercache file exists. Just in case .htaccess rules don't work on this host
		$file               = get_current_url_supercache_dir() . supercache_filename();
		$supercache_blocker = wpsc_supercache_blocker();
		if ( false == file_exists( $file ) ) {
			wp_cache_debug( "No Super Cache file found for current URL: $file" );
			return false;
		} elseif ( wpsc_is_get_query() ) {
			wp_cache_debug( 'GET array not empty. Cannot serve a supercache file. ' . wpsc_dump_get_request() );
			return false;
		} elseif ( '' !== $supercache_blocker ) {
			wp_cache_debug( "$supercache_blocker. Cannot serve a supercache file." );
			return false;
		} elseif ( wp_cache_get_cookies_values() != '' ) {
			wp_cache_debug( 'Cookies found. Cannot serve a supercache file. ' . wp_cache_get_cookies_values() );
			return false;
		} elseif ( wpsc_get_accept_header() !== 'text/html' ) {
			wp_cache_debug( 'Accept header is not text/html. Cannot serve supercache file.' . wp_cache_get_cookies_values() );
			return false;
		} elseif ( isset( $wpsc_save_headers ) && $wpsc_save_headers ) {
			wp_cache_debug( 'Saving headers. Cannot serve a supercache file.' );
			return false;
		} elseif ( $cache_max_time > 0 && ( filemtime( $file ) + $cache_max_time ) < time() ) {
			wp_cache_debug( sprintf( 'Cache has expired and is older than %d seconds old.', $cache_max_time ) );
			return false;
		}

		if ( isset( $wp_cache_mfunc_enabled ) == false ) {
			$wp_cache_mfunc_enabled = 0;
		}

		if ( false == isset( $wp_cache_home_path ) ) {
			$wp_cache_home_path = '/';
		}

		// make sure ending slashes are ok
		if ( $wp_cache_request_uri == $wp_cache_home_path || ( $wp_cache_slash_check && substr( $wp_cache_request_uri, -1 ) == '/' ) || ( $wp_cache_slash_check == 0 && substr( $wp_cache_request_uri, -1 ) != '/' ) ) {

			if ( $wp_cache_mfunc_enabled == 0 ) {
				// get data from file
				if ( $wp_cache_gzip_encoding ) {
					if ( file_exists( $file . '.gz' ) ) {
						$cachefiledata = file_get_contents( $file . '.gz' );

						if ( false === $cachefiledata ) {
							wp_cache_debug( 'The cached gzip file could not be read. Must generate a new one.' );
							return false;
						}

						wp_cache_debug( "Fetched gzip static page data from supercache file using PHP. File: $file.gz" );
					} else {
						$cachefiledata = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

						if ( false === $cachefiledata ) {
							wp_cache_debug( 'The cached file could not be read. Must generate a new one.' );
							return false;
						}

						$cachefiledata = gzencode( $cachefiledata, 6, FORCE_GZIP );
						wp_cache_debug( "Fetched static page data from supercache file using PHP and gzipped it. File: $file" );
					}
				} else {
					$cachefiledata = file_get_contents( $file );

					if ( false === $cachefiledata ) {
						wp_cache_debug( 'The cached file could not be read. Must generate a new one.' );
						return false;
					}

					wp_cache_debug( "Fetched static page data from supercache file using PHP. File: $file" );
				}
			} else {
				// get dynamic data from filtered file
				$cachefiledata = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

				if ( false === $cachefiledata ) {
					wp_cache_debug( 'The cached file could not be read. Must generate a new one.' );
					return false;
				}

				$cachefiledata = do_cacheaction( 'wpsc_cachedata', $cachefiledata );
				if ( $wp_cache_gzip_encoding ) {
					$cachefiledata = gzencode( $cachefiledata, 6, FORCE_GZIP );
					wp_cache_debug( "Fetched dynamic page data from supercache file using PHP and gzipped it. File: $file" );
				} else {
					wp_cache_debug( "Fetched dynamic page data from supercache file using PHP. File: $file" );
				}
			}

			if ( isset( $wp_cache_disable_utf8 ) == false || $wp_cache_disable_utf8 == 0 ) {
				header( 'Content-type: text/html; charset=UTF-8' );
			}

			if ( defined( 'WPSC_VARY_HEADER' ) ) {
				if ( WPSC_VARY_HEADER != '' ) {
					header( 'Vary: ' . WPSC_VARY_HEADER );
				}
			} else {
				header( 'Vary: Accept-Encoding, Cookie' );
			}
			if ( defined( 'WPSC_CACHE_CONTROL_HEADER' ) ) {
				if ( WPSC_CACHE_CONTROL_HEADER != '' ) {
					header( 'Cache-Control: ' . WPSC_CACHE_CONTROL_HEADER );
				}
			} else {
				header( 'Cache-Control: max-age=3, must-revalidate' );
			}
			$size = ( function_exists( 'mb_strlen' ) && function_exists( 'is_utf8_charset' ) ) ? mb_strlen( $cachefiledata, '8bit' ) : strlen( $cachefiledata );
			if ( $wp_cache_gzip_encoding ) {
				if ( isset( $wpsc_served_header ) && $wpsc_served_header ) {
					header( 'X-WP-Super-Cache: Served supercache gzip file from PHP' );
				}
				header( 'Content-Encoding: ' . $wp_cache_gzip_encoding );
				header( 'Content-Length: ' . $size );
			} elseif ( $wp_supercache_304 ) {
				if ( isset( $wpsc_served_header ) && $wpsc_served_header ) {
					header( 'X-WP-Super-Cache: Served supercache 304 file from PHP' );
				}
				header( 'Content-Length: ' . $size );
			} elseif ( isset( $wpsc_served_header ) && $wpsc_served_header ) {
				header( 'X-WP-Super-Cache: Served supercache file from PHP' );
			}

			// don't try to match modified dates if using dynamic code.
			if ( $wp_cache_mfunc_enabled == 0 && $wp_supercache_304 ) {
				wp_cache_debug( 'wp_cache_serve_cache_file: checking age of cached vs served files.' );
				$headers         = wpsc_apache_request_headers();
				$remote_mod_time = isset( $headers['If-Modified-Since'] ) ? $headers['If-Modified-Since'] : null;

				if ( $remote_mod_time === null && isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ) {
					$remote_mod_time = $_SERVER['HTTP_IF_MODIFIED_SINCE'];
				}

				$local_mod_time = gmdate( 'D, d M Y H:i:s', filemtime( $file ) ) . ' GMT';
				if ( $remote_mod_time !== null && $remote_mod_time == $local_mod_time ) {
					wp_cache_debug( 'wp_cache_serve_cache_file: Send 304 Not Modified header.' );
					header( $_SERVER['SERVER_PROTOCOL'] . ' 304 Not Modified' );
					exit( 0 );
				} else {
					wp_cache_debug( 'wp_cache_serve_cache_file: 304 browser caching not possible as timestamps differ.' );
				}
				header( 'Last-Modified: ' . $local_mod_time );
			}

			echo $cachefiledata;
			exit( 0 );
		} else {
			wp_cache_debug( 'No wp-cache file exists. Must generate a new one.' );
			return false;
		}
	}

	$cache_file = do_cacheaction( 'wp_cache_served_cache_file', $cache_file );
	// Sometimes the gzip headers are lost. Make sure html returned isn't compressed!
	$do_not_serve_gzip_data = true;
	if ( $cache_compression && $wp_cache_gzip_encoding ) {
		if ( ! in_array( 'Content-Encoding: ' . $wp_cache_gzip_encoding, $meta['headers'], true ) ) {
			wp_cache_debug( 'GZIP headers not found. Force uncompressed output.' );
		} else {
			$do_not_serve_gzip_data = false;
			if ( isset( $meta['dynamic'] ) ) {
				unset( $meta['headers']['Content-Length'] ); // this is set later after the output data is compressed
			}
			wp_cache_debug( 'GZIP headers found. Serving compressed output.' );
		}
	}

	foreach ( $meta['headers'] as $t => $header ) {
		// godaddy fix, via http://blog.gneu.org/2008/05/wp-supercache-on-godaddy/ and http://www.littleredrails.com/blog/2007/09/08/using-wp-cache-on-godaddy-500-error/
		if ( strpos( $header, 'Last-Modified:' ) === false ) {
			header( $header );
			wp_cache_debug( 'Sending Header: ' . $header );
		}
	}
	if ( isset( $wpsc_served_header ) && $wpsc_served_header ) {
		header( 'X-WP-Super-Cache: Served WPCache cache file' );
	}
	if ( isset( $meta['dynamic'] ) ) {
		wp_cache_debug( 'Serving wp-cache dynamic file', 5 );
		if ( $do_not_serve_gzip_data ) {
			// attempt to uncompress the cached file just in case it's gzipped
			$cache        = wp_cache_get_legacy_cache( $cache_file );
			$uncompressed = @gzuncompress( $cache );
			if ( $uncompressed ) {
				wp_cache_debug( 'Uncompressed gzipped cache from wp-cache: ' . $cache_file );
				$cache = $uncompressed;
				unset( $uncompressed );
			}
			$cache = do_cacheaction( 'wpsc_cachedata', $cache );
		} else {
			wp_cache_debug( 'Compressed cache data from wp-cache: ' . $cache_file );
			$cache = gzencode(
				do_cacheaction(
					'wpsc_cachedata',
					wp_cache_get_legacy_cache( $cache_file )
				),
				6,
				FORCE_GZIP
			);
			$size  = ( function_exists( 'mb_strlen' ) && function_exists( 'is_utf8_charset' ) ) ? mb_strlen( $cache, '8bit' ) : strlen( $cache );
			wp_cache_debug( 'Sending Header: Content-Length: ' . $size );
			header( 'Content-Length: ' . $size );
		}
	} elseif ( $do_not_serve_gzip_data ) {
		$cache        = wp_cache_get_legacy_cache( $cache_file );
		$uncompressed = @gzuncompress( $cache ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- there is a small chance the cache isn't gzipped despite being configured to be.
		if ( $uncompressed ) {
			$cache = $uncompressed;
			unset( $uncompressed );
			wp_cache_debug( 'Uncompressed gzipped cache data from wp-cache file: ' . $cache_file );
		} else {
			wp_cache_debug( 'Sending already uncompressed cache file from wp-cache to browser: ' . $cache_file );
		}
	} else {
		wp_cache_debug( 'Sending wp-cache file to browser: ' . $cache_file );
		$cache = wp_cache_get_legacy_cache( $cache_file );
	}
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- this is the cached version of the current page. It will have been escaped already.
	echo $cache;
	wp_cache_debug( 'exit request', 5 );
	die( 0 );
}

function wp_cache_get_legacy_cache( $cache_file ) {
	return substr( @file_get_contents( $cache_file ), 15 );
}

function wp_cache_postload() {
	global $cache_enabled, $wp_super_cache_late_init;
	global $wp_cache_request_uri;

	if ( empty( $wp_cache_request_uri ) ) {
		wp_cache_debug( 'wp_cache_postload: no request uri configured. Not running.' );
		return false;
	}

	// have to sanitize here because formatting.php is loaded after wp_cache_request_uri is set
	$wp_cache_request_uri = esc_url_raw( wp_unslash( $wp_cache_request_uri ) );

	if ( ! $cache_enabled ) {
		return true;
	}

	if ( isset( $wp_super_cache_late_init ) && true == $wp_super_cache_late_init ) {
		wp_cache_debug( 'Supercache Late Init: add wp_cache_serve_cache_file to init', 3 );
		add_action( 'init', 'wp_cache_late_loader', 9999 );
	} else {
		wp_super_cache_init();
		wp_cache_phase2();
	}
}

function wp_cache_late_loader() {
	wp_cache_debug( 'Supercache Late Loader running on init', 3 );
	wp_cache_serve_cache_file();
	wp_cache_phase2();
}

function wpsc_get_auth_cookies() {
	static $cached_cookies;

	if ( isset( $cached_cookies ) && is_array( $cached_cookies ) ) {
		return $cached_cookies;
	}

	$cookies = array_keys( $_COOKIE );
	if ( empty( $cookies ) ) {
		return array();
	}

	$auth_cookies      = array();
	$duplicate_cookies = array();

	$wp_cookies = array(
		'AUTH_COOKIE'        => 'wordpress_',
		'SECURE_AUTH_COOKIE' => 'wordpress_sec_',
		'LOGGED_IN_COOKIE'   => 'wordpress_logged_in_',
	);

	foreach ( $wp_cookies as $cookie_const => $cookie_prefix ) {
		$cookie_key = strtolower( $cookie_const );

		if ( defined( $cookie_const ) ) {
			if ( in_array( constant( $cookie_const ), $cookies, true ) ) {
				$auth_cookies[ $cookie_key ] = constant( $cookie_const );
			}

			continue;
		}

		$found_cookies = preg_grep( '`^' . preg_quote( $cookie_prefix, '`' ) . '([0-9a-f]+)$`', $cookies );

		if ( count( $found_cookies ) === 1 ) {
			$auth_cookies[ $cookie_key ] = reset( $found_cookies );
		} elseif ( count( $found_cookies ) > 1 ) {
			$duplicate_cookies           = array_merge( $duplicate_cookies, $found_cookies );
			$auth_cookies[ $cookie_key ] = $found_cookies;
		}
	}

	$cookie_hash   = defined( 'COOKIEHASH' ) ? COOKIEHASH : '';
	$other_cookies = array(
		'comment_cookie'       => 'comment_author_',
		// A commenter may hold only the email or URL cookie, when the name was left blank.
		'comment_email_cookie' => 'comment_author_email_',
		'comment_url_cookie'   => 'comment_author_url_',
		'postpass_cookie'      => 'wp-postpass_',
	);

	foreach ( $other_cookies as $cookie_key => $cookie_prefix ) {

		if ( $cookie_hash ) {
			if ( in_array( $cookie_prefix . $cookie_hash, $cookies, true ) ) {
				$auth_cookies[ $cookie_key ] = $cookie_prefix . $cookie_hash;
			}

			continue;
		}

		$found_cookies = preg_grep( '`^' . preg_quote( $cookie_prefix, '`' ) . '([0-9a-f]+)$`', $cookies );

		if ( count( $found_cookies ) === 1 ) {
			$auth_cookies[ $cookie_key ] = reset( $found_cookies );
		} elseif ( count( $found_cookies ) > 1 ) {
			$duplicate_cookies           = array_merge( $duplicate_cookies, $found_cookies );
			$auth_cookies[ $cookie_key ] = $found_cookies;
		}
	}

	if ( ! $duplicate_cookies ) {
		$cached_cookies = $auth_cookies;
	}

	if ( empty( $auth_cookies ) ) {
		wp_cache_debug( 'wpsc_get_auth_cookies: no auth cookies detected', 5 );
	} elseif ( $duplicate_cookies ) {
		wp_cache_debug( 'wpsc_get_auth_cookies: duplicate cookies detected( ' . implode( ', ', $duplicate_cookies ) . ' )', 5 );
	} else {
		wp_cache_debug( 'wpsc_get_auth_cookies: cookies detected: ' . implode( ', ', $auth_cookies ), 5 );
	}

	return $auth_cookies;
}

/**
 * Returns a string containing a sanitized version of the Accept header.
 * For now, this can only respond with `text/html` or `application/json` -
 * used to differentiate between pages which may or may not be cacheable.
 */
function wpsc_get_accept_header() {
	static $accept = 'N/A';

	if ( $accept === 'N/A' ) {
		$accept_headers = apply_filters( 'wpsc_accept_headers', array( 'application/json', 'application/activity+json', 'application/ld+json' ) );
		$accept_headers = array_map( 'strtolower', $accept_headers );
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- $raw is checked and set below.
		$raw = isset( $_SERVER['HTTP_ACCEPT'] ) ? strtolower( filter_var( $_SERVER['HTTP_ACCEPT'] ) ) : '';

		$accept = empty( $raw ) ? 'text/html' : wpsc_parse_accept_header( $raw, $accept_headers );

		wp_cache_debug( 'ACCEPT: ' . $accept );
	}

	return $accept;
}

/**
 * Classify an Accept header as 'text/html' or 'application/json'.
 *
 * Parses RFC 7231 §5.3.2 quality values (q=) so that a request where
 * text/html has a higher or equal q-value than any known JSON type is
 * correctly served from cache. The previous str_contains() approach treated
 * any mention of a JSON media type as a JSON request, regardless of priority.
 *
 * Classification rules:
 * - Classify as 'application/json' only when a known JSON type has a
 *   strictly higher q-value than text/html.
 * - Ties, or text/html strictly higher, resolve to 'text/html'.
 * - If text/html is absent, its effective q-value is 0.0. The *\/* wildcard
 *   is intentionally not applied to text/html: a JSON client sending
 *   "application/json, *\/*" would otherwise receive cached HTML.
 * - Malformed q-values (non-numeric, out-of-range) are treated as q=1.0.
 *
 * @param string   $raw_accept Lowercased, non-empty Accept header value.
 * @param string[] $json_types Media types to treat as JSON (from wpsc_accept_headers filter).
 * @return string 'text/html' or 'application/json'.
 */
function wpsc_parse_accept_header( $raw_accept, $json_types ) {
	$html_q = null; // null = not explicitly present in Accept header.
	$json_q = 0.0;

	foreach ( explode( ',', $raw_accept ) as $part ) {
		$segments   = explode( ';', trim( $part ) );
		$media_type = trim( $segments[0] );
		$q          = 1.0; // Default q-value per RFC 7231 §5.3.1.

		for ( $i = 1, $len = count( $segments ); $i < $len; $i++ ) {
			$param = ltrim( $segments[ $i ] );
			if ( strncmp( $param, 'q=', 2 ) === 0 ) {
				$q_str = substr( $param, 2 );
				$q     = is_numeric( $q_str ) ? max( 0.0, min( 1.0, (float) $q_str ) ) : 1.0;
				break;
			}
		}

		if ( 'text/html' === $media_type ) {
			$html_q = null === $html_q ? $q : max( $html_q, $q );
		}

		if ( in_array( $media_type, $json_types, true ) ) {
			$json_q = max( $json_q, $q );
		}
	}

	// Effective html q: explicit text/html only. A */* wildcard must not lift
	// text/html above an explicitly requested JSON type, or JSON/Fediverse
	// clients sending e.g. "application/json, */*" get served cached HTML.
	$effective_html_q = ( null !== $html_q ) ? $html_q : 0.0;

	return $json_q > $effective_html_q ? 'application/json' : 'text/html';
}

function wp_cache_get_cookies_values() {
	global $wpsc_cookies;
	static $string = '';

	if ( $string != '' ) {
		wp_cache_debug( "wp_cache_get_cookies_values: cached: $string" );
		return $string;
	}

	$string = wpsc_get_auth_cookie_values( $_COOKIE );

	// If you use this hook, make sure you update your .htaccess rules with the same conditions
	$string = do_cacheaction( 'wp_cache_get_cookies_values', $string );

	if (
		isset( $wpsc_cookies ) &&
		is_array( $wpsc_cookies )
	) {
		foreach ( $wpsc_cookies as $name ) {
			// Same reason as wpsc_get_auth_cookie_values(): a cookie sent as name[]=value
			// arrives as an array, and concatenating it yields the literal string "Array"
			// for every sender, plus a PHP warning raised inside the output buffer.
			if ( isset( $_COOKIE[ $name ] ) && is_scalar( $_COOKIE[ $name ] ) ) {
				wp_cache_debug( "wp_cache_get_cookies_values - found extra cookie: $name" );
				$string .= $name . '=' . $_COOKIE[ $name ] . ',';
			}
		}
	}

	if ( $string != '' ) {
		$string = md5( $string );
	}

	wp_cache_debug( "wp_cache_get_cookies_values: return: $string", 5 );
	return $string;
}

/**
 * Collect the values of the auth cookies that identify a non-anonymous visitor.
 *
 * The result is hashed into the cache key, so it decides whether a request is
 * stored and served as anonymous. Returning an empty string for a visitor who
 * is in fact logged in (or holds a post password or comment cookie) collapses
 * their cache key onto the anonymous one, and the personalised page they were
 * served is written to the supercache file every anonymous visitor then gets.
 *
 * Iteration is by foreach for that reason. The previous
 * `while ( $key = key( $_COOKIE ) )` loop stopped on any falsy key, and PHP
 * casts a cookie named "0" to integer key 0, which is falsy. A cookie named
 * "0" sent ahead of the auth cookies ended the scan before it reached them.
 *
 * Not to be confused with wpsc_get_auth_cookies(), which answers a different
 * question: it returns cookie *names*, covers wordpress_ and wordpress_sec_ as
 * well, and anchors the hash suffix. This one returns the values that go into
 * the cache key, and matches the same three prefixes the .htaccess rules do.
 *
 * The values are concatenated in the order the cookies arrive, so cache keys are
 * order-sensitive. That is pre-existing behaviour and changing it would move
 * every existing cache entry.
 *
 * @param array $cookies Cookie array, normally $_COOKIE.
 * @return string Comma-terminated auth cookie values, empty when none match.
 */
function wpsc_get_auth_cookie_values( $cookies ) {
	if ( defined( 'COOKIEHASH' ) ) {
		$cookiehash = preg_quote( constant( 'COOKIEHASH' ), '/' );
	} else {
		$cookiehash = '';
	}
	// A commenter may hold only the email or URL cookie, when the name was left blank.
	$regex = "/^wp-postpass_$cookiehash|^comment_author_(?:email_|url_)?$cookiehash";
	if ( defined( 'LOGGED_IN_COOKIE' ) ) {
		// Escaped for the '/' delimiter: a site that redefines LOGGED_IN_COOKIE with
		// a slash in it would otherwise break the pattern, and preg_match() returning
		// false makes every logged-in visitor look anonymous.
		$regex .= '|^' . preg_quote( constant( 'LOGGED_IN_COOKIE' ), '/' );
	} else {
		$regex .= "|^wordpress_logged_in_$cookiehash";
	}
	$regex .= '/';

	$string = '';

	foreach ( (array) $cookies as $key => $value ) {
		// A cookie sent as name[]=value arrives as an array and is never a valid auth cookie.
		if ( ! is_scalar( $value ) ) {
			continue;
		}

		if ( preg_match( $regex, (string) $key ) ) {
			wp_cache_debug( 'wp_cache_get_cookies_values: Login/postpass cookie detected' );
			$string .= $value . ',';
		}
	}

	return $string;
}

function add_cacheaction( $action, $func ) {
	global $wp_supercache_actions;
	$wp_supercache_actions[ $action ][] = $func;
}

function do_cacheaction( $action, $value = '' ) {
	global $wp_supercache_actions;

	if ( ! isset( $wp_supercache_actions ) || ! is_array( $wp_supercache_actions ) ) {
		return $value;
	}

	if ( array_key_exists( $action, $wp_supercache_actions ) && is_array( $wp_supercache_actions[ $action ] ) ) {
		$actions = $wp_supercache_actions[ $action ];
		foreach ( $actions as $func ) {
			$value = call_user_func_array( $func, array( $value ) );
		}
	}

	return $value;
}

function wp_cache_mobile_group( $user_agent ) {
	global $wp_cache_mobile_groups;
	foreach ( (array) $wp_cache_mobile_groups as $name => $group ) {
		foreach ( (array) $group as $browser ) {
			$browser = trim( strtolower( $browser ) );
			if ( $browser != '' && strstr( $user_agent, $browser ) ) {
				return $browser;
			}
		}
	}
	return 'mobile';
}

// From https://wordpress.org/plugins/wordpress-mobile-edition/ by Alex King
function wp_cache_check_mobile( $cache_key ) {
	global $wp_cache_mobile_enabled, $wp_cache_mobile_browsers, $wp_cache_mobile_prefixes;
	if ( ! isset( $wp_cache_mobile_enabled ) || false == $wp_cache_mobile_enabled ) {
		return $cache_key;
	}

	// a check of wp_is_mobile() should be added here, but if the Jetpack WPSC plugin
	// is enabled, jetpack_is_mobile() is used through the wp_cache_check_mobile action.

	wp_cache_debug( "wp_cache_check_mobile: $cache_key" );

	// allow plugins to short circuit mobile check. Cookie, extra UA checks?
	switch ( do_cacheaction( 'wp_cache_check_mobile', $cache_key ) ) {
		case 'normal':
			wp_cache_debug( 'wp_cache_check_mobile: desktop user agent detected by wp_cache_check_mobile action' );
			return $cache_key;
		break;
		case 'mobile':
			wp_cache_debug( 'wp_cache_check_mobile: mobile user agent detected by wp_cache_check_mobile action' );
			return $cache_key . '-mobile';
		break;
	}

	if ( ! isset( $_SERVER['HTTP_USER_AGENT'] ) ) {
		return $cache_key;
	}

	if ( do_cacheaction( 'disable_mobile_check', false ) ) {
		wp_cache_debug( 'wp_cache_check_mobile: disable_mobile_check disabled mobile check' );
		return $cache_key;
	}

	$browsers   = explode( ',', $wp_cache_mobile_browsers );
	$user_agent = strtolower( $_SERVER['HTTP_USER_AGENT'] );
	foreach ( $browsers as $browser ) {
		if ( strstr( $user_agent, trim( strtolower( $browser ) ) ) ) {
			wp_cache_debug( 'mobile browser detected: ' . $browser );
			return $cache_key . '-' . wp_cache_mobile_group( $user_agent );
		}
	}
	// Hashed, so the visitor can't choose how their key ends. Phase 1 runs this
	// before wp_unslash() exists, and the hash needs no sanitizing.
	if ( isset( $_SERVER['HTTP_X_WAP_PROFILE'] ) ) {
		return $cache_key . '-' . md5( $_SERVER['HTTP_X_WAP_PROFILE'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	}
	if ( isset( $_SERVER['HTTP_PROFILE'] ) ) {
		return $cache_key . '-' . md5( $_SERVER['HTTP_PROFILE'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	}

	if ( isset( $wp_cache_mobile_prefixes ) ) {
		$browsers = explode( ',', $wp_cache_mobile_prefixes );
		foreach ( $browsers as $browser_prefix ) {
			if ( substr( $user_agent, 0, 4 ) == $browser_prefix ) {
				wp_cache_debug( 'mobile browser (prefix) detected: ' . $browser_prefix );
				return $cache_key . '-' . $browser_prefix;
			}
		}
	}
	$accept = isset( $_SERVER['HTTP_ACCEPT'] ) ? strtolower( $_SERVER['HTTP_ACCEPT'] ) : '';
	if ( str_contains( $accept, 'wap' ) ) {
		return $cache_key . '-' . 'wap';
	}

	if ( isset( $_SERVER['ALL_HTTP'] ) && strpos( strtolower( $_SERVER['ALL_HTTP'] ), 'operamini' ) !== false ) {
		return $cache_key . '-' . 'operamini';
	}

	return $cache_key;
}

/**
 * Name of the debug log in the cache directory.
 *
 * @since $$next-version$$
 *
 * @return string
 */
function wpsc_get_debug_log_filename() {
	global $wp_cache_debug_log;
	return str_replace( '/', '', str_replace( '..', '', $wp_cache_debug_log ) );
}

/**
 * Add a log message to the file, if debugging is turned on
 *
 * @param $message string The message that should be added to the log
 * @param $level   int
 */
function wp_cache_debug( $message, $level = 1 ) {
	global $wp_cache_debug_log, $cache_path, $wp_cache_debug_ip, $wp_super_cache_debug;
	static $last_message = '';

	if ( $last_message == $message ) {
		return false;
	}
	$last_message = $message;

	// If either of the debug or log globals aren't set, then we can stop
	if ( ! isset( $wp_super_cache_debug )
		|| ! isset( $wp_cache_debug_log ) ) {
		return false;
	}

	// If either the debug or log globals are false or empty, we can stop
	if ( $wp_super_cache_debug == false
		|| $wp_cache_debug_log === '' ) {
		return false;
	}

	// If the debug_ip has been set, but it doesn't match the ip of the requester
	// then we can stop.
	if ( isset( $wp_cache_debug_ip )
		&& $wp_cache_debug_ip !== ''
		&& ( ! isset( $_SERVER['REMOTE_ADDR'] ) || $wp_cache_debug_ip !== $_SERVER['REMOTE_ADDR'] ) ) {
		return false;
	}

	// if cache path is gone, then don't log anything
	if ( empty( $cache_path ) || ! is_dir( $cache_path ) ) {
		return;
	}

	// Log message: Date URI Message
	$log_message = date( 'H:i:s' ) . ' ' . getmypid() . " {$_SERVER['REQUEST_URI']} {$message}" . PHP_EOL;
	// path to the log file in the cache folder
	$log_file = $cache_path . wpsc_get_debug_log_filename();

	if ( ! file_exists( $log_file ) && function_exists( 'wpsc_create_debug_log' ) ) {
		global $wp_cache_debug_username;
		if ( ! isset( $wp_cache_debug_username ) ) {
			$wp_cache_debug_username = '';
		}

		wpsc_create_debug_log( $wp_cache_debug_log, $wp_cache_debug_username );
	}

	error_log( $log_message, 3, $log_file );
}

function wpsc_dump_get_request() {
	static $string;

	if ( isset( $string ) ) {
		return $string;
	}

	if ( function_exists( 'wp_json_encode' ) ) {
		$string = wp_json_encode( $_GET, JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	} else {
		$string = json_encode( $_GET, JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.WP.AlternativeFunctions.json_encode_json_encode
	}

	return $string;
}

function wpsc_is_backend() {
	static $is_backend;

	if ( isset( $is_backend ) ) {
		return $is_backend;
	}

	$is_backend = is_admin();
	if ( $is_backend ) {
		return $is_backend;
	}

	$script = isset( $_SERVER['PHP_SELF'] ) ? basename( $_SERVER['PHP_SELF'] ) : '';
	if ( $script !== 'index.php' ) {
		if ( in_array( $script, array( 'wp-login.php', 'xmlrpc.php', 'wp-cron.php' ) ) ) {
			$is_backend = true;
		} elseif ( defined( 'DOING_CRON' ) && DOING_CRON ) {
			$is_backend = true;
		} elseif ( PHP_SAPI == 'cli' || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			$is_backend = true;
		}
	}

	return $is_backend;
}

function get_supercache_dir( $blog_id = 0 ) {
	global $cache_path;
	if ( $blog_id == 0 ) {
		$home = get_option( 'home' );
	} else {
		$home = get_blog_option( $blog_id, 'home' );
	}
	return trailingslashit( apply_filters( 'wp_super_cache_supercachedir', $cache_path . 'supercache/' . trailingslashit( strtolower( preg_replace( '/:.*$/', '', str_replace( 'http://', '', str_replace( 'https://', '', $home ) ) ) ) ) ) );
}
/**
 * Normalise a URI to the spelling used by supercache directory names.
 *
 * Supercache directories are lowercase, with any percent escapes uppercased.
 * The same path reaches us spelled two ways: sanitize_title_with_dashes()
 * lowercases the escapes it stores in post_name, while a URL encoder emits them
 * uppercase, so a visitor following a permalink and one pasting the unicode URL
 * send different strings for one page. Uppercase is the target because RFC 3986
 * section 2.1 recommends it and because it is the shape already on disk.
 *
 * Escapes and unencoded ASCII are matched in one pass so neither can undo the
 * other: lowercasing the whole string first and then uppercasing the escapes
 * works too, but only in that order, and the alternation removes the trap.
 *
 * Only ASCII is touched. strtolower() on the whole string would be simpler, but
 * it is locale-dependent before PHP 8.2 and this plugin supports 7.4, where a
 * single-byte LC_CTYPE would lowercase bytes 0xC0-0xDE and corrupt a path that
 * carries raw UTF-8. Matching [A-Z] keeps that out of reach on every version.
 *
 * @since 3.1.2
 *
 * @param string $uri URI or path fragment.
 * @return string Normalised URI, or '' if $uri is not a string.
 */
function wpsc_normalize_uri_case( $uri ) {
	// Not a cast: the REST endpoint feeds this straight from get_json_params(),
	// where 'url' can be an array, and "Array" is a plausible directory name.
	if ( ! is_string( $uri ) ) {
		return '';
	}

	return preg_replace_callback(
		'/%[0-9A-Fa-f]{2}|[A-Z]+/',
		function ( $matches ) {
			return '%' === $matches[0][0] ? strtoupper( $matches[0] ) : strtolower( $matches[0] );
		},
		$uri
	);
}

/**
 * Sanitise a cache path taken from the request.
 *
 * Deliberately not sanitize_text_field(): _sanitize_text_fields() strips every
 * percent escape it finds, and a supercache directory for a non-ASCII slug is
 * largely made of percent escapes, so that call quietly turned
 * /category/%d2%b1lytau/ into /category/lytau/ and the deletion never found
 * anything. See #1081.
 *
 * The allow-list is the pchar set of RFC 3986 section 3.3, less the characters
 * that never reach a directory name anyway: ':' because no permalink uses it,
 * and ' ( ) because wpsc_admin_bar_render() strips them from REQUEST_URI before
 * building the link. Raw bytes above \x7F are allowed because
 * get_current_url_supercache_dir() does not strip them either, so a directory on
 * disk really can be named with them.
 *
 * Anything else means the whole value is rejected rather than cleaned up. A path
 * with the offending characters removed is still a path, and it still resolves,
 * so stripping would turn a delete of /@donncha/ into a delete of /donncha/ and
 * point a nonce-checked operation at a directory the nonce never covered.
 *
 * '?' is on the list because the nonce covers the complete request URI. The
 * delete handler extracts the path only after verifying that nonce, then clears
 * every cache key for the path. Rejecting the query here would instead report a
 * nonce failure when the nonce was valid.
 *
 * Rejecting means the truncation at ':' that wpsc_delete_cache_directory() does
 * afterwards has nothing left to find; it is kept because that function should
 * not depend on the exact shape of this allow-list. The guards that do still
 * matter run later: the '..' strip, wp_cache_confirm_delete(), and the check that
 * the resolved path sits inside the supercache directory.
 *
 * @since 3.1.2
 *
 * @param string $path Path from the request.
 * @return string The path unchanged, or '' if it is not one.
 */
function wpsc_sanitize_cache_path( $path ) {
	if ( ! is_string( $path ) ) {
		return '';
	}

	// \z rather than $ so a trailing newline cannot slip past the anchor.
	if ( ! preg_match( '#^[A-Za-z0-9%_.~!$&*+,;=@/?\x80-\xFF-]*\z#', $path ) ) {
		return '';
	}

	return $path;
}

/**
 * Directory name returned in place of a supercache path that will not fit.
 *
 * Nothing is ever written here: get_current_url_supercache_dir() switches caching
 * off for the request at the same time it returns this. It exists so callers get
 * an absolute path inside the cache directory rather than a truncated one or an
 * empty string, both of which are worse. See wpsc_path_is_too_long().
 *
 * It sits directly under $cache_path, not under supercache/, because the first
 * segment there is named after the request hostname and $WPSC_HTTP_HOST is
 * whatever Host header arrived. A request carrying this name as its host would
 * otherwise cache a real page into the directory, and the serving path reads the
 * placeholder even though the writing path does not, so that page would then be
 * served for every URL too long to build a path from.
 */
define( 'WPSC_PATH_TOO_LONG_DIR', '.wpsc-path-too-long' );

/**
 * Whether a path is too long for the filesystem to accept.
 *
 * PHP emits "File name is longer than the maximum allowed path length on this
 * platform" from every filesystem call made with such a path, so an error log can
 * fill up with them. Two ways to get there: a malformed srcset makes a browser
 * request the whole attribute as one URL, and a genuinely long URL on a site
 * whose cache_path is already deep spends the budget before the URI is added.
 * See #1085.
 *
 * The headroom is because callers append a filename to the directory this
 * measures, 'index.html' or 'meta-<32 hex chars>.meta' being the long ones.
 *
 * @since 3.1.2
 *
 * @param string $path Path to measure.
 * @return bool True if the path cannot be used.
 */
function wpsc_path_is_too_long( $path ) {
	$max = defined( 'PHP_MAXPATHLEN' ) ? PHP_MAXPATHLEN : 1024;

	return ( strlen( (string) $path ) + 64 ) > $max;
}

/**
 * Supercache directory for an absolute URL.
 *
 * Pulled out of wp_cron_preload_cache() so the rule it applies can be tested.
 * That caller deletes a directory and immediately refetches the page, so a delete
 * that misses is served the stale file it was meant to replace, which made it the
 * most damaging of the sites #1081 covers and the only one with no seam to test.
 *
 * wp_parse_url() omits 'path' entirely for a URL like 'https://example.com', so
 * the fallback is not decoration; the old inline version emitted a notice there.
 *
 * @since 3.1.2
 *
 * @param string $url Absolute URL.
 * @return string Supercache directory for $url, without a trailing slash.
 */
function wpsc_supercache_dir_for_url( $url ) {
	$url_info = wp_parse_url( (string) $url );
	$path     = isset( $url_info['path'] ) ? $url_info['path'] : '/';

	return get_supercache_dir() . wpsc_supercache_folder_path( $path );
}

function get_current_url_supercache_dir( $post_id = 0 ) {
	global $cached_direct_pages, $cache_path, $wp_cache_request_uri, $WPSC_HTTP_HOST, $wp_cache_home_path;
	global $cache_enabled, $super_cache_enabled;
	static $saved_supercache_dir = array();

	// Normalised once so the branch test below and the too-long guard agree on what zero is.
	$post_id = (int) $post_id;

	if ( isset( $saved_supercache_dir[ $post_id ] ) ) {
		return $saved_supercache_dir[ $post_id ];
	}

	$DONOTREMEMBER = 0;
	if ( $post_id != 0 ) {
		$site_url  = site_url();
		$permalink = get_permalink( $post_id );
		if ( ! str_contains( $permalink, $site_url ) ) {
			/*
			 * Sometimes site_url doesn't return the siteurl. See https://wordpress.org/support/topic/wp-super-cache-not-refreshing-post-after-comments-made
			 */
			$DONOTREMEMBER = 1;
			wp_cache_debug( "get_current_url_supercache_dir: WARNING! site_url ($site_url) not found in permalink ($permalink).", 1 );
			if ( preg_match( '`^(https?:)?//([^/]+)(/.*)?$`i', $permalink, $matches ) ) {
				if ( $WPSC_HTTP_HOST != $matches[2] ) {
					wp_cache_debug( "get_current_url_supercache_dir: WARNING! SERVER_NAME ({$WPSC_HTTP_HOST}) not found in permalink ($permalink).", 1 );
				}
				wp_cache_debug( "get_current_url_supercache_dir: Removing SERVER_NAME ({$matches[2]}) from permalink ($permalink). Is the url right?", 1 );
				$uri = isset( $matches[3] ) ? $matches[3] : '';
			} elseif ( preg_match( '`^/([^/]+)(/.*)?$`i', $permalink, $matches ) ) {
				wp_cache_debug( "get_current_url_supercache_dir: WARNING! Permalink ($permalink) looks as absolute path. Is the url right?", 1 );
				$uri = $permalink;
			} else {
				wp_cache_debug( "get_current_url_supercache_dir: WARNING! Permalink ($permalink) could not be understood by parsing url. Using front page.", 1 );
				$uri = '';
			}
		} else {
			$uri       = str_replace( $site_url, '', $permalink );
			$home_path = $wp_cache_home_path ?? '';
			if ( $home_path !== '' && ! str_starts_with( $uri, $home_path ) ) {
				$uri = rtrim( $home_path, '/' ) . $uri;
			}
		}
	} else {
		$uri = $wp_cache_request_uri;
	}

	$uri      = wpsc_clean_supercache_path( $uri );
	$hostname = $WPSC_HTTP_HOST;
	// Get hostname from wp options for wp-cron, wp-cli and similar requests.
	// Lowercased because $WPSC_HTTP_HOST already is, and the two have to name the
	// same directory. See #1081.
	if ( empty( $hostname ) && function_exists( 'get_option' ) ) {
		$hostname = (string) parse_url( get_option( 'home' ), PHP_URL_HOST );
		$hostname = function_exists( 'mb_strtolower' ) ? mb_strtolower( $hostname ) : strtolower( $hostname );
	}
	$dir = preg_replace( '/:.*$/', '', $hostname ) . $uri; // To avoid XSS attacks
	if ( function_exists( 'apply_filters' ) ) {
		$dir = apply_filters( 'supercache_dir', $dir );
	} else {
		$dir = do_cacheaction( 'supercache_dir', $dir );
	}
	$dir = $cache_path . 'supercache/' . $dir . '/';
	if ( is_array( $cached_direct_pages ) && in_array( $_SERVER['REQUEST_URI'], $cached_direct_pages ) ) {
		$dir = ABSPATH . $uri . '/';
	}
	$dir = str_replace( '..', '', str_replace( '//', '/', $dir ) );

	if ( wpsc_path_is_too_long( $dir ) ) {
		wp_cache_debug( 'get_current_url_supercache_dir: path is ' . strlen( $dir ) . ' bytes, too long for this platform. Not caching this request.' );

		/*
		 * Only the $post_id = 0 branch describes the request being served. The
		 * other branch is used by the deletion paths, and switching caching off
		 * there would disable it for whatever admin request happened to be
		 * saving a post.
		 *
		 * Both flags have to go. wp_cache_shutdown_callback() writes the legacy
		 * meta file into this same directory and gates that on $cache_enabled
		 * alone, so clearing only $super_cache_enabled would leave the
		 * placeholder being written to, which is the one thing it relies on not
		 * happening.
		 */
		if ( 0 === $post_id ) {
			$cache_enabled       = false;
			$super_cache_enabled = false;
		}

		return $cache_path . WPSC_PATH_TOO_LONG_DIR . '/';
	}

	wp_cache_debug( "supercache dir: $dir", 5 );
	if ( $DONOTREMEMBER == 0 ) {
		$saved_supercache_dir[ $post_id ] = $dir;
	}
	return $dir;
}

/*
 * Delete (or rebuild) all the files in one directory.
 * Checks if it is in the cache directory but doesn't allow files in the following directories to be deleted:
 * wp-content/cache/
 * wp-content/cache/blogs/
 * wp-content/cache/supercache/
 *
 */
function wpsc_rebuild_files( $dir ) {
	return wpsc_delete_files( $dir, false );
}

// realpath() doesn't always remove the trailing slash
function wpsc_get_realpath( $directory ) {
	if ( $directory == '/' ) {
		wp_cache_debug( "wpsc_get_realpath: cannot get realpath of '/'" );
		return false;
	}

	$original_dir = $directory;
	$directory    = realpath( $directory );

	if ( ! $directory ) {
		wp_cache_debug( "wpsc_get_realpath: directory does not exist - $original_dir" );
		return false;
	}

	if ( substr( $directory, -1 ) == '/' || substr( $directory, -1 ) == '\\' ) {
		$directory = substr( $directory, 0, -1 ); // remove trailing slash
	}

	return $directory;
}

// return true if directory is in the cache directory
function wpsc_is_in_cache_directory( $directory ) {
	global $cache_path;
	static $rp_cache_path = '';

	if ( $directory == '' ) {
		wp_cache_debug( 'wpsc_is_in_cache_directory: exiting as directory is blank' );
		return false;
	}

	if ( $cache_path == '' ) {
		wp_cache_debug( 'wpsc_is_in_cache_directory: exiting as cache_path is blank' );
		return false;
	}

	if ( $rp_cache_path == '' ) {
		$rp_cache_path = wpsc_get_realpath( $cache_path );
	}

	if ( ! $rp_cache_path ) {
		wp_cache_debug( 'wpsc_is_in_cache_directory: exiting as cache_path directory does not exist' );
		return false;
	}

	$directory = wpsc_get_realpath( $directory );

	if ( ! $directory ) {
		wp_cache_debug( 'wpsc_is_in_cache_directory: directory does not exist' );
		return false;
	}

	if ( substr( $directory, 0, strlen( $rp_cache_path ) ) == $rp_cache_path ) {
		return true;
	} else {
		return false;
	}
}

function wpsc_delete_files( $dir, $delete = true ) {
	global $cache_path;
	static $protected = '';

	if ( $dir == '' ) {
		wp_cache_debug( 'wpsc_delete_files: directory is blank' );
		return false;
	}
	wp_cache_debug( 'wpsc_delete_files: deleting ' . $dir );

	// only do this once, this function will be called many times
	if ( $protected == '' ) {
		$protected = array( $cache_path, $cache_path . 'blogs/', $cache_path . 'supercache' );
		foreach ( $protected as $id => $directory ) {
			$protected[ $id ] = trailingslashit( wpsc_get_realpath( $directory ) );
		}
	}

	$orig_dir = $dir;
	$dir      = wpsc_get_realpath( $dir );
	if ( ! $dir ) {
		wp_cache_debug( 'wpsc_delete_files: directory does not exist: ' . $orig_dir );
		return false;
	}

	$dir = trailingslashit( $dir );

	if ( ! wpsc_is_in_cache_directory( $dir ) ) {
		wp_cache_debug( 'wpsc_delete_files: directory is not in cache directory: ' . $dir );
		return false;
	}

	if ( in_array( $dir, $protected ) ) {
		wp_cache_debug( 'wpsc_delete_files: directory is protected ' . $dir );
		return false;
	}

	if ( is_dir( $dir ) && $dh = @opendir( $dir ) ) {
		while ( ( $file = readdir( $dh ) ) !== false ) {
			wp_cache_debug( 'wpsc_delete_files: reading files: ' . $file );
			if ( $file != '.' && $file != '..' && $file != '.htaccess' && is_file( $dir . $file ) ) {
				if ( $delete ) {
					wp_cache_debug( 'wpsc_delete_files: deleting ' . $dir . $file );
					@unlink( $dir . $file );
				} else {
					wp_cache_debug( 'wpsc_delete_files: rebuild or delete ' . $dir . $file );
					@wp_cache_rebuild_or_delete( $dir . $file );
				}
			}
		}
		closedir( $dh );

		if ( $delete ) {
			wp_cache_debug( 'wpsc_delete_files: remove directory ' . $dir );
			@rmdir( $dir );
		}
	} else {
		wp_cache_debug( 'wpsc_delete_files: could not open directory ' . $dir );
	}
	return true;
}

function get_all_supercache_filenames( $dir = '' ) {
	global $wp_cache_mobile_enabled, $cache_path;

	$dir = wpsc_get_realpath( $dir );
	if ( ! $dir ) {
		wp_cache_debug( 'get_all_supercache_filenames: directory does not exist' );
		return array();
	}

	if ( ! wpsc_is_in_cache_directory( $dir ) ) {
		return array();
	}

	$filenames = array( 'index.html', 'index-https.html', 'index.html.php' );

	if ( isset( $wp_cache_mobile_enabled ) && $wp_cache_mobile_enabled ) {
		// open directory and look for index-*.html files
		if ( is_dir( $dir ) && $dh = @opendir( $dir ) ) {
			while ( ( $file = readdir( $dh ) ) !== false ) {
				if ( substr( $file, 0, 6 ) == 'index-' && strpos( $file, '.html' ) ) {
					$filenames[] = $file;
				}
			}
			closedir( $dh );
		}
	}

	if ( function_exists( 'apply_filters' ) ) {
		$filenames = apply_filters( 'all_supercache_filenames', $filenames );
	} else {
		$filenames = do_cacheaction( 'all_supercache_filenames', $filenames );
	}

	foreach ( $filenames as $file ) {
		$out[] = $file;
		$out[] = $file . '.gz';
	}

	return $out;
}

function wpsc_is_https() {
	// Also supports https requests coming from an nginx reverse proxy
	return ( ( isset( $_SERVER['HTTPS'] ) && 'on' == strtolower( $_SERVER['HTTPS'] ) ) || ( isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && 'https' == strtolower( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ) );
}

function supercache_filename() {
	global $cached_direct_pages;

	// Add support for https and http caching
	$is_https  = wpsc_is_https();
	$extra_str = $is_https ? '-https' : '';

	if ( function_exists( 'apply_filters' ) ) {
		$extra_str = apply_filters( 'supercache_filename_str', $extra_str );
	} else {
		$extra_str = do_cacheaction( 'supercache_filename_str', $extra_str );
	}

	if ( is_array( $cached_direct_pages ) && in_array( $_SERVER['REQUEST_URI'], $cached_direct_pages ) ) {
		$extra_str = '';
	}

	// The filename must always be a single path segment. Filters above may
	// return arbitrary data, so restrict it to a safe set of characters.
	$extra_str = preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $extra_str );

	$filename = 'index' . $extra_str . '.html';

	return $filename;
}

function get_oc_version() {
	_deprecated_function( __FUNCTION__, '1.10.0' );
}

// phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
function reset_oc_version( $version = 1 ) {
	_deprecated_function( __FUNCTION__, '1.10.0' );
}

// phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
function get_oc_key( $url = false ) {
	_deprecated_function( __FUNCTION__, '1.10.0' );
}

function wp_supercache_cache_for_admins() {

	// Don't remove cookies for some requests.
	if (
		wpsc_is_backend() ||
		$_SERVER['REQUEST_METHOD'] !== 'GET' ||
		isset( $_GET['preview'], $_GET['customize_changeset_uuid'] ) || // WPCS: CSRF ok.
		strpos( stripslashes( $_SERVER['REQUEST_URI'] ), '/wp-json/' ) !== false // WPCS: sanitization ok.
	) {
		return true;
	}

	if ( false === do_cacheaction( 'wp_supercache_remove_cookies', true ) ) {
		return true;
	}

	$removed_cookies = array();
	foreach ( wpsc_get_auth_cookies() as $cookie ) {

		$cookies = is_array( $cookie ) ? $cookie : array( $cookie );

		foreach ( $cookies as $cookie_key ) {
			unset( $_COOKIE[ $cookie_key ] );
			$removed_cookies[] = $cookie_key;
		}
	}

	if ( ! empty( $removed_cookies ) ) {
		wp_cache_debug( 'Removing auth from $_COOKIE to allow caching for logged in user ( ' . implode( ', ', $removed_cookies ) . ' )', 5 );
	}
}

/*
 * Check if caching is disabled for the current visitor based on their cookies
 */
function wpsc_is_caching_user_disabled() {
	global $wp_cache_not_logged_in;
	if ( $wp_cache_not_logged_in == 2 && wpsc_get_auth_cookies() ) {
		wp_cache_debug( 'wpsc_is_caching_user_disabled: true because logged in' );
		return true;
	} elseif ( $wp_cache_not_logged_in == 1 && ! empty( $_COOKIE ) ) {
		wp_cache_debug( 'wpsc_is_caching_user_disabled: true because cookie found' );
		return true;
	} else {
		wp_cache_debug( 'wpsc_is_caching_user_disabled: false' );
		return false;
	}
}

/* returns true/false depending on location of $dir. */
function wp_cache_confirm_delete( $dir ) {
	global $cache_path, $blog_cache_dir;
	// don't allow cache_path, blog cache dir, blog meta dir, supercache.
	$dir = wpsc_get_realpath( $dir );

	if ( ! $dir ) {
		wp_cache_debug( 'wp_cache_confirm_delete: directory does not exist' );
		return false;
	}

	if ( ! wpsc_is_in_cache_directory( $dir ) ) {
		return false;
	}

	$rp_cache_path = wpsc_get_realpath( $cache_path );

	if ( ! $rp_cache_path ) {
		wp_cache_debug( "wp_cache_confirm_delete: cache_path does not exist: $cache_path" );
		return false;
	}

	if (
		$dir == $rp_cache_path ||
		$dir == wpsc_get_realpath( $blog_cache_dir ) ||
		$dir == wpsc_get_realpath( $blog_cache_dir . 'meta/' ) ||
		$dir == wpsc_get_realpath( $cache_path . 'supercache' )
	) {
		return false;
	} else {
		return true;
	}
}

// copy of _deep_replace() to be used before WordPress loads
function wpsc_deep_replace( $search, $subject ) {
	$subject = (string) $subject;

	$count = 1;
	while ( $count ) {
		$subject = str_replace( $search, '', $subject, $count );
	}

	return $subject;
}

function wpsc_get_protected_directories() {
	global $cache_path, $blog_cache_dir;
	return apply_filters(
		'wpsc_protected_directories',
		array_merge(
			array(
				$cache_path . '.htaccess',
				$cache_path . 'index.html',
				$blog_cache_dir,
				$blog_cache_dir . 'index.html',
				$blog_cache_dir . 'meta',
				$blog_cache_dir . 'meta/index.html',
				$cache_path . 'supercache/index.html',
				$cache_path . 'supercache',
			),
			wpsc_get_active_debug_log_files()
		)
	);
}

/**
 * The debug log and its viewer, while debug logging is on.
 *
 * They're kept in the cache directory, and have to survive a full clear, for the
 * log to say what asked for it (#1115), and garbage collection, however long ago
 * they were written to (#1187).
 *
 * @since $$next-version$$
 *
 * @return string[] Real paths, as prune_super_cache() compares them. Empty when logging is off.
 */
function wpsc_get_active_debug_log_files() {
	global $cache_path, $wp_super_cache_debug, $wp_cache_debug_log;

	if ( empty( $wp_super_cache_debug ) || empty( $wp_cache_debug_log ) ) {
		return array();
	}

	$log = wpsc_get_debug_log_filename();

	return array_filter( array_map( 'realpath', array( $cache_path . $log, $cache_path . 'view_' . $log ) ) );
}

function wpsc_debug_username() {
	global $wp_cache_debug_username;
	if ( ! isset( $wp_cache_debug_username ) || $wp_cache_debug_username == '' ) {
		$wp_cache_debug_username = md5( (string) ( time() + wp_rand() ) );
		wp_cache_setting( 'wp_cache_debug_username', $wp_cache_debug_username );
	}
	return $wp_cache_debug_username;
}
function wpsc_create_debug_log( $filename = '', $username = '' ) {
	global $cache_path, $wp_cache_debug_username, $wp_cache_debug_log;
	if ( $filename != '' ) {
		$wp_cache_debug_log = $filename;
	} else {
		$wp_cache_debug_log = md5( (string) ( time() + wp_rand() ) ) . '.php';
	}
	if ( $username != '' ) {
		$wp_cache_debug_username = $username;
	} else {
		$wp_cache_debug_username = wpsc_debug_username();
	}

	$msg = 'die( "Please use the viewer" );' . PHP_EOL;
	$fp  = fopen( $cache_path . $wp_cache_debug_log, 'w' );
	if ( $fp ) {
		fwrite( $fp, '<' . "?php\n" );
		fwrite( $fp, $msg );
		fwrite( $fp, '?' . '><pre>' . PHP_EOL );
		fwrite( $fp, '<' . '?php // END HEADER ?' . '>' . PHP_EOL );
		fclose( $fp );
		wp_cache_setting( 'wp_cache_debug_log', $wp_cache_debug_log );
		wp_cache_setting( 'wp_cache_debug_username', $wp_cache_debug_username );
	}

	$msg = '
if ( !isset( $_SERVER[ "PHP_AUTH_USER" ] ) || ( $_SERVER[ "PHP_AUTH_USER" ] != "' . $wp_cache_debug_username . '" && $_SERVER[ "PHP_AUTH_PW" ] != "' . $wp_cache_debug_username . '" ) ) {
	header( "WWW-Authenticate: Basic realm=\"WP-Super-Cache Debug Log\"" );
	header( $_SERVER[ "SERVER_PROTOCOL" ] . " 401 Unauthorized" );
	echo "You must login to view the debug log";
	exit( 0 );
}' . PHP_EOL;

	$fp = fopen( $cache_path . 'view_' . $wp_cache_debug_log, 'w' );
	if ( $fp ) {
		fwrite( $fp, '<' . '?php' . PHP_EOL );
		$msg .= '$debug_log = file( "./' . $wp_cache_debug_log . '" );
$start_log = 1 + array_search( "<" . "?php // END HEADER ?" . ">" . PHP_EOL, $debug_log );
if ( $start_log > 1 ) {
	$debug_log = array_slice( $debug_log, $start_log );
}
?' . '><form action="" method="GET"><' . '?php

$checks = array( "wp-admin", "exclude_filter", "wp-content", "wp-json" );
foreach( $checks as $check ) {
	if ( isset( $_GET[ $check ] ) ) {
		$$check = 1;
	} else {
		$$check = 0;
	}
}

if ( isset( $_GET[ "filter" ] ) ) {
	$filter = htmlspecialchars( $_GET[ "filter" ] );
} else {
	$filter = "";
}

unset( $checks[1] ); // exclude_filter
?' . '>
<h2>WP Super Cache Log Viewer</h2>
<h3>Warning! Do not copy and paste this log file to a public website!</h3>
<p>This log file contains sensitive information about your website such as cookies and directories.</p>
<p>If you must share it please remove any cookies and remove any directories such as ' . ABSPATH . '.</p>
Exclude requests: <br />
<' . '?php foreach ( $checks as $check ) { ?>
	<label><input type="checkbox" name="<' . '?php echo $check; ?' . '>" value="1" <' . '?php if ( $$check ) { echo "checked"; } ?' . '> /> <' . '?php echo $check; ?' . '></label><br />
<' . '?php } ?' . '>
<br />
Text to filter by:

<input type="text" name="filter" value="<' . '?php echo $filter; ?' . '>" /><br />
<input type="checkbox" name="exclude_filter" value="1" <' . '?php if ( $exclude_filter ) { echo "checked"; } ?' . '> /> Exclude by filter instead of include.<br />
<input type="submit" value="Submit" />
</form>
<' . '?php
$path_to_site = "' . ABSPATH . '";
foreach ( $debug_log as $t => $line ) {
	$line = str_replace( $path_to_site, "ABSPATH/", $line );
	$debug_log[ $t ] = $line;
	foreach( $checks as $check ) {
		if ( $$check && str_contains( $line, " /$check/" ) ) {
			unset( $debug_log[ $t ] );
		}
	}
	if ( $filter ) {
		if ( str_contains( $line, $filter ) && $exclude_filter ) {
			unset( $debug_log[ $t ] );
		} elseif ( ! str_contains( $line, $filter ) && ! $exclude_filter ) {
			unset( $debug_log[ $t ] );
		}
	}
}
echo "<pre>";
foreach( $debug_log as $line ) {
	echo htmlspecialchars( $line );
}
echo "</pre>";
';
		fwrite( $fp, $msg );
		fclose( $fp );
	}

	return array(
		'wp_cache_debug_log'      => $wp_cache_debug_log,
		'wp_cache_debug_username' => $wp_cache_debug_username,
	);
}

/**
 * The directories of a page's other cached pages: its feed, embed and AMP
 * pages, its numbered pages and its comment pages.
 *
 * Matched by name, not by deleting recursively, because a hierarchical page's
 * children are cached below it. WordPress won't give a child page a slug like
 * these.
 *
 * @param string $page_dir The page's cache directory, with a trailing slash.
 * @return string[]
 */
function wpsc_page_subdirs( $page_dir ) {
	$subdirs = array();
	$names   = is_dir( $page_dir ) ? scandir( $page_dir ) : false;
	foreach ( (array) $names as $name ) {
		if ( preg_match( '/^(feed|embed|amp|\d+|comment-page-\d+)$/', $name ) && is_dir( $page_dir . $name ) ) {
			$subdirs[] = $page_dir . $name;
		}
	}
	return $subdirs;
}

function wpsc_delete_url_cache( $url ) {
	if ( str_contains( $url, '?' ) ) {
		wp_cache_debug( 'wpsc_delete_url_cache: URL contains the character "?". Not deleting URL: ' . $url );
		return false;
	}
	// $url is a WordPress-generated permalink, so it can differ from the folder
	// on disk: its percent escapes are lowercase (#1081) and it may contain
	// /index.php/, which the folder name drops.
	$dir = wpsc_supercache_folder_path( str_replace( get_option( 'home' ), '', $url ) );
	if ( '' !== $dir ) {
		$supercachedir = get_supercache_dir();
		wpsc_rebuild_files( $supercachedir . $dir );
		prune_super_cache( $supercachedir . $dir . '/page', true );
		return true;
	} else {
		return false;
	}
}

// from legolas558 d0t users dot sf dot net at http://www.php.net/is_writable
/**
 * @param string $path
 */
function is_writeable_ACLSafe( $path ) {

	if (
		( defined( 'PHP_OS_FAMILY' ) && 'Windows' !== constant( 'PHP_OS_FAMILY' ) ) ||
		stristr( PHP_OS, 'DAR' ) ||
		! stristr( PHP_OS, 'WIN' )
	) {
		return is_writable( $path );
	}

	// PHP's is_writable does not work with Win32 NTFS

	if ( $path[ strlen( $path ) - 1 ] === '/' ) { // recursively return a temporary file path
		return is_writeable_ACLSafe( $path . uniqid( (string) wp_rand() ) . '.tmp' );
	} elseif ( is_dir( $path ) ) {
		return is_writeable_ACLSafe( $path . '/' . uniqid( (string) wp_rand() ) . '.tmp' );
	}

	// check tmp file for read/write capabilities
	$rm = file_exists( $path );
	$f  = @fopen( $path, 'a' );
	if ( $f === false ) {
		return false;
	}
	fclose( $f );
	if ( ! $rm ) {
		unlink( $path );
	}

	return true;
}

function wp_cache_setting( $field, $value ) {
	global $wp_cache_config_file;

	$GLOBALS[ $field ] = $value;
	if ( is_numeric( $value ) ) {
		return wp_cache_replace_line( '^ *\$' . $field, "\$$field = $value;", $wp_cache_config_file );
	} elseif ( is_bool( $value ) ) {
		$output_value = $value === true ? 'true' : 'false';
		return wp_cache_replace_line( '^ *\$' . $field, "\$$field = $output_value;", $wp_cache_config_file );
	} elseif ( is_object( $value ) || is_array( $value ) ) {
		$text = var_export( $value, true );
		$text = preg_replace( '/[\s]+/', ' ', $text );
		return wp_cache_replace_line( '^ *\$' . $field, "\$$field = $text;", $wp_cache_config_file );
	} else {
		/*
		 * var_export() rather than "'$value'". The config file is PHP source, so a
		 * value carrying a quote closed the string early and a trailing backslash
		 * escaped the closing quote, either way leaving a line the parser could not
		 * read back.
		 *
		 * Escaping settings values is this function's job, not the caller's. The
		 * metacharacter strips some callers still run before calling in are older
		 * belt and braces, not the thing keeping the file readable; a new settings
		 * field does not need one.
		 */
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Generating PHP source for the config file, which is what var_export() is for.
		$text = var_export( (string) $value, true );

		/*
		 * var_export() emits newlines literally, and wp_cache_replace_line() works a
		 * line at a time: its '^ *\$field' match finds only the first physical line, so
		 * the next write of the same field replaces that and orphans the tail. The
		 * orphan stops the file parsing, and it is included before WordPress boots, so
		 * that is a fatal error rather than a degraded cache. Keep entries to one line:
		 * a value holding a newline is written as $field = 'one' . "\n" . 'two';
		 */
		$text = strtr(
			$text,
			array(
				"\r" => '\' . "\r" . \'',
				"\n" => '\' . "\n" . \'',
			)
		);

		return wp_cache_replace_line( '^ *\$' . $field, "\$$field = $text;", $wp_cache_config_file );
	}
}

function wp_cache_replace_line( $old, $new, $my_file ) {
	if ( ! is_string( $my_file ) || @is_file( $my_file ) === false ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( function_exists( 'set_transient' ) ) {
			set_transient( 'wpsc_config_error', 'config_file_missing', 10 );
		}
		return false;
	}
	if ( ! is_writeable_ACLSafe( $my_file ) ) {
		if ( function_exists( 'set_transient' ) ) {
			set_transient( 'wpsc_config_error', 'config_file_ro', 10 );
		}
		trigger_error( "Error: file $my_file is not writable." );
		return false;
	}

	$found  = false;
	$loaded = false;
	$c      = 0;
	$lines  = array();
	while ( ! $loaded ) {
		$lines = file( $my_file );
		if ( ! empty( $lines ) && is_array( $lines ) ) {
			$loaded = true;
		} else {
			++$c;
			if ( $c > 100 ) {
				if ( function_exists( 'set_transient' ) ) {
					set_transient( 'wpsc_config_error', 'config_file_not_loaded', 10 );
				}
				trigger_error( "wp_cache_replace_line: Error  - file $my_file could not be loaded." );
				return false;
			}
		}
	}
	foreach ( (array) $lines as $line ) {
		if (
			trim( $new ) != '' &&
			trim( $new ) == trim( $line )
		) {
			wp_cache_debug( "wp_cache_replace_line: setting not changed - $new" );
			return true;
		} elseif ( preg_match( "/$old/", $line ) ) {
			wp_cache_debug( 'wp_cache_replace_line: changing line ' . trim( $line ) . " to *$new*" );
			$found = true;
		}
	}

	$tmp_config_filename = tempnam( $GLOBALS['cache_path'], md5( (string) wp_rand( 0, 9999 ) ) );
	if ( file_exists( $tmp_config_filename . '.php' ) ) {
		unlink( $tmp_config_filename . '.php' );
		if ( file_exists( $tmp_config_filename . '.php' ) ) {
			die( __( 'WARNING: attempt to intercept updating of config file.', 'wp-super-cache' ) );
		}
	}
	rename( $tmp_config_filename, $tmp_config_filename . '.php' );
	$tmp_config_filename .= '.php';
	wp_cache_debug( 'wp_cache_replace_line: writing to ' . $tmp_config_filename );
	$fd = fopen( $tmp_config_filename, 'w' );
	if ( ! $fd ) {
		if ( function_exists( 'set_transient' ) ) {
			set_transient( 'wpsc_config_error', 'config_file_ro', 10 );
		}
		trigger_error( "wp_cache_replace_line: Error  - could not write to $my_file" );
		return false;
	}
	if ( $found ) {
		foreach ( (array) $lines as $line ) {
			if ( ! preg_match( "/$old/", $line ) ) {
				fwrite( $fd, $line );
			} elseif ( $new != '' ) {
				fwrite( $fd, "$new\n" );
			}
		}
	} else {
		$done = false;
		foreach ( (array) $lines as $line ) {
			if ( $done || ! preg_match( '/^(if\ \(\ \!\ )?define|\$|\?>/', $line ) ) {
				fwrite( $fd, $line );
			} else {
				fwrite( $fd, "$new\n" );
				fwrite( $fd, $line );
				$done = true;
			}
		}
	}
	fclose( $fd );

	$my_file_permissions = fileperms( $my_file );

	rename( $tmp_config_filename, $my_file );

	if ( false !== $my_file_permissions ) {
		chmod( $my_file, $my_file_permissions );
	}

	wp_cache_debug( 'wp_cache_replace_line: moved ' . $tmp_config_filename . ' to ' . $my_file );

	if ( function_exists( 'opcache_invalidate' ) ) {
		@opcache_invalidate( $my_file );
	}

	return true;
}

function wpsc_shutdown_message() {
	static $did_wp_footer = false;
	global $wp_super_cache_comments;

	if ( ! defined( 'WPSCSHUTDOWNMESSAGE' ) || ( isset( $wp_super_cache_comments ) && ! $wp_super_cache_comments ) ) {
		return;
	}

	if ( ! $did_wp_footer ) {
		$did_wp_footer = true;
		register_shutdown_function( 'wpsc_shutdown_message' );
	} else {
		echo PHP_EOL . '<!-- WP Super Cache: ' . esc_html( constant( 'WPSCSHUTDOWNMESSAGE' ) ) . ' -->' . PHP_EOL;
	}
}

function wp_cache_phase2() {
	global $wp_cache_gzip_encoding, $super_cache_enabled, $cache_rebuild_files, $cache_enabled, $wp_cache_gmt_offset, $wp_cache_blog_charset;

	if ( $cache_enabled == false ) {
		wp_cache_debug( 'wp_cache_phase2: Caching disabled! Exit' );
		define( 'WPSCSHUTDOWNMESSAGE', __( 'Caching disabled. Page not cached.', 'wp-super-cache' ) );
		add_action( 'wp_footer', 'wpsc_shutdown_message' );
		return false;
	}

	if ( wp_cache_user_agent_is_rejected() ) {
		wp_cache_debug( 'wp_cache_phase2: No caching to do as user agent rejected.' );
		return false;
	}

	if ( ob_get_level() > 1 ) {
		global $wp_super_cache_late_init;
		wp_cache_debug( '***********************************************************************************' );
		wp_cache_debug( '* An extra output buffer has been detected. Check your plugins, themes,           *' );
		wp_cache_debug( '* mu-plugins, and other custom code as this may interfere with caching.           *' );

		if ( isset( $wp_super_cache_late_init ) && $wp_super_cache_late_init ) {
			wp_cache_debug( '* Late init is enabled. This allows third-party code to run before WP Super Cache *' );
			wp_cache_debug( '* sets up an output buffer. That code may have set up the output buffer.          *' );
		}
		wp_cache_debug( '***********************************************************************************' );
	}

	wp_cache_debug( 'In WP Cache Phase 2', 5 );

	$wp_cache_gmt_offset   = get_option( 'gmt_offset' ); // caching for later use when wpdb is gone. https://wordpress.org/support/topic/224349
	$wp_cache_blog_charset = get_option( 'blog_charset' );

	wp_cache_mutex_init();
	if ( function_exists( 'add_action' ) && ( ! defined( 'WPLOCKDOWN' ) || constant( 'WPLOCKDOWN' ) == '0' ) ) {
		wp_cache_debug( 'Setting up WordPress actions', 5 );

		add_action( 'template_redirect', 'wp_super_cache_query_vars' );
		add_filter( 'wp_redirect_status', 'wpsc_catch_http_status_code' );
		add_filter( 'status_header', 'wpsc_catch_status_header', 10, 2 );
		add_filter( 'supercache_filename_str', 'wp_cache_check_mobile' );

		wpsc_register_post_hooks();

		do_cacheaction( 'add_cacheaction' );
	}

	if ( wpsc_is_backend() ) {
		wp_cache_debug( 'Not caching wp-admin requests.', 5 );
		return false;
	}

	if ( wpsc_is_get_query() ) {
		wp_cache_debug( 'Supercache caching disabled. Only using wp-cache. Non empty GET request. ' . wpsc_dump_get_request(), 5 );
		$super_cache_enabled = false;
	}

	if ( defined( 'WPSC_VARY_HEADER' ) ) {
		if ( WPSC_VARY_HEADER != '' ) {
			header( 'Vary: ' . WPSC_VARY_HEADER );
		}
	} else {
		header( 'Vary: Accept-Encoding, Cookie' );
	}

	ob_start( 'wp_cache_ob_callback' );
	wp_cache_debug( 'Created output buffer', 4 );

	// restore old supercache file temporarily
	if ( ( $_SERVER['REQUEST_METHOD'] !== 'POST' && empty( $_POST ) ) && $super_cache_enabled && $cache_rebuild_files ) {
		$user_info = wp_cache_get_cookies_values();

		if ( empty( $user_info )
			|| true === apply_filters( 'do_createsupercache', $user_info )
		) {
			wpcache_do_rebuild( get_current_url_supercache_dir() );
		}
	}

	schedule_wp_gc();
}

function wpsc_register_post_hooks() {
	static $done = false;

	if ( $done ) {
		return;
	}

	if ( false === $GLOBALS['cache_enabled']
		|| ( defined( 'WPLOCKDOWN' ) && constant( 'WPLOCKDOWN' ) != '0' )
	) {
		$done = true;
		return;
	}

	wpsc_add_post_hooks();
	$done = true;
}

/**
 * Hook the cache clearing into post, comment and other site changes.
 *
 * Unconditional, unlike wpsc_register_post_hooks(), so tests can wire up what
 * a live site runs.
 */
function wpsc_add_post_hooks() {
	// Post ID is received
	add_action( 'wp_trash_post', 'wp_cache_post_edit', 0 );
	add_action( 'publish_post', 'wp_cache_post_edit', 0 );
	add_action( 'edit_post', 'wp_cache_post_change', 0 ); // leaving a comment called edit_post
	add_action( 'delete_post', 'wp_cache_post_edit', 0 );
	add_action( 'publish_phone', 'wp_cache_post_edit', 0 );

	// Coment ID is received
	add_action( 'trackback_post', 'wp_cache_get_postid_from_comment', 99 );
	add_action( 'pingback_post', 'wp_cache_get_postid_from_comment', 99 );
	add_action( 'comment_post', 'wp_cache_get_postid_from_comment', 99 );
	add_action( 'edit_comment', 'wp_cache_get_postid_from_comment', 99 );
	add_action( 'wp_set_comment_status', 'wp_cache_get_postid_from_comment', 99, 2 );

	// No post_id is available
	add_action( 'switch_theme', 'wp_cache_no_postid', 99 );
	add_action( 'edit_user_profile_update', 'wp_cache_no_postid', 99 );
	add_action( 'wp_update_nav_menu', 'wp_cache_clear_cache_on_menu' );
	add_action( 'clean_post_cache', 'wp_cache_post_edit' );
	add_action( 'pre_post_update', 'wpsc_remember_published_permalink', 10, 2 );
	add_action( 'transition_post_status', 'wpsc_post_transition', 10, 3 );

	// Cron hooks
	add_action( 'wp_cache_gc', 'wp_cache_gc_cron' );
	add_action( 'wp_cache_gc_watcher', 'wp_cache_gc_watcher' );
}

function wpcache_do_rebuild( $dir ) {
	global $do_rebuild_list, $cache_path, $wpsc_file_mtimes;
	wp_cache_debug( "wpcache_do_rebuild: doing rebuild for $dir" );

	if ( ! is_dir( $dir ) ) {
		wp_cache_debug( "wpcache_do_rebuild: exiting as directory is not a directory: $dir" );
		return false;
	}

	$dir = wpsc_get_realpath( $dir );
	if ( ! $dir ) {
		wp_cache_debug( 'wpcache_do_rebuild: exiting as directory does not exist.' );
		return false;
	}

	if ( isset( $do_rebuild_list[ $dir ] ) ) {
		wp_cache_debug( "wpcache_do_rebuild: directory already rebuilt: $dir" );
		return false;
	}

	$protected = wpsc_get_protected_directories();
	foreach ( $protected as $id => $directory ) {
		$protected[ $id ] = wpsc_get_realpath( $directory );
	}

	if ( ! wpsc_is_in_cache_directory( $dir ) ) {
		wp_cache_debug( "wpcache_do_rebuild: exiting as directory not in cache_path: $dir" );
		return false;
	}

	if ( in_array( $dir, $protected ) ) {
		wp_cache_debug( "wpcache_do_rebuild: exiting as directory is protected: $dir" );
		return false;
	}

	if ( ! is_dir( $dir ) ) {
		wp_cache_debug( "wpcache_do_rebuild: exiting as directory is not a directory: $dir" );
		return false;
	}

	$dh = @opendir( $dir );
	if ( false == $dh ) {
		wp_cache_debug( "wpcache_do_rebuild: exiting as could not open directory for reading: $dir" );
		return false;
	}

	$dir              = trailingslashit( $dir );
	$wpsc_file_mtimes = array();
	while ( ( $file = readdir( $dh ) ) !== false ) {
		if ( $file == '.' || $file == '..' || false == is_file( $dir . $file ) ) {
			continue;
		}

		$cache_file = $dir . $file;
		// if the file is index.html.needs-rebuild and index.html doesn't exist and
		// if the rebuild file is less than 10 seconds old then remove the ".needs-rebuild"
		// extension so index.html can be served to other visitors temporarily
		// until index.html is generated again at the end of this page.

		if ( substr( $cache_file, -14 ) != '.needs-rebuild' ) {
			wp_cache_debug( "wpcache_do_rebuild: base file found: $cache_file" );
			continue;
		}

		wp_cache_debug( "wpcache_do_rebuild: found rebuild file: $cache_file" );

		if ( @file_exists( substr( $cache_file, 0, -14 ) ) ) {
			wp_cache_debug( "wpcache_do_rebuild: rebuild file deleted because base file found: $cache_file" );
			@unlink( $cache_file ); // delete the rebuild file because index.html already exists
			continue;
		}

		$mtime = @filemtime( $cache_file );
		if ( $mtime && ( time() - $mtime ) < 10 ) {
			wp_cache_debug( "wpcache_do_rebuild: rebuild file is new: $cache_file" );
			$base_file = substr( $cache_file, 0, -14 );
			if ( false == @rename( $cache_file, $base_file ) ) { // rename the rebuild file
				@unlink( $cache_file );
				wp_cache_debug( "wpcache_do_rebuild: rebuild file rename failed. Deleted rebuild file: $cache_file" );
			} else {
				$do_rebuild_list[ $dir ]        = 1;
				$wpsc_file_mtimes[ $base_file ] = $mtime;
				wp_cache_debug( "wpcache_do_rebuild: rebuild file renamed: $base_file" );
			}
		} else {
			wp_cache_debug( "wpcache_do_rebuild: rebuild file deleted because it's too old: $cache_file" );
			@unlink( $cache_file ); // delete the rebuild file because index.html already exists
		}
	}
}

function wpcache_logged_in_message() {
	echo '<!-- WP Super Cache did not cache this page because you are logged in and "Don\'t cache pages for logged in users" is enabled. -->';
}

function wp_cache_user_agent_is_rejected() {
	global $cache_rejected_user_agent;

	if ( empty( $cache_rejected_user_agent ) || ! is_array( $cache_rejected_user_agent ) ) {
		return false;
	}

	$headers = wpsc_apache_request_headers();
	if ( empty( $headers['User-Agent'] ) ) {
		return false;
	}

	foreach ( $cache_rejected_user_agent as $user_agent ) {
		if ( ! empty( $user_agent ) && stristr( $headers['User-Agent'], $user_agent ) ) {
			return true;
		}
	}

	return false;
}

function wp_cache_get_response_headers() {
	static $known_headers = array(
		'Access-Control-Allow-Origin',
		'Access-Control-Allow-Methods',
		'Access-Control-Allow-Headers',
		'Accept-Ranges',
		'Age',
		'Allow',
		'Cache-Control',
		'Connection',
		'Content-Encoding',
		'Content-Language',
		'Content-Length',
		'Content-Location',
		'Content-MD5',
		'Content-Disposition',
		'Content-Range',
		'Content-Type',
		'Cross-Origin-Embedder-Policy',
		'Cross-Origin-Embedder-Policy-Report-Only',
		'Cross-Origin-Opener-Policy',
		'Cross-Origin-Opener-Policy-Report-Only',
		'Cross-Origin-Resource-Policy',
		'Date',
		'ETag',
		'Expires',
		'Last-Modified',
		'Link',
		'Location',
		'P3P',
		'Permissions-Policy',
		'Pragma',
		'Proxy-Authenticate',
		'Referrer-Policy',
		'Refresh',
		'Retry-After',
		'Server',
		'Status',
		'Strict-Transport-Security',
		'Trailer',
		'Transfer-Encoding',
		'Upgrade',
		'Vary',
		'Via',
		'Warning',
		'WWW-Authenticate',
		'X-Frame-Options',
		'Public-Key-Pins',
		'X-XSS-Protection',
		'Content-Security-Policy',
		'X-Pingback',
		'X-Content-Security-Policy',
		'X-WebKit-CSP',
		'X-Content-Type-Options',
		'X-Permitted-Cross-Domain-Policies',
		'X-Powered-By',
		'X-UA-Compatible',
		'X-Robots-Tag',
	);

	if ( ! function_exists( 'headers_list' ) ) {
		return array();
	}

	$known_headers = apply_filters( 'wpsc_known_headers', $known_headers );

	if ( ! isset( $known_headers['age'] ) ) {
		$known_headers = array_map( 'strtolower', $known_headers );
	}

	$headers = array();
	foreach ( headers_list() as $hdr ) {
		$ptr = strpos( $hdr, ':' );

		if ( empty( $ptr ) ) {
			continue;
		}

		$hdr_key = rtrim( substr( $hdr, 0, $ptr ) );

		if ( in_array( strtolower( $hdr_key ), $known_headers, true ) ) {
			$hdr_val = ltrim( substr( $hdr, $ptr + 1 ) );

			if ( ! empty( $headers[ $hdr_key ] ) ) {
				$hdr_val = $headers[ $hdr_key ] . ', ' . $hdr_val;
			}

			$headers[ $hdr_key ] = $hdr_val;
		}
	}

	return $headers;
}

function wpsc_is_rejected_cookie() {
	global $wpsc_rejected_cookies;
	if ( false == is_array( $wpsc_rejected_cookies ) ) {
		return false;
	}

	foreach ( $wpsc_rejected_cookies as $expr ) {
		if ( $expr !== '' && $match = preg_grep( "~$expr~", array_keys( $_COOKIE ) ) ) {
			wp_cache_debug( 'wpsc_is_rejected_cookie: found cookie: ' . $expr );
			return true;
		}
	}
	return false;
}

/**
 * Whether the rejected URL strings reject a full URL, such as a permalink.
 *
 * Checks the URL the same way a live request for it is checked: rules see the
 * path and query string, not the scheme or host, so `^/my-account/` matches.
 *
 * @param string $url Full URL.
 * @return bool True if the page must not be cached.
 */
function wpsc_is_url_rejected( $url ) {
	$parts = wp_parse_url( $url );
	if ( false === $parts ) {
		return true; // Unparseable: don't cache.
	}

	$uri = isset( $parts['path'] ) ? $parts['path'] : '/';
	if ( isset( $parts['query'] ) ) {
		$uri .= '?' . $parts['query'];
	}

	return wp_cache_is_rejected( $uri );
}

function wp_cache_is_rejected( $uri ) {
	global $cache_rejected_uri;

	if ( empty( $uri ) ) {
		return true; // do not cache if we don't know the URI.
	}

	$auto_rejected = array( '/wp-admin/', 'xmlrpc.php', 'wp-app.php' );
	foreach ( $auto_rejected as $u ) {
		if ( strstr( $uri, $u ) ) {
			return true; // we don't allow caching of wp-admin for security reasons
		}
	}
	if ( false == is_array( $cache_rejected_uri ) ) {
		return false;
	}
	foreach ( $cache_rejected_uri as $expr ) {
		// An admin can save an invalid regular expression; it rejects nothing.
		if ( '' !== $expr && @preg_match( '~' . wpsc_escape_tilde_delimiter( $expr ) . '~', $uri ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return true;
		}
	}
	return false;
}

/**
 * Escapes each unescaped ~ in a rejected URL string, so that it can be put
 * between ~ delimiters: a ~ in a path like /~bob/ would otherwise end the
 * pattern early. A ~ that is already escaped is left alone.
 *
 * @param string $expr A rejected URL string, a regular expression without delimiters.
 * @return string
 */
function wpsc_escape_tilde_delimiter( $expr ) {
	// A ~ preceded by an even number of backslashes (none included) is not escaped.
	return preg_replace( '/(?<!\\\\)((?:\\\\\\\\)*)~/', '$1\\~', $expr );
}

function wp_cache_mutex_init() {
	global $mutex, $wp_cache_mutex_disabled, $use_flock, $blog_cache_dir, $mutex_filename, $sem_id;

	if ( defined( 'WPSC_DISABLE_LOCKING' ) || ( isset( $wp_cache_mutex_disabled ) && $wp_cache_mutex_disabled ) ) {
		return true;
	}

	if ( ! is_bool( $use_flock ) ) {
		if ( function_exists( 'sem_get' ) ) {
			$use_flock = false;
		} else {
			$use_flock = true;
		}
	}

	$mutex = false;
	if ( $use_flock ) {
		setup_blog_cache_dir();
		wp_cache_debug( "Created mutex lock on filename: {$blog_cache_dir}{$mutex_filename}", 5 );
		$mutex = @fopen( $blog_cache_dir . $mutex_filename, 'w' );
	} else {
		wp_cache_debug( "Created mutex lock on semaphore: {$sem_id}", 5 );
		// PHP 8.0 expects a bool. Prior expects an int.
		$auto_release = ( version_compare( phpversion(), '8.0.0', '<=' ) ) ? 1 : true;
		$mutex        = @sem_get( $sem_id, 1, 0666, $auto_release );
	}
}

function wp_cache_writers_entry() {
	global $mutex, $wp_cache_mutex_disabled, $use_flock;

	if ( defined( 'WPSC_DISABLE_LOCKING' ) || ( isset( $wp_cache_mutex_disabled ) && $wp_cache_mutex_disabled ) ) {
		return true;
	}

	if ( ! $mutex ) {
		wp_cache_debug( '(writers entry) mutex lock not created. not caching.', 2 );
		return false;
	}

	if ( $use_flock ) {
		wp_cache_debug( 'grabbing lock using flock()', 5 );
		flock( $mutex, LOCK_EX );
	} else {
		wp_cache_debug( 'grabbing lock using sem_acquire()', 5 );
		@sem_acquire( $mutex );
	}

	return true;
}

function wp_cache_writers_exit() {
	global $mutex, $wp_cache_mutex_disabled, $use_flock;

	if ( defined( 'WPSC_DISABLE_LOCKING' ) || ( isset( $wp_cache_mutex_disabled ) && $wp_cache_mutex_disabled ) ) {
		return true;
	}

	if ( ! $mutex ) {
		wp_cache_debug( '(writers exit) mutex lock not created. not caching.', 2 );
		return false;
	}

	if ( $use_flock ) {
		wp_cache_debug( 'releasing lock using flock()', 5 );
		flock( $mutex, LOCK_UN );
	} else {
		wp_cache_debug( 'releasing lock using sem_release() and sem_remove()', 5 );
		@sem_release( $mutex );
		if ( defined( 'WPSC_REMOVE_SEMAPHORE' ) ) {
			@sem_remove( $mutex );
		}
	}
}

function wp_super_cache_query_vars() {
	global $wp_super_cache_query;

	if ( is_search() ) {
		$wp_super_cache_query['is_search'] = 1;
	}
	if ( is_page() ) {
		$wp_super_cache_query['is_page'] = 1;
	}
	if ( is_archive() ) {
		$wp_super_cache_query['is_archive'] = 1;
	}
	if ( is_tag() ) {
		$wp_super_cache_query['is_tag'] = 1;
	}
	if ( is_single() ) {
		$wp_super_cache_query['is_single'] = 1;
	}
	if ( is_category() ) {
		$wp_super_cache_query['is_category'] = 1;
	}
	if ( is_front_page() ) {
		$wp_super_cache_query['is_front_page'] = 1;
	}
	if ( is_home() ) {
		$wp_super_cache_query['is_home'] = 1;
	}
	if ( is_author() ) {
		$wp_super_cache_query['is_author'] = 1;
	}

	// REST API
	if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ||
		( defined( 'JSON_REQUEST' ) && JSON_REQUEST ) ||
		( defined( 'WC_API_REQUEST' ) && WC_API_REQUEST )
	) {
		$wp_super_cache_query['is_rest'] = 1;
	}

	// Feeds, sitemaps and robots.txt
	if ( is_feed() ) {
		$wp_super_cache_query['is_feed'] = 1;
		if ( get_query_var( 'feed' ) == 'sitemap' ) {
			$wp_super_cache_query['is_sitemap'] = 1;
		}
	} elseif ( get_query_var( 'sitemap' ) || get_query_var( 'xsl' ) || get_query_var( 'xml_sitemap' ) ) {
		$wp_super_cache_query['is_feed']    = 1;
		$wp_super_cache_query['is_sitemap'] = 1;
	} elseif ( is_robots() ) {
		$wp_super_cache_query['is_robots'] = 1;
	}

	// Reset everything if it's 404
	if ( is_404() ) {
		$wp_super_cache_query = array( 'is_404' => 1 );
	}

	return $wp_super_cache_query;
}

function wpsc_catch_status_header( $status_header, $code ) {

	if ( $code != 200 ) {
		wpsc_catch_http_status_code( $code );
	}

	return $status_header;
}

function wpsc_catch_http_status_code( $status ) {
	global $wp_super_cache_query;

	if ( in_array( intval( $status ), array( 301, 302, 303, 307 ) ) ) {
		$wp_super_cache_query['is_redirect'] = 1;
	} elseif ( $status == 304 ) {
		$wp_super_cache_query['is_304'] = 1;
	} elseif ( $status == 404 ) {
		$wp_super_cache_query['is_404'] = 1;
	}

	return $status;
}

function wpsc_is_fatal_error() {
	global $wp_super_cache_query;

	if ( null === ( $error = error_get_last() ) ) {
		return false;
	}

	if ( $error['type'] & ( E_ERROR | E_CORE_ERROR | E_PARSE | E_COMPILE_ERROR | E_USER_ERROR ) ) {
		$wp_super_cache_query['is_fatal_error'] = 1;
		return true;
	}

	return false;
}

/**
 * Run a page-buffer filter, keeping the page if a callback returns nothing usable.
 *
 * A callback that fails and returns null, false or '' would otherwise blank the
 * page for every visitor.
 *
 * @param string $hook_name Filter hook name.
 * @param string $buffer    The page.
 * @return string The filtered page, or $buffer if the result was not a non-empty string.
 */
function wpsc_apply_buffer_filter( $hook_name, $buffer ) {
	$filtered = apply_filters( $hook_name, $buffer );

	if ( ! is_string( $filtered ) || '' === $filtered ) {
		// Redirects, HEAD requests and 304s arrive empty; that's not a callback's fault.
		if ( '' !== $buffer ) {
			wp_cache_debug( "wpsc_apply_buffer_filter: a {$hook_name} callback returned an empty or non-string page. Ignoring it." );
		}
		return $buffer;
	}

	return $filtered;
}

function wp_cache_ob_callback( $buffer ) {
	global $wp_cache_pages, $wp_query, $wp_super_cache_query, $cache_acceptable_files, $wp_cache_no_cache_for_get, $wp_cache_request_uri, $do_rebuild_list, $wpsc_file_mtimes, $wpsc_save_headers, $super_cache_enabled;
	$script = basename( $_SERVER['PHP_SELF'] );

	// All the things that can stop a page being cached
	$cache_this_page = true;

	// Snapshots from phase 1, so a plugin that rewrites REQUEST_URI doesn't count as a change.
	$write_blocker = wpsc_cache_write_blocker(
		(string) ( $GLOBALS['wpsc_raw_request_uri'] ?? '' ),
		(string) ( $GLOBALS['wpsc_unsanitized_request_uri'] ?? '' ),
		(string) $wp_cache_request_uri
	);

	if ( wpsc_is_fatal_error() ) {
		wp_cache_debug( 'wp_cache_ob_callback: PHP Fatal error occurred. Not caching incomplete page.' );
		$cache_this_page = false;
	} elseif ( empty( $wp_super_cache_query ) && ! empty( $buffer ) && is_object( $wp_query ) && method_exists( $wp_query, 'get' ) ) {
		$wp_super_cache_query = wp_super_cache_query_vars();
	} elseif ( empty( $wp_super_cache_query ) && function_exists( 'http_response_code' ) ) {
		wpsc_catch_http_status_code( http_response_code() );
	}

	$buffer = wpsc_apply_buffer_filter( 'wp_cache_ob_callback_filter', $buffer );

	if ( defined( 'DONOTCACHEPAGE' ) ) {
		wp_cache_debug( 'DONOTCACHEPAGE defined. Caching disabled.', 2 );
		$cache_this_page = false;
	} elseif ( $wp_cache_no_cache_for_get && wpsc_is_get_query() ) {
		wp_cache_debug( 'Non empty GET request. Caching disabled on settings page. ' . wpsc_dump_get_request(), 1 );
		$cache_this_page = false;
	} elseif ( $_SERVER['REQUEST_METHOD'] == 'POST' || ! empty( $_POST ) || get_option( 'gzipcompression' ) ) {
		wp_cache_debug( 'Not caching POST request.', 5 );
		$cache_this_page = false;
	} elseif ( $_SERVER['REQUEST_METHOD'] == 'PUT' ) {
		wp_cache_debug( 'Not caching PUT request.', 5 );
		$cache_this_page = false;
	} elseif ( $_SERVER['REQUEST_METHOD'] == 'DELETE' ) {
		wp_cache_debug( 'Not caching DELETE request.', 5 );
		$cache_this_page = false;
	} elseif ( isset( $_GET['preview'] ) ) {
		wp_cache_debug( 'Not caching preview post.', 2 );
		$cache_this_page = false;
	} elseif ( ! in_array( $script, (array) $cache_acceptable_files ) && wp_cache_is_rejected( $wp_cache_request_uri ) ) {
		wp_cache_debug( 'URI rejected. Not Caching', 2 );
		$cache_this_page = false;
	} elseif ( '' !== $write_blocker ) {
		wp_cache_debug( "Not caching: $write_blocker.", 2 );
		$cache_this_page = false;
	} elseif ( wp_cache_user_agent_is_rejected() ) {
		wp_cache_debug( "USER AGENT ({$_SERVER[ 'HTTP_USER_AGENT' ]}) rejected. Not Caching", 4 );
		$cache_this_page = false;
	} elseif ( isset( $wp_cache_pages['single'] ) && $wp_cache_pages['single'] == 1 && isset( $wp_super_cache_query['is_single'] ) ) {
		wp_cache_debug( 'Not caching single post.', 2 );
		$cache_this_page = false;
	} elseif ( isset( $wp_cache_pages['pages'] ) && $wp_cache_pages['pages'] == 1 && isset( $wp_super_cache_query['is_page'] ) ) {
		wp_cache_debug( 'Not caching single page.', 2 );
		$cache_this_page = false;
	} elseif ( isset( $wp_cache_pages['archives'] ) && $wp_cache_pages['archives'] == 1 && isset( $wp_super_cache_query['is_archive'] ) ) {
		wp_cache_debug( 'Not caching archive page.', 2 );
		$cache_this_page = false;
	} elseif ( isset( $wp_cache_pages['tag'] ) && $wp_cache_pages['tag'] == 1 && isset( $wp_super_cache_query['is_tag'] ) ) {
		wp_cache_debug( 'Not caching tag page.', 2 );
		$cache_this_page = false;
	} elseif ( isset( $wp_cache_pages['category'] ) && $wp_cache_pages['category'] == 1 && isset( $wp_super_cache_query['is_category'] ) ) {
		wp_cache_debug( 'Not caching category page.', 2 );
		$cache_this_page = false;
	} elseif ( isset( $wp_cache_pages['frontpage'] ) && $wp_cache_pages['frontpage'] == 1 && isset( $wp_super_cache_query['is_front_page'] ) ) {
		wp_cache_debug( 'Not caching front page.', 2 );
		$cache_this_page = false;
	} elseif ( isset( $wp_cache_pages['home'] ) && $wp_cache_pages['home'] == 1 && isset( $wp_super_cache_query['is_home'] ) ) {
		wp_cache_debug( 'Not caching home page.', 2 );
		$cache_this_page = false;
	} elseif ( isset( $wp_cache_pages['search'] ) && $wp_cache_pages['search'] == 1 && isset( $wp_super_cache_query['is_search'] ) ) {
		wp_cache_debug( 'Not caching search page.', 2 );
		$cache_this_page = false;
	} elseif ( isset( $wp_cache_pages['author'] ) && $wp_cache_pages['author'] == 1 && isset( $wp_super_cache_query['is_author'] ) ) {
		wp_cache_debug( 'Not caching author page.', 2 );
		$cache_this_page = false;
	} elseif ( isset( $wp_cache_pages['feed'] ) && $wp_cache_pages['feed'] == 1 && isset( $wp_super_cache_query['is_feed'] ) ) {
		wp_cache_debug( 'Not caching feed.', 2 );
		$cache_this_page = false;
	} elseif ( isset( $wp_super_cache_query['is_rest'] ) ) {
		wp_cache_debug( 'REST API detected. Caching disabled.' );
		$cache_this_page = false;
	} elseif ( isset( $wp_super_cache_query['is_robots'] ) ) {
		wp_cache_debug( 'robots.txt detected. Caching disabled.' );
		$cache_this_page = false;
	} elseif ( isset( $wp_super_cache_query['is_redirect'] ) ) {
		wp_cache_debug( 'Redirect detected. Caching disabled.' );
		$cache_this_page = false;
	} elseif ( isset( $wp_super_cache_query['is_304'] ) ) {
		wp_cache_debug( 'HTTP 304 (Not Modified) sent. Caching disabled.' );
		$cache_this_page = false;
	} elseif ( empty( $wp_super_cache_query ) && ! empty( $buffer ) && apply_filters( 'wpsc_only_cache_known_pages', 1 ) ) {
		wp_cache_debug( 'wp_cache_ob_callback: wp_super_cache_query is empty. Not caching unknown page type. Return 0 to the wpsc_only_cache_known_pages filter to cache this page.' );
		$cache_this_page = false;
	} elseif ( wpsc_is_caching_user_disabled() ) {
		wp_cache_debug( 'wp_cache_ob_callback: Caching disabled for known user. User logged in or cookie found.' );
		$cache_this_page = false;
	}

	if ( isset( $wpsc_save_headers ) && $wpsc_save_headers ) {
		$super_cache_enabled = false; // use standard caching to record headers
	}

	if ( $cache_this_page ) {

		wp_cache_debug( 'Output buffer callback', 4 );

		$buffer = wp_cache_get_ob( $buffer );
		wp_cache_shutdown_callback();

		if ( ! empty( $wpsc_file_mtimes ) && is_array( $wpsc_file_mtimes ) ) {
			foreach ( $wpsc_file_mtimes as $cache_file => $old_mtime ) {
				if ( $old_mtime == @filemtime( $cache_file ) ) {
					wp_cache_debug( "wp_cache_ob_callback deleting unmodified rebuilt cache file: $cache_file" );
					if ( wp_cache_confirm_delete( $cache_file ) ) {
						@unlink( $cache_file );
					}
				}
			}
		}
		return $buffer;
	} else {
		if ( ! empty( $do_rebuild_list ) && is_array( $do_rebuild_list ) ) {
			foreach ( $do_rebuild_list as $dir => $n ) {
				if ( wp_cache_confirm_delete( $dir ) ) {
					wp_cache_debug( 'wp_cache_ob_callback clearing rebuilt files in ' . $dir );
					wpsc_delete_files( $dir );
				}
			}
		}
		return wp_cache_maybe_dynamic( $buffer );
	}
}

function wpsc_skip_debug_output( $buffer ) {
	return strpos( $buffer, '<html' ) === false ||
		( defined( 'REST_REQUEST' ) && REST_REQUEST ) ||
		( defined( 'JSON_REQUEST' ) && JSON_REQUEST ) ||
		( defined( 'WC_API_REQUEST' ) && WC_API_REQUEST ) ||
		( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ||
		( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() );
}

function wp_cache_append_tag( &$buffer ) {
	global $wp_cache_gmt_offset, $wp_super_cache_comments;
	global $cache_enabled, $super_cache_enabled;

	if ( false == isset( $wp_super_cache_comments ) ) {
		$wp_super_cache_comments = 1;
	}

	if ( $wp_super_cache_comments == 0 ) {
		return false;
	}

	$timestamp = gmdate( 'Y-m-d H:i:s', ( time() + ( $wp_cache_gmt_offset * 3600 ) ) );
	if ( $cache_enabled || $super_cache_enabled ) {
		$msg = "Cached page generated by WP-Super-Cache on $timestamp";
	} else {
		$msg = "Live page served on $timestamp";
	}

	if ( wpsc_skip_debug_output( $buffer ) ) {
		wp_cache_debug( site_url( $_SERVER['REQUEST_URI'] ) . ' - ' . $msg );
		return false;
	}

	$buffer .= "\n<!-- $msg -->\n";
}

function wp_cache_add_to_buffer( &$buffer, $text ) {
	global $wp_super_cache_comments;

	if ( false == isset( $wp_super_cache_comments ) ) {
		$wp_super_cache_comments = 1;
	}

	if ( $wp_super_cache_comments == 0 ) {
		return false;
	}

	if ( wpsc_skip_debug_output( $buffer ) ) {
		wp_cache_debug( site_url( $_SERVER['REQUEST_URI'] ) . ' - ' . $text );
		return false;
	}

	$buffer .= "\n<!-- $text -->";
}

/*
 * If dynamic caching is enabled then run buffer through wpsc_cachedata filter before returning it.
 * or we'll return template tags to visitors.
 */
function wp_cache_maybe_dynamic( &$buffer ) {
	global $wp_cache_mfunc_enabled;
	if ( $wp_cache_mfunc_enabled == 1 && do_cacheaction( 'wpsc_cachedata_safety', 0 ) === 1 ) {
		wp_cache_debug( 'wp_cache_maybe_dynamic: filtered $buffer through wpsc_cachedata', 4 );
		return do_cacheaction( 'wpsc_cachedata', $buffer ); // dynamic content for display
	} else {
		wp_cache_debug( 'wp_cache_maybe_dynamic: returned $buffer', 4 );
		return $buffer;
	}
}

function wp_cache_get_ob( &$buffer ) {
	global $cache_enabled, $cache_path, $cache_filename, $wp_start_time, $supercachedir;
	global $new_cache, $wp_cache_meta, $cache_compression, $wp_super_cache_query;
	global $wp_cache_gzip_encoding, $super_cache_enabled;
	global $gzsize, $supercacheonly;
	global $blog_cache_dir, $wp_supercache_cache_list;
	global $wp_cache_not_logged_in, $cache_max_time;
	global $wp_cache_is_home, $wp_cache_front_page_checks, $wp_cache_mfunc_enabled;

	if ( ! isset( $wp_cache_mfunc_enabled ) ) {
		$wp_cache_mfunc_enabled = 0;
	}

	$new_cache     = true;
	$wp_cache_meta = array();

	/*
	 * Mode paranoic, check for closing tags
	 * we avoid caching incomplete files */
	if ( $buffer == '' ) {
		$new_cache = false;
		if ( isset( $GLOBALS['wp_super_cache_debug'] ) && $GLOBALS['wp_super_cache_debug'] ) {
			wp_cache_debug( "Buffer is blank. Output buffer may have been corrupted by another plugin or this is a redirected URL. Look for text 'ob_start' in the files of your plugins directory.", 2 );
			wp_cache_add_to_buffer( $buffer, 'Page not cached by WP Super Cache. Blank Page. Check output buffer usage by plugins.' );
		}
	}

	if ( isset( $wp_super_cache_query['is_404'] ) && false == apply_filters( 'wpsupercache_404', false ) ) {
		$new_cache = false;
		if ( isset( $GLOBALS['wp_super_cache_debug'] ) && $GLOBALS['wp_super_cache_debug'] ) {
			wp_cache_debug( '404 file not found not cached', 2 );
			wp_cache_add_to_buffer( $buffer, 'Page not cached by WP Super Cache. 404.' );
		}
	}

	if ( ! preg_match( apply_filters( 'wp_cache_eof_tags', '/(<\/html>|<\/rss>|<\/feed>|<\/urlset|<\?xml)/i' ), $buffer ) ) {
		$new_cache = false;
		if ( isset( $GLOBALS['wp_super_cache_debug'] ) && $GLOBALS['wp_super_cache_debug'] ) {
			wp_cache_debug( 'No closing html tag. Not caching.', 2 );
			wp_cache_add_to_buffer( $buffer, 'Page not cached by WP Super Cache. No closing HTML tag. Check your theme.' );
		}
	}

	if ( ! $new_cache ) {
		return wp_cache_maybe_dynamic( $buffer );
	}

	$duration = wp_cache_microtime_diff( $wp_start_time, microtime() );
	$duration = sprintf( '%0.3f', $duration );
	wp_cache_add_to_buffer( $buffer, "Dynamic page generated in $duration seconds." );

	if ( ! wp_cache_writers_entry() ) {
		wp_cache_add_to_buffer( $buffer, 'Page not cached by WP Super Cache. Could not get mutex lock.' );
		wp_cache_debug( 'Could not get mutex lock. Not caching.', 1 );
		return wp_cache_maybe_dynamic( $buffer );
	}

	if ( $wp_cache_not_logged_in && isset( $wp_super_cache_query['is_feed'] ) ) {
		wp_cache_debug( 'Feed detected. Writing wpcache cache files.', 5 );
		$wp_cache_not_logged_in = false;
	}

	$home_url = parse_url( trailingslashit( get_bloginfo( 'url' ) ) );

	$dir                = get_current_url_supercache_dir();
	$supercachedir      = $cache_path . 'supercache/' . preg_replace( '/:.*$/', '', $home_url['host'] );
	$supercache_blocker = wpsc_supercache_blocker();
	if ( wpsc_is_get_query() || isset( $wp_super_cache_query['is_feed'] ) || ( $super_cache_enabled == true && is_dir( substr( $supercachedir, 0, -1 ) . '.disabled' ) ) ) {
		wp_cache_debug( 'Supercache disabled: GET or feed detected or disabled by config.', 2 );
		$super_cache_enabled = false;
	} elseif ( '' !== $supercache_blocker ) {
		wp_cache_debug( "Supercache disabled: $supercache_blocker.", 2 );
		$super_cache_enabled = false;
	}

	$tmp_wpcache_filename = $cache_path . uniqid( (string) wp_rand(), true ) . '.tmp';

	if ( defined( 'WPSC_SUPERCACHE_ONLY' ) ) {
		$supercacheonly = true;
		wp_cache_debug( 'wp_cache_get_ob: WPSC_SUPERCACHE_ONLY defined. Only creating supercache files.' );
	} else {
		$supercacheonly = false;
	}

	if ( $super_cache_enabled ) {
		if ( wp_cache_get_cookies_values() == '' && ! wpsc_is_get_query() ) {
			wp_cache_debug( 'Anonymous user detected. Only creating Supercache file.', 3 );
			$supercacheonly = true;
		}
	}

	$cache_error = '';
	if ( wpsc_is_caching_user_disabled() ) {
		$super_cache_enabled = false;
		$cache_enabled       = false;
		$cache_error         = 'Not caching requests by known users. (See Advanced Settings page)';
		wp_cache_debug( 'Not caching for known user.', 5 );
	}

	if ( ! $cache_enabled ) {
		wp_cache_debug( 'Cache is not enabled. Sending buffer to browser.', 5 );
		wp_cache_writers_exit();
		wp_cache_add_to_buffer( $buffer, "Page not cached by WP Super Cache. Check your settings page. $cache_error" );
		if ( $wp_cache_mfunc_enabled == 1 ) {
			global $wp_super_cache_late_init;
			if ( ! isset( $wp_super_cache_late_init ) || $wp_super_cache_late_init === 0 ) {
				wp_cache_add_to_buffer( $buffer, 'Super Cache dynamic page detected but $wp_super_cache_late_init not set. See the readme.txt for further details.' );
			}
		}

		return wp_cache_maybe_dynamic( $buffer );
	}

	if ( @is_dir( $dir ) == false ) {
		@wp_mkdir_p( $dir );
	}
	$dir = wpsc_get_realpath( $dir );

	if ( ! $dir ) {
		wp_cache_debug( 'wp_cache_get_ob: not caching as directory does not exist.' );
		return $buffer;
	}

	$dir = trailingslashit( $dir );

	if ( ! wpsc_is_in_cache_directory( $dir ) ) {
		wp_cache_debug( "wp_cache_get_ob: not caching as directory is not in cache_path: $dir" );
		return $buffer;
	}

	$fr = $fr2 = $gz = false;
	// Open wp-cache cache file
	if ( ! $supercacheonly ) {
		$fr = @fopen( $tmp_wpcache_filename, 'w' );
		if ( ! $fr ) {
			wp_cache_debug( 'Error. Supercache could not write to ' . str_replace( ABSPATH, '', $cache_path ) . $cache_filename, 1 );
			wp_cache_add_to_buffer( $buffer, "File not cached! Super Cache Couldn't write to: " . str_replace( ABSPATH, '', $cache_path ) . $cache_filename );
			wp_cache_writers_exit();
			return wp_cache_maybe_dynamic( $buffer );
		}
	} else {
		$user_info = wp_cache_get_cookies_values();
		$do_cache  = apply_filters( 'do_createsupercache', $user_info );
		if (
			$super_cache_enabled &&
			(
				$user_info == '' ||
				$do_cache === true
			)
		) {
			$cache_fname        = $dir . supercache_filename();
			$tmp_cache_filename = $dir . uniqid( (string) wp_rand(), true ) . '.tmp';
			$fr2                = @fopen( $tmp_cache_filename, 'w' );
			if ( ! $fr2 ) {
				wp_cache_debug( 'Error. Supercache could not write to ' . str_replace( ABSPATH, '', $tmp_cache_filename ), 1 );
				wp_cache_add_to_buffer( $buffer, "File not cached! Super Cache Couldn't write to: " . str_replace( ABSPATH, '', $tmp_cache_filename ) );
				if ( $fr ) {
					fclose( $fr ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				}
				@unlink( $tmp_wpcache_filename );
				wp_cache_writers_exit();
				return wp_cache_maybe_dynamic( $buffer );
			} elseif (
				$cache_compression &&
				$wp_cache_mfunc_enabled === 0
			) { // don't want to store compressed files if using dynamic content
				$gz = @fopen( $tmp_cache_filename . '.gz', 'w' );
				if ( ! $gz ) {
					wp_cache_debug( 'Error. Supercache could not write to ' . str_replace( ABSPATH, '', $tmp_cache_filename ) . '.gz', 1 );
					wp_cache_add_to_buffer( $buffer, "File not cached! Super Cache Couldn't write to: " . str_replace( ABSPATH, '', $tmp_cache_filename ) . '.gz' );
					if ( $fr ) {
						fclose( $fr ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					}
					@unlink( $tmp_wpcache_filename );
					@fclose( $fr2 );
					@unlink( $tmp_cache_filename );
					wp_cache_writers_exit();
					return wp_cache_maybe_dynamic( $buffer );
				}
			}
		}
	}

	$added_cache = 0;
	$buffer      = wpsc_apply_buffer_filter( 'wpsupercache_buffer', $buffer );
	wp_cache_append_tag( $buffer );

	/*
	 * Dynamic content enabled: write the buffer to a file and then process any templates found using
	 * the wpsc_cachedata filter. Buffer is then returned to the visitor.
	 */
	if ( $wp_cache_mfunc_enabled == 1 ) {
		if ( preg_match( '/<!--mclude|<!--mfunc|<!--dynamic-cached-content-->/', $buffer ) ) { // Dynamic content
			wp_cache_debug( 'mfunc/mclude/dynamic-cached-content tags have been retired. Please update your theme. See docs for updates.' );
			wp_cache_add_to_buffer( $buffer, 'Warning! Obsolete mfunc/mclude/dynamic-cached-content tags found. Please update your theme. See http://ocaoimh.ie/y/5b for more information.' );
		}

		global $wp_super_cache_late_init;
		if ( ! isset( $wp_super_cache_late_init ) || $wp_super_cache_late_init === 0 ) {
			wp_cache_add_to_buffer( $buffer, 'Super Cache dynamic page detected but late init not set. See the readme.txt for further details.' );
		}

		if ( $fr ) { // wpcache caching
			wp_cache_debug( 'Writing dynamic buffer to wpcache file.' );
			wp_cache_add_to_buffer( $buffer, 'Dynamic WPCache Super Cache' );
			fwrite( $fr, '<?php die(); ?>' . $buffer );
		} elseif ( $fr2 ) { // supercache active
			wp_cache_debug( 'Writing dynamic buffer to supercache file.' );
			wp_cache_add_to_buffer( $buffer, 'Dynamic Super Cache' );
			fwrite( $fr2, $buffer );
		}
		$wp_cache_meta['dynamic'] = true;
		if ( $wp_cache_mfunc_enabled == 1 && do_cacheaction( 'wpsc_cachedata_safety', 0 ) === 1 ) {
			$buffer = do_cacheaction( 'wpsc_cachedata', $buffer ); // dynamic content for display
		}

		if ( $cache_compression && $wp_cache_gzip_encoding ) {
			wp_cache_debug( 'Gzipping dynamic buffer for display.', 5 );
			wp_cache_add_to_buffer( $buffer, 'Compression = gzip' );
			$gzdata = gzencode( $buffer, 6, FORCE_GZIP );
			$gzsize = ( function_exists( 'mb_strlen' ) && function_exists( 'is_utf8_charset' ) ) ? mb_strlen( $gzdata, '8bit' ) : strlen( $gzdata );
		}
	} else {
		if ( defined( 'WPSC_VARY_HEADER' ) ) {
			if ( WPSC_VARY_HEADER != '' ) {
				$vary_header = WPSC_VARY_HEADER;
			} else {
				$vary_header = '';
			}
		} else {
			$vary_header = 'Accept-Encoding, Cookie';
		}
		if ( $vary_header ) {
			$wp_cache_meta['headers']['Vary'] = 'Vary: ' . $vary_header;
		}
		if ( $gz || $wp_cache_gzip_encoding ) {
			wp_cache_debug( 'Gzipping buffer.', 5 );
			wp_cache_add_to_buffer( $buffer, 'Compression = gzip' );
			$gzdata = gzencode( $buffer, 6, FORCE_GZIP );
			$gzsize = ( function_exists( 'mb_strlen' ) && function_exists( 'is_utf8_charset' ) ) ? mb_strlen( $gzdata, '8bit' ) : strlen( $gzdata );

			$wp_cache_meta['headers']['Content-Encoding'] = 'Content-Encoding: ' . $wp_cache_gzip_encoding;
			// Return uncompressed data & store compressed for later use
			if ( $fr ) {
				wp_cache_debug( 'Writing gzipped buffer to wp-cache cache file.', 5 );
				fwrite( $fr, '<?php die(); ?>' . $gzdata );
			}
		} elseif ( $fr ) { // no compression
			wp_cache_debug( 'Writing non-gzipped buffer to wp-cache cache file.' );
			fwrite( $fr, '<?php die(); ?>' . $buffer );
		}
		if ( $fr2 ) {
			wp_cache_debug( 'Writing non-gzipped buffer to supercache file.' );
			wp_cache_add_to_buffer( $buffer, 'super cache' );
			fwrite( $fr2, $buffer );
		}
		if ( isset( $gzdata ) && $gz ) {
			wp_cache_debug( 'Writing gzipped buffer to supercache file.' );
			fwrite( $gz, $gzdata );
		}
	}

	if ( $fr ) {
		$supercacheonly = false;
		fclose( $fr );
		if ( filesize( $tmp_wpcache_filename ) == 0 ) {
			wp_cache_debug( "Warning! The file $tmp_wpcache_filename was empty. Did not rename to {$dir}{$cache_filename}", 5 );
			@unlink( $tmp_wpcache_filename );
		} else {
			if ( ! @rename( $tmp_wpcache_filename, $dir . $cache_filename ) ) {
				if ( false == is_dir( $dir ) ) {
					@wp_mkdir_p( $dir );
				}
				@unlink( $dir . $cache_filename );
				@rename( $tmp_wpcache_filename, $dir . $cache_filename );
			}
			if ( file_exists( $dir . $cache_filename ) ) {
				wp_cache_debug( "Renamed temp wp-cache file to {$dir}{$cache_filename}", 5 );
			} else {
				wp_cache_debug( "FAILED to rename temp wp-cache file to {$dir}{$cache_filename}", 5 );
			}
			$added_cache = 1;
		}
	}

	if ( $fr2 ) {
		fclose( $fr2 );
		if ( $wp_cache_front_page_checks && $cache_fname == $supercachedir . $home_url['path'] . supercache_filename() && ! ( $wp_cache_is_home ) ) {
			wp_cache_writers_exit();
			wp_cache_debug( 'Warning! Not writing another page to front page cache.', 1 );
			return $buffer;
		} elseif ( @filesize( $tmp_cache_filename ) == 0 ) {
			wp_cache_debug( "Warning! The file $tmp_cache_filename was empty. Did not rename to {$cache_fname}", 5 );
			@unlink( $tmp_cache_filename );
		} else {
			if ( ! @rename( $tmp_cache_filename, $cache_fname ) ) {
				@unlink( $cache_fname );
				@rename( $tmp_cache_filename, $cache_fname );
			}
			wp_cache_debug( "Renamed temp supercache file to $cache_fname", 5 );
			$added_cache = 1;
		}
	}
	if ( $gz ) {
		fclose( $gz );
		if ( @filesize( $tmp_cache_filename . '.gz' ) == 0 ) {
			wp_cache_debug( "Warning! The file {$tmp_cache_filename}.gz was empty. Did not rename to {$cache_fname}.gz", 5 );
			@unlink( $tmp_cache_filename . '.gz' );
		} else {
			if ( ! @rename( $tmp_cache_filename . '.gz', $cache_fname . '.gz' ) ) {
				@unlink( $cache_fname . '.gz' );
				@rename( $tmp_cache_filename . '.gz', $cache_fname . '.gz' );
			}
			wp_cache_debug( "Renamed temp supercache gz file to {$cache_fname}.gz", 5 );
			$added_cache = 1;
		}
	}

	if ( $added_cache && isset( $wp_supercache_cache_list ) && $wp_supercache_cache_list ) {
		update_option( 'wpsupercache_count', (int) get_option( 'wpsupercache_count' ) + 1 );
		$last_urls = (array) get_option( 'supercache_last_cached' );
		if ( count( $last_urls ) >= 10 ) {
			$last_urls = array_slice( $last_urls, 1, 9 );
		}
		$last_urls[] = array(
			'url'  => preg_replace( '/[ <>\'\"\r\n\t\(\)]/', '', $_SERVER['REQUEST_URI'] ),
			'date' => date( 'Y-m-d H:i:s' ),
		);
		update_option( 'supercache_last_cached', $last_urls );
	}
	wp_cache_writers_exit();
	if ( ! headers_sent() && $wp_cache_gzip_encoding && $gzdata ) {
		wp_cache_debug( 'Writing gzip content headers. Sending buffer to browser', 5 );
		header( 'Content-Encoding: ' . $wp_cache_gzip_encoding );
		if ( defined( 'WPSC_VARY_HEADER' ) ) {
			if ( WPSC_VARY_HEADER != '' ) {
				$vary_header = WPSC_VARY_HEADER;
			} else {
				$vary_header = '';
			}
		} else {
			$vary_header = 'Accept-Encoding, Cookie';
		}
		if ( $vary_header ) {
			header( 'Vary: ' . $vary_header );
		}
		header( 'Content-Length: ' . $gzsize );
		return $gzdata;
	} else {
		wp_cache_debug( 'Sending buffer to browser', 5 );
		return $buffer;
	}
}

function wp_cache_phase2_clean_cache( $file_prefix ) {
	global $wpdb, $blog_cache_dir;

	if ( ! wp_cache_writers_entry() ) {
		return false;
	}
	wp_cache_debug( "wp_cache_phase2_clean_cache: Cleaning cache in $blog_cache_dir" );
	if ( $handle = @opendir( $blog_cache_dir ) ) {
		while ( false !== ( $file = @readdir( $handle ) ) ) {
			if ( str_contains( $file, $file_prefix ) ) {
				if ( strpos( $file, '.html' ) ) {
					// delete old wpcache files immediately
					wp_cache_debug( "wp_cache_phase2_clean_cache: Deleting obsolete wpcache cache+meta files: $file" );
					@unlink( $blog_cache_dir . $file );
					@unlink( $blog_cache_dir . 'meta/' . str_replace( '.html', '.meta', $file ) );
				} else {
					$meta = json_decode( wp_cache_get_legacy_cache( $blog_cache_dir . 'meta/' . $file ), true );
					if ( $meta['blog_id'] == $wpdb->blogid ) {
						@unlink( $blog_cache_dir . $file );
						@unlink( $blog_cache_dir . 'meta/' . $file );
					}
				}
			}
		}
		closedir( $handle );
		do_action( 'wp_cache_cleared' );
	}
	wp_cache_writers_exit();
}

function prune_super_cache( $directory, $force = false, $rename = false ) {
	if ( $force && ! $rename && ! empty( $GLOBALS['wp_super_cache_debug'] ) && wpsc_is_whole_cache( $directory ) ) {
		wpsc_log_full_clear();
	}
	return wpsc_prune_files( $directory, $force, $rename );
}

/**
 * Whether a directory holds all the cached pages of this site, or of every site.
 *
 * @since $$next-version$$
 *
 * @param string $directory Directory to check.
 * @return bool
 */
function wpsc_is_whole_cache( $directory ) {
	global $cache_path;

	$directory = realpath( $directory );
	return $directory && in_array(
		$directory,
		array( realpath( $cache_path ), realpath( $cache_path . 'supercache' ), realpath( get_supercache_dir() ) ),
		true
	);
}

/**
 * Log which hook was running, and which functions were called, when the whole
 * cache was cleared.
 *
 * A function that clears the cache calls this once, then wpsc_prune_files()
 * rather than prune_super_cache(), which would log the clear again. See #1115.
 *
 * Only names are logged, never arguments or file paths, because people post
 * these logs in public.
 *
 * @since $$next-version$$
 */
function wpsc_log_full_clear() {
	global $wp_super_cache_debug, $wp_current_filter;

	if ( empty( $wp_super_cache_debug ) ) {
		return;
	}

	$plumbing  = array( 'include', 'include_once', 'require', 'require_once', 'call_user_func', 'call_user_func_array', 'do_action', 'do_action_ref_array', 'apply_filters', 'apply_filters_ref_array' );
	$functions = array();
	$in_hook   = null;

	// Not debug_backtrace(): a host can disable it, and calling it then is a fatal error.
	foreach ( array_slice( ( new Exception() )->getTrace(), 1 ) as $call ) {
		$class = isset( $call['class'] ) ? $call['class'] : '';
		if ( 'WP_Hook' === $class ) {
			// The calls run from the innermost out, so the last of these is the outermost hook.
			$in_hook = count( $functions );
			continue;
		}
		if ( '' === $class && in_array( $call['function'], $plumbing, true ) ) {
			continue;
		}

		// The names of anonymous classes, and of closures from PHP 8.4, include the file they're in.
		$class       = preg_replace( '/\0.*$/s', '', $class );
		$function    = preg_replace( '/\{closure:.*\}$/s', '{closure}', $call['function'] );
		$functions[] = '' === $class ? $function : $class . '::' . $function;
	}

	// What WordPress did before it ran the hook doesn't say who asked for the clear.
	$functions = array_reverse( array_slice( $functions, 0, $in_hook ) );
	$during    = empty( $wp_current_filter ) ? '' : ' during ' . implode( ' > ', $wp_current_filter );

	wp_cache_debug( "Cache cleared{$during} by: " . implode( ' > ', $functions ) );
}

/**
 * Does the work of prune_super_cache(), calling itself for each directory.
 *
 * @since $$next-version$$
 *
 * @param string        $directory             File or directory to prune.
 * @param bool          $force                 Delete files that haven't expired too.
 * @param bool          $rename                Keep files to serve while they're rebuilt, instead of deleting them.
 * @param string[]|null $protected_directories Files and directories to keep. Null for wpsc_get_protected_directories().
 * @return int|false Number of files deleted so far in this request, or false if there's nothing to prune.
 */
function wpsc_prune_files( $directory, $force = false, $rename = false, $protected_directories = null ) {

	// Don't prune a NULL/empty directory.
	if ( null === $directory || '' === $directory ) {
		wp_cache_debug( 'prune_super_cache: directory is blank' );
		return false;
	}

	global $cache_max_time, $cache_path, $blog_cache_dir;
	static $log = 0;

	$dir       = $directory;
	$directory = wpsc_get_realpath( $directory );
	if ( $directory == '' ) {
		wp_cache_debug( "prune_super_cache: exiting as file/directory does not exist : $dir" );
		return false;
	}
	if ( ! wpsc_is_in_cache_directory( $directory ) ) {
		wp_cache_debug( "prune_super_cache: exiting as directory is not in cache path: *$directory* (was $dir before realpath)" );
		return false;
	}

	if ( false == @file_exists( $directory ) ) {
		wp_cache_debug( "prune_super_cache: exiting as file/dir does not exist: $directory" );
		return $log;
	}
	if ( ! isset( $cache_max_time ) ) {
		$cache_max_time = 3600;
	}

	$now = time();

	if ( null === $protected_directories ) {
		$protected_directories = wpsc_get_protected_directories();
	}

	if ( is_dir( $directory ) ) {
		if ( $dh = @opendir( $directory ) ) {
			$directory = trailingslashit( $directory );
			while ( ( $entry = @readdir( $dh ) ) !== false ) {
				if ( $entry == '.' || $entry == '..' ) {
					continue;
				}
				$entry = $directory . $entry;
				wpsc_prune_files( $entry, $force, $rename, $protected_directories );
				// If entry is a directory, AND it's not a protected one, AND we're either forcing the delete, OR the file is out of date,
				if ( is_dir( $entry ) && ! in_array( $entry, $protected_directories ) && ( $force || @filemtime( $entry ) + $cache_max_time <= $now ) ) {
					$donotdelete = false;
					// if the directory isn't empty can't delete it
					if ( $handle = @opendir( $entry ) ) {
						while ( ! $donotdelete && ( $file = @readdir( $handle ) ) !== false ) {
							if ( $file == '.' || $file == '..' ) {
								continue;
							}
							$donotdelete = true;
							wp_cache_debug( "gc: could not delete $entry as it's not empty: $file", 2 );
						}
						closedir( $handle );
					}
					if ( $donotdelete ) {
						continue;
					}
					if ( ! $rename ) {
						@rmdir( $entry );
						++$log;
						if ( $force ) {
							wp_cache_debug( "gc: deleted $entry, forced delete", 2 );
						} else {
							wp_cache_debug( "gc: deleted $entry, older than $cache_max_time seconds", 2 );
						}
					}
				} elseif ( in_array( $entry, $protected_directories ) ) {
					wp_cache_debug( "gc: could not delete $entry as it's protected.", 2 );
				}
			}
			closedir( $dh );
		}
	} elseif ( is_file( $directory ) && ( $force || @filemtime( $directory ) + $cache_max_time <= $now ) ) {
		$oktodelete = true;
		if ( in_array( $directory, $protected_directories ) ) {
			wp_cache_debug( "gc: could not delete $directory as it's protected.", 2 );
			$oktodelete = false;
		}
		if ( $oktodelete && ! $rename ) {
			wp_cache_debug( "prune_super_cache: deleted $directory", 5 );
			@unlink( $directory );
			++$log;
		} elseif ( $oktodelete && $rename ) {
			wp_cache_debug( "prune_super_cache: wp_cache_rebuild_or_delete( $directory )", 5 );
			wp_cache_rebuild_or_delete( $directory );
			++$log;
		} else {
			wp_cache_debug( "prune_super_cache: did not delete file: $directory" );
		}
	} else {
			wp_cache_debug( "prune_super_cache: did not delete file as it wasn't a directory or file and not forced to delete new file: $directory" );
	}
	return $log;
}

function wp_cache_rebuild_or_delete( $file ) {
	global $cache_rebuild_files, $cache_path, $file_prefix;

	if ( strpos( $file, '?' ) !== false ) {
		$file = substr( $file, 0, strpos( $file, '?' ) );
	}

	$file = wpsc_get_realpath( $file );

	if ( ! $file ) {
		wp_cache_debug( "wp_cache_rebuild_or_delete: file doesn't exist" );
		return false;
	}

	if ( ! wpsc_is_in_cache_directory( $file ) ) {
		wp_cache_debug( "rebuild_or_gc quitting because file is not in cache_path: $file" );
		return false;
	}

	$protected = wpsc_get_protected_directories();
	foreach ( $protected as $id => $directory ) {
		$protected[ $id ] = wpsc_get_realpath( $directory );
	}

	if ( in_array( $file, $protected ) ) {
		wp_cache_debug( "rebuild_or_gc: file is protected: $file" );
		return false;
	}

	if ( substr( basename( $file ), 0, mb_strlen( $file_prefix ) ) == $file_prefix ) {
		@unlink( $file );
		wp_cache_debug( "rebuild_or_gc: deleted non-anonymous file: $file" );
		return false;
	}

	if ( substr( basename( $file ), 0, 5 + mb_strlen( $file_prefix ) ) == 'meta-' . $file_prefix ) {
		@unlink( $file );
		wp_cache_debug( "rebuild_or_gc: deleted meta file: $file" );
		return false;
	}

	if ( false == @file_exists( $file ) ) {
		wp_cache_debug( "rebuild_or_gc: file has disappeared: $file" );
		return false;
	}
	if ( $cache_rebuild_files && substr( $file, -14 ) != '.needs-rebuild' ) {
		if ( @rename( $file, $file . '.needs-rebuild' ) ) {
			@touch( $file . '.needs-rebuild' );
			wp_cache_debug( "rebuild_or_gc: rename file to {$file}.needs-rebuild", 2 );
		} else {
			@unlink( $file );
			wp_cache_debug( "rebuild_or_gc: rename failed. deleted $file", 2 );
		}
	} else {
		$mtime = @filemtime( $file );
		if ( $mtime && ( time() - $mtime ) > 10 ) {
			@unlink( $file );
			wp_cache_debug( "rebuild_or_gc: rebuild file found. deleted because it was too old: $file", 2 );
		}
	}
}

function wp_cache_phase2_clean_expired( $file_prefix, $force = false ) {
	global $cache_path, $cache_max_time, $blog_cache_dir, $wp_cache_preload_on, $wp_cache_debug_log;

	if ( $cache_max_time == 0 ) {
		wp_cache_debug( 'wp_cache_phase2_clean_expired: disabled because GC disabled.', 2 );
		return false;
	}

	clearstatcache();
	if ( ! wp_cache_writers_entry() ) {
		return false;
	}

	// make sure we have a debug log viewer
	if ( empty( $wp_cache_debug_log ) ) {
		wpsc_create_debug_log();
	} else {
		touch( $cache_path . 'view_' . $wp_cache_debug_log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
	}

	$now = time();
	wp_cache_debug( "Cleaning expired cache files in $blog_cache_dir", 2 );
	$deleted         = 0;
	$debug_log_files = wpsc_get_active_debug_log_files();
	if ( ( $handle = @opendir( $blog_cache_dir ) ) ) {
		while ( false !== ( $file = readdir( $handle ) ) ) {
			if ( preg_match( "/^$file_prefix/", $file ) &&
				( @filemtime( $blog_cache_dir . $file ) + $cache_max_time ) <= $now ) {
				@unlink( $blog_cache_dir . $file );
				@unlink( $blog_cache_dir . 'meta/' . str_replace( '.html', '.meta', $file ) );
				wp_cache_debug( "wp_cache_phase2_clean_expired: Deleting obsolete wpcache cache+meta files: $file" );
				continue;
			}
			if ( $file != '.' && $file != '..' ) {
				if ( is_dir( $blog_cache_dir . $file ) == false && ( @filemtime( $blog_cache_dir . $file ) + $cache_max_time ) <= $now ) {
					if ( substr( $file, -9 ) !== '.htaccess' && $file !== 'index.html' && ! in_array( realpath( $blog_cache_dir . $file ), $debug_log_files, true ) ) {
						@unlink( $blog_cache_dir . $file );
						wp_cache_debug( "Deleting $blog_cache_dir{$file}, older than $cache_max_time seconds", 5 );
					}
				}
			}
		}
		closedir( $handle );
		if ( false == $wp_cache_preload_on || true == $force ) {
			wp_cache_debug( "Doing GC on supercache dir: {$cache_path}supercache", 2 );
			$deleted = prune_super_cache( $cache_path . 'supercache', false, false );
		}
	}

	wp_cache_writers_exit();
	return $deleted;
}

function wp_cache_shutdown_callback() {
	global $cache_max_time, $meta_file, $new_cache, $wp_cache_meta, $known_headers, $blog_id, $wp_cache_gzip_encoding, $supercacheonly, $blog_cache_dir;
	global $wp_cache_request_uri, $wp_cache_key, $cache_enabled, $wp_cache_blog_charset, $wp_cache_not_logged_in;
	global $WPSC_HTTP_HOST, $wp_super_cache_query;

	if ( ! function_exists( 'wpsc_init' ) ) {
		/*
		 * If a server has multiple networks the plugin may not have been activated
		 * on all of them. Give feeds on those blogs a short TTL.
		 * ref: https://wordpress.org/support/topic/fatal-error-while-updating-post-or-publishing-new-one/
		 */
		$wpsc_feed_ttl = 1;
		wp_cache_debug( 'wp_cache_shutdown_callback: Plugin not loaded. Setting feed ttl to 60 seconds.' );
	}

	if ( false == $new_cache ) {
		wp_cache_debug( 'wp_cache_shutdown_callback: No cache file created. Returning.' );
		return false;
	}

	$wp_cache_meta['uri']     = $WPSC_HTTP_HOST . preg_replace( '/[ <>\'\"\r\n\t\(\)]/', '', $wp_cache_request_uri ); // To avoid XSS attacks
	$wp_cache_meta['blog_id'] = $blog_id;
	$wp_cache_meta['post']    = wp_cache_post_id();
	$wp_cache_meta['key']     = $wp_cache_key;
	$wp_cache_meta            = apply_filters( 'wp_cache_meta', $wp_cache_meta );

	$response = wp_cache_get_response_headers();
	foreach ( $response as $key => $value ) {
		$wp_cache_meta['headers'][ $key ] = "$key: $value";
	}

	wp_cache_debug( 'wp_cache_shutdown_callback: collecting meta data.', 2 );

	if ( ! isset( $response['Last-Modified'] ) ) {
		$value = gmdate( 'D, d M Y H:i:s' ) . ' GMT';
		// Don't send this the first time
		/* @header('Last-Modified: ' . $value); */
		$wp_cache_meta['headers']['Last-Modified'] = "Last-Modified: $value";
	}
	$is_feed = false;
	if ( ! isset( $response['Content-Type'] ) && ! isset( $response['Content-type'] ) ) {
		// On some systems, headers set by PHP can't be fetched from
		// the output buffer. This is a last ditch effort to set the
		// correct Content-Type header for feeds, if we didn't see
		// it in the response headers already. -- dougal
		if ( isset( $wp_super_cache_query['is_feed'] ) ) {
			if ( isset( $wp_super_cache_query['is_sitemap'] ) ) {
				$type  = 'sitemap';
				$value = 'text/xml';
			} else {
				$type = get_query_var( 'feed' );
				$type = str_replace( '/', '', $type );
				switch ( $type ) {
					case 'atom':
						$value = 'application/atom+xml';
						break;
					case 'rdf':
						$value = 'application/rdf+xml';
						break;
					case 'rss':
					case 'rss2':
					default:
						$value = 'application/rss+xml';
				}
			}

			if ( isset( $wpsc_feed_ttl ) && $wpsc_feed_ttl == 1 ) {
				$wp_cache_meta['ttl'] = 60;
			}
			$is_feed = true;

			wp_cache_debug( "wp_cache_shutdown_callback: feed is type: $type - $value" );
		} elseif ( isset( $wp_super_cache_query['is_rest'] ) ) { // json
			$value = 'application/json';
		} else { // not a feed
			$value = get_option( 'html_type' );
			if ( $value == '' ) {
				$value = 'text/html';
			}
		}
		$value .= '; charset="' . $wp_cache_blog_charset . '"';

		wp_cache_debug( "Sending 'Content-Type: $value' header.", 2 );
		@header( "Content-Type: $value" );
		$wp_cache_meta['headers']['Content-Type'] = "Content-Type: $value";
	}

	if ( $cache_enabled && ! $supercacheonly ) {
		if ( ! isset( $wp_cache_meta['dynamic'] ) && $wp_cache_gzip_encoding && ! in_array( 'Content-Encoding: ' . $wp_cache_gzip_encoding, $wp_cache_meta['headers'] ) ) {
			wp_cache_debug( 'Sending gzip headers.', 2 );
			$wp_cache_meta['headers']['Content-Encoding'] = 'Content-Encoding: ' . $wp_cache_gzip_encoding;
			if ( defined( 'WPSC_VARY_HEADER' ) ) {
				if ( WPSC_VARY_HEADER != '' ) {
					$vary_header = WPSC_VARY_HEADER;
				} else {
					$vary_header = '';
				}
			} else {
				$vary_header = 'Accept-Encoding, Cookie';
			}
			if ( $vary_header ) {
				$wp_cache_meta['headers']['Vary'] = 'Vary: ' . $vary_header;
			}
		}

		$serial = '<?php die(); ?>' . wp_json_encode( $wp_cache_meta, JSON_UNESCAPED_SLASHES );
		$dir    = get_current_url_supercache_dir();
		if ( @is_dir( $dir ) == false ) {
			@wp_mkdir_p( $dir );
		}

		if ( wp_cache_writers_entry() ) {
			wp_cache_debug( "Writing meta file: {$dir}meta-{$meta_file}", 2 );

			$tmp_meta_filename   = $dir . uniqid( (string) wp_rand(), true ) . '.tmp';
			$final_meta_filename = $dir . 'meta-' . $meta_file;
			$fr                  = @fopen( $tmp_meta_filename, 'w' );
			if ( $fr ) {
				fwrite( $fr, $serial );
				fclose( $fr );
				@chmod( $tmp_meta_filename, 0666 & ~umask() );
				if ( ! @rename( $tmp_meta_filename, $final_meta_filename ) ) {
					@unlink( $dir . $final_meta_filename );
					@rename( $tmp_meta_filename, $final_meta_filename );
				}
			} else {
				wp_cache_debug( "Problem writing meta file: {$final_meta_filename}" );
			}
			wp_cache_writers_exit();

			// record locations of archive feeds to be updated when the site is updated.
			// Only record a maximum of 50 feeds to avoid bloating database.
			if ( ( isset( $wp_super_cache_query['is_feed'] ) || $is_feed ) && ! isset( $wp_super_cache_query['is_single'] ) ) {
				$wpsc_feed_list = (array) get_option( 'wpsc_feed_list' );
				if ( count( $wpsc_feed_list ) <= 50 ) {
					$wpsc_feed_list[] = $dir . $meta_file;
					update_option( 'wpsc_feed_list', $wpsc_feed_list );
				}
			}
		}
	} else {
		wp_cache_debug( "Did not write meta file: meta-{$meta_file}\nsupercacheonly: $supercacheonly\nwp_cache_not_logged_in: $wp_cache_not_logged_in\nnew_cache:$new_cache" );
	}
	global $time_to_gc_cache;
	if ( isset( $time_to_gc_cache ) && $time_to_gc_cache == 1 ) {
		wp_cache_debug( 'Executing wp_cache_gc action.', 3 );
		do_action( 'wp_cache_gc' );
	}
}

function wp_cache_no_postid( $id ) {
	return wp_cache_post_change( wp_cache_post_id() );
}

function wp_cache_get_postid_from_comment( $comment_id, $status = 'NA' ) {
	global $super_cache_enabled, $wp_cache_request_uri;

	if ( defined( 'DONOTDELETECACHE' ) ) {
		return;
	}

	// Check is it "Empty Spam" or "Empty Trash"
	if ( isset( $GLOBALS['pagenow'] ) && $GLOBALS['pagenow'] === 'edit-comments.php' &&
		( isset( $_REQUEST['delete_all'] ) || isset( $_REQUEST['delete_all2'] ) )
	) {
		wp_cache_debug( "Delete all SPAM or Trash comments. Don't delete any cache files.", 4 );
		define( 'DONOTDELETECACHE', 1 );
		return;
	}

	$comment = get_comment( $comment_id, ARRAY_A );
	if ( ! $comment ) {
		wp_cache_debug( 'Comment not found; skipping cache update.' );
		return;
	}
	if ( $status != 'NA' ) {
		$comment['old_comment_approved'] = $comment['comment_approved'];
		$comment['comment_approved']     = $status;
	}

	if ( ( $status == 'trash' || $status == 'spam' ) && $comment['old_comment_approved'] != 1 ) {
		// don't modify cache if moderated comments are trashed or spammed
		wp_cache_debug( "Moderated comment deleted or spammed. Don't delete any cache files.", 4 );
		define( 'DONOTDELETECACHE', 1 );
		return wp_cache_post_id();
	}
	$postid = isset( $comment['comment_post_ID'] ) ? (int) $comment['comment_post_ID'] : 0;
	// Do nothing if comment is not moderated
	// http://ocaoimh.ie/2006/12/05/caching-wordpress-with-wp-cache-in-a-spam-filled-world
	if ( ! preg_match( '/wp-admin\//', $wp_cache_request_uri ) ) {
		if ( $comment['comment_approved'] == 'delete' && ( isset( $comment['old_comment_approved'] ) && $comment['old_comment_approved'] == 0 ) ) { // do nothing if moderated comments are deleted
			wp_cache_debug( "Moderated comment deleted. Don't delete any cache files.", 4 );
			define( 'DONOTDELETECACHE', 1 );
			return $postid;
		} elseif ( $comment['comment_approved'] == 'spam' ) {
			wp_cache_debug( "Spam comment. Don't delete any cache files.", 4 );
			define( 'DONOTDELETECACHE', 1 );
			return $postid;
		} elseif ( $comment['comment_approved'] == '0' ) {
			if ( $comment['comment_type'] == '' ) {
				wp_cache_debug( "Moderated comment. Don't delete supercache file until comment approved.", 4 );
				$super_cache_enabled = 0; // don't remove the super cache static file until comment is approved
				define( 'DONOTDELETECACHE', 1 );
			} else {
				wp_cache_debug( 'Moderated ping or trackback. Not deleting cache files..', 4 );
				define( 'DONOTDELETECACHE', 1 );
				return $postid;
			}
		}
	}
	// We must check it up again due to WP bugs calling two different actions
	// for delete, for example both wp_set_comment_status and delete_comment
	// are called when deleting a comment
	if ( $postid > 0 ) {
		wp_cache_debug( "Post $postid changed. Update cache.", 4 );
		return wp_cache_post_change( $postid );
	} else {
		wp_cache_debug( 'Unknown post changed. Update cache.', 4 );
		return wp_cache_post_change( wp_cache_post_id() );
	}
}

/* Used by wp_update_nav_menu action to clear current blog's cache files when navigation menu is modified */
function wp_cache_clear_cache_on_menu() {
	global $wpdb;
	wp_cache_clear_cache( $wpdb->blogid );
}

/* Clear out the cache directory. */
function wp_cache_clear_cache( $blog_id = 0 ) {
	global $cache_path;

	// Normalize non-integer callers (e.g. 'all', false) to 0 so they take the
	// single-site path instead of reaching get_blog_option() via the blog branch.
	$blog_id = (int) $blog_id;

	wpsc_log_full_clear();

	if ( $blog_id == 0 ) {
		wp_cache_debug( 'Clearing all cached files in wp_cache_clear_cache()', 4 );
		wpsc_prune_files( $cache_path . 'supercache/', true );
		wpsc_prune_files( $cache_path, true );
	} else {
		wp_cache_debug( "Clearing all cached files for blog $blog_id in wp_cache_clear_cache()", 4 );
		wpsc_prune_files( get_supercache_dir( $blog_id ), true );
		wpsc_prune_files( $cache_path . 'blogs/', true );
	}

	do_action( 'wp_cache_cleared' );
}

function wpsc_delete_post_archives( $post ) {
	$post = @get_post( $post );
	if ( ! is_object( $post ) ) {
		return;
	}

	/**
	 * Fires before the URLs of a post's archive pages are built.
	 *
	 * They are built in the current language, so a multilingual plugin can
	 * switch to the post's language here and back on
	 * wpsc_post_archive_urls_built. WP-Cron publishes a scheduled post in the
	 * default language. See #1135.
	 *
	 * @since $$next-version$$
	 *
	 * @param int $post_id The post that changed.
	 */
	do_action( 'wpsc_build_post_archive_urls', $post->ID );
	try {
		$urls = wpsc_post_archive_urls( $post );
	} finally {
		/**
		 * Fires after the URLs of a post's archive pages are built, even if
		 * building them failed.
		 *
		 * @since $$next-version$$
		 *
		 * @param int $post_id The post that changed.
		 */
		do_action( 'wpsc_post_archive_urls_built', $post->ID );
	}

	foreach ( $urls as $url ) {
		wp_cache_debug( 'wpsc_delete_post_archives: deleting cache of archive: ' . $url );
		wpsc_delete_url_cache( $url );
	}
}

/**
 * Archive pages a post is listed on: its term, post type and author archives.
 *
 * @since $$next-version$$
 *
 * @param WP_Post $post The post.
 * @return string[] Absolute URLs.
 */
function wpsc_post_archive_urls( $post ) {
	$urls = array();

	// Taxonomies - categories, tags, custom taxonomies
	foreach ( get_object_taxonomies( $post, 'objects' ) as $taxonomy ) {

		if ( ! $taxonomy->public || ! $taxonomy->rewrite ) {
			continue;
		}

		$terms = get_the_terms( $post->ID, $taxonomy->name );
		if ( empty( $terms ) ) {
			continue;
		}

		foreach ( $terms as $term ) {

			$term_url = get_term_link( $term, $taxonomy->name );
			if ( is_wp_error( $term_url ) ) {
				continue;
			}

			$urls[] = $term_url;
		}
	}

	// Post type archive page
	if ( $post->post_type === 'page' ) {
		$archive_url = false;
	} elseif ( $post->post_type === 'post' && get_option( 'show_on_front' ) !== 'posts' && ! get_option( 'page_for_posts' ) ) {
		$archive_url = false;
	} else {
		$archive_url = get_post_type_archive_link( $post->post_type );
	}

	if ( $archive_url ) {
		$urls[] = $archive_url;
	}

	// Author archive page
	$author_url = get_author_posts_url( $post->post_author );
	if ( $author_url ) {
		$urls[] = $author_url;
	}

	return $urls;
}

function wpsc_delete_cats_tags( $post ) {
	if ( function_exists( '_deprecated_function' ) ) {
		_deprecated_function( __FUNCTION__, 'WP Super Cache 1.6.3', 'wpsc_delete_post_archives' );
	}

	$post       = get_post( $post );
	$categories = get_the_category( $post->ID );
	if ( $categories ) {
		$category_base = get_option( 'category_base' );
		if ( $category_base == '' ) {
			$category_base = '/category/';
		}
		$category_base = trailingslashit( $category_base ); // paranoid much?
		foreach ( $categories as $cat ) {
			// Term slugs are stored with lowercase percent escapes; the directory
			// on disk has them uppercased. See #1081.
			$cat_dir = get_supercache_dir() . wpsc_normalize_uri_case( $category_base . $cat->slug ) . '/';
			prune_super_cache( $cat_dir, true );
			wp_cache_debug( 'wpsc_post_transition: deleting category: ' . $cat_dir );
		}
	}
	$posttags = get_the_tags( $post->ID );
	if ( $posttags ) {
		$tag_base = get_option( 'tag_base' );
		if ( $tag_base == '' ) {
			$tag_base = '/tag/';
		}
		$tag_base = trailingslashit( str_replace( '..', '', $tag_base ) ); // maybe!
		foreach ( $posttags as $tag ) {
			$tag_dir = get_supercache_dir() . wpsc_normalize_uri_case( $tag_base . $tag->slug ) . '/';
			prune_super_cache( $tag_dir, true );
			wp_cache_debug( 'wpsc_post_transition: deleting tag: ' . $tag_dir );
		}
	}
}

/**
 * The permalink a withdrawn post had while it was published.
 *
 * WordPress gives private and trashed posts a plain ?p= link, and adds
 * __trashed to a trashed post's slug, so neither leads to the cached pages.
 *
 * @param WP_Post $post The post, before or after it was withdrawn.
 * @return string|false The URL, or false if the post has no slug.
 */
function wpsc_get_published_permalink( $post ) {
	$published              = clone $post;
	$published->post_status = 'publish';
	$published->filter      = 'raw'; // So get_post() uses this copy rather than reloading the post.

	// Trashing renames the slug before the post's status changes, so check the slug.
	if ( preg_match( '/__trashed$/', $post->post_name ) ) {
		$desired_slug         = get_post_meta( $post->ID, '_wp_desired_post_slug', true );
		$published->post_name = $desired_slug ? $desired_slug : preg_replace( '/__trashed$/', '', $post->post_name );
	}

	// Without a slug the permalink would be the home page.
	if ( '' === (string) $published->post_name ) {
		return false;
	}

	return get_permalink( $published );
}

/**
 * Whether a status change takes a post away from the people who could see it:
 * a published post that isn't published any more, or a private post that is
 * neither private nor published any more.
 *
 * @param string $new_status The post's new status.
 * @param string $old_status The post's old status.
 * @return bool
 */
function wpsc_is_withdrawn( $new_status, $old_status ) {
	return ( 'publish' === $old_status || 'private' === $old_status ) && $new_status !== $old_status && 'publish' !== $new_status;
}

/**
 * Remember where a post's pages are cached before an update withdraws it.
 *
 * The same update can change the slug, and by the time wpsc_post_transition()
 * runs the post has its new slug, but the pages are still cached under the old one.
 *
 * @param int   $post_id The post.
 * @param array $data    The post's new fields. A plugin firing the hook itself may leave them out.
 */
function wpsc_remember_published_permalink( $post_id, $data = array() ) {
	global $wpsc_withdrawn_permalinks;

	$post = get_post( $post_id );
	if ( ! $post || ! isset( $data['post_status'] ) || ! wpsc_is_withdrawn( $data['post_status'], $post->post_status ) ) {
		return;
	}

	$wpsc_withdrawn_permalinks[ $post_id ] = wpsc_get_published_permalink( $post );
}

function wpsc_post_transition( $new_status, $old_status, $post ) {

	$ptype = is_object( $post ) ? get_post_type_object( $post->post_type ) : null;
	if ( empty( $ptype ) || ! $ptype->public ) {
		return;
	}

	// Allow plugins to reject cache clears for specific posts.
	if ( ! apply_filters( 'wp_super_cache_clear_post_cache', true, $post ) ) {
		return;
	}

	if ( $old_status !== 'publish' && $new_status === 'publish' ) { // post published
		wp_cache_post_edit( $post->ID );
		return;
	}

	if ( ! wpsc_is_withdrawn( $new_status, $old_status ) ) {
		return;
	}

	global $wpsc_withdrawn_permalinks;
	// Not remembered when the post wasn't saved through wp_insert_post().
	$post_url = ! empty( $wpsc_withdrawn_permalinks[ $post->ID ] ) ? $wpsc_withdrawn_permalinks[ $post->ID ] : wpsc_get_published_permalink( $post );
	unset( $wpsc_withdrawn_permalinks[ $post->ID ] );

	wp_cache_post_edit( $post->ID );
	if ( empty( $post_url ) ) {
		return;
	}

	wp_cache_debug( 'wpsc_post_transition: deleting cache of post: ' . $post_url );
	wpsc_delete_withdrawn_post_cache( $post->ID, $post_url );
	// Private posts too: logged-in visitors who could read one saw it on these
	// pages. They're still live and get rebuilt, so they keep stale copies meanwhile.
	wpsc_delete_post_archives( $post );
	// wp_cache_post_change() skips drafts and pending posts, and when the current
	// user can't read a private post (cron, WP-CLI) its permalink is a ?p= link it
	// can't map, so the home pages listing the post are refreshed here.
	if ( apply_filters( 'wpsc_delete_related_pages_on_edit', true ) ) {
		wpsc_rebuild_home_pages( $post->ID );
	}
}

/**
 * Delete a withdrawn post's cached pages.
 *
 * Nothing rebuilds a withdrawn post, so a .needs-rebuild copy would only sit
 * on disk. The pages under it listed by wpsc_page_subdirs() go too, except at
 * a home page, such as the site root or a language home like /es/, where those
 * directories hold the feed, date archives and so on of everything listed there.
 *
 * @param int    $post_id The post.
 * @param string $url     The URL the post had while it was published.
 */
function wpsc_delete_withdrawn_post_cache( $post_id, $url ) {
	$path = wpsc_home_relative_path( $url );
	if ( false === $path ) {
		wp_cache_debug( 'wpsc_delete_withdrawn_post_cache: not a URL on this site, skipping: ' . $url );
		return;
	}
	$dir = get_supercache_dir() . ltrim( $path, '/' );

	if ( ! in_array( $path, wpsc_post_home_paths( $post_id ), true ) ) {
		foreach ( wpsc_page_subdirs( $dir ) as $subdir ) {
			wpsc_delete_files( $subdir );
		}
	}
	// Last, so the directory is empty and can be removed.
	wpsc_delete_files( $dir );
	prune_super_cache( $dir . 'page', true );
}

/* check if we want to clear out all cached files on post updates, otherwise call standard wp_cache_post_change() */
function wp_cache_post_edit( $post_id ) {
	global $wp_cache_clear_on_post_edit, $cache_path, $blog_cache_dir;
	static $last_post_edited = -1;

	// Normalize $post_id to always be an integer (handles both int and WP_Post object)
	if ( is_object( $post_id ) && isset( $post_id->ID ) ) {
		$post_id = $post_id->ID;
	}
	$post_id = (int) $post_id;

	if ( $post_id === 0 ) {
		return $post_id;
	}

	if ( $post_id == $last_post_edited ) {
		$action = current_filter();
		wp_cache_debug( "wp_cache_post_edit({$action}): Already processed post $post_id.", 4 );
		return $post_id;
	}

	$post = get_post( $post_id );
	if ( ! is_object( $post ) || 'auto-draft' === $post->post_status ) {
		return $post_id;
	}

	// Allow plugins to reject cache clears for specific posts.
	if ( ! apply_filters( 'wp_super_cache_clear_post_cache', true, $post ) ) {
		return $post_id;
	}

	// Some users are inexplicibly seeing this error on scheduled posts.
	// define this constant to disable the post status check.
	if ( ! defined( 'WPSCFORCEUPDATE' ) && ! in_array( get_post_status( $post ), array( 'publish', 'private' ), true ) ) {
		wp_cache_debug( 'wp_cache_post_edit: draft post, not deleting any cache files. status: ' . $post->post_status, 4 );
		return $post_id;
	}

	// we want to process the post again just in case it becomes published before the second time this function is called.
	$last_post_edited = $post_id;
	if ( $wp_cache_clear_on_post_edit ) {
		wp_cache_debug( "wp_cache_post_edit: Clearing cache $blog_cache_dir and {$cache_path}supercache/ on post edit per config.", 2 );
		wpsc_log_full_clear();
		wpsc_prune_files( $blog_cache_dir, true );
		wpsc_prune_files( get_supercache_dir(), true );

		do_action( 'wp_cache_cleared' );
	} else {
		$action = current_filter();
		wp_cache_debug( "wp_cache_post_edit: Clearing cache for post $post_id on {$action}", 2 );
		wp_cache_post_change( $post_id );
		// Private posts too: logged-in visitors who can read one see it on its
		// archives, and their copies are kept in the archives' own folders.
		wpsc_delete_post_archives( $post_id ); // delete related archive pages.
	}
}

function wp_cache_post_id_gc( $post_id, $all = 'all' ) {

	$post_id = intval( $post_id );
	if ( $post_id == 0 ) {
		return true;
	}

	// Normalised so the gc_cache payload below is spelled the same way
	// wp_cache_post_change() spells it. Consumers build a supercache path out of
	// it, so the two firing sites disagreeing is a bug of its own. See #1081.
	$permalink = wpsc_normalize_uri_case( trailingslashit( str_replace( get_option( 'home' ), '', get_permalink( $post_id ) ) ) );
	if ( str_contains( $permalink, '?' ) ) {
		wp_cache_debug( 'wp_cache_post_id_gc: NOT CLEARING CACHE. Permalink has a "?". ' . $permalink );
		return false;
	}
	$dir = get_current_url_supercache_dir( $post_id );
	wp_cache_debug( "wp_cache_post_id_gc post_id: $post_id " . get_permalink( $post_id ) . " clearing cache in $dir.", 4 );
	if ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $post_id ) {
		// The front page's directory is the site root, with every other cached
		// page below it, so only its own files are cleared. Checked by post, not
		// by path: domain mapping changes get_supercache_dir() but not $dir.
		wpsc_rebuild_files( $dir );
	} else {
		prune_super_cache( $dir, true, true );
	}
	do_action( 'gc_cache', 'prune', $permalink );

	if ( $all ) {
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- may not be empty.
		$supercache_home = get_supercache_dir();
		wp_cache_debug( "wp_cache_post_id_gc clearing cache in {$supercache_home}page/." );
		prune_super_cache( $supercache_home . 'page/', true );
		do_action( 'gc_cache', 'prune', 'page/' );
	}
	return true;
}

/**
 * Home pages to clear when a post changes.
 *
 * A post is listed on the home page, and on the posts page when the front page
 * is static. Multilingual plugins that put languages in directories have one of
 * each per language, such as /es/, and add them through the filter. See #1122.
 *
 * @since 3.1.6
 *
 * @param int $post_id The post that changed.
 * @return array Absolute URLs.
 */
function wpsc_post_change_home_urls( $post_id ) {
	// The option, not home_url(): multilingual plugins filter home_url() to the
	// current language, which would drop the site root from the list.
	$urls = array( trailingslashit( get_option( 'home' ) ) );

	$page_for_posts = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_for_posts' ) : 0;
	if ( $page_for_posts ) {
		$urls[] = get_permalink( $page_for_posts );
	}

	/**
	 * Filters the home pages cleared when a post changes.
	 *
	 * Each URL's own cached page and its paginated page/ pages are cleared,
	 * not the pages below it. URLs on another host or with a query string are
	 * skipped.
	 *
	 * When a post at one of these URLs is unpublished, such as a static front
	 * page, only its own files are deleted: the feed/, date and other
	 * directories below a home page belong to everything listed there. Leave a
	 * home page other than the site root out and they are deleted with it. The
	 * site root is always protected.
	 *
	 * @since 3.1.6
	 *
	 * @param array $urls           Absolute URLs.
	 * @param int   $post_id        The post that changed.
	 * @param int   $page_for_posts ID of the page listing the latest posts when
	 *                              the front page is static, or 0 when the front
	 *                              page lists them itself.
	 */
	return (array) apply_filters( 'wpsc_post_change_home_urls', $urls, $post_id, $page_for_posts );
}

/**
 * Path of a URL on this site relative to the home URL, spelled like the
 * supercache directory for it.
 *
 * Compared by host and path, not as strings, so an https URL still matches an
 * http home option.
 *
 * @since 3.1.6
 *
 * @param mixed $url Absolute URL.
 * @return string|false Path with leading and trailing slashes, or false when the
 *                      URL is not on this site or carries a query string.
 */
function wpsc_home_relative_path( $url ) {
	if ( ! is_string( $url ) ) {
		return false;
	}

	$home = wp_parse_url( get_option( 'home' ) );
	$url  = wp_parse_url( $url );
	if ( ! isset( $url['host'] ) || ! isset( $home['host'] ) || isset( $url['query'] ) ) {
		return false;
	}
	if ( strtolower( $url['host'] ) !== strtolower( $home['host'] ) ) {
		return false;
	}

	// Compared in the spelling of the cache folders, so case doesn't matter.
	$path      = wpsc_normalize_uri_case( isset( $url['path'] ) ? $url['path'] : '/' );
	$home_path = wpsc_normalize_uri_case( isset( $home['path'] ) ? untrailingslashit( $home['path'] ) : '' );
	if ( '' !== $home_path ) {
		if ( $path !== $home_path && ! str_starts_with( $path, $home_path . '/' ) ) {
			return false;
		}
		$path = substr( $path, strlen( $home_path ) );
	}

	// Folder names drop /index.php/, which these permalinks have. See #1161.
	$path = wpsc_supercache_folder_path( $path );

	return trailingslashit( '/' . ltrim( $path, '/' ) );
}

/**
 * The home pages that list a post, as paths from wpsc_home_relative_path().
 *
 * @param int $post_id The post.
 * @return string[] Each path once, with the site root always included.
 */
function wpsc_post_home_paths( $post_id ) {
	// The site root is always included, whatever the filter returns.
	$paths = array( '/' => true );
	foreach ( wpsc_post_change_home_urls( $post_id ) as $url ) {
		$path = wpsc_home_relative_path( $url );
		if ( false === $path ) {
			wp_cache_debug( 'Post change: not a URL on this site, skipping: ' . ( is_string( $url ) ? $url : gettype( $url ) ) );
			continue;
		}
		$paths[ $path ] = true;
	}
	return array_keys( $paths );
}

/**
 * Rebuild the home pages that list a post, and their later pages, keeping
 * stale copies to serve meanwhile.
 *
 * @param int  $post_id   The post.
 * @param bool $root_page Whether to rebuild the site root's page/ pages too.
 */
function wpsc_rebuild_home_pages( $post_id, $root_page = true ) {
	$dir = get_supercache_dir();
	foreach ( wpsc_post_home_paths( $post_id ) as $permalink ) {
		$home_dir = $dir . ltrim( $permalink, '/' );
		wp_cache_debug( 'Post change: deleting cache files in ' . $home_dir );
		wpsc_rebuild_files( $home_dir );
		if ( '/' === $permalink ) {
			do_action( 'gc_cache', 'prune', 'homepage' );
			if ( $root_page ) {
				// As wp_cache_post_id_gc() does it.
				prune_super_cache( $home_dir . 'page/', true );
				do_action( 'gc_cache', 'prune', 'page/' );
			}
		} else {
			prune_super_cache( $home_dir . 'page/', true );
			do_action( 'gc_cache', 'prune', $permalink );
			do_action( 'gc_cache', 'prune', $permalink . 'page/' );
		}
	}
}

function wp_cache_post_change( $post_id ) {
	global $file_prefix, $cache_path, $blog_id, $super_cache_enabled, $blog_cache_dir, $wp_cache_refresh_single_only;
	static $last_processed = -1;

	// Normalize $post_id to always be an integer (handles both int and WP_Post object)
	if ( is_object( $post_id ) && isset( $post_id->ID ) ) {
		$post_id = $post_id->ID;
	}
	$post_id = (int) $post_id;

	if ( $post_id === 0 ) {
		return $post_id;
	}

	if ( $post_id == $last_processed ) {
		$action = current_filter();
		wp_cache_debug( "wp_cache_post_change({$action}): Already processed post $post_id.", 4 );
		return $post_id;
	}

	$post  = get_post( $post_id );
	$ptype = is_object( $post ) ? get_post_type_object( $post->post_type ) : null;
	if ( empty( $ptype ) || ! $ptype->public ) {
		return $post_id;
	}

	// Allow plugins to reject cache clears for specific posts.
	if ( ! apply_filters( 'wp_super_cache_clear_post_cache', true, $post ) ) {
		return $post_id;
	}

	// Some users are inexplicibly seeing this error on scheduled posts.
	// define this constant to disable the post status check.
	if ( ! defined( 'WPSCFORCEUPDATE' ) && ! in_array( get_post_status( $post ), array( 'publish', 'private' ), true ) ) {
		wp_cache_debug( 'wp_cache_post_change: draft post, not deleting any cache files.', 4 );
		return $post_id;
	}
	$last_processed = $post_id;

	if ( ! wp_cache_writers_entry() ) {
		return $post_id;
	}

	if (
		isset( $wp_cache_refresh_single_only ) &&
		$wp_cache_refresh_single_only &&
		(
			isset( $_SERVER['HTTP_REFERER'] ) &&
			strpos( $_SERVER['HTTP_REFERER'], 'edit-comments.php' ) ||
			strpos( $_SERVER['REQUEST_URI'], 'wp-comments-post.php' )
		)
	) {
		if ( defined( 'DONOTDELETECACHE' ) ) {
			wp_cache_debug( "wp_cache_post_change: comment detected and it's moderated or spam. Not deleting cached files.", 4 );
			return $post_id;
		} else {
			wp_cache_debug( 'wp_cache_post_change: comment detected. only deleting post page.', 4 );
			$all = false;
		}
	} else {
		$all = true;
	}

	$all_backup = $all;
	$all        = apply_filters( 'wpsc_delete_related_pages_on_edit', $all ); // return 0 to disable deleting homepage and other pages.
	if ( $all != $all_backup ) {
		wp_cache_debug( 'wp_cache_post_change: $all changed by wpsc_delete_related_pages_on_edit filter: ' . intval( $all ) );
	}

	// Delete supercache files whenever a post change event occurs, even if supercache is currently disabled.
	$dir = get_supercache_dir();
	// make sure the front page has a rebuild file
	if ( false == wp_cache_post_id_gc( $post_id, $all ) ) {
		wp_cache_debug( 'wp_cache_post_change: not deleting any cache files as GC of post returned false' );
		wp_cache_writers_exit();
		return false;
	}
	if ( $all == true ) {
		// The site root's page/ was already pruned by wp_cache_post_id_gc().
		wpsc_rebuild_home_pages( $post_id, false );
	} else {
		wp_cache_debug( 'wp_cache_post_change: not deleting all pages.', 4 );
	}

	wp_cache_debug( "wp_cache_post_change: checking {$blog_cache_dir}meta/", 4 );
	$supercache_files_deleted = false;
	if ( $handle = @opendir( $blog_cache_dir ) ) {
		while ( false !== ( $file = readdir( $handle ) ) ) {
			if ( str_contains( $file, $file_prefix ) ) {
				if ( strpos( $file, '.html' ) ) {
					// delete old wpcache files immediately
					wp_cache_debug( "wp_cache_post_change: Deleting obsolete wpcache cache+meta files: $file" );
					@unlink( $blog_cache_dir . $file );
					@unlink( $blog_cache_dir . 'meta/' . str_replace( '.html', '.meta', $file ) );
					continue;
				} else {
					$meta = json_decode( wp_cache_get_legacy_cache( $blog_cache_dir . 'meta/' . $file ), true );
					if ( false == is_array( $meta ) ) {
						wp_cache_debug( "Post change cleaning up stray file: $file", 4 );
						@unlink( $blog_cache_dir . 'meta/' . $file );
						@unlink( $blog_cache_dir . $file );
						continue;
					}
					if ( $post_id > 0 && $meta ) {
						$permalink = wpsc_normalize_uri_case( trailingslashit( str_replace( get_option( 'home' ), '', get_permalink( $post_id ) ) ) );
						if ( $meta['blog_id'] == $blog_id && ( ( $all == true && ! $meta['post'] ) || $meta['post'] == $post_id ) ) {
							wp_cache_debug( "Post change: deleting post wp-cache files for {$meta[ 'uri' ]}: $file", 4 );
							@unlink( $blog_cache_dir . 'meta/' . $file );
							@unlink( $blog_cache_dir . $file );
							if ( false == $supercache_files_deleted && $super_cache_enabled == true ) {
								wp_cache_debug( "Post change: deleting supercache files for {$permalink}" );
								wpsc_rebuild_files( $dir . $permalink );
								$supercache_files_deleted = true;
								do_action( 'gc_cache', 'rebuild', $permalink );
							}
						}
					} elseif ( $meta['blog_id'] == $blog_id ) {
						wp_cache_debug( "Post change: deleting wp-cache files for {$meta[ 'uri' ]}: $file", 4 );
						@unlink( $blog_cache_dir . 'meta/' . $file );
						@unlink( $blog_cache_dir . $file );
						if ( $super_cache_enabled == true ) {
							wp_cache_debug( "Post change: deleting supercache files for {$meta[ 'uri' ]}" );
							wpsc_rebuild_files( $dir . $meta['uri'] );
							do_action( 'gc_cache', 'rebuild', trailingslashit( $meta['uri'] ) );
						}
					}
				}
			}
		}
		closedir( $handle );
	}
	wp_cache_writers_exit();
	return $post_id;
}

function wp_cache_microtime_diff( $a, $b ) {
	list($a_dec, $a_sec) = explode( ' ', $a );
	list($b_dec, $b_sec) = explode( ' ', $b );
	return (float) $b_sec - (float) $a_sec + (float) $b_dec - (float) $a_dec;
}

function wp_cache_post_id() {
	global $posts, $comment_post_ID, $post_ID;
	// We try hard all options. More frequent first.
	if ( $post_ID > 0 ) {
		return $post_ID;
	}
	if ( $comment_post_ID > 0 ) {
		return $comment_post_ID;
	}
	if ( is_singular() && ! empty( $posts ) && is_array( $posts ) ) {
		return $posts[0]->ID;
	}
	if ( isset( $_GET['p'] ) && $_GET['p'] > 0 ) {
		return $_GET['p'];
	}
	if ( isset( $_POST['p'] ) && $_POST['p'] > 0 ) {
		return $_POST['p'];
	}
	return 0;
}

function maybe_stop_gc( $flag ) {

	if ( @file_exists( $flag ) ) {
		if ( time() - filemtime( $flag ) > 3600 ) {
			@unlink( $flag );
			wp_cache_debug( "maybe_stop_gc: GC flag found but deleted because it's older than 3600 seconds.", 5 );
			return false;
		} else {
			wp_cache_debug( 'maybe_stop_gc: GC flag found. GC cancelled.', 5 );
			return true;
		}
	} else {
		wp_cache_debug( 'maybe_stop_gc: GC flag not found. GC will go ahead..', 5 );
		return false;
	}
}
function get_gc_flag() {
	global $cache_path;
	return $cache_path . strtolower( preg_replace( '!/:.*$!', '', str_replace( 'http://', '', str_replace( 'https://', '', get_option( 'home' ) ) ) ) ) . '_wp_cache_gc.txt';
}

function wp_cache_gc_cron() {
	global $file_prefix, $cache_max_time, $cache_gc_email_me, $cache_time_interval;

	$msg = '';
	if ( $cache_max_time == 0 ) {
		wp_cache_debug( 'Cache garbage collection disabled because cache expiry time is zero.', 5 );
		return false;
	}

	$gc_flag = get_gc_flag();
	if ( maybe_stop_gc( $gc_flag ) ) {
		wp_cache_debug( 'GC flag found. GC cancelled.', 5 );
		return false;
	}

	update_option( 'wpsupercache_gc_time', time() );
	wp_cache_debug( "wp_cache_gc_cron: Set GC Flag. ($gc_flag)", 5 );
	$fp = @fopen( $gc_flag, 'w' );
	if ( $fp ) {
		@fclose( $fp );
	}

	wp_cache_debug( 'Cache garbage collection.', 5 );

	$start = time();
	$num   = 0;
	if ( false === ( $num = wp_cache_phase2_clean_expired( $file_prefix ) ) ) {
		wp_cache_debug( 'Cache Expiry cron job failed. Probably mutex locked.', 1 );
		update_option( 'wpsupercache_gc_time', time() - ( $cache_time_interval - 10 ) ); // if GC failed then run it again in one minute
		$msg .= __( 'Cache expiry cron job failed. Job will run again in 10 seconds.', 'wp-super-cache' ) . "\n";
	}
	if ( time() - $start > 30 ) {
		wp_cache_debug( "Cache Expiry cron job took more than 30 seconds to execute.\nYou should reduce the Expiry Time in the WP Super Cache admin page\nas you probably have more cache files than your server can handle efficiently.", 1 );
		$msg .= __( 'Cache expiry cron job took more than 30 seconds. You should probably run the garbage collector more often.', 'wp-super-cache' ) . "\n";
	}

	if ( $cache_gc_email_me ) {
		if ( $msg != '' ) {
			$msg = "The following warnings were generated by the WP Super Cache Garbage Collector:\n" . $msg;
		}

		$msg = "Hi,\n\nThe WP Super Cache Garbage Collector has now run, deleting " . (int) $num . " files and directories.\nIf you want to switch off these emails please see the WP Super Cache Advanced Settings\npage on your blog.\n\n{$msg}\nRegards,\nThe Garbage Collector.";

		wp_mail( get_option( 'admin_email' ), sprintf( __( '[%1$s] WP Super Cache GC Report', 'wp-super-cache' ), home_url() ), $msg );
	}
	@unlink( $gc_flag );
	wp_cache_debug( 'GC completed. GC flag deleted.', 5 );
	schedule_wp_gc( 1 );
}

function schedule_wp_gc( $forced = 0 ) {
	global $cache_schedule_type, $cache_max_time, $cache_time_interval, $cache_scheduled_time, $cache_schedule_interval;

	if ( false == isset( $cache_time_interval ) ) {
		$cache_time_interval = 3600;
	}

	if ( false == isset( $cache_schedule_type ) ) {
		$cache_schedule_type     = 'interval';
		$cache_schedule_interval = $cache_max_time;
	}
	if ( $cache_schedule_type == 'interval' ) {
		if ( ! isset( $cache_max_time ) ) {
			$cache_max_time = 600;
		}
		if ( $cache_max_time == 0 ) {
			return false;
		}
		$last_gc = get_option( 'wpsupercache_gc_time' );

		if ( ! $last_gc ) {
			update_option( 'wpsupercache_gc_time', time() );
			$last_gc = get_option( 'wpsupercache_gc_time' );
		}
		if ( $forced || ( $last_gc < ( time() - 60 ) ) ) { // Allow up to 60 seconds for the previous job to run
			global $wp_cache_shutdown_gc;
			if ( ! isset( $wp_cache_shutdown_gc ) || $wp_cache_shutdown_gc == 0 ) {
				if ( ! ( $t = wp_next_scheduled( 'wp_cache_gc' ) ) ) {
					wp_clear_scheduled_hook( 'wp_cache_gc' );
					wp_schedule_single_event( time() + $cache_time_interval, 'wp_cache_gc' );
					wp_cache_debug( 'scheduled wp_cache_gc for 10 seconds time.', 5 );
				}
			} else {
				global $time_to_gc_cache;
				$time_to_gc_cache = 1; // tell the "shutdown gc" to run!
			}
		}
	} elseif ( $cache_schedule_type == 'time' && ! wp_next_scheduled( 'wp_cache_gc' ) ) {
		wp_schedule_event( strtotime( $cache_scheduled_time ), $cache_schedule_interval, 'wp_cache_gc' );
	}
	return true;
}

function wp_cache_gc_watcher() {
	if ( false == wp_next_scheduled( 'wp_cache_gc' ) ) {
		wp_cache_debug( 'GC Watcher: scheduled new gc cron.', 5 );
		schedule_wp_gc();
	}
}

function wpsc_is_get_query() {
	static $is_get_query = null;

	if ( null === $is_get_query ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- only checked for a query string.
		$is_get_query = wpsc_uri_has_query( isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '' );
	}

	return $is_get_query;
}

/**
 * Does a request URI carry a non-empty query string?
 *
 * Matches what parse_url() reports for an origin-form request target: anything
 * after a "#" is ignored, and a bare "?" is not a query.
 *
 * @param string $uri The path and query component of a URI.
 * @return bool
 */
function wpsc_uri_has_query( $uri ) {
	$uri      = (string) $uri;
	$fragment = strpos( $uri, '#' );
	if ( false !== $fragment ) {
		$uri = substr( $uri, 0, $fragment );
	}

	$query = strpos( $uri, '?' );

	return false !== $query && $query < strlen( $uri ) - 1;
}

/**
 * Is a Host header safe to name a cache directory after?
 *
 * Accepts a hostname or a bracketed IPv6 literal, with an optional port from 1
 * to 65535 written without leading zeros. A hostname may not start with a dot
 * or contain "..": the cache directory has ".." stripped out, so ex..ample.com
 * would share the directory of example.com.
 *
 * @param string $host The Host header, lowercased.
 * @return bool
 */
function wpsc_is_valid_http_host( $host ) {
	if ( ! is_string( $host ) ) {
		return false;
	}

	if ( ! preg_match( '/^(?:\[[0-9a-f:.]+\]|(?!.*\.\.)[a-z0-9_-][a-z0-9._-]*)(?::([1-9][0-9]{0,4}))?$/iD', $host, $matches ) ) {
		return false;
	}

	return ! isset( $matches[1] ) || (int) $matches[1] <= 65535;
}

/**
 * Turns a request URI into the path a supercache folder is named after.
 *
 * Drops the query and fragment, lowercases the path, and strips characters
 * that are unsafe in a folder name.
 *
 * @param string $uri Request URI.
 * @return string
 */
function wpsc_clean_supercache_path( $uri ) {
	return wpsc_supercache_folder_path( preg_replace( '/(\?.*)?(#.*)?$/', '', $uri ) );
}

/**
 * Turns a URL path into the path of its supercache folder, for deleting it.
 *
 * Does what wpsc_clean_supercache_path() does apart from dropping the query, so
 * a path that still has one names a folder that doesn't exist, and deleting it
 * removes nothing.
 *
 * @param string $path URL path, which may start with a hostname.
 * @return string
 */
function wpsc_supercache_folder_path( $path ) {
	return wpsc_deep_replace( array( '..', '\\', 'index.php' ), preg_replace( '/[ <>\'\"\r\n\t\(\)]/', '', wpsc_normalize_uri_case( $path ) ) );
}

/**
 * Says why this request must not write a cache file, if it must not.
 *
 * Cache files are found again by a normalized form of the request URI: the
 * supercache folder cleans up the path, and the key is built from a sanitized
 * URI. WordPress renders the request as it was sent. If the two differ, one
 * request could write a file that is later served to visitors of a different
 * URL, so only a URI already in its normalized form may write.
 *
 * Serving is not gated here; wpsc_supercache_blocker() gates supercache reads.
 * A visitor on an odd URL who is served the canonical page gets what its
 * canonical URL shows.
 *
 * @param string $raw_uri    Request URI as received, before tracking parameters are removed.
 * @param string $uri        Request URI after tracking parameters are removed, before sanitizing.
 * @param string $stored_uri Request URI that the cache key and folder are built from.
 * @return string The rule that refuses the write ('fragment', 'sanitized' or 'path'), or '' if it may write.
 */
function wpsc_cache_write_blocker( $raw_uri, $uri, $stored_uri ) {
	// Removing tracking parameters drops a fragment, so look at the URI as received.
	if ( false !== strpos( $raw_uri, '#' ) ) {
		return 'fragment';
	}

	// esc_url_raw() encodes [ and ] in the query (?filter[color]=red). PHP
	// decodes both forms into the same $_GET, so that difference is allowed.
	$query_start = strpos( $uri, '?' );
	$comparable  = false === $query_start ? $uri : substr( $uri, 0, $query_start ) . str_replace( array( '[', ']' ), array( '%5B', '%5D' ), substr( $uri, $query_start ) );
	if ( $comparable !== $stored_uri ) {
		return 'sanitized';
	}

	// The folder is named after the cleaned-up path, then repeated slashes are
	// collapsed and "." segments are resolved. Case is left out of the
	// comparison: the folder is lowercased, and WordPress routes paths
	// case-insensitively. A URI that can't use supercache never writes a
	// supercache file, so its folder name can't collide; its legacy meta file
	// still goes in that folder, so purging the clean path clears it too.
	$path = preg_replace( '/\?.*$/s', '', $uri );
	if (
		false !== strpos( $path, '//' ) ||
		preg_match( '#(^|/)\.(/|$)#', $path ) ||
		( wpsc_uri_may_use_supercache( $path ) && wpsc_clean_supercache_path( $path ) !== wpsc_normalize_uri_case( $path ) )
	) {
		return 'path';
	}

	return '';
}

/**
 * Whether a request URI may read or write supercache files.
 *
 * The supercache folder drops "index.php", so /index.php/foo/ would share the
 * folder of /foo/. Those URIs, as on sites with /index.php/ permalinks, use
 * only legacy files, whose key has the whole URI. Only the path names the
 * folder, and the folder is lowercased before "index.php" is dropped.
 *
 * @param string $uri Request URI.
 * @return bool
 */
function wpsc_uri_may_use_supercache( $uri ) {
	return false === stripos( preg_replace( '/\?.*$/s', '', $uri ), '/index.php' );
}

/**
 * Says why this request may not read or write supercache files, if it may not.
 *
 * Such a request still uses legacy files, whose key has the whole Host and URI.
 *
 * @return string The reason, or '' if it may.
 */
function wpsc_supercache_blocker() {
	if ( ! wpsc_host_may_use_supercache( $GLOBALS['WPSC_HTTP_HOST'] ?? '' ) ) {
		return 'Host has a port';
	}
	if ( ! wpsc_uri_may_use_supercache( (string) ( $GLOBALS['wpsc_unsanitized_request_uri'] ?? '' ) ) ) {
		return 'URI has /index.php';
	}
	return '';
}

/**
 * A fallback for get request headers.
 * Based on comments from http://php.net/manual/en/function.apache-request-headers.php
 *
 * @return array List of request headers
 */
function wpsc_apache_request_headers() {

	if ( ! function_exists( 'apache_request_headers' ) || ! is_callable( 'apache_request_headers' ) ) {
		$headers = array();
		foreach ( array_keys( $_SERVER ) as $skey ) {
			if ( str_starts_with( $skey, 'HTTP_' ) ) {
				$header             = implode( '-', array_map( 'ucfirst', array_slice( explode( '_', strtolower( $skey ) ), 1 ) ) );
				$headers[ $header ] = $_SERVER[ $skey ];
			}
		}
	} else {
		$headers = apache_request_headers();
	}

	return $headers;
}

/**
 * Delete wp-cache files whose metadata has the requested path.
 *
 * Query strings are deliberately ignored. A page invalidation must remove every
 * cached representation of that page, including tracking and gzip cache keys.
 * Only the current blog cache directory is scanned, so multisite neighbours and
 * child paths are left alone.
 *
 * @param string $path Request path without a query string.
 * @return int Number of cache pairs removed.
 */
function wpsc_delete_legacy_cache_files( $path ) {
	global $blog_cache_dir, $cache_path, $file_prefix;

	if ( ! is_string( $path ) || '' === $path || ! is_string( $file_prefix ) || '' === $file_prefix ) {
		return 0;
	}

	$cache_dir = wpsc_get_realpath( $cache_path );
	$blog_dir  = wpsc_get_realpath( $blog_cache_dir );
	$meta_dir  = wpsc_get_realpath( $blog_cache_dir . 'meta/' );

	if ( ! $cache_dir || ! $blog_dir || ! $meta_dir ) {
		return 0;
	}

	$cache_prefix = $cache_dir . DIRECTORY_SEPARATOR;
	$blog_prefix  = $blog_dir . DIRECTORY_SEPARATOR;
	if (
		( $blog_dir !== $cache_dir && ! str_starts_with( $blog_prefix, $cache_prefix ) ) ||
		! str_starts_with( $meta_dir . DIRECTORY_SEPARATOR, $blog_prefix )
	) {
		return 0;
	}

	$handle = @opendir( $meta_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Cache directories can disappear concurrently.
	if ( false === $handle ) {
		return 0;
	}

	$path    = wpsc_normalize_uri_case( $path );
	$deleted = 0;
	while ( false !== ( $file = readdir( $handle ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Stream cache metadata instead of loading an unbounded directory into memory.
		if ( ! str_starts_with( $file, $file_prefix ) ) {
			continue;
		}

		$meta_file = $meta_dir . DIRECTORY_SEPARATOR . $file;
		if ( ! is_file( $meta_file ) ) {
			continue;
		}

		if ( str_ends_with( $file, '.php' ) ) {
			$cache_file = $blog_prefix . $file;
			$meta       = json_decode( wp_cache_get_legacy_cache( $meta_file ), true );
		} elseif ( str_ends_with( $file, '.meta' ) ) {
			$cache_file = $blog_prefix . substr( $file, 0, -5 ) . '.html';
			// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions -- Pre-2015 cache metadata used PHP serialization; classes are disabled and files can disappear concurrently.
			$meta = @unserialize( @file_get_contents( $meta_file ), array( 'allowed_classes' => false ) );
			// phpcs:enable
		} else {
			continue;
		}

		if ( ! is_file( $cache_file ) ) {
			continue;
		}

		if ( ! is_array( $meta ) || ! isset( $meta['uri'] ) || ! is_string( $meta['uri'] ) ) {
			continue;
		}

		$uri       = str_starts_with( $meta['uri'], '/' ) ? $meta['uri'] : 'http://' . $meta['uri'];
		$meta_path = parse_url( $uri, PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- WordPress is not loaded in phase 2 smoke tests.
		if ( ! is_string( $meta_path ) || wpsc_normalize_uri_case( $meta_path ) !== $path ) {
			continue;
		}

		// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions -- Cache files can disappear between the scan and deletion.
		$meta_deleted  = @unlink( $meta_file );
		$cache_deleted = @unlink( $cache_file );
		// phpcs:enable
		if ( $cache_deleted || $meta_deleted ) {
			++$deleted;
		}
	}
	closedir( $handle );

	return $deleted;
}
