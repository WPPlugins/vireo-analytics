<?php
/**
 * Drivers of change — what moved, and whether anything is broken.
 *
 * The rest of the dashboard states facts. This works out which of those facts
 * explain the number in the hero row, so a site owner doesn't have to read five
 * leaderboards to find out why traffic fell.
 *
 * Everything here is arithmetic over data we already have. No model is asked to
 * compute a figure: the Pro narrative only puts sentences around rows this class
 * has already worked out.
 */

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class Drivers {

	private const CACHE_TTL   = 30;
	private const CACHE_GROUP = 'vireo_drivers_';

	/**
	 * A mover has to carry at least this share of the total change before we're
	 * willing to call it "the reason". Below it, the drop is diffuse and there is
	 * no single story to tell, so the headline doesn't invent one.
	 */
	private const HEADLINE_SHARE = 0.25;

	/** A channel has to carry this share of the total change to lead the lede. */
	private const CHANNEL_SHARE = 0.5;

	/** A share that moves less than this is noise, not a shift. */
	private const MIX_MIN_PP = 3.0;

	/** 404s have to be both up sharply AND actually numerous to be worth saying. */
	private const NOT_FOUND_SPIKE_PCT = 50;
	private const NOT_FOUND_MIN_HITS  = 20;

	/** Traffic swings on a tiny site are meaningless; require both a % and a floor. */
	private const ANOMALY_PCT       = 40;
	private const ANOMALY_MIN_PRIOR = 100;

	/** Below this daily average, "no pageviews today" is just a quiet site. */
	private const TRACKING_MIN_DAILY = 5;

	/**
	 * The noise floor: a mover has to change by at least this share of the
	 * period's pageviews to be listed on its own, and never by fewer than
	 * NOISE_MIN views. Half a percent of a 12k month is 60, so a +7 is folded
	 * into "smaller sources"; half a percent of a 200-view month is 1, so the
	 * floor of 5 lets a +7 through and a small site still sees its movement.
	 */
	private const NOISE_SHARE = 0.005;
	private const NOISE_MIN   = 5;

	/** A new post has to have this many views before it is worth a line. */
	private const NEW_PAGE_MIN_VIEWS = 10;

	private Dashboard $dashboard;

	public function __construct( Dashboard $dashboard ) {
		$this->dashboard = $dashboard;
	}

	/**
	 * The smallest change worth listing on its own, for a period whose larger
	 * side had $site_total pageviews. Pure.
	 */
	public static function noise_floor( int $site_total ): int {
		return max( self::NOISE_MIN, (int) round( $site_total * self::NOISE_SHARE ) );
	}

	/**
	 * Which rows are worth listing, which fold into one quiet line, and which
	 * are new pages rather than gainers. Pure, over rows that already carry
	 * before, after and delta.
	 *
	 * @param array<int,array<string,mixed>> $rows  Movers with before, after, delta, and optionally new (bool).
	 * @param int                            $floor From self::noise_floor().
	 * @param int                            $limit Rows to list; the rest fold.
	 * @return array{listed:array<int,array<string,mixed>>,folded:array{count:int,delta:int},new:array<int,array<string,mixed>>}
	 */
	public static function shape( array $rows, int $floor, int $limit ): array {
		$new    = [];
		$movers = [];
		foreach ( $rows as $row ) {
			if ( ! empty( $row['new'] ) ) {
				if ( (int) ( $row['after'] ?? 0 ) >= self::NEW_PAGE_MIN_VIEWS ) {
					$new[] = $row;
				}
				continue;
			}
			if ( 0 !== (int) ( $row['delta'] ?? 0 ) ) {
				$movers[] = $row;
			}
		}
		usort( $movers, static fn( array $a, array $b ): int => abs( (int) $b['delta'] ) <=> abs( (int) $a['delta'] ) );
		usort( $new, static fn( array $a, array $b ): int => (int) $b['after'] <=> (int) $a['after'] );

		$listed = [];
		$folded = [ 'count' => 0, 'delta' => 0 ];
		foreach ( $movers as $row ) {
			if ( abs( (int) $row['delta'] ) >= $floor && count( $listed ) < $limit ) {
				$listed[] = $row;
				continue;
			}
			$folded['count']++;
			$folded['delta'] += (int) $row['delta'];
		}

		return [
			'listed' => $listed,
			'folded' => $folded,
			'new'    => $new,
		];
	}

	/**
	 * Everything the drivers card renders.
	 *
	 * @param int $limit How many movers to list per section (free lists 3).
	 *
	 * Channels lead: search, social, AI, referral and direct, before and after.
	 * Under them, pages and sources that moved, each a before → after row,
	 * thresholded so a +7 on a 12k month folds into a quiet line. New pages
	 * are listed as new, never as gains. The gained/lost arrays are kept for
	 * readers that predate the channel view (the Pro narrative, the lede).
	 *
	 * @return array{
	 *   headline: string,
	 *   detail: string,
	 *   channels: array<int,array{key:string,label:string,before:int,after:int,delta:int,pct:int|null,hosts:array<int,array>}>,
	 *   movers: array{pages:array<int,array>,sources:array<int,array>},
	 *   folded: array{pages:array{count:int,delta:int},sources:array{count:int,delta:int}},
	 *   new_pages: array<int,array>,
	 *   hidden_junk: int,
	 *   pages: array{gained: array<int, array{label:string,url:string,delta:int}>, lost: array<int, array>},
	 *   sources: array{gained: array<int, array>, lost: array<int, array>},
	 *   mix: string,
	 *   health: array<int, array{level:string,text:string,url:string}>
	 * }
	 */
	public function get( string $start, string $end, bool $compare, int $limit = 3, ?Filters $filters = null ): array {
		$health = $this->get_health( $start, $end, $compare );
		$empty  = [
			'headline'    => '',
			'detail'      => '',
			'channels'    => [],
			'movers'      => [ 'pages' => [], 'sources' => [] ],
			'folded'      => [ 'pages' => [ 'count' => 0, 'delta' => 0 ], 'sources' => [ 'count' => 0, 'delta' => 0 ] ],
			'new_pages'   => [],
			'hidden_junk' => 0,
			'pages'       => [ 'gained' => [], 'lost' => [] ],
			'sources'     => [ 'gained' => [], 'lost' => [] ],
			'mix'         => '',
			'health'      => $health,
		];

		// With no baseline there is no change to explain. Say nothing rather than
		// dress up the current totals as movement.
		if ( ! $compare ) {
			return $empty;
		}

		// A filter combination the rollups cannot answer has no totals to
		// explain either; see Filters::supports().
		if ( $filters instanceof Filters && ! $filters->supports( 'totals' ) ) {
			return $empty;
		}

		$hero  = $this->dashboard->get_hero_stats( $start, $end, true, $filters );
		$since = self::untracked_headline( self::tracking_since(), $start, (int) ( $hero['prior']['pageviews'] ?? 0 ), $end, $hero['prior_range'] ?? null );

		// The range reaches back before Vireo recorded anything itself, so the
		// "change" is imported history meeting an untracked gap. Nothing to explain.
		if ( '' !== $since ) {
			return array_merge( $empty, [ 'headline' => $since ] );
		}

		$floor  = self::noise_floor( max( (int) ( $hero['pageviews'] ?? 0 ), (int) ( $hero['prior']['pageviews'] ?? 0 ) ) );
		$movers = $this->get_movers( $start, $end, $limit, $floor, $filters );

		$split = static function ( array $set ): array {
			return [
				'gained' => array_values( array_filter( $set, static fn( array $r ): bool => $r['delta'] > 0 ) ),
				'lost'   => array_values( array_filter( $set, static fn( array $r ): bool => $r['delta'] < 0 ) ),
			];
		};

		return [
			'headline'    => $this->headline( $hero ),
			'detail'      => $this->detail( $hero, $movers ),
			'channels'    => $movers['channels'],
			'movers'      => [ 'pages' => $movers['pages'], 'sources' => $movers['sources'] ],
			'folded'      => $movers['folded'],
			'new_pages'   => $movers['new_pages'],
			'hidden_junk' => $movers['hidden_junk'],
			'pages'       => $split( $movers['pages'] ),
			'sources'     => $split( $movers['sources'] ),
			// The mix is the whole site's countries and devices, which under a
			// filter would describe traffic the card is not showing.
			'mix'         => $filters instanceof Filters && $filters->is_active() ? '' : $this->mix_shift( $start, $end ),
			'health'      => $health,
		];
	}

	/**
	 * Pages and referrers, ranked by how much they moved the pageview count,
	 * and the channels they roll up into.
	 *
	 * Countries and devices are deliberately excluded: they are shares of the same
	 * traffic, not sources of it. A country "gaining" pageviews is the same visit
	 * counted a second way, so listing it alongside the page it landed on would
	 * double-count the explanation. They get the mix line instead.
	 *
	 * @return array{channels:array<int,array>,pages:array<int,array>,sources:array<int,array>,folded:array,new_pages:array<int,array>,hidden_junk:int,all:array<int,array>}
	 */
	private function get_movers( string $start, string $end, int $limit, int $floor, ?Filters $filters = null ): array {
		$frag = $filters ? $filters->cache_fragment() : 'none';
		// The locale is in the key because labels such as Home are translated.
		$key  = self::CACHE_GROUP . 'movers_' . md5( Sites::current() . '|' . determine_locale() . '|' . Dashboard::compare_mode() . '|' . $start . '|' . $end . '|' . $limit . '|' . $floor . '|' . $frag . '|' . Dashboard::cache_generation() );
		$hit  = get_transient( $key );
		if ( is_array( $hit ) ) {
			return $hit;
		}

		// The candidates have to be gathered by how much they MOVED, not by how big
		// they are now.
		//
		// get_top_pages() and get_top_referrers() rank by current pageviews. A page
		// that fell from 1,200 views to 5 has almost no current traffic, so it sits
		// nowhere near the top of that list — and it is the single biggest mover on
		// the site. Over-fetching does not rescue it: on any site with more pages
		// than the fetch depth it is simply never a candidate, and the losers column
		// comes back empty while the headline reports a fall it cannot explain.
		//
		// So each dimension gets its own query, summing both windows in one indexed
		// scan and ordering by the size of the change.
		[ $prv_start, $prv_end ] = Dashboard::compare_range( $start, $end );
		$weight                  = Dashboard::compare_weight( $start, $end );

		$depth     = max( 25, $limit * 5 );
		$pages     = $this->page_movers( $start, $end, $prv_start, $prv_end, $depth, $weight, $filters );
		$referrers = $this->referrer_movers( $start, $end, $prv_start, $prv_end, $depth, $filters, $weight );

		// A referrer whose visits show no engagement is not a mover worth
		// naming; it is tagged in the referrer card and counted here.
		$suspects = Referrer_Spam::suspects( array_column( $referrers, 'host' ), $start, $end );
		$junk     = 0;
		if ( [] !== $suspects ) {
			$referrers = array_values(
				array_filter(
					$referrers,
					static function ( array $r ) use ( $suspects, &$junk ): bool {
						if ( in_array( $r['host'], $suspects, true ) ) {
							$junk++;
							return false;
						}
						return true;
					}
				)
			);
		}

		$pages_shaped   = self::shape( $pages, $floor, $limit );
		$sources_shaped = self::shape( $referrers, $floor, $limit );

		// The headline still names the single biggest mover across both as the
		// cause, so it keeps a combined view ranked by absolute change.
		$all = array_merge( $pages_shaped['listed'], $sources_shaped['listed'] );
		usort( $all, static fn( array $a, array $b ): int => abs( $b['delta'] ) <=> abs( $a['delta'] ) );

		$result = [
			'channels'    => $this->channels( $start, $end, $prv_start, $prv_end, $weight, $referrers, $filters ),
			'pages'       => $pages_shaped['listed'],
			'sources'     => $sources_shaped['listed'],
			'folded'      => [ 'pages' => $pages_shaped['folded'], 'sources' => $sources_shaped['folded'] ],
			'new_pages'   => $pages_shaped['new'],
			'hidden_junk' => $junk,
			'all'         => $all,
		];

		set_transient( $key, $result, self::CACHE_TTL );
		return $result;
	}

	/**
	 * Before → after for each channel, biggest change first, with the hosts
	 * that moved inside it. Direct is the site minus every referrer, so it
	 * comes from the totals rather than from rows.
	 *
	 * @param array<int,array> $referrers The referrer movers, already cleaned.
	 * @return array<int,array{key:string,label:string,before:int,after:int,delta:int,pct:int|null,hosts:array<int,array>}>
	 */
	private function channels( string $start, string $end, string $prv_start, string $prv_end, float $weight, array $referrers, ?Filters $filters ): array {
		$labels = [
			'search'   => __( 'Search', 'vireo-analytics' ),
			'social'   => __( 'Social', 'vireo-analytics' ),
			'ai'       => __( 'AI assistants', 'vireo-analytics' ),
			'email'    => __( 'Email', 'vireo-analytics' ),
			'referral' => __( 'Other sites', 'vireo-analytics' ),
			'direct'   => __( 'Direct', 'vireo-analytics' ),
		];

		$now   = $this->dashboard->get_referrer_bucket_totals( $start, $end, $filters );
		$prior = $this->dashboard->get_referrer_bucket_totals( $prv_start, $prv_end, $filters );

		$hosts_by = [];
		foreach ( $referrers as $r ) {
			$hosts_by[ (string) $r['bucket'] ][] = $r;
		}

		$out = [];
		foreach ( $labels as $key => $label ) {
			if ( 'direct' === $key ) {
				$after  = (int) ( $this->dashboard->get_direct_totals( $start, $end, $filters )['pageviews'] ?? 0 );
				$before = (int) round( (int) ( $this->dashboard->get_direct_totals( $prv_start, $prv_end, $filters )['pageviews'] ?? 0 ) * $weight );
			} else {
				$after  = (int) ( $now[ $key ]['pageviews'] ?? 0 );
				$before = (int) round( (int) ( $prior[ $key ]['pageviews'] ?? 0 ) * $weight );
			}
			if ( 0 === $after && 0 === $before ) {
				continue;
			}
			$hosts = $hosts_by[ $key ] ?? [];
			usort( $hosts, static fn( array $a, array $b ): int => abs( $b['delta'] ) <=> abs( $a['delta'] ) );
			$out[] = [
				'key'    => $key,
				'label'  => $label,
				'before' => $before,
				'after'  => $after,
				'delta'  => $after - $before,
				'pct'    => $before > 0 ? (int) round( ( $after - $before ) / $before * 100 ) : null,
				'hosts'  => array_slice( $hosts, 0, 8 ),
			];
		}
		usort( $out, static fn( array $a, array $b ): int => abs( $b['delta'] ) <=> abs( $a['delta'] ) );
		return $out;
	}

	/**
	 * Pages that moved, ranked by the size of the move.
	 *
	 * Both windows are summed in one scan over a date-indexed range, so this costs
	 * a single query rather than one per period. A page published inside the
	 * current period is marked new: it has nothing to be compared with.
	 *
	 * @return array<int, array{label:string,url:string,kind:string,before:int,after:int,delta:int,post_id:int,new:bool}>
	 */
	private function page_movers( string $cur_start, string $cur_end, string $prv_start, string $prv_end, int $depth, float $weight = 1.0, ?Filters $filters = null ): array {
		global $wpdb;

		// One page is not a list of movers, and a device or country filter has
		// no per-page rollup to rank; see Filters::supports().
		if ( $filters instanceof Filters && ( $filters->has_page() || ! $filters->supports( 'pages' ) ) ) {
			return [];
		}
		// Under a source or referrer filter the pages come from the post ×
		// referrer table instead.
		if ( $filters instanceof Filters && ( '' !== $filters->source || $filters->has_ref() ) ) {
			return $this->page_movers_by_referrer( $cur_start, $cur_end, $prv_start, $prv_end, $depth, $weight, $filters );
		}

		$stats = Sites::table( 'post_stats' );
		$paths = Sites::table( 'paths' );
		$extra = ( $filters instanceof Filters ? $filters : new Filters() )->extra_sql( 's.post_id', 's.path_id' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- transient-cached by the caller; the Filters::extra_sql() fragments are literals with every value bound in the args
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// The aggregate is wrapped in a derived table: MariaDB will not let
				// ABS() take an alias that refers to a group function.
				// Grouped by path alone, so a page recorded both with and without its
				// post ID (the front page as a bare "/") is one row, not two.
				"SELECT t.post_id, t.path, t.after_pv, t.before_pv, t.first_seen FROM (
				     SELECT MAX(s.post_id) AS post_id,
				            p.path AS path,
				            SUM(CASE WHEN s.date BETWEEN %s AND %s THEN s.pageviews ELSE 0 END) AS after_pv,
				            ROUND(SUM(CASE WHEN s.date BETWEEN %s AND %s THEN s.pageviews ELSE 0 END) * %f) AS before_pv,
				            MIN(s.date) AS first_seen
				     FROM {$stats} s
				     LEFT JOIN {$paths} p ON p.id = s.path_id{$extra['join']}
				     WHERE s.date BETWEEN %s AND %s{$extra['where']}
				     GROUP BY p.path
				 ) t
				 WHERE t.after_pv <> t.before_pv
				 ORDER BY ABS(t.after_pv - t.before_pv) DESC
				 LIMIT %d",
				array_merge( [ $cur_start, $cur_end, $prv_start, $prv_end, $weight ], $extra['tables'], [ $prv_start, $cur_end ], $extra['args'], [ $depth ] )
			),
			ARRAY_A
		);

		$out = [];
		foreach ( (array) $rows as $r ) {
			$post_id = (int) $r['post_id'];
			$title   = Dashboard::public_post( $post_id )['title'];
			$path    = (string) $r['path'];
			$out[]   = [
				'label'   => Dashboard::page_label( $title, $path ),
				'url'     => $path,
				'kind'    => 'page',
				'before'  => (int) $r['before_pv'],
				'after'   => (int) $r['after_pv'],
				'delta'   => (int) $r['after_pv'] - (int) $r['before_pv'],
				'post_id' => $post_id,
				'new'     => self::is_new_page( $post_id, (string) $r['first_seen'], $cur_start ),
			];
		}

		return $out;
	}

	/**
	 * Whether a page came into being inside the period: a post by its publish
	 * date, in the site's day; anything else (a headless or connected page) by
	 * the first day it was seen. Pure given the dates.
	 */
	public static function is_new_page( int $post_id, string $first_seen, string $period_start, ?string $post_date = null ): bool {
		if ( $post_id > 0 ) {
			if ( null === $post_date ) {
				$post_date = (string) get_post_field( 'post_date', $post_id );
			}
			return '' !== $post_date && substr( $post_date, 0, 10 ) >= $period_start;
		}
		return '' !== $first_seen && $first_seen >= $period_start;
	}

	/**
	 * Pages that moved under a source or referrer filter, from the post ×
	 * referrer table. Direct is left out: subtracting two moving totals per
	 * post explains nothing a reader can act on.
	 *
	 * @return array<int, array{label:string,url:string,kind:string,before:int,after:int,delta:int,post_id:int,new:bool}>
	 */
	private function page_movers_by_referrer( string $cur_start, string $cur_end, string $prv_start, string $prv_end, int $depth, float $weight, Filters $filters ): array {
		global $wpdb;

		if ( $filters->is_direct() ) {
			return [];
		}
		$q = $filters->referrer_query( true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- transient-cached by the caller; the fragments are literals from Filters with every value bound in the args
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT t.post_id, t.after_pv, t.before_pv FROM (
				     SELECT s.post_id,
				            SUM(CASE WHEN s.date BETWEEN %s AND %s THEN s.pageviews ELSE 0 END) AS after_pv,
				            ROUND(SUM(CASE WHEN s.date BETWEEN %s AND %s THEN s.pageviews ELSE 0 END) * %f) AS before_pv
				     FROM ' . $q['from'] . '
				     WHERE s.date BETWEEN %s AND %s' . $q['where'] . '
				     GROUP BY s.post_id
				 ) t
				 WHERE t.after_pv <> t.before_pv
				 ORDER BY ABS(t.after_pv - t.before_pv) DESC
				 LIMIT %d',
				array_merge( [ $cur_start, $cur_end, $prv_start, $prv_end, $weight ], $q['tables'], [ $prv_start, $cur_end ], $q['args'], [ $depth ] )
			),
			ARRAY_A
		);

		$out = [];
		foreach ( (array) $rows as $r ) {
			$post_id = (int) $r['post_id'];
			$post    = Dashboard::public_post( $post_id );
			$path    = '' !== $post['url'] ? (string) wp_parse_url( $post['url'], PHP_URL_PATH ) : '';
			$out[]   = [
				'label'   => Dashboard::page_label( $post['title'], $path ),
				'url'     => $path,
				'kind'    => 'page',
				'before'  => (int) $r['before_pv'],
				'after'   => (int) $r['after_pv'],
				'delta'   => (int) $r['after_pv'] - (int) $r['before_pv'],
				'post_id' => $post_id,
				'new'     => self::is_new_page( $post_id, '', $cur_start ),
			];
		}

		return $out;
	}

	/**
	 * Referrers that moved, ranked by the size of the move. Several URLs fold into
	 * one host, so the folding happens here rather than in SQL.
	 *
	 * The site's own hosts, internal addresses and known spam never appear:
	 * internal navigation is not a source, 127.0.0.1 is not a site, and spam
	 * is not a reader. Suspected junk is left for the caller, which counts it.
	 *
	 * @return array<int, array{label:string,host:string,url:string,kind:string,bucket:string,before:int,after:int,delta:int}>
	 */
	private function referrer_movers( string $cur_start, string $cur_end, string $prv_start, string $prv_end, int $depth, ?Filters $filters = null, float $weight = 1.0 ): array {
		global $wpdb;

		if ( $filters instanceof Filters && ! $filters->supports( 'referrers' ) ) {
			return [];
		}

		// The rows the filters select: a source bucket, a host, or the
		// referrers of one page from the post × referrer table.
		$q = ( $filters instanceof Filters ? $filters : new Filters() )->referrer_query();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- transient-cached by the caller; the fragments are literals from Filters with every value bound in the args
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT t.url, t.after_pv, t.before_pv FROM (
				     SELECT u.url AS url,
				            SUM(CASE WHEN s.date BETWEEN %s AND %s THEN s.pageviews ELSE 0 END) AS after_pv,
				            ROUND(SUM(CASE WHEN s.date BETWEEN %s AND %s THEN s.pageviews ELSE 0 END) * %f) AS before_pv
				     FROM ' . $q['from'] . '
				     WHERE s.date BETWEEN %s AND %s' . $q['where'] . '
				     GROUP BY u.url
				 ) t
				 WHERE t.after_pv <> t.before_pv
				 ORDER BY ABS(t.after_pv - t.before_pv) DESC
				 LIMIT %d',
				// Fold to hosts after, so leave room.
				array_merge( [ $cur_start, $cur_end, $prv_start, $prv_end, $weight ], $q['tables'], [ $prv_start, $cur_end ], $q['args'], [ $depth * 2 ] )
			),
			ARRAY_A
		);

		$own = vireo_own_hosts();

		$by_host = [];
		foreach ( (array) $rows as $r ) {
			$stored = (string) $r['url'];
			$host   = vireo_canonical_host( $stored );
			if ( '' === $host || vireo_is_internal_host( $host ) || in_array( $host, $own, true ) || Referrer_Spam::is_spam( $host ) ) {
				continue;
			}
			if ( ! isset( $by_host[ $host ] ) ) {
				$by_host[ $host ] = [
					'label'  => vireo_referrer_label( $host ),
					'host'   => $host,
					'url'    => '',
					'kind'   => 'referrer',
					'bucket' => vireo_source_type( $host ),
					'before' => 0,
					'after'  => 0,
					'delta'  => 0,
				];
			}
			$by_host[ $host ]['before'] += (int) $r['before_pv'];
			$by_host[ $host ]['after']  += (int) $r['after_pv'];
			$by_host[ $host ]['delta']   = $by_host[ $host ]['after'] - $by_host[ $host ]['before'];
		}

		// Folding can cancel a host out to zero; it is not a mover then.
		return array_values(
			array_filter( $by_host, static fn( array $r ): bool => 0 !== $r['delta'] )
		);
	}

	/**
	 * The day Vireo itself first recorded, or '' when unknown (installs that
	 * predate the option, where nothing is held back).
	 */
	public static function tracking_since(): string {
		$since = (string) get_option( Installer::TRACKING_SINCE_OPTION, '' );
		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $since ) ? $since : '';
	}

	/**
	 * Neutral line for a range that starts before tracking did, when imported
	 * history gives it a prior period to misread. '' means compare as usual,
	 * which includes a range and prior period that are both wholly imported
	 * (pass $end and $prior_range to check).
	 *
	 * @param array{0:string,1:string}|null $prior_range
	 */
	public static function untracked_headline( string $since, string $start, int $prior, string $end = '', ?array $prior_range = null ): string {
		if ( '' === $since || $start >= $since || $prior <= 0 ) {
			return '';
		}

		if ( '' !== $end && null !== $prior_range && Import_History::covers( $start, $end ) && Import_History::covers( $prior_range[0], $prior_range[1] ) ) {
			return '';
		}

		/* translators: %s: the first day Vireo recorded, e.g. Oct 21, 2026 */
		return sprintf( __( 'Vireo started recording on %s. Comparisons start once a full period is in.', 'vireo-analytics' ), vireo_format_day( $since ) );
	}

	/**
	 * "Pageviews are down 25%." Plain, and always true.
	 */
	private function headline( array $hero ): string {
		$prior = (int) ( $hero['prior']['pageviews'] ?? 0 );
		$now   = (int) ( $hero['pageviews'] ?? 0 );

		if ( $prior <= 0 ) {
			return $now > 0 ? __( 'No prior period to compare against yet.', 'vireo-analytics' ) : '';
		}

		$pct = (int) round( ( ( $now - $prior ) / $prior ) * 100 );

		if ( 0 === $pct ) {
			return 'year' === Dashboard::compare_mode()
				? __( 'Pageviews are flat on the same period last year.', 'vireo-analytics' )
				: __( 'Pageviews are flat on the prior period.', 'vireo-analytics' );
		}

		return $pct > 0
			/* translators: %d: percentage increase */
			? sprintf( __( 'Pageviews are up %d%%.', 'vireo-analytics' ), $pct )
			/* translators: %d: percentage decrease, without the minus sign */
			: sprintf( __( 'Pageviews are down %d%%.', 'vireo-analytics' ), abs( $pct ) );
	}

	/**
	 * The second sentence, naming a cause — but only when one exists.
	 *
	 * A channel first: when one channel carries half the change, "Search
	 * traffic fell 24%, mostly google.com" says where to look. Otherwise a
	 * single mover has to account for a quarter of the whole change before we
	 * point at it. A drop spread evenly over forty pages has no headline cause,
	 * and saying "most of the drop is /some-page" when that page is 4% of it
	 * would be a lie the numbers underneath immediately contradict.
	 */
	private function detail( array $hero, array $movers ): string {
		$prior = (int) ( $hero['prior']['pageviews'] ?? 0 );
		$now   = (int) ( $hero['pageviews'] ?? 0 );
		$total = $now - $prior;

		if ( 0 === $total ) {
			return '';
		}

		$channel = self::channel_sentence( (array) ( $movers['channels'] ?? [] ), $total );
		if ( '' !== $channel ) {
			return $channel;
		}

		if ( empty( $movers['all'] ) ) {
			return '';
		}

		$top          = $movers['all'][0];
		$top['label'] = mb_strimwidth( (string) $top['label'], 0, 60, '…' );

		// The biggest mover has to point the same way as the total. A page that grew
		// during an overall collapse is not the explanation for the collapse.
		if ( ( $total > 0 ) !== ( $top['delta'] > 0 ) ) {
			return '';
		}

		$share = abs( $total ) > 0 ? abs( $top['delta'] ) / abs( $total ) : 0.0;
		if ( $share < self::HEADLINE_SHARE ) {
			return '';
		}

		if ( $total < 0 ) {
			return 'referrer' === $top['kind']
				/* translators: %s: referrer host, e.g. google.com */
				? sprintf( __( 'Most of the drop is traffic that stopped coming from %s.', 'vireo-analytics' ), $top['label'] )
				/* translators: %s: page title */
				: sprintf( __( 'Most of the drop is %s.', 'vireo-analytics' ), $top['label'] );
		}

		return 'referrer' === $top['kind']
			/* translators: %s: referrer host */
			? sprintf( __( 'Most of the rise is new traffic from %s.', 'vireo-analytics' ), $top['label'] )
			/* translators: %s: page title */
			: sprintf( __( 'Most of the rise is %s.', 'vireo-analytics' ), $top['label'] );
	}

	/**
	 * "Search traffic fell 24%, mostly google.com." when one channel, moving
	 * the same way as the total, carries at least half of it. Pure.
	 *
	 * @param array<int,array> $channels From self::channels(), biggest change first.
	 * @param int              $total    The change in pageviews.
	 */
	public static function channel_sentence( array $channels, int $total ): string {
		if ( 0 === $total || [] === $channels ) {
			return '';
		}
		$top = $channels[0];
		if ( ( $total > 0 ) !== ( (int) $top['delta'] > 0 ) || null === ( $top['pct'] ?? null ) ) {
			return '';
		}
		if ( abs( (int) $top['delta'] ) < abs( $total ) * self::CHANNEL_SHARE ) {
			return '';
		}

		$host = '';
		foreach ( (array) ( $top['hosts'] ?? [] ) as $h ) {
			if ( ( (int) $h['delta'] > 0 ) === ( $total > 0 ) && abs( (int) $h['delta'] ) >= abs( (int) $top['delta'] ) * self::HEADLINE_SHARE ) {
				$host = (string) $h['label'];
			}
			break;
		}

		$pct = abs( (int) $top['pct'] );
		if ( $total < 0 ) {
			return '' !== $host
				/* translators: 1: channel such as Search, 2: percentage fall, 3: referrer host */
				? sprintf( __( '%1$s traffic fell %2$d%%, mostly %3$s.', 'vireo-analytics' ), $top['label'], $pct, $host )
				/* translators: 1: channel such as Search, 2: percentage fall */
				: sprintf( __( '%1$s traffic fell %2$d%%.', 'vireo-analytics' ), $top['label'], $pct );
		}
		return '' !== $host
			/* translators: 1: channel such as Search, 2: percentage rise, 3: referrer host */
			? sprintf( __( '%1$s traffic rose %2$d%%, mostly %3$s.', 'vireo-analytics' ), $top['label'], $pct, $host )
			/* translators: 1: channel such as Search, 2: percentage rise */
			: sprintf( __( '%1$s traffic rose %2$d%%.', 'vireo-analytics' ), $top['label'], $pct );
	}

	/**
	 * The single biggest shift in the device mix, in percentage points.
	 *
	 * Only worth a line when it actually moved. A 0.4pp wobble between desktop and
	 * mobile is what every site does every week.
	 */
	private function mix_shift( string $start, string $end ): string {
		$devices = $this->dashboard->get_devices( $start, $end, true );
		$rows    = $devices['devices'] ?? [];

		$best = null;
		foreach ( $rows as $r ) {
			$pp = isset( $r['pp_delta'] ) ? (float) $r['pp_delta'] : 0.0;
			if ( null === $best || abs( $pp ) > abs( (float) $best['pp_delta'] ) ) {
				$best = $r;
			}
		}

		if ( null === $best || abs( (float) $best['pp_delta'] ) < self::MIX_MIN_PP ) {
			return '';
		}

		$pp    = (float) $best['pp_delta'];
		$label = (string) $best['label'];

		return $pp > 0
			/* translators: 1: device type e.g. Mobile, 2: change in percentage points */
			? sprintf( __( '%1$s\'s share of visitors rose %2$s points.', 'vireo-analytics' ), $label, number_format_i18n( $pp, 1 ) )
			/* translators: 1: device type, 2: change in percentage points */
			: sprintf( __( '%1$s\'s share of visitors fell %2$s points.', 'vireo-analytics' ), $label, number_format_i18n( abs( $pp ), 1 ) );
	}

	/**
	 * Things that are wrong, rather than things that changed.
	 *
	 * @return array<int, array{level:string,text:string,url:string}>
	 */
	public function get_health( string $start, string $end, bool $compare = true ): array {
		$out = [];

		$tracking = $this->check_tracking_stopped();
		if ( '' !== $tracking ) {
			$out[] = [
				'level' => 'error',
				'text'  => $tracking,
				'url'   => admin_url( 'admin.php?page=' . Settings::PAGE_SLUG ),
			];
		}

		$geo = $this->check_geo();
		if ( '' !== $geo ) {
			$out[] = [
				'level' => 'warn',
				'text'  => $geo,
				'url'   => admin_url( 'admin.php?page=' . Settings::PAGE_SLUG ),
			];
		}

		$not_found = $this->check_404_spike( $start, $end );
		if ( '' !== $not_found ) {
			$out[] = [ 'level' => 'warn', 'text' => $not_found, 'url' => '' ];
		}

		// Only worth saying when nothing else is saying it. With compare on, the
		// headline already opens with "Pageviews are down 42%", so an alert repeating
		// that under it is noise dressed as a warning. With compare off there is no
		// headline, and a 40% cliff is worth flagging even unasked.
		if ( ! $compare ) {
			$anomaly = $this->check_anomaly( $start, $end );
			if ( '' !== $anomaly ) {
				$out[] = [ 'level' => 'warn', 'text' => $anomaly, 'url' => '' ];
			}
		}

		return $out;
	}

	/**
	 * The alert nothing else gives you: a beacon that has stopped firing looks
	 * exactly like a site nobody visited. Compare the last complete day against the
	 * week before it.
	 */
	private function check_tracking_stopped(): string {
		global $wpdb;
		$table = Sites::table( 'site_stats' );

		$today     = vireo_bucket_date();
		$yesterday = gmdate( 'Y-m-d', strtotime( '-1 day', strtotime( $today ) ) );
		$week_ago  = gmdate( 'Y-m-d', strtotime( '-8 days', strtotime( $today ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- cheap, and cached by the caller's transient
		$last = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COALESCE(SUM(pageviews),0) FROM %i WHERE date = %s', $table, $yesterday )
		);
		if ( $last > 0 ) {
			return '';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- as above
		$before = (float) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COALESCE(AVG(pageviews),0) FROM %i WHERE date BETWEEN %s AND %s',
				$table,
				$week_ago,
				gmdate( 'Y-m-d', strtotime( '-2 days', strtotime( $today ) ) )
			)
		);

		if ( $before < self::TRACKING_MIN_DAILY ) {
			return '';
		}

		return __( 'No pageviews were recorded yesterday, but this site was busy the week before. Tracking may have stopped.', 'vireo-analytics' );
	}

	/**
	 * Every visitor landing as Unknown. Mark hit this on a fresh install.
	 */
	private function check_geo(): string {
		if ( class_exists( Geo_Lookup::class ) && Geo_Lookup::resolves_countries() ) {
			return '';
		}

		global $wpdb;
		$table = Sites::table( 'geo_stats' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- cached by caller
		$resolved = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE country_code <> %s AND country_code <> %s', $table, 'XX', '' )
		);
		if ( $resolved > 0 ) {
			return '';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- cached by caller
		$unknown = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE country_code = %s', $table, 'XX' ) );
		if ( $unknown < 1 ) {
			return '';
		}

		return __( 'Every visitor is being recorded as Unknown. Countries will stay empty until geo-location is set up.', 'vireo-analytics' );
	}

	private function check_404_spike( string $start, string $end ): string {
		global $wpdb;
		$table = Sites::table( '404_stats' );

		[ $ps, $pe ] = Dashboard::compare_range( $start, $end );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- cached by caller
		$now = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COALESCE(SUM(hits),0) FROM %i WHERE date BETWEEN %s AND %s', $table, $start, $end )
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- cached by caller
		$before = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COALESCE(SUM(hits),0) FROM %i WHERE date BETWEEN %s AND %s', $table, $ps, $pe )
		);

		if ( $now < self::NOT_FOUND_MIN_HITS || $before < 1 ) {
			return '';
		}

		$pct = (int) round( ( ( $now - $before ) / $before ) * 100 );
		if ( $pct < self::NOT_FOUND_SPIKE_PCT ) {
			return '';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- cached by caller
		$worst = (string) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT path FROM %i WHERE date BETWEEN %s AND %s GROUP BY path ORDER BY SUM(hits) DESC LIMIT 1',
				$table,
				$start,
				$end
			)
		);

		return sprintf(
			/* translators: 1: percentage increase, 2: the worst-offending path */
			__( '404 errors are up %1$d%%, mostly on %2$s.', 'vireo-analytics' ),
			$pct,
			'' !== $worst ? $worst : '/'
		);
	}

	private function check_anomaly( string $start, string $end ): string {
		$hero  = $this->dashboard->get_hero_stats( $start, $end, true, null );
		$prior = (int) ( $hero['prior']['pageviews'] ?? 0 );

		if ( '' !== self::untracked_headline( self::tracking_since(), $start, $prior, $end, $hero['prior_range'] ?? null ) ) {
			return '';
		}
		$now   = (int) ( $hero['pageviews'] ?? 0 );

		if ( $prior < self::ANOMALY_MIN_PRIOR ) {
			return '';
		}

		$pct = (int) round( ( ( $now - $prior ) / $prior ) * 100 );
		if ( abs( $pct ) < self::ANOMALY_PCT ) {
			return '';
		}

		return $pct < 0
			/* translators: %d: percentage drop, without the minus sign */
			? sprintf( __( 'Traffic is down %d%% on the prior period, well beyond normal variation.', 'vireo-analytics' ), abs( $pct ) )
			/* translators: %d: percentage rise */
			: sprintf( __( 'Traffic is up %d%% on the prior period, well beyond normal variation.', 'vireo-analytics' ), $pct );
	}
}
