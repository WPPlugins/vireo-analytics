<?php

namespace VireoAnalytics\Importers;

defined( 'ABSPATH' ) || exit;

/**
 * Import history out of Cloudflare Web Analytics.
 *
 * Talks to the GraphQL Analytics API with an API token (Account Analytics:
 * Read), the account ID and the website. Pulls the same shapes
 * the rest of the plugin stores: daily visits and pageviews, pages, referrers,
 * countries, and browser, system and device.
 *
 * How far back the data goes, and how wide one query may be, depend on the
 * Cloudflare account, so the importer asks the API for the dataset's limits
 * (settings.notOlderThan and settings.maxDuration, both in seconds) and sizes
 * its windows from the answer. A window that comes back full is split in half
 * until every row fits, so nothing is cut at the page limit.
 *
 * Every write goes through Importer_Base, so a run is recorded in the ledger,
 * can be undone, and a rerun skips the days already brought in.
 */
final class Cloudflare_Importer extends Importer_Base {

	private const API_URL        = 'https://api.cloudflare.com/client/v4/graphql';
	private const PARAMS_OPTION  = 'vireo_cloudflare_import_params';
	private const REMOTE_TIMEOUT = 60;
	private const MAX_CHUNK_DAYS = 14;
	private const DEFAULT_TOTAL  = 31;

	/** Used only when Cloudflare doesn't report a limit. */
	private const FALLBACK_WINDOW_DAYS = 1;
	private const FALLBACK_PAGE_SIZE   = 1000;
	private const FALLBACK_BACK_DAYS   = 31;

	/** Cap on how many first-day probes one start may spend. */
	private const MAX_PROBES = 120;

	public function slug(): string {
		return 'cloudflare';
	}

	public function name(): string {
		return __( 'Cloudflare Web Analytics', 'vireo-analytics' );
	}

	public function is_available(): bool {
		return true;
	}

	public function carries(): string {
		return __( 'Daily visits and pageviews, pages, referrers, countries, browsers, systems and device types.', 'vireo-analytics' );
	}

	public function count_records(): int {
		$saved = $this->get_saved_params();
		$range = $this->parse_range( $saved['date_start'], $saved['date_end'] );
		if ( null === $range ) {
			return self::DEFAULT_TOTAL;
		}
		return $this->day_count( $range['start'], $range['end'] );
	}

	/**
	 * @param array{api_token?:string, account_id?:string, website?:string, date_start?:string, date_end?:string, window_days?:int, page_size?:int} $params
	 */
	public function save_params( array $params ): void {
		$existing = $this->get_saved_params();

		// An empty token means "keep the one already stored": the form never
		// renders it back.
		$token = isset( $params['api_token'] ) ? trim( (string) $params['api_token'] ) : '';
		if ( '' === $token ) {
			$token = $existing['api_token'];
		}

		update_option(
			self::PARAMS_OPTION,
			[
				'api_token'   => $token,
				'account_id'  => self::clean_id( (string) ( $params['account_id'] ?? $existing['account_id'] ) ),
				'website'     => self::normalize_host( (string) ( $params['website'] ?? $existing['website'] ) ),
				'date_start'  => (string) ( $params['date_start'] ?? $existing['date_start'] ),
				'date_end'    => (string) ( $params['date_end'] ?? $existing['date_end'] ),
				'window_days' => max( 1, (int) ( $params['window_days'] ?? $existing['window_days'] ) ),
				'page_size'   => max( 1, (int) ( $params['page_size'] ?? $existing['page_size'] ) ),
			],
			false
		);
	}

	/**
	 * @return array{api_token:string, account_id:string, website:string, date_start:string, date_end:string, window_days:int, page_size:int}
	 */
	public function get_saved_params(): array {
		$raw = (array) get_option( self::PARAMS_OPTION, [] );

		return [
			'api_token'   => (string) ( $raw['api_token'] ?? '' ),
			'account_id'  => (string) ( $raw['account_id'] ?? '' ),
			'website'     => (string) ( $raw['website'] ?? '' ),
			'date_start'  => (string) ( $raw['date_start'] ?? '' ),
			'date_end'    => (string) ( $raw['date_end'] ?? '' ),
			'window_days' => max( 1, (int) ( $raw['window_days'] ?? self::FALLBACK_WINDOW_DAYS ) ),
			'page_size'   => max( 1, (int) ( $raw['page_size'] ?? self::FALLBACK_PAGE_SIZE ) ),
		];
	}

	public function has_saved_token(): bool {
		return '' !== $this->get_saved_params()['api_token'];
	}

	public function clear_params(): void {
		delete_option( self::PARAMS_OPTION );
	}

	/** Account IDs are hex or alphanumeric; anything else is dropped. */
	public static function clean_id( string $raw ): string {
		return (string) preg_replace( '/[^A-Za-z0-9_-]/', '', trim( $raw ) );
	}

	/** A hostname as Cloudflare records it: lowercase, no scheme, www, port or path. */
	public static function normalize_host( string $raw ): string {
		$host = strtolower( trim( $raw ) );
		$host = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#', '', $host );
		$host = (string) preg_replace( '#[/?\#].*$#', '', $host );
		$host = (string) preg_replace( '/:\d*$/', '', $host );
		$host = (string) preg_replace( '/^www\./', '', $host );
		return (string) preg_replace( '/[^a-z0-9.-]/', '', $host );
	}

	/**
	 * What Cloudflare allows for this account's Web Analytics dataset, as the
	 * importer will use it.
	 *
	 * @return array{window_days:int, back_days:int, page_size:int}|\WP_Error
	 */
	public function limits( string $token, string $account ) {
		$query = sprintf(
			'query { viewer { accounts(filter: {accountTag: "%s"}) { settings { rumPageloadEventsAdaptiveGroups { enabled maxDuration maxPageSize notOlderThan } } } } }',
			self::clean_id( $account )
		);
		$data = $this->graphql( $token, $query );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$settings = $data['viewer']['accounts'][0]['settings']['rumPageloadEventsAdaptiveGroups'] ?? null;
		if ( ! is_array( $settings ) ) {
			return new \WP_Error( 'vireo_cloudflare_account', __( 'Cloudflare found no account with that ID for this token.', 'vireo-analytics' ) );
		}
		if ( array_key_exists( 'enabled', $settings ) && ! $settings['enabled'] ) {
			return new \WP_Error( 'vireo_cloudflare_disabled', __( 'Web Analytics data isn\'t available on this Cloudflare account.', 'vireo-analytics' ) );
		}

		return self::limits_from_settings( $settings );
	}

	/**
	 * @param array<string,mixed> $settings maxDuration and notOlderThan in seconds, maxPageSize in rows.
	 * @return array{window_days:int, back_days:int, page_size:int}
	 */
	public static function limits_from_settings( array $settings ): array {
		$max_duration = (int) ( $settings['maxDuration'] ?? 0 );
		$not_older    = (int) ( $settings['notOlderThan'] ?? 0 );
		$page         = (int) ( $settings['maxPageSize'] ?? 0 );

		return [
			'window_days' => $max_duration > 0 ? max( 1, (int) floor( $max_duration / DAY_IN_SECONDS ) ) : self::FALLBACK_WINDOW_DAYS,
			'back_days'   => $not_older > 0 ? max( 1, (int) floor( $not_older / DAY_IN_SECONDS ) ) : self::FALLBACK_BACK_DAYS,
			'page_size'   => $page > 0 ? $page : self::FALLBACK_PAGE_SIZE,
		];
	}

	/**
	 * Find the first day with views inside what the account lets us read, and
	 * the window and page size to import with.
	 *
	 * @return array{first:string, window_days:int, page_size:int}|\WP_Error 'first' is '' when there are no views.
	 */
	public function discover( string $token, string $account, string $site, string $end ) {
		$limits = $this->limits( $token, $account );
		if ( is_wp_error( $limits ) ) {
			return $limits;
		}

		$end_day = new \DateTimeImmutable( $end, new \DateTimeZone( 'UTC' ) );
		$oldest  = $end_day->modify( '-' . max( 0, $limits['back_days'] - 1 ) . ' days' );
		$cursor  = $oldest;
		$probes  = 0;
		$first   = '';

		while ( $cursor <= $end_day && $probes < self::MAX_PROBES ) {
			$to = $cursor->modify( '+' . ( $limits['window_days'] - 1 ) . ' days' );
			if ( $to > $end_day ) {
				$to = $end_day;
			}
			$rows = $this->fetch( $token, $account, $site, 'site', $cursor->format( 'Y-m-d' ), $to->format( 'Y-m-d' ), $limits['page_size'] );
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
			$first = self::first_viewed_day( $rows );
			if ( '' !== $first ) {
				break;
			}
			$cursor = $to->modify( '+1 day' );
			++$probes;
		}

		return [
			'first'       => $first,
			'window_days' => $limits['window_days'],
			'page_size'   => $limits['page_size'],
		];
	}

	/**
	 * @param array<int, array{dimensions:array<string,string>, count:int, visits:int}> $rows Site rows, one per date.
	 */
	public static function first_viewed_day( array $rows ): string {
		$first = '';
		foreach ( $rows as $row ) {
			$date = (string) ( $row['dimensions']['date'] ?? '' );
			if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || $row['count'] <= 0 ) {
				continue;
			}
			if ( '' === $first || $date < $first ) {
				$first = $date;
			}
		}
		return $first;
	}

	/**
	 * Pull one date window, newest first.
	 *
	 * @param array<string,mixed> $params
	 * @return array{done:bool,processed:int,total:int,next_offset:int,label:string,error?:string}
	 */
	public function import_chunk( array $params, int $offset, int $limit ): array {
		$saved = $this->get_saved_params();

		if ( '' === $saved['api_token'] || '' === $saved['account_id'] || '' === $saved['website'] ) {
			return $this->envelope_error( __( 'Add the API token, account ID and website first.', 'vireo-analytics' ) );
		}

		$range = $this->parse_range( $saved['date_start'], $saved['date_end'] );
		if ( null === $range ) {
			return $this->envelope_error( __( 'The date range is not valid.', 'vireo-analytics' ) );
		}

		$total = $this->day_count( $range['start'], $range['end'] );
		if ( $offset >= $total ) {
			return $this->envelope_done( $total );
		}

		$chunk_end   = $range['end']->modify( '-' . $offset . ' days' );
		$days        = min( min( self::MAX_CHUNK_DAYS, $saved['window_days'] ), $total - $offset );
		$chunk_start = $chunk_end->modify( '-' . ( $days - 1 ) . ' days' );
		$from        = $chunk_start->format( 'Y-m-d' );
		$to          = $chunk_end->format( 'Y-m-d' );

		$reports = [];
		foreach ( [ 'site', 'pages', 'referrers', 'countries', 'devices' ] as $report ) {
			$rows = $this->fetch( $saved['api_token'], $saved['account_id'], $saved['website'], $report, $from, $to, $saved['page_size'] );
			if ( is_wp_error( $rows ) ) {
				return $this->envelope_error( $rows->get_error_message() );
			}
			$reports[ $report ] = $rows;
		}
		foreach ( $reports as $report => $rows ) {
			$this->write_report( $report, $rows );
		}

		$next = $offset + $days;
		if ( $next >= $total ) {
			return $this->envelope_done( $total );
		}

		return [
			'done'        => false,
			'processed'   => $next,
			'total'       => $total,
			'next_offset' => $next,
			'label'       => sprintf(
				/* translators: 1: start date, 2: end date */
				__( 'Imported %1$s to %2$s', 'vireo-analytics' ),
				$from,
				$to
			),
		];
	}

	/**
	 * @param array<int, array{dimensions:array<string,string>, count:int, visits:int}> $rows
	 */
	private function write_report( string $report, array $rows ): void {
		switch ( $report ) {
			case 'site':
				foreach ( $rows as $row ) {
					$date = (string) $row['dimensions']['date'];
					$this->upsert_site_stats( $date, $row['visits'], $row['count'] );
				}
				break;

			case 'pages':
				$bulk = [];
				foreach ( self::page_rows( $rows ) as $r ) {
					$r['post_id'] = (int) url_to_postid( home_url( $r['path'] ) );
					$bulk[]       = $r;
				}
				$this->upsert_post_stats_bulk( $bulk );
				break;

			case 'referrers':
				$this->upsert_referrer_stats_bulk( self::referrer_rows( $rows, (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
				break;

			case 'countries':
				foreach ( self::country_rows( $rows ) as $r ) {
					$this->upsert_geo_stats( $r['date'], $r['code'], $r['visitors'], $r['pageviews'] );
				}
				break;

			case 'devices':
				foreach ( self::device_rows( $rows ) as $r ) {
					$this->upsert_device_stats(
						$r['date'],
						$r['browser'],
						$r['os'],
						$r['device_type'],
						$r['visitors'],
						$r['pageviews']
					);
				}
				break;
		}
	}

	/**
	 * @param array<int, array{dimensions:array<string,string>, count:int, visits:int}> $rows
	 * @return array<int, array{date:string,path:string,pageviews:int,visitors:int}>
	 */
	public static function page_rows( array $rows ): array {
		$out = [];
		foreach ( $rows as $row ) {
			$path = self::normalize_path( (string) ( $row['dimensions']['requestPath'] ?? '' ) );
			if ( '' === $path ) {
				continue;
			}
			$out[] = [
				'date'      => (string) $row['dimensions']['date'],
				'path'      => $path,
				'pageviews' => $row['count'],
				'visitors'  => $row['visits'],
			];
		}
		return self::merge_rows( $out, [ 'date', 'path' ], [ 'pageviews', 'visitors' ] );
	}

	/**
	 * @param array<int, array{dimensions:array<string,string>, count:int, visits:int}> $rows
	 * @return array<int, array{date:string,host:string,pageviews:int,visitors:int}>
	 */
	public static function referrer_rows( array $rows, string $self_host ): array {
		$out = [];
		foreach ( $rows as $row ) {
			$host = self::referrer_host( (string) ( $row['dimensions']['refererHost'] ?? '' ), $self_host );
			if ( '' === $host ) {
				continue;
			}
			$out[] = [
				'date'      => (string) $row['dimensions']['date'],
				'host'      => $host,
				'pageviews' => $row['count'],
				'visitors'  => $row['visits'],
			];
		}
		return self::merge_rows( $out, [ 'date', 'host' ], [ 'pageviews', 'visitors' ] );
	}

	/**
	 * Cloudflare reports ISO 3166 alpha-2 codes. Its placeholders for an
	 * unknown country (XX) and for Tor (T1) aren't countries.
	 *
	 * @param array<int, array{dimensions:array<string,string>, count:int, visits:int}> $rows
	 * @return array<int, array{date:string,code:string,pageviews:int,visitors:int}>
	 */
	public static function country_rows( array $rows ): array {
		$out = [];
		foreach ( $rows as $row ) {
			$code = strtoupper( (string) ( $row['dimensions']['countryName'] ?? '' ) );
			if ( 1 !== preg_match( '/^[A-Z]{2}$/', $code ) || 'XX' === $code ) {
				continue;
			}
			$out[] = [
				'date'      => (string) $row['dimensions']['date'],
				'code'      => $code,
				'pageviews' => $row['count'],
				'visitors'  => $row['visits'],
			];
		}
		return self::merge_rows( $out, [ 'date', 'code' ], [ 'pageviews', 'visitors' ] );
	}

	/**
	 * @param array<int, array{dimensions:array<string,string>, count:int, visits:int}> $rows
	 * @return array<int, array{date:string,browser:string,os:string,device_type:string,pageviews:int,visitors:int}>
	 */
	public static function device_rows( array $rows ): array {
		$by_date = [];
		foreach ( $rows as $row ) {
			$by_date[ (string) $row['dimensions']['date'] ][] = [
				'browser'   => (string) ( $row['dimensions']['userAgentBrowser'] ?? '' ),
				'os'        => (string) ( $row['dimensions']['userAgentOS'] ?? '' ),
				'device'    => (string) ( $row['dimensions']['deviceType'] ?? '' ),
				'pageviews' => $row['count'],
				'visitors'  => $row['visits'],
			];
		}
		$out = [];
		foreach ( $by_date as $date => $raw ) {
			foreach ( self::tech_rows( (string) $date, $raw ) as $r ) {
				$out[] = $r;
			}
		}
		return $out;
	}

	private static function normalize_path( string $raw ): string {
		if ( '' === $raw ) {
			return '';
		}
		$path = (string) wp_parse_url( $raw, PHP_URL_PATH );
		if ( '' === $path ) {
			$path = $raw;
		}
		if ( '/' !== $path[0] ) {
			$path = '/' . ltrim( $path, '/' );
		}
		return \VireoAnalytics\Collector::clip( $path, 500 );
	}

	/**
	 * @return string[]
	 */
	private static function report_dimensions( string $report ): array {
		switch ( $report ) {
			case 'pages':
				return [ 'date', 'requestPath' ];
			case 'referrers':
				return [ 'date', 'refererHost' ];
			case 'countries':
				return [ 'date', 'countryName' ];
			case 'devices':
				return [ 'date', 'userAgentBrowser', 'userAgentOS', 'deviceType' ];
			default:
				return [ 'date' ];
		}
	}

	/**
	 * The GraphQL document for one report over an inclusive date range. Every
	 * interpolated value is validated first: ids and dates against strict
	 * patterns, the rest are constants.
	 */
	public static function build_query( string $account, string $site, string $report, string $from, string $to, int $limit ): string {
		$dims = implode( ' ', self::report_dimensions( $report ) );
		return (string) preg_replace(
			'/\s+/',
			' ',
			sprintf(
				'query { viewer { accounts(filter: {accountTag: "%1$s"}) { rumPageloadEventsAdaptiveGroups(filter: {requestHost_in: ["%2$s", "www.%2$s"], date_geq: "%3$s", date_leq: "%4$s", bot: 0}, limit: %5$d, orderBy: [count_DESC]) { count sum { visits } dimensions { %6$s } } } } }',
				self::clean_id( $account ),
				self::normalize_host( $site ),
				self::clean_date( $from ),
				self::clean_date( $to ),
				max( 1, $limit ),
				$dims
			)
		);
	}

	private static function clean_date( string $raw ): string {
		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) ? $raw : '1970-01-01';
	}

	/**
	 * One report over a date range. A reply that fills the page limit may have
	 * rows left behind, so the range is split in half and each half asked for
	 * again; a single day that still fills the page stops the import.
	 *
	 * @return array<int, array{dimensions:array<string,string>, count:int, visits:int}>|\WP_Error
	 */
	private function fetch( string $token, string $account, string $site, string $report, string $from, string $to, int $page_size ) {
		$data = $this->graphql( $token, self::build_query( $account, $site, $report, $from, $to, $page_size ) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$accounts = $data['viewer']['accounts'] ?? [];
		if ( ! is_array( $accounts ) || [] === $accounts ) {
			return new \WP_Error( 'vireo_cloudflare_account', __( 'Cloudflare found no account with that ID for this token.', 'vireo-analytics' ) );
		}

		$rows = self::parse_rows( (array) ( $accounts[0]['rumPageloadEventsAdaptiveGroups'] ?? [] ) );

		if ( count( $rows ) >= $page_size && $from >= $to ) {
			return new \WP_Error( 'vireo_cloudflare_cap', __( 'Cloudflare has too many rows for one day of this site to bring across in full. Nothing from this stretch was imported.', 'vireo-analytics' ) );
		}

		if ( count( $rows ) >= $page_size ) {
			$start = new \DateTimeImmutable( $from, new \DateTimeZone( 'UTC' ) );
			$end   = new \DateTimeImmutable( $to, new \DateTimeZone( 'UTC' ) );
			$half  = (int) floor( $this->day_count( $start, $end ) / 2 );
			$mid   = $start->modify( '+' . ( $half - 1 ) . ' days' )->format( 'Y-m-d' );
			$next  = $start->modify( '+' . $half . ' days' )->format( 'Y-m-d' );

			$left = $this->fetch( $token, $account, $site, $report, $from, $mid, $page_size );
			if ( is_wp_error( $left ) ) {
				return $left;
			}
			$right = $this->fetch( $token, $account, $site, $report, $next, $to, $page_size );
			if ( is_wp_error( $right ) ) {
				return $right;
			}
			return array_merge( $left, $right );
		}

		return $rows;
	}

	/**
	 * @param array<int,mixed> $groups
	 * @return array<int, array{dimensions:array<string,string>, count:int, visits:int}>
	 */
	public static function parse_rows( array $groups ): array {
		$rows = [];
		foreach ( $groups as $g ) {
			if ( ! is_array( $g ) ) {
				continue;
			}
			$dims = [];
			foreach ( (array) ( $g['dimensions'] ?? [] ) as $k => $v ) {
				$dims[ (string) $k ] = (string) $v;
			}
			if ( ! isset( $dims['date'] ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $dims['date'] ) ) {
				continue;
			}
			$rows[] = [
				'dimensions' => $dims,
				'count'      => (int) ( $g['count'] ?? 0 ),
				'visits'     => (int) ( $g['sum']['visits'] ?? 0 ),
			];
		}
		return $rows;
	}

	/**
	 * Send one query. Returns the response's data object.
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	private function graphql( string $token, string $query ) {
		$response = wp_remote_post(
			self::API_URL,
			[
				'timeout' => self::REMOTE_TIMEOUT,
				'headers' => [
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				],
				'body'    => wp_json_encode( [ 'query' => $query ] ),
			]
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'vireo_cloudflare_http', $response->get_error_message() );
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 401 === $code || 403 === $code ) {
			return new \WP_Error( 'vireo_cloudflare_auth', __( 'Cloudflare refused the token. Check it has Account Analytics Read permission on this account.', 'vireo-analytics' ) );
		}
		if ( 429 === $code ) {
			return new \WP_Error( 'vireo_cloudflare_rate', __( 'Cloudflare is limiting requests for a few minutes. Start the import again shortly.', 'vireo-analytics' ) );
		}
		if ( ! is_array( $decoded ) ) {
			return new \WP_Error(
				'vireo_cloudflare_parse',
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'Cloudflare returned a response we could not read (HTTP %d).', 'vireo-analytics' ),
					$code
				)
			);
		}

		if ( ! empty( $decoded['errors'] ) ) {
			$first   = is_array( $decoded['errors'] ) ? reset( $decoded['errors'] ) : null;
			$message = is_array( $first ) ? sanitize_text_field( (string) ( $first['message'] ?? '' ) ) : '';
			return new \WP_Error(
				'vireo_cloudflare_api',
				'' !== $message ? $message : sprintf(
					/* translators: %d: HTTP status code */
					__( 'Cloudflare returned an unexpected response (HTTP %d).', 'vireo-analytics' ),
					$code
				)
			);
		}

		if ( 200 !== $code || ! isset( $decoded['data'] ) || ! is_array( $decoded['data'] ) ) {
			return new \WP_Error(
				'vireo_cloudflare_api',
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'Cloudflare returned an unexpected response (HTTP %d).', 'vireo-analytics' ),
					$code
				)
			);
		}

		return $decoded['data'];
	}

	/**
	 * @return array{start:\DateTimeImmutable,end:\DateTimeImmutable}|null
	 */
	private function parse_range( string $start, string $end ): ?array {
		if ( '' === $start || '' === $end ) {
			return null;
		}
		try {
			$tz    = new \DateTimeZone( 'UTC' );
			$from  = new \DateTimeImmutable( $start, $tz );
			$until = new \DateTimeImmutable( $end, $tz );
		} catch ( \Exception $e ) {
			return null;
		}

		return $until < $from ? null : [
			'start' => $from,
			'end'   => $until,
		];
	}

	private function day_count( \DateTimeImmutable $start, \DateTimeImmutable $end ): int {
		return (int) round( ( $end->setTime( 0, 0 )->getTimestamp() - $start->setTime( 0, 0 )->getTimestamp() ) / DAY_IN_SECONDS ) + 1;
	}

	/** @return array{done:bool,processed:int,total:int,next_offset:int,label:string} */
	private function envelope_done( int $total ): array {
		// The credentials aren't needed once the last window is in.
		$this->clear_params();
		return [
			'done'        => true,
			'processed'   => $total,
			'total'       => $total,
			'next_offset' => $total,
			'label'       => __( 'Import complete', 'vireo-analytics' ),
		];
	}

	/** @return array{done:bool,processed:int,total:int,next_offset:int,label:string,error:string} */
	private function envelope_error( string $message ): array {
		return [
			'done'        => true,
			'processed'   => 0,
			'total'       => 0,
			'next_offset' => 0,
			'label'       => __( 'Import stopped', 'vireo-analytics' ),
			'error'       => $message,
		];
	}
}
