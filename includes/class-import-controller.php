<?php
/**
 * Import controller.
 *
 * Wires the Koko + Jetpack importers into the admin:
 *   - Registers two hidden submenu pages (linked to from the onboarding banner
 *     and the Settings footer).
 *   - Handles the "start Jetpack import" form post (saves params, redirects).
 *   - Exposes a single AJAX endpoint (`vireo_import_chunk`) that both importers
 *     share — the JS driver loops over this until `done: true`.
 *   - Handles the "dismiss onboarding" AJAX call.
 *   - Detects availability for the onboarding banner.
 *
 * Menu visibility: submenus are added under the Vireo Analytics top-level with
 * null parent slug so they don't show in the sidebar — they're linked to
 * explicitly from the onboarding banner and from Settings. Keeps the menu
 * uncluttered.
 */

namespace VireoAnalytics;

use VireoAnalytics\Importers\Importer_Base;
use VireoAnalytics\Importers\Jetpack_Importer;
use VireoAnalytics\Importers\Koko_Importer;
use VireoAnalytics\Importers\Statify_Importer;
use VireoAnalytics\Importers\WP_Statistics_Importer;
use VireoAnalytics\Importers\Burst_Importer;
use VireoAnalytics\Importers\Independent_Analytics_Importer;
use VireoAnalytics\Importers\SlimStat_Importer;

defined( 'ABSPATH' ) || exit;

final class Import_Controller {

	public const PAGE_KOKO            = 'vireo-analytics-import-koko';
	public const PAGE_JETPACK         = 'vireo-analytics-import-jetpack';
	public const ONBOARDING_USER_META = 'vireo_onboarding_dismissed';

	private static ?self $instance = null;

	/** @var array<string, Importer_Base> */
	private array $importers = [];

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->register_importers();

		add_action( 'admin_menu', [ $this, 'register_pages' ] );
		add_action( 'admin_post_vireo_start_jetpack_import', [ $this, 'handle_start_jetpack' ] );
		add_action( 'wp_ajax_vireo_import_chunk', [ $this, 'ajax_import_chunk' ] );
		add_action( 'wp_ajax_vireo_import_dismiss_onboarding', [ $this, 'ajax_dismiss_onboarding' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
	}

	private function register_importers(): void {
		$base = VIREO_DIR . 'importers/';
		require_once VIREO_DIR . 'includes/class-importer-base.php';
		require_once $base . 'class-koko-importer.php';
		require_once $base . 'class-jetpack-importer.php';
		require_once $base . 'class-statify-importer.php';
		require_once $base . 'class-wp-statistics-importer.php';
		require_once $base . 'class-burst-importer.php';
		require_once $base . 'class-independent-analytics-importer.php';
		require_once $base . 'class-slimstat-importer.php';

		$this->importers['koko']          = new Koko_Importer();
		$this->importers['jetpack']       = new Jetpack_Importer();
		$this->importers['statify']       = new Statify_Importer();
		$this->importers['wp-statistics'] = new WP_Statistics_Importer();
		$this->importers['burst']         = new Burst_Importer();
		$this->importers['independent-analytics'] = new Independent_Analytics_Importer();
		$this->importers['slimstat']              = new SlimStat_Importer();
	}

	public function get( string $slug ): ?Importer_Base {
		return $this->importers[ $slug ] ?? null;
	}

	public function get_koko(): Koko_Importer {
		return $this->importers['koko'];
	}

	public function get_jetpack(): Jetpack_Importer {
		return $this->importers['jetpack'];
	}

	public function register_pages(): void {
		// Null parent => not visible in the sidebar; still accessible by slug.
		add_submenu_page(
			'',
			__( 'Import from Koko Analytics', 'vireo-analytics' ),
			__( 'Import from Koko Analytics', 'vireo-analytics' ),
			'manage_options',
			self::PAGE_KOKO,
			[ $this, 'render_koko_page' ]
		);

		add_submenu_page(
			'',
			__( 'Import from Jetpack Stats', 'vireo-analytics' ),
			__( 'Import from Jetpack Stats', 'vireo-analytics' ),
			'manage_options',
			self::PAGE_JETPACK,
			[ $this, 'render_jetpack_page' ]
		);
	}

	public function enqueue_assets( string $hook ): void {
		// Only on our importer pages. WP's hook suffix for hidden submenus is
		// `admin_page_{slug}`.
		$import_hooks = [
			'admin_page_' . self::PAGE_KOKO,
			'admin_page_' . self::PAGE_JETPACK,
		];
		if ( ! in_array( $hook, $import_hooks, true ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$js_ver  = @filemtime( VIREO_DIR . 'assets/js/importer.js' ) ?: VIREO_VERSION;
		$css_ver = @filemtime( VIREO_DIR . 'assets/css/importer.css' ) ?: VIREO_VERSION;

		wp_enqueue_style(
			'va-importer',
			VIREO_URL . 'assets/css/importer.css',
			[],
			$css_ver
		);

		wp_enqueue_script(
			'va-importer',
			VIREO_URL . 'assets/js/importer.js',
			[],
			$js_ver,
			true
		);

		wp_localize_script(
			'va-importer',
			'vireoImport',
			[
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'vireo_import' ),
				'i18n'    => [
					'starting'  => __( 'Starting…', 'vireo-analytics' ),
					'complete'  => __( 'Import complete.', 'vireo-analytics' ),
					'errorBox'  => __( 'Something went wrong:', 'vireo-analytics' ),
					'cancelled' => __( 'Import cancelled.', 'vireo-analytics' ),
				],
			]
		);

		// Per-page importer config (previously emitted inline at the bottom of
		// each import-*.php template).
		$page_config = $this->config_for_hook( $hook );
		if ( null !== $page_config ) {
			wp_localize_script( 'va-importer', 'vireoImportConfig', $page_config );
		}
	}

	/**
	 * Build the per-page `vireoImportConfig` payload consumed by importer.js.
	 * Returns null for any hook that isn't an importer page.
	 *
	 * @return array<string, array<string, mixed>>|null
	 */
	private function config_for_hook( string $hook ): ?array {
		$base = [
			'startBtnId'      => 'va-import-start',
			'cancelBtnId'     => 'va-import-cancel',
			'progressId'      => 'va-import-progress',
			'progressFillId'  => 'va-import-progress-fill',
			'progressLabelId' => 'va-import-progress-label',
			'progressPctId'   => 'va-import-progress-pct',
			'resultId'        => 'va-import-result',
		];

		if ( 'admin_page_' . self::PAGE_KOKO === $hook ) {
			return [
				'koko' => array_merge(
					$base,
					[
						'slug'      => 'koko',
						'formId'    => 'va-import-koko-form',
						'footerId'  => 'va-import-footer',
						'autoStart' => false,
					]
				),
			];
		}

		if ( 'admin_page_' . self::PAGE_JETPACK === $hook ) {
			// The redirect from handle_start_jetpack() (itself nonce-checked)
			// stamps `_vrn`; honor the auto-start flag only when it verifies.
			$running_nonce = isset( $_GET['_vrn'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['_vrn'] ) ) : '';
			$running       = '' !== $running_nonce
				&& false !== wp_verify_nonce( $running_nonce, 'vireo_import_running' )
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified on the line above
				&& isset( $_GET['running'] ) && '1' === sanitize_key( (string) $_GET['running'] );
			return [
				'jetpack' => array_merge(
					$base,
					[
						'slug'         => 'jetpack',
						'formId'       => 'va-import-jetpack-form',
						'serverSubmit' => true,
						'autoStart'    => $running,
					]
				),
			];
		}

		return null;
	}

	// -------------------------------------------------------------------------
	// Page renderers
	// -------------------------------------------------------------------------

	public function render_koko_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}
		$importer       = $this->get_koko();
		$is_available   = $importer->is_available();
		$has_plus       = $is_available && $importer->has_plus_data();
		$summary        = $is_available ? $importer->get_summary() : null;
		$plugin_active  = defined( 'KOKO_ANALYTICS_VERSION' ) || class_exists( '\\KokoAnalytics\\Collector' );

		include VIREO_DIR . 'templates/admin/import-koko.php';
	}

	public function render_jetpack_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}
		$importer     = $this->get_jetpack();
		$is_available = $importer->is_available();
		$home_host    = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );

		// If a previous run saved params (e.g. user reloaded the page mid-run),
		// expose them back to the form so they can resume / reconfigure.
		$saved = $importer->get_saved_params();

		$default_end   = gmdate( 'Y-m-d' );
		$default_start = gmdate( 'Y-m-d', strtotime( '-365 days' ) );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only flash message after admin-post redirect; capability checked above
		$vireo_import_error = isset( $_GET['vireo_import_error'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			? sanitize_text_field( wp_unslash( (string) $_GET['vireo_import_error'] ) )
			: '';

		include VIREO_DIR . 'templates/admin/import-jetpack.php';
	}

	// -------------------------------------------------------------------------
	// Form handler (Jetpack start)
	// -------------------------------------------------------------------------

	public function handle_start_jetpack(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}
		check_admin_referer( 'vireo_start_jetpack_import' );

		$api_key    = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['api_key'] ) ) : '';
		$blog_uri   = isset( $_POST['blog_uri'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['blog_uri'] ) ) : '';
		$date_start = isset( $_POST['date_start'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['date_start'] ) ) : '';
		$date_end   = isset( $_POST['date_end'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['date_end'] ) ) : '';
		$api_key    = trim( $api_key );
		$blog_uri   = trim( $blog_uri );
		$date_start = trim( $date_start );
		$date_end   = trim( $date_end );

		$redirect = add_query_arg(
			[ 'page' => self::PAGE_JETPACK ],
			admin_url( 'admin.php' )
		);

		if ( '' === $api_key || '' === $blog_uri || '' === $date_start || '' === $date_end ) {
			wp_safe_redirect(
				add_query_arg(
					'vireo_import_error',
					__( 'All fields are required.', 'vireo-analytics' ),
					$redirect
				)
			);
			exit;
		}

		// Normalize blog_uri — accept either a bare host or a URL.
		if ( false === strpos( $blog_uri, '://' ) ) {
			$blog_uri = 'http://' . $blog_uri;
		}
		$host = wp_parse_url( $blog_uri, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			wp_safe_redirect(
				add_query_arg(
					'vireo_import_error',
					__( 'Invalid Blog URI.', 'vireo-analytics' ),
					$redirect
				)
			);
			exit;
		}
		$blog_uri = $host;

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_start )
			|| ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_end ) ) {
			wp_safe_redirect(
				add_query_arg(
					'vireo_import_error',
					__( 'Dates must be in YYYY-MM-DD format.', 'vireo-analytics' ),
					$redirect
				)
			);
			exit;
		}

		if ( strcmp( $date_end, $date_start ) < 0 ) {
			[ $date_start, $date_end ] = [ $date_end, $date_start ];
		}

		// The form no longer echoes the saved key back into the page, so a blank
		// field means "reuse the one you're holding", not "clear it".
		if ( '' === $api_key ) {
			$api_key = $this->get_jetpack()->get_saved_params()['api_key'];
		}

		$this->get_jetpack()->save_params(
			[
				'api_key'    => $api_key,
				'blog_uri'   => $blog_uri,
				'date_start' => $date_start,
				'date_end'   => $date_end,
			]
		);

		// Send the user back to the page; the JS driver detects the running
		// flag and starts polling. Stamp a nonce so the redirect-back read is
		// verifiable (the redirect originates from this nonce-checked handler).
		wp_safe_redirect(
			add_query_arg(
				[
					'running' => '1',
					'_vrn'    => wp_create_nonce( 'vireo_import_running' ),
				],
				$redirect
			)
		);
		exit;
	}

	// -------------------------------------------------------------------------
	// AJAX: chunk processor (shared by both importers)
	// -------------------------------------------------------------------------

	public function ajax_import_chunk(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'forbidden' ], 403 );
		}
		check_ajax_referer( 'vireo_import', 'nonce' );

		$slug     = isset( $_POST['importer'] ) ? sanitize_key( (string) wp_unslash( $_POST['importer'] ) ) : '';
		$importer = $this->get( $slug );
		if ( ! $importer ) {
			wp_send_json_error( [ 'message' => 'unknown_importer' ], 400 );
		}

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

		// The offset comes from the browser and the importer's upserts are
		// additive, so replaying a chunk adds its numbers a second time. That's a
		// live risk: the client retries on a dropped response, and the response
		// can drop *after* the writes committed. Keep a server-side ledger of
		// offsets already imported for this run and refuse to apply one twice.
		$ledger_key = 'vireo_import_done_' . $slug;
		$done       = get_option( $ledger_key, [] );
		$done       = is_array( $done ) ? $done : [];

		// Offset 0 means a fresh run: forget what a previous run imported.
		if ( 0 === $offset ) {
			$done = [];
		}

		if ( isset( $done[ (string) $offset ] ) ) {
			// Already applied. Don't import again — just move the client along.
			wp_send_json_success(
				[
					'imported'    => 0,
					'next_offset' => $offset + 100,
					'total'       => (int) ( $done[ (string) $offset ]['total'] ?? 0 ),
					'done'        => (bool) ( $done[ (string) $offset ]['done'] ?? false ),
					'replayed'    => true,
				]
			);
		}

		try {
			$result = $importer->import_chunk( $params, $offset, 100 );
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( '[vireo-analytics] import error: ' . $e->getMessage() );
			}
			// A failed import used to leave the WordPress.com API key stashed
			// server-side with nothing to clean it up.
			if ( 'jetpack' === $slug ) {
				$this->get_jetpack()->clear_params();
			}
			wp_send_json_error( [ 'message' => $e->getMessage() ], 200 );
		}

		$done[ (string) $offset ] = [
			'total' => (int) ( $result['total'] ?? 0 ),
			'done'  => (bool) ( $result['done'] ?? false ),
		];
		update_option( $ledger_key, $done, false );

		if ( ! empty( $result['done'] ) ) {
			delete_option( $ledger_key );
		}

		wp_send_json_success( $result );
	}

	// -------------------------------------------------------------------------
	// AJAX: dismiss onboarding banner
	// -------------------------------------------------------------------------

	public function ajax_dismiss_onboarding(): void {
		if ( ! current_user_can( 'view_vireo_analytics' ) ) {
			wp_send_json_error( [ 'message' => 'forbidden' ], 403 );
		}
		check_ajax_referer( 'vireo_import', 'nonce' );

		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			update_user_meta( $user_id, self::ONBOARDING_USER_META, 1 );
		}
		wp_send_json_success();
	}

	// -------------------------------------------------------------------------
	// Onboarding detection (called from Dashboard)
	// -------------------------------------------------------------------------

	/**
	 * Should we show the onboarding banner on the Overview page?
	 * Memoized per-request so the dashboard's render + enqueue paths don't
	 * each hit the DB.
	 */
	public function should_show_onboarding(): bool {
		static $cached = null;
		if ( null !== $cached ) {
			return $cached;
		}

		$user_id = get_current_user_id();
		if ( $user_id > 0 && get_user_meta( $user_id, self::ONBOARDING_USER_META, true ) ) {
			$cached = false;
			return false;
		}

		// Only show when LA has no data yet — we don't want to nag people
		// who have been running LA for months and just happen to also have
		// Koko installed.
		if ( $this->vireo_has_data() ) {
			$cached = false;
			return false;
		}

		$cached = $this->get_koko()->is_available() || $this->get_jetpack()->is_available();
		return $cached;
	}

	/**
	 * @return array{koko:bool, jetpack:bool, koko_summary:?array}
	 */
	public function onboarding_context(): array {
		$koko         = $this->get_koko();
		$jetpack      = $this->get_jetpack();
		$koko_avail   = $koko->is_available();
		$koko_summary = $koko_avail ? $koko->get_summary() : null;
		return [
			'koko'         => $koko_avail,
			'jetpack'      => $jetpack->is_available(),
			'koko_summary' => $koko_summary,
		];
	}

	private function vireo_has_data(): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'va_site_stats';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregator output
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i LIMIT 1', $table ) );
		return $count > 0;
	}
}
