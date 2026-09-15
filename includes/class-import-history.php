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
	 * @return array<int,array{source:string,start:string,end:string,at:int,user:int}>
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
				'source' => (string) $row['source'],
				'start'  => (string) ( $row['start'] ?? '' ),
				'end'    => (string) ( $row['end'] ?? '' ),
				'at'     => (int) ( $row['at'] ?? 0 ),
				'user'   => (int) ( $row['user'] ?? 0 ),
			];
		}

		usort( $out, static fn( array $a, array $b ): int => $b['at'] <=> $a['at'] );

		return $out;
	}

	public static function record( string $source, string $start, string $end ): void {
		if ( '' === $source ) {
			return;
		}

		$rows = get_option( self::OPTION, [] );
		$rows = is_array( $rows ) ? $rows : [];

		array_unshift(
			$rows,
			[
				'source' => $source,
				'start'  => $start,
				'end'    => $end,
				'at'     => time(),
				'user'   => get_current_user_id(),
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
