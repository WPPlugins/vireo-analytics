<?php
/**
 * Plugin Name: Vireo Analytics
 * Description: Privacy-first WordPress analytics. Clean dashboard, no cookies, no consent banners, no third-party tracking.
 * Version: 0.4.1
 * Requires at least: 6.9
 * Requires PHP: 7.4
 * Author: RebelCode
 * Author URI: https://rebelcode.com
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: vireo-analytics
 * Domain Path: /languages
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

define( 'VIREO_VERSION', '0.4.1' );
define( 'VIREO_FILE', __FILE__ );
define( 'VIREO_DIR', plugin_dir_path( __FILE__ ) );
define( 'VIREO_URL', plugin_dir_url( __FILE__ ) );
define( 'VIREO_PRO', file_exists( __DIR__ . '/pro/loader.php' ) );

/**
 * Cross-plugin path helpers. When Pro ships as a separate plugin it still
 * needs shared paths from Free — the aggregator's buffer files live in
 * `wp-content/uploads/vireo-analytics/` so they survive plugin updates. Pro
 * resolves through these helpers rather than reaching into Free's internals.
 */
if ( ! function_exists( 'vireo_plugin_dir' ) ) {
	function vireo_plugin_dir(): string {
		return VIREO_DIR;
	}
}
if ( ! function_exists( 'vireo_plugin_url' ) ) {
	function vireo_plugin_url(): string {
		return VIREO_URL;
	}
}
if ( ! function_exists( 'vireo_uploads_basedir' ) ) {
	/**
	 * Resolve the WordPress uploads basedir. Returns empty string when the
	 * uploads directory is unavailable (wp_upload_dir() errored) — callers
	 * must treat an empty result as "no uploads dir, skip this work".
	 */
	function vireo_uploads_basedir(): string {
		$uploads = wp_upload_dir( null, false );
		if ( ! is_array( $uploads ) || ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return '';
		}
		return rtrim( (string) $uploads['basedir'], '/\\' );
	}
}

if ( ! function_exists( 'vireo_data_dir' ) ) {
	/**
	 * Runtime data dir for the aggregator's buffer files. Lives under uploads
	 * so plugin updates don't wipe it. Returns empty string when the uploads
	 * dir isn't usable.
	 */
	function vireo_data_dir(): string {
		$base = vireo_uploads_basedir();
		return '' === $base ? '' : $base . '/vireo-analytics';
	}
}

if ( ! function_exists( 'vireo_visitor_opted_out' ) ) {
	/**
	 * Has this visitor asked not to be tracked?
	 *
	 * Do Not Track (`DNT: 1`) and Global Privacy Control (`Sec-GPC: 1`) are both
	 * sent as request headers, so one check covers the page request and the
	 * beacon. Honoured by default: a site owner who needs the pageviews more
	 * than the signal can return false from `vireo_honor_opt_out`.
	 *
	 * @param array<string, mixed> $server $_SERVER, or an equivalent map.
	 */
	function vireo_visitor_opted_out( array $server ): bool {
		if ( ! apply_filters( 'vireo_honor_opt_out', true ) ) {
			return false;
		}

		$dnt = isset( $server['HTTP_DNT'] ) ? trim( (string) $server['HTTP_DNT'] ) : '';
		$gpc = isset( $server['HTTP_SEC_GPC'] ) ? trim( (string) $server['HTTP_SEC_GPC'] ) : '';

		return '1' === $dnt || '1' === $gpc;
	}
}

/**
 * Read Vireo Analytics settings with sensible defaults.
 *
 * @return array<string, mixed>
 */
function vireo_get_settings(): array {
	$defaults = [
		// General.
		'track_logged_in_admins'   => false,
		'retention_days'           => 730,

		// Exclusions.
		'excluded_ips'             => '',
		'excluded_paths'           => "/wp-admin/*\n/wp-login.php",
		// Kept for backwards-compat with the Phase 1 tracker; new code reads
		// `track_logged_in_admins` (inverted) instead.
		'exclude_logged_in_admins' => true,

		// Weekly email digest.
		'email_enabled'            => false,
		'email_recipients'         => '',
		'email_day'                => 1,  // 1 = Mon, 7 = Sun.
		'email_hour'               => 9,  // 0-23, site TZ.

		// Auto-event tracking. Off by default — site owners opt in from
		// Settings → Auto-events. Pro's Outbound_Tracker has a richer version
		// of `auto_event_outbound`; the Free handler self-disables when Pro
		// is active to avoid double-fires.
		'auto_event_downloads'     => false,
		'auto_event_forms'         => false,
		'auto_event_mailto'        => false,
		'auto_event_tel'           => false,
		'auto_event_outbound'      => false,
	];

	$settings = get_option( 'vireo_settings', [] );
	$settings = wp_parse_args( is_array( $settings ) ? $settings : [], $defaults );

	// Keep the two admin-tracking keys coherent. `track_logged_in_admins` is
	// the UI-facing flag; legacy `exclude_logged_in_admins` is its inverse.
	$settings['exclude_logged_in_admins'] = empty( $settings['track_logged_in_admins'] );

	return $settings;
}

// Shared filter / TZ helpers used by the tracker endpoint too; load early.
require_once __DIR__ . '/includes/va-filters.php';
require_once __DIR__ . '/includes/va-tz.php';
// Goal matcher — depends on Collector (loaded below in vireo_init). The functions
// are defined behind function_exists guards so loading order doesn't matter.
require_once __DIR__ . '/includes/va-goals-match.php';

/**
 * Custom `vireo_every_minute` cron schedule. Registered unconditionally at
 * file-load time so it's available during activation (before our Aggregator
 * class is instantiated on plugins_loaded).
 */
add_filter(
	'cron_schedules',
	static function ( array $schedules ): array {
		if ( ! isset( $schedules['vireo_every_minute'] ) ) {
			$schedules['vireo_every_minute'] = [
				'interval' => 60,
				'display'  => __( 'Every minute (Vireo Analytics)', 'vireo-analytics' ),
			];
		}
		return $schedules;
	}
);

/**
 * Bootstrap the plugin once WP has loaded. Guards against mid-deploy states
 * where an include file is briefly missing — we log once and bail rather than
 * fataling the whole admin.
 */
function vireo_init(): void {
	$includes = [
		'class-installer',
		'class-bot-filter',
		'class-css-hash',
		'class-ua-parser',
		'class-geo-lookup',
		'class-endpoint-installer',
		'class-collector',
		'class-upserter',
		'class-aggregator',
		'class-salt-manager',
		'class-settings',
		'class-admin-bar',
		'class-post-columns',
		'class-csv-export',
		'class-email-reports',
		'class-dashboard',
		'class-dashboard-sections',
		'class-drivers',
		'class-insights',
		'class-dashboard-widget',
		'class-import-controller',
		'class-404-tracker',
		'class-script-loader',
		'class-events',
		'class-filters',
		'class-post-detail',
		'class-referrer-detail',
		'class-retention',
		'class-event-detail',
		'class-rest-api',
		'class-abilities',
	];

	static $missing_logged = [];
	foreach ( $includes as $slug ) {
		$path = VIREO_DIR . 'includes/' . $slug . '.php';
		if ( ! file_exists( $path ) ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG && ! isset( $missing_logged[ $slug ] ) ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( "[vireo-analytics] Missing include: {$slug}.php — skipping init (likely mid-deploy)." );
				$missing_logged[ $slug ] = true;
			}
			return;
		}
	}

	foreach ( $includes as $slug ) {
		require_once VIREO_DIR . 'includes/' . $slug . '.php';
	}

	$required_classes = [
		'VireoAnalytics\\Installer',
		'VireoAnalytics\\Bot_Filter',
		'VireoAnalytics\\CSS_Hash',
		'VireoAnalytics\\UA_Parser',
		'VireoAnalytics\\Geo_Lookup',
		'VireoAnalytics\\Endpoint_Installer',
		'VireoAnalytics\\Collector',
		'VireoAnalytics\\Upserter',
		'VireoAnalytics\\Aggregator',
		'VireoAnalytics\\Salt_Manager',
		'VireoAnalytics\\Settings',
		'VireoAnalytics\\Admin_Bar',
		'VireoAnalytics\\Post_Columns',
		'VireoAnalytics\\CSV_Export',
		'VireoAnalytics\\Email_Reports',
		'VireoAnalytics\\Dashboard',
		'VireoAnalytics\\Dashboard_Sections',
		'VireoAnalytics\\Drivers',
		'VireoAnalytics\\Insights',
		'VireoAnalytics\\Dashboard_Widget',
		'VireoAnalytics\\Import_Controller',
		'VireoAnalytics\\NotFound_Tracker',
		'VireoAnalytics\\Script_Loader',
		'VireoAnalytics\\Events',
		'VireoAnalytics\\Filters',
		'VireoAnalytics\\Post_Detail',
		'VireoAnalytics\\Referrer_Detail',
		'VireoAnalytics\\Retention',
		'VireoAnalytics\\Event_Detail',
		'VireoAnalytics\\REST_API',
		'VireoAnalytics\\Abilities',
	];
	static $class_logged = [];
	foreach ( $required_classes as $cls ) {
		if ( ! class_exists( $cls ) ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG && ! isset( $class_logged[ $cls ] ) ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( "[vireo-analytics] Missing class: {$cls} — skipping init." );
				$class_logged[ $cls ] = true;
			}
			return;
		}
	}

	// Upgrade path — pick up new tables added after initial activation without
	// forcing a deactivate/reactivate. Admin-only so we don't take the extra
	// hit on every frontend request; the check is a single get_option() when
	// versions already match.
	if ( is_admin() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
		VireoAnalytics\Installer::maybe_upgrade();
	}

	// Aggregator registers the cron hook + custom schedule; must instantiate
	// on every request so WP finds the handler when the cron event fires.
	VireoAnalytics\Aggregator::instance();

	// Salt_Manager registers the daily rotation cron handler. Same reasoning —
	// the hook callback must be bound on every request.
	VireoAnalytics\Salt_Manager::instance();

	// Admin-side wiring. All of these are admin-only and no-op on the front
	// end; instantiating unconditionally keeps the wiring simple.
	VireoAnalytics\Settings::instance();
	VireoAnalytics\Admin_Bar::instance();
	VireoAnalytics\Post_Columns::instance();
	VireoAnalytics\CSV_Export::instance();
	VireoAnalytics\Email_Reports::instance();
	VireoAnalytics\Dashboard::instance();
	VireoAnalytics\Dashboard_Widget::instance();
	VireoAnalytics\Import_Controller::instance();
	VireoAnalytics\NotFound_Tracker::boot();
	VireoAnalytics\Script_Loader::instance();
	VireoAnalytics\Post_Detail::instance();
	VireoAnalytics\Referrer_Detail::instance();
	VireoAnalytics\Retention::instance();
	VireoAnalytics\Event_Detail::instance();
	VireoAnalytics\REST_API::instance();

	// Abilities API integration. The class only binds its registration hooks;
	// they no-op when the Abilities API (WP 6.9+ / feature plugin) is absent.
	VireoAnalytics\Abilities::instance();

	// Boot Pro features if the Pro build is installed. The loader handles
	// its own license check + graceful no-op when files are missing, so
	// the Free build (no pro/ directory) proceeds untouched.
	if ( VIREO_PRO ) {
		require_once VIREO_DIR . 'pro/loader.php';
	}
}
add_action( 'plugins_loaded', 'vireo_init' );

/**
 * Tracker endpoint. Routed through admin-ajax so the plugin lives entirely
 * inside its own folder — no shim files at ABSPATH. The handler is defined
 * in vireo-analytics-collect.php and kept loaded only on this action.
 *
 * INTENTIONALLY PUBLIC — NO NONCE, NO CAP CHECK.
 *
 * This is the front-end analytics beacon. It is meant to be called by any
 * site visitor (anonymous included) from any cached page, which is why
 * `wp_ajax_nopriv_*` is registered and no nonce is verified:
 *   1. CSRF nonces would have to be embedded in every cached HTML response
 *      and rotated on schedule — incompatible with full-page CDN caching.
 *   2. The endpoint writes only to the visitor-buffer table; it does not
 *      mutate options, user data, or anything privileged.
 *   3. Other defenses still apply: server-side bot-UA filter (Bot_Filter),
 *      exclusion rules (IP/path/CIDR), and a 4 KB request-body cap in
 *      vireo-analytics-collect.php to bound any abuse.
 */
function vireo_collect_ajax(): void {
	require_once VIREO_DIR . 'vireo-analytics-collect.php';
	vireo_collect_request();
}
add_action( 'wp_ajax_vireo_collect', 'vireo_collect_ajax' );
add_action( 'wp_ajax_nopriv_vireo_collect', 'vireo_collect_ajax' );

// The top-level menu is registered by VireoAnalytics\Dashboard::register_menu().
// Settings attaches as a submenu by VireoAnalytics\Settings::register_submenu().

/**
 * Activation — create tables, schedule cron, prepare the data directory.
 */
function vireo_activate(): void {
	require_once VIREO_DIR . 'includes/class-bot-filter.php';
	require_once VIREO_DIR . 'includes/class-css-hash.php';
	require_once VIREO_DIR . 'includes/class-endpoint-installer.php';
	require_once VIREO_DIR . 'includes/class-salt-manager.php';
	require_once VIREO_DIR . 'includes/class-installer.php';
	VireoAnalytics\Installer::activate();
}
register_activation_hook( VIREO_FILE, 'vireo_activate' );

/**
 * Deactivation — unschedule cron, clean up legacy artifacts.
 */
function vireo_deactivate(): void {
	require_once VIREO_DIR . 'includes/class-endpoint-installer.php';
	require_once VIREO_DIR . 'includes/class-salt-manager.php';
	require_once VIREO_DIR . 'includes/class-installer.php';
	VireoAnalytics\Installer::deactivate();
}
register_deactivation_hook( VIREO_FILE, 'vireo_deactivate' );
