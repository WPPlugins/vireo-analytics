<?php
/**
 * The tracker endpoint without a database connection.
 *
 * endpoint.php loads wp-load.php under SHORTINIT, which connects to MySQL on
 * every hit, and the salt and the settings are then read from the options
 * table. On shared hosting with a low max_user_connections a burst of
 * pageviews could use up the connections the rest of the site needs.
 *
 * Collect_Config copies what the collect path reads from the database into
 * collect-config-<random>.php in the data directory: the visitor salts for yesterday,
 * today and tomorrow, the settings, the goals and the home and site URLs. When
 * that copy covers the request, this file answers it from the copy and appends
 * to the buffer as before, through the same vireo_collect_request(). WordPress
 * is never loaded and nothing opens a connection.
 *
 * Anything the copy cannot answer goes the old way: a beacon for a connected
 * site, the AI scan's own requests, test pings, a day the copy has no salt
 * for, a salt that is due to be pruned. Those return from
 * vireo_offline_collect() before any WordPress function is defined, and
 * endpoint.php carries on into wp-load.php. A database read the copy does not
 * hold, met after that point, is answered with a 307 back to endpoint.php
 * with vireo_db=1, which skips this file, unless the hit has already been
 * written to the buffer. So a hit is recorded once, by one path or the other.
 */

// This file is loaded by endpoint.php before WordPress, and by the plugin
// after it, so either constant means it was included rather than requested.
// phpcs:disable WordPress.Files.FileName.InvalidClassFileName
defined( 'VIREO_ENDPOINT' ) || defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'vireo_offline_collect' ) ) :

	/** Raised by a stand-in for a WordPress function the copy cannot answer. */
	final class Vireo_Offline_Unavailable extends RuntimeException {} // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- only meaningful next to the stand-ins that throw it

	/** Version of the collect-config.php layout this file reads. */
	define( 'VIREO_OFFLINE_FORMAT', 2 );

	/**
	 * The data directory the copy lives in: wp-content/uploads/vireo-analytics,
	 * found by path because there is no database to ask. Collect_Config only
	 * writes the copy when the site's data directory is that one.
	 */
	function vireo_offline_config_dir( string $plugin_dir ): string {
		return dirname( rtrim( $plugin_dir, '/\\' ), 2 ) . '/uploads/vireo-analytics';
	}

	/**
	 * The copy in a data directory, or ''. Its name ends in 32 random hex
	 * characters, so a server that hands .php files in uploads out as text
	 * still has nothing at a URL anyone could guess. A rewrite can leave two
	 * for a moment; the newest is the one to read.
	 */
	function vireo_offline_find_config( string $dir ): string {
		$found = '';
		$newest = -1;
		foreach ( glob( $dir . '/collect-config-*.php', GLOB_NOSORT ) ?: [] as $file ) {
			if ( 1 !== preg_match( '/^collect-config-[0-9a-f]{32}\.php$/', basename( $file ) ) ) {
				continue;
			}
			$mtime = (int) @filemtime( $file ); // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- a rewrite may remove it between glob and stat
			if ( $mtime > $newest ) {
				$found  = $file;
				$newest = $mtime;
			}
		}
		return $found;
	}

	/**
	 * Where a beacon the copy cannot answer is sent: the endpoint's own path,
	 * as Collect_Config recorded it from plugins_url(), with the request's
	 * query rebuilt and vireo_db=1 added. Nothing from the request line goes
	 * into it, so a request for //other.host/... cannot turn it into a
	 * redirect off the site. Leading slashes collapse to one for the same
	 * reason. '' when the recorded path is not a plain path.
	 *
	 * @param array<string,mixed> $config
	 * @param array<string,mixed> $get
	 */
	function vireo_offline_handback_location( array $config, array $get ): string {
		$path = (string) ( $config['endpoint_path'] ?? '' );
		if ( '' === $path || 1 === preg_match( '/[\x00-\x20\x7f\\\\?#]/', $path ) ) {
			return '';
		}
		$path = '/' . ltrim( $path, '/' );
		if ( '/' === $path ) {
			return '';
		}
		unset( $get['vireo_db'] );
		$get['vireo_db'] = '1';
		return $path . '?' . http_build_query( $get, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Read collect-config.php. The file is PHP so a direct request for it
	 * runs the exit on its first line, and the copy below it is JSON so
	 * reading it never goes through the opcode cache, which on hosts that
	 * skip timestamp checks would keep serving an old copy.
	 *
	 * @return array<string,mixed>|null
	 */
	function vireo_offline_read_config( string $file ): ?array {
		$raw = is_file( $file ) ? @file_get_contents( $file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents,Generic.PHP.NoSilencedErrors.Discouraged -- no WordPress here; a file removed mid-read falls back
		if ( false === $raw ) {
			return null;
		}
		$start = strpos( $raw, "\n" );
		$data  = false === $start ? null : json_decode( substr( $raw, $start + 1 ), true );
		if ( ! is_array( $data ) || VIREO_OFFLINE_FORMAT !== ( $data['format'] ?? null )
			|| ! isset( $data['options'], $data['absent'], $data['withheld'], $data['timezone'], $data['plugin_dir'], $data['abspath'], $data['endpoint_path'] )
			|| ! is_array( $data['options'] ) || ! is_array( $data['absent'] ) || ! is_array( $data['withheld'] ) ) {
			return null;
		}
		return $data;
	}

	/** The site's day for a timestamp, as vireo_bucket_date() works it out. */
	function vireo_offline_day( string $timezone, int $now, int $shift = 0 ): string {
		try {
			$day = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( new DateTimeZone( $timezone ) );
		} catch ( Exception $e ) {
			return '';
		}
		$day = $day->format( 'Y-m-d' );
		return 0 === $shift ? $day : gmdate( 'Y-m-d', (int) strtotime( $day . ' ' . sprintf( '%+d', $shift ) . ' day' ) );
	}

	/**
	 * The copy, when it can answer for today: it belongs to this plugin
	 * directory, holds today's salt, knows whether yesterday had one, and no
	 * salt is due to be pruned. The prune check is Salt_Manager::stale(); a
	 * beacon there would delete options, so it goes the old way and does it.
	 *
	 * @return array<string,mixed>|null
	 */
	function vireo_offline_usable_config( string $plugin_dir, int $now ): ?array {
		$file = vireo_offline_find_config( vireo_offline_config_dir( $plugin_dir ) );
		if ( '' === $file ) {
			return null;
		}
		$config = vireo_offline_read_config( $file );
		if ( null === $config || '' === vireo_offline_handback_location( $config, [] ) ) {
			return null;
		}

		$real = realpath( $plugin_dir );
		if ( false === $real || $real !== $config['plugin_dir'] ) {
			return null;
		}

		$basedir = $config['options']['vireo_uploads_basedir'] ?? '';
		if ( ! is_string( $basedir ) || '' === $basedir || realpath( $basedir . '/vireo-analytics' ) !== realpath( dirname( $file ) ) ) {
			return null;
		}

		$today = vireo_offline_day( (string) $config['timezone'], $now );
		if ( '' === $today ) {
			return null;
		}
		$salt = 'vireo_visitor_salt_';
		if ( ! is_string( $config['options'][ $salt . $today ] ?? null ) || '' === $config['options'][ $salt . $today ] ) {
			vireo_offline_drop_if_outdated( $file, $config, $today );
			return null;
		}
		$yesterday = $salt . vireo_offline_day( (string) $config['timezone'], $now, -1 );
		if ( ! array_key_exists( $yesterday, $config['options'] ) && ! in_array( $yesterday, $config['absent'], true ) ) {
			return null;
		}
		$oldest = (string) ( $config['options']['vireo_salt_oldest'] ?? '' );
		if ( '' !== $oldest && $oldest < vireo_offline_day( (string) $config['timezone'], $now, -1 ) ) {
			return null;
		}

		return $config;
	}

	/**
	 * Delete a copy whose salts all belong to days that have passed. The
	 * database drops a day's salt once it leaves the window so that day's
	 * hashes cannot be recomputed, and a copy left behind by a site whose
	 * cron stopped should not keep it either.
	 *
	 * @param array<string,mixed> $config
	 */
	function vireo_offline_drop_if_outdated( string $file, array $config, string $today ): void {
		foreach ( array_keys( $config['options'] ) as $name ) {
			if ( 0 === strpos( (string) $name, 'vireo_visitor_salt_' ) && substr( (string) $name, 19 ) >= $today ) {
				return;
			}
		}
		@unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,Generic.PHP.NoSilencedErrors.Discouraged -- no WordPress here; another request may have removed it first
	}

	/**
	 * Whether a request is one the copy can answer at all. Connected sites,
	 * orders and the AI scan's requests read options and transients this copy
	 * does not hold. Test pings check the database path, which is the one that
	 * has to keep working when the copy is missing.
	 *
	 * @param array<string,mixed> $server
	 * @param array<string,mixed> $get
	 * @param array<string,mixed> $post
	 */
	function vireo_offline_request_ok( array $server, array $get, array $post ): bool {
		if ( isset( $get['vireo_db'] ) ) {
			return false;
		}
		foreach ( [ 'site', 'test' ] as $key ) {
			if ( isset( $get[ $key ] ) || isset( $post[ $key ] ) ) {
				return false;
			}
		}
		$kind = (string) ( $post['kind'] ?? ( $get['kind'] ?? '' ) );
		if ( 'order' === $kind ) {
			return false;
		}
		return ! isset( $server['HTTP_X_VIREO_SCAN'] );
	}

	/**
	 * Record the hit from the copy and exit, or return having defined nothing
	 * WordPress defines, so endpoint.php can load it as before.
	 */
	function vireo_offline_collect( string $plugin_dir ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended -- public tracker beacon; only key presence is read here
		if ( ! vireo_offline_request_ok( $_SERVER, $_GET, $_POST ) ) {
			return;
		}
		$config = vireo_offline_usable_config( $plugin_dir, time() );
		if ( null === $config ) {
			return;
		}

		$GLOBALS['vireo_offline_config'] = $config;
		define( 'ABSPATH', (string) $config['abspath'] );
		defined( 'VIREO_DIR' ) || define( 'VIREO_DIR', rtrim( $plugin_dir, '/\\' ) . '/' );
		defined( 'MINUTE_IN_SECONDS' ) || define( 'MINUTE_IN_SECONDS', 60 );
		defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );
		defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );

		require_once __DIR__ . '/va-offline-shims.php';
		foreach ( [ 'va-filters', 'va-tz', 'va-goals-match', 'class-bot-filter', 'class-headless', 'class-sites', 'class-salt-manager', 'class-collector', 'class-geo-lookup', 'class-datacenter-ranges' ] as $name ) {
			require_once __DIR__ . '/' . $name . '.php';
		}
		require_once dirname( __DIR__ ) . '/vireo-analytics-collect.php';

		try {
			vireo_collect_request();
		} catch ( Throwable $e ) {
			vireo_offline_recover();
		}
		exit;
	}

	/**
	 * Something the copy could not answer came up after the stand-ins were
	 * defined. Before anything reached the buffer, send the beacon back to
	 * endpoint.php with vireo_db=1 so the database path records it; a 307
	 * keeps the method and body, and sendBeacon, fetch and an image all
	 * follow it. After a write, the hit is already counted, and sending it
	 * again would count it twice.
	 */
	function vireo_offline_recover(): void {
		if ( \VireoAnalytics\Collector::has_written() ) {
			http_response_code( 204 );
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public tracker beacon; the query is re-encoded, never echoed raw
		$location = vireo_offline_handback_location( $GLOBALS['vireo_offline_config'], (array) $_GET );
		header_remove( 'Content-Type' );
		http_response_code( '' === $location ? 500 : 307 );
		header( 'Cache-Control: no-store' );
		if ( '' !== $location ) {
			header( 'Location: ' . $location );
		}
		\VireoAnalytics\Headless::send_cors_headers();
	}

endif;
