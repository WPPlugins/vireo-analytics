<?php
/**
 * Overview filter state.
 *
 * Reads the filter params from the request, normalizes them, and hands the
 * dashboard queries SQL fragments + bind args they can slot into their
 * FROM/WHERE clauses without knowing the filter implementation.
 *
 * Vireo stores daily rollups, not raw hits, so a filter can only be answered
 * by a table that carries its dimension:
 *
 *   device_stats          device
 *   geo_stats             country
 *   source_geo_stats      country × source
 *   source_device_stats   device, browser, OS × source
 *   source_hour_stats     hour × source
 *   referrer_stats        source bucket, referrer host
 *   post_stats            page
 *   post_referrer_stats   page × (source bucket, referrer host)
 *
 * Only the source crosses the country, device and hour breakdowns, so device
 * and country stand alone for their totals, and a source filter alone also
 * answers the country, technology and hourly cards. Page, source and referrer combine through the post × referrer
 * table. Anything else is reported as unsupported by supports(), and the
 * dashboard shows it as unavailable rather than answering from the wrong table.
 */

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class Filters {

	public const DEVICES = [ 'mobile', 'desktop', 'tablet' ];
	public const SOURCES = [ 'direct', 'search', 'ai', 'social', 'email', 'referral' ];

	/** Every request param a built-in filter can arrive in; see params() for the registered ones too. */
	public const PARAMS = [ 'device', 'country', 'source', 'ref', 'path' ];

	/** Params for the exclude, contains and number conditions. */
	public const ADVANCED_PARAMS = [ 'country_not', 'ref_not', 'path_has', 'min_views' ];

	/** The parts a registered dimension can narrow: the ones read from the tables keyed by post. */
	public const DIMENSION_PARTS = [ 'totals', 'pages', 'referrers' ];

	/** Request params the dashboard already reads, which a registered dimension cannot take. */
	private const RESERVED_PARAMS = [ 'page', 'period', 'start_date', 'end_date', 'compare', 'chart_mode', 'tab', 'view', 'event', 'action', 'site_id', 'paged', 'post', 'post_id', '_wpnonce' ];

	/** Defined once in va-filters.php; see VIREO_SEARCH_PATTERN. */
	public const SEARCH_PATTERN = \VIREO_SEARCH_PATTERN;

	/** Defined once in va-filters.php; see VIREO_EMAIL_PATTERN. */
	public const EMAIL_PATTERN = \VIREO_EMAIL_PATTERN;
	public const SOCIAL_PATTERN = \VIREO_SOCIAL_PATTERN;

	/** @var string device_type value ('' = any) */
	public string $device = '';

	/** @var string ISO-3166-1 alpha-2 uppercase ('' = any) */
	public string $country = '';

	/** @var string one of SOURCES ('' = any) */
	public string $source = '';

	/** @var string referrer host, canonical (lowercase, no www.) ('' = any) */
	public string $ref = '';

	/** @var string page path as stored in the paths table ('' = any) */
	public string $path = '';

	/** @var string ISO-3166-1 alpha-2 uppercase of a country to leave out ('' = none) */
	public string $country_not = '';

	/** @var string referrer host to leave out, canonical ('' = none) */
	public string $ref_not = '';

	/** @var string text a page path must contain ('' = any) */
	public string $path_has = '';

	/** @var int Top pages list: only pages with more pageviews than this in the range (0 = any) */
	public int $min_views = 0;

	/** @var int|null Post ID the page filter resolves to, looked up once. */
	private ?int $path_post = null;

	/** @var array<string,string> Registered dimensions that are on: param => value. */
	private array $extra = [];

	/** @var array<string,array{label:string,values:array<string,string>,sanitize:callable,supports:string[],query:callable}> */
	private array $extra_defs = [];

	/**
	 * Extra filter dimensions registered through `vireo_filter_dimensions`,
	 * keyed by request param. Each one narrows the parts read from the tables
	 * keyed by post (post_stats, post_referrer_stats) by joining on s.post_id:
	 *
	 *   label     string   Shown on the select and the chip.
	 *   values    array    value => label, the only values accepted.
	 *   sanitize  callable Optional, applied to the raw param first; sanitize_key by default.
	 *   supports  string[] Optional subset of DIMENSION_PARTS; all of them by default.
	 *   query     callable fn( string $value, string $post_col, string $alias ): array{
	 *                          join:string, tables:string[], where:string, args:array }
	 *                      `join` opens with JOIN and names its tables as %i,
	 *                      bound from `tables` in order; `where` opens with AND
	 *                      and binds `args`. Use `$alias` for the joined table.
	 *                      The join runs as a STRAIGHT_JOIN after the stats
	 *                      table, so join on a key of the joined table.
	 *
	 * A definition that is malformed, or whose param is taken, is ignored.
	 *
	 * @return array<string,array{label:string,values:array<string,string>,sanitize:callable,supports:string[],query:callable}>
	 */
	public static function dimensions(): array {
		$raw = apply_filters( 'vireo_filter_dimensions', [] );
		$out = [];
		foreach ( is_array( $raw ) ? $raw : [] as $param => $def ) {
			if ( ! is_string( $param ) || ! preg_match( '/^[a-z][a-z0-9_]{0,31}$/', $param ) ) {
				continue;
			}
			if ( in_array( $param, self::PARAMS, true ) || in_array( $param, self::ADVANCED_PARAMS, true ) || in_array( $param, self::RESERVED_PARAMS, true ) ) {
				continue;
			}
			if ( ! is_array( $def ) || ! isset( $def['query'] ) || ! is_callable( $def['query'] ) ) {
				continue;
			}
			$label  = isset( $def['label'] ) && is_scalar( $def['label'] ) ? trim( (string) $def['label'] ) : '';
			$values = [];
			foreach ( isset( $def['values'] ) && is_array( $def['values'] ) ? $def['values'] : [] as $value => $value_label ) {
				if ( '' !== (string) $value && is_scalar( $value_label ) ) {
					$values[ (string) $value ] = (string) $value_label;
				}
			}
			if ( '' === $label || [] === $values ) {
				continue;
			}
			$supports = isset( $def['supports'] ) && is_array( $def['supports'] )
				? array_values( array_intersect( self::DIMENSION_PARTS, $def['supports'] ) )
				: self::DIMENSION_PARTS;

			$out[ $param ] = [
				'label'    => $label,
				'values'   => $values,
				'sanitize' => isset( $def['sanitize'] ) && is_callable( $def['sanitize'] ) ? $def['sanitize'] : 'sanitize_key',
				'supports' => $supports,
				'query'    => $def['query'],
			];
		}
		return $out;
	}

	/**
	 * Every request param a filter can arrive in, registered ones included.
	 *
	 * @return string[]
	 */
	public static function params(): array {
		return array_merge( self::PARAMS, array_keys( self::dimensions() ) );
	}

	/**
	 * Every param that clearing the filters drops: params() and the
	 * exclude, contains and number conditions.
	 *
	 * @return string[]
	 */
	public static function clear_params(): array {
		return array_merge( self::params(), self::ADVANCED_PARAMS );
	}

	/**
	 * Build filter state from the current request.
	 */
	public static function from_request(): self {
		// Segment filters are read-only view state; honor them only on a
		// trusted (nonce-stamped) request. See Dashboard::request_is_trusted().
		if ( ! Dashboard::request_is_trusted() ) {
			return new self();
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only view state behind the capability check; every value is sanitized in from_params()
		return self::from_params( (array) wp_unslash( $_GET ) );
	}

	/**
	 * Build filter state from a param array: the request, or a saved view.
	 * Anything that is not a known, well-formed value is dropped.
	 *
	 * @param array<string,mixed> $params
	 */
	public static function from_params( array $params ): self {
		$f = new self();

		if ( isset( $params['device'] ) ) {
			$d = strtolower( sanitize_key( (string) $params['device'] ) );
			if ( in_array( $d, self::DEVICES, true ) ) {
				$f->device = $d;
			}
		}

		if ( isset( $params['country'] ) ) {
			$c = strtoupper( sanitize_key( (string) $params['country'] ) );
			if ( preg_match( '/^[A-Z]{2}$/', $c ) ) {
				$f->country = $c;
			}
		}

		if ( isset( $params['source'] ) ) {
			$s = strtolower( sanitize_key( (string) $params['source'] ) );
			if ( in_array( $s, self::SOURCES, true ) ) {
				$f->source = $s;
			}
		}

		if ( isset( $params['ref'] ) ) {
			$f->ref = self::clean_host( (string) $params['ref'] );
		}

		if ( isset( $params['path'] ) ) {
			$f->path = self::clean_path( (string) $params['path'] );
		}

		if ( isset( $params['country_not'] ) && is_scalar( $params['country_not'] ) ) {
			$c = strtoupper( sanitize_key( (string) $params['country_not'] ) );
			if ( preg_match( '/^[A-Z]{2}$/', $c ) ) {
				$f->country_not = $c;
			}
		}

		if ( isset( $params['ref_not'] ) && is_scalar( $params['ref_not'] ) ) {
			$f->ref_not = self::clean_host( (string) $params['ref_not'] );
		}

		if ( isset( $params['path_has'] ) && is_scalar( $params['path_has'] ) ) {
			$f->path_has = self::clean_needle( (string) $params['path_has'] );
		}

		if ( isset( $params['min_views'] ) && is_scalar( $params['min_views'] ) && preg_match( '/^\d{1,9}$/', trim( (string) $params['min_views'] ) ) ) {
			$f->min_views = (int) trim( (string) $params['min_views'] );
		}

		// A country that is also left out, and a referrer excluded under a
		// source or referrer that already rules it out, have nothing to add.
		if ( '' !== $f->country ) {
			$f->country_not = '';
		}
		if ( 'direct' === $f->source || '' !== $f->ref ) {
			$f->ref_not = '';
		}

		foreach ( self::dimensions() as $param => $dim ) {
			if ( ! isset( $params[ $param ] ) || ! is_scalar( $params[ $param ] ) ) {
				continue;
			}
			$value = (string) call_user_func( $dim['sanitize'], (string) $params[ $param ] );
			if ( '' !== $value && isset( $dim['values'][ $value ] ) ) {
				$f->extra[ $param ]      = $value;
				$f->extra_defs[ $param ] = $dim;
			}
		}

		return $f;
	}

	/**
	 * A referrer host as the dashboard lists it: lowercase, no www., no
	 * scheme or path. Android app referrers are package names, which pass.
	 */
	public static function clean_host( string $raw ): string {
		$host = vireo_canonical_host( sanitize_text_field( $raw ) );
		if ( '' === $host || strlen( $host ) > 190 || ! preg_match( '/^[a-z0-9][a-z0-9.\-_]*$/', $host ) ) {
			return '';
		}
		return $host;
	}

	/**
	 * A page path as the paths table stores it: leading slash, no scheme,
	 * host, query or fragment.
	 */
	public static function clean_path( string $raw ): string {
		$path = trim( sanitize_text_field( $raw ) );
		if ( '' === $path || strlen( $path ) > 500 || '/' !== $path[0] ) {
			return '';
		}
		if ( false !== strpos( $path, '?' ) || false !== strpos( $path, '#' ) || false !== strpos( $path, '//' ) ) {
			return '';
		}
		return $path;
	}

	/**
	 * A fragment of a page path to match, as typed: no query or fragment,
	 * no whitespace, 100 characters at most.
	 */
	public static function clean_needle( string $raw ): string {
		$needle = trim( sanitize_text_field( $raw ) );
		if ( '' === $needle || strlen( $needle ) > 100 || preg_match( '/[?#\s\x00-\x1f]/', $needle ) ) {
			return '';
		}
		return $needle;
	}

	public function is_active(): bool {
		return [] !== $this->dims();
	}

	public function is_direct(): bool {
		return 'direct' === $this->source;
	}

	public function has_page(): bool {
		return '' !== $this->path;
	}

	public function has_ref(): bool {
		return '' !== $this->ref;
	}

	/**
	 * The registered dimensions that are on.
	 *
	 * @return array<string,string> param => value.
	 */
	public function extras(): array {
		return $this->extra;
	}

	/**
	 * The label a registered dimension's value is shown with, '' when it is off.
	 */
	public function extra_value_label( string $param ): string {
		if ( ! isset( $this->extra[ $param ] ) ) {
			return '';
		}
		return $this->extra_defs[ $param ]['values'][ $this->extra[ $param ] ] ?? $this->extra[ $param ];
	}

	/**
	 * Whether the visitors figure can be shown as visitors. A registered
	 * dimension sums the rows of every page it matches, and a visitor who read
	 * three of them would count three times, so it can't.
	 */
	public function counts_visitors(): bool {
		return ! $this->scoped();
	}

	/**
	 * Whether the rows are narrowed by page, so a visitor who read several
	 * matching pages is summed once per page: a registered dimension, or a
	 * path that must contain some text.
	 */
	private function scoped(): bool {
		return [] !== $this->extra || '' !== $this->path_has;
	}

	/**
	 * Whether totals are the whole site less the referred part that
	 * referred_query() selects: direct traffic, or everything but one host.
	 */
	public function subtracts_referred(): bool {
		if ( '' !== $this->ref ) {
			return false;
		}
		return $this->is_direct() || ( '' !== $this->ref_not && '' === $this->source );
	}

	/**
	 * The active dimensions, in a fixed order, registered ones last.
	 *
	 * @return string[] Subset of device, country, source, ref, page, then registered params.
	 */
	public function dims(): array {
		$out = [];
		if ( '' !== $this->device ) {
			$out[] = 'device';
		}
		if ( '' !== $this->country ) {
			$out[] = 'country';
		}
		if ( '' !== $this->country_not ) {
			$out[] = 'country_not';
		}
		if ( '' !== $this->source ) {
			$out[] = 'source';
		}
		if ( '' !== $this->ref ) {
			$out[] = 'ref';
		}
		if ( '' !== $this->ref_not ) {
			$out[] = 'ref_not';
		}
		if ( '' !== $this->path ) {
			$out[] = 'page';
		}
		if ( '' !== $this->path_has ) {
			$out[] = 'path_has';
		}
		return array_merge( $out, array_keys( $this->extra ) );
	}

	/**
	 * Whether a part of the dashboard can be answered under these filters.
	 *
	 * totals     The hero numbers, the daily chart and its sparklines.
	 * pages      The Top pages card.
	 * referrers  The Top referrers card and its group totals.
	 * countries  The Top countries card and map.
	 * devices    The Technology card.
	 * hours      The hourly chart. Only the source splits it.
	 *
	 * The rules follow the tables listed at the top of this file. A page
	 * crossed with a source or referrer needs the post × referrer table, which
	 * only holds pages that are posts, so a path with no post behind it can be
	 * filtered on its own and nothing more.
	 */
	public function supports( string $what ): bool {
		$dims = $this->dims();
		if ( [] === $dims ) {
			return true;
		}

		// A country left out is answered from the same country rollup as a
		// country filter, so only the totals and the country list read it.
		if ( '' !== $this->country_not ) {
			return [ 'country_not' ] === $dims && in_array( $what, [ 'totals', 'countries' ], true );
		}

		// A referrer left out is the site less that host for the totals and
		// the referrer list. Beside a source the referrer tables answer every
		// part, with the host kept out of their rows.
		if ( '' !== $this->ref_not ) {
			$rest = array_values( array_diff( $dims, [ 'ref_not' ] ) );
			if ( [] === $rest ) {
				return in_array( $what, [ 'totals', 'referrers' ], true );
			}
			return [ 'source' ] === $rest && 'direct' !== $this->source && in_array( $what, [ 'totals', 'pages', 'referrers' ], true );
		}

		// A registered dimension joins on the post ID, which only the post and
		// post × referrer tables carry, and a path that must contain text
		// reads the same tables. Beside them, page, source and referrer
		// combine as they do without them, all through those tables.
		if ( $this->scoped() ) {
			if ( ! in_array( $what, self::DIMENSION_PARTS, true ) ) {
				return false;
			}
			foreach ( $this->extra_defs as $dim ) {
				if ( ! in_array( $what, $dim['supports'], true ) ) {
					return false;
				}
			}
			$base = array_values( array_diff( $dims, array_keys( $this->extra ), [ 'path_has' ] ) );
			if ( [] !== array_diff( $base, [ 'source', 'ref', 'page' ] ) ) {
				return false;
			}
			if ( $this->has_page() && ( [ 'page' ] !== $base || 'referrers' === $what ) ) {
				return $this->page_post_id() > 0;
			}
			return true;
		}

		switch ( $what ) {
			case 'hours':
				return [ 'source' ] === $dims;

			case 'countries':
				return [ 'country' ] === $dims || [ 'source' ] === $dims;

			case 'devices':
				return [ 'device' ] === $dims || [ 'source' ] === $dims;

			case 'totals':
			case 'pages':
			case 'referrers':
				if ( [ 'device' ] === $dims || [ 'country' ] === $dims ) {
					return 'totals' === $what;
				}
				if ( [] !== array_diff( $dims, [ 'source', 'ref', 'page' ] ) ) {
					return false;
				}
				// Page × source or referrer, and the referrers of a page, read
				// the post × referrer table, which needs a post ID.
				if ( $this->has_page() && ( [ 'page' ] !== $dims || 'referrers' === $what ) ) {
					return $this->page_post_id() > 0;
				}
				return true;
		}

		return false;
	}

	/**
	 * Whether the country, technology and hour cards read the source-split
	 * rollups: the source is the only filter on.
	 */
	public function reads_source_split(): bool {
		return [ 'source' ] === $this->dims();
	}

	/**
	 * The first day the source-split rollups hold, or '' before any visit has
	 * been recorded into them. They fill from the day the split shipped, so
	 * earlier days have none. Cached briefly; one indexed MIN().
	 */
	public static function source_split_since(): string {
		global $wpdb;
		$key   = 'vireo_srcsplit_since_' . Sites::current();
		$found = get_transient( $key );
		if ( is_string( $found ) ) {
			return $found;
		}
		$table = Sites::table( 'source_geo_stats' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- cached below
		$first = Aggregator::table_ready( $table ) ? (string) $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(date) FROM %i', $table ) ) : '';
		// A day is only worth remembering once found; '' is re-checked soon.
		set_transient( $key, $first, '' === $first ? MINUTE_IN_SECONDS : HOUR_IN_SECONDS );
		return $first;
	}

	/**
	 * Why a part of the dashboard is unavailable under these filters, for the
	 * card to say so. '' when it is available.
	 */
	public function unavailable_reason( string $what ): string {
		if ( $this->supports( $what ) ) {
			return '';
		}
		if ( 'hours' === $what ) {
			return __( 'Hourly traffic is stored for the whole site, so the chart shows days while a filter is on.', 'vireo-analytics' );
		}
		$extra_ok = [] === array_filter( $this->extra_defs, static fn( array $dim ): bool => ! in_array( $what, $dim['supports'], true ) );
		if ( $extra_ok && $this->has_page() && $this->page_post_id() <= 0 && [] === array_diff( $this->dims(), [ 'source', 'ref', 'page', 'path_has' ], array_keys( $this->extra ) ) ) {
			return __( 'Referrers are only recorded per page for posts and pages with an ID, so this page can be filtered on its own but not combined with a source or referrer.', 'vireo-analytics' );
		}
		$by    = [
			'device'  => __( 'device', 'vireo-analytics' ),
			'country' => __( 'country', 'vireo-analytics' ),
			'source'  => __( 'source', 'vireo-analytics' ),
			'ref'     => __( 'referrer', 'vireo-analytics' ),
			'page'    => __( 'page', 'vireo-analytics' ),
			'country_not' => __( 'country exclusion', 'vireo-analytics' ),
			'ref_not'     => __( 'referrer exclusion', 'vireo-analytics' ),
			'path_has'    => __( 'page path text', 'vireo-analytics' ),
		];
		foreach ( $this->extra_defs as $param => $dim ) {
			$by[ $param ] = $dim['label'];
		}
		$names = array_map( static fn( string $d ): string => $by[ $d ], $this->dims() );
		/* translators: used between the filter names in a list, such as "device, country". */
		$list  = implode( __( ', ', 'vireo-analytics' ), $names );

		if ( count( $names ) > 1 ) {
			/* translators: %s: a list of filter names, such as "device, country". */
			return sprintf( __( 'Vireo keeps daily totals per dimension, not per visit, so filtering by %s together cannot be answered exactly.', 'vireo-analytics' ), $list );
		}
		/* translators: %s: a filter name, such as "device". */
		return sprintf( __( 'This breakdown is not stored by %s, so it is not shown while that filter is on.', 'vireo-analytics' ), $list );
	}

	/**
	 * The post the page filter resolves to, when the path was recorded with
	 * one, else 0. Looked up once per filter set.
	 *
	 * A path can be recorded with its post ID and without one (the front page
	 * as a bare "/"), so the page filter on its own matches by path, exactly as
	 * the Top pages row it was clicked from, and its referrer breakdown reads
	 * the post × referrer table by this ID.
	 */
	public function page_post_id(): int {
		if ( '' === $this->path ) {
			return 0;
		}
		if ( null !== $this->path_post ) {
			return $this->path_post;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one small lookup per render, kept on the object
		$this->path_post = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT MAX(s.post_id) FROM %i s JOIN %i p ON p.id = s.path_id WHERE p.path = %s',
				Sites::table( 'post_stats' ),
				Sites::table( 'paths' ),
				$this->path
			)
		);
		return $this->path_post;
	}

	/**
	 * Cache-key fragment so filtered queries don't collide with unfiltered ones.
	 */
	public function cache_fragment(): string {
		$key = $this->device . '|' . $this->country . '|' . $this->source . '|' . $this->ref . '|' . $this->path;
		if ( '' !== $this->country_not . $this->ref_not . $this->path_has || $this->min_views > 0 ) {
			$key .= '|' . $this->country_not . '|' . $this->ref_not . '|' . $this->path_has . '|' . $this->min_views;
		}
		if ( [] !== $this->extra ) {
			$extra = $this->extra;
			ksort( $extra );
			$key .= '|' . http_build_query( $extra );
		}
		return 'f' . md5( $key );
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
		if ( '' !== $this->ref )     { $out['ref']     = $this->ref; }
		if ( '' !== $this->path )    { $out['path']    = $this->path; }
		if ( '' !== $this->country_not ) { $out['country_not'] = $this->country_not; }
		if ( '' !== $this->ref_not )     { $out['ref_not']     = $this->ref_not; }
		if ( '' !== $this->path_has )    { $out['path_has']    = $this->path_has; }
		if ( $this->min_views > 0 )      { $out['min_views']   = (string) $this->min_views; }
		return $out + $this->extra;
	}

	/**
	 * Classify a referrer host into one of the SOURCES buckets, the same way
	 * the referrer card and the SQL filter do.
	 */
	public static function classify_source( string $host ): string {
		return vireo_source_type( $host );
	}

	// ---------------------------------------------------------------------
	// SQL
	// ---------------------------------------------------------------------

	/**
	 * FROM + WHERE for the totals the hero and the chart read: pageviews and
	 * visitors per day, summed by the caller. Null when supports('totals') is
	 * false. For the direct source the caller subtracts referred_query().
	 *
	 * `from` holds %i placeholders for the tables in `tables`; `where` opens
	 * with AND and binds `args`. The stats table is always aliased `s`, so the
	 * caller writes `s.date BETWEEN %s AND %s` and sums `s.pageviews`.
	 *
	 * @return array{from:string,tables:string[],where:string,args:array<int,string|int>}|null
	 */
	public function totals_query(): ?array {
		if ( ! $this->supports( 'totals' ) ) {
			return null;
		}
		$dims = $this->dims();

		if ( [] === $dims ) {
			return self::plain( 'site_stats' );
		}
		if ( [ 'device' ] === $dims ) {
			return self::plain( 'device_stats', ' AND s.device_type = %s', [ $this->device ] );
		}
		if ( [ 'country' ] === $dims ) {
			return self::plain( 'geo_stats', ' AND s.country_code = %s', [ $this->country ] );
		}
		if ( $this->is_direct() ) {
			if ( $this->has_ref() ) {
				// Direct means no referrer; a referrer host contradicts it.
				return self::plain( 'site_stats', ' AND 0=1' );
			}
			// Everything, before the referred part is taken away. Under a
			// registered dimension everything is the matching posts.
			if ( $this->has_page() ) {
				return $this->with_extra( $this->page_all_query(), 's.path_id' );
			}
			return $this->scoped() ? $this->with_extra( self::plain( 'post_stats' ), 's.path_id' ) : self::plain( 'site_stats' );
		}
		if ( '' !== $this->country_not ) {
			return self::plain( 'geo_stats', ' AND s.country_code <> %s', [ $this->country_not ] );
		}
		if ( $this->scoped() && ! $this->has_ref() && '' === $this->source ) {
			return $this->with_extra( $this->has_page() ? $this->page_query() : self::plain( 'post_stats' ), 's.path_id' );
		}
		if ( '' !== $this->ref_not && '' === $this->source && ! $this->has_page() ) {
			// Everything, before the excluded host is taken away.
			return self::plain( 'site_stats' );
		}
		if ( [ 'page' ] === $dims ) {
			return $this->page_query();
		}
		return $this->referrer_query();
	}

	/**
	 * The JOIN and WHERE every registered dimension that is on adds to a read
	 * of a table keyed by post, with `$post_col` naming its post ID column.
	 * The table placeholders in `join` bind from `tables`, the values in
	 * `where` from `args`. A dimension whose callback hands back something
	 * malformed selects nothing rather than everything.
	 *
	 * @return array{join:string,tables:string[],where:string,args:array<int,string|int|float>}
	 */
	public function extra_sql( string $post_col = 's.post_id', string $path_col = '' ): array {
		$out = [ 'join' => '', 'tables' => [], 'where' => '', 'args' => [] ];
		if ( '' !== $this->path_has ) {
			$like = '%' . addcslashes( $this->path_has, '_%\\' ) . '%';
			if ( '' !== $path_col ) {
				// A table that carries the path ID matches every path, archives
				// and the front page included.
				$out['where'] .= " AND {$path_col} IN (SELECT pp.id FROM %i pp WHERE pp.path LIKE %s)";
				$out['args']   = [ Sites::table( 'paths' ), $like ];
			} else {
				// A derived table of the matching posts, joined in: at a million
				// rollup rows it runs about four times faster than IN (SELECT ...).
				// Its table names and the pattern bind from `tables`, in order.
				$out['join']   = " JOIN (SELECT DISTINCT ps.post_id FROM %i ps JOIN %i pp ON pp.id = ps.path_id WHERE ps.post_id > 0 AND pp.path LIKE %s) vd_path ON vd_path.post_id = {$post_col}";
				$out['tables'] = [ Sites::table( 'post_stats' ), Sites::table( 'paths' ), $like ];
			}
		}
		foreach ( $this->extra as $param => $value ) {
			$part = call_user_func( $this->extra_defs[ $param ]['query'], $value, $post_col, 'vd_' . $param );
			if ( ! self::valid_extra_part( $part ) ) {
				$out['where'] .= ' AND 0=1';
				continue;
			}
			// The stats rows, already narrowed by date, drive the join, so the
			// dimension's table is only ever probed by key, never scanned.
			$out['join']  .= ' STRAIGHT_JOIN ' . preg_replace( '/^\s*(INNER\s+)?JOIN\s+/i', '', $part['join'] );
			$out['tables'] = array_merge( $out['tables'], array_values( $part['tables'] ) );
			$out['where'] .= ' ' . trim( $part['where'] );
			$out['args']   = array_merge( $out['args'], array_values( $part['args'] ) );
		}
		return $out;
	}

	/**
	 * @param mixed $part
	 */
	private static function valid_extra_part( $part ): bool {
		if ( ! is_array( $part ) || ! isset( $part['join'], $part['tables'], $part['where'], $part['args'] ) ) {
			return false;
		}
		if ( ! is_string( $part['join'] ) || ! is_string( $part['where'] ) || ! is_array( $part['tables'] ) || ! is_array( $part['args'] ) ) {
			return false;
		}
		if ( ! preg_match( '/^\s*(INNER\s+)?JOIN\s/i', $part['join'] ) || ! preg_match( '/^\s*AND\s/i', $part['where'] ) ) {
			return false;
		}
		// The join carries table names only; values belong in the WHERE.
		if ( substr_count( $part['join'], '%' ) !== count( $part['tables'] ) || substr_count( $part['join'], '%i' ) !== count( $part['tables'] ) ) {
			return false;
		}
		foreach ( $part['tables'] as $table ) {
			if ( ! is_string( $table ) || '' === $table ) {
				return false;
			}
		}
		foreach ( $part['args'] as $arg ) {
			if ( ! is_scalar( $arg ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * A totals_query() shape narrowed by the registered dimensions that are on.
	 *
	 * @param array{from:string,tables:string[],where:string,args:array<int,string|int>} $q
	 * @return array{from:string,tables:string[],where:string,args:array<int,string|int>}
	 */
	private function with_extra( array $q, string $path_col = '' ): array {
		if ( ! $this->scoped() ) {
			return $q;
		}
		$x = $this->extra_sql( 's.post_id', $path_col );

		// Beside the referrer URLs, the path text joins straight after the
		// stats table, so it narrows that table's rows before the URLs are
		// read: the other order is about four times slower at a million rows.
		$urls = '%i s JOIN %i u ON u.id = s.url_id';
		if ( '' !== $this->path_has && 0 === strpos( $q['from'], $urls ) ) {
			$only_path          = clone $this;
			$only_path->extra   = [];
			$only_path->extra_defs = [];
			$no_path            = clone $this;
			$no_path->path_has  = '';
			$xp                 = $only_path->extra_sql( 's.post_id' );
			$xe                 = $no_path->extra_sql( 's.post_id' );
			return [
				'from'   => '%i s' . $xp['join'] . substr( $q['from'], 4 ) . $xe['join'],
				'tables' => array_merge( [ $q['tables'][0] ], $xp['tables'], array_slice( $q['tables'], 1 ), $xe['tables'] ),
				'where'  => $q['where'] . $xp['where'] . $xe['where'],
				'args'   => array_merge( $q['args'], $xp['args'], $xe['args'] ),
			];
		}
		return [
			'from'   => $q['from'] . $x['join'],
			'tables' => array_merge( $q['tables'], $x['tables'] ),
			'where'  => $q['where'] . $x['where'],
			'args'   => array_merge( $q['args'], $x['args'] ),
		];
	}

	/**
	 * The referred part to subtract from totals_query() when the source is
	 * direct: every view a referrer claims, for the site or for the page.
	 *
	 * @return array{from:string,tables:string[],where:string,args:array<int,string|int>}
	 */
	public function referred_query( bool $by_post = false ): array {
		$f         = clone $this;
		$f->source = '';
		if ( '' !== $this->ref_not ) {
			// The part to take away is the host that is left out.
			$f->ref     = $this->ref_not;
			$f->ref_not = '';
		}
		return $f->referrer_query( $by_post );
	}

	/**
	 * The referrer rows these filters select: referrer_stats, or the post ×
	 * referrer table when a page is set or the caller groups by post, joined
	 * to referrer_urls as `u`.
	 *
	 * @param bool $by_post Read the post × referrer table even with no page set,
	 *                      for a list of pages under a source or referrer.
	 * @return array{from:string,tables:string[],where:string,args:array<int,string|int>}
	 */
	public function referrer_query( bool $by_post = false ): array {
		$where = '';
		$args  = [];

		// A registered dimension joins on the post ID, so it reads the post ×
		// referrer table too.
		if ( $this->has_page() || $by_post || $this->scoped() ) {
			$tables = [ Sites::table( 'post_referrer_stats' ), Sites::table( 'referrer_urls' ) ];
		} else {
			$tables = [ Sites::table( 'referrer_stats' ), Sites::table( 'referrer_urls' ) ];
		}
		if ( $this->has_page() ) {
			$where .= ' AND s.post_id = %d';
			$args[] = $this->page_post_id();
		}

		[ $sw, $sa ] = $this->source_where( 'u.url' );
		[ $rw, $ra ] = $this->ref_where( 'u.url' );
		[ $xw, $xa ] = self::excluded_where( 'u.id' );

		return $this->with_extra(
			[
				'from'   => '%i s JOIN %i u ON u.id = s.url_id',
				'tables' => $tables,
				'where'  => $where . $sw . $rw . $xw,
				'args'   => array_merge( $args, $sa, $ra, $xa ),
			]
		);
	}

	/**
	 * Stored referrer rows that are not referrers: the site's own hosts,
	 * localhost, private addresses and bare IPs, recorded before the
	 * aggregator refused them. Left in the table and excluded here, so every
	 * referrer read (the card, the channel totals, Direct by subtraction, the
	 * movers, the year in review) agrees without a destructive migration.
	 *
	 * @return array<int,int> referrer_urls ids.
	 */
	public static function excluded_referrer_ids(): array {
		global $wpdb;

		// Outside WordPress (the zero-dependency runners) there is nothing to read.
		if ( ! function_exists( 'get_transient' ) || ! function_exists( 'vireo_own_hosts' ) || ! method_exists( Sites::class, 'current' ) ) {
			return [];
		}

		// The blocked list is part of the key, so a block shows at once.
		$key   = 'vireo_ref_excluded_' . md5( Sites::current() . '|' . implode( ',', class_exists( Referrer_Spam::class ) ? Referrer_Spam::blocked() : [] ) );
		$found = get_transient( $key );
		if ( is_array( $found ) ) {
			return $found;
		}

		$own = vireo_own_hosts();
		$ids = [];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- cached below
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, url FROM %i', Sites::table( 'referrer_urls' ) ), ARRAY_A ) as $row ) {
			if ( ! self::referrer_is_reportable( (string) $row['url'], $own ) ) {
				$ids[] = (int) $row['id'];
			}
		}
		set_transient( $key, $ids, 5 * MINUTE_IN_SECONDS );
		return $ids;
	}

	/**
	 * Whether a stored referrer host belongs in a report. Pure given the own
	 * hosts; Android packages (com.google.android.gm) are kept.
	 *
	 * @param array<int,string> $own_hosts From vireo_own_hosts().
	 */
	public static function referrer_is_reportable( string $stored, array $own_hosts ): bool {
		if ( '' === $stored ) {
			return false;
		}
		if ( isset( vireo_app_referrers()[ strtolower( $stored ) ] ) ) {
			return true;
		}
		if ( class_exists( Referrer_Spam::class ) && Referrer_Spam::is_spam( $stored ) ) {
			return false;
		}
		return '' !== vireo_referrer_host( 'https://' . $stored . '/', $own_hosts );
	}

	/**
	 * SQL fragment keeping excluded_referrer_ids() out of a referrer read.
	 *
	 * @return array{0:string,1:array<int,int>}
	 */
	public static function excluded_where( string $id_col = 'u.id' ): array {
		$ids = self::excluded_referrer_ids();
		if ( [] === $ids ) {
			return [ '', [] ];
		}
		return [ " AND {$id_col} NOT IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids ];
	}

	/**
	 * The page's own rows, matched by path like the Top pages row.
	 *
	 * @return array{from:string,tables:string[],where:string,args:array<int,string|int>}
	 */
	private function page_query(): array {
		return [
			'from'   => '%i s JOIN %i p ON p.id = s.path_id',
			'tables' => [ Sites::table( 'post_stats' ), Sites::table( 'paths' ) ],
			'where'  => ' AND p.path = %s',
			'args'   => [ $this->path ],
		];
	}

	/**
	 * The page's rows by post ID, the identity the post × referrer table uses,
	 * so direct = this minus referred_query() subtracts like with like.
	 *
	 * @return array{from:string,tables:string[],where:string,args:array<int,string|int>}
	 */
	private function page_all_query(): array {
		return self::plain( 'post_stats', ' AND s.post_id = %d', [ $this->page_post_id() ] );
	}

	/**
	 * @param array<int,string|int> $args
	 * @return array{from:string,tables:string[],where:string,args:array<int,string|int>}
	 */
	private static function plain( string $table, string $where = '', array $args = [] ): array {
		return [
			'from'   => '%i s',
			'tables' => [ Sites::table( $table ) ],
			'where'  => $where,
			'args'   => $args,
		];
	}

	/**
	 * Referrer-host SQL: the host and its www. variant, which the Top referrers
	 * card folds into one row, so the filter counts what the row counts.
	 *
	 * @return array{0:string,1:array<int,string>}
	 */
	public function ref_where( string $url_col = 'u.url' ): array {
		$sql  = '';
		$args = [];
		if ( '' !== $this->ref ) {
			$sql   = " AND LOWER({$url_col}) IN (%s, %s)";
			$args  = [ $this->ref, 'www.' . $this->ref ];
		}
		if ( '' !== $this->ref_not ) {
			$sql   .= " AND LOWER({$url_col}) NOT IN (%s, %s)";
			$args[] = $this->ref_not;
			$args[] = 'www.' . $this->ref_not;
		}
		return [ $sql, $args ];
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
		// would otherwise read as search and social, and email before search
		// because mail.google.com would read as Google.
		$ordered = array_filter(
			[
				'ai'     => AI_Sources::pattern(),
				'email'  => self::EMAIL_PATTERN,
				'search' => self::SEARCH_PATTERN,
				'social' => self::SOCIAL_PATTERN,
			]
		);
		if ( ! in_array( $this->source, [ 'ai', 'email', 'search', 'social', 'referral' ], true ) ) {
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
		foreach ( [ 'ai', 'email', 'search', 'social' ] as $bucket ) {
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
