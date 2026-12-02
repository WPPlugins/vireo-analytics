<?php

namespace VireoAnalytics;

use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Writing side of the aggregator: flushes every in-memory rollup to its
 * table inside the one transaction flush_to_db() opens, and resets the run
 * state once it commits.
 *
 * Mixed into Aggregator, so these methods share its run state.
 */
trait Aggregator_Writer {

	private function write_vitals_rollup(): void {
		global $wpdb;
		if ( $this->vitals_rollup === [] ) {
			return;
		}

		$table = Sites::table( 'vitals_stats' );

		if ( ! self::table_ready( $table ) ) {
			// Nothing to do and nothing to complain about on this tick. The
			// schema migration creates it; until then these samples are
			// dropped rather than allowed to fail the whole flush.
			$this->vitals_rollup = [];
			return;
		}

		foreach ( $this->vitals_rollup as $date => $by_metric ) {
			foreach ( $by_metric as $metric => $buckets ) {
				foreach ( $buckets as $bucket => $samples ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregator write
					$wpdb->query(
						$wpdb->prepare(
							'INSERT INTO %i (date, metric, bucket, samples) VALUES (%s, %s, %d, %d)
							ON DUPLICATE KEY UPDATE samples = samples + VALUES(samples)',
							$table,
							$date,
							$metric,
							$bucket,
							$samples
						)
					);
				}
			}
		}
	}

	private function write_visitor_load(): void {
		global $wpdb;

		if ( [] === $this->load_delta ) {
			return;
		}

		foreach ( $this->load_delta as $cache_key => $increment ) {
			[ $date, $key ] = explode( '|', $cache_key, 2 );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregator writes, cache not applicable
			$wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (date, dedupe_key, hits) VALUES (%s, %s, %d)
					 ON DUPLICATE KEY UPDATE hits = hits + VALUES(hits)',
					Sites::table( 'visitor_load' ),
					$date,
					$key,
					(int) $increment
				)
			);
		}
	}

	/**
	 * Write every rollup. Returns false if the database rejected anything, so
	 * the caller keeps the buffer snapshot instead of destroying traffic we
	 * failed to record.
	 */
	private function flush_to_db(): bool {
		global $wpdb;

		$ok = true;

		// All ten writers move together. They used to run bare, so a snapshot
		// that failed on one rollup had already written the other nine — and
		// since a failed flush keeps the snapshot for replay, every retry
		// counted those nine again. A live site ended up with a day inflated by
		// four extra passes before the snapshot was set aside. Either the whole
		// snapshot lands or none of it does.
		$wpdb->query( 'START TRANSACTION' );

		// Checked per writer, not once at the end, and read from wpdb's error log
		// rather than $wpdb->last_error. Every query resets last_error, and a
		// writer runs several (an upsert and an insert per day, in batches), so
		// an early failure followed by a later success read as a clean write and
		// the snapshot was deleted with rows missing from the database.
		foreach (
			[
				'write_site_rollup',
				'write_post_rollup',
				'write_referrer_rollup',
				'write_geo_rollup',
				'write_device_rollup',
				'write_source_rollups',
				'write_event_rollup',
				'write_click_rollup',
				'write_goal_rollup',
				'write_hour_rollup',
				'write_post_referrer_rollup',
				'write_bot_rollup',
				'write_vitals_rollup',
				'write_time_rollup',
				'write_bounce_rollup',
				'write_engagement_rollup',
				'write_visitor_load',
			] as $writer
		) {
			$mark = self::error_mark();
			$this->{$writer}();

			$error = self::error_since( $mark );
			if ( '' !== $error ) {
				$ok = false;
				// Keep the first one. It is the reason aggregation stopped, and
				// without it a stalled site gives you nothing to work from.
				if ( '' === $this->last_write_error ) {
					$this->last_write_error = $writer . ': ' . $error;
				}
			}
		}

		// Add-on rollups join the same transaction, and the same error check.
		// If they wrote outside it, a failure in Pro would leave half a flush
		// committed and the snapshot would be replayed over the top of it.
		// Nothing was folded for a connected site, so nothing is flushed.
		if ( ! Sites::is_connected() && has_action( 'vireo_flush_rollups' ) ) {
			$mark = self::error_mark();
			do_action( 'vireo_flush_rollups' );

			$error = self::error_since( $mark );
			if ( '' !== $error ) {
				$ok = false;
				if ( '' === $this->last_write_error ) {
					$this->last_write_error = 'vireo_flush_rollups: ' . $error;
				}
			}
		}

		if ( $ok ) {
			$wpdb->query( 'COMMIT' );
			if ( class_exists( Realtime::class ) ) {
				Realtime::record( $this->minute_rollup );
			}
			// A site with nothing live on record until now starts counting here,
			// so the option can't stay empty once hits are landing.
			if ( class_exists( Installer::class ) ) {
				Installer::backfill_tracking_since( true );
			}
		} else {
			$wpdb->query( 'ROLLBACK' );
		}

		return $ok;
	}

	/** Position in wpdb's error log, to compare against after a writer runs. */
	private static function error_mark(): int {
		global $EZSQL_ERROR;
		return is_array( $EZSQL_ERROR ) ? count( $EZSQL_ERROR ) : 0;
	}

	/**
	 * The first database error logged since $mark, or ''. wpdb::print_error()
	 * appends every failed query to $EZSQL_ERROR, suppressed or not. A db.php
	 * drop-in that skips the log still sets last_error, so that is the fallback.
	 */
	private static function error_since( int $mark ): string {
		global $EZSQL_ERROR, $wpdb;
		if ( is_array( $EZSQL_ERROR ) && count( $EZSQL_ERROR ) > $mark ) {
			$entry = array_values( array_slice( $EZSQL_ERROR, $mark, 1 ) )[0];
			$error = (string) ( $entry['error_str'] ?? '' );
			return '' !== $error ? $error : 'database error';
		}
		return (string) $wpdb->last_error;
	}

	/**
	 * Upsert $rows in batches of INSERT_BATCH, all inside the flush transaction,
	 * so a failed batch still rolls back the whole snapshot.
	 *
	 * @param string                             $table   Full table name.
	 * @param string                             $columns Column list for the INSERT.
	 * @param string                             $tuple   Placeholder tuple for one row.
	 * @param array<int, array<int, int|string>> $rows    One bind list per row, matching $tuple.
	 */
	private static function insert_batched( string $table, string $columns, string $tuple, array $rows ): void {
		global $wpdb;
		foreach ( array_chunk( $rows, self::INSERT_BATCH ) as $batch ) {
			// $values_sql is composed from literal placeholder tuples — safe for
			// $wpdb->prepare() even though the sniffer can't prove it.
			$values_sql = implode( ',', array_fill( 0, count( $batch ), $tuple ) );
			$sql        = "INSERT INTO %i ({$columns}) VALUES {$values_sql}
				ON DUPLICATE KEY UPDATE pageviews = pageviews + VALUES(pageviews), visitors = visitors + VALUES(visitors)";

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- safe; SQL composed from literal placeholders
			$wpdb->query( $wpdb->prepare( $sql, array_merge( [ $table ], ...$batch ) ) );
		}
	}

	private function reset_state(): void {
		$this->known_store_paths = [];
		$this->seen_cache = [];
		$this->site_rollup          = [];
		$this->post_rollup          = [];
		$this->referrer_rollup      = [];
		$this->geo_rollup           = [];
		$this->device_rollup        = [];
		$this->source_geo_rollup    = [];
		$this->source_device_rollup = [];
		$this->source_hour_rollup   = [];
		$this->event_rollup         = [];
		$this->click_rollup         = [];
		$this->goal_rollup          = [];
		$this->hour_rollup          = [];
		$this->minute_rollup        = [];
		$this->post_referrer_rollup = [];
		$this->vitals_rollup        = [];
		$this->time_rollup          = [];
		$this->bounce_rollup        = [];
		$this->engagement_rollup    = [];
		$this->engagement_ref_ids   = [];
		$this->engagement_ref_hosts = [];
		$this->load                 = [];
		$this->load_delta           = [];
		$this->post_is_public       = [];
		$this->burst_baseline       = [];

		do_action( 'vireo_reset_rollups' );
	}

	private function write_site_rollup(): void {
		global $wpdb;
		if ( $this->site_rollup === [] ) {
			return;
		}

		$table = Sites::table( 'site_stats' );

		foreach ( $this->site_rollup as $date => $bucket ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregator writes, cache not applicable
			$wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (date, pageviews, visitors) VALUES (%s, %d, %d)
					ON DUPLICATE KEY UPDATE pageviews = pageviews + VALUES(pageviews), visitors = visitors + VALUES(visitors)',
					$table,
					$date,
					$bucket->pageviews,
					$bucket->visitors
				)
			);
		}
	}

	private function write_post_rollup(): void {
		global $wpdb;
		if ( $this->post_rollup === [] ) {
			return;
		}

		$upserter = new Upserter( 'paths', 'path' );
		$table    = Sites::table( 'post_stats' );

		foreach ( $this->post_rollup as $date => $by_path ) {
			$path_ids = $upserter->upsert( array_keys( $by_path ) );

			$rows = [];
			foreach ( $by_path as $path => $bucket ) {
				if ( ! isset( $path_ids[ $path ] ) ) {
					continue;
				}
				$rows[] = [ $date, (int) $bucket->post_id, (int) $path_ids[ $path ], (int) $bucket->pageviews, (int) $bucket->visitors ];
			}
			self::insert_batched( $table, 'date, post_id, path_id, pageviews, visitors', '(%s,%d,%d,%d,%d)', $rows );
		}
	}

	private function write_time_rollup(): void {
		global $wpdb;
		if ( $this->time_rollup === [] ) {
			return;
		}

		$table = Sites::table( 'page_time' );
		if ( ! self::table_ready( $table ) ) {
			// Until the upgrade creates it, drop these rather than fail the
			// pageviews flushed beside them, as with the vitals table.
			$this->time_rollup = [];
			return;
		}

		$upserter = new Upserter( 'paths', 'path' );

		foreach ( $this->time_rollup as $date => $by_path ) {
			$path_ids = $upserter->upsert( array_keys( $by_path ) );
			foreach ( $by_path as $path => $bucket ) {
				if ( ! isset( $path_ids[ $path ] ) ) {
					continue;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregator writes, cache not applicable
				$wpdb->query(
					$wpdb->prepare(
						'INSERT INTO %i (date, path_id, samples, seconds) VALUES (%s, %d, %d, %d)
						ON DUPLICATE KEY UPDATE samples = samples + VALUES(samples), seconds = seconds + VALUES(seconds)',
						$table,
						$date,
						(int) $path_ids[ $path ],
						(int) $bucket->samples,
						(int) $bucket->seconds
					)
				);
			}
		}
	}

	private function write_bounce_rollup(): void {
		global $wpdb;
		if ( $this->bounce_rollup === [] ) {
			return;
		}

		$table = Sites::table( 'bounce_stats' );
		if ( ! self::table_ready( $table ) ) {
			$this->bounce_rollup = [];
			return;
		}

		foreach ( $this->bounce_rollup as $date => $bucket ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregator writes, cache not applicable
			$wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (date, visitors, multi_page) VALUES (%s, %d, %d)
					ON DUPLICATE KEY UPDATE visitors = visitors + VALUES(visitors), multi_page = multi_page + VALUES(multi_page)',
					$table,
					$date,
					(int) $bucket->visitors,
					(int) $bucket->multi_page
				)
			);
		}
	}

	private function write_engagement_rollup(): void {
		global $wpdb;
		if ( [] === $this->engagement_rollup ) {
			return;
		}

		$table = Sites::table( 'engagement_dims' );
		if ( ! self::table_ready( $table ) ) {
			$this->engagement_rollup = [];
			return;
		}

		foreach ( $this->engagement_rollup as $date => $rows ) {
			foreach ( $rows as $bucket ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregator writes, cache not applicable
				$wpdb->query(
					$wpdb->prepare(
						'INSERT INTO %i (date, dim, dim_value, visitors, multi_page, pageviews, samples, seconds) VALUES (%s, %s, %s, %d, %d, %d, %d, %d)
						ON DUPLICATE KEY UPDATE visitors = visitors + VALUES(visitors), multi_page = multi_page + VALUES(multi_page), pageviews = pageviews + VALUES(pageviews),
						samples = samples + VALUES(samples), seconds = seconds + VALUES(seconds)',
						$table,
						$date,
						$bucket->dim,
						$bucket->dim_value,
						(int) $bucket->visitors,
						(int) $bucket->multi_page,
						(int) $bucket->pageviews,
						(int) $bucket->samples,
						(int) $bucket->seconds
					)
				);
			}
		}
	}

	private function write_referrer_rollup(): void {
		global $wpdb;
		if ( $this->referrer_rollup === [] ) {
			return;
		}

		$upserter = new Upserter( 'referrer_urls', 'url' );
		$table    = Sites::table( 'referrer_stats' );

		foreach ( $this->referrer_rollup as $date => $by_host ) {
			$url_ids = $upserter->upsert( array_keys( $by_host ) );

			$rows = [];
			foreach ( $by_host as $host => $bucket ) {
				if ( ! isset( $url_ids[ $host ] ) ) {
					continue;
				}
				$rows[] = [ $date, (int) $url_ids[ $host ], (int) $bucket->pageviews, (int) $bucket->visitors ];
			}
			self::insert_batched( $table, 'date, url_id, pageviews, visitors', '(%s,%d,%d,%d)', $rows );
		}
	}

	private function write_geo_rollup(): void {
		global $wpdb;
		if ( $this->geo_rollup === [] ) {
			return;
		}

		$table = Sites::table( 'geo_stats' );

		foreach ( $this->geo_rollup as $date => $by_country ) {
			foreach ( $by_country as $country => $bucket ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregator writes, cache not applicable
				$wpdb->query(
					$wpdb->prepare(
						'INSERT INTO %i (date, country_code, pageviews, visitors) VALUES (%s, %s, %d, %d)
						ON DUPLICATE KEY UPDATE pageviews = pageviews + VALUES(pageviews), visitors = visitors + VALUES(visitors)',
						$table,
						$date,
						$country,
						$bucket->pageviews,
						$bucket->visitors
					)
				);
			}
		}
	}

	private function write_bot_rollup(): void {
		global $wpdb;

		if ( $this->bot_rollup !== [] ) {
			$table = Sites::table( 'bot_stats' );
			foreach ( $this->bot_rollup as $date => $by_category ) {
				foreach ( $by_category as $category => $bucket ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregator writes, cache not applicable
					$wpdb->query(
						$wpdb->prepare(
							'INSERT INTO %i (date, category, hits) VALUES (%s, %s, %d)
							ON DUPLICATE KEY UPDATE hits = hits + VALUES(hits)',
							$table,
							$date,
							$category,
							$bucket->hits
						)
					);
				}
			}
		}

	}

	private function write_event_rollup(): void {
		global $wpdb;
		if ( $this->event_rollup === [] ) {
			return;
		}

		$table = Sites::table( 'event_stats' );

		foreach ( $this->event_rollup as $date => $by_key ) {
			foreach ( $by_key as $bucket ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregator writes, cache not applicable
				$wpdb->query(
					$wpdb->prepare(
						'INSERT INTO %i (date, event_name, event_value, count, unique_count) VALUES (%s, %s, %s, %d, %d)
						ON DUPLICATE KEY UPDATE count = count + VALUES(count), unique_count = unique_count + VALUES(unique_count)',
						$table,
						$date,
						$bucket->name,
						$bucket->value,
						$bucket->count,
						$bucket->unique_count
					)
				);
			}
		}
	}

	private function write_click_rollup(): void {
		global $wpdb;
		if ( $this->click_rollup === [] ) {
			return;
		}

		$table = Sites::table( 'click_stats' );
		if ( ! self::table_ready( $table ) ) {
			// Until the upgrade creates it, drop these rather than fail the
			// pageviews flushed beside them.
			$this->click_rollup = [];
			return;
		}

		foreach ( $this->click_rollup as $date => $by_hash ) {
			foreach ( $by_hash as $hash => $bucket ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregator writes, cache not applicable
				$wpdb->query(
					$wpdb->prepare(
						'INSERT INTO %i (date, click_hash, page, target, label, kind, clicks) VALUES (%s, %s, %s, %s, %s, %s, %d)
						ON DUPLICATE KEY UPDATE clicks = clicks + VALUES(clicks), label = VALUES(label)',
						$table,
						$date,
						(string) $hash,
						$bucket->page,
						$bucket->target,
						$bucket->label,
						$bucket->kind,
						$bucket->clicks
					)
				);
			}
		}
	}

	private function write_goal_rollup(): void {
		global $wpdb;
		if ( $this->goal_rollup === [] ) {
			return;
		}

		// Goal_completions table is owned by the Pro Goals feature; if Pro
		// isn't active the table doesn't exist and the rollup is moot. Guard
		// rather than fatal so a license lapse doesn't break aggregation.
		$table = Sites::table( 'goal_completions' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- schema probe, uncacheable
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $exists !== $table ) {
			return;
		}

		foreach ( $this->goal_rollup as $date => $by_goal ) {
			foreach ( $by_goal as $goal_id => $bucket ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregator writes, cache not applicable
				$wpdb->query(
					$wpdb->prepare(
						'INSERT INTO %i (date, goal_id, completions, unique_completions, total_value)
						VALUES (%s, %d, %d, %d, %f)
						ON DUPLICATE KEY UPDATE
							completions = completions + VALUES(completions),
							unique_completions = unique_completions + VALUES(unique_completions),
							total_value = total_value + VALUES(total_value)',
						$table,
						$date,
						(int) $goal_id,
						(int) $bucket->completions,
						(int) $bucket->unique_completions,
						(float) $bucket->total_value
					)
				);
			}
		}
	}

	private function write_hour_rollup(): void {
		global $wpdb;
		if ( $this->hour_rollup === [] ) {
			return;
		}

		$table = Sites::table( 'hour_stats' );
		// Older installs that haven't run the migration yet won't have this
		// table. Skip silently rather than error-log-spam — the upgrade path
		// creates it on next admin load.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- schema probe, uncacheable
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return;
		}

		foreach ( $this->hour_rollup as $date => $by_hour ) {
			foreach ( $by_hour as $bucket ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregator writes, cache not applicable
				$wpdb->query(
					$wpdb->prepare(
						'INSERT INTO %i (date, hour, pageviews, visitors) VALUES (%s, %d, %d, %d)
						ON DUPLICATE KEY UPDATE pageviews = pageviews + VALUES(pageviews), visitors = visitors + VALUES(visitors)',
						$table,
						$date,
						(int) $bucket->hour,
						(int) $bucket->pageviews,
						(int) $bucket->visitors
					)
				);
			}
		}
	}

	private function write_post_referrer_rollup(): void {
		global $wpdb;
		if ( $this->post_referrer_rollup === [] ) {
			return;
		}

		$table = Sites::table( 'post_referrer_stats' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- schema probe, uncacheable
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return;
		}

		$upserter = new Upserter( 'referrer_urls', 'url' );

		foreach ( $this->post_referrer_rollup as $date => $by_key ) {
			$hosts = [];
			foreach ( $by_key as $bucket ) {
				$hosts[ $bucket->host ] = true;
			}
			$url_ids = $upserter->upsert( array_keys( $hosts ) );

			$rows = [];
			foreach ( $by_key as $bucket ) {
				if ( ! isset( $url_ids[ $bucket->host ] ) ) {
					continue;
				}
				$rows[] = [ $date, (int) $bucket->post_id, (int) $url_ids[ $bucket->host ], (int) $bucket->pageviews, (int) $bucket->visitors ];
			}
			self::insert_batched( $table, 'date, post_id, url_id, pageviews, visitors', '(%s,%d,%d,%d,%d)', $rows );
		}
	}

	private function write_device_rollup(): void {
		global $wpdb;
		if ( $this->device_rollup === [] ) {
			return;
		}

		$table = Sites::table( 'device_stats' );

		foreach ( $this->device_rollup as $date => $by_key ) {
			foreach ( $by_key as $bucket ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregator writes, cache not applicable
				$wpdb->query(
					$wpdb->prepare(
						'INSERT INTO %i (date, browser, os, device_type, pageviews, visitors) VALUES (%s, %s, %s, %s, %d, %d)
						ON DUPLICATE KEY UPDATE pageviews = pageviews + VALUES(pageviews), visitors = visitors + VALUES(visitors)',
						$table,
						$date,
						$bucket->browser,
						$bucket->os,
						$bucket->device_type,
						$bucket->pageviews,
						$bucket->visitors
					)
				);
			}
		}
	}

	/**
	 * The country, device and hour rollups split by source. One method so the
	 * three go through the same table-ready check and the same error mark.
	 */
	private function write_source_rollups(): void {
		global $wpdb;

		$sets = [
			[ 'source_geo_stats', $this->source_geo_rollup, 'country_code', '%s', static fn( object $b ): array => [ $b->country ] ],
			[ 'source_device_stats', $this->source_device_rollup, 'browser, os, device_type', '%s, %s, %s', static fn( object $b ): array => [ $b->browser, $b->os, $b->device_type ] ],
			[ 'source_hour_stats', $this->source_hour_rollup, 'hour', '%d', static fn( object $b ): array => [ (int) $b->hour ] ],
		];

		foreach ( $sets as [ $name, $rollup, $columns, $marks, $keys ] ) {
			if ( [] === $rollup ) {
				continue;
			}
			$table = Sites::table( $name );
			// An install that hasn't run the upgrade yet has no such table.
			if ( ! self::table_ready( $table ) ) {
				continue;
			}
			foreach ( $rollup as $date => $by_key ) {
				foreach ( $by_key as $bucket ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- aggregator writes; $columns and $marks are literals from the list above
					$wpdb->query(
						$wpdb->prepare(
							"INSERT INTO %i (date, source, {$columns}, pageviews, visitors) VALUES (%s, %s, {$marks}, %d, %d)
							ON DUPLICATE KEY UPDATE pageviews = pageviews + VALUES(pageviews), visitors = visitors + VALUES(visitors)",
							array_merge( [ $table, $date, $bucket->source ], $keys( $bucket ), [ $bucket->pageviews, $bucket->visitors ] )
						)
					);
				}
			}
		}
	}
}
