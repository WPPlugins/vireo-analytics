<?php

namespace VireoAnalytics\Importers;

defined( 'ABSPATH' ) || exit;

/**
 * Import history from Independent Analytics.
 *
 * Views carry a datetime and a resource id; the resource table holds the path
 * and, for singular content, the post id. Sessions carry the visitor id, so a
 * daily visitor count is the number of distinct visitors whose views fall on
 * that day.
 *
 * Note on visitor counts: Independent Analytics identifies a visitor with a
 * hash that, on a default install, never rotates, so its own reports can
 * recognise someone across months. Vireo scopes a visitor to a day. Importing
 * per-day distinct visitors is the closest honest translation; monthly totals
 * will read higher here than they did there, and that is the difference in
 * definition rather than a fault in the import.
 */
final class Independent_Analytics_Importer extends Importer_Base {

	public function slug(): string {
		return 'independent-analytics';
	}

	public function name(): string {
		return __( 'Independent Analytics', 'vireo-analytics' );
	}

	private function views_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'independent_analytics_views';
	}

	public function is_available(): bool {
		global $wpdb;
		$table = $this->views_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- existence probe
		return (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}

	public function count_records(): int {
		global $wpdb;
		if ( ! $this->is_available() ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(DISTINCT DATE(viewed_at)) FROM %i', $this->views_table() )
		);
	}

	/**
	 * @param array<string,mixed> $params
	 * @return array<string,mixed>
	 */
	public function import_chunk( array $params, int $offset, int $limit ): array {
		global $wpdb;

		$total = $this->count_records();
		if ( 0 === $total ) {
			return [
				'done'        => true,
				'processed'   => 0,
				'total'       => 0,
				'next_offset' => 0,
				'label'       => __( 'No Independent Analytics data found.', 'vireo-analytics' ),
			];
		}

		$views     = $this->views_table();
		$resources = $wpdb->prefix . 'independent_analytics_resources';
		$sessions  = $wpdb->prefix . 'independent_analytics_sessions';
		$limit     = max( 1, min( 30, $limit ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
		$dates = (array) $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT DATE(viewed_at) AS d FROM %i ORDER BY d ASC LIMIT %d OFFSET %d',
				$views,
				$limit,
				$offset
			)
		);

		if ( ! $dates ) {
			return [
				'done'        => true,
				'processed'   => $offset,
				'total'       => $total,
				'next_offset' => $offset,
				'label'       => __( 'Independent Analytics import complete.', 'vireo-analytics' ),
			];
		}

		foreach ( $dates as $date ) {
			$date = (string) $date;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
			$pageviews = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE DATE(viewed_at) = %s', $views, $date )
			);

			// Distinct visitors whose views land on this day, via the session row.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
			$visitors = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(DISTINCT s.visitor_id) FROM %i v
					 INNER JOIN %i s ON s.session_id = v.session_id
					 WHERE DATE(v.viewed_at) = %s',
					$views,
					$sessions,
					$date
				)
			);

			$this->upsert_site_stats( $date, $visitors, $pageviews );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
			$rows_raw = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT r.resource AS path, r.singular_id AS post_id, COUNT(*) AS pageviews
					 FROM %i v INNER JOIN %i r ON r.id = v.resource_id
					 WHERE DATE(v.viewed_at) = %s
					 GROUP BY r.resource, r.singular_id',
					$views,
					$resources,
					$date
				),
				ARRAY_A
			);

			$rows = [];
			foreach ( $rows_raw as $row ) {
				$path = (string) $row['path'];
				if ( '' === $path ) {
					continue;
				}
				if ( '/' !== $path[0] ) {
					$path = '/' . $path;
				}
				$rows[] = [
					'date'      => $date,
					'path'      => $path,
					'post_id'   => (int) $row['post_id'],
					'pageviews' => (int) $row['pageviews'],
					'visitors'  => 0,
				];
			}
			if ( $rows ) {
				$this->upsert_post_stats_bulk( $rows );
			}

			$this->assert_no_db_error();
		}

		$next = $offset + count( $dates );

		return [
			'done'        => $next >= $total,
			'processed'   => $next,
			'total'       => $total,
			'next_offset' => $next,
			/* translators: 1: days imported, 2: total days. */
			'label'       => sprintf( __( 'Imported %1$d of %2$d days from Independent Analytics.', 'vireo-analytics' ), $next, $total ),
		];
	}
}
