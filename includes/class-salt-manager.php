<?php
/**
 * Daily-rotating salt for visitor-uniqueness hashing.
 *
 * Privacy posture: the tracker hashes `ip|ua` with a salt that rotates every
 * 24 hours and keeps the previous day's salt around for one more day so
 * requests that straddle midnight still dedupe correctly. Raw IPs never
 * survive the hot-path request.
 *
 * Storage:
 *   option `vireo_visitor_salt` => [ 'current' => string, 'previous' => string, 'date' => 'Y-m-d' ]
 *   autoload=false; the tracker reads it on demand through get_salts().
 */

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class Salt_Manager {

	public const OPTION   = 'vireo_visitor_salt';
	public const CRON_HOOK = 'vireo_rotate_visitor_salt';

	private static ?self $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( self::CRON_HOOK, [ $this, 'rotate' ] );
	}

	/**
	 * Current + previous salts. Rotates lazily if the stored bundle is stale
	 * or missing (first install, dropped option, etc.).
	 *
	 * @return array{current:string, previous:string, date:string}
	 */
	public function get_salts(): array {
		$bundle = get_option( self::OPTION );
		if (
			! is_array( $bundle )
			|| empty( $bundle['current'] )
			|| empty( $bundle['date'] )
			|| $bundle['date'] !== vireo_bucket_date()
		) {
			$bundle = $this->rotate();
		}

		return [
			'current'  => isset( $bundle['current'] ) ? (string) $bundle['current'] : '',
			'previous' => isset( $bundle['previous'] ) ? (string) $bundle['previous'] : '',
			'date'     => isset( $bundle['date'] ) ? (string) $bundle['date'] : vireo_bucket_date(),
		];
	}

	/**
	 * Generate a new salt, keep yesterday's as `previous`, write to DB.
	 * Called by the daily cron at UTC midnight and lazily from get_salts().
	 *
	 * @return array{current:string, previous:string, date:string}
	 */
	public function rotate(): array {
		$existing = get_option( self::OPTION, [] );
		$existing = is_array( $existing ) ? $existing : [];

		$bundle = [
			// random_bytes(), not wp_generate_password(): rotation happens
			// lazily on the first beacon after the site-timezone day flips, and
			// that beacon reaches the SHORTINIT endpoint where pluggable.php is
			// never loaded. This is an HMAC key, so 48 hex chars is at least as
			// strong as the password it replaces.
			'current'  => bin2hex( random_bytes( 24 ) ),
			'previous' => (string) ( $existing['current'] ?? '' ),
			'date'     => vireo_bucket_date(),
		];

		// autoload=false — the tracker reads this option directly through
		// get_salts(); there is no on-disk mirror.
		update_option( self::OPTION, $bundle, false );

		return $bundle;
	}

	/**
	 * Hash `ip|ua` with the supplied salt. Pure helper shared by the tracker
	 * endpoint and the aggregator.
	 */
	public static function hash_with_salt( string $ip, string $ua, string $salt ): string {
		if ( '' === $salt || '' === $ip ) {
			return '';
		}
		return substr( hash_hmac( 'sha256', $ip . '|' . $ua, $salt ), 0, 32 );
	}

	/**
	 * Drop silencing files into a directory so its contents can't be served
	 * directly by the webserver. Safe to call repeatedly — only writes when
	 * the guards are missing.
	 */
	public static function harden_directory( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$htaccess = $dir . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			file_put_contents( $htaccess, "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		$index = $dir . '/index.php';
		if ( ! file_exists( $index ) ) {
			file_put_contents( $index, "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		$webconfig = $dir . '/web.config';
		if ( ! file_exists( $webconfig ) ) {
			file_put_contents( $webconfig, '<?xml version="1.0"?><configuration><system.webServer><authorization><deny users="*"/></authorization></system.webServer></configuration>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}

	/**
	 * Scheduled by the installer. Idempotent — safe to call on activation
	 * even if the event already exists.
	 */
	public static function schedule_cron(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			// Fire at the next midnight in the site's timezone, because that is
			// when vireo_bucket_date() rolls over and the salt is considered
			// stale. Scheduling at UTC midnight instead left a window every day
			// where the lazy rotation in get_salts() did the work.
			$tz            = function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );
			$tomorrow      = new \DateTimeImmutable( 'tomorrow', $tz );
			$next_midnight = $tomorrow->getTimestamp();
			wp_schedule_event( $next_midnight ?: ( time() + DAY_IN_SECONDS ), 'daily', self::CRON_HOOK );
		}
	}

	public static function unschedule_cron(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Remove the legacy salt mirror file if present. Called on deactivation.
	 */
	public static function remove_mirror(): void {
		$dir = vireo_data_dir();
		if ( '' === $dir ) {
			return;
		}
		$legacy = rtrim( $dir, '/\\' ) . '/va-salt.php';
		if ( is_file( $legacy ) ) {
			wp_delete_file( $legacy );
		}
	}
}
