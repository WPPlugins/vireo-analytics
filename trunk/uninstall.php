<?php
/**
 * Vireo Analytics uninstall handler.
 *
 * Drops all wp_va_* tables, deletes va_* options, removes the runtime data
 * directory under uploads, and sweeps any legacy artifacts left by older
 * versions of the plugin (the ABSPATH tracker shim and the in-plugin data
 * dir).
 *
 * Runs only when the user explicitly deletes the plugin via the WP UI.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Wrapped so the cleanup locals stay function-scoped rather than polluting the
 * global namespace.
 */
function vireo_uninstall(): void {
	global $wpdb;

	$tables = [
		'va_site_stats',
		'va_post_stats',
		'va_paths',
		'va_referrer_stats',
		'va_referrer_urls',
		'va_geo_stats',
		'va_device_stats',
		'va_ip_cache',
		'va_404_stats',
		'va_event_stats',
		'va_hour_stats',
		'va_post_referrer_stats',
		'va_visitor_seen',
		// Pro — Goals. Other Pro tables are dropped by their owners' unregister_tables().
		'va_goals',
		'va_goal_completions',
		// Pro — WooCommerce.
		'va_woo_orders',
		'va_woo_products',
		'va_woo_events',
	];

	foreach ( $tables as $table ) {
		$full = $wpdb->prefix . $table;
		// Table names are code-controlled; pass through %i for safety.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $full ) );
	}

	delete_option( 'vireo_settings' );
	delete_option( 'vireo_db_version' );
	// Holds a WordPress.com API key on installs that ran a Jetpack import.
	delete_option( 'vireo_jetpack_import_params' );
	delete_transient( 'vireo_jetpack_import_params' );
	delete_option( 'vireo_import_done_jetpack' );
	delete_option( 'vireo_import_done_koko' );
	delete_option( 'vireo_css_hash' );
	delete_option( 'vireo_last_aggregation_at' );
	delete_option( 'vireo_visitor_salt' );
	delete_option( 'vireo_pro_schema_version' );

	wp_clear_scheduled_hook( 'vireo_flush_buffer' );
	wp_clear_scheduled_hook( 'vireo_purge_ip_cache' );
	wp_clear_scheduled_hook( 'vireo_rotate_visitor_salt' );
	wp_clear_scheduled_hook( 'vireo_weekly_email' );
	wp_clear_scheduled_hook( 'vireo_purge_hour_stats' );
	wp_clear_scheduled_hook( 'vireo_purge_old_data' );
	wp_clear_scheduled_hook( 'vireo_woo_purge_events' );

	// Legacy: older plugin versions dropped a tracker shim at the WordPress root.
	$legacy_shim = rtrim( ABSPATH, '/\\' ) . '/vireo-analytics-collect.php';
	if ( is_file( $legacy_shim ) ) {
		wp_delete_file( $legacy_shim );
	}

	// Legacy: older plugin versions wrote runtime data inside the plugin folder.
	$legacy_data_dir = __DIR__ . '/data';
	if ( is_dir( $legacy_data_dir ) ) {
		foreach ( (array) glob( $legacy_data_dir . '/*' ) as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		rmdir( $legacy_data_dir );
	}

	// Runtime data directory (aggregator buffer files, hashed dashboard CSS).
	$uploads = wp_upload_dir( null, false );
	$data_dir = ( is_array( $uploads ) && empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) )
		? rtrim( (string) $uploads['basedir'], '/\\' ) . '/vireo-analytics'
		: '';
	if ( is_dir( $data_dir ) ) {
		// Recurse one level deep so subdirectories (e.g. css/, populated by
		// CSS_Hash) get swept before the final rmdir.
		foreach ( (array) glob( $data_dir . '/*' ) as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			} elseif ( is_dir( $file ) ) {
				foreach ( (array) glob( $file . '/*' ) as $nested ) {
					if ( is_file( $nested ) ) {
						wp_delete_file( $nested );
					}
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				rmdir( $file );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		rmdir( $data_dir );
	}

	// Pageview buffer directory (jsonl files queued for the aggregator).
	$buffer_base = ( is_array( $uploads ) && empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) )
		? rtrim( (string) $uploads['basedir'], '/\\' )
		: '';
	$buffer_dir = '' === $buffer_base ? '' : $buffer_base . '/vireo-analytics-buffer';
	if ( ! is_dir( $buffer_dir ) ) {
		// Older builds put the buffer at uploads/vireo-analytics — only sweep that
		// path if we already removed the data dir above (best-effort).
		$buffer_dir = '';
	}
	if ( '' !== $buffer_dir && is_dir( $buffer_dir ) ) {
		foreach ( (array) glob( $buffer_dir . '/*' ) as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		rmdir( $buffer_dir );
	}
}

vireo_uninstall();
