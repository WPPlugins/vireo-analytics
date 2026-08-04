<?php
/**
 * Shared IP / path exclusion helpers.
 *
 * Pure-PHP utilities used by WP-side classes and the tracker handler.
 *
 * Bot detection lives in class-bot-filter.php.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Country-code to emoji flag. Takes a 2-letter ISO 3166-1 alpha-2 code and
 * returns the corresponding regional-indicator pair (e.g. "US" → "🇺🇸").
 * Empty / invalid codes return an empty string so callers can safely echo.
 */
function vireo_country_flag_emoji( string $code ): string {
	$code = strtoupper( trim( $code ) );
	if ( 2 !== strlen( $code ) || ! ctype_alpha( $code ) ) {
		return '';
	}
	// Regional indicator symbols live at U+1F1E6 (for 'A') through U+1F1FF ('Z').
	$offset = 0x1F1E6 - ord( 'A' );
	return mb_chr( ord( $code[0] ) + $offset, 'UTF-8' ) . mb_chr( ord( $code[1] ) + $offset, 'UTF-8' );
}

/**
 * Match an IP against a list of IPs or CIDR blocks.
 *
 * @param string   $ip    IPv4 or IPv6 address.
 * @param string[] $rules Array of exact IPs or CIDR strings (e.g. "1.2.3.0/24").
 */
function vireo_ip_matches_rules( string $ip, array $rules ): bool {
	if ( '' === $ip || empty( $rules ) ) {
		return false;
	}

	$ip_packed = @inet_pton( $ip );
	if ( false === $ip_packed ) {
		return false;
	}
	$ip_is_v6 = strlen( $ip_packed ) === 16;

	foreach ( $rules as $rule ) {
		$rule = trim( $rule );
		if ( '' === $rule ) {
			continue;
		}

		// Exact match fast path.
		if ( $rule === $ip ) {
			return true;
		}

		if ( false === strpos( $rule, '/' ) ) {
			continue;
		}

		[ $subnet, $bits ] = explode( '/', $rule, 2 );
		$bits              = (int) $bits;

		$subnet_packed = @inet_pton( $subnet );
		if ( false === $subnet_packed ) {
			continue;
		}

		$subnet_is_v6 = strlen( $subnet_packed ) === 16;
		if ( $subnet_is_v6 !== $ip_is_v6 ) {
			continue;
		}

		$max_bits = $ip_is_v6 ? 128 : 32;
		if ( $bits < 0 || $bits > $max_bits ) {
			continue;
		}

		$bytes = intdiv( $bits, 8 );
		$rem   = $bits % 8;

		if ( $bytes > 0 && substr( $ip_packed, 0, $bytes ) !== substr( $subnet_packed, 0, $bytes ) ) {
			continue;
		}
		if ( 0 === $rem ) {
			return true;
		}
		$mask        = chr( ( 0xFF << ( 8 - $rem ) ) & 0xFF );
		$ip_byte     = substr( $ip_packed, $bytes, 1 ) & $mask;
		$subnet_byte = substr( $subnet_packed, $bytes, 1 ) & $mask;
		if ( $ip_byte === $subnet_byte ) {
			return true;
		}
	}

	return false;
}

/**
 * Match a request path against a list of glob patterns.
 * Patterns support `*` (anything except slash) and `**` (anything).
 */
function vireo_path_matches_rules( string $path, array $rules ): bool {
	if ( '' === $path || empty( $rules ) ) {
		return false;
	}

	foreach ( $rules as $rule ) {
		$rule = trim( $rule );
		if ( '' === $rule ) {
			continue;
		}

		if ( $rule === $path ) {
			return true;
		}

		$regex    = '';
		$segments = preg_split( '/(\*\*|\*)/', $rule, -1, PREG_SPLIT_DELIM_CAPTURE );
		foreach ( (array) $segments as $seg ) {
			if ( '**' === $seg ) {
				$regex .= '.*';
			} elseif ( '*' === $seg ) {
				$regex .= '[^/]*';
			} else {
				$regex .= preg_quote( $seg, '~' );
			}
		}
		if ( preg_match( '~^' . $regex . '$~i', $path ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Parse a textarea value (one entry per line) into a trimmed array.
 * Ignores empty lines and '#'-prefixed comments.
 *
 * @return string[]
 */
function vireo_parse_lines( string $text ): array {
	if ( '' === $text ) {
		return [];
	}
	$lines = preg_split( '/\r\n|\r|\n/', $text );
	$out   = [];
	foreach ( (array) $lines as $line ) {
		$line = trim( $line );
		if ( '' !== $line && '#' !== $line[0] ) {
			$out[] = $line;
		}
	}
	return $out;
}

/**
 * Parsed exclusion settings, cached per-request. Only call inside WP context.
 *
 * @return array{ips: string[], paths: string[], exclude_logged_in_admins: bool}
 */
function vireo_get_exclusions(): array {
	static $cache = null;
	if ( null !== $cache ) {
		return $cache;
	}
	$settings = function_exists( 'vireo_get_settings' ) ? vireo_get_settings() : [];
	$cache    = [
		'ips'                      => vireo_parse_lines( (string) ( $settings['excluded_ips'] ?? '' ) ),
		'paths'                    => vireo_parse_lines( (string) ( $settings['excluded_paths'] ?? '' ) ),
		'exclude_logged_in_admins' => ! empty( $settings['exclude_logged_in_admins'] ),
	];
	return $cache;
}

/**
 * Strip `www.` prefix and return the host portion of a URL (or the value
 * itself if it already looks like a host). Case-folded to lowercase.
 *
 * NOT a full PSL implementation — we just drop `www.` and lowercase. This is
 * enough to collapse `www.google.com` and `google.com` into the same bucket
 * without shipping a 100KB suffix list. Different country TLDs (google.com vs
 * google.co.uk) stay separate on purpose: they usually represent different
 * Search Console properties and SEO work.
 */
function vireo_canonical_host( string $url_or_host ): string {
	$value = trim( $url_or_host );
	if ( '' === $value ) {
		return '';
	}
	if ( false !== strpos( $value, '/' ) ) {
		$host = wp_parse_url( $value, PHP_URL_HOST );
		if ( is_string( $host ) && '' !== $host ) {
			$value = $host;
		}
	}
	$value = strtolower( $value );
	if ( 0 === strpos( $value, 'www.' ) ) {
		$value = substr( $value, 4 );
	}
	return $value;
}

/**
 * Classify a referrer URL/host into a source bucket:
 *   - 'direct'   for empty referrers
 *   - 'search'   for known search engines
 *   - 'social'   for known social/link-aggregator hosts
 *   - 'referral' for anything else
 *
 * Free-tier port of the Pro live-tracker classifier — kept in sync with the
 * same host lists so the Overview top-referrers grouping matches what Pro
 * Live would show.
 *
 * @return array{type:string,label:string}
 */
function vireo_classify_source( string $referrer ): array {
	$referrer = trim( $referrer );
	if ( '' === $referrer ) {
		return [ 'type' => 'direct', 'label' => 'Direct' ];
	}

	$host = vireo_canonical_host( $referrer );
	if ( '' === $host ) {
		return [ 'type' => 'referral', 'label' => $referrer ];
	}

	// Search engines — match a small set of well-known prefixes, tolerant of
	// country TLDs (google.co.uk, bing.de, etc).
	$search_prefixes = [
		'google.', 'bing.', 'duckduckgo.', 'yahoo.', 'yandex.',
		'baidu.', 'ecosia.', 'brave.', 'startpage.', 'qwant.',
	];
	foreach ( $search_prefixes as $prefix ) {
		if ( 0 === strpos( $host, $prefix ) || false !== strpos( $host, '.' . $prefix ) ) {
			return [ 'type' => 'search', 'label' => $host ];
		}
	}

	$social_hosts = [
		'news.ycombinator.com', 'reddit.com', 'old.reddit.com', 'producthunt.com',
		'twitter.com', 'x.com', 't.co',
		'facebook.com', 'fb.com', 'linkedin.com', 'lnkd.in', 'bsky.app',
		'threads.net', 'instagram.com', 'tiktok.com',
		'pinterest.com', 'youtube.com', 'youtu.be',
	];
	foreach ( $social_hosts as $needle ) {
		if ( $host === $needle ) {
			return [ 'type' => 'social', 'label' => $host ];
		}
		$len = strlen( $needle );
		if ( strlen( $host ) > $len && substr( $host, -$len - 1 ) === '.' . $needle ) {
			return [ 'type' => 'social', 'label' => $host ];
		}
	}
	if ( false !== strpos( $host, 'mastodon' ) ) {
		return [ 'type' => 'social', 'label' => $host ];
	}

	return [ 'type' => 'referral', 'label' => $host ];
}

/**
 * Resolve the client's IP. Defaults to REMOTE_ADDR only.
 *
 * Sites sitting behind a trusted reverse proxy (Cloudflare, an nginx
 * front-end, a load balancer) should opt in to proxy-header trust:
 *
 *     add_filter( 'vireo_trust_proxy_headers', '__return_true' );
 *
 * Trusting these headers on a host that *isn't* behind a known proxy is
 * a vulnerability — any visitor can send CF-Connecting-IP / X-Forwarded-For
 * with an arbitrary value and impersonate any IP, bypassing exclusion
 * rules and skewing visitor uniqueness counts. The default is intentionally
 * the safe one even though it under-attributes on Cloudflare-fronted sites.
 */
function vireo_get_client_ip( ?array $headers = null ): string {
	$headers     = $headers ?? $_SERVER;
	$trust_proxy = (bool) apply_filters( 'vireo_trust_proxy_headers', false );

	if ( $trust_proxy ) {
		foreach ( [ 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP' ] as $key ) {
			if ( empty( $headers[ $key ] ) ) {
				continue;
			}
			// X-Forwarded-For may be a comma list; take the first valid IP.
			$candidates = array_map( 'trim', explode( ',', (string) $headers[ $key ] ) );
			foreach ( $candidates as $candidate ) {
				if ( filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
					return $candidate;
				}
			}
		}
	}

	$remote = isset( $headers['REMOTE_ADDR'] ) ? trim( (string) $headers['REMOTE_ADDR'] ) : '';
	return filter_var( $remote, FILTER_VALIDATE_IP ) ? $remote : '';
}

/**
 * Per-IP beacon rate limit check. Returns true if the request is within
 * budget, false if it should be rejected with 429.
 *
 * Default budget is 60 beacons per 60-second window per IP. Tune via the
 * `vireo_beacon_rate_limit_per_minute` filter. Zero or negative values disable
 * the limit. State is held in transients keyed off the IP — falls back
 * gracefully when the IP can't be resolved (no rate limit on those).
 *
 * Only runs when a persistent object cache is present, so transient state
 * lives in memory. Without one, `set_transient()` would write a row to
 * `wp_options` on every public beacon — high churn under heavy or abusive
 * traffic — so we skip the counter entirely rather than trade a DoS guard
 * for DB bloat. The oversized-body reject and bot filter still apply.
 *
 * @param string $ip Client IP, as returned by vireo_get_client_ip().
 */
function vireo_beacon_rate_limit_ok( string $ip ): bool {
	if ( '' === $ip ) {
		return true;
	}

	$budget = (int) apply_filters( 'vireo_beacon_rate_limit_per_minute', 60 );
	if ( $budget <= 0 ) {
		return true;
	}

	// Object cache is the cheapest counter when there is one. Transients are
	// deliberately NOT used as a fallback: without a persistent object cache they
	// land in the options table, and this runs on every public pageview.
	if ( wp_using_ext_object_cache() ) {
		$key   = 'vireo_rl_' . substr( hash( 'sha256', $ip ), 0, 32 );
		$count = (int) get_transient( $key );
		if ( $count >= $budget ) {
			return false;
		}
		set_transient( $key, $count + 1, MINUTE_IN_SECONDS );
		return true;
	}

	if ( function_exists( 'apcu_enabled' ) && apcu_enabled() ) {
		$key = 'vireo_rl_' . substr( hash( 'sha256', $ip ), 0, 32 ) . '_' . (int) floor( time() / MINUTE_IN_SECONDS );
		$new = apcu_inc( $key, 1, $ok, MINUTE_IN_SECONDS * 2 );
		return ! $ok || (int) $new <= $budget;
	}

	return vireo_beacon_rate_limit_file_ok( $ip, $budget );
}

/**
 * Rate limit without an object cache and without touching the database.
 *
 * Most WordPress installs have no Redis or Memcached, and the endpoint this
 * guards is unauthenticated and reachable by the whole internet, so "no object
 * cache" cannot mean "no limit" — that left the beacon floodable on the
 * majority of sites.
 *
 * Counters live in a fixed set of shard files inside the (deny-all) data dir.
 * Each shard holds one fixed minute window; when the window rolls over the file
 * is simply overwritten, so nothing grows without bound and nothing needs
 * pruning. Fails open: if the filesystem won't cooperate we let the request
 * through rather than dropping real traffic.
 */
function vireo_beacon_rate_limit_file_ok( string $ip, int $budget ): bool {
	$dir = function_exists( 'vireo_data_dir' ) ? vireo_data_dir() : '';
	if ( '' === $dir || ! is_dir( $dir ) ) {
		return true;
	}

	$hash   = hash( 'sha256', $ip );
	$window = (int) floor( time() / MINUTE_IN_SECONDS );
	$file   = $dir . '/rl-' . substr( $hash, 0, 2 ) . '.php';

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,Generic.PHP.NoSilencedErrors.Discouraged -- counter file; WP_Filesystem has no locking API
	$handle = @fopen( $file, 'c+' );
	if ( false === $handle ) {
		return true;
	}

	try {
		// phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- unlockable filesystem (NFS): fail open
		if ( ! @flock( $handle, LOCK_EX ) ) {
			return true;
		}

		$raw   = (string) stream_get_contents( $handle );
		$state = json_decode( $raw, true );

		if ( ! is_array( $state ) || (int) ( $state['w'] ?? -1 ) !== $window ) {
			$state = [
				'w' => $window,
				'c' => [],
			];
		}

		$key   = substr( $hash, 2, 12 );
		$count = (int) ( $state['c'][ $key ] ?? 0 ) + 1;

		if ( $count > $budget ) {
			return false;
		}

		$state['c'][ $key ] = $count;

		rewind( $handle );
		ftruncate( $handle, 0 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- writing through the handle we hold an exclusive flock on; WP_Filesystem cannot read-modify-write under a lock, and dropping the lock to use it would let two concurrent requests each read the same counter and lose an increment, which is the whole point of the rate limiter.
		fwrite( $handle, (string) wp_json_encode( $state ) );
		fflush( $handle );

		return true;
	} finally {
		// phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- best effort
		@flock( $handle, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );
	}
}
