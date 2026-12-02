<?php

namespace VireoAnalytics;

use VireoAnalytics\Importers\Importer_Base;

defined( 'ABSPATH' ) || exit;

/**
 * The AJAX endpoints the import screens call: one chunk of a run at a time
 * until the importer reports done, and undo of a finished run. Each chunk
 * reads and updates the run's ledger in Import_Run_State.
 */
final class Import_Ajax {

	private Import_Controller $controller;

	public function __construct( Import_Controller $controller ) {
		$this->controller = $controller;
	}

	public function ajax_import_chunk(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'forbidden' ], 403 );
		}
		check_ajax_referer( 'vireo_import', 'nonce' );

		$slug     = isset( $_POST['importer'] ) ? sanitize_key( (string) wp_unslash( $_POST['importer'] ) ) : '';
		$importer = $this->controller->get( $slug );
		if ( ! $importer ) {
			wp_send_json_error( [ 'message' => 'unknown_importer' ], 400 );
		}

		$run = Importer_Base::valid_run( isset( $_POST['run'] ) ? sanitize_key( (string) wp_unslash( $_POST['run'] ) ) : '' );
		if ( '' === $run ) {
			wp_send_json_error( [ 'message' => __( 'This import screen is out of date. Reload it and start the import again.', 'vireo-analytics' ) ], 200 );
		}
		$importer->set_run( $run );

		$offset        = isset( $_POST['offset'] ) ? max( 0, (int) $_POST['offset'] ) : 0;
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON blob; values are validated per-key by the importer
		$params_raw    = isset( $_POST['params'] ) ? wp_unslash( (string) $_POST['params'] ) : '';
		$params        = [];
		if ( '' !== $params_raw ) {
			$decoded = json_decode( $params_raw, true );
			if ( is_array( $decoded ) ) {
				$params = $decoded;
			}
		}

		// Captured before the run, because an importer clears its stored
		// parameters when it finishes and the range would be gone by the time
		// there is something to record.
		$range = [ 'start' => '', 'end' => '' ];
		if ( isset( $params['date_start'] ) || isset( $params['date_end'] ) ) {
			$range['start'] = sanitize_text_field( (string) ( $params['date_start'] ?? '' ) );
			$range['end']   = sanitize_text_field( (string) ( $params['date_end'] ?? '' ) );
		} elseif ( method_exists( $importer, 'get_saved_params' ) ) {
			$saved          = (array) $importer->get_saved_params();
			$range['start'] = sanitize_text_field( (string) ( $saved['date_start'] ?? '' ) );
			$range['end']   = sanitize_text_field( (string) ( $saved['date_end'] ?? '' ) );
		}

		// The offset comes from the browser and the importer's upserts are
		// additive, so replaying a chunk adds its numbers a second time. That's a
		// live risk: the client retries on a dropped response, and the response
		// can drop *after* the writes committed. Keep a server-side ledger of
		// offsets already imported for this run and refuse to apply one twice.
		$ledger_key = Importer_Base::run_option( 'vireo_import_done_', $slug, $run );
		$done       = get_option( $ledger_key, [] );
		$done       = is_array( $done ) ? $done : [];

		// Offset 0 means a fresh run: forget what a previous run imported.
		if ( 0 === $offset ) {
			$done = [];
			Import_Run_State::record_unfinished( $slug, $run );
			Import_Run_State::sweep_run_state( $slug );
		}

		if ( isset( $done[ (string) $offset ] ) ) {
			// Already applied. Don't import again — just move the client along.
			//
			// The step has to come from the ledger, not from a constant. It
			// used to add a flat 100, which is not any importer's chunk size:
			// the date-windowed ones advance 14 days (Analytics) or 30
			// (Jetpack), so replaying one chunk would have skipped months
			// without a word. Nothing retries today, so this never fired, but
			// it would have been silent when it did.
			$recorded = $done[ (string) $offset ];

			wp_send_json_success(
				[
					'imported'    => 0,
					'next_offset' => (int) ( $recorded['next_offset'] ?? $offset ),
					'total'       => (int) ( $recorded['total'] ?? 0 ),
					'done'        => (bool) ( $recorded['done'] ?? false ),
					'replayed'    => true,
				]
			);
		}

		// Days Vireo Analytics tracked itself already hold a count, and an
		// import adds to it, so a day both plugins recorded would be counted
		// twice. Stop the run the day before Vireo's own data begins unless
		// the person chose to include those days. Worked out once, when the
		// run starts: its own writes would move the answer if it were redone
		// for every chunk.
		$cutoff_key = Importer_Base::run_option( 'vireo_import_cutoff_', $slug, $run );
		$run_state  = get_option( $cutoff_key, null );
		if ( 0 === $offset || ! is_array( $run_state ) ) {
			$include  = ! empty( $params['include_own_days'] ) || Import_Run_State::take_include_own( $slug, $run );
			$own_from = (string) Import_History::own_data_start();
			$cutoff   = $include ? '' : $own_from;
			// "Replace these days": earlier runs of this source come out of the
			// days this one writes, so those days aren't skipped.
			$replace = null;
			if ( Import_Run_State::take_replace( $slug, $run ) ) {
				$to      = '' !== $cutoff && '' !== $range['end'] ? min( $range['end'], Import_History::day_before( $cutoff ) ) : $range['end'];
				$replace = Import_Run_State::replacing( $slug, $range['start'], $to );
			}
			$run_state = [
				'own_from' => $own_from,
				'cutoff'   => $cutoff,
				// Every import walks the source's whole history (or the range
				// asked for), so the days already brought in, from this source
				// or another, are skipped rather than added again. A run that
				// stopped partway was filed above, so this one fills only the
				// gap it left.
				'skip'     => Import_History::skip_ranges( $slug, null === $replace ? [] : [ 'from' => $replace['from'], 'to' => $replace['to'] ] ),
				'replace'  => $replace,
			];
			update_option( $cutoff_key, $run_state, false );
		}
		$cutoff = (string) ( $run_state['cutoff'] ?? '' );
		$importer->set_cutoff( $cutoff );
		$importer->set_skip( (array) ( $run_state['skip'] ?? [] ) );

		// Everything a chunk writes commits together, so a chunk that stops
		// part way leaves nothing of itself behind and the retry writes its
		// days whole. A restore overwrites rather than adds, and empties the
		// tables on Replace, so it commits as it goes.
		$atomic  = 'backup' !== $slug;
		$replace = $atomic && is_array( $run_state['replace'] ?? null ) ? $run_state['replace'] : null;
		if ( $atomic ) {
			Import_Ledger::start_chunk();
		}
		try {
			$result = $importer->import_chunk( $params, $offset, 100 );
			if ( '' === (string) ( $result['error'] ?? '' ) ) {
				$released = Import_Run_State::replace_in_chunk( $replace, ! empty( $result['done'] ) );
				if ( $atomic ) {
					Import_Ledger::end_chunk( true );
				}
				Import_Run_State::release_replaced( $replace, $released );
			}
		} catch ( \Throwable $e ) {
			if ( $atomic ) {
				Import_Ledger::end_chunk( false );
			}
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( '[vireo-analytics] import error: ' . $e->getMessage() );
			}
			// A failed import used to leave the WordPress.com API key stashed
			// server-side with nothing to clean it up.
			if ( 'jetpack' === $slug ) {
				$this->controller->get_jetpack()->clear_params();
			}
			if ( 'plausible' === $slug ) {
				$this->controller->get_plausible()->abort();
			}
			if ( 'backup' === $slug ) {
				$this->controller->get_backup()->abort();
			}
			if ( ! $atomic ) {
				Import_Run_State::keep_failed( $ledger_key, $done, $offset, $importer->written() );
			}
			wp_send_json_error( [ 'message' => $e->getMessage() ], 200 );
		}

		// A failed chunk still returns done => true, so the client stops looping
		// rather than hammering an endpoint that cannot succeed. It is not a
		// finished import though, and everything below treats done as finished:
		// it would file the range in the history, clear the replay ledger, and
		// hand the browser a success envelope the JS renders as "Import
		// complete". The error message, which says exactly what to fix, never
		// reached the screen. Bail before any of that.
		if ( '' !== (string) ( $result['error'] ?? '' ) ) {
			if ( $atomic ) {
				Import_Ledger::end_chunk( false );
			} else {
				Import_Run_State::keep_failed( $ledger_key, $done, $offset, $importer->written() );
			}
			wp_send_json_error( [ 'message' => (string) $result['error'] ], 200 );
		}

		$done[ (string) $offset ] = [
			'total'       => (int) ( $result['total'] ?? 0 ),
			'done'        => (bool) ( $result['done'] ?? false ),
			// Remembered so a replay resumes where this chunk actually ended,
			// whatever window size the importer uses.
			'next_offset' => (int) ( $result['next_offset'] ?? $offset ),
			'written'     => $importer->written(),
		];
		update_option( $ledger_key, $done, false );

		if ( ! empty( $result['done'] ) ) {
			$written = Import_Run_State::sum_written( $done, (string) ( $run_state['own_from'] ?? '' ) ) + [ 'run' => $run ];

			// The replaced runs' entries keep what is left of them.
			foreach ( null === $replace ? [] : $replace['runs'] as $replaced ) {
				Import_History::release( (string) $replaced, $replace['from'], $replace['to'], Import_Ledger::totals( (string) $replaced ) );
			}

			delete_option( $ledger_key );
			delete_option( $cutoff_key );

			// A run that wrote nothing leaves no entry: it covers nothing. Filed
			// by the range it asked for, a run that came back empty (a wrong
			// API key, a source with no views) would block every later import
			// of those days. A restore keeps no ledger, so it is filed as before.
			if ( 0 === $written['days'] && '' === $range['start'] && '' === $range['end'] ) {
				$result['summary'] = sprintf(
					/* translators: %s: name of the analytics plugin */
					__( 'Everything %s recorded is already in Vireo Analytics.', 'vireo-analytics' ),
					$importer->name()
				);
			} elseif ( 0 === $written['days'] && $atomic && [] === Import_Ledger::days( [ $run ] ) ) {
				$format            = (string) get_option( 'date_format', 'F j, Y' );
				$result['summary'] = sprintf(
					/* translators: 1: name of the analytics plugin, 2: first day of the range, 3: last day of the range */
					__( '%1$s returned no new views for %2$s to %3$s, so nothing was imported.', 'vireo-analytics' ),
					$importer->name(),
					vireo_format_day( $range['start'], $format ),
					vireo_format_day( $range['end'], $format )
				);
			} else {
				Import_History::record( $slug, $range['start'], $range['end'], $written );

				$latest            = Import_History::latest( $slug );
				$result['summary'] = null === $latest ? '' : Import_History::summary( $latest );

				// A restore says what else it did (the settings that came back,
				// parts of the file it had no table for) once it has finished.
				if ( 'backup' === $slug && '' !== (string) ( $result['label'] ?? '' ) && __( 'Restored.', 'vireo-analytics' ) !== $result['label'] ) {
					$result['summary'] = trim( $result['summary'] . ' ' . $result['label'] );
				}
			}
		}

		wp_send_json_success( $result );
	}

	/**
	 * Stop and undo, second half: the browser has stopped sending chunks and
	 * asks for the run's writes to come back out. Same undo as the history's
	 * "Undo this import"; the run's replay ledger goes too, so the next run
	 * doesn't file a stopped run that no longer holds anything.
	 */
	public function ajax_undo_run(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'forbidden' ], 403 );
		}
		check_ajax_referer( 'vireo_import', 'nonce' );

		$slug = isset( $_POST['importer'] ) ? sanitize_key( (string) wp_unslash( $_POST['importer'] ) ) : '';
		$run  = Importer_Base::valid_run( isset( $_POST['run'] ) ? sanitize_key( (string) wp_unslash( $_POST['run'] ) ) : '' );
		if ( '' === $run || ! $this->controller->get( $slug ) || 'backup' === $slug ) {
			wp_send_json_error( [ 'message' => 'unknown_run' ], 400 );
		}

		try {
			Import_Run_State::undo( $run );
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( '[vireo-analytics] stop and undo error: ' . $e->getMessage() );
			}
			wp_send_json_error( [ 'message' => 'undo_failed' ], 200 );
		}

		delete_option( Importer_Base::run_option( 'vireo_import_done_', $slug, $run ) );
		delete_option( Importer_Base::run_option( 'vireo_import_cutoff_', $slug, $run ) );

		wp_send_json_success( [ 'undone' => true ] );
	}
}
