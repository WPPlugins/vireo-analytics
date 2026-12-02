<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * Search Console clicks beside the visits Vireo counted from Google search,
 * for one post and one range.
 */
final class Search_Console_Gap {

	/** Days Search Console has not finished reporting. Matches Search_Console::LAG_DAYS. */
	public const LAG_DAYS = 3;

	/**
	 * The range both numbers cover: the requested one, cut at the last day
	 * Search Console has finished. Null when nothing of it is left.
	 *
	 * @return array{0:string,1:string,2:bool}|null Start, end, whether days were cut.
	 */
	public static function window( string $start, string $end, int $now ): ?array {
		$last = gmdate( 'Y-m-d', $now - ( self::LAG_DAYS * DAY_IN_SECONDS ) );
		if ( $end > $last ) {
			$cut = true;
			$end = $last;
		} else {
			$cut = false;
		}
		if ( $start > $end ) {
			return null;
		}
		return [ $start, $end, $cut ];
	}

	/**
	 * Whether a stored referrer host is Google's web search: the "search"
	 * bucket Vireo reports, narrowed to Google. Mail and Gemini are other
	 * buckets, so they never get here.
	 */
	public static function is_google_search( string $host ): bool {
		$host = strtolower( $host );
		if ( 'search' !== vireo_source_type( $host ) ) {
			return false;
		}
		return 'com.google.android.googlequicksearchbox' === $host
			|| 1 === preg_match( '~(^|\.)google\.~', $host );
	}

	/**
	 * @param array<int,array{host:string,pageviews:int}> $rows Referrer hosts with their pageviews.
	 */
	public static function google_visits( array $rows ): int {
		$total = 0;
		foreach ( $rows as $row ) {
			if ( self::is_google_search( (string) ( $row['host'] ?? '' ) ) ) {
				$total += (int) ( $row['pageviews'] ?? 0 );
			}
		}
		return $total;
	}

	/**
	 * @return array{direction:string,diff:int} direction is fewer (Vireo
	 *         counted fewer than Search Console), more or same.
	 */
	public static function compare( int $clicks, int $visits ): array {
		if ( $visits === $clicks ) {
			return [ 'direction' => 'same', 'diff' => 0 ];
		}
		return [
			'direction' => $visits < $clicks ? 'fewer' : 'more',
			'diff'      => abs( $clicks - $visits ),
		];
	}

	/**
	 * Both numbers for a post, or null when Search Console is not connected,
	 * the range is all lag days, or Search Console has no rows for the page.
	 *
	 * @return array{start:string,end:string,cut:bool,clicks:int,visits:int,gap:array}|null
	 */
	public static function for_post( int $post_id, string $url, string $start, string $end, ?int $now = null ): ?array {
		if ( ! Search_Console::configured() || ! Search_Console::page_table_exists() ) {
			return null;
		}
		$win = self::window( $start, $end, $now ?? time() );
		if ( null === $win ) {
			return null;
		}
		[ $from, $to, $cut ] = $win;

		$path = Search_Console::page_path( $url );
		if ( '' === $path ) {
			return null;
		}

		global $wpdb;
		$pages = Search_Console::page_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- reporting read
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS n, COALESCE(SUM(clicks),0) AS clicks
				 FROM %i
				 WHERE page_hash = %s AND date BETWEEN %s AND %s',
				$pages,
				md5( $path ),
				$from,
				$to
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) || (int) $row['n'] < 1 ) {
			return null;
		}
		$clicks = (int) $row['clicks'];

		$stats = Sites::table( 'post_referrer_stats' );
		$urls  = Sites::table( 'referrer_urls' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- schema probe
		$have = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $stats ) ) === $stats;
		$rows = [];
		if ( $have ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- reporting read
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT u.url AS host, SUM(s.pageviews) AS pageviews
					 FROM %i s
					 JOIN %i u ON u.id = s.url_id
					 WHERE s.post_id = %d AND s.date BETWEEN %s AND %s
					 GROUP BY u.url',
					$stats,
					$urls,
					$post_id,
					$from,
					$to
				),
				ARRAY_A
			);
		}
		$visits = self::google_visits( $rows );

		return [
			'start'  => $from,
			'end'    => $to,
			'cut'    => $cut,
			'clicks' => $clicks,
			'visits' => $visits,
			'gap'    => self::compare( $clicks, $visits ),
		];
	}
}
