<?php

namespace VireoAnalytics\Importers;

defined( 'ABSPATH' ) || exit;

/**
 * Import history from Fathom Analytics through its API.
 *
 * Reports come from GET /v1/aggregations with date_grouping=day, grouped by
 * one field at a time: pathname, referrer_hostname, country_code, and
 * browser with operating system and device type. A token with read access to
 * the site is all it needs. Fathom caps a grouped report at 1000 rows and has
 * no paging, so a window that fills the cap is split in half and asked again,
 * and a single day that fills it is asked an hour at a time.
 */
final class Fathom_Importer extends Api_Importer {

	private const API_URL = 'https://api.usefathom.com/v1/aggregations';

	private const ROW_CAP = 1000;

	public function slug(): string {
		return 'fathom';
	}

	public function name(): string {
		return __( 'Fathom Analytics', 'vireo-analytics' );
	}

	public function normalize_target( string $raw ): string {
		return strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $raw ) );
	}

	public function target_error(): string {
		return __( 'Enter the Fathom site ID.', 'vireo-analytics' );
	}

	/**
	 * Every day Fathom has up to $last, as one report,
	 * so the first day with views is the first row with any.
	 *
	 * @return string|\WP_Error
	 */
	public function first_day( string $key, string $target, string $last ) {
		$rows = $this->aggregate( $key, $target, '', $last, [ 'pageviews' ], [] );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		return self::first_viewed_day( $rows );
	}

	/**
	 * @param array<int, array<string,string>> $rows
	 */
	public static function first_viewed_day( array $rows ): string {
		$first = '';
		foreach ( $rows as $row ) {
			$date = self::row_date( $row );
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
		$data = [];

		$rows = $this->aggregate( $key, $target, $from, $to, [ 'pageviews', 'uniques' ], [] );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		foreach ( $rows as $row ) {
			$date = self::row_date( $row );
			if ( '' !== $date ) {
				$data['site'][ $date ] = [ (int) ( $row['pageviews'] ?? 0 ), (int) ( $row['uniques'] ?? 0 ) ];
			}
		}

		$reports = [
			'pages'     => [ 'pathname' ],
			'referrers' => [ 'referrer_hostname' ],
			'countries' => [ 'country_code' ],
			'devices'   => [ 'browser', 'operating_system', 'device_type' ],
		];
		foreach ( $reports as $kind => $fields ) {
			$rows = $this->aggregate( $key, $target, $from, $to, [ 'pageviews', 'uniques' ], $fields );
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}

			$bucket = [];
			foreach ( $rows as $row ) {
				$date = self::row_date( $row );
				if ( '' === $date ) {
					continue;
				}
				$pageviews = (int) ( $row['pageviews'] ?? 0 );
				$visitors  = (int) ( $row['uniques'] ?? 0 );

				switch ( $kind ) {
					case 'pages':
						$path = self::clean_path( (string) ( $row['pathname'] ?? '' ) );
						if ( '' !== $path ) {
							self::add_count( $bucket, $date, $path, $pageviews, $visitors );
						}
						break;
					case 'referrers':
						$host = self::referrer_host( (string) ( $row['referrer_hostname'] ?? '' ), $self );
						if ( '' !== $host ) {
							self::add_count( $bucket, $date, $host, $pageviews, $visitors );
						}
						break;
					case 'countries':
						$code = self::country_code( (string) ( $row['country_code'] ?? '' ) );
						if ( '' !== $code ) {
							self::add_count( $bucket, $date, $code, $pageviews, $visitors );
						}
						break;
					case 'devices':
						$bucket[ $date ][] = [
							'browser'   => $row['browser'] ?? '',
							'os'        => $row['operating_system'] ?? '',
							'device'    => $row['device_type'] ?? '',
							'pageviews' => $pageviews,
							'visitors'  => $visitors,
						];
						break;
				}
			}

			if ( 'devices' === $kind ) {
				foreach ( $bucket as $date => $raw ) {
					$data['devices'][ $date ] = self::tech_rows( $date, $raw );
				}
			} else {
				$data[ $kind ] = $bucket;
			}
		}

		return $data;
	}

	/**
	 * Fathom names the day column of a date-grouped report, and the docs
	 * don't show an example, so both of its likely names are read.
	 *
	 * @param array<string,mixed> $row
	 */
	private static function row_date( array $row ): string {
		return self::valid_date( (string) ( $row['date'] ?? $row['timestamp'] ?? '' ) );
	}

	/**
	 * One daily report. A grouped report that comes back full is split into
	 * halves and fetched again, down to a single day, and a single day that is
	 * still full is fetched an hour at a time to find pages the day's top rows left out. An hour that is full too stops
	 * the import, so a cut-off report is never written as a complete day.
	 *
	 * @param string[] $aggregates
	 * @param string[] $fields
	 * @return array<int, array<string,string>>|\WP_Error
	 */
	private function aggregate( string $key, string $site, string $from, string $to, array $aggregates, array $fields ) {
		$body = $this->report( $key, $site, 'day', '' !== $from ? $from . ' 00:00:00' : '', $to . ' 23:59:59', $aggregates, $fields );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		if ( [] === $fields || count( $body ) < self::ROW_CAP || '' === $from ) {
			return $body;
		}

		if ( $from >= $to ) {
			// The day-level answer is the top rows by pageviews with exact
			// daily visitors, so it stays the source for those pages. The
			// hours only fill in pages it left out, where visitors summed
			// across hours can't exceed the page's pageviews.
			$seen = [];
			foreach ( $body as $row ) {
				$seen[ self::row_key( $row, $fields ) ] = true;
			}
			$extra = [];
			for ( $hour = 0; $hour < 24; $hour++ ) {
				$h    = sprintf( '%02d', $hour );
				$part = $this->report( $key, $site, 'hour', "$from $h:00:00", "$from $h:59:59", $aggregates, $fields );
				if ( is_wp_error( $part ) ) {
					return $part;
				}
				if ( count( $part ) >= self::ROW_CAP ) {
					return new \WP_Error( 'vireo_fathom_cap', __( 'Fathom Analytics has too many rows for one hour of this site to bring across in full. Nothing from this stretch was imported.', 'vireo-analytics' ) );
				}
				foreach ( $part as $row ) {
					$id = self::row_key( $row, $fields );
					if ( isset( $seen[ $id ] ) ) {
						continue;
					}
					if ( ! isset( $extra[ $id ] ) ) {
						$extra[ $id ]              = $row;
						$extra[ $id ]['pageviews'] = 0;
						$extra[ $id ]['uniques']   = 0;
					}
					$extra[ $id ]['pageviews'] += (int) ( $row['pageviews'] ?? 0 );
					$extra[ $id ]['uniques']   += (int) ( $row['uniques'] ?? 0 );
				}
			}
			foreach ( $extra as $row ) {
				$row['uniques'] = (string) min( $row['uniques'], $row['pageviews'] );
				$row['pageviews'] = (string) $row['pageviews'];
				$body[]         = $row;
			}
			return $body;
		}

		$middle = gmdate( 'Y-m-d', (int) strtotime( $from . ' UTC' ) + (int) floor( ( strtotime( $to . ' UTC' ) - strtotime( $from . ' UTC' ) ) / 2 / DAY_IN_SECONDS ) * DAY_IN_SECONDS );
		$first  = $this->aggregate( $key, $site, $from, $middle, $aggregates, $fields );
		if ( is_wp_error( $first ) ) {
			return $first;
		}
		$second = $this->aggregate( $key, $site, gmdate( 'Y-m-d', (int) strtotime( $middle . ' +1 day UTC' ) ), $to, $aggregates, $fields );
		if ( is_wp_error( $second ) ) {
			return $second;
		}
		return array_merge( $first, $second );
	}

	/**
	 * @param array<string,mixed> $row
	 * @param string[]            $fields
	 */
	private static function row_key( array $row, array $fields ): string {
		$parts = [];
		foreach ( $fields as $field ) {
			$parts[] = (string) ( $row[ $field ] ?? '' );
		}
		return implode( "\0", $parts );
	}

	/**
	 * One request to the aggregations endpoint.
	 *
	 * @param string[] $aggregates
	 * @param string[] $fields
	 * @return array<int, array<string,string>>|\WP_Error
	 */
	private function report( string $key, string $site, string $grouping, string $date_from, string $date_to, array $aggregates, array $fields ) {
		$query = [
			'entity'        => 'pageview',
			'entity_id'     => $site,
			'aggregates'    => implode( ',', $aggregates ),
			'date_grouping' => $grouping,
			'date_to'       => $date_to,
		];
		if ( '' !== $date_from ) {
			$query['date_from'] = $date_from;
		}
		if ( [] !== $fields ) {
			$query['field_grouping'] = implode( ',', $fields );
			$query['sort_by']        = 'pageviews:desc';
			$query['limit']          = self::ROW_CAP;
		}

		$result = $this->get_json(
			add_query_arg( $query, self::API_URL ),
			[
				'Authorization' => 'Bearer ' . $key,
				'Accept'        => 'application/json',
			]
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		[ $code, $body ] = $result;

		if ( 200 !== $code ) {
			return new \WP_Error( 'vireo_fathom_api', self::error_message( $code, $body ) );
		}
		if ( ! is_array( $body ) ) {
			return new \WP_Error( 'vireo_fathom_parse', __( 'Fathom Analytics returned a response this import could not read.', 'vireo-analytics' ) );
		}
		if ( [] !== $body && '' === self::row_date( (array) reset( $body ) ) ) {
			return new \WP_Error( 'vireo_fathom_parse', __( 'Fathom Analytics returned days in a form this import does not recognise.', 'vireo-analytics' ) );
		}
		return $body;
	}

	/**
	 * @param mixed $body
	 */
	private static function error_message( int $code, $body ): string {
		if ( 401 === $code || 403 === $code ) {
			return __( 'Fathom Analytics refused the API key. Check it can read this site.', 'vireo-analytics' );
		}
		if ( 404 === $code ) {
			return __( 'Fathom Analytics could not find that site ID.', 'vireo-analytics' );
		}
		$detail = is_array( $body ) ? (string) ( $body['error'] ?? '' ) : '';
		if ( '' !== $detail ) {
			return $detail;
		}
		return sprintf(
			/* translators: %d: HTTP status code */
			__( 'Fathom Analytics returned an unexpected response (HTTP %d).', 'vireo-analytics' ),
			$code
		);
	}
}
