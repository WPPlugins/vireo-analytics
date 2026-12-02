<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * What has already been imported, and from where.
 *
 * Every importer writes with `pageviews = pageviews + VALUES(pageviews)`, so a
 * day written twice would be counted twice. This list is how a run knows which
 * days are already in: skip_ranges() turns it into the days to skip, so
 * running an import again, or importing the same days from another tool, only
 * adds what is missing.
 *
 * An entry with a `run` has its writes in Import_Ledger and can be undone. An
 * entry without one was recorded before the ledger existed, or a restore
 * overwrote the rows it wrote; its days stay covered but it can't be undone.
 */
final class Import_History {

	public const OPTION = 'vireo_import_history';

	/** Keep the list from growing without bound on a site that imports often. */
	private const MAX_ENTRIES = 100;

	/**
	 * `start`/`end` are the range that was asked for, empty when the importer
	 * takes everything. `first`/`last`, `days` and `pageviews` are what was
	 * actually written. `own_from` is the first day Vireo had recorded itself
	 * when the run started. Entries recorded by earlier versions have none of
	 * those, and read as zero and empty; `legacy` marks them. `run` is the run
	 * token its ledger rows are filed under, '' when it has none. `released`
	 * lists days a later import replaced, which this run no longer holds.
	 *
	 * @return array<int,array{source:string,start:string,end:string,at:int,user:int,first:string,last:string,days:int,pageviews:int,own_from:string,legacy:bool,run:string,released:array<int,array{from:string,to:string}>}>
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
				'own_from'  => (string) ( $row['own_from'] ?? '' ),
				'legacy'    => ! array_key_exists( 'first', $row ),
				'run'       => (string) ( $row['run'] ?? '' ),
				'released'  => self::ranges( $row['released'] ?? [] ),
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
	 * @param array{first?:string,last?:string,days?:int,pageviews?:int,own_from?:string,run?:string} $written What the run wrote, and the run it was.
	 */
	public static function record( string $source, string $start, string $end, array $written = [] ): void {
		if ( '' === $source ) {
			return;
		}

		$rows = get_option( self::OPTION, [] );
		$rows = is_array( $rows ) ? $rows : [];

		$entry = [
			'source'    => $source,
			'start'     => $start,
			'end'       => $end,
			'at'        => time(),
			'user'      => get_current_user_id(),
			'first'     => (string) ( $written['first'] ?? '' ),
			'last'      => (string) ( $written['last'] ?? '' ),
			'days'      => (int) ( $written['days'] ?? 0 ),
			'pageviews' => (int) ( $written['pageviews'] ?? 0 ),
			'own_from'  => (string) ( $written['own_from'] ?? '' ),
			'run'       => (string) ( $written['run'] ?? '' ),
		];

		// A run that stopped can be filed twice, once by the importer giving up
		// and once from its ledger when the next run starts. One run is one
		// entry, so one undo takes all of it back out.
		foreach ( $rows as $i => $row ) {
			if ( '' === $entry['run'] || ! is_array( $row ) || (string) ( $row['run'] ?? '' ) !== $entry['run'] ) {
				continue;
			}
			$entry['start']     = self::earliest( (string) ( $row['start'] ?? '' ), $entry['start'] );
			$entry['end']       = max( (string) ( $row['end'] ?? '' ), $entry['end'] );
			$entry['first']     = self::earliest( (string) ( $row['first'] ?? '' ), $entry['first'] );
			$entry['last']      = max( (string) ( $row['last'] ?? '' ), $entry['last'] );
			$entry['days']      = max( (int) ( $row['days'] ?? 0 ), $entry['days'] );
			$entry['pageviews'] = max( (int) ( $row['pageviews'] ?? 0 ), $entry['pageviews'] );
			$entry['own_from']  = '' !== $entry['own_from'] ? $entry['own_from'] : (string) ( $row['own_from'] ?? '' );
			unset( $rows[ $i ] );
		}

		array_unshift( $rows, $entry );

		update_option( self::OPTION, array_slice( array_values( $rows ), 0, self::MAX_ENTRIES ), false );
	}

	private static function earliest( string $a, string $b ): string {
		if ( '' === $a || '' === $b ) {
			return '' === $a ? $b : $a;
		}
		return min( $a, $b );
	}

	/** The entry for a run, or null. */
	public static function find( string $run ): ?array {
		if ( '' === $run ) {
			return null;
		}
		foreach ( self::all() as $entry ) {
			if ( $entry['run'] === $run ) {
				return $entry;
			}
		}
		return null;
	}

	/**
	 * Can this entry be undone? Only a run whose writes are in the ledger can
	 * be taken back out exactly. A backup restore overwrites rows rather than
	 * adding to them, so it has nothing to subtract.
	 *
	 * @param array{source:string,run:string} $entry
	 */
	public static function undoable( array $entry ): bool {
		return '' !== $entry['run'] && 'backup' !== $entry['source'];
	}

	/** Drop a run's entry, so its days can be imported again. */
	public static function forget( string $run ): void {
		self::rewrite( static fn( array $row ): ?array => (string) ( $row['run'] ?? '' ) === $run ? null : $row );
	}

	/**
	 * These runs' ledger rows are gone, so they can't be undone any more. Their
	 * days are still in the tables, so the entries stay and keep covering them.
	 *
	 * @param string[]|null $runs Null for every run.
	 */
	public static function detach( ?array $runs = null ): void {
		if ( [] === $runs ) {
			return;
		}
		$runs = null === $runs ? null : array_flip( $runs );
		self::rewrite(
			static function ( array $row ) use ( $runs ): array {
				if ( null === $runs || isset( $runs[ (string) ( $row['run'] ?? '' ) ] ) ) {
					unset( $row['run'] );
				}
				return $row;
			}
		);
	}

	/**
	 * A later import replaced from..to, taking this run's figures for those
	 * days back out. The entry keeps what is left: its days and pageviews from
	 * the ledger, and the replaced span as released. A run with nothing left
	 * goes.
	 *
	 * @param array{first:string,last:string,days:int,pageviews:int} $left Import_Ledger::totals() after the replace.
	 */
	public static function release( string $run, string $from, string $to, array $left ): void {
		self::rewrite(
			static function ( array $row ) use ( $run, $from, $to, $left ): ?array {
				if ( (string) ( $row['run'] ?? '' ) !== $run ) {
					return $row;
				}
				if ( 0 === $left['days'] ) {
					return null;
				}
				$row['released']  = self::merged( array_merge( self::ranges( $row['released'] ?? [] ), [ [ 'from' => $from, 'to' => $to ] ] ) );
				$row['first']     = $left['first'];
				$row['last']      = $left['last'];
				$row['days']      = $left['days'];
				$row['pageviews'] = $left['pageviews'];
				return $row;
			}
		);
	}

	/**
	 * @param callable(array<string,mixed>):?array<string,mixed> $map Null drops the entry.
	 */
	private static function rewrite( callable $map ): void {
		$rows = get_option( self::OPTION, [] );
		$rows = is_array( $rows ) ? $rows : [];
		$out  = [];
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$row = $map( $row );
			if ( null !== $row ) {
				$out[] = $row;
			}
		}
		update_option( self::OPTION, $out, false );
	}

	/**
	 * @param mixed $raw
	 * @return array<int,array{from:string,to:string}>
	 */
	private static function ranges( $raw ): array {
		$out = [];
		foreach ( is_array( $raw ) ? $raw : [] as $r ) {
			if ( is_array( $r ) && '' !== (string) ( $r['from'] ?? '' ) && '' !== (string) ( $r['to'] ?? '' ) ) {
				$out[] = [
					'from' => (string) $r['from'],
					'to'   => (string) $r['to'],
				];
			}
		}
		return $out;
	}

	/**
	 * Ranges with overlapping and touching ones joined, oldest first. A
	 * replacing run releases a span per chunk, then its whole range.
	 *
	 * @param array<int,array{from:string,to:string}> $ranges
	 * @return array<int,array{from:string,to:string}>
	 */
	private static function merged( array $ranges ): array {
		usort( $ranges, static fn( array $a, array $b ): int => strcmp( $a['from'], $b['from'] ) );
		$out = [];
		foreach ( $ranges as $r ) {
			$last = count( $out ) - 1;
			if ( $last >= 0 && $r['from'] <= self::day_after( $out[ $last ]['to'] ) ) {
				$out[ $last ]['to'] = max( $out[ $last ]['to'], $r['to'] );
			} else {
				$out[] = $r;
			}
		}
		return $out;
	}

	/**
	 * A range less the parts of it that were released.
	 *
	 * @param array<int,array{from:string,to:string}> $released
	 * @return array<int,array{from:string,to:string}>
	 */
	public static function minus( string $from, string $to, array $released ): array {
		$parts = [ [ 'from' => $from, 'to' => $to ] ];
		foreach ( $released as $cut ) {
			$next = [];
			foreach ( $parts as $part ) {
				if ( $cut['to'] < $part['from'] || $cut['from'] > $part['to'] ) {
					$next[] = $part;
					continue;
				}
				if ( $cut['from'] > $part['from'] ) {
					$next[] = [ 'from' => $part['from'], 'to' => self::day_before( $cut['from'] ) ];
				}
				if ( $cut['to'] < $part['to'] ) {
					$next[] = [ 'from' => self::day_after( $cut['to'] ), 'to' => $part['to'] ];
				}
			}
			$parts = $next;
		}
		return $parts;
	}

	/**
	 * Consecutive days as inclusive from/to pairs.
	 *
	 * @param string[] $dates Sorted, oldest first.
	 * @return array<int,array{from:string,to:string}>
	 */
	public static function collapse( array $dates ): array {
		$out = [];
		foreach ( $dates as $date ) {
			$last = count( $out ) - 1;
			if ( $last >= 0 && self::day_after( $out[ $last ]['to'] ) === $date ) {
				$out[ $last ]['to'] = $date;
			} elseif ( $last < 0 || $out[ $last ]['to'] < $date ) {
				$out[] = [
					'from' => $date,
					'to'   => $date,
				];
			}
		}
		return $out;
	}

	/**
	 * One sentence saying when a run happened and what it brought in.
	 *
	 * @param array{at:int,start:string,end:string,first:string,last:string,days:int,pageviews:int} $run
	 */
	public static function summary( array $run ): string {
		$format = (string) get_option( 'date_format', 'F j, Y' );
		// Every date in the sentence in the site's own format. The range used
		// to print as 2025-06-29 beside "April 1, 2026".
		$day = static fn( string $ymd ): string => vireo_format_day( $ymd, $format );

		$on = wp_date( $format, $run['at'] );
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
				$day( $run['first'] ),
				$day( $run['last'] ),
				number_format_i18n( $run['pageviews'] )
			);
		}

		if ( '' !== $run['start'] && '' !== $run['end'] ) {
			return sprintf(
				/* translators: 1: date, 2: time, 3: first day of the range, 4: last day of the range */
				__( 'Imported on %1$s at %2$s, covering %3$s to %4$s.', 'vireo-analytics' ),
				$on,
				$at,
				$day( $run['start'] ),
				$day( $run['end'] )
			);
		}

		/* translators: 1: date, 2: time */
		return sprintf( __( 'Imported on %1$s at %2$s.', 'vireo-analytics' ), $on, $at );
	}

	/**
	 * The first day Vireo Analytics recorded itself, or null when it has
	 * recorded nothing yet.
	 *
	 * An import into a day Vireo also tracked adds the source's count on top
	 * of Vireo's own, so imports stop before this day unless told otherwise.
	 */
	public static function own_data_start(): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- read once per import run and per import screen
		$dates = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT date FROM %i WHERE pageviews > 0 OR visitors > 0 ORDER BY date',
				Sites::table( 'site_stats' )
			)
		);

		return self::first_own_day( array_map( 'strval', (array) $dates ), self::all() );
	}

	/**
	 * The earliest stored day that no import accounts for.
	 *
	 * The stored totals don't say where they came from, so the history does:
	 * a run is placed by the days it actually wrote, or by the range it asked
	 * for when it was recorded before that was kept. A run with neither can't
	 * be placed and covers nothing, which can stop an import earlier than it
	 * needed to but never lets it count a day twice. A run that was told to
	 * include Vireo's own days wrote across them, but they stay Vireo's own, so
	 * it only covers the days before them.
	 *
	 * @param string[]                                                                           $dates Days with stored totals.
	 * @param array<int,array{start:string,end:string,first:string,last:string,own_from:string}> $runs  Import history entries.
	 */
	public static function first_own_day( array $dates, array $runs ): ?string {
		$covered = self::covered_ranges( $runs );

		sort( $dates, SORT_STRING );
		foreach ( $dates as $date ) {
			foreach ( $covered as $range ) {
				if ( $date >= $range['from'] && $date <= $range['to'] ) {
					continue 2;
				}
			}
			return $date;
		}

		return null;
	}

	/**
	 * The days each run accounts for, placed the way first_own_day() describes.
	 * The year in review uses the same placement to say which months were
	 * imported, so the two can never disagree about whose day it was.
	 *
	 * @param array<int,array{start:string,end:string,first:string,last:string,own_from:string,source?:string}> $runs Import history entries.
	 * @return array<int,array{from:string,to:string,source:string}>
	 */
	public static function covered_ranges( array $runs ): array {
		$covered = [];
		foreach ( $runs as $run ) {
			if ( self::wrote_nothing( $run ) ) {
				continue;
			}
			$from = '' !== $run['first'] ? $run['first'] : $run['start'];
			$to   = '' !== $run['last'] ? $run['last'] : $run['end'];
			if ( '' !== $run['own_from'] && '' !== $to ) {
				$to = min( $to, self::day_before( $run['own_from'] ) );
			}
			if ( '' !== $from && '' !== $to && $from <= $to ) {
				foreach ( self::minus( $from, $to, (array) ( $run['released'] ?? [] ) ) as $part ) {
					$covered[] = $part + [ 'source' => (string) ( $run['source'] ?? '' ) ];
				}
			}
		}

		return $covered;
	}

	/**
	 * Whether imported history accounts for every day of a range.
	 */
	public static function covers( string $from, string $to ): bool {
		if ( '' === $from || $from > $to ) {
			return false;
		}
		$ranges = self::covered_ranges( self::all() );
		usort( $ranges, static fn( array $a, array $b ): int => strcmp( $a['from'], $b['from'] ) );

		$next = $from;
		foreach ( $ranges as $range ) {
			if ( $range['from'] > $next ) {
				break;
			}
			if ( $range['to'] >= $next ) {
				$next = self::day_after( $range['to'] );
			}
			if ( $next > $to ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The name of the tool whose import covers any day of a range, '' when
	 * the range is Vireo's own. The dashboard's year-over-year comparison
	 * says where last year's figures came from.
	 */
	public static function source_covering( string $from, string $to ): string {
		foreach ( self::covered_ranges( self::all() ) as $range ) {
			if ( $range['from'] <= $to && $range['to'] >= $from ) {
				$importer = class_exists( Import_Controller::class ) ? Import_Controller::instance()->get( $range['source'] ) : null;
				return $importer ? $importer->name() : $range['source'];
			}
		}
		return '';
	}

	/**
	 * The days this source already wrote, as inclusive from/to pairs: what an
	 * import skips so that running it again only adds what is missing.
	 *
	 * Unlike covered_ranges() this keeps the days a run wrote across Vireo's
	 * own, since writing them again would count them twice. A run that wrote
	 * nothing is placed by the range it asked for, short of Vireo's own days,
	 * which it was kept out of; Plausible files a run it gave up on that way.
	 * That holds only while its ledger has rows: see wrote_nothing().
	 * A run recorded before the written days were kept took everything the
	 * source had, with no cutoff, so it covers up to the day it ran.
	 *
	 * Days a later import replaced (`released`) are left out.
	 *
	 * @param array<int,array{start:string,end:string,first:string,last:string,own_from:string,at:int,legacy?:bool,released?:array}> $runs Import history entries for one source.
	 * @return array<int,array{from:string,to:string}>
	 */
	public static function imported_ranges( array $runs ): array {
		$ranges = [];
		foreach ( $runs as $run ) {
			$range = null;
			if ( '' !== $run['first'] && '' !== $run['last'] ) {
				$range = [ $run['first'], $run['last'] ];
			} elseif ( '' !== $run['start'] && '' !== $run['end'] && ! self::wrote_nothing( $run ) ) {
				$to = '' !== $run['own_from'] ? min( $run['end'], self::day_before( $run['own_from'] ) ) : $run['end'];
				if ( $run['start'] <= $to ) {
					$range = [ $run['start'], $to ];
				}
			} elseif ( ! empty( $run['legacy'] ) && $run['at'] > 0 ) {
				$range = [ '0000-00-00', wp_date( 'Y-m-d', $run['at'] ) ];
			}
			if ( null !== $range ) {
				$ranges = array_merge( $ranges, self::minus( $range[0], $range[1], (array) ( $run['released'] ?? [] ) ) );
			}
		}

		return $ranges;
	}

	/**
	 * A run with no written days whose ledger holds nothing wrote nothing, so
	 * it covers none of the range it asked for. Earlier versions still filed a
	 * run that came back empty (a wrong API key, a source with no views) by its
	 * range, and every later import of those days was skipped. A run with
	 * no token, or a restore, has no ledger to ask and keeps its range.
	 *
	 * @param array<string,mixed> $run Import history entry.
	 */
	private static function wrote_nothing( array $run ): bool {
		$token = (string) ( $run['run'] ?? '' );
		if ( '' !== (string) ( $run['first'] ?? '' ) || ! self::undoable( [ 'source' => (string) ( $run['source'] ?? '' ), 'run' => $token ] ) ) {
			return false;
		}
		return class_exists( Import_Ledger::class ) && [] === Import_Ledger::days( [ $token ] );
	}

	/**
	 * The days an import from $source must skip: everything this source
	 * already brought in, by imported_ranges(), and every day another tool's
	 * import filled, so two tools never add up the same day.
	 *
	 * Another tool's run is placed by the days its ledger holds, which are the
	 * days it actually wrote. A run from before the ledger is placed by the
	 * range it recorded. One from before ranges were kept could have written
	 * any day up to the day it ran, so it covers the days holding totals up
	 * to then. A backup is placed by its range: it overwrote those days.
	 *
	 * $replacing is the range a "Replace these days" run takes this source's
	 * undoable runs out of: those days count as released already.
	 *
	 * @param array{from?:string,to?:string} $replacing
	 * @return array<int,array{from:string,to:string}>
	 */
	public static function skip_ranges( string $source, array $replacing = [] ): array {
		$all  = self::all();
		$own  = array_values( array_filter( $all, static fn( array $r ): bool => $r['source'] === $source ) );
		$from = (string) ( $replacing['from'] ?? '' );
		$to   = (string) ( $replacing['to'] ?? '' );
		if ( '' !== $from && '' !== $to ) {
			foreach ( $own as $i => $run ) {
				if ( self::undoable( $run ) ) {
					$own[ $i ]['released'][] = [
						'from' => $from,
						'to'   => $to,
					];
				}
			}
		}
		$ranges = self::imported_ranges( $own );

		$ledgered = [];
		$through  = '';
		foreach ( $all as $run ) {
			if ( $run['source'] === $source ) {
				continue;
			}
			if ( self::undoable( $run ) ) {
				$ledgered[] = $run['run'];
			} elseif ( $run['legacy'] && $run['at'] > 0 ) {
				$through = max( $through, wp_date( 'Y-m-d', $run['at'] ) );
			} else {
				$ranges = array_merge( $ranges, self::imported_ranges( [ $run ] ) );
			}
		}

		if ( [] !== $ledgered && class_exists( Import_Ledger::class ) ) {
			$ranges = array_merge( $ranges, self::collapse( Import_Ledger::days( $ledgered ) ) );
		}
		if ( '' !== $through ) {
			$ranges = array_merge( $ranges, self::collapse( self::stored_days( $through ) ) );
		}

		return $ranges;
	}

	/**
	 * Days with stored totals up to and including $through, oldest first.
	 *
	 * @return string[]
	 */
	private static function stored_days( string $through ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- read once per import run
		$dates = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT date FROM %i WHERE (pageviews > 0 OR visitors > 0) AND date <= %s ORDER BY date',
				Sites::table( 'site_stats' ),
				$through
			)
		);
		return array_map( 'strval', (array) $dates );
	}

	/**
	 * The part of start..end this source hasn't imported yet, trimmed at both
	 * ends, or null when every day is already in. A gap in the middle stays
	 * inside the span; the importer skips the covered days within it.
	 *
	 * @return array{0:string,1:string}|null
	 */
	public static function uncovered_span( string $source, string $start, string $end ): ?array {
		$covered = self::imported_ranges( self::all( $source ) );

		do {
			$moved = false;
			foreach ( $covered as $range ) {
				if ( $start > $end ) {
					return null;
				}
				if ( $range['from'] <= $start && $range['to'] >= $start ) {
					$start = gmdate( 'Y-m-d', (int) strtotime( $range['to'] . ' +1 day UTC' ) );
					$moved = true;
				}
				if ( $start <= $end && $range['from'] <= $end && $range['to'] >= $end ) {
					$end   = self::day_before( $range['from'] );
					$moved = true;
				}
			}
		} while ( $moved );

		return $start > $end ? null : [ $start, $end ];
	}

	public static function day_before( string $date ): string {
		return gmdate( 'Y-m-d', (int) strtotime( $date . ' -1 day UTC' ) );
	}

	public static function day_after( string $date ): string {
		return gmdate( 'Y-m-d', (int) strtotime( $date . ' +1 day UTC' ) );
	}

	public static function forget_all(): void {
		delete_option( self::OPTION );
	}
}
