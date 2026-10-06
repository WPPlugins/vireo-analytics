<?php
namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * Answers a MainWP dashboard that runs the Vireo Analytics for MainWP add-on.
 *
 * Nothing here is reachable over HTTP on its own. Both filters fire inside
 * MainWP Child's request handler, after it has verified the dashboard's RSA
 * signature and logged in the connected administrator, so the add-on never
 * needs a route of its own and this plugin never has to check a signature.
 *
 * Two hooks, two shapes of the same data:
 *
 * - `mainwp_site_sync_others_data` runs on every sync. When the dashboard
 *   flags `vireo` in its request, the last 7 and 30 days go back with the
 *   sync payload, which is what the dashboard's overview widget shows.
 * - `mainwp_child_extra_execution` serves an on-demand range, used by the
 *   per-site page and by Pro Reports tokens.
 *
 * Only aggregates leave the site: totals, the top pages and the top
 * referrers for the range. Nothing per visitor is ever included.
 */
final class MainWP {
	/** Bump when the payload shape changes; the add-on refuses older ones. */
	public const API = 1;

	public const MAX_SPAN_DAYS = 400;
	public const MAX_LIMIT     = 50;

	public static function boot(): void {
		add_filter( 'mainwp_site_sync_others_data', [ self::class, 'sync_others_data' ], 10, 2 );
		add_filter( 'mainwp_child_extra_execution', [ self::class, 'extra_execution' ], 10, 2 );
	}

	/**
	 * The site owner's say. Administrators always hold the capability;
	 * `vireo_mainwp_enabled` lets a site opt out of reporting to its
	 * dashboard with a one-line filter.
	 */
	public static function allowed(): bool {
		if ( ! apply_filters( 'vireo_mainwp_enabled', true ) ) {
			return false;
		}
		return current_user_can( Roles::CAPABILITY );
	}

	public static function sync_others_data( $information, $data ): array {
		if ( ! is_array( $information ) ) {
			$information = [];
		}
		if ( ! is_array( $data ) || empty( $data['vireo'] ) ) {
			return $information;
		}
		if ( ! self::allowed() ) {
			$information['vireo'] = self::envelope( [ 'denied' => true ] );
			return $information;
		}
		$information['vireo'] = self::envelope( [
			'ranges' => [
				'7'  => self::report_for_days( 7, 5 ),
				'30' => self::report_for_days( 30, 5 ),
			],
		] );
		return $information;
	}

	public static function extra_execution( $information, $post ) {
		if ( ! is_array( $post ) || 'stats' !== ( $post['vireo_action'] ?? '' ) ) {
			return $information;
		}
		if ( ! is_array( $information ) ) {
			$information = [];
		}

		$days  = (int) ( $post['vireo_days'] ?? 0 );
		$start = is_string( $post['vireo_start'] ?? null ) ? $post['vireo_start'] : '';
		$end   = is_string( $post['vireo_end'] ?? null ) ? $post['vireo_end'] : '';
		$limit = self::clamp_limit( $post['vireo_limit'] ?? 10 );

		if ( $days <= 0 && ! self::valid_range( $start, $end ) ) {
			$information['vireo'] = self::envelope( [ 'error' => 'bad_range' ] );
			return $information;
		}
		if ( ! self::allowed() ) {
			$information['vireo'] = self::envelope( [ 'denied' => true ] );
			return $information;
		}

		$report = $days > 0
			? self::report_for_days( min( $days, self::MAX_SPAN_DAYS ), $limit )
			: self::report( $start, $end, $limit );

		$information['vireo'] = self::envelope( [ 'report' => $report ] );
		return $information;
	}

	/**
	 * @param array<string,mixed> $body
	 * @return array<string,mixed>
	 */
	public static function envelope( array $body ): array {
		return [
			'api'       => self::API,
			'version'   => defined( 'VIREO_VERSION' ) ? VIREO_VERSION : '',
			'generated' => time(),
		] + $body;
	}

	public static function valid_range( string $start, string $end ): bool {
		$re = '/^\d{4}-\d{2}-\d{2}$/';
		if ( ! preg_match( $re, $start ) || ! preg_match( $re, $end ) ) {
			return false;
		}
		$utc = new \DateTimeZone( 'UTC' );
		$s   = \DateTimeImmutable::createFromFormat( '!Y-m-d', $start, $utc );
		$e   = \DateTimeImmutable::createFromFormat( '!Y-m-d', $end, $utc );
		if ( ! $s || ! $e || $s->format( 'Y-m-d' ) !== $start || $e->format( 'Y-m-d' ) !== $end ) {
			return false;
		}
		if ( $e < $s ) {
			return false;
		}
		return (int) $s->diff( $e )->days < self::MAX_SPAN_DAYS;
	}

	public static function clamp_limit( $value ): int {
		$n = (int) $value;
		if ( $n < 1 ) {
			return 1;
		}
		return min( $n, self::MAX_LIMIT );
	}

	/**
	 * Today and the (days - 1) before it, in the site's timezone. Matches the
	 * dashboard's own "Last 7 days" preset so both screens agree.
	 *
	 * @return array{0:string,1:string}
	 */
	public static function days_range( int $days, ?\DateTimeImmutable $today = null ): array {
		$today = ( $today ?? new \DateTimeImmutable( 'now', wp_timezone() ) )->setTime( 0, 0, 0 );
		$days  = max( 1, $days );
		return [ $today->modify( '-' . ( $days - 1 ) . ' days' )->format( 'Y-m-d' ), $today->format( 'Y-m-d' ) ];
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function report_for_days( int $days, int $limit ): array {
		[ $start, $end ] = self::days_range( $days );
		return self::report( $start, $end, $limit );
	}

	/**
	 * Plain sums for the range and for the range of equal length before it.
	 * The prior period is deliberately unweighted, unlike the dashboard's
	 * compare chip, so the numbers match a direct query of the rollups.
	 *
	 * @return array<string,mixed>
	 */
	public static function report( string $start, string $end, int $limit ): array {
		$dashboard = Dashboard::instance();
		$hero      = $dashboard->get_hero_stats( $start, $end, false );

		[ $prior_start, $prior_end ] = Dashboard::compare_range( $start, $end );
		$prior                       = $dashboard->get_hero_stats( $prior_start, $prior_end, false );

		return [
			'start'     => $start,
			'end'       => $end,
			'pageviews' => (int) $hero['pageviews'],
			'visitors'  => (int) $hero['visitors'],
			'prior'     => [
				'start'     => $prior_start,
				'end'       => $prior_end,
				'pageviews' => (int) $prior['pageviews'],
				'visitors'  => (int) $prior['visitors'],
			],
			'pages'     => self::shape_pages( $dashboard->get_top_pages( $start, $end, $limit, false ) ),
			'referrers' => self::shape_referrers( $dashboard->get_top_referrers( $start, $end, $limit, false ) ),
		];
	}

	/**
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,array{path:string,title:string,url:string,pageviews:int,visitors:int}>
	 */
	public static function shape_pages( array $rows ): array {
		$out = [];
		foreach ( $rows as $r ) {
			$out[] = [
				'path'      => (string) ( $r['path'] ?? '' ),
				'title'     => (string) ( $r['title'] ?? '' ),
				'url'       => (string) ( $r['url'] ?? '' ),
				'pageviews' => (int) ( $r['pageviews'] ?? 0 ),
				'visitors'  => (int) ( $r['visitors'] ?? 0 ),
			];
		}
		return $out;
	}

	/**
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,array{host:string,pageviews:int,visitors:int}>
	 */
	public static function shape_referrers( array $rows ): array {
		$out = [];
		foreach ( $rows as $r ) {
			$out[] = [
				'host'      => (string) ( $r['host'] ?? '' ),
				'pageviews' => (int) ( $r['pageviews'] ?? 0 ),
				'visitors'  => (int) ( $r['visitors'] ?? 0 ),
			];
		}
		return $out;
	}
}
