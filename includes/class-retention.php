<?php
/**
 * Daily data-retention purge job.
 *
 * Deletes rows older than `retention_days` from every daily-rollup table on a
 * daily cron schedule. Normalisation tables (va_paths, va_referrer_urls) are
 * left alone — orphaned rows there are harmless and their cleanup is much
 * more complex (would need to check every child table first).
 *
 * On activation Installer::activate() schedules `vireo_purge_old_data`; this
 * class is instantiated on every request so the hook callback is bound when
 * the cron event fires.
 */

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class Retention {

	public const CRON_HOOK = 'vireo_purge_old_data';

	/** Tables that get purged by retention_days. Date column always `date`. */
	private const DAILY_TABLES = [
		'va_site_stats',
		'va_post_stats',
		'va_referrer_stats',
		'va_post_referrer_stats',
		'va_geo_stats',
		'va_device_stats',
		'va_404_stats',
		'va_event_stats',
		'va_bot_stats',
		'va_session_stats',
		'va_entry_exit_stats',
	];

	/**
	 * Days of visitor-dedupe state to keep. Only today's rows are consulted;
	 * yesterday's are kept as slack for late buffer flushes and timezone edges.
	 */
	private const VISITOR_SEEN_DAYS = 2;

	private static ?self $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( self::CRON_HOOK, [ $this, 'run' ] );
	}

	/**
	 * Schedule the daily purge cron event. Called from Installer::activate()
	 * and from the upgrade path.
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Purge callback. Safe to run when no settings exist (uses defaults) and
	 * when some tables haven't been installed yet (we probe each one).
	 */
	public function run(): void {
		global $wpdb;
		$settings = vireo_get_settings();
		$days     = (int) ( $settings['retention_days'] ?? 730 );

		// Dedupe state is working memory, not analytics history, so it expires on
		// its own short clock. This runs before the "never purge" check below:
		// that setting is about keeping stats, and letting it pin visitor-seen
		// rows forever would grow the table without bound for no benefit.
		$this->purge_visitor_seen();
		$this->purge_session_state();

		// 0 / negative means "never purge" — users selecting the "Never purge"
		// preset save 0. Default/fallback is 730.
		if ( $days <= 0 ) {
			return;
		}

		$cutoff = gmdate( 'Y-m-d', time() - ( $days * DAY_IN_SECONDS ) );

		foreach ( self::DAILY_TABLES as $slug ) {
			$table = $wpdb->prefix . $slug;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- schema probe
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- destructive write; no caching applies
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE date < %s', $table, $cutoff ) );
		}

		update_option( 'vireo_retention_last_run', time(), false );
	}

	/**
	 * Drop visitor-dedupe rows the aggregator will never consult again.
	 */
	/**
	 * Drop session working state left behind by visits that never went quiet
	 * in a way the aggregator noticed, e.g. a site that stopped receiving
	 * traffic mid-visit. Anything older than two days cannot still be open.
	 */
	private function purge_session_state(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'va_session_state';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- schema probe
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- maintenance delete
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE last_ts < %d', $table, time() - ( 2 * DAY_IN_SECONDS ) ) );
	}

	private function purge_visitor_seen(): void {
		global $wpdb;

		$table = $wpdb->prefix . 'va_visitor_seen';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- schema probe
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return;
		}

		$cutoff = gmdate( 'Y-m-d', time() - ( self::VISITOR_SEEN_DAYS * DAY_IN_SECONDS ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- destructive write; no caching applies
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE date < %s', $table, $cutoff ) );
	}

	/**
	 * Total size (bytes) of every va_* table on this database. Used by the
	 * Settings UI to show current disk usage next to the retention control.
	 *
	 * @return array{bytes:int,mb:float,table_count:int}
	 */
	public static function database_usage(): array {
		global $wpdb;
		$like = $wpdb->esc_like( $wpdb->prefix . 'va_' ) . '%';

		// information_schema.TABLES gives us DATA_LENGTH + INDEX_LENGTH per
		// table without needing to run SHOW TABLE STATUS per row.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- admin probe; cheap
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT TABLE_NAME AS name, DATA_LENGTH + INDEX_LENGTH AS bytes
				 FROM information_schema.TABLES
				 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s',
				$like
			)
		);

		$total = 0;
		$count = 0;
		foreach ( (array) $rows as $r ) {
			$total += (int) $r->bytes;
			$count++;
		}
		return [
			'bytes'       => $total,
			'mb'          => round( $total / 1048576, 1 ),
			'table_count' => $count,
		];
	}

	/**
	 * Retention presets exposed to the Settings UI. 0 means "never purge".
	 *
	 * @return array<int,string>  days => label
	 */
	public static function presets(): array {
		return [
			90   => __( '90 days', 'vireo-analytics' ),
			180  => __( '180 days', 'vireo-analytics' ),
			365  => __( '1 year', 'vireo-analytics' ),
			730  => __( '2 years', 'vireo-analytics' ),
			1825 => __( '5 years', 'vireo-analytics' ),
			0    => __( 'Never purge', 'vireo-analytics' ),
		];
	}
}
