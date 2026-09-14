<?php

namespace VireoAnalytics\Importers;

defined( 'ABSPATH' ) || exit;

/**
 * Import history from WP Statistics.
 *
 * Pageviews per path come from the pages table, which is already aggregated by
 * day. Visitors come from the visitor table, which holds one row per visitor
 * per day, so a daily count is a straight row count and needs no dedupe.
 *
 * Both tools scope a visitor to a single day, so the numbers carry over
 * without being reinterpreted.
 */
final class WP_Statistics_Importer extends Importer_Base {

	public function slug(): string {
		return 'wp-statistics';
	}

	public function name(): string {
		return __( 'WP Statistics', 'vireo-analytics' );
	}

	public function is_available(): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'statistics_pages';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- existence probe
		return (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}

	public function count_records(): int {
		global $wpdb;
		if ( ! $this->is_available() ) {
			return 0;
		}
		$table = $wpdb->prefix . 'statistics_pages';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT date) FROM %i', $table ) );
	}

	private function visitor_table_exists(): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'statistics_visitor';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- existence probe
		return (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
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
				'label'       => __( 'No WP Statistics data found.', 'vireo-analytics' ),
			];
		}

		$pages    = $wpdb->prefix . 'statistics_pages';
		$visitors = $wpdb->prefix . 'statistics_visitor';
		$limit    = max( 1, min( 30, $limit ) );
		$has_v    = $this->visitor_table_exists();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
		$dates = (array) $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT date FROM %i ORDER BY date ASC LIMIT %d OFFSET %d',
				$pages,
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
				'label'       => __( 'WP Statistics import complete.', 'vireo-analytics' ),
			];
		}

		foreach ( $dates as $date ) {
			$date = (string) $date;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
			$pageviews = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT IFNULL(SUM(count),0) FROM %i WHERE date = %s', $pages, $date )
			);

			$day_visitors = 0;
			if ( $has_v ) {
				// One row per visitor per day in WP Statistics, so this is already
				// a unique daily count.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
				$day_visitors = (int) $wpdb->get_var(
					$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE last_counter = %s', $visitors, $date )
				);
			}

			$this->upsert_site_stats( $date, $day_visitors, $pageviews );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
			$rows_raw = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT uri, id, SUM(count) AS views FROM %i WHERE date = %s GROUP BY uri, id',
					$pages,
					$date
				),
				ARRAY_A
			);

			$rows = [];
			foreach ( $rows_raw as $row ) {
				$path = (string) $row['uri'];
				if ( '' === $path ) {
					continue;
				}
				if ( '/' !== $path[0] ) {
					$path = '/' . $path;
				}
				$rows[] = [
					'date'      => $date,
					'path'      => $path,
					// WP Statistics stores the post id alongside the uri where it
					// knows one; fall back to resolving the path.
					'post_id'   => (int) $row['id'] > 0 ? (int) $row['id'] : (int) url_to_postid( home_url( $path ) ),
					'pageviews' => (int) $row['views'],
					'visitors'  => 0,
				];
			}
			if ( $rows ) {
				$this->upsert_post_stats_bulk( $rows );
			}

			// Referrers, from the visitor table. Internal ones are dropped.
			if ( $has_v ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
				$refs = (array) $wpdb->get_results(
					$wpdb->prepare(
						'SELECT referred, COUNT(*) AS hits FROM %i WHERE last_counter = %s AND referred <> %s GROUP BY referred',
						$visitors,
						$date,
						''
					),
					ARRAY_A
				);

				$site_host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
				$ref_rows  = [];
				foreach ( $refs as $row ) {
					$host = (string) wp_parse_url( (string) $row['referred'], PHP_URL_HOST );
					if ( '' === $host || strtolower( $host ) === strtolower( $site_host ) ) {
						continue;
					}
					$ref_rows[] = [
						'date'      => $date,
						'host'      => $host,
						'pageviews' => (int) $row['hits'],
						'visitors'  => (int) $row['hits'],
					];
				}
				if ( $ref_rows ) {
					$this->upsert_referrer_stats_bulk( $ref_rows );
				}

				// Countries. WP Statistics stores a two-letter code in `location`.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
				$geo = (array) $wpdb->get_results(
					$wpdb->prepare(
						'SELECT location, COUNT(*) AS hits FROM %i WHERE last_counter = %s AND location <> %s GROUP BY location',
						$visitors,
						$date,
						''
					),
					ARRAY_A
				);
				foreach ( $geo as $row ) {
					$code = strtoupper( substr( (string) $row['location'], 0, 2 ) );
					if ( 2 !== strlen( $code ) ) {
						continue;
					}
					$this->upsert_geo_stats( $date, $code, (int) $row['hits'], (int) $row['hits'] );
				}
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
			'label'       => sprintf( __( 'Imported %1$d of %2$d days from WP Statistics.', 'vireo-analytics' ), $next, $total ),
		];
	}
}
