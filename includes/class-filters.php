<?php
/**
 * Overview filter-chip state.
 *
 * Reads device/country/source from the request, normalizes them, and hands
 * dashboard queries a small set of SQL fragments + bind args they can slot
 * into their WHERE clauses without knowing the filter implementation.
 *
 * Only the cards whose aggregated table *has* the filter dimension honor the
 * filter — e.g. the geo_stats card honors `country`, the device_stats card
 * honors `device`. For the main chart + hero, we derive totals from whichever
 * dimension table carries the active filter (device_stats → device,
 * geo_stats → country, referrer_stats → source). With no filter, totals come
 * from the cheaper va_site_stats table as before.
 */

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class Filters {

	public const DEVICES = [ 'mobile', 'desktop', 'tablet' ];
	public const SOURCES = [ 'direct', 'search', 'social', 'referral' ];

	/** @var string device_type value ('' = any) */
	public string $device = '';

	/** @var string ISO-3166-1 alpha-2 uppercase ('' = any) */
	public string $country = '';

	/** @var string one of SOURCES ('' = any) */
	public string $source = '';

	/**
	 * Build filter state from the current request.
	 */
	public static function from_request(): self {
		$f = new self();

		// Segment filters are read-only view state; honor them only on a
		// trusted (nonce-stamped) request. See Dashboard::request_is_trusted().
		if ( ! Dashboard::request_is_trusted() ) {
			return $f;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified in Dashboard::request_is_trusted()
		if ( isset( $_GET['device'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified in Dashboard::request_is_trusted()
			$d = strtolower( sanitize_key( (string) $_GET['device'] ) );
			if ( in_array( $d, self::DEVICES, true ) ) {
				$f->device = $d;
			}
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified in Dashboard::request_is_trusted()
		if ( isset( $_GET['country'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified in Dashboard::request_is_trusted()
			$c = strtoupper( sanitize_key( (string) $_GET['country'] ) );
			if ( preg_match( '/^[A-Z]{2}$/', $c ) ) {
				$f->country = $c;
			}
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified in Dashboard::request_is_trusted()
		if ( isset( $_GET['source'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified in Dashboard::request_is_trusted()
			$s = strtolower( sanitize_key( (string) $_GET['source'] ) );
			if ( in_array( $s, self::SOURCES, true ) ) {
				$f->source = $s;
			}
		}

		return $f;
	}

	public function is_active(): bool {
		return '' !== $this->device || '' !== $this->country || '' !== $this->source;
	}

	/**
	 * Cache-key fragment so filtered queries don't collide with unfiltered ones.
	 */
	public function cache_fragment(): string {
		return 'f' . md5( $this->device . '|' . $this->country . '|' . $this->source );
	}

	/**
	 * Build a ?foo=bar query-arg array reflecting the active filters. Skips
	 * empty values so URLs stay clean.
	 *
	 * @return array<string,string>
	 */
	public function to_query_args(): array {
		$out = [];
		if ( '' !== $this->device )  { $out['device']  = $this->device; }
		if ( '' !== $this->country ) { $out['country'] = $this->country; }
		if ( '' !== $this->source )  { $out['source']  = $this->source; }
		return $out;
	}

	/**
	 * Classify a referrer host into one of the SOURCES buckets. Returns ''
	 * for unclassified (treated as 'referral' at the query layer).
	 */
	public static function classify_source( string $host ): string {
		if ( '' === $host ) {
			return 'direct';
		}
		$h = strtolower( $host );
		if ( preg_match( '~(^|\\.)(google|bing|yahoo|duckduckgo|baidu|yandex|ecosia|startpage|brave|qwant)\\.~', $h ) ) {
			return 'search';
		}
		if ( preg_match( '~(^|\\.)(facebook|instagram|twitter|x\\.com|t\\.co|linkedin|reddit|pinterest|tiktok|youtube|youtu\\.be|mastodon|threads|bsky|bluesky|fediverse|discord|slack|tumblr|vk|wechat|weibo)\\.~', $h ) ) {
			return 'social';
		}
		return 'referral';
	}

	/**
	 * Source-type SQL: returns a fragment + bind args that can be appended to
	 * a query against the va_referrer_stats x va_referrer_urls join to isolate
	 * a single source bucket. The caller is responsible for providing the
	 * `url` column alias (defaults to `u.url`).
	 *
	 * Returns [sql_fragment, bind_args[]]. Empty sql for no filter.
	 *
	 * @return array{0:string,1:array<int,string>}
	 */
	public function source_where( string $url_col = 'u.url' ): array {
		if ( '' === $this->source ) {
			return [ '', [] ];
		}
		// Mirror classify_source() in SQL. REGEXP is MySQL-portable and
		// sufficient for the small host allowlist we recognize.
		$search_re = '(^|\\\\.)((google|bing|yahoo|duckduckgo|baidu|yandex|ecosia|startpage|brave|qwant)\\\\.)';
		$social_re = '(^|\\\\.)((facebook|instagram|twitter|x|t|linkedin|reddit|pinterest|tiktok|youtube|youtu\\\\.be|mastodon|threads|bsky|bluesky|fediverse|discord|slack|tumblr|vk|wechat|weibo)\\\\.)';

		switch ( $this->source ) {
			case 'search':
				return [ " AND {$url_col} REGEXP %s", [ $search_re ] ];
			case 'social':
				return [ " AND {$url_col} REGEXP %s", [ $social_re ] ];
			case 'referral':
				return [ " AND {$url_col} NOT REGEXP %s AND {$url_col} NOT REGEXP %s", [ $search_re, $social_re ] ];
			case 'direct':
				// Direct = no referrer at all. The referrer tables only have
				// rows where the referrer exists, so a direct-only filter has
				// no rows. Caller must special-case (compute direct = site - referrers).
				return [ ' AND 0=1', [] ];
		}
		return [ '', [] ];
	}
}
