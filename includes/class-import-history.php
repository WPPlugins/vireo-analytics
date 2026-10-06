<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * What has already been imported, and from where.
 *
 * Every importer writes with `pageviews = pageviews + VALUES(pageviews)`, so a
 * range imported twice is counted twice. Nothing recorded what had been brought
 * in, so the only protection was a sentence of warning text above the button
 * and whatever the person happened to remember.
 *
 * This does not make an import reversible. Undoing one means knowing which
 * source contributed which part of each row, across every rollup table, and
 * that is not recorded. What it does is stop the common way people get there:
 * running a range that overlaps one already imported, without being told.
 */
final class Import_History {

	private const OPTION = 'vireo_import_history';

	/** Keep the list from growing without bound on a site that imports often. */
	private const MAX_ENTRIES = 100;

	/**
	 * `start`/`end` are the range that was asked for, empty when the importer
	 * takes everything. `first`/`last`, `days` and `pageviews` are what was
	 * actually written. Entries recorded by earlier versions have none of those, and
	 * read as zero and empty.
	 *
	 * @return array<int,array{source:string,start:string,end:string,at:int,user:int,first:string,last:string,days:int,pageviews:int}>
	 */
	public static function all( string $source = '' ): array {
		$rows = get_option( self::OPTION, [] );
		$rows = is_array( $rows ) ? $rows : [];

		$out = [];
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || empty( $row['source'] ) ) {
				continue;
			}
			if ( '' !== $source && $row['source'] !== $source ) {
				continue;
			}
			$out[] = [
				'source'    => (string) $row['source'],
				'start'     => (string) ( $row['start'] ?? '' ),
				'end'       => (string) ( $row['end'] ?? '' ),
				'at'        => (int) ( $row['at'] ?? 0 ),
				'user'      => (int) ( $row['user'] ?? 0 ),
				'first'     => (string) ( $row['first'] ?? '' ),
				'last'      => (string) ( $row['last'] ?? '' ),
				'days'      => (int) ( $row['days'] ?? 0 ),
				'pageviews' => (int) ( $row['pageviews'] ?? 0 ),
			];
		}

		usort( $out, static fn( array $a, array $b ): int => $b['at'] <=> $a['at'] );

		return $out;
	}

	/** The most recent import from a source, or null when there has been none. */
	public static function latest( string $source ): ?array {
		return self::all( $source )[0] ?? null;
	}

	/**
	 * @param array{first?:string,last?:string,days?:int,pageviews?:int} $written What the run wrote.
	 */
	public static function record( string $source, string $start, string $end, array $written = [] ): void {
		if ( '' === $source ) {
			return;
		}

		$rows = get_option( self::OPTION, [] );
		$rows = is_array( $rows ) ? $rows : [];

		array_unshift(
			$rows,
			[
				'source'    => $source,
				'start'     => $start,
				'end'       => $end,
				'at'        => time(),
				'user'      => get_current_user_id(),
				'first'     => (string) ( $written['first'] ?? '' ),
				'last'      => (string) ( $written['last'] ?? '' ),
				'days'      => (int) ( $written['days'] ?? 0 ),
				'pageviews' => (int) ( $written['pageviews'] ?? 0 ),
			]
		);

		update_option( self::OPTION, array_slice( $rows, 0, self::MAX_ENTRIES ), false );
	}

	/**
	 * Previous imports from the same source whose dates overlap this range.
	 *
	 * An entry with no recorded range (an importer that takes everything it can
	 * find) counts as overlapping anything, because there is no way to show it
	 * does not.
	 *
	 * @return array<int,array{source:string,start:string,end:string,at:int,user:int}>
	 */
	public static function overlapping( string $source, string $start, string $end ): array {
		$hits = [];

		foreach ( self::all( $source ) as $row ) {
			if ( '' === $row['start'] || '' === $row['end'] ) {
				$hits[] = $row;
				continue;
			}
			if ( '' !== $start && '' !== $end && ( $row['end'] < $start || $row['start'] > $end ) ) {
				continue;
			}
			$hits[] = $row;
		}

		return $hits;
	}

	/**
	 * One sentence saying when a run happened and what it brought in.
	 *
	 * @param array{at:int,start:string,end:string,first:string,last:string,days:int,pageviews:int} $run
	 */
	public static function summary( array $run ): string {
		$on = wp_date( (string) get_option( 'date_format', 'F j, Y' ), $run['at'] );
		$at = wp_date( (string) get_option( 'time_format', 'g:i a' ), $run['at'] );

		if ( $run['days'] > 0 && '' !== $run['first'] ) {
			return sprintf(
				/* translators: 1: date, 2: time, 3: number of days, 4: first day, 5: last day, 6: number of pageviews */
				_n(
					'Imported on %1$s at %2$s: %3$s day of history, %4$s to %5$s, %6$s pageviews.',
					'Imported on %1$s at %2$s: %3$s days of history, %4$s to %5$s, %6$s pageviews.',
					$run['days'],
					'vireo-analytics'
				),
				$on,
				$at,
				number_format_i18n( $run['days'] ),
				$run['first'],
				$run['last'],
				number_format_i18n( $run['pageviews'] )
			);
		}

		if ( '' !== $run['start'] && '' !== $run['end'] ) {
			return sprintf(
				/* translators: 1: date, 2: time, 3: first day of the range, 4: last day of the range */
				__( 'Imported on %1$s at %2$s, covering %3$s to %4$s.', 'vireo-analytics' ),
				$on,
				$at,
				$run['start'],
				$run['end']
			);
		}

		/* translators: 1: date, 2: time */
		return sprintf( __( 'Imported on %1$s at %2$s.', 'vireo-analytics' ), $on, $at );
	}

	/**
	 * One sentence naming what already covers this range.
	 */
	public static function describe( array $hits ): string {
		$parts = [];
		foreach ( array_slice( $hits, 0, 3 ) as $hit ) {
			$parts[] = ( '' !== $hit['start'] && '' !== $hit['end'] )
				? sprintf( '%s to %s', $hit['start'], $hit['end'] )
				: __( 'everything available', 'vireo-analytics' );
		}

		return implode( ', ', $parts );
	}

	public static function forget_all(): void {
		delete_option( self::OPTION );
	}
}
