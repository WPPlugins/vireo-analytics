<?php
/**
 * Local-only seed for visual verification. Not shipped: build/.distignore excludes
 * it and it never gets committed. Run with:
 *   wp-env run cli wp eval-file wp-content/plugins/vireo-analytics/seed-dev.php <mode>
 * mode: "xx"  -> every visitor unresolved (reproduces a site with no MMDB)
 *       "geo" -> real country codes present
 */

global $wpdb;

$mode = $args[0] ?? 'xx';
$p    = $wpdb->prefix;

foreach ( [ 'site_stats', 'geo_stats', 'device_stats', 'referrer_stats', 'referrer_urls', 'post_stats', 'paths', '404_stats', 'event_stats' ] as $t ) {
	$wpdb->query( "TRUNCATE TABLE {$p}va_{$t}" ); // phpcs:ignore
}

// 60 days: the visible 30 plus the 30 it compares against. The prior half is
// deliberately busier so the prior-period mark has to sit ABOVE the current bars
// on most days -- that is the exact case the old filled ghost bar swallowed.
$today = new DateTimeImmutable( 'today' );
$rows  = 0;
for ( $i = 59; $i >= 0; $i-- ) {
	$d       = $today->modify( "-{$i} days" )->format( 'Y-m-d' );
	$is_prev = $i >= 30;
	$base    = $is_prev ? 520 : 300;
	$wave    = (int) round( sin( $i / 3.4 ) * 90 );
	$pv      = max( 40, $base + $wave + ( ( $i * 37 ) % 70 ) );
	$vis     = (int) round( $pv * 0.78 );

	$wpdb->replace( "{$p}va_site_stats", [ 'date' => $d, 'pageviews' => $pv, 'visitors' => $vis ] );

	if ( 'geo' === $mode ) {
		$split = [ 'US' => 0.34, 'GB' => 0.18, 'DE' => 0.12, 'ES' => 0.09, 'MT' => 0.05, 'IN' => 0.07, 'BR' => 0.04 ];
		foreach ( $split as $cc => $share ) {
			$wpdb->replace( "{$p}va_geo_stats", [
				'date' => $d, 'country_code' => $cc,
				'pageviews' => (int) round( $pv * $share ), 'visitors' => (int) round( $vis * $share ),
			] );
		}
		// A residual unresolved slice, as any real site has.
		$wpdb->replace( "{$p}va_geo_stats", [ 'date' => $d, 'country_code' => 'XX', 'pageviews' => (int) round( $pv * 0.11 ), 'visitors' => (int) round( $vis * 0.11 ) ] );
	} else {
		// No MMDB: everything lands as unknown. This is jeangalea.com today.
		$wpdb->replace( "{$p}va_geo_stats", [ 'date' => $d, 'country_code' => 'XX', 'pageviews' => $pv, 'visitors' => $vis ] );
	}

	foreach ( [ [ 'Chrome', 'Windows', 'desktop', 0.55 ], [ 'Safari', 'macOS', 'desktop', 0.2 ], [ 'Chrome', 'Android', 'mobile', 0.17 ], [ 'Safari', 'iOS', 'mobile', 0.08 ] ] as $dv ) {
		$wpdb->replace( "{$p}va_device_stats", [
			'date' => $d, 'browser' => $dv[0], 'os' => $dv[1], 'device_type' => $dv[2],
			'pageviews' => (int) round( $pv * $dv[3] ), 'visitors' => (int) round( $vis * $dv[3] ),
		] );
	}
	++$rows;
}

// Referrers.
foreach ( [ 'https://www.google.com/' => 0.42, 'https://duckduckgo.com/' => 0.11, 'https://news.ycombinator.com/' => 0.08, 'https://www.linkedin.com/' => 0.05 ] as $url => $share ) {
	$wpdb->replace( "{$p}va_referrer_urls", [ 'url' => $url ] );
	$uid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}va_referrer_urls WHERE url = %s", $url ) ); // phpcs:ignore
	for ( $i = 59; $i >= 0; $i-- ) {
		$d = $today->modify( "-{$i} days" )->format( 'Y-m-d' );
		$wpdb->replace( "{$p}va_referrer_stats", [ 'date' => $d, 'url_id' => $uid, 'pageviews' => (int) round( 300 * $share / 6 ), 'visitors' => (int) round( 240 * $share / 6 ) ] );
	}
}

// Top pages. Reuse whatever posts the install already has.
$post_ids = get_posts( [ 'numberposts' => 5, 'fields' => 'ids', 'post_status' => 'publish' ] );
foreach ( $post_ids as $n => $pid ) {
	$path = '/' . ( get_post_field( 'post_name', $pid ) ?: 'post-' . $pid ) . '/';
	$wpdb->replace( "{$p}va_paths", [ 'path' => $path ] );
	$path_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}va_paths WHERE path = %s", $path ) ); // phpcs:ignore
	for ( $i = 59; $i >= 0; $i-- ) {
		$d = $today->modify( "-{$i} days" )->format( 'Y-m-d' );
		$wpdb->replace( "{$p}va_post_stats", [
			'date' => $d, 'post_id' => $pid, 'path_id' => $path_id,
			'pageviews' => max( 3, 90 - ( $n * 15 ) - ( $i % 9 ) ), 'visitors' => max( 2, 70 - ( $n * 12 ) - ( $i % 7 ) ),
		] );
	}
}

// A few 404s.
foreach ( [ '/old-page/' => 40, '/feed/rss/' => 22, '/wp-login.php2' => 9 ] as $path => $hits ) {
	for ( $i = 40; $i >= 0; $i-- ) {
		$d = $today->modify( "-{$i} days" )->format( 'Y-m-d' );
		$wpdb->replace( "{$p}va_404_stats", [ 'date' => $d, 'path' => $path, 'referrer' => '', 'hits' => (int) round( $hits / 8 ) ] );
	}
}

// Events left empty on purpose: the overview's empty state is part of what we're looking at.

WP_CLI::success( "seeded {$rows} days, mode={$mode}" );
