<?php

namespace VireoAnalytics\Importers;

defined( 'ABSPATH' ) || exit;

/**
 * Import history from Matomo for WordPress.
 *
 * The plugin keeps Matomo's own log tables in this database, prefixed with
 * `matomo_`. Matomo's Reporting HTTP API isn't served inside WordPress, so
 * the history is read from those tables directly, the way the other
 * same-database importers do.
 *
 * `log_visit` holds one row per visit (referrer, country, browser, system,
 * device type), `log_link_visit_action` one row per action, and `log_action`
 * the URL behind each action. Times are stored in UTC and bucketed here in the
 * site's timezone. Matomo for WordPress tracks one site per install, id 1.
 */
final class Matomo_WP_Importer extends Importer_Base {

	private const SITE_ID = 1;

	/** log_action.type values. */
	private const ACTION_PAGE     = 1;
	private const ACTION_OUTLINK  = 2;
	private const ACTION_DOWNLOAD = 3;

	/** log_visit.referer_type values worth a referrer row: search, website, social, AI assistant. */
	private const REFERRER_TYPES = [ 2, 3, 7, 8 ];

	/** log_action.url_prefix: the scheme and www. the stored URL had in front of it. */
	private const URL_PREFIXES = [ 'http://', 'http://www.', 'https://', 'https://www.' ];

	public function slug(): string {
		return 'matomo-wp';
	}

	public function name(): string {
		return __( 'Matomo for WordPress', 'vireo-analytics' );
	}

	private function visit_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'matomo_log_visit';
	}

	private function action_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'matomo_log_link_visit_action';
	}

	private function url_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'matomo_log_action';
	}

	private function tz(): \DateTimeZone {
		return function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );
	}

	/**
	 * Every local day that has a visit start or an action, oldest first. Times
	 * are read as distinct quarter hours, which keeps the query small while
	 * letting each one land on its own day under the timezone's rules of the
	 * time, daylight saving included.
	 *
	 * @return string[]
	 */
	private function local_days(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT DATE(visit_first_action_time) AS d, HOUR(visit_first_action_time) AS h, FLOOR(MINUTE(visit_first_action_time) / 15) AS q FROM %i WHERE idsite = %d
				 UNION
				 SELECT DATE(server_time), HOUR(server_time), FLOOR(MINUTE(server_time) / 15) FROM %i WHERE idsite = %d',
				$this->visit_table(),
				self::SITE_ID,
				$this->action_table(),
				self::SITE_ID
			),
			ARRAY_A
		);
		$stamps = [];
		foreach ( $rows as $r ) {
			$stamps[] = sprintf( '%s %02d:%02d:00', $r['d'], (int) $r['h'], 15 * (int) $r['q'] );
		}
		return self::local_dates( $stamps, $this->tz() );
	}

	/** Each network site has its own Matomo site id, which this importer doesn't resolve. */
	public function is_available(): bool {
		return ! is_multisite() && self::table_has_rows( $this->visit_table() );
	}

	public function count_records(): int {
		if ( ! $this->is_available() ) {
			return 0;
		}
		return count( $this->local_days() );
	}

	/**
	 * @param array<string,mixed> $params
	 * @return array<string,mixed>
	 */
	public function import_chunk( array $params, int $offset, int $limit ): array {
		global $wpdb;

		if ( ! $this->is_available() ) {
			return [
				'done'        => true,
				'processed'   => 0,
				'total'       => 0,
				'next_offset' => 0,
				'label'       => __( 'No Matomo for WordPress data found.', 'vireo-analytics' ),
			];
		}

		$visits  = $this->visit_table();
		$actions = $this->action_table();
		$urls    = $this->url_table();
		$limit   = max( 1, min( 30, $limit ) );
		$tz      = $this->tz();
		$site    = self::SITE_ID;
		$all     = $this->local_days();
		$total   = count( $all );
		$dates   = array_slice( $all, $offset, $limit );

		if ( ! $dates ) {
			return [
				'done'        => true,
				'processed'   => $offset,
				'total'       => $total,
				'next_offset' => $offset,
				'label'       => __( 'Matomo for WordPress import complete.', 'vireo-analytics' ),
			];
		}

		$site_host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );

		foreach ( $dates as $date ) {
			$date = (string) $date;
			[ $from, $to ] = self::utc_bounds( $date, $tz );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- import source
			$visitors = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(DISTINCT idvisitor) FROM %i WHERE idsite = %d AND visit_first_action_time >= %s AND visit_first_action_time < %s',
					$visits,
					$site,
					$from,
					$to
				)
			);

			$pages = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT a.name AS name, COUNT(*) AS pageviews, COUNT(DISTINCT v.idvisitor) AS visitors
					 FROM %i v JOIN %i a ON a.idaction = v.idaction_url
					 WHERE v.idsite = %d AND a.type = %d AND v.server_time >= %s AND v.server_time < %s
					 GROUP BY a.idaction, a.name',
					$actions,
					$urls,
					$site,
					self::ACTION_PAGE,
					$from,
					$to
				),
				ARRAY_A
			);

			$refs = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT referer_name, referer_url, COUNT(*) AS pageviews, COUNT(DISTINCT idvisitor) AS visitors
					 FROM %i
					 WHERE idsite = %d AND visit_first_action_time >= %s AND visit_first_action_time < %s
					   AND referer_type IN (' . implode( ',', array_fill( 0, count( self::REFERRER_TYPES ), '%d' ) ) . ')
					 GROUP BY referer_name, referer_url',
					array_merge( [ $visits, $site, $from, $to ], self::REFERRER_TYPES )
				),
				ARRAY_A
			);

			$geo = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT v.location_country AS country, COUNT(*) AS pageviews, COUNT(DISTINCT v.idvisitor) AS visitors
					 FROM %i la JOIN %i a ON a.idaction = la.idaction_url JOIN %i v ON v.idvisit = la.idvisit AND v.idsite = la.idsite
					 WHERE la.idsite = %d AND a.type = %d AND la.server_time >= %s AND la.server_time < %s
					 GROUP BY v.location_country',
					$actions,
					$urls,
					$visits,
					$site,
					self::ACTION_PAGE,
					$from,
					$to
				),
				ARRAY_A
			);

			$tech = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT v.config_browser_name AS browser, v.config_os AS os, v.config_device_type AS device, COUNT(*) AS pageviews, COUNT(DISTINCT v.idvisitor) AS visitors
					 FROM %i la JOIN %i a ON a.idaction = la.idaction_url JOIN %i v ON v.idvisit = la.idvisit AND v.idsite = la.idsite
					 WHERE la.idsite = %d AND a.type = %d AND la.server_time >= %s AND la.server_time < %s
					 GROUP BY v.config_browser_name, v.config_os, v.config_device_type',
					$actions,
					$urls,
					$visits,
					$site,
					self::ACTION_PAGE,
					$from,
					$to
				),
				ARRAY_A
			);

			$clicks = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT a.name AS name, a.type AS type, a.url_prefix AS url_prefix, COUNT(*) AS hits, COUNT(DISTINCT v.idvisitor) AS visitors
					 FROM %i v JOIN %i a ON a.idaction = v.idaction_url
					 WHERE v.idsite = %d AND a.type IN (%d, %d) AND v.server_time >= %s AND v.server_time < %s
					 GROUP BY a.idaction, a.name, a.type, a.url_prefix',
					$actions,
					$urls,
					$site,
					self::ACTION_OUTLINK,
					self::ACTION_DOWNLOAD,
					$from,
					$to
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

			$page_rows = self::page_rows( $date, $pages );
			$total_pv  = 0;
			foreach ( $page_rows as $i => $row ) {
				$total_pv                   += $row['pageviews'];
				$page_rows[ $i ]['post_id']  = (int) url_to_postid( home_url( $row['path'] ) );
			}

			$this->upsert_site_stats( $date, $visitors, $total_pv );
			$this->upsert_post_stats_bulk( $page_rows );
			$this->upsert_referrer_stats_bulk( self::referrer_rows( $date, $refs, $site_host ) );

			foreach ( self::country_rows( $geo ) as $code => $counts ) {
				$this->upsert_geo_stats( $date, (string) $code, $counts['visitors'], $counts['pageviews'] );
			}
			foreach ( self::device_rows( $date, $tech ) as $r ) {
				$this->upsert_device_stats( $date, $r['browser'], $r['os'], $r['device_type'], $r['visitors'], $r['pageviews'] );
			}
			$this->upsert_event_stats_bulk( self::event_rows( $date, $clicks, $site_host ) );

			$this->assert_no_db_error();
		}

		$next = $offset + count( $dates );

		return [
			'done'        => $next >= $total,
			'processed'   => $next,
			'total'       => $total,
			'next_offset' => $next,
			/* translators: 1: days imported, 2: total days. */
			'label'       => sprintf( _n( 'Imported %1$d of %2$d day from Matomo for WordPress.', 'Imported %1$d of %2$d days from Matomo for WordPress.', $total, 'vireo-analytics' ), $next, $total ),
		];
	}

	public function carries(): string {
		return __( 'Brings across daily pageviews and visitors, your pages, referrers, countries, browsers, operating systems, device types, downloads and outbound clicks.', 'vireo-analytics' );
	}

	/**
	 * The UTC datetimes that bound one local day.
	 *
	 * @return array{0:string,1:string}
	 */
	public static function utc_bounds( string $date, \DateTimeZone $tz ): array {
		$utc  = new \DateTimeZone( 'UTC' );
		$next = gmdate( 'Y-m-d', (int) strtotime( $date . ' 00:00:00 UTC' ) + 86400 );
		return [
			( new \DateTimeImmutable( $date . ' 00:00:00', $tz ) )->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
			( new \DateTimeImmutable( $next . ' 00:00:00', $tz ) )->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
		];
	}

	/**
	 * The distinct local dates, oldest first, that a list of UTC datetimes fall on.
	 *
	 * @param string[] $utc_times
	 * @return string[]
	 */
	public static function local_dates( array $utc_times, \DateTimeZone $tz ): array {
		$utc  = new \DateTimeZone( 'UTC' );
		$days = [];
		foreach ( $utc_times as $t ) {
			$days[ ( new \DateTimeImmutable( (string) $t, $utc ) )->setTimezone( $tz )->format( 'Y-m-d' ) ] = true;
		}
		ksort( $days );
		return array_map( 'strval', array_keys( $days ) );
	}

	/**
	 * Matomo stores a page as "host/path?query" with the scheme and www. split
	 * off into url_prefix. Vireo keys pages on the path alone.
	 */
	public static function path_of_action( string $name ): string {
		$slash = strpos( $name, '/' );
		$path  = false === $slash ? '/' : substr( $name, $slash );
		$path  = (string) strtok( $path, '?#' );
		return '' === $path ? '/' : \VireoAnalytics\Collector::clip( $path, 500 );
	}

	/**
	 * @param array<int, array{name:string, pageviews:int|string, visitors:int|string}> $raw
	 * @return array<int, array{date:string,path:string,pageviews:int,visitors:int}>
	 */
	public static function page_rows( string $date, array $raw ): array {
		$out = [];
		foreach ( $raw as $r ) {
			$out[] = [
				'date'      => $date,
				'path'      => self::path_of_action( (string) $r['name'] ),
				'pageviews' => (int) $r['pageviews'],
				'visitors'  => (int) $r['visitors'],
			];
		}
		return self::merge_rows( $out, [ 'path' ], [ 'pageviews', 'visitors' ] );
	}

	/**
	 * A search engine's visit is filed under the page it sent the reader from;
	 * a website under its host. An encrypted search leaves only a name such as
	 * "Google", which isn't a host and is left out.
	 *
	 * @param array<int, array{referer_name:?string, referer_url:?string, pageviews:int|string, visitors:int|string}> $raw
	 * @return array<int, array{date:string,host:string,pageviews:int,visitors:int}>
	 */
	public static function referrer_rows( string $date, array $raw, string $self_host ): array {
		$out = [];
		foreach ( $raw as $r ) {
			$host = self::referrer_host( (string) ( $r['referer_url'] ?? '' ), $self_host );
			if ( '' === $host ) {
				$host = self::referrer_host( (string) ( $r['referer_name'] ?? '' ), $self_host );
			}
			if ( '' === $host ) {
				continue;
			}
			$out[] = [
				'date'      => $date,
				'host'      => $host,
				'pageviews' => (int) $r['pageviews'],
				'visitors'  => (int) $r['visitors'],
			];
		}
		return self::merge_rows( $out, [ 'host' ], [ 'pageviews', 'visitors' ] );
	}

	/**
	 * Matomo stores countries as lower case ISO codes, and "xx" for unknown.
	 *
	 * @param array<int, array{country:?string, pageviews:int|string, visitors:int|string}> $raw
	 * @return array<string, array{pageviews:int,visitors:int}>
	 */
	public static function country_rows( array $raw ): array {
		$out = [];
		foreach ( $raw as $r ) {
			$code = strtoupper( trim( (string) ( $r['country'] ?? '' ) ) );
			if ( 1 !== preg_match( '/^[A-Z]{2}$/', $code ) || 'XX' === $code ) {
				continue;
			}
			$out[ $code ]['pageviews'] = ( $out[ $code ]['pageviews'] ?? 0 ) + (int) $r['pageviews'];
			$out[ $code ]['visitors']  = ( $out[ $code ]['visitors'] ?? 0 ) + (int) $r['visitors'];
		}
		return $out;
	}

	/**
	 * Matomo stores short codes (CH, WIN, 1) from its device detector.
	 *
	 * @param array<int, array{browser:?string, os:?string, device:int|string|null, pageviews:int|string, visitors:int|string}> $raw
	 * @return array<int, array{date:string,browser:string,os:string,device_type:string,pageviews:int,visitors:int}>
	 */
	public static function device_rows( string $date, array $raw ): array {
		$named = [];
		foreach ( $raw as $r ) {
			$named[] = [
				'browser'   => self::browser_name( (string) ( $r['browser'] ?? '' ) ),
				'os'        => self::os_name( (string) ( $r['os'] ?? '' ) ),
				'device'    => self::device_name( $r['device'] ?? null ),
				'pageviews' => (int) $r['pageviews'],
				'visitors'  => (int) $r['visitors'],
			];
		}
		return self::tech_rows( $date, $named );
	}

	public static function browser_name( string $code ): string {
		$names = [
			'CH' => 'Chrome',
			'CM' => 'Chrome Mobile',
			'CI' => 'Chrome Mobile iOS',
			'CR' => 'Chromium',
			'FF' => 'Firefox',
			'FM' => 'Firefox Mobile',
			'FK' => 'Firefox Focus',
			'FR' => 'Firefox Rocket',
			'SF' => 'Safari',
			'MF' => 'Mobile Safari',
			'PS' => 'Microsoft Edge',
			'IE' => 'Internet Explorer',
			'IM' => 'IE Mobile',
			'OP' => 'Opera',
			'OM' => 'Opera Mobile',
			'OI' => 'Opera Mini',
			'SB' => 'Samsung Browser',
		];
		return $names[ strtoupper( trim( $code ) ) ] ?? '';
	}

	public static function os_name( string $code ): string {
		$code = strtoupper( trim( $code ) );
		if ( in_array( $code, [ 'LIN', 'ARL', 'DEB', 'UBT', 'FED', 'MIN', 'KBT', 'XBT', 'LBT', 'KNO', 'RHT', 'MDR', 'GNT', 'CES' ], true ) ) {
			return 'GNU/Linux';
		}
		$names = [
			'WIN' => 'Windows',
			'MAC' => 'Mac',
			'IOS' => 'iOS',
			'AND' => 'Android',
			'COS' => 'Chrome OS',
			'CRS' => 'Chrome OS',
		];
		return $names[ $code ] ?? '';
	}

	/** @param int|string|null $type */
	public static function device_name( $type ): string {
		if ( null === $type || '' === $type ) {
			return '';
		}
		$names = [
			0  => 'desktop',
			1  => 'smartphone',
			2  => 'tablet',
			10 => 'phablet',
		];
		return $names[ (int) $type ] ?? '';
	}

	/**
	 * Outbound clicks by host and downloads by file name.
	 *
	 * @param array<int, array{name:string, type:int|string, url_prefix:int|string|null, hits:int|string, visitors:int|string}> $raw
	 * @return array<int, array{date:string,name:string,value:string,count:int,unique_count:int}>
	 */
	public static function event_rows( string $date, array $raw, string $self_host ): array {
		$out = [];
		foreach ( $raw as $r ) {
			$prefix = null === ( $r['url_prefix'] ?? null ) ? -1 : (int) $r['url_prefix'];
			$url    = ( self::URL_PREFIXES[ $prefix ] ?? 'https://' ) . (string) $r['name'];
			if ( self::ACTION_DOWNLOAD === (int) $r['type'] ) {
				$name  = 'download';
				$value = self::download_name( $url );
			} else {
				$name  = 'outbound';
				$value = self::outbound_host( $url, $self_host );
			}
			if ( '' === $value ) {
				continue;
			}
			$out[] = [
				'date'         => $date,
				'name'         => $name,
				'value'        => $value,
				'count'        => (int) $r['hits'],
				'unique_count' => (int) $r['visitors'],
			];
		}
		return self::merge_rows( $out, [ 'name', 'value' ], [ 'count', 'unique_count' ] );
	}
}
