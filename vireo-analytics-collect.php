<?php
/**
 * Vireo Analytics — tracker endpoint handler.
 *
 * Routed via admin-ajax (`wp_ajax_vireo_collect` / `wp_ajax_nopriv_vireo_collect`).
 * Reads the rotating salt and exclusion rules from the database, then appends
 * a single row to the buffer for the aggregator to flush. Always responds 200
 * (or 204) with no body — never leaks bot/exclude signal back to the client.
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'vireo_collect_request' ) ) :

/**
 * Main entry point. Bound to the admin-ajax action by vireo-analytics.php.
 */
function vireo_collect_request(): void {
	// DoS guard: reject oversized request bodies before any parsing.
	// A legitimate beacon is well under 1 KB; 4 KB is 4x headroom.
	$content_length = isset( $_SERVER['CONTENT_LENGTH'] )
		? (int) sanitize_text_field( wp_unslash( (string) $_SERVER['CONTENT_LENGTH'] ) )
		: 0;
	if ( $content_length > 4096 ) {
		vireo_respond( 413 );
		return;
	}

	// Build a merged params map. AMP integrations send via GET; standard
	// beacons use POST. Whitelist keys so an attacker can't inflate $params.
	// Note: `kind` distinguishes pageview vs event — we route on it instead
	// of `action` because admin-ajax already consumes `action` for routing.
	//
	// Tracker beacons cannot ship a CSRF nonce (they are anonymous, fire
	// from cached HTML, and the site owner gets no signal benefit from one).
	// Each value is sanitized at first read before any further use.
	$allowed = [ 'kind', 'path', 'post_id', 'nv', 'up', 'referrer', 'test', 'name', 'value' ];
	$params  = [];
	foreach ( $allowed as $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- public tracker beacon, see comment above.
		if ( isset( $_POST[ $key ] ) ) {
			$params[ $key ] = sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public tracker beacon.
		} elseif ( isset( $_GET[ $key ] ) ) {
			$params[ $key ] = sanitize_text_field( wp_unslash( (string) $_GET[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
	}

	if ( empty( $params ) ) {
		vireo_respond( 400 );
		return;
	}

	// Test ping from the admin diagnostic — short-circuit to 204.
	if ( isset( $params['test'] ) ) {
		vireo_respond( 204 );
		return;
	}

	$kind = isset( $params['kind'] ) ? (string) $params['kind'] : 'pageview';
	$ua   = isset( $_SERVER['HTTP_USER_AGENT'] )
		? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_USER_AGENT'] ) )
		: '';
	$ip   = vireo_get_client_ip();

	// Do Not Track / Global Privacy Control. The tracker isn't emitted for these
	// visitors in the first place; this is the backstop for a beacon that
	// reaches us anyway (a cached page served before the header was set, or a
	// hand-rolled request). Silent 200 — an opted-out visitor is not an error.
	if ( vireo_visitor_opted_out( $_SERVER ) ) {
		vireo_respond( 200 );
		return;
	}

	// Bot + salt guards are shared by both pageview + event paths.
	if ( \VireoAnalytics\Bot_Filter::is_bot_request( $ua, $_SERVER ) ) {
		vireo_respond( 200 );
		return;
	}

	// Per-IP rate limit. Silent-200 on overage so attackers don't learn the
	// threshold. Tune via `vireo_beacon_rate_limit_per_minute` (default 60/min).
	if ( function_exists( 'vireo_beacon_rate_limit_ok' ) && ! vireo_beacon_rate_limit_ok( $ip ) ) {
		vireo_respond( 200 );
		return;
	}

	if ( 'event' === $kind ) {
		vireo_collect_event( $params, $ua, $ip );
		return;
	}

	$path = isset( $params['path'] ) ? substr( (string) $params['path'], 0, 500 ) : '';

	// Exclusion rules, read live from settings. The tracker runs inside
	// admin-ajax (WordPress is loaded), so there is no need for an on-disk
	// compiled copy — the option read is already in cache by this point.
	$settings       = vireo_get_settings();
	$excluded_ips   = vireo_parse_lines( (string) ( $settings['excluded_ips'] ?? '' ) );
	$excluded_paths = vireo_parse_lines( (string) ( $settings['excluded_paths'] ?? '' ) );
	if ( '' !== $ip && ! empty( $excluded_ips ) && vireo_ip_matches_rules( $ip, $excluded_ips ) ) {
		vireo_respond( 200 );
		return;
	}
	if ( '' !== $path && ! empty( $excluded_paths ) && vireo_path_matches_rules( $path, $excluded_paths ) ) {
		vireo_respond( 200 );
		return;
	}

	// Validate required fields. `path` is mandatory; everything else has a
	// sensible default.
	if ( '' === $path || false === filter_var( "https://localhost{$path}", FILTER_VALIDATE_URL, FILTER_FLAG_PATH_REQUIRED ) ) {
		vireo_respond( 400 );
		return;
	}

	$post_id  = isset( $params['post_id'] ) ? (int) $params['post_id'] : 0;
	$referrer = isset( $params['referrer'] )
		? (string) filter_var( trim( (string) $params['referrer'] ), FILTER_VALIDATE_URL )
		: '';
	if ( false === $referrer ) {
		$referrer = '';
	}

	// Uniqueness hint from the client — retained for diagnostics but ignored
	// when we have a valid visitor_hash. Server-side hash is the source of
	// truth; the hints are only used if the salt is unavailable.
	$new_visitor     = ! empty( $params['nv'] );
	$unique_pageview = ! empty( $params['up'] );

	$visitor_hash = vireo_collect_visitor_hash( $ip, $ua );

	$ok = \VireoAnalytics\Collector::append_pageview(
		[
			'ts'              => time(),
			'path'            => $path,
			'post_id'         => $post_id,
			'new_visitor'     => $new_visitor,
			'unique_pageview' => $unique_pageview,
			'referrer'        => $referrer,
			'ua'              => $ua,
			'ip'              => $ip,
			'visitor_hash'    => $visitor_hash,
			// Ask the host before we ask MaxMind. Cloudflare and friends already
			// know the country and tell us for free.
			'country'         => \VireoAnalytics\Geo_Lookup::country_from_headers( $_SERVER ),
		]
	);

	// Goal matching (Pro). Rules file is written by the admin; if it doesn't
	// exist or is empty the branch is a single isset check per request.
	vireo_match_goals( [ 'kind' => 'page', 'ts' => time(), 'visitor_hash' => $visitor_hash, 'path' => $path ] );

	vireo_respond( $ok ? 204 : 500 );
}

/**
 * Handle `kind=event` — custom event ingestion.
 *
 * @param array<string, mixed> $params
 */
function vireo_collect_event( array $params, string $ua, string $ip ): void {
	$raw_name = (string) ( $params['name'] ?? '' );
	// Sanitize to a-z0-9_- (case-folded) — same constraint as sanitize_key().
	$name = strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', $raw_name ) );
	$name = substr( $name, 0, 100 );
	if ( '' === $name ) {
		vireo_respond( 400 );
		return;
	}

	$value = substr( (string) ( $params['value'] ?? '' ), 0, 100 );
	// Strip control chars; visible printable only.
	$value = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $value );

	$visitor_hash = vireo_collect_visitor_hash( $ip, $ua );

	$ok = \VireoAnalytics\Collector::append_event(
		[
			'ts'           => time(),
			'name'         => $name,
			'value'        => $value,
			'visitor_hash' => $visitor_hash,
		]
	);

	vireo_match_goals( [ 'kind' => 'event', 'ts' => time(), 'visitor_hash' => $visitor_hash, 'name' => $name ] );

	vireo_respond( $ok ? 204 : 500 );
}

/**
 * Compute the visitor hash from the current rotating salt, read from the DB
 * option via Salt_Manager (which rotates lazily on first read of a new day).
 * Empty string when there's no IP to hash — the upserter treats that as "no
 * uniqueness signal".
 */
function vireo_collect_visitor_hash( string $ip, string $ua ): string {
	if ( '' === $ip ) {
		return '';
	}
	$bundle = \VireoAnalytics\Salt_Manager::instance()->get_salts();
	if ( empty( $bundle['current'] ) ) {
		return '';
	}
	return \VireoAnalytics\Salt_Manager::hash_with_salt( $ip, $ua, (string) $bundle['current'] );
}

/**
 * Emit response headers + status and terminate. Never writes a body.
 */
function vireo_respond( int $status ): void {
	status_header( (int) $status );
	nocache_headers();
	header( 'X-Robots-Tag: noindex, nofollow' );
	header( 'Tk: N' ); // W3C Do Not Track signal.
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $status is cast to int above; no string output
	wp_die( '', '', [ 'response' => (int) $status ] );
}

endif; // function_exists guard.
