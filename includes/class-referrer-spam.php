<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * Referrers that are not readers.
 *
 * Three layers, each answering a different question:
 *
 *   - Known spam: the bundled Matomo list (data/referrer-spam.php) plus the
 *     hosts the admin blocked. Hits from these are kept out of the totals at
 *     fold time, counted under "Referrer spam" in the bot panel, and hidden
 *     from referrer reports retroactively.
 *   - Suspected junk: a host whose visits show no engagement at all, read
 *     from the rollups. Nothing is removed; the host is tagged in reports
 *     with a one-click block, and kept out of "What changed" and the weekly
 *     highlights, which exist to name real movement.
 *   - The site's own hosts: internal navigation, never a referrer.
 */
final class Referrer_Spam {

	public const OPTION = 'vireo_blocked_referrers';
	public const NONCE  = 'vireo_block_referrer';

	/** The bot-panel category the filtered hits are counted under. */
	public const CATEGORY = 'referrer_spam';

	/**
	 * What "no engagement" means, over the window the report is looking at.
	 * Conservative on purpose: a newsletter whose readers all land on one page
	 * still has a few who click on, and a real site that links to a post is
	 * credited with that post.
	 */
	private const JUNK_MIN_PAGEVIEWS = 30;
	private const JUNK_MIN_DAYS      = 2;
	/** Pageviews beyond one per visit, as a share of pageviews. */
	private const JUNK_MAX_EXTRA_SHARE = 0.03;
	/** Share of the host's pageviews that landed on a post. */
	private const JUNK_MAX_POST_SHARE = 0.25;
	/**
	 * Spread thin: frames loaded on random pages land on many posts, none of
	 * them much. A real link sends its readers to the page it links.
	 */
	private const JUNK_MIN_LANDINGS      = 8;
	private const JUNK_MAX_LANDING_SHARE = 0.15;
	/** A burst: first seen no earlier than this many days before the window ends. */
	private const JUNK_MAX_AGE_DAYS = 45;

	/**
	 * What a referrer needs before a public page names it; see
	 * is_public_referrer(). Visitors are the rollups' daily uniques summed
	 * over the range, so one reader on two days counts twice; five keeps a
	 * real link from a small site while asking more of a script than a
	 * couple of fake visitors.
	 */
	public const PUBLIC_MIN_DAYS     = 2;
	public const PUBLIC_MIN_VISITORS = 5;

	/** @var array<int,string>|null */
	private static ?array $listed = null;

	/**
	 * The bundled list, lowercase registrable domains.
	 *
	 * @return array<int,string>
	 */
	public static function listed(): array {
		if ( null !== self::$listed ) {
			return self::$listed;
		}
		$file = VIREO_DIR . 'data/referrer-spam.php';
		$data = is_readable( $file ) ? require $file : [];
		$data = is_array( $data ) ? $data : [];
		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Hosts treated as referrer spam, on top of the admin's own list.
			 *
			 * @param array<int,string> $hosts Lowercase registrable domains; subdomains match.
			 */
			$data = (array) apply_filters( 'vireo_referrer_spam_hosts', $data );
		}
		self::$listed = array_values( array_unique( array_map( 'strval', $data ) ) );
		return self::$listed;
	}

	/**
	 * Whether a host is one of the given domains or a subdomain of one. Pure,
	 * so the match rule is testable on its own.
	 *
	 * @param array<int,string> $domains
	 */
	public static function host_matches( string $host, array $domains ): bool {
		$host = strtolower( trim( $host ) );
		if ( '' === $host ) {
			return false;
		}
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}
		foreach ( $domains as $domain ) {
			$domain = strtolower( (string) $domain );
			if ( '' === $domain ) {
				continue;
			}
			if ( $host === $domain || str_ends_with( $host, '.' . $domain ) ) {
				return true;
			}
		}
		return false;
	}

	public static function is_listed( string $host ): bool {
		return self::host_matches( $host, self::listed() );
	}

	/**
	 * Hosts the admin blocked, canonical and lowercase.
	 *
	 * @return array<int,string>
	 */
	public static function blocked(): array {
		$stored = get_option( self::OPTION, [] );
		if ( ! is_array( $stored ) ) {
			return [];
		}
		$out = [];
		foreach ( $stored as $host ) {
			$host = vireo_canonical_host( (string) $host );
			if ( '' !== $host && ! in_array( $host, $out, true ) ) {
				$out[] = $host;
			}
		}
		return $out;
	}

	public static function is_blocked( string $host ): bool {
		return self::host_matches( $host, self::blocked() );
	}

	/** Listed or blocked: the hits are filtered and the host is hidden. */
	public static function is_spam( string $host ): bool {
		return self::is_blocked( $host ) || self::is_listed( $host );
	}

	/**
	 * Whether a referrer row may be named on a page anyone can read (the
	 * public dashboard, [vireo_top_referrers]). A handful of scripted beacons
	 * with a made-up referrer is enough to reach a pageview minimum, and the
	 * junk detection above only starts at JUNK_MIN_PAGEVIEWS, so a public
	 * page also wants the host seen on more than one day and by more than a
	 * couple of visitors, and never a host that is spam or suspected junk.
	 * Admin reports list everything, tagged.
	 *
	 * @param array<string,mixed> $row      A Dashboard::get_top_referrers() row.
	 * @param array<int,string>   $suspects From suspects().
	 */
	public static function is_public_referrer( array $row, array $suspects = [] ): bool {
		$host = (string) ( $row['host'] ?? '' );
		if ( '' === $host || ! empty( $row['suspect'] ) || in_array( $host, $suspects, true ) ) {
			return false;
		}
		if ( (int) ( $row['days'] ?? 0 ) < self::PUBLIC_MIN_DAYS || (int) ( $row['visitors'] ?? 0 ) < self::PUBLIC_MIN_VISITORS ) {
			return false;
		}
		return ! self::is_spam( $host );
	}

	/** @return bool Whether the list changed. */
	public static function block( string $host ): bool {
		$host = vireo_canonical_host( $host );
		if ( '' === $host || 1 !== preg_match( '/^[a-z0-9.-]+$/', $host ) ) {
			return false;
		}
		$list = self::blocked();
		if ( in_array( $host, $list, true ) ) {
			return false;
		}
		$list[] = $host;
		update_option( self::OPTION, $list, false );
		self::forget_reports();
		return true;
	}

	/** @return bool Whether the list changed. */
	public static function unblock( string $host ): bool {
		$host = vireo_canonical_host( $host );
		$list = self::blocked();
		$kept = array_values( array_filter( $list, static fn( string $h ): bool => $h !== $host ) );
		if ( count( $kept ) === count( $list ) ) {
			return false;
		}
		update_option( self::OPTION, $kept, false );
		self::forget_reports();
		return true;
	}

	/**
	 * Drop rows whose host is spam or the site's own. For the report readers:
	 * the bundled list is too long for a SQL NOT IN, and the rows are already
	 * in memory.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @param string                         $key  The key holding the host.
	 * @return array<int,array<string,mixed>>
	 */
	public static function strip( array $rows, string $key = 'host' ): array {
		$own = function_exists( 'vireo_own_hosts' ) ? vireo_own_hosts() : [];
		return array_values(
			array_filter(
				$rows,
				static function ( $row ) use ( $key, $own ): bool {
					$host = is_array( $row ) ? (string) ( $row[ $key ] ?? '' ) : (string) ( $row->$key ?? '' );
					$canon = vireo_canonical_host( $host );
					if ( '' !== $canon && in_array( $canon, $own, true ) ) {
						return false;
					}
					return ! self::is_spam( $host );
				}
			)
		);
	}

	/**
	 * The engagement a referrer's visits showed over a window, summarised
	 * from the rollups, for self::looks_like_junk().
	 *
	 * @param array<int,string> $hosts Stored hosts (u.url values).
	 * @return array<string,array{host:string,pageviews:int,visitors:int,days:int,post_pageviews:int,top_landing:int,landings:int,first_seen:string,site_first_seen:string,own:bool}>
	 */
	public static function profiles( array $hosts, string $start, string $end ): array {
		global $wpdb;

		$hosts = array_values( array_unique( array_filter( array_map( 'strval', $hosts ) ) ) );
		if ( [] === $hosts ) {
			return [];
		}
		$placeholders = implode( ',', array_fill( 0, count( $hosts ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built from a counted array; callers cache
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT u.url AS host,
					SUM(CASE WHEN s.date BETWEEN %s AND %s THEN s.pageviews ELSE 0 END) AS pageviews,
					SUM(CASE WHEN s.date BETWEEN %s AND %s THEN s.visitors ELSE 0 END) AS visitors,
					SUM(CASE WHEN s.date BETWEEN %s AND %s AND s.pageviews > 0 THEN 1 ELSE 0 END) AS days,
					MIN(s.date) AS first_seen
				 FROM %i s JOIN %i u ON u.id = s.url_id
				 WHERE u.url IN ($placeholders)
				 GROUP BY u.url",
				array_merge( [ $start, $end, $start, $end, $start, $end, Sites::table( 'referrer_stats' ), Sites::table( 'referrer_urls' ) ], $hosts )
			),
			ARRAY_A
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built from a counted array; callers cache
		$posts = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT u.url AS host, s.post_id, SUM(s.pageviews) AS pageviews
				 FROM %i s JOIN %i u ON u.id = s.url_id
				 WHERE s.date BETWEEN %s AND %s AND s.post_id > 0 AND u.url IN ($placeholders)
				 GROUP BY u.url, s.post_id",
				array_merge( [ Sites::table( 'post_referrer_stats' ), Sites::table( 'referrer_urls' ), $start, $end ], $hosts )
			),
			ARRAY_A
		);
		$post_pv  = [];
		$top      = [];
		$landings = [];
		foreach ( $posts as $row ) {
			$host              = (string) $row['host'];
			$pv                = (int) $row['pageviews'];
			$post_pv[ $host ]  = ( $post_pv[ $host ] ?? 0 ) + $pv;
			$top[ $host ]      = max( $top[ $host ] ?? 0, $pv );
			$landings[ $host ] = ( $landings[ $host ] ?? 0 ) + 1;
		}

		// The day the site's referrer data starts. A host seen from then on may
		// simply predate the install, so its first day says nothing about it
		// being new.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- callers cache
		$site_first = self::data_start(
			(string) $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(date) FROM %i', Sites::table( 'referrer_stats' ) ) ),
			(int) ( vireo_get_settings()['retention_days'] ?? 730 ),
			gmdate( 'Y-m-d' )
		);
		$own_hosts  = function_exists( 'vireo_own_hosts' ) ? vireo_own_hosts() : [];

		$out = [];
		foreach ( $rows as $row ) {
			$host         = (string) $row['host'];
			$out[ $host ] = [
				'host'           => $host,
				'pageviews'      => (int) $row['pageviews'],
				'visitors'       => (int) $row['visitors'],
				'days'           => (int) $row['days'],
				'post_pageviews' => (int) ( $post_pv[ $host ] ?? 0 ),
				'top_landing'    => (int) ( $top[ $host ] ?? 0 ),
				'landings'       => (int) ( $landings[ $host ] ?? 0 ),
				'first_seen'      => (string) $row['first_seen'],
				'site_first_seen' => $site_first,
				'own'             => self::is_own_subdomain( $host, $own_hosts ),
			];
		}
		return $out;
	}

	/**
	 * The day the site's referrer data really starts, or '' when that can't be
	 * told. Retention deletes the oldest days, so when the earliest row sits at
	 * the retention cutoff it marks the purge, not the install, and every
	 * long-running host would look as old as the data.
	 *
	 * @param string $earliest       MIN(date) over the referrer rollups.
	 * @param int    $retention_days The retention setting.
	 * @param string $today          Y-m-d, UTC.
	 */
	public static function data_start( string $earliest, int $retention_days, string $today ): string {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $earliest ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $today ) ) {
			return '';
		}
		$cutoff = strtotime( $today . ' UTC' ) - $retention_days * DAY_IN_SECONDS;
		if ( strtotime( $earliest . ' UTC' ) - $cutoff <= self::JUNK_MIN_DAYS * DAY_IN_SECONDS ) {
			return '';
		}
		return $earliest;
	}

	/**
	 * Whether a host is one of the site's own subdomains (docs., shop., help.),
	 * whose links spread readers across many pages the same way search does.
	 * Matched on a whole-label suffix, so example.com.evil.net and
	 * notexample.com are not the site's.
	 *
	 * @param array<int,string> $own_hosts The site's own hosts.
	 */
	public static function is_own_subdomain( string $host, array $own_hosts ): bool {
		$host = strtolower( trim( $host ) );
		if ( '' === $host ) {
			return false;
		}
		foreach ( $own_hosts as $own ) {
			$base = (string) preg_replace( '/^www\./', '', strtolower( trim( (string) $own ) ) );
			if ( '' !== $base && ( $host === $base || str_ends_with( $host, '.' . $base ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a referrer's visits look like junk: many of them, over more than
	 * a day, every one a single pageview, almost none on a post or spread thin
	 * across many, from a host that only just appeared. Pure, so the rule can be tested against shapes.
	 *
	 * A compromised site loading pages in hidden frames, or a spoofed
	 * referrer, produces exactly this: pageviews equal to visitors on every
	 * day and landings on paths that are not posts. A newsletter or a forum
	 * thread that links to one post does not: its readers land on the post,
	 * and some of them click on.
	 *
	 * @param array{host?:string,pageviews:int,visitors:int,days:int,post_pageviews:int,top_landing?:int,landings?:int,first_seen:string} $profile
	 * @param string                                                                          $end The window's last day.
	 */
	public static function looks_like_junk( array $profile, string $end ): bool {
		$pv = (int) ( $profile['pageviews'] ?? 0 );
		if ( $pv < self::JUNK_MIN_PAGEVIEWS || (int) ( $profile['days'] ?? 0 ) < self::JUNK_MIN_DAYS ) {
			return false;
		}

		$extra = $pv - (int) ( $profile['visitors'] ?? 0 );
		if ( $extra < 0 || $extra > $pv * self::JUNK_MAX_EXTRA_SHARE ) {
			return false;
		}

		$few_on_posts = (int) ( $profile['post_pageviews'] ?? 0 ) <= $pv * self::JUNK_MAX_POST_SHARE;
		// Search engines, social networks, AI assistants and mail clients send
		// one-page visits to many posts too, and on a new install they are new.
		$host         = (string) ( $profile['host'] ?? '' );
		$known_source = self::is_known_source( $host );
		$spread_thin  = ! $known_source && empty( $profile['own'] )
			&& (int) ( $profile['landings'] ?? 0 ) >= self::JUNK_MIN_LANDINGS
			&& (int) ( $profile['top_landing'] ?? 0 ) <= $pv * self::JUNK_MAX_LANDING_SHARE;
		if ( ! $few_on_posts && ! $spread_thin ) {
			return false;
		}

		$first = (string) ( $profile['first_seen'] ?? '' );
		$site  = (string) ( $profile['site_first_seen'] ?? '' );
		if ( '' !== $first && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $first ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $site )
			&& ( strtotime( $first . ' UTC' ) - strtotime( $site . ' UTC' ) ) / DAY_IN_SECONDS < self::JUNK_MIN_DAYS ) {
			// Seen since the site's data starts: no telling whether it is new.
			return false;
		}
		if ( '' !== $first && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $first ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $end ) ) {
			$age = ( strtotime( $end . ' UTC' ) - strtotime( $first . ' UTC' ) ) / DAY_IN_SECONDS;
			if ( $age > self::JUNK_MAX_AGE_DAYS ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * A search engine, social network, AI assistant or mail service, matched
	 * strictly. The source patterns the reports use are anchored on the left
	 * only, so a host named google.spam-site.org would pass them, and the
	 * .email pseudo-host comes from a visitor's own utm_source.
	 */
	public static function is_known_source( string $host ): bool {
		$host = strtolower( trim( $host ) );
		if ( '' === $host || str_ends_with( $host, '.email' ) ) {
			return false;
		}
		if ( function_exists( 'vireo_app_referrers' ) && isset( vireo_app_referrers()[ $host ] ) ) {
			return true;
		}
		if ( class_exists( AI_Sources::class ) && '' !== AI_Sources::classify( $host ) ) {
			return true;
		}
		$brands = 'google|bing|yahoo|duckduckgo|baidu|yandex|ecosia|startpage|brave|qwant|facebook|fb|instagram|twitter|x|t|linkedin|lnkd|reddit|ycombinator|pinterest|tiktok|youtube|youtu|threads|bsky';
		if ( 1 === preg_match( '~(^|\.)(' . $brands . ')\.(com|net|org|app|be|co|in|me|[a-z]{2}|co\.[a-z]{2}|com\.[a-z]{2})$~', $host ) ) {
			return true;
		}
		return 1 === preg_match( '~^mail\.(google|yahoo|aol|proton|zoho)\.(com|[a-z]{2})$|^outlook\.(live|office|office365)\.com$|(^|\.)fastmail\.com$~', $host );
	}

	/**
	 * Which of these hosts look like junk over the window. Cached briefly:
	 * the referrer card, the drivers and the highlights all ask.
	 *
	 * @param array<int,string> $hosts Stored hosts.
	 * @return array<int,string> The suspects, as given.
	 */
	public static function suspects( array $hosts, string $start, string $end ): array {
		$hosts = array_values( array_unique( array_filter( array_map( 'strval', $hosts ) ) ) );
		if ( [] === $hosts ) {
			return [];
		}
		sort( $hosts );
		$key   = 'vireo_junk_' . md5( Sites::current() . '|' . $start . '|' . $end . '|' . implode( ',', $hosts ) );
		$found = get_transient( $key );
		if ( is_array( $found ) ) {
			return $found;
		}

		$out = [];
		foreach ( self::profiles( $hosts, $start, $end ) as $host => $profile ) {
			if ( self::looks_like_junk( $profile, $end ) ) {
				$out[] = $host;
			}
		}
		set_transient( $key, $out, 5 * MINUTE_IN_SECONDS );
		return $out;
	}

	/**
	 * Reports cache for 30 s to an hour; a block should show at once. The
	 * generation in every report key retires them wherever transients live,
	 * an object cache included, which is shared with every other site on the
	 * server and so is never flushed. The delete only frees the rows.
	 */
	private static function forget_reports(): void {
		global $wpdb;
		Dashboard::bump_cache_generation();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- clearing our own transients; the generation bump above handles any cached copy
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( '_transient_vireo_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_vireo_' ) . '%'
			)
		);
	}
}
