<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * Traffic guards the aggregator runs on each pageview before it counts:
 * the per-visitor and per-IP daily caps, the new-path cap, bursts, the
 * datacentre filter and the public-post check, plus the load counters they
 * read and update.
 *
 * Mixed into Aggregator, so these methods share its run state.
 */
trait Aggregator_Guards {

	/**
	 * Count a pageview with the bots instead of the readers.
	 *
	 * over_daily_cap() adds every view it lets through to the visitor's load,
	 * which is what a time or vitals report is held to. A view filtered after
	 * that is marked against the same path and visitor, so counted_views()
	 * leaves it out and its reports are dropped. $took_view is false when the
	 * view never reached the load.
	 */
	private function filter_pageview( string $category, string $date, int $ts, string $path, string $visitor_hash, bool $took_view = true ): void {
		$bucket = $this->bot_rollup[ $date ][ $category ] ??= (object) [ 'hits' => 0 ];
		$bucket->hits++;

		if ( $took_view && '' !== $visitor_hash && self::table_ready( Sites::table( 'visitor_load' ) ) ) {
			$key = md5( 'bot|' . $path . '|' . $visitor_hash );
			$this->load_count( $date, $key );
			$this->add_load( $date, $key, 1 );
		}

		if ( has_action( 'vireo_pageview_filtered' ) ) {
			/**
			 * Fires for each pageview counted as a bot instead of a reader.
			 *
			 * The rollups never see these hits, so anything keeping its own
			 * per-visitor record (a live view, sessions, entry and exit pages)
			 * listens here to leave the same visitor out.
			 *
			 * @since 0.31.3
			 *
			 * @param string $category Bot category, as in Bot_Filter::categories(): 'repeat', 'burst', 'automation' and so on.
			 * @param array  $hit {
			 *     @type string $date         Site-local bucket date, Y-m-d.
			 *     @type int    $ts           Unix timestamp of the hit.
			 *     @type string $path         Canonical path.
			 *     @type string $visitor_hash Salted visitor hash, may be ''.
			 *     @type int    $site         Site in context, Sites::current().
			 * }
			 */
			do_action(
				'vireo_pageview_filtered',
				$category,
				[
					'date'         => $date,
					'ts'           => $ts,
					'path'         => $path,
					'visitor_hash' => $visitor_hash,
					'site'         => Sites::current(),
				]
			);
		}
	}

	/** Views of a path a visitor has added to the counts today: those over_daily_cap() let through, less those filtered after it. */
	private function counted_views( string $date, string $path, string $visitor_hash ): int {
		return $this->load_count( $date, md5( 'load|' . $path . '|' . $visitor_hash ) )
			- $this->load_count( $date, md5( 'bot|' . $path . '|' . $visitor_hash ) );
	}

	private function datacenter_filter_on(): bool {
		if ( null === $this->datacenter_filter ) {
			$this->datacenter_filter = ! empty( vireo_get_settings()['datacenter_filter'] );
		}

		return $this->datacenter_filter;
	}

	/**
	 * Whether a post is one a visitor could have seen: published (a password
	 * is fine) and of a type with a public URL. Anything else is not a page
	 * someone viewed, whatever the beacon claims.
	 */
	private function post_is_public( int $post_id ): bool {
		if ( ! isset( $this->post_is_public[ $post_id ] ) ) {
			$this->post_is_public[ $post_id ] = is_post_publicly_viewable( $post_id );
		}

		return $this->post_is_public[ $post_id ];
	}

	/**
	 * Count this pageview against the visitor's daily allowance, and say whether
	 * it is past the cap: too many views of one path, or too many in total.
	 */
	private function over_daily_cap( string $date, string $path, string $visitor_hash ): bool {
		/**
		 * Most pageviews one visitor can add to the counts in a day.
		 *
		 * @param int $cap Default 50. Zero or less disables the cap.
		 */
		$day_cap = (int) apply_filters( 'vireo_visitor_daily_cap', 50 );
		/**
		 * Most views of a single path one visitor can add in a day.
		 *
		 * @param int $cap Default 5. Zero or less disables the cap.
		 */
		$path_cap = (int) apply_filters( 'vireo_visitor_path_cap', 5 );

		// Until the schema upgrade has created the table (it runs on the next
		// admin or CLI request), count everything rather than fail the flush.
		if ( ! self::table_ready( Sites::table( 'visitor_load' ) ) ) {
			return false;
		}

		$day_key  = md5( 'load|' . $visitor_hash );
		$path_key = md5( 'load|' . $path . '|' . $visitor_hash );

		$day  = $this->load_count( $date, $day_key );
		$seen = $this->load_count( $date, $path_key );

		if ( ( $day_cap > 0 && $day >= $day_cap ) || ( $path_cap > 0 && $seen >= $path_cap ) ) {
			return true;
		}

		foreach ( [ $day_key, $path_key ] as $key ) {
			$this->add_load( $date, $key, 1 );
		}

		return false;
	}

	/**
	 * Count this pageview against its address's daily allowance. The key is a
	 * keyed hash of the address alone (an IPv6 address by its /64), so changing
	 * user agent or moving within a network doesn't reset it.
	 */
	private function over_ip_cap( string $date, string $ip ): bool {
		/**
		 * Most pageviews one address can add to the counts in a day.
		 *
		 * Generous, because an office or a mobile carrier puts many readers
		 * behind one address.
		 *
		 * @param int $cap Default 5000. Zero or less disables the cap.
		 */
		$cap = (int) apply_filters( 'vireo_ip_daily_cap', 5000 );
		if ( $cap <= 0 || ! self::table_ready( Sites::table( 'visitor_load' ) ) ) {
			return false;
		}

		$bucket = vireo_rate_limit_key( $ip );
		if ( '' === $bucket ) {
			return false;
		}

		$key = md5( 'load|ip|' . hash_hmac( 'sha256', $bucket, wp_salt( 'auth' ) ) );
		if ( $this->load_count( $date, $key ) >= $cap ) {
			return true;
		}

		$this->add_load( $date, $key, 1 );

		return false;
	}

	/**
	 * Whether this page would be a new row past the day's allowance of new
	 * pages. The path comes from the visitor's browser, so without a ceiling
	 * one client can write a different page into the reports with every
	 * request. A page already stored, or already seen today, never counts. A
	 * page that really is the post it names (its permalink, or a pagination
	 * variant of it) is limited per post instead, which is how many addresses
	 * a single post legitimately answers on. Every other new page is charged
	 * to the day's allowance, and a post ID on such a page is ignored, since
	 * the client chooses both.
	 */
	private function over_new_path_cap( string $date, string $path, int $post_id ): bool {
		/**
		 * Most new pages that don't belong to a post (archives, search results,
		 * custom URLs) that can be added to the reports in a day. Raise it with
		 * this filter if a large site reaches it; the Site Health screen says
		 * when that happens.
		 *
		 * @param int $cap Default 2000. Zero or less disables the cap.
		 */
		$day_cap = (int) apply_filters( 'vireo_max_new_paths_per_day', 2000 );
		/**
		 * Most distinct addresses one post can be reported under in a day.
		 *
		 * @param int $cap Default 20. Zero or less disables the cap.
		 */
		$post_cap = (int) apply_filters( 'vireo_max_new_paths_per_post', 20 );

		if ( ( $day_cap <= 0 && $post_cap <= 0 ) || ! self::table_ready( Sites::table( 'visitor_load' ) ) ) {
			return false;
		}

		$path_key = md5( 'load|path|' . $path );
		if ( $this->load_count( $date, $path_key ) > 0 ) {
			return false;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- dictionary lookup, once per path per run
		if ( $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE path = %s LIMIT 1', Sites::table( 'paths' ), $path ) ) ) {
			$this->add_load( $date, $path_key, 1 );
			return false;
		}

		$post_key = '';
		if ( $post_id > 0 && ! Sites::is_connected() ) {
			$permalink = (string) wp_parse_url( (string) get_permalink( $post_id ), PHP_URL_PATH );
			$home      = rtrim( $permalink, '/' );
			$visited   = rtrim( $path, '/' );
			if ( '' !== $home && ( $visited === $home || str_starts_with( $visited, $home . '/' ) ) ) {
				$post_key = md5( 'load|newpaths|' . $post_id );
			}
		}

		if ( '' !== $post_key ) {
			if ( $post_cap > 0 && $this->load_count( $date, $post_key ) >= $post_cap ) {
				return true;
			}
			$this->add_load( $date, $path_key, 1 );
			$this->add_load( $date, $post_key, 1 );

			return false;
		}

		$day_key = md5( 'load|newpaths|0' );
		if ( $day_cap > 0 && $this->load_count( $date, $day_key ) >= $day_cap ) {
			return true;
		}
		$this->add_load( $date, $path_key, 1 );
		$this->add_load( $date, $day_key, 1 );

		return false;
	}

	private function load_count( string $date, string $key ): int {
		global $wpdb;

		$cache_key = $date . '|' . $key;
		if ( ! isset( $this->load[ $cache_key ] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- counter state, seeded once per key per run
			$this->load[ $cache_key ] = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT hits FROM %i WHERE date = %s AND dedupe_key = %s',
					Sites::table( 'visitor_load' ),
					$date,
					$key
				)
			);
		}

		return $this->load[ $cache_key ];
	}

	/** Raise a counter already read through load_count(), and queue its write. */
	private function add_load( string $date, string $key, int $increment ): void {
		$this->load[ $date . '|' . $key ]       = ( $this->load[ $date . '|' . $key ] ?? 0 ) + $increment;
		$this->load_delta[ $date . '|' . $key ] = ( $this->load_delta[ $date . '|' . $key ] ?? 0 ) + $increment;
	}

	/**
	 * Whether a direct landing is past a burst: more landings on this page
	 * from this browser, OS and device type than its window's threshold,
	 * while it makes up most of the page's direct landings and nearly all of
	 * its visitors stop at one page. Two windows, the hour and the day, each
	 * with its own counts; a hit is a burst when either says so. Only the
	 * excess is a bot; the hits up to a threshold count.
	 *
	 * The hour's threshold is max(floor, multiplier x the usual hourly level),
	 * the day's is max(day_floor, day_multiplier x the usual day). The day window
	 * catches a burst spread thinly enough to stay under the hourly floor.
	 *
	 * Built for a case seen in November 2026: about 1,850 headless Chrome on
	 * Windows hits to a home page in a day from residential proxies, one per
	 * address, so no per-address cap or hosting range caught them. A real
	 * surge keeps counting: a referrer skips the rule (the caller checks), a
	 * crowd on mixed devices fails the share of the page, and readers who go
	 * on to a second page fail the one-page share.
	 *
	 * The counts live in va_visitor_load, keyed by hour or day, like the
	 * daily caps. The one-page share is per browser, OS and device type across
	 * all pages for the window, since a second pageview doesn't say where the
	 * visit landed. The usual level is the median day of direct pageviews from
	 * the same browser, OS and device type over the previous two weeks. It
	 * covers all pages, so it is never below this page's.
	 */
	private function over_burst( string $date, int $hour, string $path, string $device ): bool {
		/**
		 * Thresholds for the burst rule.
		 *
		 * @param array{floor:int, day_floor:int, multiplier:float, day_multiplier:float, baseline_days:int, single_page:float, cohort_share:float} $limits
		 *        A floor or day_floor of zero or less turns that window off.
		 */
		$limits = (array) apply_filters(
			'vireo_burst_thresholds',
			[
				'floor'          => self::BURST_FLOOR,
				'day_floor'      => self::BURST_DAY_FLOOR,
				'multiplier'     => self::BURST_MULTIPLIER,
				'day_multiplier' => self::BURST_DAY_MULTIPLIER,
				'baseline_days'  => self::BURST_BASELINE_DAYS,
				'single_page'    => self::BURST_SINGLE_PAGE,
				'cohort_share'   => self::BURST_COHORT_SHARE,
			]
		);

		// Without the bounce counts the one-page share is unknown, so count.
		if ( ! self::bounce_counted( $date ) || ! self::table_ready( Sites::table( 'visitor_load' ) ) ) {
			return false;
		}

		// Window key => [ floor, windows in a day, multiplier ].
		$windows = [
			(string) $hour => [ (int) ( $limits['floor'] ?? self::BURST_FLOOR ), 24, (float) ( $limits['multiplier'] ?? self::BURST_MULTIPLIER ) ],
			'day'          => [ (int) ( $limits['day_floor'] ?? self::BURST_DAY_FLOOR ), 1, (float) ( $limits['day_multiplier'] ?? self::BURST_DAY_MULTIPLIER ) ],
		];
		$days    = max( 1, (int) ( $limits['baseline_days'] ?? self::BURST_BASELINE_DAYS ) );
		$burst   = false;

		foreach ( $windows as $window => [ $floor, $per_day, $multiplier ] ) {
			if ( $floor <= 0 ) {
				continue;
			}

			$cohort_key = md5( 'burst|' . $window . '|' . $path . '|' . $device );
			$page_key   = md5( 'burst|' . $window . '|' . $path );
			$cohort     = $this->load_count( $date, $cohort_key ) + 1;
			$page       = $this->load_count( $date, $page_key ) + 1;
			$this->add_load( $date, $cohort_key, 1 );
			$this->add_load( $date, $page_key, 1 );

			if ( $burst || $cohort <= $floor ) {
				continue;
			}

			$threshold = max( $floor, $multiplier * $this->burst_baseline( $date, $device, $days ) / $per_day );
			if ( $cohort <= $threshold || $cohort < (float) ( $limits['cohort_share'] ?? self::BURST_COHORT_SHARE ) * $page ) {
				continue;
			}

			$landings = $this->load_count( $date, md5( 'burst|land|' . $window . '|' . $device ) );
			$multi    = $this->load_count( $date, md5( 'burst|multi|' . $window . '|' . $device ) );
			$burst    = $landings > 0 && $landings - $multi > (float) ( $limits['single_page'] ?? self::BURST_SINGLE_PAGE ) * $landings;
		}

		if ( $burst ) {
			// A landing all the same, for the one-page share.
			$this->note_burst_visit( $date, $hour, $device, true, false );
		}

		return $burst;
	}

	/** Count a visitor's first or second pageview of the day towards the burst rule's one-page share, for the hour and the day. */
	private function note_burst_visit( string $date, int $hour, string $device, bool $first, bool $second ): void {
		if ( ( ! $first && ! $second ) || ! self::table_ready( Sites::table( 'visitor_load' ) ) ) {
			return;
		}

		foreach ( [ (string) $hour, 'day' ] as $window ) {
			$key = md5( 'burst|' . ( $first ? 'land' : 'multi' ) . '|' . $window . '|' . $device );
			$this->load_count( $date, $key );
			$this->add_load( $date, $key, 1 );
		}
	}

	/** Median direct pageviews a day from one browser, OS and device type over the days before $date. */
	private function burst_baseline( string $date, string $device, int $days ): float {
		global $wpdb;

		$cache_key = $date . '|' . $device;
		if ( isset( $this->burst_baseline[ $cache_key ] ) ) {
			return $this->burst_baseline[ $cache_key ];
		}

		$counts = [];
		$table  = Sites::table( 'source_device_stats' );
		if ( self::table_ready( $table ) ) {
			[ $browser, $os, $device_type ] = explode( '|', $device );
			$day = (int) strtotime( $date . ' 00:00:00 UTC' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- once per device per run
			$counts = array_map(
				'intval',
				(array) $wpdb->get_col(
					$wpdb->prepare(
						'SELECT pageviews FROM %i WHERE date BETWEEN %s AND %s AND source = %s AND browser = %s AND os = %s AND device_type = %s',
						$table,
						gmdate( 'Y-m-d', $day - $days * DAY_IN_SECONDS ),
						gmdate( 'Y-m-d', $day - DAY_IN_SECONDS ),
						'direct',
						$browser,
						$os,
						$device_type
					)
				)
			);
		}

		// A day with no row had none.
		$counts = array_pad( array_slice( $counts, 0, $days ), $days, 0 );
		sort( $counts );
		$mid = intdiv( $days, 2 );

		return $this->burst_baseline[ $cache_key ] = 0 === $days % 2 ? ( $counts[ $mid - 1 ] + $counts[ $mid ] ) / 2 : (float) $counts[ $mid ];
	}

	/**
	 * Whether bounce counting covers a date.
	 *
	 * Not the day of the update that added it: visitors who arrived earlier
	 * that day were already marked as seen, so their next page would count as
	 * a second page for someone missing from the total. The installer sets the
	 * option to the day after an upgrade, and to the install day on a new site,
	 * where nobody has been seen yet.
	 */
	public static function bounce_counted( string $date ): bool {
		$since = (string) get_option( Installer::BOUNCE_SINCE_OPTION, '' );
		return '' !== $since && $date >= $since;
	}

	/**
	 * Hold a Shopify store to so many new pages a day.
	 *
	 * The store's pixel key is public and its sandbox has no origin a header
	 * can name, so anyone can send validly shaped paths without end, each
	 * one a new row in the store's pages table. The first so many paths a
	 * day that the table has not seen before are kept; the rest are counted
	 * under /other/, so the visit is not lost and the table stops growing. A
	 * page that already exists always keeps counting. The limit is per store
	 * per day, so a real catalogue is picked up over days and a real store's
	 * daily novelty, a few new products or a campaign page, never touches it.
	 * Tune via `vireo_store_new_paths_per_day`.
	 *
	 * Paths the table already has are remembered for the run; new ones are
	 * counted in a per-site option so the budget survives across runs.
	 */
	private function bounded_store_path( string $path ): string {
		if ( ! Sites::is_connected() || Sites::OTHER_PATH === $path ) {
			return $path;
		}
		$site = Sites::get( Sites::current() );
		if ( null === $site || Sites::KIND_SHOPIFY !== $site['kind'] ) {
			return $path;
		}
		if ( isset( $this->known_store_paths[ $path ] ) ) {
			return $path;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the paths table, read once per new path per run
		$exists = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE path = %s', Sites::table( 'paths' ), $path ) ) > 0;
		if ( $exists ) {
			$this->known_store_paths[ $path ] = true;
			return $path;
		}

		/**
		 * How many pages a Shopify store may add to its pages table a day.
		 *
		 * @param int                 $limit Default 1000.
		 * @param array<string,mixed> $site  The connected site.
		 */
		$limit = max( 0, (int) apply_filters( 'vireo_store_new_paths_per_day', 1000, $site ) );
		$today = vireo_bucket_date();
		$all   = get_option( self::NEW_PATHS_OPTION, [] );
		$all   = is_array( $all ) ? $all : [];
		$state = isset( $all[ $site['id'] ] ) && is_array( $all[ $site['id'] ] ) ? $all[ $site['id'] ] : [];
		$count = (string) ( $state['date'] ?? '' ) === $today ? (int) ( $state['count'] ?? 0 ) : 0;

		if ( $count >= $limit ) {
			return Sites::OTHER_PATH;
		}

		$all[ $site['id'] ] = [
			'date'  => $today,
			'count' => $count + 1,
		];
		update_option( self::NEW_PATHS_OPTION, $all, false );
		$this->known_store_paths[ $path ] = true;
		return $path;
	}
}
