<?php
/**
 * Plugin Name: Vireo Analytics
 * Plugin URI: https://vireowp.com/
 * Description: Privacy-first WordPress analytics. Clean dashboard, no cookies, no consent banners, no third-party tracking.
 * Version: 0.32.1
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

define( 'VIREO_VERSION', '0.32.1' );

/**
 * Schema version, deliberately separate from the plugin version.
 *
 * The upgrade routine used to compare against VIREO_VERSION, which meant a
 * release that added a table only migrated if somebody also remembered to
 * bump the plugin version. Forget it once and every existing site runs new
 * code against an old schema: the writers insert into tables that are not
 * there, and because the rollups share one transaction that takes pageviews
 * down with them.
 *
 * Bump this whenever Installer::create_tables() changes. It has nothing to do
 * with what users see.
 */
define( 'VIREO_DB_VERSION', '18' );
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




// Loads each VireoAnalytics class on first use; see vireo_boot_groups().
require_once __DIR__ . '/includes/autoload.php';
// Shared filter / TZ helpers used by the tracker endpoint too; load early.
require_once __DIR__ . '/includes/va-filters.php';
require_once __DIR__ . '/includes/va-referrers.php';
require_once __DIR__ . '/includes/va-tz.php';
// Goal matcher — depends on Collector (loaded below in vireo_init). The functions
// are defined behind function_exists guards so loading order doesn't matter.
require_once __DIR__ . '/includes/va-goals-match.php';
// The offline endpoint's reader, which Collect_Config shares so Site Health
// judges the copy by the same rules the endpoint does.
require_once __DIR__ . '/includes/va-collect-offline.php';
// MCP server. Loaded here rather than in vireo_init() so Pro, which loads on
// plugins_loaded as well, finds the class whichever plugin WordPress ran first.
require_once __DIR__ . '/includes/class-mcp.php';

/**
 * Custom `vireo_every_minute` cron schedule. Registered unconditionally at
 * file-load time so it's available during activation (before our Aggregator
 * class is instantiated on plugins_loaded).
 *
 * The label is only translated once WordPress is ready to load a text
 * domain. WooCommerce's bundled Jetpack Connection calls wp_schedule_event()
 * during plugins_loaded, which runs this filter before after_setup_theme, and
 * a __() there makes WordPress log a "translation loading triggered too
 * early" notice on the first load after WooCommerce activates. The label only
 * ever shows in cron UIs, so the plain string loses nothing.
 */
add_filter(
	'cron_schedules',
	static function ( $schedules ): array {
		$schedules = (array) $schedules;
		if ( ! isset( $schedules['vireo_every_minute'] ) ) {
			$schedules['vireo_every_minute'] = [
				'interval' => 60,
				'display'  => did_action( 'after_setup_theme' )
					? __( 'Every minute (Vireo Analytics)', 'vireo-analytics' )
					: 'Every minute (Vireo Analytics)',
			];
		}
		return $schedules;
	}
);

/**
 * What each request context boots, in boot order. The one place to add a class.
 *
 * Each entry is `Class::method`, or a bare class name for a file whose hooks
 * register when it loads. Classes that register no hooks of their own aren't
 * listed: the autoloader (includes/autoload.php) loads them on first use.
 *
 * - always: every request. Cron handlers that have to be bound wherever
 *   WP-Cron runs, and what renders or records in any context: blocks,
 *   shortcodes, form plugins, post changes.
 * - front: any request outside wp-admin. Tracker, 404s, public dashboard.
 * - admin: wp-admin, admin-ajax and admin-post. Boots cron too.
 * - cron: WP-Cron and the jobs it runs. Also boots just before wp-cron.php
 *   runs its jobs, for ALTERNATE_WP_CRON, where it starts inside a front-end
 *   request.
 * - rest: on rest_api_init, whatever context fires it.
 * - abilities: when the Abilities API builds its registry.
 * - cli: WP-CLI, which boots every group.
 *
 * @return array<string,string[]>
 */
function vireo_boot_groups(): array {
	return [
		'always'    => [
			// Aggregator registers the every-minute schedule that ensure_cron()
			// validates against, so it comes first.
			'Aggregator::instance',
			'Installer::ensure_cron',
			// Rewrites the copy of the settings endpoint.php reads without a database
			// when an option changes, which can happen in any context, and after the
			// salt rotation and flush cron jobs.
			'Collect_Config::boot',
			'Translations::boot',
			'Consent::boot',
			'Auto_Annotations::boot',
			'Popular_Posts::boot',
			'Most_Viewed_Query::boot',
			'Post_Counter::boot',
			'Report_Shortcodes::boot',
			'Opt_Out::boot',
			'Form_Events::boot',
			'Salt_Manager::instance',
		],
		'front'     => [
			'Public_Dashboard::boot',
			'Admin_Bar::instance',
			'Redirects_404::boot',
			'NotFound_Tracker::boot',
			'Script_Loader::instance',
		],
		'admin'     => [
			'Visit_Check::boot',
			'Annotations::boot',
			'Search_Console::boot',
			'MaxMind_Updater::boot',
			'PageSpeed::boot',
			'AI_Scan::boot',
			'Network::boot',
			'Feedback::boot',
			'First_Week::boot',
			'Shortcode_Builder::boot',
			'Backup::boot',
			'Reset::boot',
			'Privacy::boot',
			'Year_Review::boot',
			'Bfcm_Notice::boot',
			'Settings::instance',
			'Admin_Bar::instance',
			'Post_Columns::instance',
			'Editor_Panel::instance',
			'CSV_Export::instance',
			'Dashboard::instance',
			'Saved_Views::instance',
			'Screen_Quiet::instance',
			'Dashboard_Widget::instance',
			'Import_Controller::instance',
			'Redirects_404::boot',
			// Its constructor opts the tracker out of delay-JS optimizers,
			// whose settings screens read those filters here.
			'Script_Loader::instance',
		],
		'cron'      => [
			'Geo_Lookup',
			'Health::boot',
			'Search_Console::boot',
			'MaxMind_Updater::boot',
			'Email_Reports::instance',
			'Retention::instance',
		],
		'rest'      => [
			// Site Health runs its async tests over REST.
			'Health::boot',
			'REST_API::instance',
			// The MCP server over the abilities, on Vireo's own prefixed copy of
			// the adapter. It initialises on rest_api_init at priority 15.
			'Mcp::boot',
		],
		'abilities' => [
			'Abilities::instance',
		],
		'cli'       => [
			'Maintenance_Commands::boot',
		],
	];
}

/**
 * Boot one group from vireo_boot_groups(), once per request.
 *
 * Guards against mid-deploy states where an include file is briefly missing:
 * we log once and skip the group rather than fataling the whole site.
 */
function vireo_boot_group( string $group ): bool {
	static $booted = [];
	static $logged = [];

	if ( isset( $booted[ $group ] ) ) {
		return $booted[ $group ];
	}
	$booted[ $group ] = false;

	$entries = vireo_boot_groups()[ $group ] ?? [];
	$calls   = [];
	foreach ( $entries as $entry ) {
		$parts = explode( '::', $entry, 2 );
		$class = 'VireoAnalytics\\' . $parts[0];
		$path  = vireo_class_file( $class );
		$why   = '';
		if ( ! file_exists( $path ) ) {
			$why = 'Missing include: ' . basename( $path ) . ' — skipping init (likely mid-deploy).';
		} elseif ( ! class_exists( $class ) ) {
			$why = "Missing class: {$class} — skipping init.";
		}
		if ( '' !== $why ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG && ! isset( $logged[ $why ] ) ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( '[vireo-analytics] ' . $why );
				$logged[ $why ] = true;
			}
			return false;
		}
		if ( isset( $parts[1] ) ) {
			$calls[] = [ $class, $parts[1] ];
		}
	}

	$booted[ $group ] = true;
	foreach ( $calls as $call ) {
		call_user_func( $call );
	}
	return true;
}

/**
 * Bootstrap the plugin once WP has loaded: the groups this request needs now,
 * and hooks that boot the rest if their context turns up later.
 */
function vireo_init(): void {
	// Defines the vireo_track_event() helper other plugins call.
	$events = VIREO_DIR . 'includes/class-events.php';
	if ( ! file_exists( $events ) ) {
		return;
	}
	require_once $events;

	if ( ! file_exists( vireo_class_file( 'VireoAnalytics\\Installer' ) ) || ! class_exists( 'VireoAnalytics\\Installer' ) ) {
		return;
	}

	$cli  = defined( 'WP_CLI' ) && WP_CLI;
	$cron = defined( 'DOING_CRON' ) && DOING_CRON;

	// Upgrade path — pick up new tables added after initial activation without
	// forcing a deactivate/reactivate. Admin-only so we don't take the extra
	// hit on every frontend request; the check is a single get_option() when
	// versions already match.
	//
	// The exception is a site that has never been installed at all, which on a
	// network happens to every sub-site the activation loop did not reach and
	// to every site created afterwards. Waiting for someone to open wp-admin
	// there would mean not recording until they did. The extra condition is a
	// read of the same autoloaded option, so it costs nothing on the millions
	// of requests where it is already set.
	//
	// Cron requests run it too. The aggregator folds visits on cron, and a
	// rollup whose table the upgrade has not created yet is dropped rather
	// than failing the flush. Waiting for an admin visit after an update that
	// landed overnight dropped every time-on-page report until someone opened
	// wp-admin, and started bounce counting a day later than it needed to.
	if ( is_admin() || $cli || $cron || '' === (string) get_option( 'vireo_db_version', '' ) ) {
		VireoAnalytics\Installer::maybe_upgrade();
	}

	if ( ! vireo_boot_group( 'always' ) ) {
		return;
	}

	if ( $cli ) {
		foreach ( array_keys( vireo_boot_groups() ) as $group ) {
			vireo_boot_group( $group );
		}
	} else {
		if ( ! is_admin() ) {
			vireo_boot_group( 'front' );
		}
		if ( is_admin() ) {
			vireo_boot_group( 'admin' );
		}
		if ( is_admin() || $cron ) {
			vireo_boot_group( 'cron' );
		}

		// wp-cron.php asks for the ready jobs right before it runs them. Under
		// ALTERNATE_WP_CRON it starts inside a front-end request, after this
		// has run, so DOING_CRON is only defined by then. The same filter runs
		// on ordinary page views too, to decide whether to spawn cron at all,
		// which is why it checks.
		add_filter(
			'pre_get_ready_cron_jobs',
			static function ( $jobs ) {
				if ( wp_doing_cron() ) {
					vireo_boot_group( 'cron' );
				}
				return $jobs;
			},
			0
		);
		// Priority 0, so callbacks the group adds at the default priority run in
		// this same pass of the hook.
		add_action(
			'rest_api_init',
			static function (): void {
				vireo_boot_group( 'rest' );
			},
			0
		);
		foreach ( [ 'wp_abilities_api_categories_init', 'wp_abilities_api_init' ] as $hook ) {
			add_action(
				$hook,
				static function (): void {
					vireo_boot_group( 'abilities' );
				},
				0
			);
		}
	}

	// Boot Pro features if the Pro build is installed. The loader handles
	// its own license check + graceful no-op when files are missing, so
	// the Free build (no pro/ directory) proceeds untouched.
	if ( VIREO_PRO ) {
		require_once VIREO_DIR . 'pro/loader.php';
	}
}
add_action( 'vireo_verify_endpoint', [ 'VireoAnalytics\\Endpoint_Installer', 'verify' ] );
add_action( 'plugins_loaded', 'vireo_init' );

/**
 * Load the bundled translations.
 *
 * `Text Domain` and `Domain Path` in the header are metadata. They do not make
 * WordPress read a catalogue out of this plugin's own languages/ folder: the
 * automatic path covers wp-content/languages/plugins/, which is where
 * translate.wordpress.org delivers, and nothing else. Without this call the
 * nine catalogues shipped in the zip were never loaded on any site.
 *
 * On `init` rather than earlier, because WordPress 6.7 warns about textdomains
 * loaded before it. load_plugin_textdomain() still prefers a wp-content copy
 * when one exists, so a translation delivered from wp.org wins over ours.
 */
add_action(
	'init',
	static function (): void {
		load_plugin_textdomain( 'vireo-analytics', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	}
);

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
function vireo_activate( $network_wide = false ): void {
	// WordPress passes null on PHP 7.4 single-site activation; strict_types would fatal on a bool parameter.
	$network_wide = (bool) $network_wide;
	require_once VIREO_DIR . 'includes/class-bot-filter.php';
	require_once VIREO_DIR . 'includes/class-css-hash.php';
	require_once VIREO_DIR . 'includes/class-endpoint-installer.php';
	require_once VIREO_DIR . 'includes/class-salt-manager.php';
	require_once VIREO_DIR . 'includes/class-sites.php';
	require_once VIREO_DIR . 'includes/class-installer.php';

	// Network activation fires this once for the whole network, not once per
	// site, so every other site would come up with no tables. Sites the loop
	// does not reach still install themselves on their first request; this
	// just means they are ready before it rather than during it.
	if ( $network_wide && is_multisite() ) {
		VireoAnalytics\Installer::activate_network();
		return;
	}

	VireoAnalytics\Installer::activate();
}
register_activation_hook( VIREO_FILE, 'vireo_activate' );

/**
 * A site created after the plugin was network-activated starts with nothing.
 */
function vireo_new_site( $site ): void {
	// Site creation can happen well outside wp-admin, where this function is
	// not loaded.
	if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	if ( ! is_plugin_active_for_network( plugin_basename( VIREO_FILE ) ) ) {
		return;
	}

	$blog_id = is_object( $site ) ? (int) $site->blog_id : (int) $site;

	switch_to_blog( $blog_id );
	require_once VIREO_DIR . 'includes/class-sites.php';
	require_once VIREO_DIR . 'includes/class-installer.php';
	VireoAnalytics\Installer::activate();
	restore_current_blog();
}
add_action( 'wp_initialize_site', 'vireo_new_site', 20 );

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
