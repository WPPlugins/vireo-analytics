<?php
/**
 * DB schema, activation, deactivation.
 *
 * Only covers Phase 1 tables. Pro tables (va_live_hits, va_daily_sessions,
 * va_404_stats, va_utm_stats, va_search_stats, va_outbound_stats) are
 * installed by the pro/ loader in Phase 4.
 */

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class Installer {

	public const CAPABILITY = 'view_vireo_analytics';

	public static function activate(): void {
		self::create_tables();
		self::schedule_cron();
		self::register_capability();

		Endpoint_Installer::install();

		// Sweep away the stylesheet copies the old cache-busting scheme left in
		// uploads. The dashboard now loads its CSS straight from the plugin.
		if ( class_exists( CSS_Hash::class ) ) {
			CSS_Hash::cleanup_legacy();
		}

		// Seed the visitor salt so the first beacon after install has something
		// to hash against.
		if ( class_exists( Salt_Manager::class ) ) {
			Salt_Manager::instance()->rotate();
		}

		update_option( 'vireo_db_version', VIREO_VERSION, false );
	}

	/**
	 * Upgrade path — called on every admin load via `admin_init` wiring. Picks up
	 * new tables added after the plugin was first activated, without forcing the
	 * user to deactivate/reactivate. Guarded by an option-versioned short-circuit
	 * so we don't re-run dbDelta on every pageload.
	 */
	public static function maybe_upgrade(): void {
		$current = (string) get_option( 'vireo_db_version', '' );
		if ( $current === VIREO_VERSION ) {
			return;
		}
		self::create_tables();
		// Run the endpoint installer too — picks up the uploads-dir migration
		// and removes the legacy ABSPATH shim from prior versions.
		if ( class_exists( Endpoint_Installer::class ) ) {
			Endpoint_Installer::install();
		}
		// Sweep the stylesheet copies the old uploads-served scheme left behind.
		if ( class_exists( CSS_Hash::class ) ) {
			CSS_Hash::cleanup_legacy();
		}
		update_option( 'vireo_db_version', VIREO_VERSION, false );
	}

	public static function deactivate(): void {
		self::unschedule_cron();
		Endpoint_Installer::uninstall();

		if ( class_exists( Salt_Manager::class ) ) {
			Salt_Manager::remove_mirror();
		}
	}

	/**
	 * Grant `view_vireo_analytics` to admins. Idempotent — safe on every
	 * activation. Intentionally does NOT remove on deactivate; admins often
	 * deactivate briefly and re-activate, and removing the cap churns the
	 * options row for no gain.
	 */
	private static function register_capability(): void {
		$role = get_role( 'administrator' );
		if ( $role && ! $role->has_cap( self::CAPABILITY ) ) {
			$role->add_cap( self::CAPABILITY );
		}
	}

	private static function create_tables(): void {
		global $wpdb;
		$charset_collate = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}va_site_stats (
				date date NOT NULL,
				pageviews int unsigned NOT NULL DEFAULT 0,
				visitors int unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (date)
			) {$charset_collate};"
		);

		// Working state, not history: which (date, scope, visitor) combinations
		// have already been counted. The aggregator flushes in batches, so an
		// in-memory set only dedupes within one flush — a visitor whose views
		// land in different flushes would be counted again. Retention keeps
		// only the last couple of days here; see Retention::purge_visitor_seen().
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}va_visitor_seen (
				date date NOT NULL,
				dedupe_key char(32) NOT NULL,
				PRIMARY KEY  (date,dedupe_key)
			) {$charset_collate};"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}va_paths (
				id int unsigned NOT NULL AUTO_INCREMENT,
				path varchar(500) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				UNIQUE KEY path (path(191))
			) {$charset_collate};"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}va_post_stats (
				date date NOT NULL,
				post_id bigint unsigned NOT NULL,
				path_id int unsigned NOT NULL,
				pageviews int unsigned NOT NULL DEFAULT 0,
				visitors int unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (date,post_id,path_id),
				KEY post_id (post_id)
			) {$charset_collate};"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}va_referrer_urls (
				id int unsigned NOT NULL AUTO_INCREMENT,
				url varchar(500) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				UNIQUE KEY url (url(191))
			) {$charset_collate};"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}va_referrer_stats (
				date date NOT NULL,
				url_id int unsigned NOT NULL,
				pageviews int unsigned NOT NULL DEFAULT 0,
				visitors int unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (date,url_id)
			) {$charset_collate};"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}va_geo_stats (
				date date NOT NULL,
				country_code char(2) NOT NULL DEFAULT '',
				pageviews int unsigned NOT NULL DEFAULT 0,
				visitors int unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (date,country_code)
			) {$charset_collate};"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}va_device_stats (
				date date NOT NULL,
				browser varchar(50) NOT NULL DEFAULT '',
				os varchar(50) NOT NULL DEFAULT '',
				device_type varchar(20) NOT NULL DEFAULT '',
				pageviews int unsigned NOT NULL DEFAULT 0,
				visitors int unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (date,browser,os,device_type)
			) {$charset_collate};"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}va_ip_cache (
				ip_hash char(32) NOT NULL,
				country_code char(2) NOT NULL DEFAULT '',
				expires int unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (ip_hash)
			) {$charset_collate};"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}va_404_stats (
				date date NOT NULL,
				path varchar(255) NOT NULL DEFAULT '',
				referrer varchar(255) NOT NULL DEFAULT '',
				hits int unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (date,path,referrer),
				KEY date_hits (date,hits)
			) {$charset_collate};"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}va_event_stats (
				date date NOT NULL,
				event_name varchar(100) NOT NULL DEFAULT '',
				event_value varchar(100) NOT NULL DEFAULT '',
				count int unsigned NOT NULL DEFAULT 0,
				unique_count int unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (date,event_name,event_value),
				KEY date_count (date,count)
			) {$charset_collate};"
		);

		// Hourly site rollup — written alongside daily rollup by the aggregator,
		// purged after a short window. Powers the "Hour" toggle on the main chart.
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}va_hour_stats (
				date date NOT NULL,
				hour tinyint unsigned NOT NULL DEFAULT 0,
				pageviews int unsigned NOT NULL DEFAULT 0,
				visitors int unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (date,hour)
			) {$charset_collate};"
		);

		// Per-post referrer rollup — separate from va_referrer_stats (which
		// stays site-wide) to avoid a 100x row-count blowup on busy sites. Only
		// written forward; historical data is not backfilled.
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}va_post_referrer_stats (
				date date NOT NULL,
				post_id bigint unsigned NOT NULL,
				url_id int unsigned NOT NULL,
				pageviews int unsigned NOT NULL DEFAULT 0,
				visitors int unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (date,post_id,url_id),
				KEY post_id (post_id)
			) {$charset_collate};"
		);
	}

	/**
	 * Schedule recurring jobs.
	 *
	 *   vireo_flush_buffer          every minute   buffer -> DB flush
	 *   vireo_purge_ip_cache        daily          trim geo IP cache
	 *   vireo_rotate_visitor_salt   daily          rotate salt for uniqueness hashing
	 *   vireo_weekly_email          hourly (gated) weekly email digest; Email_Reports
	 *                                            self-gates on configured day+hour
	 *
	 * Hook callbacks are registered by the classes that own them (Aggregator,
	 * Geo_Lookup, Salt_Manager, Email_Reports). This method only ensures the
	 * events are scheduled.
	 */
	private static function schedule_cron(): void {
		if ( ! wp_next_scheduled( 'vireo_flush_buffer' ) ) {
			wp_schedule_event( time(), 'vireo_every_minute', 'vireo_flush_buffer' );
		}
		if ( ! wp_next_scheduled( 'vireo_purge_ip_cache' ) ) {
			wp_schedule_event( time(), 'daily', 'vireo_purge_ip_cache' );
		}

		if ( class_exists( Salt_Manager::class ) ) {
			Salt_Manager::schedule_cron();
		}

		if ( ! wp_next_scheduled( 'vireo_weekly_email' ) ) {
			wp_schedule_event( time(), 'hourly', 'vireo_weekly_email' );
		}
		if ( ! wp_next_scheduled( 'vireo_purge_hour_stats' ) ) {
			wp_schedule_event( time(), 'daily', 'vireo_purge_hour_stats' );
		}
		// Retention purge — deletes rows older than retention_days from daily
		// rollup tables. The Retention class binds the hook callback on every
		// request; this just ensures the event is scheduled.
		if ( ! wp_next_scheduled( 'vireo_purge_old_data' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'vireo_purge_old_data' );
		}
	}

	private static function unschedule_cron(): void {
		wp_clear_scheduled_hook( 'vireo_flush_buffer' );
		wp_clear_scheduled_hook( 'vireo_purge_ip_cache' );
		wp_clear_scheduled_hook( 'vireo_weekly_email' );
		wp_clear_scheduled_hook( 'vireo_purge_hour_stats' );
		wp_clear_scheduled_hook( 'vireo_purge_old_data' );

		if ( class_exists( Salt_Manager::class ) ) {
			Salt_Manager::unschedule_cron();
		}
	}
}
