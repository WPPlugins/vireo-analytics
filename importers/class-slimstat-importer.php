<?php

namespace VireoAnalytics\Importers;

defined( 'ABSPATH' ) || exit;

/**
 * Import history from SlimStat Analytics.
 *
 * One row per pageview, with a unix timestamp in `dt`, the path in `resource`,
 * the post id in `content_id`, the referrer in `referer`, and a two-letter
 * country code. Visitors are counted per day by distinct `ip`, which is how
 * SlimStat's own daily reports count them.
 *
 * Timestamps are bucketed in the site's timezone rather than UTC, so evening
 * traffic is not filed under the following day anywhere east of Greenwich.
 */
final class SlimStat_Importer extends Importer_Base {

	public function slug(): string {
		return 'slimstat';
	}

	public function name(): string {
		return __( 'SlimStat Analytics', 'vireo-analytics' );
	}

	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'slim_stats';
	}

	private function tz_offset(): int {
		$tz = function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );
		return (int) $tz->getOffset( new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) );
	}

	public function is_available(): bool {
		global $wpdb;
		$table = $this->table();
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
			$wpdb->prepare(
				'SELECT COUNT(DISTINCT DATE(FROM_UNIXTIME(dt + %d))) FROM %i',
				$this->tz_offset(),
				$this->table()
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
				'label'       => __( 'No SlimStat data found.', 'vireo-analytics' ),
			];
		}

		$table = $this->table();
		$limit = max( 1, min( 30, $limit ) );
		$tz    = $this->tz_offset();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
		$dates = (array) $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT DATE(FROM_UNIXTIME(dt + %d)) AS d FROM %i ORDER BY d ASC LIMIT %d OFFSET %d',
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
				'label'       => __( 'SlimStat import complete.', 'vireo-analytics' ),
			];
		}

		$site_host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );

		foreach ( $dates as $date ) {
			$date = (string) $date;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
			$totals = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT COUNT(*) AS pageviews, COUNT(DISTINCT ip) AS visitors
					 FROM %i WHERE DATE(FROM_UNIXTIME(dt + %d)) = %s',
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
					'SELECT resource, content_id, COUNT(*) AS pageviews, COUNT(DISTINCT ip) AS visitors
					 FROM %i WHERE DATE(FROM_UNIXTIME(dt + %d)) = %s AND resource <> %s
					 GROUP BY resource, content_id',
					$table,
					$tz,
					$date,
					''
				),
				ARRAY_A
			);

			$rows = [];
			foreach ( $rows_raw as $row ) {
				$path = (string) $row['resource'];
				if ( '' === $path ) {
					continue;
				}
				if ( 0 === strpos( $path, 'http' ) ) {
					$path = (string) wp_parse_url( $path, PHP_URL_PATH );
				}
				if ( '' === $path || '/' !== $path[0] ) {
					continue;
				}
				$rows[] = [
					'date'      => $date,
					'path'      => $path,
					'post_id'   => (int) $row['content_id'],
					'pageviews' => (int) $row['pageviews'],
					'visitors'  => (int) $row['visitors'],
				];
			}
			if ( $rows ) {
				$this->upsert_post_stats_bulk( $rows );
			}

			// Referrers, external only.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
			$refs = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT referer, COUNT(*) AS pageviews, COUNT(DISTINCT ip) AS visitors
					 FROM %i WHERE DATE(FROM_UNIXTIME(dt + %d)) = %s AND referer <> %s
					 GROUP BY referer',
					$table,
					$tz,
					$date,
					''
				),
				ARRAY_A
			);

			$ref_rows = [];
			foreach ( $refs as $row ) {
				$host = (string) wp_parse_url( (string) $row['referer'], PHP_URL_HOST );
				if ( '' === $host || strtolower( $host ) === strtolower( $site_host ) ) {
					continue;
				}
				$ref_rows[] = [
					'date'      => $date,
					'host'      => $host,
					'pageviews' => (int) $row['pageviews'],
					'visitors'  => (int) $row['visitors'],
				];
			}
			if ( $ref_rows ) {
				$this->upsert_referrer_stats_bulk( $ref_rows );
			}

			// Countries.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
			$geo = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT country, COUNT(*) AS pageviews, COUNT(DISTINCT ip) AS visitors
					 FROM %i WHERE DATE(FROM_UNIXTIME(dt + %d)) = %s AND country <> %s
					 GROUP BY country',
					$table,
					$tz,
					$date,
					''
				),
				ARRAY_A
			);
			foreach ( $geo as $row ) {
				$code = strtoupper( substr( (string) $row['country'], 0, 2 ) );
				if ( 2 !== strlen( $code ) || 'XX' === $code ) {
					continue;
				}
				$this->upsert_geo_stats( $date, $code, (int) $row['visitors'], (int) $row['pageviews'] );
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
			'label'       => sprintf( __( 'Imported %1$d of %2$d days from SlimStat.', 'vireo-analytics' ), $next, $total ),
		];
	}
}
