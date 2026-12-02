<?php
/**
 * Keeps the GeoLite2 Country database current from the site owner's own
 * MaxMind account.
 *
 * MaxMind's permalink download takes the account ID and license key as HTTP
 * Basic auth and answers with a redirect to a signed file URL. The published
 * SHA256 of the archive is read first: when it matches what is installed, the
 * archive isn't downloaded at all. Otherwise the archive is fetched, checked
 * against that SHA256, unpacked, and swapped in only if it opens as a valid
 * database. Any failure leaves the current database in place.
 */

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class MaxMind_Updater {

	public const CRON_HOOK = 'vireo_maxmind_update';
	public const OPTION    = 'vireo_maxmind_settings';
	public const STATE     = 'vireo_maxmind_state';

	private const BASE_URL = 'https://download.maxmind.com/geoip/databases/GeoLite2-Country/download';
	private const LOCK     = 'vireo_maxmind_lock';
	private const MMDB     = 'GeoLite2-Country.mmdb';

	/** Largest unpacked archive accepted. The real one is a few megabytes. */
	private const MAX_UNPACKED = 134217728;

	public static function boot(): void {
		add_action( self::CRON_HOOK, [ __CLASS__, 'run_scheduled' ] );
		add_action( 'admin_post_vireo_maxmind_save', [ __CLASS__, 'handle_save' ] );
		add_action( 'admin_post_vireo_maxmind_update', [ __CLASS__, 'handle_update' ] );
		add_action( 'admin_post_vireo_maxmind_remove', [ __CLASS__, 'handle_remove' ] );

		if ( is_admin() ) {
			add_action( 'admin_init', [ __CLASS__, 'ensure_scheduled' ] );
		}
	}

	// ---------------------------------------------------------------------
	//  Credentials
	// ---------------------------------------------------------------------

	/**
	 * @return array{account_id:string, license_key:string}
	 */
	public static function credentials(): array {
		$raw = get_option( self::OPTION, [] );
		return [
			'account_id'  => is_array( $raw ) ? (string) ( $raw['account_id'] ?? '' ) : '',
			'license_key' => is_array( $raw ) ? (string) ( $raw['license_key'] ?? '' ) : '',
		];
	}

	public static function configured(): bool {
		$c = self::credentials();
		return '' !== $c['account_id'] && '' !== $c['license_key'];
	}

	public static function account_id(): string {
		return self::credentials()['account_id'];
	}

	public static function valid_account_id( string $id ): bool {
		return 1 === preg_match( '/^[0-9]{1,12}$/', $id );
	}

	public static function valid_license_key( string $key ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_-]{16,100}$/', $key );
	}

	/**
	 * An empty license key keeps the saved one, so the settings page never has
	 * to send it back to the browser.
	 *
	 * @return true|\WP_Error
	 */
	public static function save_credentials( string $account_id, string $license_key ) {
		$account_id  = trim( $account_id );
		$license_key = trim( $license_key );

		if ( '' === $license_key ) {
			$license_key = self::credentials()['license_key'];
		}

		if ( ! self::valid_account_id( $account_id ) ) {
			return new \WP_Error( 'vireo_maxmind_account', __( 'The MaxMind account ID is a number, shown in your MaxMind account.', 'vireo-analytics' ) );
		}
		if ( ! self::valid_license_key( $license_key ) ) {
			return new \WP_Error( 'vireo_maxmind_key', __( 'The license key is a single line of letters, numbers, dashes and underscores. Copy it again from your MaxMind account.', 'vireo-analytics' ) );
		}

		// Not autoloaded: only the settings page and the daily update read it.
		update_option( self::OPTION, [ 'account_id' => $account_id, 'license_key' => $license_key ], false );

		return true;
	}

	public static function remove_credentials(): void {
		delete_option( self::OPTION );
		delete_option( self::STATE );
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * @return array{checked:int, error:string}
	 */
	public static function state(): array {
		$raw = get_option( self::STATE, [] );
		return [
			'checked' => is_array( $raw ) ? (int) ( $raw['checked'] ?? 0 ) : 0,
			'error'   => is_array( $raw ) ? (string) ( $raw['error'] ?? '' ) : '',
		];
	}

	// ---------------------------------------------------------------------
	//  Schedule
	// ---------------------------------------------------------------------

	public static function ensure_scheduled(): void {
		if ( self::configured() && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Daily. MaxMind publishes new GeoLite2 files several times a week and
	 * the licence asks for the current one to be used, so a day is the longest
	 * gap worth leaving. A day with nothing new costs one small request.
	 *
	 * A database the owner switched to DB-IP stays as it is.
	 */
	public static function run_scheduled(): void {
		if ( ! self::configured() ) {
			return;
		}

		$source = Geo_Lookup::db_source()['source'];
		if ( '' !== $source && 'maxmind' !== $source ) {
			return;
		}

		self::update();
	}

	// ---------------------------------------------------------------------
	//  Download
	// ---------------------------------------------------------------------

	/**
	 * @param bool $force Download even when the installed file is already the current release.
	 * @return string|\WP_Error 'installed' or 'current'.
	 */
	public static function update( bool $force = false ) {
		if ( ! self::configured() ) {
			return new \WP_Error( 'vireo_maxmind_unconfigured', __( 'Add your MaxMind account ID and license key first.', 'vireo-analytics' ) );
		}

		if ( get_transient( self::LOCK ) ) {
			return new \WP_Error( 'vireo_maxmind_busy', __( 'An update is already running. Try again in a few minutes.', 'vireo-analytics' ) );
		}
		set_transient( self::LOCK, 1, 10 * MINUTE_IN_SECONDS );

		$result = self::run( $force );

		delete_transient( self::LOCK );
		update_option(
			self::STATE,
			[
				'checked' => time(),
				'error'   => is_wp_error( $result ) ? $result->get_error_message() : '',
			],
			false
		);

		return $result;
	}

	/**
	 * @return string|\WP_Error
	 */
	private static function run( bool $force ) {
		$checksum_reply = self::fetch( 'tar.gz.sha256' );
		if ( is_wp_error( $checksum_reply ) ) {
			return $checksum_reply;
		}

		$expected = self::parse_checksum( $checksum_reply );
		if ( '' === $expected ) {
			return new \WP_Error( 'vireo_maxmind_checksum', __( 'MaxMind returned a checksum in a format Vireo could not read, so the current database was kept.', 'vireo-analytics' ) );
		}

		$installed = Geo_Lookup::db_source();
		if ( ! $force && 'maxmind' === $installed['source'] && $installed['sha256'] === $expected && Geo_Lookup::mmdb_exists() ) {
			return 'current';
		}

		$archive = self::fetch( 'tar.gz' );
		if ( is_wp_error( $archive ) ) {
			return $archive;
		}

		if ( ! hash_equals( $expected, hash( 'sha256', $archive ) ) ) {
			return new \WP_Error( 'vireo_maxmind_mismatch', __( 'The MaxMind download did not match its checksum, so the current database was kept.', 'vireo-analytics' ) );
		}

		$mmdb = self::extract_mmdb( $archive );
		if ( is_wp_error( $mmdb ) ) {
			return $mmdb;
		}

		$installed_ok = Geo_Lookup::install_database( $mmdb, 'maxmind', $expected );
		if ( is_wp_error( $installed_ok ) ) {
			return $installed_ok;
		}

		return 'installed';
	}

	/**
	 * One authenticated request to the permalink. MaxMind answers with a
	 * redirect to a signed storage URL; that second request goes out without
	 * the credentials, since the signature is all it needs and the key has no
	 * business reaching another host.
	 *
	 * @param string $suffix 'tar.gz' or 'tar.gz.sha256'.
	 * @return string|\WP_Error Response body.
	 */
	private static function fetch( string $suffix ) {
		$c   = self::credentials();
		$url = self::BASE_URL . '?suffix=' . rawurlencode( $suffix );

		$args = [
			'timeout'             => 120,
			'redirection'         => 0,
			'limit_response_size' => 67108864,
			'headers'             => [ 'Authorization' => 'Basic ' . base64_encode( $c['account_id'] . ':' . $c['license_key'] ) ], // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth header
		];

		$reply = wp_remote_get( $url, $args );

		// Up to two hops: MaxMind redirects once, and a second is allowed for.
		for ( $hop = 0; $hop < 2 && ! is_wp_error( $reply ) && in_array( (int) wp_remote_retrieve_response_code( $reply ), [ 301, 302, 303, 307, 308 ], true ); $hop++ ) {
			$location = (string) wp_remote_retrieve_header( $reply, 'location' );
			if ( 0 !== strpos( $location, 'https://' ) ) {
				return new \WP_Error( 'vireo_maxmind_redirect', __( 'MaxMind sent the download somewhere Vireo will not follow, so the current database was kept.', 'vireo-analytics' ) );
			}
			unset( $args['headers'] );
			$reply = wp_safe_remote_get( $location, $args );
		}

		if ( is_wp_error( $reply ) ) {
			return new \WP_Error( 'vireo_maxmind_http', sprintf( /* translators: %s: error detail */ __( 'Could not reach MaxMind: %s', 'vireo-analytics' ), $reply->get_error_message() ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $reply );
		if ( 200 === $code ) {
			$body = (string) wp_remote_retrieve_body( $reply );
			if ( '' === $body ) {
				return new \WP_Error( 'vireo_maxmind_empty', __( 'MaxMind returned an empty file, so the current database was kept.', 'vireo-analytics' ) );
			}
			return $body;
		}

		if ( 401 === $code || 403 === $code ) {
			return new \WP_Error( 'vireo_maxmind_auth', __( 'MaxMind did not accept the account ID and license key. Check them in your MaxMind account.', 'vireo-analytics' ) );
		}
		if ( 429 === $code ) {
			return new \WP_Error( 'vireo_maxmind_limit', __( 'MaxMind has reached its daily download limit for this account. Vireo will try again tomorrow.', 'vireo-analytics' ) );
		}

		return new \WP_Error( 'vireo_maxmind_status', sprintf( /* translators: %d: HTTP status code */ __( 'MaxMind answered with status %d, so the current database was kept.', 'vireo-analytics' ), $code ) );
	}

	/**
	 * The SHA256 file reads like `sha256sum` output: the hex digest, then the
	 * archive's file name.
	 */
	public static function parse_checksum( string $body ): string {
		if ( 1 === preg_match( '/^\s*([A-Fa-f0-9]{64})(?:\s|$)/', $body, $m ) ) {
			return strtolower( $m[1] );
		}
		return '';
	}

	/**
	 * Pull GeoLite2-Country.mmdb out of the tar.gz in memory. The archive is
	 * read entry by entry and nothing is written under any name from inside
	 * it, so a crafted path can't land anywhere.
	 *
	 * @return string|\WP_Error The .mmdb bytes.
	 */
	public static function extract_mmdb( string $targz ) {
		$tar = function_exists( 'gzdecode' ) ? @gzdecode( $targz, self::MAX_UNPACKED ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- checked below
		if ( false === $tar || '' === $tar ) {
			return new \WP_Error( 'vireo_maxmind_unpack', __( 'The MaxMind download could not be unpacked, so the current database was kept.', 'vireo-analytics' ) );
		}

		$len    = strlen( $tar );
		$offset = 0;
		while ( $offset + 512 <= $len ) {
			$header = substr( $tar, $offset, 512 );
			if ( '' === trim( $header, "\0" ) ) {
				break;
			}

			$name = rtrim( substr( $header, 0, 100 ), "\0" );
			$size = (int) octdec( trim( substr( $header, 124, 12 ), " \0" ) );
			$type = $header[156];
			$data = $offset + 512;

			if ( $size < 0 || $data + $size > $len ) {
				break;
			}

			if ( ( '0' === $type || "\0" === $type ) && self::MMDB === basename( $name ) ) {
				return substr( $tar, $data, $size );
			}

			$offset = $data + (int) ( 512 * ceil( $size / 512 ) );
		}

		return new \WP_Error( 'vireo_maxmind_missing', __( 'The MaxMind download did not contain the country database, so the current database was kept.', 'vireo-analytics' ) );
	}

	// ---------------------------------------------------------------------
	//  Settings screen handlers
	// ---------------------------------------------------------------------

	private static function guard( string $nonce_action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}
		check_admin_referer( $nonce_action );
	}

	/**
	 * Back to the Geo-location section. Success and failure use the same
	 * notices as the DB-IP button.
	 *
	 * @param string|\WP_Error $outcome 'installed', 'current', 'removed' or an error.
	 */
	private static function back( $outcome ): void {
		$redirect = Settings::url( 'tracking', [ '_vrn' => wp_create_nonce( 'vireo_geodb_result' ) ] );

		if ( is_wp_error( $outcome ) ) {
			set_transient( 'vireo_geodb_error', $outcome->get_error_message(), 60 );
			$flag = 'fail';
		} elseif ( 'current' === $outcome || 'removed' === $outcome ) {
			$flag = $outcome;
		} else {
			$flag = 'ok';
		}

		wp_safe_redirect( add_query_arg( 'vireo_geodb', $flag, $redirect ) . '#va-geo' );
		exit;
	}

	public static function handle_save(): void {
		self::guard( 'vireo_maxmind_save' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in guard()
		$account_id  = isset( $_POST['account_id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['account_id'] ) ) : '';
		$license_key = isset( $_POST['license_key'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['license_key'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$saved = self::save_credentials( $account_id, $license_key );
		if ( is_wp_error( $saved ) ) {
			self::back( $saved );
		}

		self::ensure_scheduled();
		self::back( self::update( true ) );
	}

	public static function handle_update(): void {
		self::guard( 'vireo_maxmind_update' );
		self::back( self::update() );
	}

	public static function handle_remove(): void {
		self::guard( 'vireo_maxmind_remove' );
		self::remove_credentials();
		self::back( 'removed' );
	}
}
