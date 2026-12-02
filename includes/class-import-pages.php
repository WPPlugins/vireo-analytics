<?php

namespace VireoAnalytics;

use VireoAnalytics\Importers\Clicky_Importer;

defined( 'ABSPATH' ) || exit;

/**
 * The import screens, one per source. The controller registers the menu
 * pages and hands each render callback to this class.
 */
final class Import_Pages {

	private Import_Controller $controller;

	public function __construct( Import_Controller $controller ) {
		$this->controller = $controller;
	}

	public function render_koko_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}
		$importer      = $this->controller->get_koko();
		$is_available  = $importer->is_available();
		$summary       = $is_available ? $importer->get_summary() : null;
		$plugin_active = defined( 'KOKO_ANALYTICS_VERSION' ) || class_exists( '\\KokoAnalytics\\Collector' );
		$last_run      = Import_History::latest( 'koko' );

		$own_since = Import_History::own_data_start();

		include VIREO_DIR . 'templates/admin/import-koko.php';
	}

	/**
	 * Screen for any importer that needs no source-specific options.
	 *
	 * The page slug identifies the importer, so a crafted `page` value can
	 * only ever resolve to something in GENERIC_PAGES — anything else is a
	 * 403 rather than a lookup on user input.
	 */
	public function render_generic_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen routing; no state changes here.
		$page          = isset( $_GET['page'] ) ? sanitize_key( (string) wp_unslash( $_GET['page'] ) ) : '';
		$importer_slug = Import_Controller::GENERIC_PAGES[ $page ] ?? '';
		$importer      = '' === $importer_slug ? null : $this->controller->get( $importer_slug );

		if ( ! $importer ) {
			wp_die( esc_html__( 'Unknown importer.', 'vireo-analytics' ), 404 );
		}

		$is_available = $importer->is_available();
		$record_count = $is_available ? $importer->count_records() : 0;
		$source_name   = $importer->name();
		$carries       = $importer->carries();
		$form_id       = 'va-import-generic-form';
		$last_run      = Import_History::latest( $importer_slug );
		$plugin_active = $this->controller->source_active( $importer_slug );

		$own_since = Import_History::own_data_start();

		include VIREO_DIR . 'templates/admin/import-generic.php';
	}

	public function render_jetpack_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}
		$importer     = $this->controller->get_jetpack();
		$is_available = $importer->is_available();
		$home_host    = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );

		// If a previous run saved params (e.g. user reloaded the page mid-run),
		// expose them back to the form so they can resume / reconfigure.
		$saved = $importer->get_saved_params();

		// The site's own Jetpack connection is the default route when it has one.
		$connected = $importer->connection_ready();

		// Read from a short-lived transient, not the URL, so a crafted link
		// cannot put words in this notice.
		$vireo_import_error = Import_Run_State::take_flash();

		$own_since = Import_History::own_data_start();
		$running   = '' !== $this->controller->running_run();

		include VIREO_DIR . 'templates/admin/import-jetpack.php';
	}

	public function render_ga4_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}

		$importer      = $this->controller->get_ga4();
		$is_available  = $importer->is_available();
		$saved         = $importer->get_saved_params();
		$has_key       = $importer->has_saved_key();
		$account_email = $importer->service_account_email();

		// Read from a short-lived transient, not the URL, so a crafted link
		// cannot put words in this notice.
		$vireo_import_error = Import_Run_State::take_flash();

		$own_since = Import_History::own_data_start();

		include VIREO_DIR . 'templates/admin/import-ga4.php';
	}

	public function render_matomo_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}

		$importer = $this->controller->get_matomo();
		$saved    = $importer->get_saved_params();
		$has_token = $importer->has_saved_token();

		// A Matomo for WordPress install keeps its history in this database,
		// where its own importer reads it.
		$local_url = $this->controller->get( 'matomo-wp' )->is_available() ? $this->controller->page_url_for( 'matomo-wp' ) : '';

		// Read from a short-lived transient, not the URL, so a crafted link
		// cannot put words in this notice.
		$vireo_import_error = Import_Run_State::take_flash();

		$own_since = Import_History::own_data_start();

		include VIREO_DIR . 'templates/admin/import-matomo.php';
	}

	public function render_clicky_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}

		$importer = $this->controller->get_clicky();
		$saved    = $importer->get_saved_params();
		$has_key  = $importer->has_saved_key();

		// The Clicky plugin's own site ID, so the form starts filled in. The
		// ID is not a secret; the key beside it is never read.
		$detected_id   = Clicky_Importer::detected_site_id();
		$plugin_active = $this->controller->source_active( 'clicky' );

		$vireo_import_error = Import_Run_State::take_flash();

		$own_since = Import_History::own_data_start();

		include VIREO_DIR . 'templates/admin/import-clicky.php';
	}

	public function render_cloudflare_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}

		$importer  = $this->controller->get_cloudflare();
		$saved     = $importer->get_saved_params();
		$has_token = $importer->has_saved_token();

		$vireo_import_error = Import_Run_State::take_flash();

		$own_since = Import_History::own_data_start();

		include VIREO_DIR . 'templates/admin/import-cloudflare.php';
	}

	public function render_plausible_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}

		$importer = $this->controller->get_plausible();
		$run      = $this->controller->running_run();

		// A stage left behind by a closed tab, a cancel or a failure is
		// dropped once it has sat idle for an hour, so the export doesn't stay
		// in the database. Not sooner: this is a plain GET, and dropping a
		// stage here on sight let any link to this screen cancel a running
		// import. The next upload replaces it in any case.
		$importer->abort_stale();

		$staged = null;
		if ( '' !== $run ) {
			$importer->set_run( $run );
			$staged = $importer->get_saved_params();
		}
		$can_read_zip    = $importer->can_read_zip();
		$max_upload_size = (int) wp_max_upload_size();
		$own_since       = Import_History::own_data_start();
		$last_run        = Import_History::latest( 'plausible' );
		$source_name     = $importer->name();
		$plugin_active   = $this->controller->source_active( 'plausible' );

		// Read from a short-lived transient, not the URL, so a crafted link
		// cannot put words in this notice.
		$vireo_import_error = Import_Run_State::take_flash();

		include VIREO_DIR . 'templates/admin/import-plausible.php';
	}

	public function render_fathom_page(): void {
		$this->render_api_page( 'fathom' );
	}

	public function render_simple_analytics_page(): void {
		$this->render_api_page( 'simple-analytics' );
	}

	/** One screen for every Api_Importer; the template named for the slug holds its own help text. */
	private function render_api_page( string $slug ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}

		$importer    = $this->controller->get( $slug );
		$saved       = $importer->get_saved_params();
		$has_key     = $importer->has_saved_key();
		$source_slug = $slug;
		$source_name = $importer->name();

		// Read from a short-lived transient, not the URL, so a crafted link
		// cannot put words in this notice.
		$vireo_import_error = Import_Run_State::take_flash();

		$own_since = Import_History::own_data_start();

		include VIREO_DIR . 'templates/admin/import-' . $slug . '.php';
	}

	public function render_backup_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}

		$importer = $this->controller->get_backup();
		$run      = $this->controller->running_run();

		// Same rule as Plausible: a stage left behind is dropped after an hour,
		// not on sight, since this is a GET.
		$importer->abort_stale();

		$staged = null;
		if ( '' !== $run ) {
			$importer->set_run( $run );
			$staged = $importer->get_saved_params();
		}
		$max_upload_size    = (int) wp_max_upload_size();
		$history            = Import_History::all( 'backup' );
		$vireo_import_error = Import_Run_State::take_flash();

		include VIREO_DIR . 'templates/admin/import-backup.php';
	}
}
