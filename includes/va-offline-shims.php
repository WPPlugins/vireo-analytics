<?php
/**
 * Stand-ins for the WordPress functions the collect path calls, for the
 * offline endpoint in va-collect-offline.php. Loaded only there, and only
 * after it has decided not to load WordPress, so none of these can collide
 * with core.
 *
 * They answer the way the SHORTINIT endpoint does today. No plugin is loaded
 * there, so filters return their input and actions have no listeners; sites
 * that set one of the filters the beacon reads stay on admin-ajax (see
 * Endpoint_Installer::SHORTINIT_BLIND_FILTERS). Options come from the copy in
 * collect-config.php. A read the copy does not hold, and any write, throws
 * Vireo_Offline_Unavailable, which sends the beacon to the database path.
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- stand-ins for core functions, defined only when WordPress is not loaded
// vireo_offline_collect() defines ABSPATH from the copy before it loads this
// file, so both hold on the offline path and a direct request stops here.
defined( 'ABSPATH' ) || exit;
defined( 'VIREO_ENDPOINT' ) || exit;

function get_option( $option, $default_value = false ) {
	$config = $GLOBALS['vireo_offline_config'];
	$option = (string) $option;
	if ( array_key_exists( $option, $config['options'] ) ) {
		return $config['options'][ $option ];
	}
	// Withheld: read on this path only for keys it never uses, so left out of
	// the copy, which keeps what is on disk to what the collector needs.
	if ( in_array( $option, $config['absent'], true ) || in_array( $option, $config['withheld'], true ) ) {
		return $default_value;
	}
	throw new Vireo_Offline_Unavailable();
}

// No message: nothing reads one, and the trace names the stand-in that threw.
function vireo_offline_unavailable(): void {
	throw new Vireo_Offline_Unavailable();
}

function update_option( $option ) {
	vireo_offline_unavailable();
}

function delete_option( $option ) {
	vireo_offline_unavailable();
}

function get_transient( $transient ) {
	vireo_offline_unavailable();
}

function url_to_postid( $url ) {
	vireo_offline_unavailable();
}

function is_post_publicly_viewable( $post = null ) {
	vireo_offline_unavailable();
}

function home_url( $path = '' ) {
	vireo_offline_unavailable();
}

function wp_salt( $scheme = 'auth' ) {
	vireo_offline_unavailable();
}

function is_multisite() {
	return false;
}

function apply_filters( $hook_name, $value ) {
	return $value;
}

function do_action( $hook_name ) {}

function has_action( $hook_name ) {
	return false;
}

function has_filter( $hook_name ) {
	return false;
}

function wp_using_ext_object_cache() {
	return false;
}

function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
	$found = false;
	return false;
}

function wp_cache_set() {
	return false;
}

function wp_cache_add() {
	return false;
}

function wp_cache_incr() {
	return false;
}

function wp_cache_delete() {
	return false;
}

function __( $text, $domain = 'default' ) {
	return $text;
}

function _x( $text, $context, $domain = 'default' ) {
	return $text;
}

function esc_html__( $text, $domain = 'default' ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- endpoint.php uses the same stand-in under SHORTINIT
}

function wp_json_encode( $value, $flags = 0, $depth = 512 ) {
	return json_encode( $value, $flags, $depth ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
}

function wp_parse_args( $args, $defaults = [] ) {
	if ( is_object( $args ) ) {
		$args = get_object_vars( $args );
	} elseif ( ! is_array( $args ) ) {
		parse_str( (string) $args, $args );
	}
	return is_array( $defaults ) && $defaults ? array_merge( $defaults, $args ) : $args;
}

function wp_unslash( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'wp_unslash', $value );
	}
	return is_string( $value ) ? stripslashes( $value ) : $value;
}

function wp_timezone() {
	static $zone = null;
	if ( null === $zone ) {
		$zone = new DateTimeZone( (string) $GLOBALS['vireo_offline_config']['timezone'] );
	}
	return $zone;
}

function wp_date( $format, $timestamp = null, $timezone = null ) {
	$zone = $timezone instanceof DateTimeZone ? $timezone : wp_timezone();
	return ( new DateTimeImmutable( '@' . ( null === $timestamp ? time() : (int) $timestamp ) ) )->setTimezone( $zone )->format( (string) $format );
}

function wp_mkdir_p( $target ) {
	$target = rtrim( (string) $target, '/\\' );
	if ( '' === $target || is_dir( $target ) ) {
		return '' !== $target;
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir,Generic.PHP.NoSilencedErrors.Discouraged -- a racing request may create it first
	return @mkdir( $target, 0755, true ) || is_dir( $target );
}

function status_header( $code ) {
	http_response_code( (int) $code );
}

function nocache_headers() {
	if ( headers_sent() ) {
		return;
	}
	header_remove( 'Last-Modified' );
	header( 'Expires: Wed, 11 Jan 1984 05:00:00 GMT' );
	header( 'Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private' );
}

/**
 * esc_html() for the one place sanitize_text_field() calls it: a "<" with no
 * ">" after it. Numeric references are rewritten the way
 * wp_kses_normalize_entities() does, so "&#39;" comes out as "&#039;".
 */
function vireo_offline_esc_html( string $text ): string {
	$text  = htmlspecialchars( $text, ENT_QUOTES, 'UTF-8', false );
	$valid = static function ( int $i ): bool {
		return 0x9 === $i || 0xa === $i || 0xd === $i || ( 0x20 <= $i && $i <= 0xd7ff ) || ( 0xe000 <= $i && $i <= 0xfffd ) || ( 0x10000 <= $i && $i <= 0x10ffff );
	};
	$text = (string) preg_replace_callback(
		'/&#(0*[1-9][0-9]{0,6});/',
		static function ( array $m ) use ( $valid ): string {
			return $valid( (int) $m[1] ) ? '&#' . str_pad( ltrim( $m[1], '0' ), 3, '0', STR_PAD_LEFT ) . ';' : '&amp;#' . $m[1] . ';';
		},
		$text
	);
	return (string) preg_replace_callback(
		'/&#[Xx](0*[1-9A-Fa-f]{1,6});/',
		static function ( array $m ) use ( $valid ): string {
			return $valid( (int) hexdec( $m[1] ) ) ? '&#x' . ltrim( $m[1], '0' ) . ';' : '&amp;#x' . $m[1] . ';';
		},
		$text
	);
}

/**
 * sanitize_text_field() as core has it, for a UTF-8 site (Collect_Config only
 * writes the copy for one). Paths, referrers and user agents go through it, so
 * any difference from core would store one page under two spellings.
 */
function sanitize_text_field( $str ) {
	if ( is_object( $str ) || is_array( $str ) ) {
		return '';
	}

	$filtered = (string) $str;
	if ( '' !== $filtered && 1 !== preg_match( '//u', $filtered ) ) {
		return '';
	}

	if ( false !== strpos( $filtered, '<' ) ) {
		$filtered = (string) preg_replace_callback(
			'%<[^>]*?((?=<)|>|$)%',
			static function ( array $m ): string {
				return false === strpos( $m[0], '>' ) ? vireo_offline_esc_html( $m[0] ) : $m[0];
			},
			$filtered
		);
		$filtered = (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $filtered );
		$filtered = trim( strip_tags( $filtered ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- the body of wp_strip_all_tags(), which is not loaded here; core's own call, so paths match the database path
		$filtered = str_replace( "<\n", "&lt;\n", $filtered );
	}

	$filtered = trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', $filtered ) );

	$found = false;
	while ( preg_match( '/%[a-f0-9]{2}/i', $filtered, $match ) ) {
		$filtered = str_replace( $match[0], '', $filtered );
		$found    = true;
	}
	if ( $found ) {
		$filtered = trim( (string) preg_replace( '/ +/', ' ', $filtered ) );
	}

	return $filtered;
}

// Salt_Manager's constructor registers its cron and admin hooks, which mean
// nothing here. Kept last in the file, because tests/test-hook-signatures.php
// reads each hook registration call in includes/ up to the next closing
// parenthesis and semicolon, and these two are definitions.
function add_action( ...$args ) {
	return true;
}

function add_filter( ...$args ) {
	return true;
}
