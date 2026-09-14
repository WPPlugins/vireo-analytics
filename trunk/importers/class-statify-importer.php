<?php

namespace VireoAnalytics\Importers;

defined( 'ABSPATH' ) || exit;

/**
 * Import history from Statify.
 *
 * Statify keeps one row per view with three columns: the date, the referrer,
 * and the path. There is no visitor concept at all, which is deliberate on
 * their part, so visitors are imported as zero rather than invented. Pageviews
 * and referrers come across intact.
 */
final class Statify_Importer extends Importer_Base {

	public function slug(): string {
		return 'statify';
	}

	public function name(): string {
		return __( 'Statify', 'vireo-analytics' );
	}

	public function is_available(): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'statify';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- existence probe
		return (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}

	public function count_records(): int {
		global $wpdb;
		if ( ! $this->is_available() ) {
			return 0;
		}
		$table = $wpdb->prefix . 'statify';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT created) FROM %i', $table ) );
	}

	/**
	 * One chunk is a run of days. Statify stores a row per view, so the work is
	 * grouping by date and by path.
	 *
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
				'label'       => __( 'No Statify data found.', 'vireo-analytics' ),
			];
		}

		$table = $wpdb->prefix . 'statify';
		$limit = max( 1, min( 30, $limit ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
		$dates = (array) $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT created FROM %i ORDER BY created ASC LIMIT %d OFFSET %d',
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
				'label'       => __( 'Statify import complete.', 'vireo-analytics' ),
			];
		}

		foreach ( $dates as $date ) {
			$date = (string) $date;

			// Daily totals. Statify has no visitor identity, so visitors stay 0
			// rather than being guessed at from row counts.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
			$pageviews = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE created = %s', $table, $date )
			);
			$this->upsert_site_stats( $date, 0, $pageviews );

			// Per-path totals.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
			$paths = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT target AS path, COUNT(*) AS views FROM %i WHERE created = %s AND target <> %s GROUP BY target',
					$table,
					$date,
					''
				),
				ARRAY_A
			);

			$rows = [];
			foreach ( $paths as $row ) {
				$rows[] = [
					'date'      => $date,
					'path'      => (string) $row['path'],
					'post_id'   => (int) url_to_postid( home_url( (string) $row['path'] ) ),
					'pageviews' => (int) $row['views'],
					'visitors'  => 0,
				];
			}
			if ( $rows ) {
				$this->upsert_post_stats_bulk( $rows );
			}

			// Referrers, external only. Statify already excludes internal ones.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
			$referrers = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT referrer, COUNT(*) AS views FROM %i WHERE created = %s AND referrer <> %s GROUP BY referrer',
					$table,
					$date,
					''
				),
				ARRAY_A
			);

			$ref_rows = [];
			foreach ( $referrers as $row ) {
				$host = (string) wp_parse_url( (string) $row['referrer'], PHP_URL_HOST );
				if ( '' === $host ) {
					continue;
				}
				$ref_rows[] = [
					'date'      => $date,
					'host'      => $host,
					'pageviews' => (int) $row['views'],
					'visitors'  => 0,
				];
			}
			if ( $ref_rows ) {
				$this->upsert_referrer_stats_bulk( $ref_rows );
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
			'label'       => sprintf( __( 'Imported %1$d of %2$d days from Statify.', 'vireo-analytics' ), $next, $total ),
		];
	}
}
