<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * What each import run added to which report row.
 *
 * Imports add their figures to whatever a row already holds, Vireo's own
 * counts included, so the totals alone can't say how much came from where.
 * Every write an importer makes is mirrored here, per run, row and day, in
 * the same transaction as the write itself. Undoing a run subtracts exactly
 * those amounts, and removes a row only once nothing is left in it.
 *
 * A Vireo backup restored on top overwrites rows outright, after which a
 * run's amounts no longer describe what the row holds. Those runs are
 * detached: their entries here are dropped and their history entry keeps its
 * days without the undo.
 */
final class Import_Ledger {

	/** Short table name, as Sites::table() takes it. */
	public const TABLE = 'import_rows';

	/** Ledger rows per INSERT, the same bound the importers use. */
	private const BATCH = 500;

	/**
	 * The report tables importers write. `keys` maps the ledger's generic key
	 * columns onto the table's own; `counts` are the two figures, in the
	 * ledger's c1, c2 order.
	 *
	 * @var array<string, array{keys: array<string,string>, counts: string[]}>
	 */
	public const SHAPES = [
		'site_stats'          => [ 'keys' => [], 'counts' => [ 'pageviews', 'visitors' ] ],
		'post_stats'          => [ 'keys' => [ 'i1' => 'post_id', 'i2' => 'path_id' ], 'counts' => [ 'pageviews', 'visitors' ] ],
		'referrer_stats'      => [ 'keys' => [ 'i1' => 'url_id' ], 'counts' => [ 'pageviews', 'visitors' ] ],
		'post_referrer_stats' => [ 'keys' => [ 'i1' => 'post_id', 'i2' => 'url_id' ], 'counts' => [ 'pageviews', 'visitors' ] ],
		'geo_stats'           => [ 'keys' => [ 's1' => 'country_code' ], 'counts' => [ 'pageviews', 'visitors' ] ],
		'device_stats'        => [ 'keys' => [ 's1' => 'browser', 's2' => 'os', 's3' => 'device_type' ], 'counts' => [ 'pageviews', 'visitors' ] ],
		'event_stats'         => [ 'keys' => [ 's1' => 'event_name', 's2' => 'event_value' ], 'counts' => [ 'count', 'unique_count' ] ],
		'404_stats'           => [ 'keys' => [ 's1' => 'entry_hash' ], 'counts' => [ 'hits' ] ],
		'bot_stats'           => [ 'keys' => [ 's1' => 'category' ], 'counts' => [ 'hits' ] ],
	];

	private const KEY_COLUMNS = [ 'i1', 'i2', 's1', 's2', 's3' ];

	/**
	 * The most one imported count adds to a report row. Far below the int
	 * unsigned limit, so a row doesn't saturate in practice and the ledger holds
	 * exactly what the write added.
	 */
	public const MAX_COUNT = 1000000000;

	/**
	 * Open transaction levels. The outermost is a real transaction and the
	 * rest are savepoints, so a write nested inside a chunk, or an undo inside
	 * a replace, can't commit its caller's work by starting a second one.
	 */
	private static int $depth = 0;

	/** Set while an import chunk runs: everything it writes commits together. */
	private static bool $chunk = false;

	/**
	 * What the running chunk wrote: table => date => true. A replace takes the
	 * earlier run's figures out of exactly these, in the same transaction.
	 *
	 * @var array<string, array<string, bool>>
	 */
	private static array $touched = [];

	/** Collations of report and ledger columns, per table, once a request. */
	private static array $collations = [];

	public static function table(): string {
		return Sites::table( self::TABLE, Sites::MAIN );
	}

	/**
	 * Add what a run wrote to one report table. Rows for the same day and key
	 * add up, as they do in the report table.
	 *
	 * @param array<int, array<string, int|string>> $rows Each with `date`, the key columns its shape names, and c1/c2.
	 */
	public static function add( string $run, string $short, array $rows ): void {
		if ( '' === $run || ! isset( self::SHAPES[ $short ] ) || [] === $rows ) {
			return;
		}
		global $wpdb;

		foreach ( array_chunk( $rows, self::BATCH ) as $batch ) {
			$values = [];
			foreach ( $batch as $r ) {
				$key = [];
				foreach ( self::KEY_COLUMNS as $column ) {
					$key[ $column ] = $r[ $column ] ?? ( 'i' === $column[0] ? 0 : '' );
				}
				array_push(
					$values,
					$run,
					$short,
					(string) $r['date'],
					md5( implode( "\0", $key ) ),
					(int) $key['i1'],
					(int) $key['i2'],
					(string) $key['s1'],
					(string) $key['s2'],
					(string) $key['s3'],
					self::clamp( $r['c1'] ?? 0 ),
					self::clamp( $r['c2'] ?? 0 )
				);
				self::$touched[ $short ][ (string) $r['date'] ] = true;
			}
			$placeholders = rtrim( str_repeat( '(%s,%s,%s,%s,%d,%d,%s,%s,%s,%d,%d),', count( $batch ) ), ',' );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared -- bulk upsert; $placeholders is generated above with only %s/%d markers
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO %i (run, tbl, date, row_hash, i1, i2, s1, s2, s3, c1, c2) VALUES {$placeholders}
					 ON DUPLICATE KEY UPDATE c1 = c1 + VALUES(c1), c2 = c2 + VALUES(c2)",
					self::table(),
					...$values
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared
			if ( ! empty( $wpdb->last_error ) ) {
				throw new \RuntimeException( esc_html( Error_Scrub::message( 'Database error during import:', (string) $wpdb->last_error ) ) );
			}
		}
	}

	/**
	 * Take what a run added back out of the report tables, for every day or
	 * for $from..$to, and forget it here.
	 *
	 * Each report row loses the sum of this run's amounts for it, never more
	 * than it holds. A row left with nothing in any count is deleted: whatever
	 * else wrote to it, Vireo's tracking or another import, left nothing.
	 * Everything happens in one transaction, so a failure part way leaves the
	 * row and its ledger entries as they were and the undo can be repeated.
	 */
	public static function undo( string $run, string $from = '', string $to = '' ): void {
		if ( '' === $run ) {
			return;
		}
		global $wpdb;
		$ranged = '' !== $from && '' !== $to;

		self::begin();
		try {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import undo; nothing to cache
			$tables = $ranged
				? $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT tbl FROM %i WHERE run = %s AND date BETWEEN %s AND %s', self::table(), $run, $from, $to ) )
				: $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT tbl FROM %i WHERE run = %s', self::table(), $run ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			foreach ( (array) $tables as $short ) {
				self::take_out( $run, (string) $short, $ranged ? $from : '0000-00-00', $ranged ? $to : '9999-12-31' );
			}
		} catch ( \Throwable $e ) {
			self::rollback();
			throw $e;
		}
		self::commit();
	}

	/**
	 * Take an earlier run's figures out of the days the running chunk wrote,
	 * within $from..$to, from every report table the run wrote on those days,
	 * not only the ones the chunk wrote: the days are released from the run's
	 * history once the chunk commits, and a table left holding the run's
	 * figures for a released day would get them added again by the next
	 * import. The chunk's own writes and this subtraction commit together, so
	 * a day holds the earlier run's figures until the new ones are in, and
	 * never neither.
	 *
	 * @return string[] The days taken out of, sorted.
	 */
	public static function replace_touched( string $run, string $from, string $to ): array {
		$all = [];
		foreach ( self::$touched as $dates ) {
			$all += $dates;
		}
		$all = array_keys( $all );
		sort( $all );
		$all = array_values( array_filter( $all, static fn( string $d ): bool => $d >= $from && $d <= $to ) );
		foreach ( Import_History::collapse( $all ) as $span ) {
			self::undo( $run, $span['from'], $span['to'] );
		}
		return $all;
	}

	/**
	 * One run's amounts out of one report table between $lo and $hi, and out
	 * of the ledger, together.
	 */
	private static function take_out( string $run, string $short, string $lo, string $hi ): void {
		if ( ! isset( self::SHAPES[ $short ] ) ) {
			return;
		}
		global $wpdb;
		self::begin();
		try {
			self::subtract( $short, $run, $lo, $hi );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the amounts just taken out
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE run = %s AND tbl = %s AND date BETWEEN %s AND %s', self::table(), $run, $short, $lo, $hi ) );
			self::assert_no_db_error();
		} catch ( \Throwable $e ) {
			self::rollback();
			throw $e;
		}
		self::commit();
	}

	/**
	 * Run what an import chunk writes as one transaction: every report table
	 * for its days lands, or none does. A chunk that failed part way used to
	 * keep the daily totals it had written, and the next run skipped those
	 * days for every table. Opened by the first write, so a chunk that writes
	 * nothing holds no transaction.
	 */
	public static function start_chunk(): void {
		self::$chunk   = true;
		self::$touched = [];
	}

	/** Commit, or roll back, what the chunk wrote. Throws if the commit fails. */
	public static function end_chunk( bool $commit ): void {
		global $wpdb;
		self::$chunk   = false;
		self::$touched = [];
		if ( self::$depth > 0 ) {
			self::$depth = 0;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- the chunk's transaction
			$wpdb->query( $commit ? 'COMMIT' : 'ROLLBACK' );
			if ( $commit ) {
				self::assert_no_db_error();
			}
		}
	}

	/**
	 * Open a transaction, or a savepoint inside one already open. Inside a
	 * chunk the transaction stays open past this level's commit(), until
	 * end_chunk().
	 */
	public static function begin(): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- transaction control
		if ( 0 === self::$depth ) {
			$wpdb->query( 'START TRANSACTION' );
			self::$depth = 1;
			if ( ! self::$chunk ) {
				return;
			}
		}
		++self::$depth;
		$wpdb->query( 'SAVEPOINT vireo_tx_' . self::$depth );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
	}

	public static function commit(): void {
		global $wpdb;
		if ( self::$depth <= 0 ) {
			return;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- transaction control
		if ( 1 === self::$depth ) {
			$wpdb->query( 'COMMIT' );
		} else {
			$wpdb->query( 'RELEASE SAVEPOINT vireo_tx_' . self::$depth );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		--self::$depth;
	}

	public static function rollback(): void {
		global $wpdb;
		if ( self::$depth <= 0 ) {
			return;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- transaction control
		if ( 1 === self::$depth ) {
			$wpdb->query( 'ROLLBACK' );
		} else {
			$wpdb->query( 'ROLLBACK TO SAVEPOINT vireo_tx_' . self::$depth );
			$wpdb->query( 'RELEASE SAVEPOINT vireo_tx_' . self::$depth );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		--self::$depth;
	}

	/** An imported count, clamped to 0..MAX_COUNT. */
	public static function clamp( $n ): int {
		return (int) min( self::MAX_COUNT, max( 0, (float) $n ) );
	}

	/**
	 * One report table's share of an undo, between $lo and $hi.
	 *
	 * The run's amounts for a row are summed in a subquery rather than joined
	 * row to row. Two ledger rows can land on one report row (keys the table's
	 * collation treats as equal, "Chrome" and "chrome"), and a joined UPDATE
	 * touches a row once, which would take only one of them back out.
	 */
	private static function subtract( string $short, string $run, string $lo, string $hi ): void {
		global $wpdb;
		$shape  = self::SHAPES[ $short ];
		$table  = Sites::table( $short, Sites::MAIN );
		$ledger = self::table();

		// Column names below come from SHAPES only; values go through prepare().
		$match = 'p.run = %s AND p.tbl = %s AND p.date = %i.date';
		$args  = [ $ledger, $run, $short, $table ];
		foreach ( $shape['keys'] as $mine => $theirs ) {
			$match .= ' AND ' . self::as_report_column( $table, $mine, $theirs ) . " = %i.{$theirs}";
			$args[] = $table;
		}

		$sets     = [];
		$set_args = [];
		foreach ( $shape['counts'] as $i => $count ) {
			$sum        = 'COALESCE((SELECT SUM(p.c' . ( $i + 1 ) . ") FROM %i p WHERE {$match}), 0)";
			$sets[]     = "{$count} = CASE WHEN {$count} > {$sum} THEN {$count} - {$sum} ELSE 0 END";
			$set_args   = array_merge( $set_args, $args, $args );
		}

		$exists = "EXISTS (SELECT 1 FROM %i p WHERE {$match})";
		$zero   = implode( ' AND ', array_map( static fn( string $c ): string => "{$c} = 0", $shape['counts'] ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared -- the SQL is assembled from SHAPES and %-markers only
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET ' . implode( ', ', $sets ) . " WHERE date BETWEEN %s AND %s AND {$exists}",
				$table,
				...array_merge( $set_args, [ $lo, $hi ], $args )
			)
		);
		self::assert_no_db_error();

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i WHERE date BETWEEN %s AND %s AND {$zero} AND {$exists}",
				$table,
				$lo,
				$hi,
				...$args
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared
		self::assert_no_db_error();
	}

	/**
	 * A ledger key column, compared the way the report column compares.
	 *
	 * The ledger is created with today's charset and collation, and report
	 * tables keep whatever they were created with, often years earlier. Two
	 * string columns with different collations can't be compared at all
	 * (MySQL error 1267, "Illegal mix of collations"), so where they differ the
	 * ledger's value is converted to the report column's character set and
	 * collation, which is also what decides that "Chrome" and "chrome" are
	 * one row.
	 */
	private static function as_report_column( string $table, string $mine, string $theirs ): string {
		$plain = "p.{$mine}";
		if ( 'i' === $mine[0] ) {
			return $plain;
		}
		$report = self::collations( $table )[ $theirs ] ?? '';
		$ledger = self::collations( self::table() )[ $mine ] ?? '';
		if ( '' === $report || '' === $ledger || $report === $ledger || 1 !== preg_match( '/^[a-z0-9]+(_[a-z0-9]+)*$/', $report ) ) {
			return $plain;
		}
		$charset = strtok( $report, '_' );
		return "CONVERT({$plain} USING {$charset}) COLLATE {$report}";
	}

	/**
	 * Column => collation for a table's text columns, [] where the database
	 * doesn't say.
	 *
	 * @return array<string,string>
	 */
	private static function collations( string $table ): array {
		if ( ! isset( self::$collations[ $table ] ) ) {
			global $wpdb;
			self::$collations[ $table ] = [];
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- once per table and request
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SHOW FULL COLUMNS FROM %i', $table ), ARRAY_A ) as $column ) {
				if ( ! empty( $column['Collation'] ) ) {
					self::$collations[ $table ][ (string) $column['Field'] ] = strtolower( (string) $column['Collation'] );
				}
			}
		}
		return self::$collations[ $table ];
	}

	/**
	 * What a run still holds in the daily totals, in the shape a history
	 * entry keeps: first and last day, days and pageviews.
	 *
	 * @return array{first:string,last:string,days:int,pageviews:int}
	 */
	public static function totals( string $run ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- read once after a replace
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT MIN(date) AS first, MAX(date) AS last, COUNT(*) AS days, SUM(c1) AS pageviews FROM %i WHERE run = %s AND tbl = 'site_stats'",
				self::table(),
				$run
			),
			ARRAY_A
		);
		$row = is_array( $row ) ? $row : [];
		return [
			'first'     => (string) ( $row['first'] ?? '' ),
			'last'      => (string) ( $row['last'] ?? '' ),
			'days'      => (int) ( $row['days'] ?? 0 ),
			'pageviews' => (int) ( $row['pageviews'] ?? 0 ),
		];
	}

	/**
	 * The days these runs wrote anything on, oldest first.
	 *
	 * @param string[] $runs
	 * @return string[]
	 */
	public static function days( array $runs ): array {
		$runs = array_values( array_filter( array_unique( $runs ) ) );
		if ( [] === $runs ) {
			return [];
		}
		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $runs ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in is built from %s markers only; read once per import run
		$dates = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT date FROM %i WHERE run IN ({$in}) ORDER BY date", self::table(), ...$runs ) );
		return array_map( 'strval', (array) $dates );
	}

	/**
	 * A restore overwrote these days of a report table. Any run with amounts
	 * on them can no longer be taken back out exactly, so every entry for
	 * those runs goes. Returns the runs, for the history to detach.
	 *
	 * @param string[] $dates
	 * @return string[]
	 */
	public static function detach_days( string $short, array $dates ): array {
		if ( ! isset( self::SHAPES[ $short ] ) || [] === $dates ) {
			return [];
		}
		global $wpdb;
		$runs = [];
		foreach ( array_chunk( array_values( array_unique( $dates ) ), self::BATCH ) as $batch ) {
			$in = implode( ',', array_fill( 0, count( $batch ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in is built from %s markers only
			$found = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT run FROM %i WHERE tbl = %s AND date IN ({$in})", self::table(), $short, ...$batch ) );
			foreach ( (array) $found as $run ) {
				$runs[ (string) $run ] = true;
			}
		}
		foreach ( array_keys( $runs ) as $run ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- dropping a run's entries
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE run = %s', self::table(), $run ) );
		}
		return array_map( 'strval', array_keys( $runs ) );
	}

	/** Forget every run. For a restore that replaces everything. */
	public static function forget_all(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- emptied with the report tables it describes
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::table() ) );
	}

	private static function assert_no_db_error(): void {
		global $wpdb;
		if ( ! empty( $wpdb->last_error ) ) {
			throw new \RuntimeException( esc_html( Error_Scrub::message( 'Database error in the import ledger:', (string) $wpdb->last_error ) ) );
		}
	}
}
