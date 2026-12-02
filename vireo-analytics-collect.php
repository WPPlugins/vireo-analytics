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

/** The most an order beacon may claim, for the total and for one unit price. */
defined( 'VIREO_ORDER_MAX_AMOUNT' ) || define( 'VIREO_ORDER_MAX_AMOUNT', 1000000.0 );

/** ISO 4217 codes in use. An order beacon's currency has to be one of them. */
defined( 'VIREO_ISO_CURRENCIES' ) || define( 'VIREO_ISO_CURRENCIES', [
	'AED', 'AFN', 'ALL', 'AMD', 'ANG', 'AOA', 'ARS', 'AUD', 'AWG', 'AZN', 'BAM', 'BBD', 'BDT', 'BGN', 'BHD', 'BIF', 'BMD', 'BND', 'BOB', 'BRL', 'BSD', 'BTN', 'BWP', 'BYN', 'BZD',
	'CAD', 'CDF', 'CHF', 'CLP', 'CNY', 'COP', 'CRC', 'CUP', 'CVE', 'CZK', 'DJF', 'DKK', 'DOP', 'DZD', 'EGP', 'ERN', 'ETB', 'EUR', 'FJD', 'FKP', 'GBP', 'GEL', 'GHS', 'GIP', 'GMD',
	'GNF', 'GTQ', 'GYD', 'HKD', 'HNL', 'HTG', 'HUF', 'IDR', 'ILS', 'INR', 'IQD', 'IRR', 'ISK', 'JMD', 'JOD', 'JPY', 'KES', 'KGS', 'KHR', 'KMF', 'KPW', 'KRW', 'KWD', 'KYD', 'KZT',
	'LAK', 'LBP', 'LKR', 'LRD', 'LSL', 'LYD', 'MAD', 'MDL', 'MGA', 'MKD', 'MMK', 'MNT', 'MOP', 'MRU', 'MUR', 'MVR', 'MWK', 'MXN', 'MYR', 'MZN', 'NAD', 'NGN', 'NIO', 'NOK', 'NPR',
	'NZD', 'OMR', 'PAB', 'PEN', 'PGK', 'PHP', 'PKR', 'PLN', 'PYG', 'QAR', 'RON', 'RSD', 'RUB', 'RWF', 'SAR', 'SBD', 'SCR', 'SDG', 'SEK', 'SGD', 'SHP', 'SLE', 'SOS', 'SRD', 'SSP',
	'STN', 'SVC', 'SYP', 'SZL', 'THB', 'TJS', 'TMT', 'TND', 'TOP', 'TRY', 'TTD', 'TWD', 'TZS', 'UAH', 'UGX', 'USD', 'UYU', 'UZS', 'VES', 'VND', 'VUV', 'WST', 'XAF', 'XCD', 'XOF',
	'XPF', 'YER', 'ZAR', 'ZMW', 'ZWG',
] );

/**
 * Main entry point. Bound to the admin-ajax action by vireo-analytics.php.
 */
function vireo_collect_request(): void {
	// A beacon naming a connected site. The key has to be one we issued and
	// the request Origin has to be that site's registered address; either
	// failing is a 403, like a stranger's origin below. From here on, every
	// table name and the buffer directory resolve to that site, which is how
	// its visits stay out of this site's numbers and vice versa.
	// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended -- public tracker beacon, see below.
	$vireo_site_key = isset( $_POST['site'] ) ? (string) $_POST['site'] : ( isset( $_GET['site'] ) ? (string) $_GET['site'] : '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared against a hex key by a strict regex, never stored
	$vireo_site_key = strtolower( trim( (string) preg_replace( '/[^A-Za-z0-9]/', '', $vireo_site_key ) ) );
	$vireo_site     = null;
	if ( '' !== $vireo_site_key ) {
		$vireo_site = \VireoAnalytics\Sites::find_by_key( $vireo_site_key );
		if ( null === $vireo_site || ! \VireoAnalytics\Sites::request_matches( $_SERVER, $vireo_site ) ) {
			vireo_respond( 403 );
			return;
		}
		\VireoAnalytics\Sites::switch_to( (int) $vireo_site['id'] );
		\VireoAnalytics\Headless::set_response_origin( (string) $vireo_site['origin'] );
		if ( \VireoAnalytics\Sites::KIND_SHOPIFY === $vireo_site['kind'] ) {
			// The pixel's sandbox has no origin a header could name.
			\VireoAnalytics\Headless::allow_any_origin();
		}
	} else {
		// Where did this come from? A beacon from the site's own pages carries no
		// Origin header, or one naming this host, and is handled as it always was.
		// One from the configured headless front end gets CORS headers and its
		// origin travels with the hit. Any other origin is refused: a stranger's
		// page has no business recording pageviews here.
		$vireo_request = \VireoAnalytics\Headless::classify_request(
			$_SERVER,
			\VireoAnalytics\Headless::allowed_origins(),
			\VireoAnalytics\Headless::own_hosts( $_SERVER )
		);
		if ( 'refused' === $vireo_request['kind'] ) {
			vireo_respond( 403 );
			return;
		}
		\VireoAnalytics\Headless::set_response_origin( $vireo_request['origin'] );
	}

	// CORS preflight. The beacon is a form-encoded POST and never triggers
	// one, but a front end that adds a header will, and an unanswered
	// preflight loses every pageview after it.
	if ( 'OPTIONS' === vireo_request_method() ) {
		vireo_respond( 204 );
		return;
	}

	// DoS guard: reject oversized request bodies before any parsing.
	// A legitimate beacon is well under 1 KB; 4 KB is 4x headroom.
	$content_length = isset( $_SERVER['CONTENT_LENGTH'] )
		? (int) sanitize_text_field( wp_unslash( (string) $_SERVER['CONTENT_LENGTH'] ) )
		: 0;
	// A chunked body carries no Content-Length, so it is refused outright; a
	// beacon is always sent with a known length.
	if ( $content_length > 4096 || isset( $_SERVER['HTTP_TRANSFER_ENCODING'] ) ) {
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
	// `path` is handled separately below. sanitize_text_field() deletes
	// percent-encoded octets, and a browser sends REQUEST_URI encoded, so
	// running it here turned /caf%C3%A9/ into /caf/ and a Japanese slug into
	// bare slashes. Validation still happens on the encoded form.
	$allowed = [ 'kind', 'post_id', 'nv', 'up', 'referrer', 'test', 'name', 'value', 'nojs', 'lcp', 'cls', 'inp', 'seconds', 'n', 'label', 'ck', 'tb', 'order_id', 'total', 'currency', 'utm_source', 'utm_medium', 'utm_campaign', 'ref' ];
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

	// Raw, still-encoded path. Control characters are stripped before anything
	// else looks at it; the decode happens only after validation has passed.
	$raw_path = '';
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- public tracker beacon, see comment above.
	if ( isset( $_POST['path'] ) ) {
		$raw_path = wp_unslash( (string) $_POST['path'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public tracker beacon.
	} elseif ( isset( $_GET['path'] ) ) {
		$raw_path = wp_unslash( (string) $_GET['path'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	}
	$raw_path = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $raw_path );
	if ( '' !== $raw_path ) {
		$params['path'] = $raw_path;
	}

	// A click's destination is a path like `path`, and gets the same treatment.
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- public tracker beacon, see comment above.
	if ( isset( $_POST['target'] ) ) {
		$params['target'] = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', wp_unslash( (string) $_POST['target'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public tracker beacon.
	} elseif ( isset( $_GET['target'] ) ) {
		$params['target'] = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', wp_unslash( (string) $_GET['target'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	}

	// An order beacon's line items travel as JSON, which sanitize_text_field()
	// would mangle. Kept raw, minus control characters, and decoded only once
	// the beacon has passed every check below.
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- public tracker beacon, see comment above.
	if ( isset( $_POST['items'] ) ) {
		$params['items'] = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', wp_unslash( (string) $_POST['items'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- decoded and validated field by field in vireo_collect_order()
	}

	if ( empty( $params ) ) {
		vireo_respond( 400 );
		return;
	}

	// Per-IP rate limit. Silent-200 on overage so attackers don't learn the
	// threshold. Tune via `vireo_beacon_rate_limit_per_minute` (default 60/min).
	// Before the test ping below, which scans the data directory and reads the
	// salts, so a flood of pings is throttled like any other request.
	$ip = vireo_get_client_ip();
	if ( function_exists( 'vireo_beacon_rate_limit_ok' ) && ! vireo_beacon_rate_limit_ok( $ip ) ) {
		vireo_respond( 200 );
		return;
	}

	// Test ping from the admin diagnostic, and from Endpoint_Installer::verify().
	//
	// It deliberately exercises the two things that can fail on the SHORTINIT
	// path but not under full WordPress: rotating the visitor salt, and writing
	// to the buffer directory. A ping that short-circuits before those would
	// report a healthy endpoint while real beacons fatalled, which is exactly
	// how a missing pluggable.php function went unnoticed.
	if ( isset( $params['test'] ) ) {
		$healthy = \VireoAnalytics\Collector::test_writable();
		try {
			$salts   = \VireoAnalytics\Salt_Manager::instance()->get_salts();
			$healthy = $healthy && '' !== (string) ( $salts['current'] ?? '' );
		} catch ( \Throwable $e ) {
			$healthy = false;
		}
		vireo_respond( $healthy ? 204 : 500 );
		return;
	}

	$kind = isset( $params['kind'] ) ? (string) $params['kind'] : 'pageview';

	// The Shopify pixel sends pageviews and orders, nothing else. Clicks,
	// events, time or vitals under a store's public key, which a sandboxed
	// page anywhere can send with Origin "null", would be rows no limit here
	// bounds, so they are refused.
	if ( null !== $vireo_site && \VireoAnalytics\Sites::KIND_SHOPIFY === $vireo_site['kind'] && ! in_array( $kind, [ 'pageview', 'order' ], true ) ) {
		vireo_respond( 400 );
		return;
	}

	$ua   = isset( $_SERVER['HTTP_USER_AGENT'] )
		? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_USER_AGENT'] ) )
		: '';

	// Do Not Track / Global Privacy Control. The tracker isn't emitted for these
	// visitors in the first place; this is the backstop for a beacon that
	// reaches us anyway (a cached page served before the header was set, or a
	// hand-rolled request). Silent 200 — an opted-out visitor is not an error.
	if ( vireo_visitor_opted_out( $_SERVER ) ) {
		vireo_respond( 200 );
		return;
	}

	// Bot + salt guards are shared by both pageview + event paths.
	//
	// The rejection stays here. The counting moved to
	// Script_Loader::record_bot_request, which runs on the page request itself.
	// A crawler that executes JavaScript has already been counted there by the
	// time its beacon arrives, so tallying it again here counted one visit
	// twice, and did it only for the minority of agents that render at all.
	// The AI visibility scan's own requests, which carry a per-scan token.
	// Dropped before the bot check so a connected site's bot tally and the
	// no-JS pixel path both leave them out.
	if ( \VireoAnalytics\Bot_Filter::is_scan_request( $_SERVER ) ) {
		if ( ! empty( $params['nojs'] ) ) {
			vireo_respond_pixel();
			return;
		}
		vireo_respond( 200 );
		return;
	}

	$bot_category = \VireoAnalytics\Bot_Filter::classify( $ua, $_SERVER );
	if ( '' !== $bot_category ) {
		// A connected site has no page request on this server to count the
		// crawler on, so the beacon is the only place it can be seen at all.
		// Only the ones that run scripts get this far, which the dashboard's
		// wording for connected sites allows for.
		if ( null !== $vireo_site ) {
			\VireoAnalytics\Collector::append_bot(
				[
					'ts'       => time(),
					'category' => $bot_category,
				]
			);
		}
		if ( ! empty( $params['nojs'] ) ) {
			vireo_respond_pixel();
			return;
		}
		vireo_respond( 200 );
		return;
	}

	// Exclusion rules, read live from settings. The tracker runs inside
	// admin-ajax (WordPress is loaded), so there is no need for an on-disk
	// compiled copy — the option read is already in cache by this point.
	//
	// The IP check sits above every dispatch: an address the site owner has
	// excluded should be excluded from everything it sends, not only from
	// pageviews. Vitals used to be dispatched before this ran, so an excluded
	// office machine still shaped the site's Core Web Vitals.
	$settings       = vireo_get_settings();
	$excluded_ips   = vireo_parse_lines( (string) ( $settings['excluded_ips'] ?? '' ) );
	$excluded_paths = vireo_parse_lines( (string) ( $settings['excluded_paths'] ?? '' ) );

	if ( '' !== $ip && ! empty( $excluded_ips ) && vireo_ip_matches_rules( $ip, $excluded_ips ) ) {
		vireo_respond( 200 );
		return;
	}

	$excluded_agents = vireo_parse_lines( (string) ( $settings['excluded_user_agents'] ?? '' ) );
	if ( ! empty( $excluded_agents ) && vireo_user_agent_matches_rules( $ua, $excluded_agents ) ) {
		vireo_respond( 200 );
		return;
	}

	$excluded_languages = vireo_parse_lines( (string) ( $settings['excluded_languages'] ?? '' ) );
	if ( ! empty( $excluded_languages ) && isset( $_SERVER['HTTP_ACCEPT_LANGUAGE'] )
		&& vireo_language_matches_rules( sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ), $excluded_languages ) ) {
		vireo_respond( 200 );
		return;
	}

	if ( null !== $vireo_site ) {
		\VireoAnalytics\Sites::record_hit( (int) $vireo_site['id'], (string) ( $params['tb'] ?? '' ) );
	}

	if ( 'event' === $kind ) {
		vireo_collect_event( $params, $ua, $ip, null !== $vireo_site );
		return;
	}

	// An order from a connected store. Nothing here stores it: the beacon is
	// handed to whatever add-on listens, and this plugin's answer is the same
	// 204 whether or not anything did. This site's own pages never send one.
	if ( 'order' === $kind ) {
		if ( null === $vireo_site ) {
			vireo_respond( 400 );
			return;
		}
		vireo_collect_order( $params, $vireo_site, vireo_collect_visitor_hash( $ip, $ua ), $ip );
		return;
	}

	$path = isset( $params['path'] ) ? substr( (string) $params['path'], 0, 500 ) : '';

	if ( '' !== $path && ! empty( $excluded_paths ) && vireo_path_matches_rules( $path, $excluded_paths ) ) {
		vireo_respond( 200 );
		return;
	}

	// Same normalisation for both kinds. Vitals used to keep the encoded form
	// while pageviews were decoded, so /caf%C3%A9/ was stored twice in two
	// spellings and the per-page speed table never lined up with the pages
	// table it is meant to explain.
	$path = vireo_normalize_request_path( $path );

	if ( '' === $path ) {
		vireo_respond( 400 );
		return;
	}

	// A Shopify store's pixel cannot be told from a forger by its origin, so
	// its paths are held to the shapes a storefront has.
	if ( null !== $vireo_site && \VireoAnalytics\Sites::KIND_SHOPIFY === $vireo_site['kind'] ) {
		$path = \VireoAnalytics\Sites::storefront_path( $path );
	}

	if ( 'vitals' === $kind ) {
		vireo_collect_vitals( $params, $path, vireo_collect_visitor_hash( $ip, $ua ) );
		return;
	}

	if ( 'click' === $kind ) {
		vireo_collect_click( $params, $path );
		return;
	}

	if ( 'time' === $kind ) {
		vireo_collect_time( $params, $path, vireo_collect_visitor_hash( $ip, $ua ), $ua );
		return;
	}

	// A connected site's pages are not posts here; the aggregator drops the
	// id again regardless.
	$post_id  = isset( $params['post_id'] ) && null === $vireo_site ? (int) $params['post_id'] : 0;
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

	// With "Shorten IP addresses" on, the buffer only ever holds the shortened
	// address. The datacentre check needs the whole one, so it is answered
	// here, in memory, and only the verdict waits in the buffer.
	$shorten    = vireo_shorten_ip_enabled();
	$datacenter = '';
	if ( $shorten && ! empty( $settings['datacenter_filter'] ) ) {
		$datacenter = \VireoAnalytics\Datacenter_Ranges::contains( $ip ) ? 1 : 0;
	}

	$ok = \VireoAnalytics\Collector::append_pageview(
		[
			'ts'              => time(),
			'path'            => $path,
			'post_id'         => $post_id,
			'new_visitor'     => $new_visitor,
			'unique_pageview' => $unique_pageview,
			'referrer'        => $referrer,
			'ua'              => $ua,
			'ip'              => $shorten ? vireo_shorten_ip( $ip ) : $ip,
			'visitor_hash'    => $visitor_hash,
			// Ask the host before we ask MaxMind. Cloudflare and friends already
			// know the country and tell us for free.
			'country'         => \VireoAnalytics\Geo_Lookup::country_from_headers( $_SERVER ),
			// Which front end sent it; '' for this site's own pages.
			'site'            => \VireoAnalytics\Headless::response_origin(),
			'datacenter'      => $datacenter,
		]
	);

	// Goal matching (Pro). Rules file is written by the admin; if it doesn't
	// exist or is empty the branch is a single isset check per request. Goals
	// are this site's, so a connected site's pages never match them.
	if ( null === $vireo_site ) {
		vireo_match_goals( [ 'kind' => 'page', 'ts' => time(), 'visitor_hash' => $visitor_hash, 'path' => $path ] );
	} elseif ( $ok && has_action( \VireoAnalytics\Sites::PAGEVIEW_ACTION ) ) {
		// An add-on may want the visit as it arrived, with the campaign tags
		// the page carried, to answer later where a buyer first came from.
		// Nothing listens on the fast endpoint, so this costs it one check.
		$utm = [];
		foreach ( [ 'utm_source', 'utm_medium', 'utm_campaign' ] as $tag ) {
			if ( isset( $params[ $tag ] ) && '' !== $params[ $tag ] ) {
				$utm[ substr( $tag, 4 ) ] = substr( (string) $params[ $tag ], 0, 100 );
			}
		}
		// The page on this WordPress site the visitor clicked through from,
		// when the link was marked; a path or nothing.
		$ref_path = isset( $params['ref'] ) ? substr( (string) $params['ref'], 0, 200 ) : '';
		if ( '' !== $ref_path && ( '/' !== $ref_path[0] || 1 === preg_match( '/\s|\.\./', $ref_path ) ) ) {
			$ref_path = '';
		}
		do_action(
			\VireoAnalytics\Sites::PAGEVIEW_ACTION,
			[
				'ts'           => time(),
				'path'         => $path,
				'referrer'     => $referrer,
				'ref_path'     => $ref_path,
				'visitor_hash' => $visitor_hash,
				'utm'          => $utm,
			],
			$vireo_site
		);
	}

	// The no-JS fallback arrives as an <img>, so answer it with a real image
	// rather than an empty 204.
	if ( ! empty( $params['nojs'] ) ) {
		vireo_respond_pixel();
		return;
	}

	vireo_respond( $ok ? 204 : 500 );
}

/**
 * Handle `kind=event` — custom event ingestion.
 *
 * @param array<string, mixed> $params
 */
function vireo_collect_event( array $params, string $ua, string $ip, bool $connected = false ): void {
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
			'site'         => \VireoAnalytics\Headless::response_origin(),
		]
	);

	if ( ! $connected ) {
		vireo_match_goals( [ 'kind' => 'event', 'ts' => time(), 'visitor_hash' => $visitor_hash, 'name' => $name ] );
	}

	vireo_respond( $ok ? 204 : 500 );
}

/**
 * Handle `kind=order` — a completed checkout on a connected store.
 *
 * Every field is reduced to a safe shape here, then handed to the
 * `vireo_connected_order` action. This plugin keeps none of it: a free install
 * answers 204 and that is the end of the order. The visitor hash travels with
 * it so a listener can attribute the order to the visit that led to it the
 * same way it would on this site, without a cookie.
 *
 * @param array<string, mixed>                 $params
 * @param array{id:int,kind:string,origin:string} $site
 */
function vireo_collect_order( array $params, array $site, string $visitor_hash, string $ip = '' ): void {
	// Store order ids are integers, sometimes sent inside a longer id string;
	// the digits are what identify the order. Bounded so it fits a bigint.
	$order_id = (string) preg_replace( '/\D/', '', (string) ( $params['order_id'] ?? '' ) );
	$order_id = ltrim( substr( $order_id, 0, 18 ), '0' );
	if ( '' === $order_id ) {
		vireo_respond( 400 );
		return;
	}

	// The key is public, so a forged order is possible; the limits bound what
	// one can do. Orders per address per store a minute, a currency that
	// exists, and amounts no real order reaches.
	if ( function_exists( 'vireo_order_rate_limit_ok' ) && ! vireo_order_rate_limit_ok( (string) ( $site['key'] ?? '' ), $ip ) ) {
		vireo_respond( 204 );
		return;
	}

	$total    = min( VIREO_ORDER_MAX_AMOUNT, max( 0.0, (float) ( $params['total'] ?? 0 ) ) );
	$currency = strtoupper( (string) preg_replace( '/[^A-Za-z]/', '', (string) ( $params['currency'] ?? '' ) ) );
	$currency = in_array( $currency, VIREO_ISO_CURRENCIES, true ) ? $currency : '';

	// Line items: id, quantity, title and unit price, nothing else, and only
	// so many. A forged beacon can invent items; the cap bounds the cost.
	$items = [];
	if ( isset( $params['items'] ) && strlen( (string) $params['items'] ) <= 4000 ) {
		$decoded = json_decode( (string) $params['items'], true );
		foreach ( is_array( $decoded ) ? array_slice( $decoded, 0, 40 ) : [] as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$items[] = [
				'id'    => (string) preg_replace( '/\D/', '', (string) ( $item['id'] ?? '' ) ),
				'qty'   => max( 1, min( 1000, (int) ( $item['q'] ?? 1 ) ) ),
				'title' => substr( sanitize_text_field( (string) ( $item['t'] ?? '' ) ), 0, 100 ),
				'price' => min( VIREO_ORDER_MAX_AMOUNT, max( 0.0, (float) ( $item['p'] ?? 0 ) ) ),
			];
		}
	}

	do_action(
		\VireoAnalytics\Sites::ORDER_ACTION,
		[
			'ts'           => time(),
			'order_id'     => $order_id,
			'total'        => $total,
			'currency'     => $currency,
			'items'        => $items,
			'visitor_hash' => $visitor_hash,
		],
		$site
	);

	vireo_respond( 204 );
}

/**
 * Handle `kind=click` — one click on an internal link or a button.
 *
 * Only the page, the destination path (links) or the label (buttons) and the
 * label are kept. A query string or fragment is cut from the destination, and a
 * label that looks like an email address is dropped, so nothing a visitor typed
 * or an account page printed about them reaches the table.
 *
 * @param array<string, mixed> $params
 */
function vireo_collect_click( array $params, string $page ): void {
	$ck = (string) ( $params['ck'] ?? '' );
	if ( ! in_array( $ck, [ 'link', 'button' ], true ) ) {
		vireo_respond( 400 );
		return;
	}

	$settings = vireo_get_settings();
	if ( empty( $settings['auto_event_clicks'] ) ) {
		vireo_respond( 204 );
		return;
	}

	$page  = substr( $page, 0, strcspn( $page, '?#' ) );
	$label = vireo_clean_click_label( (string) ( $params['label'] ?? '' ) );

	if ( 'link' === $ck ) {
		$raw    = (string) ( $params['target'] ?? '' );
		$cut    = strcspn( $raw, '?#' );
		$target = vireo_normalize_request_path( substr( $raw, 0, $cut ) );
	} else {
		$target = mb_strtolower( $label );
	}

	if ( '' === $page || '' === $target || ( 'button' === $ck && '' === $label ) ) {
		vireo_respond( 400 );
		return;
	}

	$ok = \VireoAnalytics\Collector::append_click(
		[
			'ts'     => time(),
			'page'   => $page,
			'target' => $target,
			'label'  => $label,
			'kind'   => $ck,
		]
	);

	vireo_respond( $ok ? 204 : 500 );
}

function vireo_clean_click_label( string $raw ): string {
	$label = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $raw ) );
	$label = trim( (string) preg_replace( '/\s+/u', ' ', $label ) );
	if ( 1 === preg_match( '/[^\s@]+@[^\s@]+\.[^\s@]+/', $label ) ) {
		return '';
	}
	if ( 1 === preg_match( '#^([a-z][a-z0-9+.-]*:|//|/)|://#i', $label ) ) {
		$label = substr( $label, 0, strcspn( $label, '?#' ) );
	}
	return mb_substr( $label, 0, 100 );
}

/**
 * Validate and normalise a request path from a beacon.
 *
 * Returns '' for anything that is not a plausible path, so callers answer 400.
 *
 * Validation happens on the encoded form, because that is what a browser
 * sends and what FILTER_VALIDATE_URL understands. Decoding comes after, and
 * the control-character strip is repeated afterwards because %00 and friends
 * only become characters at that point. Traversal is re-checked for the same
 * reason: %2e%2e%2f looks like an ordinary path until it is decoded.
 */
function vireo_normalize_request_path( string $raw ): string {
	if ( '' === $raw || false === filter_var( "https://localhost{$raw}", FILTER_VALIDATE_URL, FILTER_FLAG_PATH_REQUIRED ) ) {
		return '';
	}

	$path = rawurldecode( $raw );
	$path = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $path );
	$path = sanitize_text_field( $path );

	if ( '' === $path || '/' !== $path[0] ) {
		return '';
	}

	if ( false !== strpos( $path, '../' ) || false !== strpos( $path, '..\\' ) ) {
		return '';
	}

	return substr( $path, 0, 500 );
}

/**
 * Handle `kind=vitals` — one Core Web Vitals sample for a page.
 *
 * Page speed is a property of the page, not of the person who happened to load
 * it, so nothing stored ties a sample to anyone. The visitor hash travels in
 * the buffer only, so the aggregator can drop samples from a hit it filtered
 * as a bot, the same way it holds time on page to a counted pageview.
 * Every value is clamped rather than trusted: the worst a forged beacon can do
 * is drag one page's percentile around.
 *
 * @param array<string, mixed> $params
 */
function vireo_collect_vitals( array $params, string $path, string $visitor_hash ): void {
	// Already validated, decoded and traversal-checked by the caller, the same
	// way a pageview's path is. Whitespace is stripped on top: it cannot appear
	// in a path a browser requested, and every distinct string here becomes
	// several rows in Pro's per-page table, so a forged beacon should not be
	// able to invent pages freely. The rate limiter caps the volume; this caps
	// the variety.
	$path = (string) preg_replace( '/\s+/', '', $path );

	if ( '' === $path || '/' !== $path[0] ) {
		vireo_respond( 400 );
		return;
	}

	// Upper bounds are where the histogram tops out anyway, so anything beyond
	// them is already indistinguishable from "very bad".
	$lcp = min( 60000, max( 0, (int) ( $params['lcp'] ?? 0 ) ) );
	$inp = min( 60000, max( 0, (int) ( $params['inp'] ?? 0 ) ) );
	$cls = min( 10000, max( 0, (int) ( $params['cls'] ?? 0 ) ) );

	if ( 0 === $lcp && 0 === $inp && 0 === $cls ) {
		vireo_respond( 204 );
		return;
	}

	$ok = \VireoAnalytics\Collector::append_vitals(
		[
			'ts'           => time(),
			'path'         => $path,
			'lcp'          => $lcp,
			'cls'          => $cls,
			'inp'          => $inp,
			'site'         => \VireoAnalytics\Headless::response_origin(),
			'visitor_hash' => $visitor_hash,
		]
	);

	vireo_respond( $ok ? 204 : 500 );
}

/**
 * Handle `kind=time` — active seconds on a page, reported as the reader hides
 * or leaves it.
 *
 * Clamped rather than trusted. The visitor hash travels with it so the
 * aggregator can hold the report to a pageview it actually counted, and a
 * report without one has nothing to be held to, so it is dropped here.
 *
 * @param array<string, mixed> $params
 */
function vireo_collect_time( array $params, string $path, string $visitor_hash, string $ua = '' ): void {
	$seconds = min( \VireoAnalytics\Collector::MAX_VIEW_SECONDS, max( 0, (int) ( $params['seconds'] ?? 0 ) ) );

	if ( 0 === $seconds || '' === $visitor_hash ) {
		vireo_respond( 204 );
		return;
	}

	$ok = \VireoAnalytics\Collector::append_time(
		[
			'ts'           => time(),
			'path'         => $path,
			'seconds'      => $seconds,
			'first'        => '1' === (string) ( $params['n'] ?? '' ),
			'visitor_hash' => $visitor_hash,
			'site'         => \VireoAnalytics\Headless::response_origin(),
			'ua'           => $ua,
		]
	);

	vireo_respond( $ok ? 204 : 500 );
}

/**
 * Compute the visitor hash from the current rotating salt, read from the DB
 * option via Salt_Manager (minted a day ahead, so this normally only reads).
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

/** The HTTP method of the request in flight, upper-cased. */
function vireo_request_method(): string {
	return isset( $_SERVER['REQUEST_METHOD'] )
		? strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) )
		: '';
}

/**
 * Emit response headers + status and terminate. Never writes a body.
 */
function vireo_respond( int $status ): void {
	status_header( (int) $status );
	nocache_headers();
	header( 'X-Robots-Tag: noindex, nofollow' );
	header( 'Tk: N' ); // W3C Do Not Track signal.
	\VireoAnalytics\Headless::send_cors_headers( 'OPTIONS' === vireo_request_method() );
	// Deliberately not wp_die(). Outside an ajax request it falls through to
	// the default handler, which renders the full "WordPress > Error" page,
	// inline CSS and all, on every single beacon response. That is several KB
	// of HTML nobody reads, on the hot path.
	exit;
}

/**
 * Answer the no-JS pixel with a 1x1 transparent GIF and terminate.
 */
function vireo_respond_pixel(): void {
	status_header( 200 );
	nocache_headers();
	header( 'X-Robots-Tag: noindex, nofollow' );
	header( 'Tk: N' );
	\VireoAnalytics\Headless::send_cors_headers();
	header( 'Content-Type: image/gif' );
	echo base64_decode( 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- fixed binary GIF literal.
	exit;
}

endif; // function_exists guard.
