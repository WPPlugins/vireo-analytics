<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * Settings → Import & export → Reset statistics.
 *
 * Empties every table that holds recorded traffic, for the main site and each
 * connected one, then runs the schema again so a table a failed upgrade
 * skipped comes back. Chart notes, the geo lookup cache and the settings are
 * kept: they are not statistics. Buffered visits that have not been rolled up
 * yet go too, or the next flush would put some of the numbers back.
 *
 * Needs the manage_options capability, a nonce and the word typed out, since
 * nothing here can be undone short of restoring a backup. Add-ons that keep
 * their own tables listen on `vireo_statistics_reset`.
 */
final class Reset {

	public const ACTION = 'vireo_reset_statistics';

	public const CONFIRM_WORD = 'RESET';

	/** Tables that are not statistics, by short name. */
	private const KEEP = [ 'annotations', 'ip_cache' ];

	/** Transient prefixes that hold figures derived from the tables. */
	private const CACHE_PREFIXES = [ 'vireo_dash_', 'vireo_pop_', 'vireo_views_', 'vireo_count_', 'vireo_pending_', 'vireo_first_day_', 'vireo_public_' ];

	public static function boot(): void {
		add_action( 'admin_post_' . self::ACTION, [ self::class, 'handle' ] );
	}

	/**
	 * Short names of the tables a reset empties.
	 *
	 * @return string[]
	 */
	public static function tables(): array {
		return array_values( array_diff( array_keys( Installer::table_definitions() ), self::KEEP ) );
	}

	/** The typed confirmation: the word, any case, with stray whitespace allowed. */
	public static function confirmed( string $typed ): bool {
		return strtoupper( trim( $typed ) ) === self::CONFIRM_WORD;
	}

	public static function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}
		check_admin_referer( self::ACTION );

		$typed = isset( $_POST['vireo_reset_confirm'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['vireo_reset_confirm'] ) ) : '';
		if ( ! self::confirmed( $typed ) ) {
			wp_safe_redirect( Settings::url( 'data', [ 'vireo_reset' => 'mismatch' ] ) . '#vireo-reset' );
			exit;
		}

		self::run();

		wp_safe_redirect( Settings::url( 'data', [ 'vireo_reset' => 'done' ] ) . '#vireo-reset' );
		exit;
	}

	/** Empty the tables, drop what was derived from them and rebuild the schema. */
	public static function run(): void {
		global $wpdb;

		$site_ids = array_merge( [ Sites::MAIN ], Aggregator::site_ids() );

		foreach ( $site_ids as $site_id ) {
			foreach ( self::tables() as $name ) {
				if ( Sites::MAIN !== $site_id && ! in_array( $name, Sites::PER_SITE, true ) ) {
					continue;
				}
				$table = Sites::table( $name, $site_id );
				if ( ! Aggregator::table_ready( $table ) ) {
					continue;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- the point of this action
				$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table ) );
			}

			Sites::switch_to( $site_id );
			try {
				foreach ( Collector::live_buffers() as $buffer ) {
					wp_delete_file( $buffer );
				}
			} finally {
				Sites::restore();
			}

			Installer::create_tables( $site_id );
		}

		delete_option( Realtime::OPTION );
		delete_option( Import_History::OPTION );
		delete_option( Installer::TRACKING_SINCE_OPTION );
		delete_option( Aggregator::STALL_OPTION );
		Installer::backfill_tracking_since( true );

		self::clear_caches();

		/**
		 * Fires after Vireo has emptied its own tables, for add-ons to do the same.
		 */
		do_action( 'vireo_statistics_reset' );
	}

	public static function clear_caches(): void {
		global $wpdb;

		foreach ( self::CACHE_PREFIXES as $prefix ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- transients derived from the tables just emptied
			$wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
					$wpdb->options,
					$wpdb->esc_like( '_transient_' . $prefix ) . '%',
					$wpdb->esc_like( '_transient_timeout_' . $prefix ) . '%'
				)
			);
		}
		Popular_Posts::bump_generation();
		wp_cache_flush();
	}
}
