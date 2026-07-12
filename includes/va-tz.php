<?php
/**
 * Time-zone helpers.
 *
 * Rule: store UTC, display site-TZ.
 * - Storage always uses UTC (`time()`, `gmdate('Y-m-d', ...)`).
 * - Display always routes through `wp_date()` so the site's configured
 *   timezone is respected.
 *
 * Loaded early so every class file can rely on these helpers.
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'vireo_display_date' ) ) {
	/**
	 * Format a UTC epoch for display in the site's timezone.
	 */
	function vireo_display_date( int $ts, string $format = 'M j, Y' ): string {
		return wp_date( $format, $ts );
	}
}

if ( ! function_exists( 'vireo_utc_date' ) ) {
	/**
	 * UTC "Y-m-d" bucket key for the given epoch (default: now). All daily
	 * storage tables are bucketed against this to keep joins aligned.
	 */
	function vireo_utc_date( ?int $ts = null ): string {
		return gmdate( 'Y-m-d', $ts ?? time() );
	}
}

if ( ! function_exists( 'vireo_site_date' ) ) {
	/**
	 * Site-TZ "Y-m-d" bucket key. Use for comparisons the user interprets in
	 * local time (e.g. "today" in the spike detector).
	 */
	function vireo_site_date( ?int $ts = null ): string {
		return wp_date( 'Y-m-d', $ts ?? time() );
	}
}
