<?php
namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class Click_Stats {

	/**
	 * Most-clicked links and buttons for a range, with the same rows' counts for
	 * the previous period when asked.
	 *
	 * @return array<int, array{kind:string, page:string, target:string, label:string, clicks:int, prior:?int}>
	 */
	public static function top( string $start, string $end, int $limit = 10, bool $with_compare = false ): array {
		global $wpdb;
		$table = Sites::table( 'click_stats' );
		if ( ! Aggregator::table_ready( $table ) ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregator output, short-lived admin query
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT click_hash, MAX(page) AS page, MAX(target) AS target, MAX(label) AS label,
				        MAX(kind) AS kind, SUM(clicks) AS total
				 FROM %i
				 WHERE date BETWEEN %s AND %s
				 GROUP BY click_hash
				 ORDER BY total DESC, click_hash
				 LIMIT %d',
				$table,
				$start,
				$end,
				max( 1, min( 100, $limit ) )
			),
			ARRAY_A
		);
		$rows = is_array( $rows ) ? $rows : [];

		$prior = [];
		if ( $with_compare && [] !== $rows ) {
			[ $ps, $pe ] = Dashboard::compare_range( $start, $end );
			$hashes      = array_column( $rows, 'click_hash' );
			$weight      = Dashboard::compare_weight( $start, $end );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders are generated from the row count
			$p_rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT click_hash, SUM(clicks) AS total FROM %i WHERE date BETWEEN %s AND %s AND click_hash IN (' . implode( ',', array_fill( 0, count( $hashes ), '%s' ) ) . ') GROUP BY click_hash',
					...array_merge( [ $table, $ps, $pe ], $hashes )
				),
				ARRAY_A
			);
			foreach ( (array) $p_rows as $r ) {
				$prior[ (string) $r['click_hash'] ] = (int) round( (int) $r['total'] * $weight );
			}
		}

		$out = [];
		foreach ( $rows as $r ) {
			$out[] = [
				'kind'   => (string) $r['kind'],
				'page'   => (string) $r['page'],
				'target' => (string) $r['target'],
				'label'  => (string) $r['label'],
				'clicks' => (int) $r['total'],
				'prior'  => $with_compare ? ( $prior[ (string) $r['click_hash'] ] ?? 0 ) : null,
			];
		}
		return $out;
	}
}
