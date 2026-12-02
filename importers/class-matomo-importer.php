<?php

namespace VireoAnalytics\Importers;

defined( 'ABSPATH' ) || exit;

/**
 * Import history out of Matomo, self-hosted or Matomo Cloud.
 *
 * Talks to Matomo's Reporting HTTP API. The auth token travels in the POST
 * body, never the URL, so it stays out of access logs. Each chunk asks for a
 * run of days with period=day and a date range, which Matomo answers with one
 * report per day, and pulls daily totals, pages, referrers (websites, search
 * engines and social networks), countries and device types.
 *
 * Matomo reports browser, system and device type as separate breakdowns, and
 * Vireo stores them as one combination. Only the device type comes across, as
 * the Plausible import does, rather than inventing the pairings.
 */
final class Matomo_Importer extends Importer_Base {

	private const PARAMS_OPTION   = 'vireo_matomo_import_params';
	private const CHUNK_SIZE_DAYS = 7;
	private const REMOTE_TIMEOUT  = 90;
	private const DEFAULT_TOTAL   = 365;

	/** @var array<string,int> */
	private array $post_ids = [];

	public function slug(): string {
		return 'matomo';
	}

	public function name(): string {
		return __( 'Matomo', 'vireo-analytics' );
	}

	public function is_available(): bool {
		return true;
	}

	public function count_records(): int {
		$saved = $this->get_saved_params();
		if ( '' === $saved['date_start'] || '' === $saved['date_end'] ) {
			return self::DEFAULT_TOTAL;
		}

		$start = strtotime( $saved['date_start'] );
		$end   = strtotime( $saved['date_end'] );
		if ( false === $start || false === $end || $end < $start ) {
			return self::DEFAULT_TOTAL;
		}

		return (int) floor( ( $end - $start ) / DAY_IN_SECONDS ) + 1;
	}

	/**
	 * @param array{site_url?:string, site_id?:string, token?:string, date_start?:string, date_end?:string} $params
	 */
	public function save_params( array $params ): void {
		$existing = $this->get_saved_params();

		// The form never renders the token back, so an empty one means keep
		// the stored token rather than wipe it.
		$token = isset( $params['token'] ) ? trim( (string) $params['token'] ) : '';
		if ( '' === $token ) {
			$token = $existing['token'];
		}

		update_option(
			self::PARAMS_OPTION,
			[
				'site_url'   => self::normalize_site_url( (string) ( $params['site_url'] ?? $existing['site_url'] ) ),
				'site_id'    => preg_replace( '/\D+/', '', (string) ( $params['site_id'] ?? $existing['site_id'] ) ),
				'token'      => $token,
				'date_start' => (string) ( $params['date_start'] ?? $existing['date_start'] ),
				'date_end'   => (string) ( $params['date_end'] ?? $existing['date_end'] ),
			],
			false
		);
	}

	/**
	 * @return array{site_url:string, site_id:string, token:string, date_start:string, date_end:string}
	 */
	public function get_saved_params(): array {
		$raw = (array) get_option( self::PARAMS_OPTION, [] );

		return [
			'site_url'   => (string) ( $raw['site_url'] ?? '' ),
			'site_id'    => (string) ( $raw['site_id'] ?? '' ),
			'token'      => (string) ( $raw['token'] ?? '' ),
			'date_start' => (string) ( $raw['date_start'] ?? '' ),
			'date_end'   => (string) ( $raw['date_end'] ?? '' ),
		];
	}

	public function has_saved_token(): bool {
		return '' !== $this->get_saved_params()['token'];
	}

	public function clear_params(): void {
		delete_option( self::PARAMS_OPTION );
	}

	/**
	 * The base URL of a Matomo install, https only, without index.php or a
	 * trailing slash. '' when the input isn't a usable address.
	 */
	public static function normalize_site_url( string $raw ): string {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return '';
		}
		if ( false === strpos( $raw, '://' ) ) {
			$raw = 'https://' . $raw;
		}
		$parts = wp_parse_url( $raw );
		if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || empty( $parts['host'] ) ) {
			return '';
		}

		$path = (string) ( $parts['path'] ?? '' );
		$path = (string) preg_replace( '#/(index|matomo|piwik)\.php$#i', '', $path );
		$url  = 'https://' . strtolower( (string) $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' ) . rtrim( $path, '/' );

		return $url;
	}

	/**
	 * The day the site was created in Matomo, which is as far back as it can
	 * hold data. Doubles as a check that the address, site ID and token work:
	 * Matomo answers with an error naming the problem when they don't.
	 *
	 * @return string|\WP_Error
	 */
	public function first_day( string $site_url, string $site_id, string $token ) {
		$site = $this->call( self::normalize_site_url( $site_url ), $token, 'SitesManager.getSiteFromId', [ 'idSite' => preg_replace( '/\D+/', '', $site_id ) ] );
		if ( is_wp_error( $site ) ) {
			return $site;
		}
		return self::created_day( $site );
	}

	/**
	 * @param array<string,mixed> $site A SitesManager.getSiteFromId answer.
	 */
	public static function created_day( array $site ): string {
		$created = (string) ( $site['ts_created'] ?? '' );
		return 1 === preg_match( '/^(\d{4}-\d{2}-\d{2})/', $created, $m ) ? $m[1] : '';
	}

	/**
	 * Pull one window of days. Walks backwards from the end of the range so the
	 * most recent, most useful data lands first.
	 *
	 * @param array<string,mixed> $params
	 * @return array{done:bool,processed:int,total:int,next_offset:int,label:string,error?:string}
	 */
	public function import_chunk( array $params, int $offset, int $limit ): array {
		$saved = $this->get_saved_params();

		if ( '' === $saved['site_url'] || '' === $saved['site_id'] || '' === $saved['token'] ) {
			return $this->envelope_error( __( 'Add the Matomo address, the site ID and an auth token first.', 'vireo-analytics' ) );
		}

		$range = $this->parse_range( $saved['date_start'], $saved['date_end'] );
		if ( null === $range ) {
			return $this->envelope_error( __( 'The date range is not valid.', 'vireo-analytics' ) );
		}

		$total = (int) floor( ( $range['end']->getTimestamp() - $range['start']->getTimestamp() ) / DAY_IN_SECONDS ) + 1;

		if ( $offset >= $total ) {
			return $this->envelope_done( $total );
		}

		$chunk_end   = $range['end']->modify( '-' . $offset . ' days' );
		$days        = min( self::CHUNK_SIZE_DAYS, $total - $offset );
		$chunk_start = $chunk_end->modify( '-' . ( $days - 1 ) . ' days' );

		$from = $chunk_start->format( 'Y-m-d' );
		$to   = $chunk_end->format( 'Y-m-d' );

		$result = $this->import_window( $saved, $from, $to );
		if ( is_wp_error( $result ) ) {
			return $this->envelope_error( $result->get_error_message() );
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
	 * @param array{site_url:string, site_id:string, token:string} $saved
	 * @return true|\WP_Error
	 */
	private function import_window( array $saved, string $from, string $to ) {
		$reports = [
			'visits'    => [ 'VisitsSummary.get', [ 'columns' => 'nb_uniq_visitors,nb_visits' ] ],
			'actions'   => [ 'Actions.get', [ 'columns' => 'nb_pageviews' ] ],
			'pages'     => [ 'Actions.getPageUrls', [ 'flat' => 1, 'filter_limit' => -1 ] ],
			'websites'  => [ 'Referrers.getWebsites', [ 'filter_limit' => -1 ] ],
			'search'    => [ 'Referrers.getSearchEngines', [ 'filter_limit' => -1 ] ],
			'social'    => [ 'Referrers.getSocials', [ 'filter_limit' => -1 ] ],
			'countries' => [ 'UserCountry.getCountry', [ 'filter_limit' => -1 ] ],
			'devices'   => [ 'DevicesDetection.getType', [ 'filter_limit' => -1 ] ],
		];

		$by_day = [];
		foreach ( $reports as $key => [ $method, $extra ] ) {
			$answer = $this->call(
				$saved['site_url'],
				$saved['token'],
				$method,
				array_merge( [ 'idSite' => $saved['site_id'], 'period' => 'day', 'date' => $from . ',' . $to ], $extra )
			);
			if ( is_wp_error( $answer ) ) {
				return $answer;
			}
			$by_day[ $key ] = self::by_date( $answer, $from, $to );
		}

		$site_host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );

		foreach ( self::dates_between( $from, $to ) as $date ) {
			$site = self::site_totals( $by_day['visits'][ $date ] ?? [], $by_day['actions'][ $date ] ?? [] );
			if ( null !== $site ) {
				$this->upsert_site_stats( $date, $site['visitors'], $site['pageviews'] );
			}

			$pages = self::page_rows( $date, (array) ( $by_day['pages'][ $date ] ?? [] ) );
			foreach ( $pages as $i => $row ) {
				$pages[ $i ]['post_id'] = $this->post_id( $row['path'] );
			}
			$this->upsert_post_stats_bulk( $pages );

			$referrers = array_merge(
				(array) ( $by_day['websites'][ $date ] ?? [] ),
				(array) ( $by_day['search'][ $date ] ?? [] ),
				(array) ( $by_day['social'][ $date ] ?? [] )
			);
			$this->upsert_referrer_stats_bulk( self::referrer_rows( $date, $referrers, $site_host ) );

			foreach ( self::country_rows( (array) ( $by_day['countries'][ $date ] ?? [] ) ) as $code => $counts ) {
				$this->upsert_geo_stats( $date, (string) $code, $counts['visitors'], $counts['pageviews'] );
			}

			foreach ( self::device_rows( $date, (array) ( $by_day['devices'][ $date ] ?? [] ) ) as $r ) {
				$this->upsert_device_stats( $date, '', '', $r['device_type'], $r['visitors'], $r['pageviews'] );
			}
		}

		return true;
	}

	private function post_id( string $path ): int {
		if ( ! isset( $this->post_ids[ $path ] ) ) {
			$this->post_ids[ $path ] = (int) url_to_postid( home_url( $path ) );
		}
		return $this->post_ids[ $path ];
	}

	/**
	 * One call to the Reporting API. The token goes in the POST body.
	 *
	 * @param array<string,mixed> $args
	 * @return array<mixed>|\WP_Error
	 */
	private function call( string $site_url, string $token, string $method, array $args ) {
		if ( '' === $site_url ) {
			return new \WP_Error( 'vireo_matomo_url', __( 'Enter the address of your Matomo, starting with https://.', 'vireo-analytics' ) );
		}

		$body = array_merge(
			[
				'module'         => 'API',
				'method'         => $method,
				'format'         => 'JSON',
				'language'       => 'en',
				'format_metrics' => 0,
				'token_auth'     => $token,
			],
			$args
		);

		// The address is typed in by an admin, so private and reserved hosts are
		// refused by default. A Matomo on the same private network can be let
		// through with add_filter( 'vireo_matomo_allow_private_hosts', '__return_true' ).
		$endpoint      = $site_url . '/index.php';
		$allow_private = (bool) apply_filters( 'vireo_matomo_allow_private_hosts', false );
		if ( ! $allow_private && ! wp_http_validate_url( $endpoint ) ) {
			return new \WP_Error( 'vireo_matomo_host', __( 'Use the Matomo address this site reaches over the internet, such as https://matomo.example.com.', 'vireo-analytics' ) );
		}

		$request  = [
			'timeout' => self::REMOTE_TIMEOUT,
			'body'    => $body,
		];
		$response = $allow_private ? wp_remote_post( $endpoint, $request ) : wp_safe_remote_post( $endpoint, $request );

		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'vireo_matomo_http', $response->get_error_message() );
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( is_array( $decoded ) && 'error' === ( $decoded['result'] ?? '' ) ) {
			$message = trim( wp_strip_all_tags( (string) ( $decoded['message'] ?? '' ) ) );
			return new \WP_Error(
				'vireo_matomo_api',
				'' !== $message ? $message : __( 'Matomo refused the request. Check the site ID and that the token can view this site.', 'vireo-analytics' )
			);
		}

		if ( 200 !== $code ) {
			return new \WP_Error(
				'vireo_matomo_http',
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'Matomo returned an unexpected response (HTTP %d).', 'vireo-analytics' ),
					$code
				)
			);
		}

		if ( ! is_array( $decoded ) ) {
			return new \WP_Error( 'vireo_matomo_parse', __( 'Matomo returned a response we could not read. Check the address points at your Matomo.', 'vireo-analytics' ) );
		}

		return $decoded;
	}

	/**
	 * A range answer is keyed by day. A one-day range may come back as the
	 * bare report, which belongs to that day.
	 *
	 * @param array<mixed> $answer
	 * @return array<string, array<mixed>>
	 */
	public static function by_date( array $answer, string $from, string $to ): array {
		$out = [];
		foreach ( $answer as $key => $value ) {
			if ( is_string( $key ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $key ) ) {
				$out[ $key ] = is_array( $value ) ? $value : [];
			}
		}
		if ( [] === $out && $from === $to && [] !== $answer ) {
			$out[ $from ] = $answer;
		}
		return $out;
	}

	/**
	 * Visitors are Matomo's unique visitors for the day, or its visits where
	 * unique visitors aren't processed. Null when Matomo recorded nothing.
	 *
	 * @param array<string,mixed> $visits  A VisitsSummary.get day.
	 * @param array<string,mixed> $actions An Actions.get day.
	 * @return array{visitors:int,pageviews:int}|null
	 */
	public static function site_totals( array $visits, array $actions ): ?array {
		$visitors  = (int) ( $visits['nb_uniq_visitors'] ?? $visits['nb_visits'] ?? 0 );
		$pageviews = (int) ( $actions['nb_pageviews'] ?? 0 );
		if ( $visitors <= 0 && $pageviews <= 0 ) {
			return null;
		}
		return [ 'visitors' => $visitors, 'pageviews' => $pageviews ];
	}

	/**
	 * A flat Actions.getPageUrls day: labels are paths with a leading slash,
	 * nb_hits counts views and nb_visits the visits that included the page.
	 *
	 * @param array<int, array<string,mixed>> $rows
	 * @return array<int, array{date:string,path:string,pageviews:int,visitors:int}>
	 */
	public static function page_rows( string $date, array $rows ): array {
		$out = [];
		foreach ( $rows as $row ) {
			$label = (string) ( $row['label'] ?? '' );
			if ( '' === $label || '/' !== $label[0] ) {
				continue;
			}
			$path = (string) strtok( $label, '?#' );
			$out[] = [
				'date'      => $date,
				'path'      => '' === $path ? '/' : \VireoAnalytics\Collector::clip( $path, 500 ),
				'pageviews' => (int) ( $row['nb_hits'] ?? 0 ),
				'visitors'  => (int) ( $row['nb_visits'] ?? 0 ),
			];
		}
		return self::merge_rows( $out, [ 'path' ], [ 'pageviews', 'visitors' ] );
	}

	/**
	 * Websites are labelled by host. Search engines and social networks are
	 * labelled by name and carry their address in `url`.
	 *
	 * @param array<int, array<string,mixed>> $rows
	 * @return array<int, array{date:string,host:string,pageviews:int,visitors:int}>
	 */
	public static function referrer_rows( string $date, array $rows, string $self_host ): array {
		$out = [];
		foreach ( $rows as $row ) {
			$host = self::referrer_host( (string) ( $row['url'] ?? '' ), $self_host );
			if ( '' === $host ) {
				$host = self::referrer_host( (string) ( $row['label'] ?? '' ), $self_host );
			}
			if ( '' === $host ) {
				continue;
			}
			$visits = (int) ( $row['nb_visits'] ?? 0 );
			$out[]  = [
				'date'      => $date,
				'host'      => $host,
				'pageviews' => $visits,
				'visitors'  => $visits,
			];
		}
		return self::merge_rows( $out, [ 'host' ], [ 'pageviews', 'visitors' ] );
	}

	/**
	 * UserCountry.getCountry rows carry the lower case ISO code in `code`.
	 *
	 * @param array<int, array<string,mixed>> $rows
	 * @return array<string, array{pageviews:int,visitors:int}>
	 */
	public static function country_rows( array $rows ): array {
		$out = [];
		foreach ( $rows as $row ) {
			$code = strtoupper( trim( (string) ( $row['code'] ?? '' ) ) );
			if ( 1 !== preg_match( '/^[A-Z]{2}$/', $code ) || 'XX' === $code ) {
				continue;
			}
			$visits                    = (int) ( $row['nb_visits'] ?? 0 );
			$out[ $code ]['pageviews'] = ( $out[ $code ]['pageviews'] ?? 0 ) + (int) ( $row['nb_actions'] ?? $visits );
			$out[ $code ]['visitors']  = ( $out[ $code ]['visitors'] ?? 0 ) + $visits;
		}
		return $out;
	}

	/**
	 * DevicesDetection.getType rows, labelled in English (Desktop, Smartphone,
	 * Tablet, Phablet, TV and so on).
	 *
	 * @param array<int, array<string,mixed>> $rows
	 * @return array<int, array{date:string,device_type:string,pageviews:int,visitors:int}>
	 */
	public static function device_rows( string $date, array $rows ): array {
		$out = [];
		foreach ( $rows as $row ) {
			$visits = (int) ( $row['nb_visits'] ?? 0 );
			if ( $visits <= 0 ) {
				continue;
			}
			$out[] = [
				'date'        => $date,
				'device_type' => self::device_label( (string) ( $row['label'] ?? '' ) ),
				'pageviews'   => (int) ( $row['nb_actions'] ?? $visits ),
				'visitors'    => $visits,
			];
		}
		return self::merge_rows( $out, [ 'device_type' ], [ 'pageviews', 'visitors' ] );
	}

	/** @return string[] */
	private static function dates_between( string $from, string $to ): array {
		$out = [];
		$day = new \DateTimeImmutable( $from, new \DateTimeZone( 'UTC' ) );
		$end = new \DateTimeImmutable( $to, new \DateTimeZone( 'UTC' ) );
		while ( $day <= $end ) {
			$out[] = $day->format( 'Y-m-d' );
			$day   = $day->modify( '+1 day' );
		}
		return $out;
	}

	/**
	 * @return array{start:\DateTimeImmutable,end:\DateTimeImmutable}|null
	 */
	private function parse_range( string $start, string $end ): ?array {
		try {
			$tz    = new \DateTimeZone( 'UTC' );
			$from  = new \DateTimeImmutable( '' !== $start ? $start : '-365 days', $tz );
			$until = new \DateTimeImmutable( '' !== $end ? $end : 'yesterday', $tz );
		} catch ( \Exception $e ) {
			return null;
		}

		if ( $until < $from ) {
			return null;
		}

		return [
			'start' => $from,
			'end'   => $until,
		];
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
