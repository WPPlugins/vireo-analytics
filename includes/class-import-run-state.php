<?php

namespace VireoAnalytics;

use VireoAnalytics\Importers\Importer_Base;

defined( 'ABSPATH' ) || exit;

/**
 * Run state for imports, kept apart from the admin and AJAX handlers that
 * drive it: the per-run ledgers of finished chunks, the cutoff and replace
 * flags carried from the start form to the first chunk, the ranges a re-run
 * replaces, the flash notice, and undo.
 */
final class Import_Run_State {

	/**
	 * Where a start handler sends the browser to begin the run.
	 */
	public static function running_url( string $redirect, string $run ): string {
		return add_query_arg(
			[
				'run'  => $run,
				'_vrn' => wp_create_nonce( 'vireo_import_running_' . $run ),
			],
			$redirect
		);
	}

	/** Where an importer's flash message waits for the current user. */
	private static function flash_key(): string {
		return 'vireo_import_flash_' . get_current_user_id();
	}

	/**
	 * Park a message for the next request instead of putting it in the URL.
	 *
	 * These were rendered from a query argument straight into an admin notice.
	 * Escaped, so nothing ran, but a crafted link could still put an
	 * attacker's words in a red box on an admin screen.
	 */
	public static function set_flash( string $message ): void {
		if ( '' !== $message ) {
			set_transient( self::flash_key(), $message, 60 );
		}
	}

	/**
	 * The Google Analytics and Jetpack forms post to admin-post.php and the run
	 * starts after a redirect, so their "include Vireo's own days" choice is
	 * held here for the first chunk to pick up.
	 */
	public static function remember_include_own( string $slug, string $run ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers check the nonce first
		if ( ! empty( $_POST['include_own_days'] ) ) {
			set_transient( Importer_Base::run_option( 'vireo_import_own_', $slug, $run ), 1, HOUR_IN_SECONDS );
		}
	}

	public static function take_include_own( string $slug, string $run ): bool {
		$key  = Importer_Base::run_option( 'vireo_import_own_', $slug, $run );
		$flag = (bool) get_transient( $key );
		delete_transient( $key );
		return $flag;
	}

	/** The same, for "Replace these days" on an export upload. */
	public static function remember_replace( string $slug, string $run ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers check the nonce first
		if ( ! empty( $_POST['replace_days'] ) ) {
			set_transient( Importer_Base::run_option( 'vireo_import_replace_', $slug, $run ), 1, HOUR_IN_SECONDS );
		}
	}

	public static function take_replace( string $slug, string $run ): bool {
		$key  = Importer_Base::run_option( 'vireo_import_replace_', $slug, $run );
		$flag = (bool) get_transient( $key );
		delete_transient( $key );
		return $flag;
	}

	/**
	 * The earlier runs of this source that "Replace these days" takes out of
	 * from..to, so a corrected export can go in their place. Only runs with a
	 * ledger can be taken out exactly; the days of any other run stay as they
	 * are and stay skipped. Nothing is taken out here: each chunk takes these
	 * runs' figures out of the days it writes, in its own transaction, and the
	 * last chunk takes out whatever the new file didn't hold.
	 *
	 * @return array{from:string,to:string,runs:string[]}|null Null when the range isn't two dates in order.
	 */
	public static function replacing( string $slug, string $from, string $to ): ?array {
		$date = '/^\d{4}-\d{2}-\d{2}$/';
		if ( 1 !== preg_match( $date, $from ) || 1 !== preg_match( $date, $to ) || $from > $to ) {
			return null;
		}
		$runs = [];
		foreach ( Import_History::all( $slug ) as $entry ) {
			$overlaps = array_filter( Import_History::imported_ranges( [ $entry ] ), static fn( array $r ): bool => $r['from'] <= $to && $r['to'] >= $from );
			if ( Import_History::undoable( $entry ) && [] !== $overlaps ) {
				$runs[] = $entry['run'];
			}
		}
		return [
			'from' => $from,
			'to'   => $to,
			'runs' => $runs,
		];
	}

	/**
	 * A chunk of a replacing run wrote its figures; take the earlier runs'
	 * figures out of the same days and tables before it commits. The last
	 * chunk also takes them out of the rest of the range.
	 *
	 * @param array{from:string,to:string,runs:string[]}|null $replace
	 * @return array<int,array{from:string,to:string}> The spans taken out, for release_replaced() once the chunk commits.
	 */
	public static function replace_in_chunk( ?array $replace, bool $last ): array {
		if ( null === $replace ) {
			return [];
		}
		$dates = [];
		foreach ( $replace['runs'] as $run ) {
			$dates = Import_Ledger::replace_touched( (string) $run, $replace['from'], $replace['to'] );
			if ( $last ) {
				Import_Ledger::undo( (string) $run, $replace['from'], $replace['to'] );
			}
		}
		return Import_History::collapse( $dates );
	}

	/**
	 * The earlier runs' entries stop covering the days a committed chunk took
	 * out of them. Done per chunk, not once the run finishes: a run that stops
	 * part way and is then undone would otherwise leave those days empty but
	 * still skipped by every later import.
	 *
	 * @param array{from:string,to:string,runs:string[]}|null $replace
	 * @param array<int,array{from:string,to:string}>         $spans
	 */
	public static function release_replaced( ?array $replace, array $spans ): void {
		foreach ( null === $replace ? [] : $replace['runs'] as $run ) {
			foreach ( $spans as $span ) {
				Import_History::release( (string) $run, $span['from'], $span['to'], Import_Ledger::totals( (string) $run ) );
			}
		}
	}

	/**
	 * Drop the ledger and cutoff of runs of this importer that started over a
	 * day ago. A run that finishes removes its own; these are the ones that
	 * failed or were closed partway.
	 */
	/**
	 * File runs of this importer that stopped before finishing, a closed tab,
	 * a cancel or an error, in the history. Their chunks wrote real numbers,
	 * and only a finished run used to be recorded, so the next run had no way
	 * to know those days were already in.
	 */
	public static function record_unfinished( string $slug, string $current ): void {
		global $wpdb;
		$prefix = 'vireo_import_done_' . $slug . '_';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- option names by prefix; no API for that
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( $prefix ) . '%'
			)
		);

		foreach ( (array) $names as $name ) {
			$run = Importer_Base::valid_run( substr( (string) $name, strlen( $prefix ) ) );
			if ( '' === $run || $run === $current ) {
				continue;
			}
			$state   = get_option( Importer_Base::run_option( 'vireo_import_cutoff_', $slug, $run ), [] );
			$written = self::sum_written( (array) get_option( (string) $name, [] ), (string) ( is_array( $state ) ? ( $state['own_from'] ?? '' ) : '' ) ) + [ 'run' => $run ];
			if ( $written['days'] > 0 ) {
				Import_History::record( $slug, $written['first'], $written['last'], $written );
			}
			delete_option( (string) $name );
			delete_option( Importer_Base::run_option( 'vireo_import_cutoff_', $slug, $run ) );
		}
	}

	/**
	 * What a run's chunks wrote between them, from its replay ledger.
	 *
	 * @param array<string, mixed> $done
	 * @return array{first:string,last:string,days:int,pageviews:int,own_from:string}
	 */
	public static function sum_written( array $done, string $own_from ): array {
		$written = [
			'first'     => '',
			'last'      => '',
			'days'      => 0,
			'pageviews' => 0,
			'own_from'  => $own_from,
		];
		foreach ( $done as $chunk ) {
			$w = (array) ( is_array( $chunk ) ? ( $chunk['written'] ?? [] ) : [] );
			if ( '' !== (string) ( $w['first'] ?? '' ) && ( '' === $written['first'] || $w['first'] < $written['first'] ) ) {
				$written['first'] = (string) $w['first'];
			}
			if ( (string) ( $w['last'] ?? '' ) > $written['last'] ) {
				$written['last'] = (string) $w['last'];
			}
			$written['days']      += (int) ( $w['days'] ?? 0 );
			$written['pageviews'] += (int) ( $w['pageviews'] ?? 0 );
		}
		return $written;
	}

	/**
	 * Keep what a failed restore chunk wrote before it stopped in the run's
	 * ledger, so the next run files those days and skips them. Other
	 * importers' chunks commit whole or not at all, so theirs wrote nothing.
	 * The key isn't an offset, so a retry of the same chunk is not mistaken
	 * for a replay.
	 *
	 * @param array<string, mixed>                                   $done
	 * @param array{first:string,last:string,days:int,pageviews:int} $written
	 */
	public static function keep_failed( string $ledger_key, array $done, int $offset, array $written ): void {
		if ( $written['days'] > 0 ) {
			$done[ 'failed-' . $offset ] = [ 'written' => $written ];
			update_option( $ledger_key, $done, false );
		}
	}

	public static function sweep_run_state( string $slug ): void {
		global $wpdb;
		$prefixes = [ 'vireo_import_done_', 'vireo_import_cutoff_' ];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- option names by prefix; no API for that
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( $prefixes[0] . $slug . '_' ) . '%',
				$wpdb->esc_like( $prefixes[1] . $slug . '_' ) . '%'
			)
		);
		foreach ( (array) $names as $name ) {
			$started = Importer_Base::run_started( substr( (string) $name, -19 ) );
			if ( $started > 0 && $started < time() - DAY_IN_SECONDS ) {
				delete_option( (string) $name );
			}
		}
	}

	public static function take_flash(): string {
		$message = get_transient( self::flash_key() );

		if ( ! is_string( $message ) || '' === $message ) {
			return '';
		}

		delete_transient( self::flash_key() );

		return $message;
	}

	/** Take a run's figures back out and forget it. */
	public static function undo( string $run ): void {
		Import_Ledger::undo( $run );
		Import_History::forget( $run );
		if ( class_exists( Reset::class ) ) {
			Reset::clear_caches();
		}
	}

	/**
	 * The last day a full import may write: $latest, or the day before Vireo's
	 * own data starts unless the person chose to import those days too.
	 */
	public static function last_import_day( string $latest ): string {
		$own_since = Import_History::own_data_start();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers check the nonce first
		if ( null !== $own_since && empty( $_POST['include_own_days'] ) && $latest >= $own_since ) {
			return Import_History::day_before( $own_since );
		}
		return $latest;
	}

	/**
	 * Everything the source has, from its first day to $last, less what this
	 * source already brought in at either end.
	 *
	 * @return array{0:string,1:string}|string The range, or why there is nothing to import.
	 */
	public static function full_range( string $slug, string $source_name, string $first, string $last ) {
		if ( '' === $first ) {
			/* translators: %s: name of the analytics service */
			return sprintf( __( '%s has no recorded views for this site.', 'vireo-analytics' ), $source_name );
		}

		// Every day the source has is one Vireo counted itself.
		if ( $first > $last ) {
			return sprintf(
				/* translators: 1: name of the analytics service, 2: date */
				__( '%1$s has no views before %2$s, when Vireo Analytics started counting, so there is nothing to import.', 'vireo-analytics' ),
				$source_name,
				mysql2date( (string) get_option( 'date_format', 'F j, Y' ), Import_History::day_after( $last ) )
			);
		}

		$range = Import_History::uncovered_span( $slug, $first, $last );
		if ( null === $range ) {
			return sprintf(
				/* translators: 1: name of the analytics service, 2: date */
				__( 'Everything %1$s recorded up to %2$s is already in Vireo Analytics.', 'vireo-analytics' ),
				$source_name,
				mysql2date( (string) get_option( 'date_format', 'F j, Y' ), $last )
			);
		}

		return $range;
	}
}
