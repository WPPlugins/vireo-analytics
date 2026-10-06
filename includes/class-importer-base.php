<?php
/**
 * Shared base class for migration importers.
 *
 * Contract:
 *   - slug()           Machine identifier for AJAX routing ('koko', 'jetpack').
 *   - name()           Human name for UI copy.
 *   - is_available()   Is there anything to import? (source rows present, plugin active)
 *   - count_records()  Estimated total units of work for the progress bar.
 *                      Units are importer-defined; for Koko it's days of data,
 *                      for Jetpack it's days in the requested range.
 *   - import_chunk()   Process one unit of work. Returns:
 *                        [ 'done' => bool, 'processed' => int,
 *                          'total' => int, 'next_offset' => int,
 *                          'label' => string, 'error' => ?string ]
 *
 * Upsert helpers use INSERT ... ON DUPLICATE KEY UPDATE with
 * `visitors = visitors + VALUES(visitors)`. This is idempotent-across-chunks
 * but NOT idempotent across reruns — running the same import twice doubles
 * the numbers. The UI warns about this.
 */

namespace VireoAnalytics\Importers;

use VireoAnalytics\Upserter;

defined( 'ABSPATH' ) || exit;

abstract class Importer_Base {

	/** Maximum rows to pack into a single bulk INSERT. Keeps prepared queries
	 * well under MySQL's default max_allowed_packet (16 MB) with plenty of
	 * headroom for long paths/URLs. */
	protected const MAX_BULK_ROWS = 500;

	/**
	 * What this request wrote, so a finished import can say what it brought
	 * in. `processed` can't: most importers report it as a running offset, so
	 * summing it across chunks overstated the total.
	 *
	 * @var array{first:string,last:string,days:int,pageviews:int}
	 */
	private array $written = [ 'first' => '', 'last' => '', 'days' => 0, 'pageviews' => 0 ];

	/**
	 * @return array{first:string,last:string,days:int,pageviews:int}
	 */
	public function written(): array {
		return $this->written;
	}

	/**
	 * First day this run must not write, YYYY-MM-DD, or '' for no limit.
	 *
	 * Set to the day Vireo Analytics started recording, so an import fills the
	 * history before it and leaves Vireo's own days alone. Enforced here
	 * rather than in each importer because every write goes through these
	 * helpers, whatever the source.
	 *
	 * @var string
	 */
	private string $cutoff = '';

	public function set_cutoff( string $date ): void {
		$this->cutoff = $date;
	}

	/**
	 * The run this request belongs to. Per-run state (the replay ledger, the
	 * cutoff, a staged upload) is stored under it, so two runs, or a tab left
	 * open from an earlier one, can't read or overwrite each other's.
	 *
	 * @var string
	 */
	protected string $run = '';

	public function set_run( string $run ): void {
		$this->run = $run;
	}

	/** A fresh run token: when it started, then eight random characters. */
	public static function new_run(): string {
		return time() . '-' . strtolower( wp_generate_password( 8, false ) );
	}

	/** The token if it is well formed, '' otherwise. It ends up in option names. */
	public static function valid_run( string $raw ): string {
		return 1 === preg_match( '/^\d{10}-[a-z0-9]{8}$/', $raw ) ? $raw : '';
	}

	public static function run_started( string $run ): int {
		return '' === self::valid_run( $run ) ? 0 : (int) substr( $run, 0, 10 );
	}

	public static function run_option( string $prefix, string $slug, string $run ): string {
		return $prefix . $slug . '_' . $run;
	}

	private function allowed( string $date ): bool {
		return '' === $this->cutoff || $date < $this->cutoff;
	}

	/**
	 * @param array<int, array{date:string}> $rows
	 * @return array<int, array{date:string}>
	 */
	protected function before_cutoff( array $rows ): array {
		if ( '' === $this->cutoff ) {
			return $rows;
		}
		return array_values( array_filter( $rows, fn( array $r ): bool => $this->allowed( (string) $r['date'] ) ) );
	}

	abstract public function slug(): string;

	abstract public function name(): string;

	abstract public function is_available(): bool;

	/**
	 * Does the source table exist and hold at least one row?
	 *
	 * Existence alone is not enough. A plugin that has been deactivated and
	 * deleted often leaves its tables behind, empty, and offering to import
	 * from one of those promises data that isn't there.
	 */
	protected static function table_has_rows( string $table ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- existence probe
		if ( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-row probe on the source table
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', $table ) );
	}

	abstract public function count_records(): int;

	/**
	 * @param array<string,mixed> $params Importer-specific params (API key, date range, etc).
	 * @param int $offset Current progress offset (caller-supplied).
	 * @param int $limit  Per-chunk limit hint (ignored by importers that use a fixed date window).
	 *
	 * @return array{
	 *   done: bool,
	 *   processed: int,
	 *   total: int,
	 *   next_offset: int,
	 *   label: string,
	 *   error?: string
	 * }
	 */
	abstract public function import_chunk( array $params, int $offset, int $limit ): array;

	/**
	 * Upsert a single date's site-level totals. Idempotent per-chunk, additive
	 * across reruns.
	 */
	protected function upsert_site_stats( string $date, int $visitors, int $pageviews ): void {
		if ( ( $visitors <= 0 && $pageviews <= 0 ) || ! $this->allowed( $date ) ) {
			return;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'va_site_stats';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import upsert; cache not relevant
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (date, pageviews, visitors) VALUES (%s, %d, %d)
				 ON DUPLICATE KEY UPDATE pageviews = pageviews + VALUES(pageviews), visitors = visitors + VALUES(visitors)',
				$table,
				$date,
				$pageviews,
				$visitors
			)
		);
		$this->assert_no_db_error();

		if ( '' === $this->written['first'] || $date < $this->written['first'] ) {
			$this->written['first'] = $date;
		}
		if ( $date > $this->written['last'] ) {
			$this->written['last'] = $date;
		}
		++$this->written['days'];
		$this->written['pageviews'] += max( 0, $pageviews );
	}

	/**
	 * Bulk upsert for post_stats. Groups rows by the shared paths table via
	 * Upserter, then issues a single INSERT ... ON DUPLICATE KEY UPDATE.
	 *
	 * @param array<int, array{date:string,post_id:int,path:string,visitors:int,pageviews:int}> $rows
	 */
	protected function upsert_post_stats_bulk( array $rows ): void {
		$rows = $this->before_cutoff( $rows );
		if ( empty( $rows ) ) {
			return;
		}

		global $wpdb;
		$table    = $wpdb->prefix . 'va_post_stats';
		$upserter = new Upserter( 'paths', 'path' );
		$paths    = array_values( array_unique( array_column( $rows, 'path' ) ) );
		$path_ids = $upserter->upsert( $paths );

		// Chunk to keep prepared queries a sane size.
		foreach ( array_chunk( $rows, self::MAX_BULK_ROWS ) as $batch ) {
			$values = [];
			$count  = 0;
			foreach ( $batch as $r ) {
				if ( ! isset( $path_ids[ $r['path'] ] ) ) {
					continue;
				}
				array_push(
					$values,
					$r['date'],
					(int) $r['post_id'],
					(int) $path_ids[ $r['path'] ],
					(int) $r['pageviews'],
					(int) $r['visitors']
				);
				++$count;
			}
			if ( 0 === $count ) {
				continue;
			}
			$placeholders = rtrim( str_repeat( '(%s,%d,%d,%d,%d),', $count ), ',' );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- bulk upsert; $placeholders is generated above with only %s/%d markers
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO %i (date, post_id, path_id, pageviews, visitors) VALUES {$placeholders}
					 ON DUPLICATE KEY UPDATE pageviews = pageviews + VALUES(pageviews), visitors = visitors + VALUES(visitors)",
					$table,
					...$values
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter
			$this->assert_no_db_error();
		}
	}

	/**
	 * Bulk upsert for referrer_stats. Takes an array of [date, host, visitors, pageviews].
	 *
	 * @param array<int, array{date:string,host:string,visitors:int,pageviews:int}> $rows
	 */
	protected function upsert_referrer_stats_bulk( array $rows ): void {
		$rows = $this->before_cutoff( $rows );
		if ( empty( $rows ) ) {
			return;
		}

		global $wpdb;
		$table    = $wpdb->prefix . 'va_referrer_stats';
		$upserter = new Upserter( 'referrer_urls', 'url' );
		$urls     = array_values( array_unique( array_column( $rows, 'host' ) ) );
		$url_ids  = $upserter->upsert( $urls );

		foreach ( array_chunk( $rows, self::MAX_BULK_ROWS ) as $batch ) {
			$values = [];
			$count  = 0;
			foreach ( $batch as $r ) {
				if ( ! isset( $url_ids[ $r['host'] ] ) ) {
					continue;
				}
				array_push(
					$values,
					$r['date'],
					(int) $url_ids[ $r['host'] ],
					(int) $r['pageviews'],
					(int) $r['visitors']
				);
				++$count;
			}
			if ( 0 === $count ) {
				continue;
			}
			$placeholders = rtrim( str_repeat( '(%s,%d,%d,%d),', $count ), ',' );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- bulk upsert; $placeholders is generated above with only %s/%d markers
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO %i (date, url_id, pageviews, visitors) VALUES {$placeholders}
					 ON DUPLICATE KEY UPDATE pageviews = pageviews + VALUES(pageviews), visitors = visitors + VALUES(visitors)",
					$table,
					...$values
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter
			$this->assert_no_db_error();
		}
	}

	/**
	 * Upsert a single geo row.
	 */
	protected function upsert_geo_stats( string $date, string $country_code, int $visitors, int $pageviews ): void {
		if ( ( $visitors <= 0 && $pageviews <= 0 ) || ! $this->allowed( $date ) ) {
			return;
		}

		// Importers write straight into the reporting table, bypassing the
		// exclusion the aggregator applies to live traffic. Bringing a history
		// across would reinject the countries the owner had already chosen to
		// discard, into the same card that was correctly hiding them, and
		// nothing on screen would say where those rows came from.
		$excluded = function_exists( 'vireo_get_exclusions' )
			? (array) ( vireo_get_exclusions()['countries'] ?? [] )
			: [];
		if ( ! empty( $excluded ) && in_array( strtoupper( $country_code ), $excluded, true ) ) {
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'va_geo_stats';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import upsert; cache not relevant
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (date, country_code, pageviews, visitors) VALUES (%s, %s, %d, %d)
				 ON DUPLICATE KEY UPDATE pageviews = pageviews + VALUES(pageviews), visitors = visitors + VALUES(visitors)',
				$table,
				$date,
				strtoupper( $country_code ),
				$pageviews,
				$visitors
			)
		);
		$this->assert_no_db_error();
	}

	/**
	 * Upsert a single device row.
	 */
	protected function upsert_device_stats( string $date, string $browser, string $os, string $device_type, int $visitors, int $pageviews ): void {
		if ( ( $visitors <= 0 && $pageviews <= 0 ) || ! $this->allowed( $date ) ) {
			return;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'va_device_stats';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import upsert; cache not relevant
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (date, browser, os, device_type, pageviews, visitors) VALUES (%s, %s, %s, %s, %d, %d)
				 ON DUPLICATE KEY UPDATE pageviews = pageviews + VALUES(pageviews), visitors = visitors + VALUES(visitors)',
				$table,
				$date,
				$browser,
				$os,
				$device_type,
				$pageviews,
				$visitors
			)
		);
		$this->assert_no_db_error();
	}

	/**
	 * Throw if the last wpdb query produced an error. Keeps the chunk loop
	 * from silently swallowing schema/size issues.
	 */
	protected function assert_no_db_error(): void {
		global $wpdb;
		if ( ! empty( $wpdb->last_error ) ) {
			throw new \RuntimeException( 'Database error during import: ' . esc_html( (string) $wpdb->last_error ) );
		}
	}
}
