<?php
/**
 * 404 tracker — Pro.
 *
 * Logs 404 hits per (date, path, referrer). Frontend-only; admin, AJAX, REST,
 * cron and CLI requests are never recorded. Bot UAs and excluded IPs/paths
 * are skipped via Bot_Filter::request_is_excluded() — same rules as
 * Live_Tracker and Search_Tracker.
 *
 */

declare( strict_types=1 );

namespace VireoAnalytics;

use VireoAnalytics\Bot_Filter;

defined( 'ABSPATH' ) || exit;

final class NotFound_Tracker {

	public const TABLE = 'va_404_stats';

	private static ?self $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	public static function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	// ---------------------------------------------------------------------
	// Pro_Feature contract
	// ---------------------------------------------------------------------

	public static function register_tables(): void {
		global $wpdb;
		$charset_collate = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// dbDelta requires a literal table name in the CREATE statement; the
		// prefix is wpdb-controlled and cannot be user-influenced.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}" . self::TABLE . " (
				date date NOT NULL,
				path varchar(255) NOT NULL DEFAULT '',
				referrer varchar(255) NOT NULL DEFAULT '',
				hits int unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (date, path, referrer),
				KEY date_hits (date, hits)
			) {$charset_collate};"
		);
	}

	public static function unregister_tables(): void {
		global $wpdb;
		// Table name composed from wpdb prefix + class constant; no injection surface.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- explicit schema teardown
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . self::TABLE );
	}

	public static function boot(): void {
		// Frontend-only: skip admin, AJAX, REST, cron, CLI.
		if ( is_admin() ) {
			return;
		}
		if ( wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return;
		}

		// Priority 999: run after any plugin redirect/normalisation so we only
		// log genuine terminal 404s.
		add_action( 'template_redirect', [ self::instance(), 'maybe_log' ], 999 );
	}

	// ---------------------------------------------------------------------
	// Logging
	// ---------------------------------------------------------------------

	public function maybe_log(): void {
		if ( ! is_404() ) {
			return;
		}

		$path = isset( $_SERVER['REQUEST_URI'] )
			? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) )
			: '';
		$path = (string) wp_parse_url( $path, PHP_URL_PATH );
		if ( '' === $path ) {
			return;
		}

		$ua = isset( $_SERVER['HTTP_USER_AGENT'] )
			? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_USER_AGENT'] ) )
			: '';
		$ip = function_exists( 'vireo_get_client_ip' ) ? vireo_get_client_ip() : '';

		// Same exclusion policy as Live_Tracker and Search_Tracker.
		if ( Bot_Filter::request_is_excluded( [ 'ua' => $ua, 'ip' => $ip, 'path' => $path ] ) ) {
			return;
		}

		// This runs on template_redirect, not through the beacon, so nothing
		// else on this path is throttled — and both the requested path and the
		// referrer are attacker-controlled and part of the primary key. Without
		// a limit, one host requesting random URLs writes a new row per request
		// for as long as it cares to.
		if ( function_exists( 'vireo_beacon_rate_limit_ok' ) && ! vireo_beacon_rate_limit_ok( $ip ) ) {
			return;
		}

		$referrer_host = '';
		if ( ! empty( $_SERVER['HTTP_REFERER'] ) ) {
			$referer_raw = sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_REFERER'] ) );
			$host        = wp_parse_url( $referer_raw, PHP_URL_HOST );
			$site = wp_parse_url( home_url(), PHP_URL_HOST );
			if ( $host && $host !== $site ) {
				$referrer_host = (string) $host;
			}
		}

		$this->record( $path, $referrer_host );
	}

	private function record( string $path, string $referrer ): void {
		global $wpdb;

		$path     = substr( $path, 0, 255 );
		$referrer = substr( $referrer, 0, 255 );
		// UTC bucket — matches wp_la_site_stats and our other daily tables.
		$date  = vireo_bucket_date();
		$table = self::table_name();

		// Increment first. A 404 on a path we already know costs one UPDATE and
		// cannot grow the table, which is the overwhelmingly common case on a
		// real site (a handful of broken links hit over and over).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- counter increment
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET hits = hits + 1 WHERE date = %s AND path = %s AND referrer = %s',
				$table,
				$date,
				$path,
				$referrer
			)
		);

		if ( $updated ) {
			return;
		}

		// Only a genuinely new (date, path, referrer) grows the table, so the
		// daily cap is checked here rather than on every 404. The per-IP limit
		// above stops one host; this stops a distributed one.
		if ( self::daily_row_cap_reached( $date ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- counter upsert
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (date, path, referrer, hits)
				 VALUES (%s, %s, %s, 1)
				 ON DUPLICATE KEY UPDATE hits = hits + 1',
				$table,
				$date,
				$path,
				$referrer
			)
		);
	}

	/**
	 * Whether today has already logged as many distinct 404s as we're willing
	 * to store.
	 *
	 * A site with more than a few hundred distinct broken paths in one day has
	 * a problem the 404 report already told them about; past that point the
	 * rows are noise, and on an unthrottled public endpoint they're a way to
	 * fill someone's database. Counting stops once the cap is hit so a flood
	 * doesn't turn into a COUNT(*) per request.
	 *
	 * Filterable via `vireo_404_max_new_rows_per_day`; 0 or less disables the
	 * cap for anyone who genuinely wants every path.
	 */
	private static function daily_row_cap_reached( string $date ): bool {
		$cap = (int) apply_filters( 'vireo_404_max_new_rows_per_day', 500 );
		if ( $cap <= 0 ) {
			return false;
		}

		$flag = 'va_404_cap_' . $date;
		if ( get_transient( $flag ) ) {
			return true;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- guarded by the transient above
		$count = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE date = %s', self::table_name(), $date )
		);

		if ( $count >= $cap ) {
			set_transient( $flag, 1, HOUR_IN_SECONDS );
			return true;
		}

		return false;
	}

	// ---------------------------------------------------------------------
	// Read helpers
	// ---------------------------------------------------------------------

	/**
	 * Top 404 paths between two dates, with each path's top referrer.
	 *
	 * @return array<int, object>
	 */
	public static function get_top( string $date_start, string $date_end, int $limit = 20 ): array {
		global $wpdb;
		$table = self::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregator output, callers transient-cache
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT path, SUM(hits) AS hits,
				        SUM(CASE WHEN referrer <> '' THEN hits ELSE 0 END) AS referred_hits,
				        (SELECT referrer FROM %i r2
				           WHERE r2.path = r1.path AND r2.date BETWEEN %s AND %s AND r2.referrer <> ''
				           ORDER BY r2.hits DESC LIMIT 1) AS top_referrer
				 FROM %i r1
				 WHERE date BETWEEN %s AND %s
				 GROUP BY path
				 ORDER BY hits DESC
				 LIMIT %d",
				$table,
				$date_start,
				$date_end,
				$table,
				$date_start,
				$date_end,
				$limit
			)
		);
	}

	/**
	 * Prior-period hit counts keyed by path — used by the template to render
	 * delta chips against the preceding window.
	 *
	 * @return array<string, int>
	 */
	public static function get_prior_by_path( string $date_start, string $date_end ): array {
		global $wpdb;
		$table = self::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregator output, callers transient-cache
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT path, SUM(hits) AS hits
				 FROM %i
				 WHERE date BETWEEN %s AND %s
				 GROUP BY path',
				$table,
				$date_start,
				$date_end
			)
		);

		$out = [];
		foreach ( $rows as $r ) {
			$out[ (string) $r->path ] = (int) $r->hits;
		}
		return $out;
	}

	/**
	 * Component render — include the template for a given date range.
	 */
	public static function render( string $date_start, string $date_end ): void {
		$rows          = self::get_top( $date_start, $date_end, 20 );
		$prior_by_path = self::prior_map_for_range( $date_start, $date_end );

		include VIREO_DIR . 'templates/dashboard/404-table.php';
	}

	/**
	 * @return array<string, int>
	 */
	private static function prior_map_for_range( string $date_start, string $date_end ): array {
		$s = strtotime( $date_start . ' 00:00:00 UTC' );
		$e = strtotime( $date_end . ' 00:00:00 UTC' );
		if ( ! $s || ! $e || $e < $s ) {
			return [];
		}
		$days        = (int) ( ( ( $e - $s ) / DAY_IN_SECONDS ) + 1 );
		$prior_end   = gmdate( 'Y-m-d', $s - DAY_IN_SECONDS );
		$prior_start = gmdate( 'Y-m-d', $s - ( $days * DAY_IN_SECONDS ) );

		return self::get_prior_by_path( $prior_start, $prior_end );
	}
}
