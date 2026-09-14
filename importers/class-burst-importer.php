<?php

namespace VireoAnalytics\Importers;

defined( 'ABSPATH' ) || exit;

/**
 * Import history from Burst Statistics.
 *
 * Burst stores one row per hit with a unix timestamp and a visitor id, so both
 * pageviews and daily visitors can be derived directly. Burst's own readme
 * states its data cannot be imported from other tools; going the other way is
 * only a matter of reading its tables.
 *
 * Dates are bucketed in the site's timezone to match how Burst reports them,
 * rather than in UTC, which would file evening traffic under the wrong day for
 * anywhere east of Greenwich.
 */
final class Burst_Importer extends Importer_Base {

	public function slug(): string {
		return 'burst';
	}

	public function name(): string {
		return __( 'Burst Statistics', 'vireo-analytics' );
	}

	public function is_available(): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'burst_statistics';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- existence probe
		return (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}

	/**
	 * Offset in seconds between UTC and the site's timezone, for bucketing.
	 */
	private function tz_offset(): int {
		$tz = function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );
		return (int) $tz->getOffset( new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) );
	}

	public function count_records(): int {
		global $wpdb;
		if ( ! $this->is_available() ) {
			return 0;
		}
		$table  = $wpdb->prefix . 'burst_statistics';
		$offset = $this->tz_offset();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(DISTINCT DATE(FROM_UNIXTIME(time + %d))) FROM %i',
				$offset,
				$table
			)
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
				'label'       => __( 'No Burst Statistics data found.', 'vireo-analytics' ),
			];
		}

		$table = $wpdb->prefix . 'burst_statistics';
		$limit = max( 1, min( 30, $limit ) );
		$tz    = $this->tz_offset();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
		$dates = (array) $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT DATE(FROM_UNIXTIME(time + %d)) AS d FROM %i ORDER BY d ASC LIMIT %d OFFSET %d',
				$tz,
				$table,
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
				'label'       => __( 'Burst Statistics import complete.', 'vireo-analytics' ),
			];
		}

		foreach ( $dates as $date ) {
			$date = (string) $date;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
			$totals = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT COUNT(*) AS pageviews, COUNT(DISTINCT uid_id) AS visitors
					 FROM %i WHERE DATE(FROM_UNIXTIME(time + %d)) = %s',
					$table,
					$tz,
					$date
				),
				ARRAY_A
			);

			$this->upsert_site_stats(
				$date,
				(int) ( $totals['visitors'] ?? 0 ),
				(int) ( $totals['pageviews'] ?? 0 )
			);

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
			$rows_raw = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT page_url, page_id, COUNT(*) AS pageviews, COUNT(DISTINCT uid_id) AS visitors
					 FROM %i WHERE DATE(FROM_UNIXTIME(time + %d)) = %s GROUP BY page_url, page_id',
					$table,
					$tz,
					$date
				),
				ARRAY_A
			);

			$rows = [];
			foreach ( $rows_raw as $row ) {
				$path = (string) $row['page_url'];
				if ( '' === $path ) {
					continue;
				}
				// Burst stores the path, but some setups record a full URL.
				if ( 0 === strpos( $path, 'http' ) ) {
					$path = (string) wp_parse_url( $path, PHP_URL_PATH );
				}
				if ( '' === $path || '/' !== $path[0] ) {
					continue;
				}
				$rows[] = [
					'date'      => $date,
					'path'      => $path,
					'post_id'   => (int) $row['page_id'],
					'pageviews' => (int) $row['pageviews'],
					'visitors'  => (int) $row['visitors'],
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
			'label'       => sprintf( __( 'Imported %1$d of %2$d days from Burst Statistics.', 'vireo-analytics' ), $next, $total ),
		];
	}
}
