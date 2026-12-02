<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * Reading side of the aggregator: snapshots the live buffer files, replays
 * snapshots a dead run left behind, records and clears stalls, and feeds each
 * buffered line to the fold methods.
 *
 * Mixed into Aggregator, so these methods share its run state.
 */
trait Aggregator_Buffer_Reader {

	/**
	 * Rescue buffers the old retry naming stranded on disk.
	 *
	 * Before this release a failed snapshot was renamed by appending a suffix,
	 * so a file that kept failing grew a suffix per attempt until it passed the
	 * 255-byte filename limit and could not be renamed at all. Those files are
	 * still full of real visits, and nothing in the current code will ever look
	 * at them: they don't match the live-buffer shape and they don't end in
	 * .busy. Rename each to a fresh snapshot so the replay path picks it up.
	 *
	 * Runs once, on upgrade.
	 */
	public static function rescue_stranded_buffers(): int {
		$dir = vireo_data_dir();
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return 0;
		}

		$names = scandir( $dir );
		if ( ! is_array( $names ) ) {
			return 0;
		}

		$rescued = 0;
		$settled = time() - ( 10 * MINUTE_IN_SECONDS );

		foreach ( $names as $name ) {
			// A buffer with suffixes on it, but not one the current code made.
			if ( 1 !== preg_match( '/^buffer-[0-9a-f]{32}\.csv\..+/', $name ) ) {
				continue;
			}
			if ( 1 === preg_match( '/\.r\d{1,2}\.(busy|failed)$/', $name ) ) {
				continue;
			}

			$path = $dir . '/' . $name;
			if ( ! is_file( $path ) ) {
				continue;
			}
			// phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- missing file is a race, not an error
			if ( (int) @filemtime( $path ) > $settled ) {
				continue;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename,Generic.PHP.NoSilencedErrors.Discouraged -- losing the race is expected
			if ( @rename( $path, self::snapshot_name( $path, 1 ) ) ) {
				$rescued++;
			}
		}

		return $rescued;
	}

	/**
	 * Name for a snapshot of a buffer file, at a given attempt number.
	 *
	 * Always derived from the base `buffer-<hex>.csv`, never by appending to
	 * the name we were handed. The old code built each name from the previous
	 * one, so every failed cycle grew it by a suffix. After ten cycles the name
	 * reached the kernel's 255-byte ceiling, rename() started returning
	 * ENAMETOOLONG, and run() bailed out on that silently once a minute while
	 * hits kept appending to a file nothing would ever drain. This shape is a
	 * fixed 59 bytes no matter how many times a snapshot is retried.
	 */
	private static function snapshot_name( string $path, int $attempt ): string {
		$base = basename( $path );
		if ( preg_match( '/^(buffer-[0-9a-f]{32}\.csv)/', $base, $m ) ) {
			$base = $m[1];
		}

		return sprintf(
			'%s/%s.%s.r%d.busy',
			dirname( $path ),
			$base,
			bin2hex( random_bytes( 4 ) ),
			max( 1, min( 99, $attempt ) )
		);
	}

	/**
	 * Attempt number encoded in a snapshot name, 0 if there isn't one.
	 */
	private static function snapshot_attempt( string $path ): int {
		return preg_match( '/\.r(\d{1,2})\.busy$/', basename( $path ), $m ) ? (int) $m[1] : 0;
	}

	/**
	 * Drain one snapshot into the rollup tables.
	 *
	 * The snapshot is deleted only once the database has taken the writes. It
	 * used to be deleted as soon as it had been read, which meant any failure in
	 * flush_to_db() — a deadlock, a timeout, a dropped connection — silently
	 * threw away that minute of traffic with no way to replay it. On failure we
	 * leave the file alone; the next run picks it up.
	 */
	private function process_snapshot( string $snapshot ): bool {
		// Start clean. State is reset after every flush, but a snapshot that
		// could not be opened leaves the previous rollups in place, and the
		// per-site loop must never carry one site's counts into the next.
		$this->reset_state();

		// Streaming line-by-line read of a multi-MB buffer. file_get_contents()
		// would force the whole file into memory; WP_Filesystem has no stream
		// API. Raw fopen/fgets is the correct tool here.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $snapshot, 'r' );
		if ( $handle === false ) {
			self::record_stall( 'could not open a buffer snapshot for reading', $snapshot );
			// Unreadable rather than un-writable: retrying won't help, and leaving
			// it would keep raw IPs on disk forever.
			wp_delete_file( $snapshot );
			return false;
		}

		try {
			$this->drain_buffer( $handle );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );
		}

		$written = $this->flush_to_db();
		$this->reset_state();

		if ( $written ) {
			wp_delete_file( $snapshot );
			return true;
		}

		self::record_stall(
			'a buffer snapshot could not be written to the database',
			$snapshot,
			$this->last_write_error
		);
		$this->last_write_error = '';

		return false;
	}

	/**
	 * Note that aggregation is not getting through, and keep noting it.
	 *
	 * Every failure path here used to be gated behind WP_DEBUG, which is off on
	 * every production site, so a site could stop recording entirely and the
	 * only symptom was a dashboard that quietly stopped moving. The counter
	 * survives between runs so the admin notice can distinguish one bad tick
	 * from a fortnight of them.
	 */
	private static function record_stall( string $reason, string $path = '', string $detail = '' ): void {
		$stall = (array) get_option( self::STALL_OPTION, [] );
		$count = (int) ( $stall['count'] ?? 0 ) + 1;
		$error = Error_Scrub::parse( $detail );

		update_option(
			self::STALL_OPTION,
			[
				'reason' => $reason,
				'kind'   => $error['kind'],
				'errno'  => $error['errno'],
				'detail' => $error['detail'],
				'file'   => '' === $path ? '' : basename( $path ),
				'since'  => (int) ( $stall['since'] ?? time() ),
				'last'   => time(),
				'count'  => $count,
			],
			false
		);

		// Loud on the first failure and then once an hour, rather than once a
		// minute for five weeks.
		if ( 1 === $count || 0 === $count % 60 ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( sprintf( '[vireo-analytics] %s (failure %d): %s %s', $reason, $count, basename( $path ), $detail ) );
		}
	}

	private static function clear_stall(): void {
		if ( [] !== (array) get_option( self::STALL_OPTION, [] ) ) {
			delete_option( self::STALL_OPTION );
		}
	}

	/**
	 * Tell someone with the keys that the numbers have stopped moving. Held
	 * back until a handful of consecutive failures so a single deadlock or a
	 * restart mid-write doesn't nag.
	 */
	public static function stall_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$stall = (array) get_option( self::STALL_OPTION, [] );
		$count = (int) ( $stall['count'] ?? 0 );
		if ( $count < 5 ) {
			return;
		}

		$since = (int) ( $stall['since'] ?? time() );

		printf(
			'<div class="notice notice-error"><p><strong>%s</strong> %s</p></div>',
			esc_html__( 'Vireo Analytics is not recording.', 'vireo-analytics' ),
			esc_html(
				sprintf(
					/* translators: 1: reason, 2: failure count, 3: human-readable duration */
					__( '%1$s. %2$d attempts have failed over the last %3$s. Visits are still being written to disk and will be counted once this clears.', 'vireo-analytics' ),
					$stall['reason'] ?? __( 'Aggregation is failing', 'vireo-analytics' ),
					$count,
					human_time_diff( $since )
				)
			)
		);
	}

	/**
	 * Replay snapshots a previous run took but never managed to write.
	 *
	 * Claimed with an atomic rename so two overlapping crons can't both replay
	 * the same file and double-count it. Only files older than a couple of
	 * minutes are touched, so a snapshot being processed right now by a slow
	 * concurrent run is left alone.
	 */
	private function replay_abandoned_snapshots(): void {
		$dir = Collector::upload_dir();
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}

		$stale_before = time() - ( 5 * MINUTE_IN_SECONDS );

		foreach ( (array) glob( $dir . '/*.busy' ) as $path ) {
			if ( ! is_file( $path ) ) {
				continue;
			}
			// phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- missing file is a race, not an error
			$mtime = (int) @filemtime( $path );
			if ( $mtime > $stale_before ) {
				continue;
			}

			$attempt = self::snapshot_attempt( $path ) + 1;

			// A snapshot the database keeps refusing is not going to start
			// working on the twentieth pass, and re-reading several megabytes
			// every five minutes forever is its own problem. Set it aside and
			// say so; the records stay on disk for a manual replay.
			if ( $attempt > self::MAX_SNAPSHOT_ATTEMPTS ) {
				$parked = preg_replace( '/\.busy$/', '.failed', $path );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename,Generic.PHP.NoSilencedErrors.Discouraged -- losing the race is expected
				if ( is_string( $parked ) && @rename( $path, $parked ) ) {
					self::record_stall( 'gave up on a buffer snapshot after repeated write failures', $parked );
				}
				continue;
			}

			// Claim it. Whoever wins the rename owns the replay. The fresh
			// random segment is the claim, so the name stays a fixed length
			// however many times this snapshot has been round the loop.
			$claimed = self::snapshot_name( $path, $attempt );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename,Generic.PHP.NoSilencedErrors.Discouraged -- losing the race is expected
			if ( ! @rename( $path, $claimed ) ) {
				continue;
			}

			if ( $this->process_snapshot( $claimed ) ) {
				self::clear_stall();
			}
		}
	}

	/**
	 * Read every record from the open buffer file, folding counts into the
	 * in-memory rollups. Malformed lines are logged and skipped — a single
	 * bad write shouldn't abort the whole batch.
	 *
	 * @param resource $handle
	 */
	private function drain_buffer( $handle ): void {
		for ( $line = fgets( $handle ); $line !== false; $line = fgets( $handle ) ) {
			$line = trim( $line );
			if ( $line === '' || $line === self::BUFFER_MARKER ) {
				continue;
			}

			// phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- malformed line is recoverable; skip and move on
			$record = @unserialize( $line, [ 'allowed_classes' => false ] );
			if ( ! is_array( $record ) || $record === [] ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
					error_log( '[vireo-analytics] skipping unparseable buffer line' );
				}
				continue;
			}

			// Buffers written by earlier versions can hold text that was cut
			// mid-character by the byte-offset truncation the collector used
			// to do. MySQL refuses invalid UTF-8 outright, and a refused row
			// fails the batch, so scrub it here rather than trust the disk.
			// The check is a cheap match; only the rare bad value pays for the
			// conversion.
			foreach ( $record as $i => $value ) {
				if ( is_string( $value ) && '' !== $value && 1 !== preg_match( '//u', $value ) ) {
					$record[ $i ] = function_exists( 'mb_convert_encoding' )
						? mb_convert_encoding( $value, 'UTF-8', 'UTF-8' )
						: (string) preg_replace( '/[^\x00-\x7F]/', '', $value );
				}
			}

			// Record shape: [ type, ...payload ]. 'p' = pageview, 'e' = event.
			// The leading type byte leaves room for future kinds without
			// breaking existing buffers.
			$type    = array_shift( $record );
			if ( $type === 'p' ) {
				$this->fold_pageview( $record );
			} elseif ( $type === 'e' ) {
				$this->fold_event( $record );
			} elseif ( $type === 'c' ) {
				$this->fold_click( $record );
			} elseif ( $type === 'g' ) {
				$this->fold_goal( $record );
			} elseif ( $type === 'b' ) {
				$this->fold_bot( $record );
			} elseif ( $type === 'v' ) {
				$this->fold_vitals( $record );
			} elseif ( $type === 't' ) {
				$this->fold_time( $record );
			}
		}
	}
}
