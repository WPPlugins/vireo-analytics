<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * The Search Console settings forms: save, sync now and disconnect, with the
 * notice each one leaves for the settings screen. Search_Console keeps the
 * connection, the sync and the reports.
 */
final class Search_Console_Admin {

	/** Where the flash message for the current user is parked between requests. */
	private static function flash_key(): string {
		return 'vireo_gsc_flash_' . get_current_user_id();
	}

	/**
	 * Hand the message over in a transient rather than in the URL.
	 *
	 * The text used to travel as a query argument and was rendered straight
	 * into an admin notice. It was escaped, so nothing executed, but anyone
	 * could still hand an administrator a link that put their words in a red
	 * box on the settings screen, which is a serviceable phishing primitive.
	 * A nonce would fix it; not putting attacker-reachable text in the URL at
	 * all fixes it better.
	 */
	private static function settings_redirect( string $notice, string $message = '' ): void {
		if ( '' !== $message ) {
			set_transient( self::flash_key(), $message, 60 );
		}

		wp_safe_redirect( Settings::url( 'integrations', [ 'vireo_gsc' => $notice ] ) . '#vireo-gsc' );
		exit;
	}

	/** Read and clear the flash message, if this user has one waiting. */
	public static function take_flash(): string {
		$message = get_transient( self::flash_key() );

		if ( ! is_string( $message ) || '' === $message ) {
			return '';
		}

		delete_transient( self::flash_key() );

		return $message;
	}

	private static function rejected_key_flash(): string {
		return 'vireo_gsc_rejected_key_' . get_current_user_id();
	}

	/** The key the user pasted that was turned down, so the box can show it again. */
	public static function take_rejected_key(): string {
		$key = get_transient( self::rejected_key_flash() );

		if ( ! is_string( $key ) || '' === $key ) {
			return '';
		}

		delete_transient( self::rejected_key_flash() );

		return $key;
	}

	private static function guard( string $nonce_action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), '', [ 'response' => 403 ] );
		}

		check_admin_referer( $nonce_action );
	}

	public static function handle_save(): void {
		self::guard( 'vireo_gsc_save' );

		// The key is JSON with newlines inside the private key, so it must not
		// go through sanitize_text_field(), which would flatten them and break
		// every signature. It is validated by being parsed instead.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard()
		$key = isset( $_POST['key_json'] ) ? trim( wp_unslash( (string) $_POST['key_json'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard()
		$site = isset( $_POST['site_url'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['site_url'] ) ) : '';

		$result = Search_Console::save_settings(
			[
				'key_json' => $key,
				'site_url' => $site,
			]
		);

		if ( is_wp_error( $result ) ) {
			// The pasted text holds a private key. A transient is a row in
			// wp_options unless an object cache keeps it in memory, so it is
			// only handed back to the box when it never reaches the database.
			if ( '' !== $key && wp_using_ext_object_cache() ) {
				set_transient( self::rejected_key_flash(), $key, 60 );
			}
			self::settings_redirect( 'error', $result->get_error_message() );
		}

		self::settings_redirect( 'saved' );
	}

	public static function handle_sync(): void {
		self::guard( 'vireo_gsc_sync' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard()
		$days = isset( $_POST['days'] ) ? absint( $_POST['days'] ) : 0;
		$days = $days > 0 ? min( 480, $days ) : Search_Console::REFRESH_DAYS;

		// The recent week inline, so the click has something to show for it,
		// and the rest in the background. Pulling all of it here outran the
		// request time limit on plenty of hosts.
		$result = Search_Console::sync( min( $days, Search_Console::REFRESH_DAYS ) );

		if ( is_wp_error( $result ) ) {
			self::settings_redirect( 'error', $result->get_error_message() );
		}

		if ( $days > Search_Console::REFRESH_DAYS ) {
			Search_Console::start_backfill( $days, Search_Console::REFRESH_DAYS );
		}

		self::settings_redirect( 'synced' );
	}

	public static function handle_disconnect(): void {
		self::guard( 'vireo_gsc_disconnect' );
		Search_Console::clear_settings();
		self::settings_redirect( 'disconnected' );
	}
}
