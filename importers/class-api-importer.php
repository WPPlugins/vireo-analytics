<?php

namespace VireoAnalytics\Importers;

defined( 'ABSPATH' ) || exit;

/**
 * Shared body of the importers that pull history from a hosted analytics
 * service with an API key: the stored credentials, the day-window walk, the
 * HTTP call and the write.
 *
 * A subclass says how to find the first day with views and how to fetch one
 * window of days as the neutral shape write_window() takes. Everything is
 * written through the Importer_Base helpers, so the import ledger sees it:
 * Undo this import and the skip of days already imported work as they do for
 * the other importers.
 */
abstract class Api_Importer extends Importer_Base {

	/** Days fetched per request from the browser. */
	protected const CHUNK_DAYS = 7;

	protected const REMOTE_TIMEOUT = 45;

	/**
	 * The key and target are kept only while an import is pending. They are
	 * cleared when it finishes or the person removes them.
	 */
	private function params_option(): string {
		return 'vireo_' . str_replace( '-', '_', $this->slug() ) . '_import_params';
	}

	public function is_available(): bool {
		return true;
	}

	/** What the person typed for the site (an ID, a hostname), reduced to the form the API takes. */
	public function normalize_target( string $raw ): string {
		return trim( $raw );
	}

	/** Said when the site field is empty or not usable. */
	abstract public function target_error(): string;

	/**
	 * Fetch one window of days, normalised.
	 *
	 * @return array{site?:array,pages?:array,referrers?:array,countries?:array,devices?:array}|\WP_Error Keyed by kind, then date. Site: date => [pageviews, visitors]. Pages, referrers, countries: date => key => [pageviews, visitors]. Devices: date => list of {browser, os, device_type, pageviews, visitors}.
	 */
	abstract protected function fetch_window( string $key, string $target, string $from, string $to );

	/**
	 * The first day with views, '' when there are none.
	 *
	 * @return string|\WP_Error
	 */
	abstract public function first_day( string $key, string $target, string $last );

	/**
	 * @param array{api_key?:string, target?:string, date_start?:string, date_end?:string} $params
	 */
	public function save_params( array $params ): void {
		$existing = $this->get_saved_params();

		// The form never renders the key back, so an empty one means keep it.
		$key = trim( (string) ( $params['api_key'] ?? '' ) );
		if ( '' === $key ) {
			$key = $existing['api_key'];
		}

		update_option(
			$this->params_option(),
			[
				'api_key'    => $key,
				'target'     => (string) ( $params['target'] ?? $existing['target'] ),
				'date_start' => (string) ( $params['date_start'] ?? $existing['date_start'] ),
				'date_end'   => (string) ( $params['date_end'] ?? $existing['date_end'] ),
			],
			false
		);
	}

	/**
	 * @return array{api_key:string, target:string, date_start:string, date_end:string}
	 */
	public function get_saved_params(): array {
		$raw = (array) get_option( $this->params_option(), [] );

		return [
			'api_key'    => (string) ( $raw['api_key'] ?? '' ),
			'target'     => (string) ( $raw['target'] ?? '' ),
			'date_start' => (string) ( $raw['date_start'] ?? '' ),
			'date_end'   => (string) ( $raw['date_end'] ?? '' ),
		];
	}

	public function has_saved_key(): bool {
		return '' !== $this->get_saved_params()['api_key'];
	}

	public function clear_params(): void {
		delete_option( $this->params_option() );
	}

	public function count_records(): int {
		$saved = $this->get_saved_params();
		$start = strtotime( $saved['date_start'] );
		$end   = strtotime( $saved['date_end'] );
		if ( false === $start || false === $end || $end < $start ) {
			return 0;
		}
		return (int) floor( ( $end - $start ) / DAY_IN_SECONDS ) + 1;
	}

	/**
	 * Fetch and write one window, walking back from the end of the range so the
	 * most recent days land first.
	 *
	 * @param array<string,mixed> $params
	 * @return array{done:bool,processed:int,total:int,next_offset:int,label:string,error?:string}
	 */
	public function import_chunk( array $params, int $offset, int $limit ): array {
		$saved = $this->get_saved_params();

		if ( '' === $saved['api_key'] || '' === $saved['target'] ) {
			return $this->envelope_error( __( 'Add the API key first.', 'vireo-analytics' ) );
		}

		$total = $this->count_records();
		if ( $total < 1 ) {
			return $this->envelope_error( __( 'The date range is not valid.', 'vireo-analytics' ) );
		}
		if ( $offset >= $total ) {
			return $this->envelope_done( $total );
		}

		$end  = new \DateTimeImmutable( $saved['date_end'], new \DateTimeZone( 'UTC' ) );
		$days = min( static::CHUNK_DAYS, $total - $offset );
		$to   = $end->modify( '-' . $offset . ' days' );
		$from = $to->modify( '-' . ( $days - 1 ) . ' days' );

		$data = $this->fetch_window( $saved['api_key'], $saved['target'], $from->format( 'Y-m-d' ), $to->format( 'Y-m-d' ) );
		if ( is_wp_error( $data ) ) {
			return $this->envelope_error( $data->get_error_message() );
		}
		$this->write_window( $data );

		$next = $offset + $days;
		if ( $next >= $total ) {
			// The key is no longer needed once the last window is in.
			$this->clear_params();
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
				$from->format( 'Y-m-d' ),
				$to->format( 'Y-m-d' )
			),
		];
	}

	/**
	 * @param array<string,array> $data As returned by fetch_window().
	 */
	protected function write_window( array $data ): void {
		foreach ( (array) ( $data['site'] ?? [] ) as $date => $counts ) {
			$this->upsert_site_stats( (string) $date, (int) $counts[1], (int) $counts[0] );
		}

		$bulk     = [];
		$post_ids = [];
		foreach ( (array) ( $data['pages'] ?? [] ) as $date => $paths ) {
			foreach ( $paths as $path => $counts ) {
				$path = (string) $path;
				if ( ! isset( $post_ids[ $path ] ) ) {
					$post_ids[ $path ] = (int) url_to_postid( home_url( $path ) );
				}
				$bulk[] = [
					'date'      => (string) $date,
					'post_id'   => $post_ids[ $path ],
					'path'      => $path,
					'pageviews' => (int) $counts[0],
					'visitors'  => (int) $counts[1],
				];
			}
		}
		$this->upsert_post_stats_bulk( $bulk );

		$bulk = [];
		foreach ( (array) ( $data['referrers'] ?? [] ) as $date => $hosts ) {
			foreach ( $hosts as $host => $counts ) {
				$bulk[] = [
					'date'      => (string) $date,
					'host'      => (string) $host,
					'pageviews' => (int) $counts[0],
					'visitors'  => (int) $counts[1],
				];
			}
		}
		$this->upsert_referrer_stats_bulk( $bulk );

		foreach ( (array) ( $data['countries'] ?? [] ) as $date => $codes ) {
			foreach ( $codes as $code => $counts ) {
				$this->upsert_geo_stats( (string) $date, (string) $code, (int) $counts[1], (int) $counts[0] );
			}
		}

		foreach ( (array) ( $data['devices'] ?? [] ) as $date => $rows ) {
			foreach ( $rows as $r ) {
				$this->upsert_device_stats( (string) $date, (string) $r['browser'], (string) $r['os'], (string) $r['device_type'], (int) $r['visitors'], (int) $r['pageviews'] );
			}
		}
	}

	/**
	 * One GET, decoded. A 429 is reported with the wait the service asked for.
	 *
	 * @param array<string,string> $headers
	 * @return array{0:int, 1:mixed}|\WP_Error Status and decoded body.
	 */
	protected function get_json( string $url, array $headers ) {
		$response = wp_remote_get(
			$url,
			[
				'timeout' => static::REMOTE_TIMEOUT,
				'headers' => $headers,
			]
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'vireo_api_http', $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 429 === $code ) {
			$wait = (int) wp_remote_retrieve_header( $response, 'retry-after' );
			return new \WP_Error(
				'vireo_api_rate',
				sprintf(
					/* translators: 1: name of the analytics service, 2: seconds to wait */
					__( '%1$s asked for a pause. Start the import again in %2$d seconds; days already imported are skipped.', 'vireo-analytics' ),
					$this->name(),
					max( 1, $wait )
				)
			);
		}

		return [ $code, json_decode( (string) wp_remote_retrieve_body( $response ), true ) ];
	}

	/** A path as the tracker stores it: no query or fragment, a leading slash, clipped. */
	protected static function clean_path( string $raw ): string {
		$path = (string) preg_replace( '/[?#].*$/s', '', trim( $raw ) );
		if ( '' === $path ) {
			return '';
		}
		if ( '/' !== $path[0] ) {
			$path = '/' . $path;
		}
		return \VireoAnalytics\Collector::clip( $path, 500 );
	}

	protected static function country_code( string $raw ): string {
		$code = strtoupper( trim( $raw ) );
		return 1 === preg_match( '/^[A-Z]{2}$/', $code ) ? $code : '';
	}

	protected static function valid_date( string $raw ): string {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})/', trim( $raw ), $m ) ) {
			return '';
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? "{$m[1]}-{$m[2]}-{$m[3]}" : '';
	}

	/**
	 * Add a row's counts to $bucket[$date][$key].
	 *
	 * @param array<string,array> $bucket
	 */
	protected static function add_count( array &$bucket, string $date, string $key, int $pageviews, int $visitors ): void {
		if ( 0 === $pageviews && 0 === $visitors ) {
			return;
		}
		$bucket[ $date ][ $key ][0] = ( $bucket[ $date ][ $key ][0] ?? 0 ) + $pageviews;
		$bucket[ $date ][ $key ][1] = ( $bucket[ $date ][ $key ][1] ?? 0 ) + $visitors;
	}

	protected static function self_host(): string {
		return (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}

	/** @return array{done:bool,processed:int,total:int,next_offset:int,label:string} */
	protected function envelope_done( int $total ): array {
		return [
			'done'        => true,
			'processed'   => $total,
			'total'       => $total,
			'next_offset' => $total,
			'label'       => __( 'Import complete', 'vireo-analytics' ),
		];
	}

	/** @return array{done:bool,processed:int,total:int,next_offset:int,label:string,error:string} */
	protected function envelope_error( string $message ): array {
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
