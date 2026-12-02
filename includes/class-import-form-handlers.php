<?php

namespace VireoAnalytics;

use VireoAnalytics\Importers\Importer_Base;
use VireoAnalytics\Importers\Jetpack_Importer;
use VireoAnalytics\Importers\Matomo_Importer;
use VireoAnalytics\Importers\Cloudflare_Importer;
use VireoAnalytics\Importers\Backup_Importer;

defined( 'ABSPATH' ) || exit;

/**
 * The admin-post handlers behind the import forms: each checks the request,
 * saves the source's settings, works out the range and redirects to the
 * screen that drives the run. Undo and the "forget saved key" buttons post
 * here too.
 */
final class Import_Form_Handlers {

	private Import_Controller $controller;

	public function __construct( Import_Controller $controller ) {
		$this->controller = $controller;
	}

	/**
	 * Keep the uploaded backup for the run and send the browser back to begin.
	 */
	public function handle_start_backup_import(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}
		check_admin_referer( 'vireo_start_backup_import' );
		$run = Importer_Base::new_run();
		// A backup carries Vireo's own days on purpose: the file is the record.
		set_transient( Importer_Base::run_option( 'vireo_import_own_', 'backup', $run ), 1, HOUR_IN_SECONDS );

		$redirect = add_query_arg( [ 'page' => Import_Controller::PAGE_BACKUP ], admin_url( 'admin.php' ) );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above
		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( (string) $_POST['mode'] ) ) : 'merge';
		if ( ! in_array( $mode, Backup_Importer::MODES, true ) ) {
			$mode = 'merge';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above
		if ( 'replace' === $mode && empty( $_POST['confirm_replace'] ) ) {
			Import_Run_State::set_flash( __( 'Replacing deletes everything Vireo Analytics has recorded here before loading the file. Tick the box to confirm, or choose Merge.', 'vireo-analytics' ) );
			wp_safe_redirect( $redirect );
			exit;
		}

		$files = self::uploaded_files( 'backup_file' );
		if ( empty( $files ) ) {
			Import_Run_State::set_flash( __( 'Choose the backup file to begin.', 'vireo-analytics' ) );
			wp_safe_redirect( $redirect );
			exit;
		}

		$importer = $this->controller->get_backup();
		$importer->set_run( $run );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above
		$staged = $importer->stage_upload( $files[0], $mode, ! empty( $_POST['restore_settings'] ), ! empty( $_POST['restore_sensitive'] ) );

		if ( is_wp_error( $staged ) ) {
			Import_Run_State::set_flash( $staged->get_error_message() );
			wp_safe_redirect( $redirect );
			exit;
		}

		wp_safe_redirect( Import_Run_State::running_url( $redirect, $run ) );
		exit;
	}

	/** Forget the stored Matomo auth token. */
	public function handle_forget_matomo(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( 'vireo_forget_matomo_token' );

		$this->controller->get_matomo()->clear_params();

		Import_Run_State::set_flash( __( 'The saved token has been removed.', 'vireo-analytics' ) );
		wp_safe_redirect( add_query_arg( [ 'page' => Import_Controller::PAGE_MATOMO ], admin_url( 'admin.php' ) ) );
		exit;
	}

	public function handle_start_fathom(): void {
		$this->start_api_import( 'fathom' );
	}

	public function handle_start_simple_analytics(): void {
		$this->start_api_import( 'simple-analytics' );
	}

	/**
	 * Save the key and the site, work out the days to fetch, and send the
	 * browser back to begin the run. Shared by every Api_Importer.
	 */
	private function start_api_import( string $slug ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}
		check_admin_referer( 'vireo_start_' . str_replace( '-', '_', $slug ) . '_import' );
		$run = Importer_Base::new_run();
		Import_Run_State::remember_include_own( $slug, $run );

		$importer = $this->controller->get( $slug );
		$redirect = add_query_arg( [ 'page' => Import_Controller::API_PAGES[ $slug ] ], admin_url( 'admin.php' ) );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked above
		$key    = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['api_key'] ) ) : '';
		$target = $importer->normalize_target( isset( $_POST['target'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['target'] ) ) : '' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( '' === $key && ! $importer->has_saved_key() ) {
			Import_Run_State::set_flash( __( 'Enter the API key to begin.', 'vireo-analytics' ) );
			wp_safe_redirect( $redirect );
			exit;
		}
		if ( '' === $target ) {
			Import_Run_State::set_flash( $importer->target_error() );
			wp_safe_redirect( $redirect );
			exit;
		}

		$last  = Import_Run_State::last_import_day( gmdate( 'Y-m-d', strtotime( '-1 day' ) ) );
		$first = $importer->first_day( '' !== $key ? $key : $importer->get_saved_params()['api_key'], $target, $last );
		if ( is_wp_error( $first ) ) {
			Import_Run_State::set_flash( $first->get_error_message() );
			wp_safe_redirect( $redirect );
			exit;
		}

		$range = Import_Run_State::full_range( $slug, $importer->name(), $first, $last );
		if ( is_string( $range ) ) {
			Import_Run_State::set_flash( $range );
			wp_safe_redirect( $redirect );
			exit;
		}
		[ $date_start, $date_end ] = $range;

		$importer->save_params(
			[
				'api_key'    => $key,
				'target'     => $target,
				'date_start' => $date_start,
				'date_end'   => $date_end,
			]
		);

		wp_safe_redirect( Import_Run_State::running_url( $redirect, $run ) );
		exit;
	}

	/** Remove the stored API key of an Api_Importer. */
	public function handle_forget_api_key(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( 'vireo_forget_api_key' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above
		$slug = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( (string) $_POST['source'] ) ) : '';
		if ( ! isset( Import_Controller::API_PAGES[ $slug ] ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), '', [ 'response' => 403 ] );
		}

		$this->controller->get( $slug )->clear_params();

		Import_Run_State::set_flash( __( 'The saved key has been removed.', 'vireo-analytics' ) );
		wp_safe_redirect( add_query_arg( [ 'page' => Import_Controller::API_PAGES[ $slug ] ], admin_url( 'admin.php' ) ) );
		exit;
	}

	public function handle_forget_clicky(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( 'vireo_forget_clicky_key' );

		$this->controller->get_clicky()->clear_params();

		Import_Run_State::set_flash( __( 'The saved sitekey has been removed.', 'vireo-analytics' ) );
		wp_safe_redirect( add_query_arg( [ 'page' => Import_Controller::PAGE_CLICKY ], admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Forget the stored service-account key.
	 *
	 * Once pasted there was no way to remove it short of deleting the plugin,
	 * so a key handed over for a one-off import stayed in the database for the
	 * life of the site. Anyone who can reach this screen can revoke it.
	 */
	public function handle_forget_ga4(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( 'vireo_forget_ga4_key' );

		$this->controller->get_ga4()->clear_params();

		Import_Run_State::set_flash( __( 'The saved key has been removed.', 'vireo-analytics' ) );
		wp_safe_redirect( add_query_arg( [ 'page' => Import_Controller::PAGE_GA4 ], admin_url( 'admin.php' ) ) );
		exit;
	}

	public function handle_forget_cloudflare(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( 'vireo_forget_cloudflare_token' );

		$this->controller->get_cloudflare()->clear_params();

		Import_Run_State::set_flash( __( 'The saved token has been removed.', 'vireo-analytics' ) );
		wp_safe_redirect( add_query_arg( [ 'page' => Import_Controller::PAGE_CLOUDFLARE ], admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Undo one import: take out exactly what it added and drop its history
	 * entry, so its days can be imported again. Needs the capability, a nonce
	 * bound to the run, and the confirmation box ticked, as Reset statistics
	 * needs its word typed.
	 */
	public function handle_undo(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is checked next, against this run
		$run = Importer_Base::valid_run( isset( $_POST['run'] ) ? sanitize_key( wp_unslash( (string) $_POST['run'] ) ) : '' );
		check_admin_referer( Import_Controller::UNDO_ACTION . '_' . $run );

		$entry    = Import_History::find( $run );
		$redirect = null === $entry ? Settings::url( 'data' ) : $this->controller->page_url_for( $entry['source'] );
		$redirect = '' === $redirect ? Settings::url( 'data' ) : $redirect;

		if ( null === $entry || ! Import_History::undoable( $entry ) ) {
			wp_safe_redirect( add_query_arg( 'vireo_undo', 'gone', $redirect ) );
			exit;
		}
		if ( empty( $_POST['confirm_undo'] ) ) {
			wp_safe_redirect( add_query_arg( 'vireo_undo', 'unconfirmed', $redirect ) );
			exit;
		}

		try {
			Import_Run_State::undo( $run );
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( '[vireo-analytics] undo error: ' . $e->getMessage() );
			}
			wp_safe_redirect( add_query_arg( 'vireo_undo', 'failed', $redirect ) );
			exit;
		}

		wp_safe_redirect( add_query_arg( 'vireo_undo', 'done', $redirect ) );
		exit;
	}

	public function handle_start_matomo(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}
		check_admin_referer( 'vireo_start_matomo_import' );
		$run = Importer_Base::new_run();
		Import_Run_State::remember_include_own( 'matomo', $run );

		$redirect = add_query_arg( [ 'page' => Import_Controller::PAGE_MATOMO ], admin_url( 'admin.php' ) );
		$importer = $this->controller->get_matomo();
		$saved    = $importer->get_saved_params();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked above
		$site_url = Matomo_Importer::normalize_site_url( isset( $_POST['site_url'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['site_url'] ) ) : '' );
		$site_id  = isset( $_POST['site_id'] ) ? (string) preg_replace( '/\D+/', '', sanitize_text_field( wp_unslash( (string) $_POST['site_id'] ) ) ) : '';
		$token    = isset( $_POST['token'] ) ? trim( sanitize_text_field( wp_unslash( (string) $_POST['token'] ) ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( '' === $token ) {
			$token = $saved['token'];
		}

		if ( '' === $site_url ) {
			Import_Run_State::set_flash( __( 'Enter the address of your Matomo, starting with https://.', 'vireo-analytics' ) );
			wp_safe_redirect( $redirect );
			exit;
		}
		if ( '' === ltrim( $site_id, '0' ) ) {
			Import_Run_State::set_flash( __( 'Enter the numeric site ID from Matomo.', 'vireo-analytics' ) );
			wp_safe_redirect( $redirect );
			exit;
		}
		if ( '' === $token ) {
			Import_Run_State::set_flash( __( 'Paste a Matomo auth token to begin.', 'vireo-analytics' ) );
			wp_safe_redirect( $redirect );
			exit;
		}

		$first = $importer->first_day( $site_url, $site_id, $token );
		if ( is_wp_error( $first ) ) {
			Import_Run_State::set_flash( $first->get_error_message() );
			wp_safe_redirect( $redirect );
			exit;
		}

		$last  = Import_Run_State::last_import_day( gmdate( 'Y-m-d', strtotime( '-1 day' ) ) );
		$range = Import_Run_State::full_range( 'matomo', $importer->name(), $first, $last );
		if ( is_string( $range ) ) {
			Import_Run_State::set_flash( $range );
			wp_safe_redirect( $redirect );
			exit;
		}
		[ $date_start, $date_end ] = $range;

		$importer->save_params(
			[
				'site_url'   => $site_url,
				'site_id'    => $site_id,
				'token'      => $token,
				'date_start' => $date_start,
				'date_end'   => $date_end,
			]
		);

		wp_safe_redirect( Import_Run_State::running_url( $redirect, $run ) );
		exit;
	}

	public function handle_start_clicky(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}
		check_admin_referer( 'vireo_start_clicky_import' );
		$run = Importer_Base::new_run();
		Import_Run_State::remember_include_own( 'clicky', $run );

		$redirect = add_query_arg( [ 'page' => Import_Controller::PAGE_CLICKY ], admin_url( 'admin.php' ) );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked above
		$site_id = isset( $_POST['site_id'] ) ? preg_replace( '/\D+/', '', sanitize_text_field( wp_unslash( (string) $_POST['site_id'] ) ) ) : '';
		$sitekey = isset( $_POST['sitekey'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( (string) $_POST['sitekey'] ) ) ) : '';
		$since   = isset( $_POST['date_start'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['date_start'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$importer = $this->controller->get_clicky();

		if ( '' === $site_id ) {
			Import_Run_State::set_flash( __( 'Enter the numeric Clicky site ID.', 'vireo-analytics' ) );
			wp_safe_redirect( $redirect );
			exit;
		}
		if ( '' === $sitekey ) {
			$sitekey = $importer->get_saved_params()['sitekey'];
		}
		if ( '' === $sitekey ) {
			Import_Run_State::set_flash( __( 'Enter the Clicky sitekey to begin.', 'vireo-analytics' ) );
			wp_safe_redirect( $redirect );
			exit;
		}

		$last = Import_Run_State::last_import_day( gmdate( 'Y-m-d', strtotime( '-1 day' ) ) );

		// A start date given here replaces the search for Clicky's first day.
		if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $since ) && false !== strtotime( $since ) ) {
			$first = $since;
		} else {
			$first = $importer->first_day( $site_id, $sitekey, $last );
			if ( is_wp_error( $first ) ) {
				Import_Run_State::set_flash( $first->get_error_message() );
				wp_safe_redirect( $redirect );
				exit;
			}
		}

		$range = Import_Run_State::full_range( 'clicky', $importer->name(), $first, $last );
		if ( is_string( $range ) ) {
			Import_Run_State::set_flash( $range );
			wp_safe_redirect( $redirect );
			exit;
		}
		[ $date_start, $date_end ] = $range;

		$importer->save_params(
			[
				'site_id'    => $site_id,
				'sitekey'    => $sitekey,
				'date_start' => $date_start,
				'date_end'   => $date_end,
			]
		);

		wp_safe_redirect( Import_Run_State::running_url( $redirect, $run ) );
		exit;
	}

	public function handle_start_ga4(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}
		check_admin_referer( 'vireo_start_ga4_import' );
		$run = Importer_Base::new_run();
		Import_Run_State::remember_include_own( 'ga4', $run );

		$redirect = add_query_arg( [ 'page' => Import_Controller::PAGE_GA4 ], admin_url( 'admin.php' ) );

		// The key is JSON with newlines inside the private key, so it must not
		// go through sanitize_text_field(), which would flatten it and break
		// the signature. It is validated by being parsed instead.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above
		$key_json = isset( $_POST['key_json'] ) ? trim( wp_unslash( (string) $_POST['key_json'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above
		$property = isset( $_POST['property_id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['property_id'] ) ) : '';

		$importer = $this->controller->get_ga4();

		if ( '' !== $key_json ) {
			$parsed = json_decode( $key_json, true );
			if ( ! is_array( $parsed ) || empty( $parsed['client_email'] ) || empty( $parsed['private_key'] ) ) {
				Import_Run_State::set_flash( __( 'That key file could not be read. Paste the whole JSON file, including the private key.', 'vireo-analytics' ) );
				wp_safe_redirect( $redirect );
				exit;
			}
		} elseif ( ! $importer->has_saved_key() ) {
			Import_Run_State::set_flash( __( 'Paste the service account key file to begin.', 'vireo-analytics' ) );
			wp_safe_redirect( $redirect );
			exit;
		}

		if ( '' === preg_replace( '/\D+/', '', $property ) ) {
			Import_Run_State::set_flash( __( 'Enter the numeric GA4 property ID.', 'vireo-analytics' ) );
			wp_safe_redirect( $redirect );
			exit;
		}

		$last  = Import_Run_State::last_import_day( gmdate( 'Y-m-d', strtotime( '-1 day' ) ) );
		$first = $importer->first_day( '' !== $key_json ? $key_json : $importer->get_saved_params()['key_json'], $property, $last );
		if ( is_wp_error( $first ) ) {
			Import_Run_State::set_flash( $first->get_error_message() );
			wp_safe_redirect( $redirect );
			exit;
		}

		$range = Import_Run_State::full_range( 'ga4', $importer->name(), $first, $last );
		if ( is_string( $range ) ) {
			Import_Run_State::set_flash( $range );
			wp_safe_redirect( $redirect );
			exit;
		}
		[ $date_start, $date_end ] = $range;

		$importer->save_params(
			[
				'key_json'    => $key_json,
				'property_id' => $property,
				'date_start'  => $date_start,
				'date_end'    => $date_end,
			]
		);

		wp_safe_redirect( Import_Run_State::running_url( $redirect, $run ) );
		exit;
	}

	public function handle_start_cloudflare(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}
		check_admin_referer( 'vireo_start_cloudflare_import' );
		$run = Importer_Base::new_run();
		Import_Run_State::remember_include_own( 'cloudflare', $run );

		$redirect = add_query_arg( [ 'page' => Import_Controller::PAGE_CLOUDFLARE ], admin_url( 'admin.php' ) );
		$importer = $this->controller->get_cloudflare();
		$saved    = $importer->get_saved_params();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked above
		$token   = isset( $_POST['api_token'] ) ? trim( sanitize_text_field( wp_unslash( (string) $_POST['api_token'] ) ) ) : '';
		$account = isset( $_POST['account_id'] ) ? Cloudflare_Importer::clean_id( sanitize_text_field( wp_unslash( (string) $_POST['account_id'] ) ) ) : '';
		$site    = isset( $_POST['website'] ) ? Cloudflare_Importer::normalize_host( sanitize_text_field( wp_unslash( (string) $_POST['website'] ) ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		// The form never shows the token again, so a blank field keeps the stored one.
		if ( '' === $token ) {
			$token = $saved['api_token'];
		}
		if ( '' === $token ) {
			Import_Run_State::set_flash( __( 'Paste the Cloudflare API token to begin.', 'vireo-analytics' ) );
			wp_safe_redirect( $redirect );
			exit;
		}
		if ( '' === $account || '' === $site ) {
			Import_Run_State::set_flash( __( 'Enter the account ID and the website.', 'vireo-analytics' ) );
			wp_safe_redirect( $redirect );
			exit;
		}

		$last  = Import_Run_State::last_import_day( gmdate( 'Y-m-d', strtotime( '-1 day' ) ) );
		$found = $importer->discover( $token, $account, $site, $last );
		if ( is_wp_error( $found ) ) {
			Import_Run_State::set_flash( $found->get_error_message() );
			wp_safe_redirect( $redirect );
			exit;
		}

		$range = Import_Run_State::full_range( 'cloudflare', $importer->name(), $found['first'], $last );
		if ( is_string( $range ) ) {
			Import_Run_State::set_flash( $range );
			wp_safe_redirect( $redirect );
			exit;
		}
		[ $date_start, $date_end ] = $range;

		$importer->save_params(
			[
				'api_token'   => $token,
				'account_id'  => $account,
				'website'     => $site,
				'date_start'  => $date_start,
				'date_end'    => $date_end,
				'window_days' => $found['window_days'],
				'page_size'   => $found['page_size'],
			]
		);

		wp_safe_redirect( Import_Run_State::running_url( $redirect, $run ) );
		exit;
	}

	public function handle_start_plausible(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}
		check_admin_referer( 'vireo_start_plausible_import' );
		$run = Importer_Base::new_run();
		Import_Run_State::remember_include_own( 'plausible', $run );
		Import_Run_State::remember_replace( 'plausible', $run );

		$redirect = add_query_arg( [ 'page' => Import_Controller::PAGE_PLAUSIBLE ], admin_url( 'admin.php' ) );

		$date_start = isset( $_POST['date_start'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['date_start'] ) ) : '';
		$date_end   = isset( $_POST['date_end'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['date_end'] ) ) : '';

		foreach ( [ $date_start, $date_end ] as $date ) {
			if ( '' !== $date && 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
				Import_Run_State::set_flash( __( 'Dates must be in YYYY-MM-DD format.', 'vireo-analytics' ) );
				wp_safe_redirect( $redirect );
				exit;
			}
		}
		if ( '' !== $date_start && '' !== $date_end && $date_end < $date_start ) {
			Import_Run_State::set_flash( __( 'Choose a start date on or before the end date.', 'vireo-analytics' ) );
			wp_safe_redirect( $redirect );
			exit;
		}

		$files = self::uploaded_files( 'plausible_export' );
		if ( empty( $files ) ) {
			Import_Run_State::set_flash( __( 'Choose the export file from Plausible to begin.', 'vireo-analytics' ) );
			wp_safe_redirect( $redirect );
			exit;
		}

		$importer = $this->controller->get_plausible();
		$importer->set_run( $run );
		$summary = $importer->stage_uploads( $files, $date_start, $date_end );

		if ( is_wp_error( $summary ) ) {
			Import_Run_State::set_flash( $summary->get_error_message() );
			wp_safe_redirect( $redirect );
			exit;
		}

		wp_safe_redirect( Import_Run_State::running_url( $redirect, $run ) );
		exit;
	}

	/**
	 * Files posted under one field name, as a flat list. Anything PHP did not
	 * receive as an upload this request is dropped, so tmp_name can never point
	 * at a path the browser chose.
	 *
	 * @return array<int, array{name:string, tmp_name:string, error:int, size:int}>
	 */
	private static function uploaded_files( string $field ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked by the caller; tmp_name is verified with is_uploaded_file() below and name is only used for its extension
		$raw = isset( $_FILES[ $field ] ) && is_array( $_FILES[ $field ] ) ? $_FILES[ $field ] : [];
		if ( empty( $raw['tmp_name'] ) ) {
			return [];
		}

		$out = [];
		foreach ( (array) $raw['tmp_name'] as $i => $tmp_name ) {
			$error = (int) ( ( (array) $raw['error'] )[ $i ] ?? UPLOAD_ERR_NO_FILE );
			if ( UPLOAD_ERR_NO_FILE === $error ) {
				continue;
			}
			$tmp_name = (string) $tmp_name;
			if ( UPLOAD_ERR_OK === $error && ! is_uploaded_file( $tmp_name ) ) {
				continue;
			}
			$out[] = [
				'name'     => sanitize_file_name( (string) ( ( (array) $raw['name'] )[ $i ] ?? '' ) ),
				'tmp_name' => $tmp_name,
				'error'    => $error,
				'size'     => (int) ( ( (array) $raw['size'] )[ $i ] ?? 0 ),
			];
		}

		return $out;
	}

	public function handle_start_jetpack(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}
		check_admin_referer( 'vireo_start_jetpack_import' );
		$run = Importer_Base::new_run();
		Import_Run_State::remember_include_own( 'jetpack', $run );

		$redirect = add_query_arg(
			[ 'page' => Import_Controller::PAGE_JETPACK ],
			admin_url( 'admin.php' )
		);

		$importer = $this->controller->get_jetpack();
		$source   = isset( $_POST['source'] ) && Jetpack_Importer::SOURCE_CONNECTION === sanitize_key( wp_unslash( (string) $_POST['source'] ) )
			? Jetpack_Importer::SOURCE_CONNECTION
			: Jetpack_Importer::SOURCE_KEY;
		$api_key  = '';
		$blog_uri = '';

		if ( Jetpack_Importer::SOURCE_CONNECTION === $source ) {
			if ( ! $importer->connection_ready() ) {
				Import_Run_State::set_flash( __( 'This import reads Jetpack Stats through the site\'s Jetpack connection. Reconnect Jetpack, or import with a WordPress.com API key.', 'vireo-analytics' ) );
				wp_safe_redirect( $redirect );
				exit;
			}
		} else {
			$api_key  = isset( $_POST['api_key'] ) ? trim( sanitize_text_field( wp_unslash( (string) $_POST['api_key'] ) ) ) : '';
			$blog_uri = isset( $_POST['blog_uri'] ) ? trim( sanitize_text_field( wp_unslash( (string) $_POST['blog_uri'] ) ) ) : '';

			// The form doesn't echo the saved key back into the page, so a blank
			// field means "reuse the one you're holding", not "clear it".
			if ( '' === $api_key ) {
				$api_key = $importer->get_saved_params()['api_key'];
			}

			if ( '' === $api_key || '' === $blog_uri ) {
				Import_Run_State::set_flash( __( 'All fields are required.', 'vireo-analytics' ) );
				wp_safe_redirect( $redirect );
				exit;
			}

			// Normalize blog_uri — accept either a bare host or a URL.
			if ( false === strpos( $blog_uri, '://' ) ) {
				$blog_uri = 'http://' . $blog_uri;
			}
			$host = wp_parse_url( $blog_uri, PHP_URL_HOST );
			if ( ! is_string( $host ) || '' === $host ) {
				Import_Run_State::set_flash( __( 'Invalid Blog URI.', 'vireo-analytics' ) );
				wp_safe_redirect( $redirect );
				exit;
			}
			$blog_uri = $host;
		}

		$last = Import_Run_State::last_import_day( gmdate( 'Y-m-d' ) );
		try {
			$first = Jetpack_Importer::SOURCE_CONNECTION === $source
				? $importer->first_connected_day( $last )
				: $importer->first_day( $api_key, $blog_uri, $last );
		} catch ( \RuntimeException $e ) {
			Import_Run_State::set_flash( $e->getMessage() );
			wp_safe_redirect( $redirect );
			exit;
		}

		$range = Import_Run_State::full_range( 'jetpack', $importer->name(), $first, $last );
		if ( is_string( $range ) ) {
			Import_Run_State::set_flash( $range );
			wp_safe_redirect( $redirect );
			exit;
		}
		[ $date_start, $date_end ] = $range;

		$importer->save_params(
			[
				'source'     => $source,
				'api_key'    => $api_key,
				'blog_uri'   => $blog_uri,
				'date_start' => $date_start,
				'date_end'   => $date_end,
			]
		);

		// Send the user back to the page; the JS driver sees the run and starts
		// polling. The nonce is bound to the run, so the redirect-back read is
		// verifiable (the redirect originates from this nonce-checked handler).
		wp_safe_redirect( Import_Run_State::running_url( $redirect, $run ) );
		exit;
	}
}
