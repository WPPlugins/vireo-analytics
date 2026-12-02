<?php
/**
 * Loads a VireoAnalytics class from includes/ the first time something uses it.
 *
 * Every class used to be required on every request, front-end page views
 * included. Each context now boots only the classes it registers hooks for
 * (see vireo_boot_groups()), and anything else, a helper the dashboard calls
 * or a class Pro reaches for, loads here on first use.
 *
 * A class maps to includes/class-<name>.php: lower case, underscores to
 * hyphens, so Search_Console_Gap lives in class-search-console-gap.php. The
 * map below lists the names that don't follow that. Sub-namespaces (the
 * importers, the prefixed vendor code) have their own loaders.
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'vireo_class_file' ) ) {
	function vireo_class_file( string $class_name ): string {
		$prefix = 'VireoAnalytics\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return '';
		}
		$name = substr( $class_name, strlen( $prefix ) );
		if ( '' === $name || false !== strpos( $name, '\\' ) ) {
			return '';
		}

		$irregular = [
			'NotFound_Tracker' => '404-tracker',
			'Redirects_404'    => '404-redirects',
		];
		$slug = $irregular[ $name ] ?? str_replace( '_', '-', strtolower( $name ) );

		return __DIR__ . '/class-' . $slug . '.php';
	}
}

spl_autoload_register(
	static function ( string $class_name ): void {
		$path = vireo_class_file( $class_name );
		if ( '' !== $path && is_file( $path ) ) {
			require_once $path;
		}
	}
);
