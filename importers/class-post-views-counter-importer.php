<?php

namespace VireoAnalytics\Importers;

defined( 'ABSPATH' ) || exit;

/**
 * Import history from Post Views Counter.
 *
 * Its post_views table keeps one row per post, period type and period. Type 0
 * is a day (period 20250314), types 1 to 3 are the week, month and year the
 * same views also roll into, and type 4 is the running total. Only the daily
 * rows are dated, so only those come across: the week, month, year and total
 * rows hold the same views again, and the part of a total with no daily row
 * behind it has no date to put it on. Placing it on any one day would show up
 * as a spike that never happened.
 *
 * The table has no path, only the post id, so each post's path is its
 * permalink. Posts that no longer exist still count in the day's site total.
 * Post Views Counter has no visitor figure per post (its visits are site-wide
 * sessions), so visitors are imported as zero rather than invented.
 */
final class Post_Views_Counter_Importer extends Importer_Base {

	/** @var array<int,string> Post id => path, '' when the post has none. */
	private array $paths = [];

	public function slug(): string {
		return 'post-views-counter';
	}

	public function name(): string {
		return __( 'Post Views Counter', 'vireo-analytics' );
	}

	public function is_available(): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'post_views';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- existence probe
		if ( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return false;
		}
		// A table holding only totals has no dated views to bring in.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-row probe on the source table
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE type = 0 AND LENGTH(period) = 8 LIMIT 1', $table ) );
	}

	public function count_records(): int {
		global $wpdb;
		if ( ! $this->is_available() ) {
			return 0;
		}
		$table = $wpdb->prefix . 'post_views';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT period) FROM %i WHERE type = 0 AND LENGTH(period) = 8', $table ) );
	}

	/**
	 * One chunk is a run of days.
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
				'label'       => __( 'No Post Views Counter data found.', 'vireo-analytics' ),
			];
		}

		$table = $wpdb->prefix . 'post_views';
		$limit = max( 1, min( 30, $limit ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
		$periods = (array) $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT period FROM %i WHERE type = 0 AND LENGTH(period) = 8 ORDER BY period ASC LIMIT %d OFFSET %d',
				$table,
				$limit,
				$offset
			)
		);

		if ( ! $periods ) {
			return [
				'done'        => true,
				'processed'   => $offset,
				'total'       => $total,
				'next_offset' => $offset,
				'label'       => __( 'Post Views Counter import complete.', 'vireo-analytics' ),
			];
		}

		foreach ( $periods as $period ) {
			$date = self::period_date( (string) $period );
			if ( '' === $date ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
			$posts = (array) $wpdb->get_results(
				$wpdb->prepare( 'SELECT id, count FROM %i WHERE type = 0 AND period = %s', $table, (string) $period ),
				ARRAY_A
			);

			$rows  = [];
			$total_views = 0;
			foreach ( $posts as $post ) {
				$views        = (int) $post['count'];
				$total_views += $views;
				$path         = $this->post_path( (int) $post['id'] );
				if ( '' === $path || $views < 1 ) {
					continue;
				}
				$rows[] = [
					'date'      => $date,
					'path'      => $path,
					'post_id'   => (int) $post['id'],
					'pageviews' => $views,
					'visitors'  => 0,
				];
			}

			$this->upsert_site_stats( $date, 0, $total_views );
			if ( $rows ) {
				$this->upsert_post_stats_bulk( $rows );
			}

			$this->assert_no_db_error();
		}

		$next = $offset + count( $periods );

		return [
			'done'        => $next >= $total,
			'processed'   => $next,
			'total'       => $total,
			'next_offset' => $next,
			/* translators: 1: days imported, 2: total days. */
			'label'       => sprintf( _n( 'Imported %1$d of %2$d day from Post Views Counter.', 'Imported %1$d of %2$d days from Post Views Counter.', $total, 'vireo-analytics' ), $next, $total ),
		];
	}

	public function carries(): string {
		return __( 'Brings across daily pageviews for the site and for each of your posts. Visitor figures come from the days Vireo records itself.', 'vireo-analytics' );
	}

	/**
	 * A day period (20250314) as 2025-03-14, or '' when it isn't a real date.
	 */
	public static function period_date( string $period ): string {
		if ( ! preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $period, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return '';
		}
		return $m[1] . '-' . $m[2] . '-' . $m[3];
	}

	private function post_path( int $post_id ): string {
		if ( ! isset( $this->paths[ $post_id ] ) ) {
			$url                      = get_permalink( $post_id );
			$path                     = $url ? (string) wp_parse_url( (string) $url, PHP_URL_PATH ) : '';
			$this->paths[ $post_id ] = '' === $path ? '' : ( '/' === $path[0] ? $path : '/' . $path );
		}
		return $this->paths[ $post_id ];
	}
}
