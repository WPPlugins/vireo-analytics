<?php
/**
 * Jetpack Stats importer.
 *
 * Pulls historical pageview + referrer data from WordPress.com by one of two
 * routes:
 *
 *   - "connection": the site's own Jetpack connection (blog token), through
 *     Client::wpcom_json_api_request_as_blog() and the REST v1.1 stats
 *     endpoints Jetpack's own Stats screen reads. No key needed.
 *   - "key": the long-standing csv.php endpoint with a WordPress.com API key
 *     (often copied from Jetpack → Security → Akismet) and a blog URI. Works
 *     without Jetpack connected, or active, on this site.
 *
 * Either way we walk the range backwards in 30-day chunks so the user sees
 * progress from "now" to "then", and so each HTTP call fits comfortably under
 * the endpoint's timeout.
 *
 * The driver is the admin-side AJAX loop in Import_Controller — this class
 * just owns one chunk at a time and reports back where the loop should
 * resume.
 *
 * Key endpoint: https://stats.wordpress.com/csv.php
 *   query: api_key, blog_uri, end=YYYY-MM-DD, days=N, table=postviews|referrers,
 *          format=json, limit=-1
 *
 * Connection endpoints: /sites/{blog_id}/stats/{top-posts|referrers|visits}
 *   top-posts, referrers: period=day, num=N, date=YYYY-MM-DD, max=0 (no cap)
 *     → { days: { "YYYY-MM-DD": { postviews: [...] | groups: [...] } } }
 *   visits: unit=month|day, start_date or quantity, date, stat_fields=views
 *     → { fields: ["period", "views"], data: [["YYYY-MM-DD", n], ...] }
 *   (monthly for the first day with views, daily for each day's pageviews)
 */

namespace VireoAnalytics\Importers;

use DateTimeImmutable;
use Exception;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

final class Jetpack_Importer extends Importer_Base {

	private const API_URL          = 'https://stats.wordpress.com/csv.php';
	private const CHUNK_SIZE_DAYS  = 30;
	private const REMOTE_TIMEOUT   = 90;
	private const PARAMS_OPTION    = 'vireo_jetpack_import_params';
	private const DEFAULT_TOTAL    = 365;

	/** Import through this site's Jetpack connection. */
	public const SOURCE_CONNECTION = 'connection';
	/** Import with a WordPress.com API key over csv.php. */
	public const SOURCE_KEY = 'key';

	private const CLIENT  = 'Automattic\\Jetpack\\Connection\\Client';
	private const MANAGER = 'Automattic\\Jetpack\\Connection\\Manager';

	/** The WordPress.com REST version Jetpack's own Stats screen uses. */
	private const CONNECTION_API_VERSION = '1.1';

	/** Before any WordPress.com site existed; the history walk starts here. */
	private const EARLIEST_STATS_DAY = '2005-01-01';

	public function slug(): string {
		return 'jetpack';
	}

	public function name(): string {
		return __( 'Jetpack Stats', 'vireo-analytics' );
	}

	/**
	 * Availability is loose on purpose. The wpcom CSV endpoint only needs an
	 * API key, and plenty of users have one from Akismet without having
	 * Jetpack itself "connected". So if Jetpack-the-plugin exists in any form
	 * we enable the importer and let the credentials succeed or fail at
	 * import time.
	 */
	public function is_available(): bool {
		return class_exists( 'Jetpack' )
			|| defined( 'JETPACK__VERSION' )
			|| class_exists( '\\Automattic\\Jetpack\\Stats\\Options' );
	}

	/**
	 * Total unit of work = number of calendar days in the user's date range.
	 * When the user hasn't submitted a range yet we return a plausible
	 * placeholder so the UI's progress bar has something to render against.
	 */
	public function count_records(): int {
		$saved = $this->get_saved_params();
		if ( $saved['date_start'] === '' || $saved['date_end'] === '' ) {
			return self::DEFAULT_TOTAL;
		}

		try {
			$from = new DateTimeImmutable( $saved['date_start'] );
			$to   = new DateTimeImmutable( $saved['date_end'] );
		} catch ( Exception $e ) {
			return 0;
		}

		if ( $to < $from ) {
			return 0;
		}
		return $from->diff( $to )->days + 1;
	}

	/** How long a stashed API key may live if an import is abandoned. */
	private const PARAMS_TTL = 6 * HOUR_IN_SECONDS;

	/**
	 * Stash user-supplied params server-side so the AJAX loop doesn't have to
	 * round-trip the API key on every tick.
	 *
	 * A transient, not an option: this holds a live WordPress.com API key, and an
	 * import that fails or is simply abandoned used to leave it sitting in
	 * wp_options indefinitely. Now it expires on its own even if nothing cleans
	 * up after it.
	 *
	 * @param array{source?:string, api_key:string, blog_uri:string, date_start:string, date_end:string} $params
	 */
	public function save_params( array $params ): void {
		set_transient( self::PARAMS_OPTION, $params, self::PARAMS_TTL );
	}

	/**
	 * @return array{source:string, api_key:string, blog_uri:string, date_start:string, date_end:string}
	 */
	public function get_saved_params(): array {
		$raw = get_transient( self::PARAMS_OPTION );

		// Older versions stored this as a permanent option. Migrate it out of
		// wp_options on first read so the key stops living there forever.
		if ( ! is_array( $raw ) ) {
			$legacy = get_option( self::PARAMS_OPTION, [] );
			delete_option( self::PARAMS_OPTION );
			$raw = is_array( $legacy ) ? $legacy : [];
		}

		// Params saved before the connection route existed are key imports.
		$source = self::SOURCE_CONNECTION === ( $raw['source'] ?? '' ) ? self::SOURCE_CONNECTION : self::SOURCE_KEY;

		return [
			'source'     => $source,
			'api_key'    => (string) ( $raw['api_key']    ?? '' ),
			'blog_uri'   => (string) ( $raw['blog_uri']   ?? '' ),
			'date_start' => (string) ( $raw['date_start'] ?? '' ),
			'date_end'   => (string) ( $raw['date_end']   ?? '' ),
		];
	}

	/** Does a usable key exist without handing it to the caller? */
	public function has_saved_key(): bool {
		return '' !== $this->get_saved_params()['api_key'];
	}

	public function clear_params(): void {
		delete_transient( self::PARAMS_OPTION );
		delete_option( self::PARAMS_OPTION );
	}

	/**
	 * Can this site read its stats through its own Jetpack connection? True
	 * when the Connection package is loaded and the site has a blog ID and a
	 * blog token, which is what Jetpack's own Stats screen needs.
	 */
	public function connection_ready(): bool {
		if ( ! class_exists( self::CLIENT ) || ! class_exists( self::MANAGER ) || self::connection_blog_id() <= 0 ) {
			return false;
		}
		$manager = self::MANAGER;
		return (bool) ( new $manager() )->is_connected();
	}

	private static function connection_blog_id(): int {
		return class_exists( 'Jetpack_Options' ) ? (int) \Jetpack_Options::get_option( 'id' ) : 0;
	}

	/**
	 * Import one chunk. Called by the AJAX driver with the current offset
	 * (= days processed so far) and an advisory limit we ignore in favor of
	 * our fixed CHUNK_SIZE_DAYS.
	 *
	 * Returns a status envelope the JS driver uses to update the progress UI
	 * and decide whether to schedule the next tick.
	 *
	 * @param array $params   Echoed back from the driver; we prefer the server copy.
	 * @param int   $offset   Days already consumed from the end of the range.
	 * @param int   $limit    Unused — we size chunks by date, not row count.
	 *
	 * @return array{done:bool, processed:int, total:int, next_offset:int, label:string}
	 */
	public function import_chunk( array $params, int $offset, int $limit ): array {
		$saved = $this->get_saved_params();
		$this->require_params_present( $saved );

		$range = $this->parse_range( $saved['date_start'], $saved['date_end'] );
		[ $range_start, $range_end ] = $range;
		$total_days = $range_start->diff( $range_end )->days + 1;

		// Walk backwards: each chunk ends "offset" days before range_end.
		$chunk_end = $range_end->modify( '-' . $offset . ' days' );

		// If offset has already stepped past the start of the range, signal
		// completion immediately. This only happens when the driver picks up
		// a stale offset after the import finished in a previous session.
		if ( $chunk_end < $range_start ) {
			$this->clear_params();
			return $this->envelope_done( $total_days );
		}

		$chunk_days  = $this->chunk_days_for( $chunk_end, $range_start );
		$chunk_start = $chunk_end->modify( '-' . ( $chunk_days - 1 ) . ' days' );

		// Long-running import; chunked at the caller level

		// Each chunk fetches the day totals, posts and referrers. A day's
		// pageviews are Jetpack's own total for it: the posts list leaves out
		// views it can't credit to a post, so their sum runs a few short.
		// Referrers never feed site_stats, which would count views twice.
		if ( self::SOURCE_CONNECTION === $saved['source'] ) {
			$window        = self::connection_window( $chunk_end, $chunk_days );
			$daily         = self::daily_views( self::visits_rows( $this->call_connection( 'visits', self::connection_visits_window( $chunk_end, $chunk_days ) ) ) );
			$rows_written  = $this->store_postviews( self::connection_postviews( $this->call_connection( 'top-posts', $window ) ), $daily );
			$rows_written += $this->store_referrers( self::connection_referrers( $this->call_connection( 'referrers', $window ) ) );
		} else {
			$daily         = self::daily_views( $this->call_jetpack( $saved, 'views', $chunk_end, $chunk_days ) );
			$rows_written  = $this->store_postviews( $this->call_jetpack( $saved, 'postviews', $chunk_end, $chunk_days ), $daily );
			$rows_written += $this->store_referrers( $this->call_jetpack( $saved, 'referrers', $chunk_end, $chunk_days ) );
		}

		$is_done = $chunk_start <= $range_start;
		if ( $is_done ) {
			$this->clear_params();
		}

		return [
			'done'        => $is_done,
			'processed'   => $rows_written,
			'total'       => $total_days,
			'next_offset' => $is_done ? $total_days : $offset + $chunk_days,
			'label'       => sprintf(
				/* translators: 1: chunk start date, 2: chunk end date */
				__( 'Importing %1$s — %2$s', 'vireo-analytics' ),
				$chunk_start->format( 'Y-m-d' ),
				$chunk_end->format( 'Y-m-d' )
			),
		];
	}

	/**
	 * The first day of the first month Jetpack recorded a view, or '' when it
	 * has none, so the import can start where the history does.
	 *
	 * Asks for monthly totals: with days=-1 the API returns at most 500 rows,
	 * which is under a year and a half of daily ones.
	 */
	public function first_day( string $api_key, string $blog_uri, string $end ): string {
		$response = $this->call_jetpack(
			[
				'api_key'  => $api_key,
				'blog_uri' => $blog_uri,
			],
			'views',
			new DateTimeImmutable( $end ),
			-1,
			[ 'period' => 'month' ]
		);
		return self::first_viewed_day( $response );
	}

	/**
	 * The first day of the first month Jetpack recorded a view, read through
	 * the site's Jetpack connection, or '' when it has none.
	 *
	 * Monthly views over the whole history, as Jetpack's own "views over the
	 * years" chart asks for them.
	 */
	public function first_connected_day( string $end ): string {
		$to     = new DateTimeImmutable( $end );
		$from   = new DateTimeImmutable( self::EARLIEST_STATS_DAY );
		$months = ( (int) $to->format( 'Y' ) - (int) $from->format( 'Y' ) ) * 12 + (int) $to->format( 'n' ) - (int) $from->format( 'n' ) + 1;

		$response = $this->call_connection(
			'visits',
			[
				'unit'        => 'month',
				'start_date'  => self::EARLIEST_STATS_DAY,
				'date'        => $to->format( 'Y-m-d' ),
				'quantity'    => max( 1, $months ),
				'stat_fields' => 'views',
			]
		);
		return self::first_viewed_day( self::visits_rows( $response ) );
	}

	/**
	 * Rows of a stats/visits response as `[{ date, views }]`. The endpoint
	 * sends a `fields` header and `data` tuples in that order.
	 *
	 * @param array<string, mixed> $response
	 * @return array<int, array{date:string, views:int}>
	 */
	public static function visits_rows( array $response ): array {
		$fields = isset( $response['fields'] ) && is_array( $response['fields'] ) ? array_flip( $response['fields'] ) : [];
		$date_i = $fields['period'] ?? 0;
		$view_i = $fields['views'] ?? 1;
		$rows   = [];
		foreach ( isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [] as $tuple ) {
			if ( ! is_array( $tuple ) ) {
				continue;
			}
			$rows[] = [
				'date'  => (string) ( $tuple[ $date_i ] ?? '' ),
				'views' => (int) ( $tuple[ $view_i ] ?? 0 ),
			];
		}
		return $rows;
	}

	/**
	 * Views per day, keyed by date, from daily rows of the views table or of
	 * stats/visits. Rows that aren't a single day are left out.
	 *
	 * @param array<int, mixed> $rows
	 * @return array<string, int>
	 */
	public static function daily_views( array $rows ): array {
		$daily = [];
		foreach ( $rows as $row ) {
			$row  = (array) $row;
			$date = (string) ( $row['date'] ?? '' );
			if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
				$daily[ $date ] = max( 0, (int) ( $row['views'] ?? 0 ) );
			}
		}
		return $daily;
	}

	/**
	 * @param array<int, mixed> $response Rows of the views table, by day or by month.
	 */
	public static function first_viewed_day( array $response ): string {
		$first = '';
		foreach ( $response as $row ) {
			$row   = (array) $row;
			$views = (int) ( $row['views'] ?? 0 );
			$date  = (string) ( $row['date'] ?? '' );
			if ( 1 === preg_match( '/^\d{4}-\d{2}$/', $date ) ) {
				$date .= '-01';
			}
			if ( $views <= 0 || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
				continue;
			}
			if ( '' === $first || $date < $first ) {
				$first = $date;
			}
		}
		return $first;
	}

	// -------------------------------------------------------------------------
	//  Chunk helpers
	// -------------------------------------------------------------------------

	private function require_params_present( array $saved ): void {
		$needs_key = self::SOURCE_KEY === $saved['source'];
		if ( ( $needs_key && ( $saved['api_key'] === '' || $saved['blog_uri'] === '' ) )
			|| $saved['date_start'] === '' || $saved['date_end'] === '' ) {
			throw new RuntimeException( esc_html__( 'Missing import parameters. Please submit the form again.', 'vireo-analytics' ) );
		}
	}

	/**
	 * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}
	 */
	private function parse_range( string $start, string $end ): array {
		try {
			$from = new DateTimeImmutable( $start );
			$to   = new DateTimeImmutable( $end );
		} catch ( Exception $e ) {
			throw new RuntimeException( esc_html__( 'Invalid date range — please use YYYY-MM-DD.', 'vireo-analytics' ) );
		}

		if ( $to < $from ) {
			throw new RuntimeException( esc_html__( 'End date must be on or after start date.', 'vireo-analytics' ) );
		}

		return [ $from, $to ];
	}

	/**
	 * Clamp the chunk size so it never extends past the user-supplied start
	 * date, and never goes below 1 day (a zero-day window is meaningless).
	 */
	private function chunk_days_for( DateTimeImmutable $chunk_end, DateTimeImmutable $range_start ): int {
		$remaining = $range_start->diff( $chunk_end )->days + 1;
		if ( $remaining < self::CHUNK_SIZE_DAYS ) {
			return max( 1, $remaining );
		}
		return self::CHUNK_SIZE_DAYS;
	}

	private function envelope_done( int $total ): array {
		return [
			'done'        => true,
			'processed'   => 0,
			'total'       => $total,
			'next_offset' => $total,
			'label'       => __( 'Complete', 'vireo-analytics' ),
		];
	}

	// -------------------------------------------------------------------------
	//  Ingestion per table
	// -------------------------------------------------------------------------

	/**
	 * Upsert a window of postviews (csv.php shape) into post_stats, and each
	 * day's pageviews into site_stats. Returns number of post_stats rows written.
	 *
	 * @param array<int, object> $response
	 * @param array<string, int> $daily    Jetpack's total views per day.
	 */
	private function store_postviews( array $response, array $daily ): int {
		$mapped = self::postview_rows( $response, fn( int $post_id, $pv ): string => $this->path_for_post( $post_id, $pv ), $daily );
		$this->upsert_post_stats_bulk( $mapped['posts'] );
		foreach ( $mapped['site'] as $date => $total ) {
			$this->upsert_site_stats( (string) $date, 0, $total );
		}

		return count( $mapped['posts'] );
	}

	/**
	 * Post rows and daily totals from a postviews response.
	 *
	 * The csv.php API returns view counts and nothing else, so visitors are 0. They
	 * used to be filled with the view count, which put a number on the
	 * visitors chart that Jetpack never recorded.
	 *
	 * A day's total is Jetpack's own figure from $daily where it has one, and
	 * the sum of the day's posts otherwise.
	 *
	 * @param array<int, object>                       $response
	 * @param callable(int, object): string            $path_for Resolves a post view to its path.
	 * @param array<string, int>                       $daily    Jetpack's total views per day.
	 * @return array{posts: array<int, array{date:string,post_id:int,path:string,visitors:int,pageviews:int}>, site: array<string,int>}
	 */
	public static function postview_rows( array $response, callable $path_for, array $daily = [] ): array {
		$posts = [];
		$site  = [];
		foreach ( $response as $day ) {
			$date      = isset( $day->date ) ? (string) $day->date : '';
			$postviews = $day->postviews ?? null;
			if ( $date === '' || ! is_array( $postviews ) || $postviews === [] ) {
				continue;
			}

			foreach ( $postviews as $pv ) {
				$post_id = (int) ( $pv->post_id ?? 0 );
				$views   = (int) ( $pv->views ?? 0 );
				if ( $views <= 0 ) {
					continue;
				}

				$path = $path_for( $post_id, $pv );
				if ( $path === '' ) {
					continue;
				}

				$posts[]       = [
					'date'      => $date,
					'post_id'   => $post_id,
					'path'      => $path,
					'visitors'  => 0,
					'pageviews' => $views,
				];
				$site[ $date ] = ( $site[ $date ] ?? 0 ) + $views;
			}
		}

		foreach ( $daily as $date => $views ) {
			if ( $views > 0 ) {
				$site[ $date ] = $views;
			}
		}
		ksort( $site );

		return [
			'posts' => $posts,
			'site'  => $site,
		];
	}

	/**
	 * Upsert a window of referrers (csv.php shape). No rollup into
	 * site_stats — postviews already counted those pageviews.
	 *
	 * @param array<int, object> $response
	 */
	private function store_referrers( array $response ): int {
		if ( $response === [] ) {
			return 0;
		}

		$rows = self::referrer_rows( $response );
		$this->upsert_referrer_stats_bulk( $rows );
		return count( $rows );
	}

	/**
	 * @param array<int, object> $response
	 * @return array<int, array{date:string,host:string,visitors:int,pageviews:int}>
	 */
	public static function referrer_rows( array $response ): array {
		$rows = [];
		foreach ( $response as $day ) {
			$date      = isset( $day->date ) ? (string) $day->date : '';
			$referrers = $day->referrers ?? null;
			if ( $date === '' || ! is_array( $referrers ) || $referrers === [] ) {
				continue;
			}

			foreach ( $referrers as $ref ) {
				$host  = self::host_of_referrer( $ref );
				$views = (int) ( $ref->views ?? ( $ref->total ?? 0 ) );
				if ( $host === '' || $views <= 0 ) {
					continue;
				}

				$rows[] = [
					'date'      => $date,
					'host'      => $host,
					'visitors'  => 0,
					'pageviews' => $views,
				];
			}
		}
		return $rows;
	}

	// -------------------------------------------------------------------------
	//  HTTP
	// -------------------------------------------------------------------------

	/**
	 * Make a request to the legacy csv.php endpoint and decode the JSON body.
	 * Converts the zoo of possible failure modes (transport error, 4xx, 5xx,
	 * non-JSON body) into a single set of user-friendly exceptions the
	 * driver can surface verbatim.
	 *
	 * @return array<int, object> Decoded top-level list; empty array for "no data".
	 */
	private function call_jetpack( array $saved, string $table, DateTimeImmutable $end, int $days, array $extra = [] ): array {
		$url = add_query_arg(
			[
				'api_key'  => $saved['api_key'],
				'blog_uri' => $saved['blog_uri'],
				'end'      => $end->format( 'Y-m-d' ),
				'table'    => $table,
				'format'   => 'json',
				'days'     => $days,
				'limit'    => -1,
			] + $extra,
			self::API_URL
		);

		$result = wp_remote_post(
			$url,
			[
				'timeout' => self::REMOTE_TIMEOUT,
				'headers' => [ 'Accept' => 'application/json' ],
			]
		);

		if ( is_wp_error( $result ) ) {
			throw new RuntimeException(
				esc_html(
					sprintf(
						/* translators: %s: HTTP error detail returned by WP_Error. */
						__( 'Could not reach Jetpack Stats API: %s', 'vireo-analytics' ),
						$result->get_error_message()
					)
				)
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $result );
		$body   = (string) wp_remote_retrieve_body( $result );

		$this->raise_for_http_status( $status );

		$trimmed = trim( $body );
		if ( $trimmed === '' || $trimmed === 'null' ) {
			return [];
		}

		// csv.php reports bad keys and parameters as a plain-text "Error: ..."
		// page with a 200 status, so read that before trying JSON.
		$api_error = self::api_error( $body );
		if ( $api_error !== '' ) {
			if ( str_contains( $api_error, 'does not belong to an administrator' ) ) {
				throw new RuntimeException(
					esc_html(
						sprintf(
							/* translators: %s: the blog URI entered for the import. */
							__( 'That API key belongs to a WordPress.com account that isn\'t an administrator of %s. Use the key of the WordPress.com account Jetpack is connected with, and check the Blog URI matches the site Jetpack tracks.', 'vireo-analytics' ),
							(string) $saved['blog_uri']
						)
					)
				);
			}
			throw new RuntimeException(
				esc_html(
					sprintf(
						/* translators: %s: error text returned by the Jetpack Stats API. */
						__( 'Jetpack Stats API refused the request: %s', 'vireo-analytics' ),
						$api_error
					)
				)
			);
		}

		$decoded = json_decode( $body );
		if ( $decoded === null ) {
			throw new RuntimeException( esc_html__( 'Unexpected (non-JSON) response from Jetpack Stats API.', 'vireo-analytics' ) );
		}

		return is_array( $decoded ) ? $decoded : [];
	}

	/**
	 * The message from a csv.php "Error: ..." page, or '' for any other body.
	 */
	public static function api_error( string $body ): string {
		$first = strtok( ltrim( $body ), "\n" );
		if ( $first === false || ! str_starts_with( $first, 'Error:' ) ) {
			return '';
		}
		return trim( substr( $first, strlen( 'Error:' ) ) );
	}

	/**
	 * Map HTTP status codes from the Jetpack API to human-readable errors.
	 * No-op on 2xx.
	 */
	private function raise_for_http_status( int $status ): void {
		if ( $status < 400 ) {
			return;
		}

		if ( $status === 401 || $status === 403 ) {
			throw new RuntimeException( esc_html__( 'Invalid or unauthorized API key. Copy your WordPress.com API key from Jetpack → Settings → Security → Akismet.', 'vireo-analytics' ) );
		}

		if ( $status === 429 ) {
			throw new RuntimeException( esc_html__( 'Jetpack Stats API is rate-limiting — please wait a minute and try again.', 'vireo-analytics' ) );
		}

		if ( $status >= 500 ) {
			throw new RuntimeException( esc_html__( 'Jetpack Stats API is unavailable right now. Please retry in a few minutes.', 'vireo-analytics' ) );
		}

		throw new RuntimeException(
			esc_html(
				sprintf(
					/* translators: %d: HTTP status code returned by the Jetpack API. */
					__( 'Jetpack Stats API returned an error (HTTP %d). Check your API key and blog URI.', 'vireo-analytics' ),
					$status
				)
			)
		);
	}

	// -------------------------------------------------------------------------
	//  Jetpack connection
	// -------------------------------------------------------------------------

	/**
	 * Query args for one window of daily lists: every row (max=0, as the
	 * WordPress.com Stats "view all" screens ask), one block per day.
	 *
	 * @return array<string, int|string>
	 */
	private static function connection_window( DateTimeImmutable $end, int $days ): array {
		return [
			'period' => 'day',
			'num'    => $days,
			'date'   => $end->format( 'Y-m-d' ),
			'max'    => 0,
		];
	}

	/**
	 * Query args for one window of day totals from stats/visits.
	 *
	 * @return array<string, int|string>
	 */
	private static function connection_visits_window( DateTimeImmutable $end, int $days ): array {
		return [
			'unit'        => 'day',
			'quantity'    => $days,
			'date'        => $end->format( 'Y-m-d' ),
			'stat_fields' => 'views',
		];
	}

	/**
	 * A stats/top-posts response in the csv.php postviews shape, so both
	 * routes map to rows the same way. Each day's `postviews` entry carries
	 * `id` (0 for "Home page / Archives"), `href` and `views`.
	 *
	 * @param array<string, mixed> $response
	 * @return array<int, object>
	 */
	public static function connection_postviews( array $response ): array {
		$out = [];
		foreach ( self::connection_days( $response ) as $date => $day ) {
			$views = [];
			foreach ( isset( $day['postviews'] ) && is_array( $day['postviews'] ) ? $day['postviews'] : [] as $pv ) {
				if ( ! is_array( $pv ) || ! isset( $pv['id'] ) ) {
					continue;
				}
				$views[] = (object) [
					'post_id'        => (int) $pv['id'],
					'post_permalink' => isset( $pv['href'] ) && is_string( $pv['href'] ) && '' !== $pv['href'] ? $pv['href'] : null,
					'views'          => (int) ( $pv['views'] ?? 0 ),
				];
			}
			$out[] = (object) [
				'date'      => $date,
				'postviews' => $views,
			];
		}
		return $out;
	}

	/**
	 * A stats/referrers response in the csv.php referrers shape. Each day
	 * holds `groups`: a group that names a site (by `url`, or a host-like
	 * `group` or `name`) counts its `total` there. A label group such as
	 * "Search Engines" is opened up into its `results`, and those into their
	 * `children`, until each count lands on a host.
	 *
	 * @param array<string, mixed> $response
	 * @return array<int, object>
	 */
	public static function connection_referrers( array $response ): array {
		$out = [];
		foreach ( self::connection_days( $response ) as $date => $day ) {
			$refs = [];
			foreach ( isset( $day['groups'] ) && is_array( $day['groups'] ) ? $day['groups'] : [] as $group ) {
				if ( is_array( $group ) ) {
					self::collect_referrer( $group, (int) ( $group['total'] ?? 0 ), $refs );
				}
			}
			$out[] = (object) [
				'date'      => $date,
				'referrers' => $refs,
			];
		}
		return $out;
	}

	/**
	 * @param array<string, mixed> $entry A group, result or child.
	 * @param array<int, object>   $refs  Collected referrers, appended to.
	 */
	private static function collect_referrer( array $entry, int $views, array &$refs ): void {
		$named = (object) array_intersect_key( $entry, array_flip( [ 'url', 'group', 'name' ] ) );
		if ( '' !== self::host_of_referrer( $named ) ) {
			$named->views = $views;
			$refs[]       = $named;
			return;
		}
		$inner = $entry['results'] ?? ( $entry['children'] ?? null );
		if ( ! is_array( $inner ) || ! isset( $inner[0] ) ) {
			return;
		}
		foreach ( $inner as $child ) {
			if ( is_array( $child ) ) {
				self::collect_referrer( $child, (int) ( $child['views'] ?? 0 ), $refs );
			}
		}
	}

	/**
	 * The `days` blocks of a daily list, keyed by real dates only.
	 *
	 * @param array<string, mixed> $response
	 * @return array<string, array<string, mixed>>
	 */
	private static function connection_days( array $response ): array {
		$days = [];
		foreach ( isset( $response['days'] ) && is_array( $response['days'] ) ? $response['days'] : [] as $date => $day ) {
			if ( is_array( $day ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $date ) ) {
				$days[ (string) $date ] = $day;
			}
		}
		ksort( $days );
		return $days;
	}

	/**
	 * Read one stats resource as this site, over its Jetpack connection.
	 *
	 * @param array<string, int|string> $args
	 * @return array<string, mixed> Decoded body.
	 */
	private function call_connection( string $resource, array $args ): array {
		$blog_id = self::connection_blog_id();
		if ( $blog_id <= 0 || ! class_exists( self::CLIENT ) ) {
			throw new RuntimeException( esc_html__( 'This import reads Jetpack Stats through the site\'s Jetpack connection. Reconnect Jetpack, or import with a WordPress.com API key.', 'vireo-analytics' ) );
		}

		$client = self::CLIENT;
		$result = $client::wpcom_json_api_request_as_blog(
			sprintf( '/sites/%d/stats/%s?%s', $blog_id, $resource, http_build_query( $args ) ),
			self::CONNECTION_API_VERSION,
			[ 'timeout' => self::REMOTE_TIMEOUT ]
		);

		if ( is_wp_error( $result ) ) {
			throw new RuntimeException(
				esc_html(
					sprintf(
						/* translators: %s: HTTP error detail returned by WP_Error. */
						__( 'Could not reach WordPress.com through the Jetpack connection: %s', 'vireo-analytics' ),
						$result->get_error_message()
					)
				)
			);
		}

		$status  = (int) wp_remote_retrieve_response_code( $result );
		$decoded = json_decode( (string) wp_remote_retrieve_body( $result ), true );
		$code    = is_array( $decoded ) && isset( $decoded['error'] ) && is_string( $decoded['error'] ) ? $decoded['error'] : '';

		$token_errors = [ 'missing_token', 'no_possible_tokens', 'malformed_token', 'invalid_token', 'unknown_token', 'signature_mismatch', 'unauthorized', 'authorization_required' ];
		if ( 401 === $status || 403 === $status || in_array( $code, $token_errors, true ) ) {
			throw new RuntimeException( esc_html__( 'WordPress.com didn\'t accept this site\'s Jetpack connection. Reconnect Jetpack, or import with a WordPress.com API key.', 'vireo-analytics' ) );
		}
		if ( 429 === $status ) {
			throw new RuntimeException( esc_html__( 'Jetpack Stats API is rate-limiting — please wait a minute and try again.', 'vireo-analytics' ) );
		}
		if ( $status >= 500 ) {
			throw new RuntimeException( esc_html__( 'Jetpack Stats API is unavailable right now. Please retry in a few minutes.', 'vireo-analytics' ) );
		}
		if ( $status >= 400 || '' !== $code ) {
			$detail = is_array( $decoded ) && isset( $decoded['message'] ) && is_string( $decoded['message'] ) ? $decoded['message'] : $code;
			if ( false !== stripos( $detail, 'stats module' ) ) {
				throw new RuntimeException( esc_html__( 'Jetpack Stats is turned off on this site, so WordPress.com won\'t share its history. Turn on Jetpack Stats in Jetpack\'s settings while the import runs, then turn it off again once it finishes.', 'vireo-analytics' ) );
			}
			throw new RuntimeException(
				esc_html(
					sprintf(
						/* translators: 1: HTTP status code, 2: error text returned by WordPress.com. */
						__( 'Jetpack Stats API returned an error (HTTP %1$d): %2$s', 'vireo-analytics' ),
						$status,
						$detail
					)
				)
			);
		}
		if ( ! is_array( $decoded ) ) {
			throw new RuntimeException( esc_html__( 'Unexpected (non-JSON) response from Jetpack Stats API.', 'vireo-analytics' ) );
		}
		return $decoded;
	}

	// -------------------------------------------------------------------------
	//  Field extraction
	// -------------------------------------------------------------------------

	/**
	 * Resolve a canonical URL path for a post view. Priority:
	 *   1. post_permalink field returned by newer Jetpack responses
	 *   2. local get_permalink() for the post_id (best for imports on the
	 *      same site the data was collected for)
	 *   3. `/?p=ID` as a last resort so the row isn't dropped
	 *
	 * @param object $pv
	 */
	private function path_for_post( int $post_id, $pv ): string {
		$permalink = isset( $pv->post_permalink ) && is_string( $pv->post_permalink ) ? $pv->post_permalink : null;
		$local     = null;
		if ( null === $permalink && $post_id > 0 ) {
			$local = get_permalink( $post_id );
			$local = is_string( $local ) ? $local : null;
		}
		return self::path_for( $post_id, $permalink, $local );
	}

	/**
	 * The path Jetpack reports for "Home page / Archives": its post ID 0 is
	 * the front page and every archive as one bucket. It is stored under this
	 * fixed path, the one older imports already wrote, rather than under "/":
	 * the live tracker's "/" rows are the home page alone, so merging them
	 * would overstate the home page and lose the archives. Dashboard labels
	 * the path as what it is.
	 */
	public const HOME_ARCHIVES_PATH = '/?p=0';

	/**
	 * Pure: the stored path for a post view, given what Jetpack sent and what
	 * the local site knows. Post 0 used to fall through to '' and be dropped,
	 * which lost the home page and archive views from every import.
	 */
	public static function path_for( int $post_id, ?string $permalink, ?string $local ): string {
		if ( 0 === $post_id ) {
			return self::HOME_ARCHIVES_PATH;
		}
		if ( $post_id < 0 ) {
			return '';
		}
		foreach ( [ $permalink, $local ] as $candidate ) {
			if ( null === $candidate || '' === $candidate ) {
				continue;
			}
			$path = wp_parse_url( $candidate, PHP_URL_PATH );
			if ( is_string( $path ) && '' !== $path ) {
				return $path;
			}
		}
		return '/?p=' . $post_id;
	}

	/**
	 * Teasing a host out of a referrer entry. The Jetpack payload has changed
	 * shape across versions — newer responses put the URL in `url`, older
	 * ones use `value` or `group` or a mix. Try each in order and return the
	 * first candidate that resolves to a real host.
	 *
	 * @param mixed $ref
	 */
	private static function host_of_referrer( $ref ): string {
		if ( ! is_object( $ref ) ) {
			return '';
		}

		static $fields = [ 'url', 'value', 'group', 'name', 'referrer', 'domain' ];

		foreach ( $fields as $field ) {
			if ( ! isset( $ref->{$field} ) || ! is_string( $ref->{$field} ) ) {
				continue;
			}
			$host = self::as_bare_host( $ref->{$field} );
			if ( $host !== '' ) {
				return $host;
			}
		}

		return '';
	}

	/**
	 * Reduce an arbitrary referrer string (URL, bare host, or grouped label
	 * like "Search Engines") to a lowercase host with the `www.` prefix
	 * stripped. Returns '' for anything that doesn't look host-like.
	 */
	private static function as_bare_host( string $value ): string {
		$value = trim( $value );
		if ( $value === '' ) {
			return '';
		}

		// Grouped labels have neither a dot nor a slash — reject early.
		if ( strpos( $value, '.' ) === false && strpos( $value, '/' ) === false ) {
			return '';
		}

		// parse_url is forgiving with schemeless input but occasionally
		// surprising; prefixing http:// normalizes behaviour.
		if ( strpos( $value, '://' ) === false ) {
			$value = 'http://' . $value;
		}

		$host = wp_parse_url( $value, PHP_URL_HOST );
		if ( ! is_string( $host ) || $host === '' ) {
			return '';
		}

		$host = strtolower( $host );
		if ( str_starts_with( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}
		return $host;
	}
}
