<?php
/**
 * Session shape, read back from the daily totals.
 *
 * Answers where readers arrive, where they leave, how many pages they read and
 * how often they read only one. Deliberately cannot answer "show me what this
 * visitor did", because nothing stores the order of pages anyone read.
 */

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class Session_Stats {

	/**
	 * @return array{sessions:int, bounces:int, pageviews:int, bounce_rate:?float, pages_per_visit:?float}
	 */
	public static function summary( string $start, string $end ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- reporting read
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT IFNULL(SUM(sessions),0) AS sessions, IFNULL(SUM(bounces),0) AS bounces, IFNULL(SUM(pageviews),0) AS pageviews
				 FROM %i WHERE date BETWEEN %s AND %s',
				$wpdb->prefix . 'va_session_stats',
				$start,
				$end
			),
			ARRAY_A
		);

		$sessions  = (int) ( $row['sessions'] ?? 0 );
		$bounces   = (int) ( $row['bounces'] ?? 0 );
		$pageviews = (int) ( $row['pageviews'] ?? 0 );

		return [
			'sessions'        => $sessions,
			'bounces'         => $bounces,
			'pageviews'       => $pageviews,
			// Null rather than zero when there is nothing to divide, so the
			// dashboard can stay quiet instead of reporting a 0% bounce rate
			// on a site with no visits.
			'bounce_rate'     => $sessions > 0 ? round( ( $bounces / $sessions ) * 100, 1 ) : null,
			'pages_per_visit' => $sessions > 0 ? round( $pageviews / $sessions, 2 ) : null,
		];
	}

	/**
	 * Busiest entry or exit pages.
	 *
	 * @param string $which 'entries' or 'exits'.
	 * @return array<int,array{path:string,count:int}>
	 */
	public static function top_pages( string $start, string $end, string $which = 'entries', int $limit = 10 ): array {
		global $wpdb;

		$column = ( 'exits' === $which ) ? 'exits' : 'entries';
		$limit  = max( 1, min( 100, $limit ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $column is one of two literals chosen above
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.path AS path, SUM(e.{$column}) AS total
				 FROM %i e INNER JOIN %i p ON p.id = e.path_id
				 WHERE e.date BETWEEN %s AND %s
				 GROUP BY p.path HAVING total > 0
				 ORDER BY total DESC LIMIT %d",
				$wpdb->prefix . 'va_entry_exit_stats',
				$wpdb->prefix . 'va_paths',
				$start,
				$end,
				$limit
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return [];
		}

		return array_map(
			static function ( array $r ): array {
				return [
					'path'  => (string) ( $r['path'] ?? '' ),
					'count' => (int) ( $r['total'] ?? 0 ),
				];
			},
			$rows
		);
	}
}
