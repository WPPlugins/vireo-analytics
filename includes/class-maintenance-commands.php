<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * WP-CLI maintenance commands: `wp vireo aggregate`, `prune` and `migrate`.
 *
 * Each runs the job the plugin's own cron runs, so a host without a working
 * wp-cron can call it from system cron. Registered one subcommand at a time
 * rather than as a class on `vireo`, because Pro's reporting commands
 * (revenue, traffic and the rest) own that registration.
 */
final class Maintenance_Commands {

	public static function boot(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}
		$commands = new self();
		foreach ( [ 'aggregate', 'prune', 'migrate' ] as $name ) {
			\WP_CLI::add_command( 'vireo ' . $name, [ $commands, $name ] );
		}
	}

	/**
	 * Fold the visits waiting in the buffer into the reports now.
	 *
	 * The same job the every-minute cron runs. Useful where wp-cron only fires
	 * every few minutes, or not at all.
	 *
	 * ## EXAMPLES
	 *
	 *     wp vireo aggregate
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc
	 */
	public function aggregate( $args, $assoc ): void {
		$before = count( Collector::live_buffers() );
		Aggregator::instance()->run();
		$left = count( Collector::live_buffers() );

		\WP_CLI::success( sprintf( 'Aggregated. Buffer files: %1$d before, %2$d after.', $before, $left ) );
	}

	/**
	 * Delete data older than the retention period set in Settings.
	 *
	 * The same job the daily cron runs. Nothing is deleted when retention is
	 * set to never purge.
	 *
	 * ## EXAMPLES
	 *
	 *     wp vireo prune
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc
	 */
	public function prune( $args, $assoc ): void {
		$days = (int) ( vireo_get_settings()['retention_days'] ?? 730 );
		Retention::instance()->run();

		if ( $days <= 0 ) {
			\WP_CLI::success( 'Retention is set to never purge, so nothing was deleted.' );
			return;
		}
		\WP_CLI::success( sprintf( 'Pruned data older than %d days.', $days ) );
	}

	/**
	 * Bring the database tables up to the version this release expects.
	 *
	 * Runs the same upgrade the dashboard runs on its first load after an
	 * update. With --force it also re-checks every table against the schema
	 * when the version already matches, which creates a table that went
	 * missing.
	 *
	 * ## OPTIONS
	 *
	 * [--force]
	 * : Re-check the tables even when the schema version is current.
	 *
	 * ## EXAMPLES
	 *
	 *     wp vireo migrate
	 *     wp vireo migrate --force
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc
	 */
	public function migrate( $args, $assoc ): void {
		$from   = (string) get_option( 'vireo_db_version', '' );
		$target = Installer::schema_version();

		if ( $from !== $target ) {
			Installer::maybe_upgrade();
			\WP_CLI::success( sprintf( 'Migrated the schema from %1$s to %2$s.', '' === $from ? 'none' : $from, $target ) );
			return;
		}

		if ( \WP_CLI\Utils\get_flag_value( $assoc, 'force', false ) ) {
			Installer::create_tables();
			foreach ( array_keys( Sites::all() ) as $site_id ) {
				Installer::create_tables( (int) $site_id );
			}
			\WP_CLI::success( sprintf( 'Schema %s was already current. Every table was checked.', $target ) );
			return;
		}

		\WP_CLI::success( sprintf( 'Schema %s is already current.', $target ) );
	}
}
