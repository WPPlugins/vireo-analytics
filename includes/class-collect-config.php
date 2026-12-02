<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * Writes collect-config-<random>.php, the copy of the options the tracker endpoint
 * reads, so a beacon can be recorded without a database connection. The
 * reading side is va-collect-offline.php.
 *
 * The copy holds the visitor salts for yesterday, today and tomorrow, the
 * window Salt_Manager keeps in the options table, so it is rewritten after
 * the daily rotation, whenever an option it copies changes, and from the
 * aggregator once it is an hour old or was written before today. A copy that
 * does not hold today's salt is not used, and the endpoint deletes one whose
 * salts have all expired.
 *
 * It is only written where the endpoint can find it without asking the
 * database, and where the endpoint is in use at all: a single site, with the
 * data directory in wp-content/uploads and a UTF-8 charset, and no persistent
 * object cache. That last one keeps the rate limit to one counter: with Redis
 * or Memcached the database path counts there, and a copy would count in
 * APCu or files, so a client could double its budget by adding vireo_db=1.
 * Everywhere else the endpoint keeps loading WordPress, and Site Health says
 * which applies.
 *
 * The copy holds only what the collect path reads: the settings keys below,
 * the goal rules, the site URLs, the uploads path and the salts. The file
 * name is random and the file is 0640 in a directory that denies web access,
 * because a server that serves .php in uploads as plain text would otherwise
 * hand the salts to anyone who asked for a known URL.
 */
final class Collect_Config {

	/**
	 * Options the collect path reads, copied as get_option() returns them.
	 * Salts are added per day by build().
	 */
	private const OPTIONS = [ 'vireo_settings', 'vireo_uploads_basedir', 'vireo_goals', 'home', 'siteurl', 'vireo_salt_oldest' ];

	/**
	 * Options the collect path reads only for values it never uses:
	 * vireo_get_settings() reads the alert default to build its defaults.
	 * The endpoint answers them with the caller's default.
	 */
	private const WITHHELD = [ 'vireo_alert_email_default' ];

	/** The vireo_settings keys the collect path reads. Everything else stays out of the copy. */
	public const SETTINGS_KEYS = [ 'excluded_ips', 'excluded_paths', 'excluded_user_agents', 'excluded_languages', 'datacenter_filter', 'shorten_ip', 'ip_source', 'proxy_addresses', 'auto_event_clicks', 'headless_origin' ];

	/** The fields of a goal rule vireo_match_goals() reads. */
	private const GOAL_KEYS = [ 'id', 'type', 'pattern', 'value' ];

	/** A temporary file left by a write that died is removed after this long. */
	private const TMP_MAX_AGE = 5 * MINUTE_IN_SECONDS;

	/** Options whose change makes the copy out of date or changes whether it is written. */
	private const WATCHED = [ 'active_plugins', 'timezone_string', 'gmt_offset', 'blog_charset', 'vireo_endpoint_usable' ];

	private static bool $dirty = false;

	public static function boot(): void {
		add_action( 'added_option', [ __CLASS__, 'option_changed' ] );
		add_action( 'updated_option', [ __CLASS__, 'option_changed' ] );
		add_action( 'deleted_option', [ __CLASS__, 'option_changed' ] );
		add_action( 'shutdown', [ __CLASS__, 'write_if_dirty' ] );
		// After rotate() has minted ahead and pruned.
		add_action( Salt_Manager::CRON_HOOK, [ __CLASS__, 'write' ], 20 );
		add_action( 'vireo_flush_buffer', [ __CLASS__, 'maybe_refresh' ], 20 );
		add_filter( 'site_status_tests', [ __CLASS__, 'register_test' ] );
	}

	/**
	 * @param mixed $tests
	 * @return array<string,mixed>
	 */
	public static function register_test( $tests ): array {
		$tests = (array) $tests;
		// Nothing to say where the beacon goes to admin-ajax: the copy plays no part there.
		if ( 'endpoint' !== self::ineligible() ) {
			$tests['direct']['vireo_analytics_collect_path'] = [
				'label' => __( 'Vireo Analytics records visits without a database connection', 'vireo-analytics' ),
				'test'  => [ __CLASS__, 'run_test' ],
			];
		}
		return $tests;
	}

	/** @return array<string,mixed> */
	public static function run_test(): array {
		$reason  = self::ineligible();
		$details = [
			'object_cache' => __( 'This site has a persistent object cache, and the tracker\'s rate limit counts visits there, so each visit is recorded through WordPress to keep one count per visitor.', 'vireo-analytics' ),
			'multisite' => __( 'On a multisite network each visit is recorded through WordPress, which opens one database connection per visit.', 'vireo-analytics' ),
			'charset'   => __( 'This site uses a character set other than UTF-8, so each visit is recorded through WordPress, which opens one database connection per visit.', 'vireo-analytics' ),
			'location'  => __( 'The uploads folder is outside wp-content, so the tracker cannot find its settings file without asking the database. Each visit is recorded through WordPress, which opens one database connection per visit.', 'vireo-analytics' ),
		];

		if ( '' === $reason && self::is_current() ) {
			$status      = 'good';
			$label       = __( 'Vireo Analytics records visits without a database connection', 'vireo-analytics' );
			$description = __( 'The tracker reads its settings from a file in the uploads folder, so a busy day does not use up database connections the rest of the site needs.', 'vireo-analytics' );
		} elseif ( isset( $details[ $reason ] ) ) {
			$status      = 'good';
			$label       = __( 'Vireo Analytics records visits through WordPress', 'vireo-analytics' );
			$description = $details[ $reason ];
		} else {
			$status      = 'recommended';
			$label       = __( 'Vireo Analytics is recording visits through the database', 'vireo-analytics' );
			$description = __( 'The settings file the tracker reads is missing or out of date, so each visit opens a database connection until the recording job writes it again, within a minute when WordPress cron runs. Visits are still recorded.', 'vireo-analytics' );
		}

		return [
			'label'       => $label,
			'status'      => $status,
			'badge'       => [
				'label' => __( 'Performance', 'vireo-analytics' ),
				'color' => 'good' === $status ? 'blue' : 'orange',
			],
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'test'        => 'vireo_analytics_collect_path',
		];
	}

	/**
	 * added_option, updated_option and deleted_option callback. The rewrite
	 * waits for shutdown, so a settings save that touches several options
	 * writes the copy once.
	 *
	 * @param mixed $option
	 */
	public static function option_changed( $option ): void {
		$option = (string) $option;
		if ( in_array( $option, self::OPTIONS, true ) || in_array( $option, self::WATCHED, true ) || 0 === strpos( $option, Salt_Manager::OPTION . '_' ) ) {
			self::$dirty = true;
		}
	}

	public static function write_if_dirty(): void {
		if ( self::$dirty ) {
			self::write();
		}
	}

	/** The directory the endpoint looks in. */
	public static function dir(): string {
		return vireo_offline_config_dir( VIREO_DIR );
	}

	/** The copy the endpoint would read, or ''. */
	public static function path(): string {
		return vireo_offline_find_config( self::dir() );
	}

	/**
	 * Why the copy is not written here, or '' when it is.
	 *
	 * @return string One of '', 'inactive', 'endpoint', 'object_cache', 'multisite', 'charset', 'location'.
	 */
	public static function ineligible(): string {
		if ( defined( 'VIREO_FILE' ) && ! in_array( plugin_basename( VIREO_FILE ), (array) get_option( 'active_plugins', [] ), true ) ) {
			return 'inactive';
		}
		if ( ! Endpoint_Installer::is_usable() ) {
			return 'endpoint';
		}
		if ( wp_using_ext_object_cache() ) {
			return 'object_cache';
		}
		if ( is_multisite() ) {
			return 'multisite';
		}
		if ( ! in_array( strtolower( (string) get_option( 'blog_charset' ) ), [ 'utf-8', 'utf8' ], true ) ) {
			return 'charset';
		}
		$dir = vireo_data_dir();
		if ( '' === $dir || ! is_dir( $dir ) || realpath( $dir ) !== realpath( self::dir() ) ) {
			return 'location';
		}
		return '';
	}

	/** @return array<string,mixed> */
	public static function build(): array {
		$today   = vireo_bucket_date();
		$names   = self::OPTIONS;
		$names[] = Salt_Manager::OPTION . '_' . self::shift( $today, -1 );
		$names[] = Salt_Manager::OPTION . '_' . $today;
		$names[] = Salt_Manager::OPTION . '_' . self::shift( $today, 1 );

		$missing = new \stdClass();
		$options = [];
		$absent  = [];
		foreach ( $names as $name ) {
			$value = get_option( $name, $missing );
			if ( $missing === $value ) {
				$absent[] = $name;
			} else {
				$options[ $name ] = $value;
			}
		}

		if ( isset( $options['vireo_settings'] ) ) {
			$options['vireo_settings'] = is_array( $options['vireo_settings'] )
				? array_intersect_key( $options['vireo_settings'], array_flip( self::SETTINGS_KEYS ) )
				: [];
		}
		if ( isset( $options['vireo_goals'] ) ) {
			$goals = [];
			foreach ( is_array( $options['vireo_goals'] ) ? $options['vireo_goals'] : [] as $rule ) {
				if ( is_array( $rule ) ) {
					$goals[] = array_intersect_key( $rule, array_flip( self::GOAL_KEYS ) );
				}
			}
			$options['vireo_goals'] = $goals;
		}

		return [
			'format'        => VIREO_OFFLINE_FORMAT,
			'generated'     => time(),
			'plugin_dir'    => (string) realpath( VIREO_DIR ),
			'abspath'       => ABSPATH,
			'endpoint_path' => (string) wp_parse_url( Endpoint_Installer::url(), PHP_URL_PATH ),
			'timezone'      => wp_timezone_string(),
			'options'       => $options,
			'absent'        => $absent,
			'withheld'      => self::WITHHELD,
		];
	}

	/**
	 * Write the copy, or remove it where it should not exist. Written to a
	 * temporary name and renamed into place, so the endpoint never reads half
	 * a file.
	 *
	 * Two writes can overlap, a settings save and the hourly refresh say. Each
	 * holds a lock from reading the options to deleting the other copies, and
	 * reads them afresh from the database, not from what this request loaded
	 * earlier, so whichever renames last has the latest settings and salts.
	 */
	public static function write(): bool {
		// Before the lock and the options reset: the hourly refresh calls this
		// on every flush where no copy can exist, and a persistent object
		// cache (one of those cases) must not lose alloptions every minute.
		if ( '' !== self::ineligible() ) {
			self::$dirty = false;
			self::delete();
			return false;
		}
		$lock = self::lock();
		$done = self::write_locked();
		if ( $lock ) {
			flock( $lock, LOCK_UN );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- lock handle, see lock()
			fclose( $lock );
		}
		return $done;
	}

	/**
	 * An exclusive lock on the data directory's lock file, waiting for a write
	 * in progress, or null where the file cannot be opened or locked, in which
	 * case the write goes ahead without it.
	 *
	 * @return resource|null
	 */
	private static function lock() {
		$dir = self::dir();
		if ( ! is_dir( $dir ) ) {
			return null;
		}
		$lock = @fopen( $dir . '/.collect-config.lock', 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,Generic.PHP.NoSilencedErrors.Discouraged -- flock needs a handle and WP_Filesystem has no locking; an unwritable directory writes no copy anyway
		if ( false === $lock ) {
			return null;
		}
		// Wait up to three seconds for a write in progress, never longer, so a
		// stalled writer can't hold a settings save at shutdown.
		for ( $i = 0; $i < 30; $i++ ) {
			if ( flock( $lock, LOCK_EX | LOCK_NB ) ) {
				return $lock;
			}
			usleep( 100000 );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- lock handle, see above
		fclose( $lock );
		return null;
	}

	/** Drop this request's cached options, so the next reads come from the database. */
	private static function forget_options(): void {
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		foreach ( array_merge( self::OPTIONS, self::WATCHED ) as $name ) {
			wp_cache_delete( $name, 'options' );
		}
		$today = vireo_bucket_date();
		foreach ( [ -1, 0, 1 ] as $shift ) {
			wp_cache_delete( Salt_Manager::OPTION . '_' . self::shift( $today, $shift ), 'options' );
		}
	}

	private static function write_locked(): bool {
		self::forget_options();
		if ( '' !== self::ineligible() ) {
			self::$dirty = false;
			self::delete();
			return false;
		}

		// The copy is only useful with tomorrow's salt in it, so the first
		// beacon after midnight does not go the slow way.
		Salt_Manager::instance()->mint_ahead();

		$json = wp_json_encode( self::build() );
		self::$dirty = false;
		if ( ! is_string( $json ) ) {
			return false;
		}

		$dir = self::dir();
		Salt_Manager::harden_directory( $dir );

		// A new random name on every write, so a name that leaked once (a log,
		// a backup listing) stops working at the next rewrite.
		$file = $dir . '/collect-config-' . bin2hex( random_bytes( 16 ) ) . '.php';
		$tmp  = $file . '.' . bin2hex( random_bytes( 6 ) ) . '.tmp';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- written then renamed so the endpoint never reads a partial file; WP_Filesystem has no rename
		if ( false === file_put_contents( $tmp, "<?php exit; ?>\n" . $json . "\n" ) ) {
			wp_delete_file( $tmp );
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- owner and group only; WP_Filesystem would need credentials on some hosts
		chmod( $tmp, 0640 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic replace, see above
		if ( ! rename( $tmp, $file ) ) {
			wp_delete_file( $tmp );
			return false;
		}
		self::delete( $file );
		return true;
	}

	/** Remove every copy, or every copy but the one named. */
	public static function delete( string $keep = '' ): void {
		foreach ( glob( self::dir() . '/collect-config-*.php' ) ?: [] as $file ) {
			if ( $file !== $keep && is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}

	/** Temporary files a write left behind when it died between writing and renaming. */
	public static function sweep_tmp(): void {
		foreach ( glob( self::dir() . '/collect-config*.tmp' ) ?: [] as $tmp ) {
			if ( is_file( $tmp ) && (int) filemtime( $tmp ) < time() - self::TMP_MAX_AGE ) {
				wp_delete_file( $tmp );
			}
		}
	}

	/** Aggregator tick: rewrite a copy that is missing, an hour old, or from before today. */
	public static function maybe_refresh(): void {
		self::sweep_tmp();
		$file  = self::path();
		$mtime = '' !== $file ? (int) filemtime( $file ) : 0;
		$day   = new \DateTimeImmutable( 'today', wp_timezone() );
		if ( $mtime < time() - HOUR_IN_SECONDS || $mtime < $day->getTimestamp() || '' !== self::ineligible() ) {
			self::write();
		}
	}

	/** Whether the endpoint would use the copy right now. */
	public static function is_current(): bool {
		return null !== vireo_offline_usable_config( VIREO_DIR, time() );
	}

	private static function shift( string $date, int $days ): string {
		return gmdate( 'Y-m-d', (int) strtotime( $date . ' ' . sprintf( '%+d', $days ) . ' day' ) );
	}
}
