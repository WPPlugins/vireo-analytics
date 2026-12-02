<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * Accumulating side of the aggregator: folds each buffered record (pageview,
 * time, vitals, goal, event, click, bot) into the in-memory rollups.
 *
 * Each apply_*_totals() helper owns one rollup and understands how to:
 *   * increment the pageview counter unconditionally
 *   * increment the visitor counter conditionally, using either the
 *     server-side visitor_hash (preferred) or a client-provided flag as
 *     a fallback for legacy buffer lines without a hash.
 *
 * Mixed into Aggregator, so these methods share its run state.
 */
trait Aggregator_Accumulator {

	/**
	 * Bucket one Core Web Vitals sample.
	 *
	 * Widths are chosen around the thresholds Google grades on, so the
	 * good/poor boundary always falls on a bucket edge rather than inside one:
	 * LCP at 2.5s and 4s, INP at 200ms and 500ms, CLS at 0.1 and 0.25.
	 *
	 * A sample with a visitor hash counts once for each pageview of the path
	 * that visitor has counted today, the page sending one per view, so a hit
	 * filtered as a bot doesn't bring its page timings in through the side
	 * door. Samples buffered before the hash travelled with them have none
	 * and are kept.
	 *
	 * @param array<int, mixed> $payload [ts, path, lcp, cls, inp, site, visitor_hash]
	 */
	private function fold_vitals( array $payload ): void {
		$ts   = (int) ( $payload[0] ?? 0 );
		$hash = (string) ( $payload[6] ?? '' );
		if ( $ts <= 0 ) {
			return;
		}

		$date = vireo_bucket_date( $ts );
		if ( '' !== $hash && self::table_ready( Sites::table( 'visitor_load' ) ) ) {
			$path = $this->bounded_store_path( self::canonicalize_path( (string) ( $payload[1] ?? '' ) ) );
			$key  = md5( 'vitals|' . $path . '|' . $hash );
			if ( $this->load_count( $date, $key ) >= $this->counted_views( $date, $path, $hash ) ) {
				return;
			}
			$this->add_load( $date, $key, 1 );
		}
		$lcp  = (int) ( $payload[2] ?? 0 );
		$cls  = (int) ( $payload[3] ?? 0 );
		$inp  = (int) ( $payload[4] ?? 0 );

		foreach ( [ 'lcp' => $lcp, 'cls' => $cls, 'inp' => $inp ] as $metric => $value ) {
			if ( $value <= 0 ) {
				continue;
			}
			$bucket = self::vitals_bucket( $metric, $value );
			if ( ! isset( $this->vitals_rollup[ $date ][ $metric ][ $bucket ] ) ) {
				$this->vitals_rollup[ $date ][ $metric ][ $bucket ] = 0;
			}
			$this->vitals_rollup[ $date ][ $metric ][ $bucket ]++;
		}

		// Add-ons can break these down per page; free keeps the site-wide
		// number. Same arrangement as every other rollup, including the main
		// site only: see fold_pageview().
		if ( ! Sites::is_connected() && has_action( 'vireo_fold_vitals' ) ) {
			do_action(
				'vireo_fold_vitals',
				[
					'date' => $date,
					'path' => (string) ( $payload[1] ?? '' ),
					'lcp'  => $lcp,
					'cls'  => $cls,
					'inp'  => $inp,
					'site' => (string) ( $payload[5] ?? '' ),
				]
			);
		}
	}

	/**
	 * Apply one time-on-page report.
	 *
	 * The browser reports active seconds when the page is hidden or left, as
	 * the seconds added since its previous report, and marks the first report
	 * for a view. The average divides by those first reports, so a view that
	 * never reported is left out rather than counted as zero.
	 *
	 * A report only counts against a path this visitor has a counted pageview
	 * on today: one timed view per counted view, and half an hour for each
	 * (Collector::MAX_VIEW_SECONDS). The beacon is anonymous, so this is what stops a forged or
	 * replayed one from adding views nobody made or hours nobody spent. The
	 * allowance lives in va_visitor_load beside the pageview cap and is as
	 * exact as that is.
	 *
	 * @param array<int, mixed> $payload [ts, path, seconds, first, visitor_hash, site, ua?]
	 */
	private function fold_time( array $payload ): void {
		$ts      = (int) ( $payload[0] ?? 0 );
		$seconds = max( 0, min( Collector::MAX_VIEW_SECONDS, (int) ( $payload[2] ?? 0 ) ) );
		$first   = ! empty( $payload[3] );
		$hash    = (string) ( $payload[4] ?? '' );

		if ( $ts <= 0 || '' === $hash || ! self::table_ready( Sites::table( 'visitor_load' ) ) ) {
			return;
		}

		$date      = vireo_bucket_date( $ts );
		$path      = $this->bounded_store_path( self::canonicalize_path( (string) ( $payload[1] ?? '' ) ) );
		$views     = $this->counted_views( $date, $path, $hash );
		$timed_key = md5( 'time|' . $path . '|' . $hash );
		$spent_key = md5( 'secs|' . $path . '|' . $hash );
		$timed     = $this->load_count( $date, $timed_key );

		if ( $first ) {
			if ( $timed >= $views ) {
				return;
			}
			$timed++;
			$this->add_load( $date, $timed_key, 1 );
		} elseif ( $timed < 1 ) {
			return;
		}

		$seconds = max( 0, min( $seconds, $timed * Collector::MAX_VIEW_SECONDS - $this->load_count( $date, $spent_key ) ) );
		if ( ! $first && $seconds < 1 ) {
			return;
		}
		if ( $seconds > 0 ) {
			$this->add_load( $date, $spent_key, $seconds );
		}

		$bucket = $this->time_rollup[ $date ][ $path ] ??= (object) [
			'samples' => 0,
			'seconds' => 0,
		];
		$bucket->samples += $first ? 1 : 0;
		$bucket->seconds += $seconds;

		$this->fold_engagement_time( $date, $hash, $first, $seconds, isset( $payload[6] ) ? (string) $payload[6] : '' );
	}

	/**
	 * Apply a single goal-completion record to the goal rollup.
	 *
	 * @param array<int, mixed> $payload [ts, visitor_hash, goal_id, value]
	 */
	private function fold_goal( array $payload ): void {
		if ( count( $payload ) < 3 ) {
			return;
		}

		$ts           = (int) ( $payload[0] ?? 0 );
		$visitor_hash = (string) ( $payload[1] ?? '' );
		$goal_id      = (int) ( $payload[2] ?? 0 );
		$value        = isset( $payload[3] ) ? (float) $payload[3] : 0.0;

		// Goals belong to the main site and the beacon never matches them for a
		// connected one; a stray record is dropped rather than written to Pro's
		// table under the wrong site.
		if ( $goal_id <= 0 || Sites::is_connected() ) {
			return;
		}

		$date = vireo_bucket_date( $ts );

		$bucket = $this->goal_rollup[ $date ][ $goal_id ] ??= (object) [
			'completions'        => 0,
			'unique_completions' => 0,
			'total_value'        => 0.0,
		];
		$bucket->completions++;
		$bucket->total_value += $value;

		if ( '' !== $visitor_hash ) {
			if ( $this->first_sighting( 'goal', $date, (string) $goal_id, $visitor_hash ) ) {
				$bucket->unique_completions++;
			}
		}

		/**
		 * Fires for each goal completion as it is folded into the daily rollup.
		 *
		 * This is the only point where a completion still carries which visitor
		 * it belonged to and when. The rollup that follows keeps counts per day
		 * and throws the rest away, which is right for the dashboard but leaves
		 * nothing able to answer "did the same person do A and then B" — so
		 * anything wanting sequence, funnels included, has to listen here.
		 *
		 * The hash is the rotating salted visitor id, not an identity: it is
		 * only comparable to other hashes from the same salt window.
		 *
		 * @since 0.4.2
		 *
		 * @param int    $goal_id      Goal that completed.
		 * @param string $visitor_hash Salted visitor hash, may be ''.
		 * @param int    $ts           Unix timestamp of the completion.
		 * @param float  $value        Value attached to the goal.
		 * @param string $date         Site-local bucket date, Y-m-d.
		 */
		do_action( 'vireo_goal_completed', $goal_id, $visitor_hash, $ts, $value, $date );
	}

	/**
	 * Apply a single event record to the event rollup.
	 *
	 * @param array<int, mixed> $payload [ts, visitor_hash, name, value]
	 */
	private function fold_event( array $payload ): void {
		if ( count( $payload ) < 3 ) {
			return;
		}

		$ts           = (int) ( $payload[0] ?? 0 );
		$visitor_hash = (string) ( $payload[1] ?? '' );
		$name         = (string) ( $payload[2] ?? '' );
		$value        = isset( $payload[3] ) ? (string) $payload[3] : '';

		if ( '' === $name ) {
			return;
		}

		$date = vireo_bucket_date( $ts );
		$key  = $name . '|' . $value;

		$bucket = $this->event_rollup[ $date ][ $key ] ??= (object) [
			'count'        => 0,
			'unique_count' => 0,
			'name'         => $name,
			'value'        => $value,
		];
		$bucket->count++;

		if ( '' !== $visitor_hash ) {
			if ( $this->first_sighting( 'event', $date, $key, $visitor_hash ) ) {
				$bucket->unique_count++;
			}
		}
	}

	/**
	 * Count one click on an internal link or a button.
	 *
	 * @param array<int, mixed> $payload [ts, page, target, label, kind]
	 */
	private function fold_click( array $payload ): void {
		$ts     = (int) ( $payload[0] ?? 0 );
		$page   = (string) ( $payload[1] ?? '' );
		$target = (string) ( $payload[2] ?? '' );
		$label  = (string) ( $payload[3] ?? '' );
		$kind   = (string) ( $payload[4] ?? '' );

		if ( $ts <= 0 || '' === $page || '' === $target || ! in_array( $kind, [ 'link', 'button' ], true ) ) {
			return;
		}

		$date = vireo_bucket_date( $ts );
		$hash = md5( $page . '|' . $target . '|' . $kind );

		$bucket = $this->click_rollup[ $date ][ $hash ] ??= (object) [
			'page'   => $page,
			'target' => $target,
			'label'  => $label,
			'kind'   => $kind,
			'clicks' => 0,
		];
		$bucket->clicks++;
		$bucket->label = $label;
	}

	/**
	 * Apply a single pageview record to every relevant rollup.
	 *
	 * @param array<int, mixed> $payload [ts, path, post_id, new_visitor, unique_pageview, referrer, ua?, ip?, visitor_hash?]
	 */
	private function fold_pageview( array $payload ): void {
		if ( count( $payload ) < 6 ) {
			return;
		}

		$ts              = (int) ( $payload[0] ?? 0 );
		$raw_path        = (string) ( $payload[1] ?? '' );
		$post_id         = (int) ( $payload[2] ?? 0 );
		$new_visitor     = (bool) ( $payload[3] ?? false );
		$unique_pageview = (bool) ( $payload[4] ?? false );
		$raw_referrer    = (string) ( $payload[5] ?? '' );
		$ua              = isset( $payload[6] ) ? (string) $payload[6] : '';
		$ip              = isset( $payload[7] ) ? (string) $payload[7] : '';
		$visitor_hash    = isset( $payload[8] ) ? (string) $payload[8] : '';
		// Country the host resolved at request time. Absent on records written
		// before this field existed, and on hosts that don't provide one.
		$country         = isset( $payload[9] ) ? (string) $payload[9] : '';
		// Origin of the headless front end that sent the hit, '' for this
		// site's own pages. Absent on records written before it existed.
		$site            = isset( $payload[10] ) ? (string) $payload[10] : '';
		// The datacentre verdict made at request time, when the buffered
		// address is shortened. '' means check the address here.
		$datacenter      = isset( $payload[11] ) ? (string) $payload[11] : '';

		$date          = vireo_bucket_date( $ts );
		$path          = $this->bounded_store_path( self::canonicalize_path( $raw_path ) );
		$referrer_host = self::canonicalize_referrer( $raw_referrer );
		// A referrer that is this site: internal navigation, which the tracker
		// drops before sending, so one that still arrives on a landing
		// pageview is a scraper following links. See Automation.
		$own_referrer = '' === $referrer_host && '' !== $raw_referrer && vireo_referrer_host( $raw_referrer, [] ) !== '' && '' === vireo_referrer_host( $raw_referrer, vireo_own_hosts() );

		if ( Sites::is_connected() ) {
			// A connected site is not this WordPress site: its pages are paths,
			// never posts, whatever the beacon claimed.
			$post_id = 0;
		} elseif ( '' !== $site ) {
			// A front-end page knows its own path and maybe its post ID, and
			// the path is what WordPress can vouch for. Resolved here, where the
			// rewrite rules are loaded, rather than at the beacon.
			$post_id = Headless::resolve_post_id( $path, $post_id, $site );
		} elseif ( $post_id > 0 && ! $this->post_is_public( $post_id ) ) {
			// The post ID comes from the visitor's browser, so a client can send
			// any number. One that matches no post would be listed as its own
			// page, and one that matches a draft, a private or scheduled post or
			// a reusable block would put that post's title on the dashboard, in
			// and the weekly email. Keep the path and drop
			// the ID instead.
			$post_id = 0;
		}

		// Countries the owner has marked as junk. Filtered here rather than at
		// the beacon because the country is only certain once it is known: the
		// host supplies one on a CDN, and otherwise it takes an IP lookup that
		// belongs on this side, not on the request the reader is waiting for.
		// The lookup only happens when there is a list to check against, so a
		// site that excludes nothing pays nothing.
		$excluded_countries = self::excluded_countries();
		if ( ! empty( $excluded_countries ) ) {
			$resolved = '' !== $country ? $country : Geo_Lookup::lookup( $ip );
			if ( '' !== $resolved && in_array( strtoupper( $resolved ), $excluded_countries, true ) ) {
				return;
			}
			// Keep what the lookup cost us, so apply_geo_totals does not repeat it.
			$country = '' !== $country ? $country : $resolved;
		}

		// One visitor viewing the same archive page 89 times in a day is a client
		// stuck in a loop or a crawler that runs scripts, not a reader. Past the
		// cap the hit is reported as filtered traffic instead of counted.
		//
		// The visitor key includes the user agent, so a client that changes its
		// user agent on every request is a new visitor each time. The address
		// cap and the new-page cap hold regardless.
		//
		// Past the visitor's own cap the view was never added to their load,
		// so there is nothing to take back; past the other two it was.
		if ( '' !== $visitor_hash && $this->over_daily_cap( $date, $path, $visitor_hash ) ) {
			$this->filter_pageview( 'repeat', $date, $ts, $path, $visitor_hash, false );
			return;
		}
		if ( ( '' !== $ip && $this->over_ip_cap( $date, $ip ) ) || $this->over_new_path_cap( $date, $path, $post_id ) ) {
			$this->filter_pageview( 'repeat', $date, $ts, $path, $visitor_hash );
			return;
		}

		// A referrer on the spam list, or one the owner blocked, is not a
		// reader. Counted with the bots so the panel can say so, never in the
		// totals, the same as a crawler that announced itself.
		if ( '' !== $referrer_host && class_exists( Referrer_Spam::class ) && Referrer_Spam::is_spam( $referrer_host ) ) {
			$this->filter_pageview( Referrer_Spam::CATEGORY, $date, $ts, $path, $visitor_hash );
			return;
		}

		// A browser a year out of date, landing with no outside referrer, is
		// a scraper driving a real engine. Counted with the bots, never as a
		// reader; see Automation for why one of those signals is not enough.
		if ( '' !== $ua && '' !== $visitor_hash && class_exists( Automation::class )
			&& Automation::looks_automated( $ua, ! $this->seen_today( $date, $visitor_hash ), '' === $raw_referrer, $own_referrer ) ) {
			$this->filter_pageview( 'automation', $date, $ts, $path, $visitor_hash );
			return;
		}

		// A first pageview with no outside referrer, from a hosting network:
		// a script-running scraper on a rented server. A reader who browses
		// from a datacentre and arrives with a referrer, or has been seen
		// today, is still counted.
		if ( '' !== $ip && '' !== $visitor_hash && '' === $referrer_host && $this->datacenter_filter_on()
			&& ! $this->seen_today( $date, $visitor_hash ) ) {
			/**
			 * Whether a hit counts as datacentre traffic.
			 *
			 * @param bool   $is_datacenter Whether the address is in a bundled hosting range.
			 * @param string $ip            The visitor address, shortened when "Shorten IP addresses" is on.
			 * @param string $path          The canonical path.
			 * @param string $ua            The user agent.
			 */
			$in_range = '' !== $datacenter ? '1' === $datacenter : Datacenter_Ranges::contains( $ip );
			if ( apply_filters( 'vireo_is_datacenter_hit', $in_range, $ip, $path, $ua ) ) {
				$this->filter_pageview( Datacenter_Ranges::CATEGORY, $date, $ts, $path, $visitor_hash );
				return;
			}
		}

		// A crowd of direct one-page visits to one page from one kind of
		// browser, far above its usual level: a botnet driving real Chrome
		// through residential proxies, one hit per address, which none of the
		// checks above can see. See over_burst().
		$hour   = vireo_bucket_hour( $ts );
		$device = '';
		if ( '' !== $ua && '' !== $visitor_hash ) {
			$parsed = UA_Parser::parse( $ua );
			$device = $parsed['browser'] . '|' . $parsed['os'] . '|' . $parsed['device_type'];
		}
		if ( '' !== $device && '' === $referrer_host && ! $this->seen_today( $date, $visitor_hash )
			&& $this->over_burst( $date, $hour, $path, $device ) ) {
			$this->filter_pageview( self::BURST_CATEGORY, $date, $ts, $path, $visitor_hash );
			return;
		}

		[ $first, $second ] = $this->apply_site_totals( $date, $visitor_hash, $new_visitor );
		if ( '' !== $device ) {
			$this->note_burst_visit( $date, $hour, $device, $first, $second );
		}
		$this->apply_post_totals( $date, $path, $post_id, $visitor_hash, $unique_pageview );
		$this->apply_hour_totals( $date, vireo_bucket_hour( $ts ), $visitor_hash, $new_visitor );
		// The visit's source, for the rollups that split by it. No referrer
		// is direct, the same way the dashboard's Direct figure reads.
		// The zero-dependency runners load without va-filters.php, as in canonicalize_referrer().
		$source = function_exists( 'vireo_source_type' ) ? vireo_source_type( $referrer_host ) : ( '' === $referrer_host ? 'direct' : 'referral' );
		$this->apply_source_hour_totals( $date, $source, vireo_bucket_hour( $ts ), $visitor_hash, $new_visitor );
		$minute                         = $ts - ( $ts % 60 );
		$this->minute_rollup[ $minute ] = ( $this->minute_rollup[ $minute ] ?? 0 ) + 1;

		if ( $referrer_host !== '' ) {
			$this->apply_referrer_totals( $date, $referrer_host, $visitor_hash, $new_visitor );
			if ( $post_id > 0 ) {
				$this->apply_post_referrer_totals( $date, $post_id, $referrer_host, $visitor_hash, $new_visitor );
			}
		}

		if ( $ua !== '' ) {
			$this->apply_device_totals( $date, $ua, $visitor_hash, $ip, $source );
		}

		$geo_country = '';
		if ( '' !== $country || ( $ip !== '' && filter_var( $ip, FILTER_VALIDATE_IP ) ) ) {
			$geo_country = $this->apply_geo_totals( $date, $ip, $visitor_hash, $country, $source );
		}

		$this->fold_engagement( $date, $visitor_hash, $first, $referrer_host, $geo_country, $ua );

		// Extension point for add-ons that keep their own rollups. Guarded by
		// has_action() so a site without any listener does not pay to build the
		// array once per buffered hit. Listeners accumulate in memory here and
		// write on `vireo_flush_rollups`, which runs inside our transaction.
		//
		// Not for a connected site. Add-on rollups live in tables that have one
		// copy, the main site's, and a listener that has never heard of
		// connected sites would fold another site's visits into them.
		if ( ! Sites::is_connected() && has_action( 'vireo_fold_pageview' ) ) {
			do_action(
				'vireo_fold_pageview',
				[
					'date'         => $date,
					'ts'           => $ts,
					'path'         => $path,
					'post_id'      => $post_id,
					'ip'           => $ip,
					'country'      => $country,
					'referrer'     => $referrer_host,
					'ua'           => $ua,
					'visitor_hash' => $visitor_hash,
					'new_visitor'  => $new_visitor,
					'site'         => $site,
				]
			);
		}
	}

	/**
	 * Count a visitor once per (scope, date, key), for add-ons keeping their
	 * own rollups. Shares va_visitor_seen with the built-in rollups, so an
	 * add-on's unique counts behave the same way ours do across flushes and
	 * overlapping cron runs. Use a scope nobody else uses.
	 */
	public function count_visitor_once( string $scope, string $date, string $scope_key, string $visitor_hash ): bool {
		return $this->first_sighting( $scope, $date, $scope_key, $visitor_hash );
	}

	/**
	 * Has this visitor already been counted for this date and dimension?
	 *
	 * The buffer is flushed in batches, so a per-run set can't answer this: a
	 * visitor whose pageviews land in different flushes would be counted as new
	 * each time. We record every counted (date, scope, key, visitor) in
	 * va_visitor_seen and let the primary key arbitrate.
	 *
	 * INSERT IGNORE rather than SELECT-then-INSERT because cron runs can
	 * overlap and nothing here holds a lock: rows_affected === 1 means this
	 * process won the insert and owns the increment. A concurrent run that
	 * loses gets 0 and correctly declines to count the visitor twice.
	 */
	/**
	 * Whether this visitor has already been counted today, without counting
	 * them: the key first_sighting() writes, read instead of inserted.
	 */
	private function seen_today( string $date, string $visitor_hash ): bool {
		global $wpdb;

		if ( isset( $this->seen_cache[ 'site|' . $date . '||' . $visitor_hash ] ) ) {
			return true;
		}
		if ( ! self::table_ready( Sites::table( 'visitor_seen' ) ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- counter state, no cache layer applies
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT 1 FROM %i WHERE date = %s AND dedupe_key = %s',
				Sites::table( 'visitor_seen' ),
				$date,
				md5( 'site||' . $visitor_hash )
			)
		);
	}

	private function first_sighting( string $scope, string $date, string $scope_key, string $visitor_hash ): bool {
		global $wpdb;

		$cache_key = $scope . '|' . $date . '|' . $scope_key . '|' . $visitor_hash;
		if ( isset( $this->seen_cache[ $cache_key ] ) ) {
			return false;
		}
		$this->seen_cache[ $cache_key ] = true;

		$dedupe_key = md5( $scope . '|' . $scope_key . '|' . $visitor_hash );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- counter state, no cache layer applies
		$wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (date, dedupe_key) VALUES (%s, %s)',
				Sites::table( 'visitor_seen' ),
				$date,
				$dedupe_key
			)
		);

		return 1 === (int) $wpdb->rows_affected;
	}

	/**
	 * @return array{0:bool, 1:bool} Whether this was the visitor's first pageview today, and whether it was their second.
	 */
	private function apply_site_totals( string $date, string $visitor_hash, bool $new_visitor ): array {
		$bucket = $this->site_rollup[ $date ] ??= (object) [
			'pageviews' => 0,
			'visitors'  => 0,
		];
		$bucket->pageviews++;

		if ( $visitor_hash !== '' ) {
			$first = $this->first_sighting( 'site', $date, '', $visitor_hash );
			if ( $first ) {
				$bucket->visitors++;
			}
			return [ $first, $this->apply_bounce_totals( $date, $visitor_hash, $first ) ];
		}

		// Pre-hash buffer entries — defer to whatever the client reported.
		$bucket->visitors += (int) $new_visitor;
		return [ false, false ];
	}

	/**
	 * Count the visitor towards the bounce rate: everyone once, and once more
	 * on their second pageview of the day. A bounce is a visitor who never gets
	 * the second count, so the rate is (visitors - multi_page) / visitors.
	 *
	 * Both counts are first sightings in va_visitor_seen, the same arbiter the
	 * visitor total uses, so a visitor whose pages land in different flushes or
	 * in overlapping runs is still counted once each way. Two counters that only
	 * go up, because a running "one page only" figure would have to come down
	 * again, and the columns are unsigned.
	 */
	private function apply_bounce_totals( string $date, string $visitor_hash, bool $first ): bool {
		if ( ! self::bounce_counted( $date ) ) {
			return false;
		}

		$bucket = $this->bounce_rollup[ $date ] ??= (object) [
			'visitors'   => 0,
			'multi_page' => 0,
		];

		if ( $first ) {
			$bucket->visitors++;
		} elseif ( $this->first_sighting( 'multi', $date, '', $visitor_hash ) ) {
			$bucket->multi_page++;
			return true;
		}

		return false;
	}

	private function apply_post_totals( string $date, string $path, int $post_id, string $visitor_hash, bool $unique_pageview ): void {
		$bucket = $this->post_rollup[ $date ][ $path ] ??= (object) [
			'pageviews' => 0,
			'visitors'  => 0,
			'post_id'   => $post_id,
		];
		$bucket->pageviews++;

		if ( $visitor_hash !== '' ) {
			if ( $this->first_sighting( 'post', $date, $path, $visitor_hash ) ) {
				$bucket->visitors++;
			}
			return;
		}

		$bucket->visitors += (int) $unique_pageview;
	}

	private function apply_referrer_totals( string $date, string $host, string $visitor_hash, bool $new_visitor ): void {
		$bucket = $this->referrer_rollup[ $date ][ $host ] ??= (object) [
			'pageviews' => 0,
			'visitors'  => 0,
		];
		$bucket->pageviews++;

		if ( $visitor_hash !== '' ) {
			if ( $this->first_sighting( 'ref', $date, $host, $visitor_hash ) ) {
				$bucket->visitors++;
			}
			return;
		}

		$bucket->visitors += (int) $new_visitor;
	}

	private function apply_hour_totals( string $date, int $hour, string $visitor_hash, bool $new_visitor ): void {
		$hour = max( 0, min( 23, $hour ) );

		$bucket = $this->hour_rollup[ $date ][ $hour ] ??= (object) [
			'pageviews' => 0,
			'visitors'  => 0,
			'hour'      => $hour,
		];
		$bucket->pageviews++;

		if ( $visitor_hash !== '' ) {
			if ( $this->first_sighting( 'hour', $date, (string) $hour, $visitor_hash ) ) {
				$bucket->visitors++;
			}
			return;
		}

		$bucket->visitors += (int) $new_visitor;
	}

	private function apply_source_hour_totals( string $date, string $source, int $hour, string $visitor_hash, bool $new_visitor ): void {
		$hour = max( 0, min( 23, $hour ) );
		$key  = $source . '|' . $hour;

		$bucket = $this->source_hour_rollup[ $date ][ $key ] ??= (object) [
			'pageviews' => 0,
			'visitors'  => 0,
			'source'    => $source,
			'hour'      => $hour,
		];
		$bucket->pageviews++;

		if ( $visitor_hash !== '' ) {
			if ( $this->first_sighting( 'srchour', $date, $key, $visitor_hash ) ) {
				$bucket->visitors++;
			}
			return;
		}

		$bucket->visitors += (int) $new_visitor;
	}

	private function apply_post_referrer_totals( string $date, int $post_id, string $host, string $visitor_hash, bool $new_visitor ): void {
		$key = $post_id . '|' . $host;

		$bucket = $this->post_referrer_rollup[ $date ][ $key ] ??= (object) [
			'pageviews' => 0,
			'visitors'  => 0,
			'post_id'   => $post_id,
			'host'      => $host,
		];
		$bucket->pageviews++;

		if ( $visitor_hash !== '' ) {
			if ( $this->first_sighting( 'postref', $date, $key, $visitor_hash ) ) {
				$bucket->visitors++;
			}
			return;
		}

		$bucket->visitors += (int) $new_visitor;
	}

	private function apply_device_totals( string $date, string $ua, string $visitor_hash, string $ip, string $source = '' ): void {
		$parsed = UA_Parser::parse( $ua );
		$key    = $parsed['browser'] . '|' . $parsed['os'] . '|' . $parsed['device_type'];

		$bucket = $this->device_rollup[ $date ][ $key ] ??= (object) [
			'pageviews'   => 0,
			'visitors'    => 0,
			'browser'     => $parsed['browser'],
			'os'          => $parsed['os'],
			'device_type' => $parsed['device_type'],
		];
		$bucket->pageviews++;

		// For device dedupe we prefer the visitor hash, but fall back to an
		// IP-derived token — the pre-hash buffer lines didn't carry a hash
		// at all, and an empty ip would just mean "can't dedupe".
		$token = $this->dedupe_token( $visitor_hash, $ip );
		if ( $token === '' ) {
			return;
		}

		if ( $this->first_sighting( 'device', $date, $key, $token ) ) {
			$bucket->visitors++;
		}

		if ( '' === $source ) {
			return;
		}
		$split = $this->source_device_rollup[ $date ][ $source . '|' . $key ] ??= (object) [
			'pageviews'   => 0,
			'visitors'    => 0,
			'source'      => $source,
			'browser'     => $parsed['browser'],
			'os'          => $parsed['os'],
			'device_type' => $parsed['device_type'],
		];
		$split->pageviews++;
		if ( $this->first_sighting( 'srcdevice', $date, $source . '|' . $key, $token ) ) {
			$split->visitors++;
		}
	}

	/**
	 * Upper-case country codes the owner treats as junk traffic. Read once per
	 * run; the aggregator processes a whole buffer in one pass.
	 *
	 * @return array<int,string>
	 */
	private static function excluded_countries(): array {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		$rules = function_exists( 'vireo_get_exclusions' ) ? vireo_get_exclusions() : [];
		$cache = isset( $rules['countries'] ) ? (array) $rules['countries'] : [];
		return $cache;
	}

	/** @return string The country the hit was counted under, '' when unknown. */
	private function apply_geo_totals( string $date, string $ip, string $visitor_hash, string $country = '', string $source = '' ): string {
		// Trust the host's answer when it gave one; only reach for the MaxMind
		// database when it didn't.
		if ( '' === $country ) {
			$country = Geo_Lookup::lookup( $ip );
		}

		$bucket = $this->geo_rollup[ $date ][ $country ] ??= (object) [
			'pageviews' => 0,
			'visitors'  => 0,
		];
		$bucket->pageviews++;

		// Geo always has an IP by construction, so the fallback token here
		// is always available.
		$token    = $this->dedupe_token( $visitor_hash, $ip );
		if ( $this->first_sighting( 'geo', $date, $country, $token ) ) {
			$bucket->visitors++;
		}

		if ( '' === $source ) {
			return $country;
		}
		$split = $this->source_geo_rollup[ $date ][ $source . '|' . $country ] ??= (object) [
			'pageviews' => 0,
			'visitors'  => 0,
			'source'    => $source,
			'country'   => $country,
		];
		$split->pageviews++;
		if ( $this->first_sighting( 'srcgeo', $date, $source . '|' . $country, $token ) ) {
			$split->visitors++;
		}
		return $country;
	}

	/**
	 * Credit a counted pageview to the engagement rollup: the visitor once a
	 * day, again on their second page as multi_page, and every page they view.
	 *
	 * A visitor's day belongs to the referrer they landed from, so the pages
	 * after it, which arrive with no outside referrer, count for it too. That
	 * link and the country are kept for the day in va_visitor_load beside the
	 * pageview cap, as numbers: the referrer's va_referrer_urls id and the
	 * country's two letters. The device comes from the hit itself, since the
	 * visitor hash already ties the visitor to one browser. The rollup keeps
	 * counts per dimension only.
	 *
	 * A visitor first seen today before this counting began has no link and
	 * is left out for the day, pages and visitor alike, so a partly counted
	 * day doesn't read as everyone bouncing.
	 */
	private function fold_engagement( string $date, string $visitor_hash, bool $first, string $referrer_host, string $country, string $ua ): void {
		if ( '' === $visitor_hash || ! self::table_ready( Sites::table( 'engagement_dims' ) ) || ! self::table_ready( Sites::table( 'visitor_load' ) ) ) {
			return;
		}

		$pages_key = md5( 'eng|n|' . $visitor_hash );
		$pages     = $this->load_count( $date, $pages_key );

		if ( 0 === $pages ) {
			if ( ! $first ) {
				return;
			}
			$ref_id = '' === $referrer_host ? 0 : $this->engagement_ref_id( $referrer_host );
			if ( $ref_id > 0 ) {
				$this->add_load( $date, md5( 'eng|r|' . $visitor_hash ), $ref_id );
			} else {
				$referrer_host = '';
			}
			$packed = self::pack_country( $country );
			if ( $packed > 0 ) {
				$this->add_load( $date, md5( 'eng|c|' . $visitor_hash ), $packed );
			}
		} else {
			$referrer_host = $this->engagement_ref_host( $this->load_count( $date, md5( 'eng|r|' . $visitor_hash ) ) );
			$country       = self::unpack_country( $this->load_count( $date, md5( 'eng|c|' . $visitor_hash ) ) );
		}
		$this->add_load( $date, $pages_key, 1 );

		foreach ( $this->engagement_dims( $referrer_host, $country, $ua ) as [ $dim, $value ] ) {
			$bucket = $this->engagement_bucket( $date, $dim, $value );
			$bucket->pageviews++;
			if ( 0 === $pages ) {
				$bucket->visitors++;
			} elseif ( 1 === $pages ) {
				$bucket->multi_page++;
			}
		}
	}

	/**
	 * Credit a time report to the same dimensions as the visitor's pageviews.
	 * Reports buffered before the user agent travelled with them carry no
	 * device, so they count for the referrer, source and country only.
	 */
	private function fold_engagement_time( string $date, string $visitor_hash, bool $first, int $seconds, string $ua ): void {
		if ( ( ! $first && $seconds < 1 ) || ! self::table_ready( Sites::table( 'engagement_dims' ) ) ) {
			return;
		}
		if ( $this->load_count( $date, md5( 'eng|n|' . $visitor_hash ) ) < 1 ) {
			return;
		}

		$host    = $this->engagement_ref_host( $this->load_count( $date, md5( 'eng|r|' . $visitor_hash ) ) );
		$country = self::unpack_country( $this->load_count( $date, md5( 'eng|c|' . $visitor_hash ) ) );

		foreach ( $this->engagement_dims( $host, $country, $ua ) as [ $dim, $value ] ) {
			$bucket           = $this->engagement_bucket( $date, $dim, $value );
			$bucket->samples += $first ? 1 : 0;
			$bucket->seconds += $seconds;
		}
	}

	/**
	 * The engagement rows one hit counts towards.
	 *
	 * @return array<int, array{0:string, 1:string}> [ dimension, value ]
	 */
	private function engagement_dims( string $host, string $country, string $ua ): array {
		// The zero-dependency runners load without va-filters.php, as in fold_pageview().
		$dims = [ [ 'source', function_exists( 'vireo_source_type' ) ? vireo_source_type( $host ) : ( '' === $host ? 'direct' : 'referral' ) ] ];
		if ( '' !== $host ) {
			$dims[] = [ 'ref', substr( $host, 0, 190 ) ];
		}
		if ( '' !== $country ) {
			$dims[] = [ 'country', strtoupper( $country ) ];
		}
		if ( '' !== $ua ) {
			$parsed = UA_Parser::parse( $ua );
			foreach ( [ 'device' => strtolower( $parsed['device_type'] ), 'browser' => $parsed['browser'], 'os' => $parsed['os'] ] as $dim => $value ) {
				if ( '' !== $value ) {
					$dims[] = [ $dim, substr( $value, 0, 190 ) ];
				}
			}
		}
		return $dims;
	}

	/** @return object{dim:string, dim_value:string, visitors:int, multi_page:int, pageviews:int, samples:int, seconds:int} */
	private function engagement_bucket( string $date, string $dim, string $value ): object {
		return $this->engagement_rollup[ $date ][ $dim . '|' . $value ] ??= (object) [
			'dim'        => $dim,
			'dim_value'  => $value,
			'visitors'   => 0,
			'multi_page' => 0,
			'pageviews'  => 0,
			'samples'    => 0,
			'seconds'    => 0,
		];
	}

	/** The host's va_referrer_urls id, adding it when new; 0 when it can't be stored. */
	private function engagement_ref_id( string $host ): int {
		if ( ! isset( $this->engagement_ref_ids[ $host ] ) ) {
			$ids = ( new Upserter( 'referrer_urls', 'url' ) )->upsert( [ $host ] );
			$id  = (int) ( $ids[ $host ] ?? 0 );

			$this->engagement_ref_ids[ $host ] = $id;
			if ( $id > 0 ) {
				$this->engagement_ref_hosts[ $id ] = $host;
			}
		}
		return $this->engagement_ref_ids[ $host ];
	}

	/** The host behind a va_referrer_urls id, '' for none. */
	private function engagement_ref_host( int $id ): string {
		global $wpdb;

		if ( $id < 1 ) {
			return '';
		}
		if ( ! isset( $this->engagement_ref_hosts[ $id ] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- dictionary lookup, cached for the run
			$host = $wpdb->get_var( $wpdb->prepare( 'SELECT url FROM %i WHERE id = %d', Sites::table( 'referrer_urls' ), $id ) );

			$this->engagement_ref_hosts[ $id ] = is_string( $host ) ? $host : '';
		}
		return $this->engagement_ref_hosts[ $id ];
	}

	/** Two letters as one number, for va_visitor_load. 0 for anything that is not a country code. */
	public static function pack_country( string $code ): int {
		$code = strtoupper( $code );
		return 1 === preg_match( '/^[A-Z]{2}$/', $code ) ? ord( $code[0] ) * 256 + ord( $code[1] ) : 0;
	}

	public static function unpack_country( int $packed ): string {
		if ( $packed < 1 ) {
			return '';
		}
		$code = chr( intdiv( $packed, 256 ) % 256 ) . chr( $packed % 256 );
		return 1 === preg_match( '/^[A-Z]{2}$/', $code ) ? $code : '';
	}

	/**
	 * Pick a dedupe token, preferring the server-side visitor hash. Falls
	 * back to a hash of the IP keyed with the site's secret (see
	 * Salt_Manager::hash_ip). Returns '' if neither is available.
	 */
	private function dedupe_token( string $visitor_hash, string $ip ): string {
		if ( $visitor_hash !== '' ) {
			return $visitor_hash;
		}
		return Salt_Manager::hash_ip( $ip );
	}

	/**
	 * Apply a single filtered-bot record to the bot rollups.
	 *
	 * @param array<int, mixed> $payload [ts, category, ua]
	 */
	private function fold_bot( array $payload ): void {
		if ( count( $payload ) < 2 ) {
			return;
		}

		$ts       = (int) ( $payload[0] ?? 0 );
		$category = (string) ( $payload[1] ?? 'other' );

		if ( '' === $category ) {
			$category = 'other';
		}

		$date = vireo_bucket_date( $ts );

		$bucket = $this->bot_rollup[ $date ][ $category ] ??= (object) [ 'hits' => 0 ];
		$bucket->hits++;
	}
}
