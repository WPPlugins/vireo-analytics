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
	public const SOURCES = [ 'direct', 'search', 'ai', 'social', 'referral' ];

	/** Defined once in va-filters.php; see VIREO_SEARCH_PATTERN. */
	public const SEARCH_PATTERN = \VIREO_SEARCH_PATTERN;
	public const SOCIAL_PATTERN = \VIREO_SOCIAL_PATTERN;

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
	 * Classify a referrer host into one of the SOURCES buckets, the same way
	 * the referrer card and the SQL filter do.
	 */
	public static function classify_source( string $host ): string {
		return vireo_source_type( $host );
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
		if ( 'direct' === $this->source ) {
			// Direct = no referrer at all. The referrer tables only have
			// rows where the referrer exists, so a direct-only filter has
			// no rows. Caller must special-case (compute direct = site - referrers).
			return [ ' AND 0=1', [] ];
		}

		// Mirror vireo_source_type() in SQL, in its order: a host belongs to the
		// first pattern that claims it, so each bucket also rules out every
		// pattern ahead of it. AI comes first because gemini.google.com and x.ai
		// would otherwise read as search and social.
		$ordered = array_filter(
			[
				'ai'     => AI_Sources::pattern(),
				'search' => self::SEARCH_PATTERN,
				'social' => self::SOCIAL_PATTERN,
			]
		);
		if ( ! in_array( $this->source, [ 'ai', 'search', 'social', 'referral' ], true ) ) {
			return [ '', [] ];
		}

		// Android app referrers are package names the patterns misread (Gmail's
		// com.google.android.gm matches the Google pattern), so they're matched
		// by exact name and kept out of the patterns.
		$apps     = vireo_app_referrers();
		$all_apps = array_keys( $apps );
		$own_apps = array_keys( array_filter( $apps, fn( array $app ): bool => $this->source === $app['type'] ) );
		$list     = static fn( array $hosts ): string => implode( ',', array_fill( 0, count( $hosts ), '%s' ) );
		$is_app   = $own_apps ? "{$url_col} IN (" . $list( $own_apps ) . ')' : '0=1';

		$clauses  = [];
		$patterns = [];
		foreach ( $ordered as $bucket => $pattern ) {
			if ( $bucket === $this->source ) {
				$clauses[]  = "{$url_col} REGEXP %s";
				$patterns[] = $pattern;
				break;
			}
			$clauses[]  = "{$url_col} NOT REGEXP %s";
			$patterns[] = $pattern;
		}

		// A bucket whose pattern was filtered away (no AI sources) keeps only
		// its apps.
		if ( 'referral' !== $this->source && ! isset( $ordered[ $this->source ] ) ) {
			return [ " AND ( {$is_app} )", $own_apps ];
		}

		$clauses[] = "{$url_col} NOT IN (" . $list( $all_apps ) . ')';

		return [
			" AND ( {$is_app} OR ( " . implode( ' AND ', $clauses ) . ' ) )',
			array_merge( $own_apps, $patterns, $all_apps ),
		];
	}

	/**
	 * A CASE expression naming each referrer row's bucket, built from the same
	 * source_where() fragments the filter runs, so a total grouped by it always
	 * equals what that bucket's filter selects. Hosts no fragment claims are
	 * referral, as they are for the filter.
	 *
	 * @return array{0:string,1:array<int,string>}
	 */
	public static function bucket_case( string $url_col = 'u.url' ): array {
		$sql  = 'CASE';
		$args = [];
		foreach ( [ 'ai', 'search', 'social' ] as $bucket ) {
			$f         = new self();
			$f->source = $bucket;

			[ $where, $where_args ] = $f->source_where( $url_col );

			$sql .= ' WHEN ' . preg_replace( '/^\s*AND\s+/', '', $where ) . ' THEN %s';
			$args = array_merge( $args, $where_args, [ $bucket ] );
		}
		$args[] = 'referral';

		return [ $sql . ' ELSE %s END', $args ];
	}
}
