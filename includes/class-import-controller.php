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
use VireoAnalytics\Importers\Post_Views_Counter_Importer;
use VireoAnalytics\Importers\GA4_Importer;
use VireoAnalytics\Importers\Plausible_Importer;
use VireoAnalytics\Importers\Matomo_Importer;
use VireoAnalytics\Importers\Matomo_WP_Importer;
use VireoAnalytics\Importers\Clicky_Importer;
use VireoAnalytics\Importers\Cloudflare_Importer;
use VireoAnalytics\Importers\Backup_Importer;
use VireoAnalytics\Importers\Fathom_Importer;
use VireoAnalytics\Importers\Simple_Analytics_Importer;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-import-ajax.php';
require_once __DIR__ . '/class-import-form-handlers.php';
require_once __DIR__ . '/class-import-pages.php';
require_once __DIR__ . '/class-import-run-state.php';

final class Import_Controller {

	public const PAGE_KOKO            = 'vireo-analytics-import-koko';
	public const PAGE_JETPACK         = 'vireo-analytics-import-jetpack';
	public const PAGE_GA4             = 'vireo-analytics-import-ga4';
	public const PAGE_PLAUSIBLE       = 'vireo-analytics-import-plausible';
	public const PAGE_MATOMO          = 'vireo-analytics-import-matomo';
	public const PAGE_CLICKY          = 'vireo-analytics-import-clicky';
	public const PAGE_CLOUDFLARE      = 'vireo-analytics-import-cloudflare';
	public const PAGE_BACKUP          = 'vireo-analytics-import-backup';

	/**
	 * Importers that pull from a hosted service with an API key (Api_Importer).
	 * They share one form template, start handler and key-removal handler.
	 * Keyed by importer slug; the value is the screen's page slug.
	 */
	public const API_PAGES = [
		'fathom'           => 'vireo-analytics-import-fathom',
		'simple-analytics' => 'vireo-analytics-import-simple-analytics',
	];

	/**
	 * Importers whose data lives off the site (an API, an uploaded export), so
	 * is_available() says whether they can run, not whether there is anything
	 * to import. They are always offered and never trigger the first-run banner.
	 */
	public const EXTERNAL_SOURCES = [ 'ga4', 'plausible', 'cloudflare', 'clicky', 'fathom', 'simple-analytics', 'matomo', 'backup' ];

	/**
	 * Importers that need no source-specific screen. They all satisfy the
	 * Importer_Base contract and nothing more, so one page template drives
	 * every one of them: name it, say whether data was found, run the same
	 * chunk loop. Keyed by page slug so the router can resolve back.
	 */
	public const GENERIC_PAGES = [
		'vireo-analytics-import-statify'               => 'statify',
		'vireo-analytics-import-wp-statistics'         => 'wp-statistics',
		'vireo-analytics-import-burst'                 => 'burst',
		'vireo-analytics-import-independent-analytics' => 'independent-analytics',
		'vireo-analytics-import-slimstat'              => 'slimstat',
		'vireo-analytics-import-matomo-wp'             => 'matomo-wp',
		'vireo-analytics-import-post-views-counter'    => 'post-views-counter',
	];
	public const ONBOARDING_USER_META = 'vireo_onboarding_dismissed';

	/** admin-post action, and the nonce action's prefix, for undoing one run. */
	public const UNDO_ACTION = 'vireo_undo_import';

	/**
	 * Plugin folders (wp.org slugs) that mean a source is in use on this site.
	 * Google Analytics has no plugin of its own, so the common ways of adding it
	 * stand in for it.
	 */
	private const SOURCE_PLUGINS = [
		'ga4'                   => [ 'google-site-kit', 'google-analytics-for-wordpress', 'google-analytics-dashboard-for-wp', 'ga-google-analytics', 'wp-analytify' ],
		'koko'                  => [ 'koko-analytics' ],
		'jetpack'               => [ 'jetpack', 'jetpack-stats' ],
		'statify'               => [ 'statify' ],
		'wp-statistics'         => [ 'wp-statistics' ],
		'burst'                 => [ 'burst-statistics' ],
		'independent-analytics' => [ 'independent-analytics' ],
		'slimstat'              => [ 'wp-slimstat' ],
		'post-views-counter'    => [ 'post-views-counter' ],
		'plausible'             => [ 'plausible-analytics' ],
		'matomo-wp'             => [ 'matomo' ],
		'clicky'                => [ 'clicky', 'clicky-analytics' ],
	];

	private static ?self $instance = null;

	/** @var array<string, Importer_Base> */
	private array $importers = [];

	private ?Import_Pages $pages = null;

	private ?Import_Form_Handlers $forms = null;

	private ?Import_Ajax $ajax = null;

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
		add_action( 'admin_post_vireo_start_ga4_import', [ $this, 'handle_start_ga4' ] );
		add_action( 'admin_post_vireo_forget_ga4_key', [ $this, 'handle_forget_ga4' ] );
		add_action( 'admin_post_vireo_start_plausible_import', [ $this, 'handle_start_plausible' ] );
		add_action( 'admin_post_vireo_start_matomo_import', [ $this, 'handle_start_matomo' ] );
		add_action( 'admin_post_vireo_forget_matomo_token', [ $this, 'handle_forget_matomo' ] );
		add_action( 'admin_post_vireo_start_clicky_import', [ $this, 'handle_start_clicky' ] );
		add_action( 'admin_post_vireo_forget_clicky_key', [ $this, 'handle_forget_clicky' ] );
		add_action( 'admin_post_vireo_start_cloudflare_import', [ $this, 'handle_start_cloudflare' ] );
		add_action( 'admin_post_vireo_forget_cloudflare_token', [ $this, 'handle_forget_cloudflare' ] );
		add_action( 'admin_post_vireo_start_backup_import', [ $this, 'handle_start_backup_import' ] );
		add_action( 'admin_post_vireo_start_fathom_import', [ $this, 'handle_start_fathom' ] );
		add_action( 'admin_post_vireo_start_simple_analytics_import', [ $this, 'handle_start_simple_analytics' ] );
		add_action( 'admin_post_vireo_forget_api_key', [ $this, 'handle_forget_api_key' ] );
		add_action( 'admin_post_' . self::UNDO_ACTION, [ $this, 'handle_undo' ] );
		add_action( 'wp_ajax_vireo_import_chunk', [ $this, 'ajax_import_chunk' ] );
		add_action( 'wp_ajax_vireo_import_undo_run', [ $this, 'ajax_undo_run' ] );
		add_action( 'wp_ajax_vireo_import_dismiss_onboarding', [ $this, 'ajax_dismiss_onboarding' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
	}

	private function register_importers(): void {
		$base = VIREO_DIR . 'importers/';
		require_once VIREO_DIR . 'includes/class-google-auth.php';
		require_once VIREO_DIR . 'includes/class-importer-base.php';
		require_once VIREO_DIR . 'includes/class-import-ledger.php';
		require_once $base . 'class-koko-importer.php';
		require_once $base . 'class-jetpack-importer.php';
		require_once $base . 'class-statify-importer.php';
		require_once $base . 'class-wp-statistics-importer.php';
		require_once $base . 'class-burst-importer.php';
		require_once $base . 'class-independent-analytics-importer.php';
		require_once $base . 'class-slimstat-importer.php';
		require_once $base . 'class-post-views-counter-importer.php';
		require_once $base . 'class-ga4-importer.php';
		require_once $base . 'class-plausible-importer.php';
		require_once $base . 'class-matomo-importer.php';
		require_once $base . 'class-matomo-wp-importer.php';
		require_once $base . 'class-clicky-importer.php';
		require_once $base . 'class-cloudflare-importer.php';
		require_once $base . 'class-backup-importer.php';
		require_once $base . 'class-api-importer.php';
		require_once $base . 'class-fathom-importer.php';
		require_once $base . 'class-simple-analytics-importer.php';

		$this->importers['koko']                   = new Koko_Importer();
		$this->importers['jetpack']                = new Jetpack_Importer();
		$this->importers['statify']                = new Statify_Importer();
		$this->importers['wp-statistics']          = new WP_Statistics_Importer();
		$this->importers['burst']                  = new Burst_Importer();
		$this->importers['independent-analytics']  = new Independent_Analytics_Importer();
		$this->importers['slimstat']               = new SlimStat_Importer();
		$this->importers['post-views-counter']     = new Post_Views_Counter_Importer();
		$this->importers['matomo-wp']              = new Matomo_WP_Importer();
		$this->importers['ga4']                    = new GA4_Importer();
		$this->importers['plausible']              = new Plausible_Importer();
		$this->importers['matomo']                 = new Matomo_Importer();
		$this->importers['fathom']                 = new Fathom_Importer();
		$this->importers['simple-analytics']       = new Simple_Analytics_Importer();
		$this->importers['cloudflare']             = new Cloudflare_Importer();
		$this->importers['clicky']                 = new Clicky_Importer();
		$this->importers['backup']                 = new Backup_Importer();
	}

	public function get( string $slug ): ?Importer_Base {
		return $this->importers[ $slug ] ?? null;
	}

	/**
	 * Every importer, keyed by slug, so the Settings screen can list what
	 * actually ships rather than a hand-maintained subset.
	 *
	 * @return array<string, Importer_Base>
	 */
	public function get_all(): array {
		return $this->importers;
	}

	/**
	 * Admin URL for an importer's screen, or '' when it has none.
	 */
	public function page_url_for( string $slug ): string {
		$map = [
			'koko'      => self::PAGE_KOKO,
			'jetpack'   => self::PAGE_JETPACK,
			'ga4'       => self::PAGE_GA4,
			'plausible' => self::PAGE_PLAUSIBLE,
			'matomo'    => self::PAGE_MATOMO,
			'clicky'    => self::PAGE_CLICKY,
			'cloudflare' => self::PAGE_CLOUDFLARE,
			'backup'    => self::PAGE_BACKUP,
		] + array_flip( self::GENERIC_PAGES ) + self::API_PAGES;

		$page = $map[ $slug ] ?? '';
		return '' === $page ? '' : add_query_arg( 'page', $page, admin_url( 'admin.php' ) );
	}

	/**
	 * Every source, with what this site says about it, ordered for the import
	 * screen: sources in use here and not yet imported first, then the ones
	 * already brought in, then the rest.
	 *
	 * @return array<int,array{slug:string,name:string,url:string,active:bool,has_data:bool,last:?array}>
	 */
	public function sources(): array {
		$rows = [];
		foreach ( $this->importers as $slug => $importer ) {
			$url = $this->page_url_for( $slug );
			// A backup is Vireo's own data coming back, not another plugin's
			// history; Settings offers it under Backup and restore instead.
			if ( '' === $url || 'backup' === $slug ) {
				continue;
			}
			$rows[] = [
				'slug'     => $slug,
				'name'     => $importer->name(),
				'url'      => $url,
				'active'   => $this->source_active( $slug ),
				// Jetpack and the hosted services keep their data off-site,
				// so there are no local tables to find.
				'has_data' => ! in_array( $slug, array_merge( self::EXTERNAL_SOURCES, [ 'jetpack' ] ), true ) && $importer->is_available(),
				'last'     => Import_History::latest( $slug ),
			];
		}

		$rank = static function ( array $row ): int {
			if ( null !== $row['last'] ) {
				return 1;
			}
			return ( $row['active'] || $row['has_data'] ) ? 0 : 2;
		};
		usort( $rows, static fn( array $a, array $b ): int => $rank( $a ) <=> $rank( $b ) );

		return $rows;
	}

	/** Is a plugin for this source active here (on this site or network wide)? */
	public function source_active( string $slug ): bool {
		static $active_dirs = null;
		if ( null === $active_dirs ) {
			$active_dirs = [];
			$active      = array_merge(
				(array) get_option( 'active_plugins', [] ),
				is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) : []
			);
			foreach ( $active as $plugin_file ) {
				$active_dirs[ dirname( (string) $plugin_file ) ] = true;
			}
		}

		foreach ( self::SOURCE_PLUGINS[ $slug ] ?? [] as $dir ) {
			if ( isset( $active_dirs[ $dir ] ) ) {
				return true;
			}
		}
		return false;
	}

	public function get_koko(): Koko_Importer {
		return $this->importers['koko'];
	}

	public function get_jetpack(): Jetpack_Importer {
		return $this->importers['jetpack'];
	}

	public function get_ga4(): GA4_Importer {
		return $this->importers['ga4'];
	}

	public function get_plausible(): Plausible_Importer {
		return $this->importers['plausible'];
	}

	public function get_matomo(): Matomo_Importer {
		return $this->importers['matomo'];
	}

	public function get_fathom(): Fathom_Importer {
		return $this->importers['fathom'];
	}

	public function get_simple_analytics(): Simple_Analytics_Importer {
		return $this->importers['simple-analytics'];
	}

	public function get_clicky(): Clicky_Importer {
		return $this->importers['clicky'];
	}

	public function get_cloudflare(): Cloudflare_Importer {
		return $this->importers['cloudflare'];
	}

	public function get_backup(): Backup_Importer {
		return $this->importers['backup'];
	}

	public function register_pages(): void {
		// Empty parent => not visible in the sidebar; still reachable by slug.
		$pages = [
			[ self::PAGE_KOKO, __( 'Import from Koko Analytics', 'vireo-analytics' ), 'render_koko_page' ],
			[ self::PAGE_JETPACK, __( 'Import from Jetpack Stats', 'vireo-analytics' ), 'render_jetpack_page' ],
			[ self::PAGE_GA4, __( 'Import from Google Analytics 4', 'vireo-analytics' ), 'render_ga4_page' ],
			[ self::PAGE_PLAUSIBLE, __( 'Import from Plausible Analytics', 'vireo-analytics' ), 'render_plausible_page' ],
			[ self::PAGE_MATOMO, __( 'Import from Matomo', 'vireo-analytics' ), 'render_matomo_page' ],
			[ self::PAGE_CLICKY, __( 'Import from Clicky', 'vireo-analytics' ), 'render_clicky_page' ],
			[ self::PAGE_CLOUDFLARE, __( 'Import from Cloudflare Web Analytics', 'vireo-analytics' ), 'render_cloudflare_page' ],
			[ self::PAGE_BACKUP, __( 'Restore a Vireo Analytics backup', 'vireo-analytics' ), 'render_backup_page' ],
		];

		foreach ( self::API_PAGES as $api_slug => $page ) {
			$pages[] = [
				$page,
				/* translators: %s: name of the analytics service being imported from. */
				sprintf( __( 'Import from %s', 'vireo-analytics' ), $this->importers[ $api_slug ]->name() ),
				'render_' . str_replace( '-', '_', $api_slug ) . '_page',
			];
		}

		foreach ( self::GENERIC_PAGES as $generic_slug => $importer_slug ) {
			$importer = $this->get( $importer_slug );
			if ( ! $importer ) {
				continue;
			}
			$pages[] = [
				$generic_slug,
				/* translators: %s: name of the analytics plugin being imported from. */
				sprintf( __( 'Import from %s', 'vireo-analytics' ), $importer->name() ),
				'render_generic_page',
			];
		}

		foreach ( $pages as list( $slug, $label, $callback ) ) {
			$hook = add_submenu_page( '', $label, $label, 'manage_options', $slug, [ $this, $callback ] );

			if ( ! is_string( $hook ) || '' === $hook ) {
				continue;
			}

			// A page with no parent never appears in the menu tree, so WordPress
			// cannot work out a title for it and leaves the global null. Core
			// then passes that null straight into strip_tags(), which PHP 8.1
			// deprecates, and the warning prints above the page on any site
			// showing errors. `load-` fires before the admin header is built,
			// which is the last point where setting this still helps.
			add_action(
				'load-' . $hook,
				static function () use ( $label, $slug ): void {
					$GLOBALS['title'] = $label;
					// Keep Vireo Analytics > Settings open and highlighted in the
					// menu, since that's where the import was started. Otherwise
					// the whole menu collapses and the page looks orphaned. The
					// hidden entry has to leave the menu tree too: core finds it
					// there after these filters run and resets the parent to ''.
					global $submenu;
					foreach ( (array) ( $submenu[''] ?? [] ) as $i => $item ) {
						if ( ( $item[2] ?? '' ) === $slug ) {
							unset( $submenu[''][ $i ] );
						}
					}
					add_filter( 'parent_file', static fn(): string => 'vireo-analytics' );
					add_filter( 'submenu_file', static fn(): string => Settings::PAGE_SLUG );
				}
			);
		}
	}

	public function enqueue_assets( $hook ): void {
		$hook = (string) $hook;
		// Only on our importer pages. WP's hook suffix for hidden submenus is
		// `admin_page_{slug}`.
		$import_hooks = [
			'admin_page_' . self::PAGE_KOKO,
			'admin_page_' . self::PAGE_JETPACK,
			'admin_page_' . self::PAGE_GA4,
			'admin_page_' . self::PAGE_PLAUSIBLE,
			'admin_page_' . self::PAGE_MATOMO,
			'admin_page_' . self::PAGE_CLICKY,
			'admin_page_' . self::PAGE_CLOUDFLARE,
			'admin_page_' . self::PAGE_BACKUP,
		];
		foreach ( array_keys( self::GENERIC_PAGES ) as $generic_slug ) {
			$import_hooks[] = 'admin_page_' . $generic_slug;
		}
		foreach ( self::API_PAGES as $api_page ) {
			$import_hooks[] = 'admin_page_' . $api_page;
		}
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
			[ CSS_Hash::controls_style() ],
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
					'starting'   => __( 'Starting…', 'vireo-analytics' ),
					'complete'   => __( 'Import complete.', 'vireo-analytics' ),
					'errorBox'   => __( 'Something went wrong:', 'vireo-analytics' ),
					'cancelled'  => __( 'Import cancelled.', 'vireo-analytics' ),
					'stop'       => __( 'Stop', 'vireo-analytics' ),
					'stopUndo'   => __( 'Stop and undo', 'vireo-analytics' ),
					'stopHelp'   => __( 'Stop keeps the days already imported. Stop and undo takes out everything this import added.', 'vireo-analytics' ),
					'undoing'    => __( 'Stopping and undoing…', 'vireo-analytics' ),
					'undone'     => __( 'Import stopped and undone. Everything it added is out of your reports.', 'vireo-analytics' ),
					'undoFailed' => __( 'The import stopped, but the undo did not finish. Your reports are as they were; use "Undo this import" in the history to try again.', 'vireo-analytics' ),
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
			'progressBarId'   => 'va-import-progress-bar',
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
						'run'       => Importer_Base::new_run(),
					]
				),
			];
		}

		if ( 'admin_page_' . self::PAGE_MATOMO === $hook ) {
			$run = $this->running_run();
			return [
				'matomo' => array_merge(
					$base,
					[
						'slug'         => 'matomo',
						'formId'       => 'va-import-matomo-form',
						'serverSubmit' => true,
						'autoStart'    => '' !== $run,
						'run'          => $run,
					]
				),
			];
		}

		if ( 'admin_page_' . self::PAGE_CLICKY === $hook ) {
			$run = $this->running_run();
			return [
				'clicky' => array_merge(
					$base,
					[
						'slug'         => 'clicky',
						'formId'       => 'va-import-clicky-form',
						'serverSubmit' => true,
						'autoStart'    => '' !== $run,
						'run'          => $run,
					]
				),
			];
		}

		foreach ( self::GENERIC_PAGES as $generic_slug => $importer_slug ) {
			if ( 'admin_page_' . $generic_slug === $hook ) {
				return [
					$importer_slug => array_merge(
						$base,
						[
							'slug'      => $importer_slug,
							'formId'    => 'va-import-generic-form',
							'footerId'  => 'va-import-footer',
							'autoStart' => false,
							'run'       => Importer_Base::new_run(),
						]
					),
				];
			}
		}

		foreach ( self::API_PAGES as $api_slug => $api_page ) {
			if ( 'admin_page_' . $api_page === $hook ) {
				$run = $this->running_run();
				return [
					$api_slug => array_merge(
						$base,
						[
							'slug'         => $api_slug,
							'formId'       => 'va-import-api-form',
							'serverSubmit' => true,
							'autoStart'    => '' !== $run,
							'run'          => $run,
						]
					),
				];
			}
		}

		if ( 'admin_page_' . self::PAGE_JETPACK === $hook ) {
			$run = $this->running_run();
			return [
				'jetpack' => array_merge(
					$base,
					[
						'slug'         => 'jetpack',
						'formId'       => 'va-import-jetpack-form',
						'serverSubmit' => true,
						'autoStart'    => '' !== $run,
						'run'          => $run,
					]
				),
			];
		}

		if ( 'admin_page_' . self::PAGE_PLAUSIBLE === $hook ) {
			$run = $this->running_run();
			return [
				'plausible' => array_merge(
					$base,
					[
						'slug'         => 'plausible',
						'formId'       => 'va-import-plausible-form',
						'serverSubmit' => true,
						'autoStart'    => '' !== $run,
						'run'          => $run,
					]
				),
			];
		}

		if ( 'admin_page_' . self::PAGE_CLOUDFLARE === $hook ) {
			$run = $this->running_run();
			return [
				'cloudflare' => array_merge(
					$base,
					[
						'slug'         => 'cloudflare',
						'formId'       => 'va-import-cloudflare-form',
						'serverSubmit' => true,
						'autoStart'    => '' !== $run,
						'run'          => $run,
					]
				),
			];
		}

		if ( 'admin_page_' . self::PAGE_BACKUP === $hook ) {
			$run = $this->running_run();
			return [
				'backup' => array_merge(
					$base,
					[
						'slug'         => 'backup',
						'formId'       => 'va-import-backup-form',
						'serverSubmit' => true,
						'autoStart'    => '' !== $run,
						'run'          => $run,
					]
				),
			];
		}

		if ( 'admin_page_' . self::PAGE_GA4 === $hook ) {
			$run = $this->running_run();
			return [
				'ga4' => array_merge(
					$base,
					[
						'slug'         => 'ga4',
						'formId'       => 'va-import-ga4-form',
						'serverSubmit' => true,
						'autoStart'    => '' !== $run,
						'run'          => $run,
					]
				),
			];
		}

		return null;
	}

	/**
	 * The run a start handler redirected here to begin, or '' when this page
	 * load isn't that redirect. The nonce is bound to the run, so a crafted
	 * link can't start a run, and an old URL can't restart a different one.
	 */
	public function running_run(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the nonce is verified below, against this run
		$run   = Importer_Base::valid_run( isset( $_GET['run'] ) ? sanitize_key( wp_unslash( (string) $_GET['run'] ) ) : '' );
		$nonce = isset( $_GET['_vrn'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['_vrn'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( '' === $run || '' === $nonce || false === wp_verify_nonce( $nonce, 'vireo_import_running_' . $run ) ) {
			return '';
		}
		return $run;
	}

	/** Kept on Import_Controller for its callers; Import_Run_State::record_unfinished() does the work. */
	private static function record_unfinished( string $slug, string $current ): void {
		Import_Run_State::record_unfinished( $slug, $current );
	}

	/** Kept on Import_Controller for its callers; Import_Run_State::take_flash() does the work. */
	private static function take_flash(): string {
		return Import_Run_State::take_flash();
	}

	// -------------------------------------------------------------------------
	// Page renderers
	// -------------------------------------------------------------------------

	public function render_koko_page(): void {
		$this->pages()->render_koko_page();
	}

	public function render_generic_page(): void {
		$this->pages()->render_generic_page();
	}

	public function render_jetpack_page(): void {
		$this->pages()->render_jetpack_page();
	}

	/** Kept on Import_Controller for its callers; Import_Pages::render_ga4_page() does the work. */
	public function render_ga4_page(): void {
		$this->pages()->render_ga4_page();
	}

	public function render_matomo_page(): void {
		$this->pages()->render_matomo_page();
	}

	public function render_clicky_page(): void {
		$this->pages()->render_clicky_page();
	}

	public function render_cloudflare_page(): void {
		$this->pages()->render_cloudflare_page();
	}

	public function render_plausible_page(): void {
		$this->pages()->render_plausible_page();
	}

	public function render_fathom_page(): void {
		$this->pages()->render_fathom_page();
	}

	public function render_simple_analytics_page(): void {
		$this->pages()->render_simple_analytics_page();
	}

	public function render_backup_page(): void {
		$this->pages()->render_backup_page();
	}

	public function handle_start_backup_import(): void {
		$this->forms()->handle_start_backup_import();
	}

	public function handle_forget_matomo(): void {
		$this->forms()->handle_forget_matomo();
	}

	public function handle_start_fathom(): void {
		$this->forms()->handle_start_fathom();
	}

	public function handle_start_simple_analytics(): void {
		$this->forms()->handle_start_simple_analytics();
	}

	public function handle_forget_api_key(): void {
		$this->forms()->handle_forget_api_key();
	}

	public function handle_forget_clicky(): void {
		$this->forms()->handle_forget_clicky();
	}

	/** Kept on Import_Controller for its callers; Import_Form_Handlers::handle_forget_ga4() does the work. */
	public function handle_forget_ga4(): void {
		$this->forms()->handle_forget_ga4();
	}

	public function handle_forget_cloudflare(): void {
		$this->forms()->handle_forget_cloudflare();
	}

	public function handle_undo(): void {
		$this->forms()->handle_undo();
	}

	// -------------------------------------------------------------------------
	// Form handler (Matomo start)
	// -------------------------------------------------------------------------

	public function handle_start_matomo(): void {
		$this->forms()->handle_start_matomo();
	}

	// -------------------------------------------------------------------------
	// Form handler (Clicky start)
	// -------------------------------------------------------------------------

	public function handle_start_clicky(): void {
		$this->forms()->handle_start_clicky();
	}

	/** Kept on Import_Controller for its callers; Import_Run_State::undo() does the work. */
	public static function undo( string $run ): void {
		Import_Run_State::undo( $run );
	}

	// -------------------------------------------------------------------------
	// Form handler (Google Analytics start)
	// -------------------------------------------------------------------------

	/** Kept on Import_Controller for its callers; Import_Form_Handlers::handle_start_ga4() does the work. */
	public function handle_start_ga4(): void {
		$this->forms()->handle_start_ga4();
	}

	// -------------------------------------------------------------------------
	// Form handler (Cloudflare Web Analytics start)
	// -------------------------------------------------------------------------

	public function handle_start_cloudflare(): void {
		$this->forms()->handle_start_cloudflare();
	}

	// -------------------------------------------------------------------------
	// Form handler (Plausible upload)
	// -------------------------------------------------------------------------

	public function handle_start_plausible(): void {
		$this->forms()->handle_start_plausible();
	}

	/** Kept on Import_Controller for its callers; Import_Run_State::full_range() does the work. */
	private static function full_range( string $slug, string $source_name, string $first, string $last ) {
		return Import_Run_State::full_range( $slug, $source_name, $first, $last );
	}

	// -------------------------------------------------------------------------
	// Form handler (Jetpack start)
	// -------------------------------------------------------------------------

	public function handle_start_jetpack(): void {
		$this->forms()->handle_start_jetpack();
	}

	// -------------------------------------------------------------------------
	// AJAX: chunk processor (shared by both importers)
	// -------------------------------------------------------------------------

	public function ajax_import_chunk(): void {
		$this->ajax()->ajax_import_chunk();
	}

	public function ajax_undo_run(): void {
		$this->ajax()->ajax_undo_run();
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

		// Any source with data here is worth offering, not just the two this
		// banner originally knew about. Short-circuits on the first hit, so a
		// site with nothing to import still pays only the cheap table checks.
		$cached = false;
		foreach ( $this->importers as $slug => $importer ) {
			if ( in_array( $slug, self::EXTERNAL_SOURCES, true ) ) {
				continue; // Nothing local to detect.
			}
			if ( $importer->is_available() ) {
				$cached = true;
				break;
			}
		}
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
		// Every source we actually found, so the banner can name them instead
		// of guessing. Koko keeps its day count because the copy uses it.
		$sources = [];
		foreach ( $this->importers as $slug => $importer ) {
			if ( in_array( $slug, self::EXTERNAL_SOURCES, true ) || ! $importer->is_available() ) {
				continue;
			}
			$url = $this->page_url_for( $slug );
			if ( '' === $url ) {
				continue;
			}
			$sources[] = [
				'slug' => $slug,
				'name' => $importer->name(),
				'url'  => $url,
			];
		}

		return [
			'koko'         => $koko_avail,
			'jetpack'      => $jetpack->is_available(),
			'koko_summary' => $koko_summary,
			'sources'      => $sources,
		];
	}

	private function vireo_has_data(): bool {
		global $wpdb;
		$table = Sites::table( 'site_stats' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregator output
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i LIMIT 1', $table ) );
		return $count > 0;
	}

	private function pages(): Import_Pages {
		if ( null === $this->pages ) {
			$this->pages = new Import_Pages( $this );
		}
		return $this->pages;
	}

	private function forms(): Import_Form_Handlers {
		if ( null === $this->forms ) {
			$this->forms = new Import_Form_Handlers( $this );
		}
		return $this->forms;
	}

	private function ajax(): Import_Ajax {
		if ( null === $this->ajax ) {
			$this->ajax = new Import_Ajax( $this );
		}
		return $this->ajax;
	}
}
