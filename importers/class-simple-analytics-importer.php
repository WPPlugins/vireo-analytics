<?php

namespace VireoAnalytics\Importers;

defined( 'ABSPATH' ) || exit;

/**
 * Import history from Simple Analytics through its Stats API.
 *
 * GET https://simpleanalytics.com/{hostname}.json returns totals for the
 * range it is given, so a window is fetched as a daily histogram first, and
 * then each day with views is asked for its pages, referrers, countries and
 * device types on its own. The API key goes in the Api-Key header; the Stats
 * API needs no user ID.
 */
final class Simple_Analytics_Importer extends Api_Importer {

	private const API_URL = 'https://simpleanalytics.com/%s.json';

	/** The year Simple Analytics started, so the first-day report covers all its history. */
	private const EARLIEST = '2018-01-01';

	/** Rows per report per day; the API's own maximum. */
	private const ROW_CAP = 1000;

	public function slug(): string {
		return 'simple-analytics';
	}

	public function name(): string {
		return __( 'Simple Analytics', 'vireo-analytics' );
	}

	public function normalize_target( string $raw ): string {
		$host = strtolower( trim( $raw ) );
		$host = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#', '', $host );
		$host = (string) preg_replace( '#[/?\#].*$#', '', $host );
		return 1 === preg_match( '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $host ) ? $host : '';
	}

	public function target_error(): string {
		return __( 'Enter the website as it appears in Simple Analytics, for example example.com.', 'vireo-analytics' );
	}

	/**
	 * @return string|\WP_Error
	 */
	public function first_day( string $key, string $target, string $last ) {
		$body = $this->stats( $key, $target, [ 'fields' => 'histogram', 'interval' => 'day', 'start' => self::EARLIEST, 'end' => $last ] );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		return self::first_viewed_day( (array) ( $body['histogram'] ?? [] ) );
	}

	/**
	 * @param array<int, array<string,mixed>> $histogram
	 */
	public static function first_viewed_day( array $histogram ): string {
		$first = '';
		foreach ( $histogram as $row ) {
			$date = self::valid_date( (string) ( $row['date'] ?? '' ) );
			if ( '' === $date || (int) ( $row['pageviews'] ?? 0 ) <= 0 ) {
				continue;
			}
			if ( '' === $first || $date < $first ) {
				$first = $date;
			}
		}
		return $first;
	}

	protected function fetch_window( string $key, string $target, string $from, string $to ) {
		$self = self::self_host();
		$data = [ 'site' => [], 'pages' => [], 'referrers' => [], 'countries' => [], 'devices' => [] ];

		$body = $this->stats( $key, $target, [ 'fields' => 'histogram', 'interval' => 'day', 'start' => $from, 'end' => $to ] );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$active = [];
		foreach ( (array) ( $body['histogram'] ?? [] ) as $row ) {
			$date = self::valid_date( (string) ( $row['date'] ?? '' ) );
			if ( '' === $date || $date < $from || $date > $to ) {
				continue;
			}
			$pageviews = (int) ( $row['pageviews'] ?? 0 );
			$visitors  = (int) ( $row['visitors'] ?? 0 );
			if ( $pageviews > 0 || $visitors > 0 ) {
				$data['site'][ $date ] = [ $pageviews, $visitors ];
				$active[]              = $date;
			}
		}

		foreach ( $active as $date ) {
			$day = $this->stats(
				$key,
				$target,
				[
					'fields' => 'pages,referrers,countries,device_types',
					'start'  => $date,
					'end'    => $date,
					'limit'  => self::ROW_CAP,
				]
			);
			if ( is_wp_error( $day ) ) {
				return $day;
			}
			foreach ( [ 'pages', 'referrers', 'countries', 'device_types' ] as $list ) {
				if ( count( (array) ( $day[ $list ] ?? [] ) ) >= self::ROW_CAP ) {
					return new \WP_Error( 'vireo_sa_cap', __( 'Simple Analytics has too many rows for one day of this site to bring across in full. Nothing from this stretch was imported.', 'vireo-analytics' ) );
				}
			}

			foreach ( (array) ( $day['pages'] ?? [] ) as $row ) {
				$path = self::clean_path( (string) ( $row['value'] ?? '' ) );
				if ( '' !== $path ) {
					self::add_count( $data['pages'], $date, $path, (int) ( $row['pageviews'] ?? 0 ), (int) ( $row['visitors'] ?? 0 ) );
				}
			}
			// Referrers arrive as a host or as a name ("google"). Vireo keys
			// them on host, so a name with no dot has nothing to store.
			foreach ( (array) ( $day['referrers'] ?? [] ) as $row ) {
				$host = self::referrer_host( (string) ( $row['value'] ?? '' ), $self );
				if ( '' !== $host ) {
					self::add_count( $data['referrers'], $date, $host, (int) ( $row['pageviews'] ?? 0 ), (int) ( $row['visitors'] ?? 0 ) );
				}
			}
			foreach ( (array) ( $day['countries'] ?? [] ) as $row ) {
				$code = self::country_code( (string) ( $row['value'] ?? '' ) );
				if ( '' !== $code ) {
					self::add_count( $data['countries'], $date, $code, (int) ( $row['pageviews'] ?? 0 ), (int) ( $row['visitors'] ?? 0 ) );
				}
			}
			// Device type is all Simple Analytics reports per day, so browser
			// and system are left blank for these days.
			$types = [];
			foreach ( (array) ( $day['device_types'] ?? [] ) as $row ) {
				self::add_count( $types, $date, self::device_label( (string) ( $row['value'] ?? '' ) ), (int) ( $row['pageviews'] ?? 0 ), (int) ( $row['visitors'] ?? 0 ) );
			}
			foreach ( $types[ $date ] ?? [] as $type => $counts ) {
				$data['devices'][ $date ][] = [ 'browser' => '', 'os' => '', 'device_type' => (string) $type, 'pageviews' => $counts[0], 'visitors' => $counts[1] ];
			}
		}

		return $data;
	}

	/**
	 * One Stats API call, decoded.
	 *
	 * @param array<string,string|int> $query
	 * @return array<string,mixed>|\WP_Error
	 */
	private function stats( string $key, string $hostname, array $query ) {
		$result = $this->get_json(
			add_query_arg( [ 'version' => 6, 'info' => 'false' ] + $query, sprintf( self::API_URL, rawurlencode( $hostname ) ) ),
			[
				'Api-Key' => $key,
				'Accept'  => 'application/json',
			]
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		[ $code, $body ] = $result;

		if ( 200 !== $code || ! is_array( $body ) || false === ( $body['ok'] ?? true ) ) {
			return new \WP_Error( 'vireo_simple_analytics_api', self::error_message( $code, $body ) );
		}
		return $body;
	}

	/**
	 * @param mixed $body
	 */
	private static function error_message( int $code, $body ): string {
		if ( 401 === $code || 403 === $code ) {
			return __( 'Simple Analytics refused the API key. Check it can read this website.', 'vireo-analytics' );
		}
		if ( 404 === $code ) {
			return __( 'Simple Analytics could not find that website.', 'vireo-analytics' );
		}
		$detail = is_array( $body ) ? (string) ( $body['error'] ?? '' ) : '';
		if ( '' !== $detail ) {
			return $detail;
		}
		return sprintf(
			/* translators: %d: HTTP status code */
			__( 'Simple Analytics returned an unexpected response (HTTP %d).', 'vireo-analytics' ),
			$code
		);
	}
}
