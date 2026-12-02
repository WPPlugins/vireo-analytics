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
 *   option `vireo_visitor_salt_<Y-m-d>` => string, one per site-timezone day,
 *   autoload=false. Tomorrow's is minted a day ahead by the daily cron and by
 *   admin loads, so the beacon only reads; see get_salts().
 */

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class Salt_Manager {

	public const OPTION   = 'vireo_visitor_salt';
	public const CRON_HOOK = 'vireo_rotate_visitor_salt';

	/**
	 * The oldest salt's date, autoloaded, so the beacon learns whether one
	 * has fallen out of the window from the options it loads anyway. Outside
	 * the salt prefix, so the prune never takes it for a salt.
	 */
	public const OLDEST_OPTION = 'vireo_salt_oldest';

	private static ?self $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( self::CRON_HOOK, [ $this, 'rotate' ] );
		// For sites where WP-Cron never fires (DISABLE_WP_CRON with no system
		// cron, or no front-end traffic to trigger it), an admin load mints
		// ahead instead.
		add_action( 'admin_init', [ $this, 'mint_ahead_on_admin' ] );
	}

	/**
	 * Current + previous salts. This is the beacon's path, and it only reads:
	 * today's salt was minted a day ahead by rotate() or an admin load.
	 *
	 * If it was not (cron and admin both idle since before yesterday, a fresh
	 * install whose activation hook never ran, two servers disagreeing about
	 * the time), the first request to notice claims today's salt itself: one
	 * INSERT, then the prune, because on a site where nothing else runs
	 * nothing else would delete old salts. Every later request that day reads
	 * the row that one wrote. Deriving the salt in memory from a stored secret
	 * would avoid the write, but anyone holding that secret could recompute
	 * every past day's salt, which is what rotating is meant to prevent.
	 *
	 * @return array{current:string, previous:string, date:string}
	 */
	public function get_salts(): array {
		$today = vireo_bucket_date();

		$current = $this->stored( $today );
		if ( '' === $current ) {
			$current = $this->claim( $today, $claimed );
			if ( $claimed ) {
				$this->prune( $today );
			}
		} elseif ( self::stale( $today ) ) {
			// Tomorrow's salt was minted ahead, so nothing claimed today, and
			// with cron and admin idle nothing else would drop the salt that
			// has just left the window. Only then does a beacon write.
			$this->prune( $today );
		}

		return [
			'current'  => $current,
			// Never minted on demand. If yesterday has no salt the site was not
			// recording then, and inventing one now would not dedupe anything.
			'previous' => $this->stored( self::shift( $today, -1 ) ),
			'date'     => $today,
		];
	}

	/**
	 * Make sure today's and tomorrow's salts exist, so the first beacon after
	 * local midnight finds its salt already stored. Minting a whole day ahead
	 * means the cron firing late, an hour off after a DST change, or not at
	 * all for one day still leaves the beacon nothing to write.
	 *
	 * Returns whether anything was minted.
	 */
	public function mint_ahead(): bool {
		$today    = vireo_bucket_date();
		$tomorrow = self::shift( $today, 1 );

		// Tomorrow is only ever minted together with today, so one read
		// answers for both in the common case.
		if ( '' !== $this->stored( $tomorrow ) ) {
			return false;
		}

		$this->claim( $today, $minted_today );
		$this->claim( $tomorrow, $minted_tomorrow );
		return $minted_today || $minted_tomorrow;
	}

	/**
	 * admin_init callback. Skips admin-ajax, which is also the beacon's
	 * fallback route and must stay read-only.
	 */
	public function mint_ahead_on_admin(): void {
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return;
		}
		if ( $this->mint_ahead() ) {
			$this->prune( vireo_bucket_date() );
		}
	}

	/** Whether a stored salt is older than yesterday's. */
	private static function stale( string $today ): bool {
		$oldest = (string) get_option( self::OLDEST_OPTION, '' );
		return '' !== $oldest && $oldest < self::shift( $today, -1 );
	}

	private static function day_option( string $date ): string {
		return self::OPTION . '_' . $date;
	}

	private static function shift( string $date, int $days ): string {
		return gmdate( 'Y-m-d', strtotime( $date . ' ' . sprintf( '%+d', $days ) . ' day' ) );
	}

	private function stored( string $date ): string {
		return (string) get_option( self::day_option( $date ), '' );
	}

	/**
	 * The salt for one date, minting it once across every concurrent request.
	 *
	 * Rotation used to be a read, a generate and a write. Around the day
	 * boundary several first-requests could each find the bundle stale, each
	 * generate a different salt and each write it, and each then hashed its own
	 * visitor with the salt it had just invented. Only the last write survived,
	 * so the others hashed under a salt nobody stored and those visitors were
	 * counted again as new.
	 *
	 * The claim is now a single INSERT against the unique index on
	 * option_name, so exactly one request creates the row and everyone else
	 * reads what that one wrote. add_option() cannot do this: core implements
	 * it as INSERT ... ON DUPLICATE KEY UPDATE option_value = VALUES(...),
	 * which overwrites rather than refusing.
	 *
	 * @param bool|null $claimed Set to true only when this call wrote the row.
	 */
	private function claim( string $date, ?bool &$claimed = null ): string {
		$claimed = false;
		$key     = self::day_option( $date );

		$existing = $this->stored( $date );
		if ( '' !== $existing ) {
			return $existing;
		}

		// If this site is mid-upgrade and still has the old single-bundle
		// option, adopt its salt for the day it belongs to rather than minting
		// a second one and recounting everyone already seen today.
		$this->migrate_legacy_bundle();

		global $wpdb;

		$candidate = bin2hex( random_bytes( 24 ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic claim; add_option() upserts and cannot express this
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$key,
				$candidate
			)
		);

		if ( 1 === (int) $inserted ) {
			$claimed = true;
			self::remember( $key, $candidate );
			return $candidate;
		}

		// Someone else claimed it, or the legacy migration just did. Their row
		// is committed, so read it rather than trusting a cache entry written
		// before the insert landed.
		wp_cache_delete( $key, 'options' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- must bypass the cache, see above
		$stored = (string) $wpdb->get_var(
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $key )
		);

		// If the row still cannot be read the database is refusing writes, and
		// returning the candidate keeps this one request hashing consistently.
		if ( '' === $stored ) {
			return $candidate;
		}
		self::remember( $key, $stored );
		return $stored;
	}

	/**
	 * Point the options cache at a row written behind get_option()'s back.
	 *
	 * A get_option() miss records the name in `notoptions`, and with a
	 * persistent object cache that entry outlives the request. Without this,
	 * a salt minted ahead stayed invisible to every later read, and each
	 * beacon fell through to the claim.
	 */
	private static function remember( string $key, string $value ): void {
		$notoptions = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $notoptions ) && isset( $notoptions[ $key ] ) ) {
			unset( $notoptions[ $key ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}
		wp_cache_set( $key, $value, 'options' );
	}

	/**
	 * Drop salts older than yesterday, and any dated past tomorrow, which a
	 * clock running fast could have minted.
	 *
	 * Keeping them would undo the point of rotating: once a day's salt is gone
	 * its hashes cannot be recomputed from an IP, even by someone holding the
	 * database. Tomorrow's, minted ahead, is kept. The oldest date left is
	 * noted for the beacon's check.
	 */
	private function prune( string $today ): void {
		global $wpdb;

		$oldest = self::shift( $today, -1 );
		$newest = self::shift( $today, 1 );
		$prefix = self::OPTION . '_';
		$kept   = [];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the option names are dates, filtered below
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( $prefix ) . '%'
			)
		);

		foreach ( (array) $names as $name ) {
			$date = substr( (string) $name, strlen( $prefix ) );
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || $date < $oldest || $date > $newest ) {
				delete_option( (string) $name );
			} else {
				$kept[] = $date;
			}
		}

		if ( [] === $kept ) {
			delete_option( self::OLDEST_OPTION );
		} elseif ( (string) get_option( self::OLDEST_OPTION, '' ) !== min( $kept ) ) {
			update_option( self::OLDEST_OPTION, min( $kept ), true );
		}
	}

	/**
	 * Daily cron, and activation: mint today's and tomorrow's salts and prune
	 * anything older than yesterday. Scheduled at local midnight, but since
	 * it works a day ahead the exact time does not matter. random_bytes()
	 * rather than wp_generate_password(): the fallback claim in get_salts()
	 * can run on the SHORTINIT endpoint, where pluggable.php is never loaded.
	 * This is an HMAC key, so 48 hex characters is at least as strong as the
	 * password it replaces.
	 *
	 * @return array{current:string, previous:string, date:string}
	 */
	public function rotate(): array {
		$this->mint_ahead();
		$this->prune( vireo_bucket_date() );
		return $this->get_salts();
	}

	/**
	 * Carry a pre-existing bundle over to the per-day key once.
	 *
	 * Without this, upgrading mid-day would mint a fresh salt for a day that
	 * already had one, and every visitor already seen that day would be counted
	 * a second time.
	 */
	private function migrate_legacy_bundle(): void {
		$bundle = get_option( self::OPTION );
		if ( ! is_array( $bundle ) || empty( $bundle['current'] ) || empty( $bundle['date'] ) ) {
			return;
		}

		global $wpdb;

		foreach ( [ 'current' => (string) $bundle['date'], 'previous' => self::shift( (string) $bundle['date'], -1 ) ] as $slot => $date ) {
			if ( empty( $bundle[ $slot ] ) ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration, must not overwrite a claim
			$wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
					self::day_option( $date ),
					(string) $bundle[ $slot ]
				)
			);
		}

		delete_option( self::OPTION );
	}

	/**
	 * Hash `ip|ua` with the supplied salt. Shared by the tracker endpoint, the
	 * aggregator and Pro's trackers, which is why the address is shortened
	 * here when the setting is on: every caller has to produce the same hash
	 * for the same visitor.
	 */
	public static function hash_with_salt( string $ip, string $ua, string $salt ): string {
		$ip = function_exists( 'vireo_maybe_shorten_ip' ) ? vireo_maybe_shorten_ip( $ip ) : $ip;
		if ( '' === $salt || '' === $ip ) {
			return '';
		}
		return substr( hash_hmac( 'sha256', $ip . '|' . $ua, $salt ), 0, 32 );
	}

	/**
	 * A stable, keyed hash of an IP address on its own: the key for the
	 * country-lookup cache (kept 30 days) and the fallback token for telling
	 * visitors apart when no visitor hash exists.
	 *
	 * Keyed with the site's own auth salt rather than a fixed string: an
	 * unkeyed md5 of an IPv4 address is reversible by trying all four billion
	 * of them, so a copy of the table was a list of visitor addresses. With
	 * the site's secret in the HMAC, the stored value says nothing about the
	 * address to anyone without that secret. Daily salt rotation would break
	 * the 30-day cache, which is why this uses the fixed site key, not the
	 * rotating visitor salt.
	 *
	 * 32 hex characters, to fit the existing char(32) column.
	 */
	public static function hash_ip( string $ip ): string {
		$ip = function_exists( 'vireo_maybe_shorten_ip' ) ? vireo_maybe_shorten_ip( $ip ) : $ip;
		if ( '' === $ip ) {
			return '';
		}
		return substr( hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) ), 0, 32 );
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
			// Fire at the next midnight in the site's timezone, when
			// vireo_bucket_date() rolls over. rotate() mints a day ahead, so
			// this is when yesterday's salt falls out of the window and gets
			// pruned, not when the beacon first needs a new one.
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
