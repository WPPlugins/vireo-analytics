<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * Prepares the runtime data directory at `wp-content/uploads/vireo-analytics/`.
 *
 * The directory holds only the aggregator's buffer files (serialized hit data,
 * never executable code). It lives in uploads so plugin updates don't wipe it.
 * On activation we create + harden the directory and sweep up artifacts from
 * older builds: the ABSPATH tracker shim and the compiled PHP files
 * (salt / exclusions / goals) earlier versions wrote here.
 */
final class Endpoint_Installer {

	/**
	 * Compiled PHP files written by older builds. Deleted on activation —
	 * the tracker now reads salt, exclusions and goals straight from the DB.
	 */
	private const LEGACY_FILES = [ 'va-salt.php', 'va-exclusions.php', 'va-goals.php' ];

	/**
	 * Create + harden the data directory and remove legacy artifacts.
	 * Idempotent — safe on every activation.
	 */
	public static function install(): bool {
		$dir = vireo_data_dir();
		if ( '' === $dir ) {
			return false;
		}
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) && ! is_dir( $dir ) ) {
			return false;
		}

		Salt_Manager::harden_directory( $dir );

		self::cleanup_legacy_shim();
		self::purge_legacy_files();

		return true;
	}

	/**
	 * Called on plugin deletion (via uninstall.php). Removes the runtime data
	 * dir and any leftover legacy artifacts.
	 */
	public static function uninstall(): void {
		self::cleanup_legacy_shim();

		$dir = vireo_data_dir();
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}

		foreach ( (array) glob( $dir . '/*' ) as $path ) {
			if ( is_file( $path ) ) {
				wp_delete_file( $path );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		rmdir( $dir );
	}

	/**
	 * Older versions of the plugin dropped a `vireo-analytics-collect.php` shim
	 * at the WordPress root for a hot-path tracker that bypassed wp-load.php.
	 * The shim is no longer used and existing copies are deleted on upgrade.
	 */
	public static function cleanup_legacy_shim(): void {
		$legacy = rtrim( ABSPATH, '/\\' ) . '/vireo-analytics-collect.php';
		if ( is_file( $legacy ) ) {
			wp_delete_file( $legacy );
		}
	}

	/**
	 * Delete the compiled salt / exclusions / goals PHP files written by older
	 * builds, from both the uploads data dir and the in-plugin `data/` dir.
	 * Best-effort, delete-only.
	 */
	private static function purge_legacy_files(): void {
		$dirs = [ vireo_data_dir(), rtrim( VIREO_DIR, '/\\' ) . '/data' ];
		foreach ( $dirs as $dir ) {
			if ( '' === $dir || ! is_dir( $dir ) ) {
				continue;
			}
			foreach ( self::LEGACY_FILES as $name ) {
				$file = rtrim( $dir, '/\\' ) . '/' . $name;
				if ( is_file( $file ) ) {
					wp_delete_file( $file );
				}
			}
		}
	}
}
