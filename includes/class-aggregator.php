<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/trait-aggregator-buffer-reader.php';
require_once __DIR__ . '/trait-aggregator-writer.php';
require_once __DIR__ . '/trait-aggregator-guards.php';
require_once __DIR__ . '/trait-aggregator-accumulator.php';

/**
 * Per-minute batch job that drains the pageview buffer file and folds its
 * contents into the five daily rollup tables: site totals, per-post, referrer
 * hosts, country, and device.
 *
 * Flow:
 *   1. Rename buffer file to `.busy` so concurrent tracker writes create a
 *      fresh buffer.
 *   2. Read the `.busy` file line by line; each line is a serialized pageview
 *      record. Accumulate counts in memory, keyed by rollup.
 *   3. Bulk-upsert each rollup table. The string-keyed dimensions (paths,
 *      referrer hosts) go through Upserter first to turn strings into ids.
 *
 * Date bucketing uses the site's timezone (vireo_bucket_date), because the
 * dashboard's date pickers do. Bucketing in UTC while the ranges were built in
 * site time filed evening traffic under the next day for every site east of
 * UTC, so "today" was missing hours it should have had.
 */
final class Aggregator {

	use Aggregator_Buffer_Reader;
	use Aggregator_Writer;
	use Aggregator_Guards;
	use Aggregator_Accumulator;

	/**
	 * Legacy marker line, skipped on read so an old buffer written by a build
	 * that emitted one still parses.
	 *
	 * Nothing writes it any more, and the comment here used to claim otherwise.
	 * It would not be a protection in any case: buffers are `.csv`, so a PHP
	 * guard line at the top stops nothing. What actually keeps a buffer out of
	 * the browser is `Salt_Manager::harden_directory()` (.htaccess on Apache,
	 * web.config on IIS, an index.php stub) plus a 128-bit random filename —
	 * and on nginx, where neither config file is read, that filename is the
	 * whole defence. Buffers hold raw IPs and live for about a minute.
	 */
	private const BUFFER_MARKER = '<?php exit; ?>';

	/** Passes at one snapshot before it is set aside instead of retried forever. */
	private const MAX_SNAPSHOT_ATTEMPTS = 5;

	/** Where a stalled aggregator is recorded so someone can actually see it. */
	public const STALL_OPTION = 'vireo_aggregator_stall';

	/** Live buffers drained in one tick. Bounded so a backlog cannot run the cron past its timeout. */
	private const MAX_BUFFERS_PER_RUN = 20;

	/**
	 * Rows per multi-row INSERT. A day with thousands of distinct paths in one
	 * statement can exceed the server's max_allowed_packet, and a snapshot that
	 * fails that way fails the same way on every retry until it is set aside.
	 */
	private const INSERT_BATCH = 500;

	/**
	 * Burst rule defaults, see over_burst(). Tuned with the
	 * `vireo_burst_thresholds` filter.
	 *
	 * FLOOR and DAY_FLOOR: direct landings per hour and per day on one page
	 * from one browser, OS and device type that always count, so a small
	 * site's baseline of one or two can't make a dozen readers a burst.
	 * MULTIPLIER and DAY_MULTIPLIER: how far over its usual hour or day that
	 * kind of browser has to be. The day's is lower because a whole day is
	 * steady where an hour is not: real traffic peaks at several times its
	 * median hour every morning, but a cohort's day rarely strays far from its
	 * median day, and a real surge that does comes with a referrer, a spread of
	 * devices or readers going on to a second page, all of which skip the rule.
	 * SINGLE_PAGE: the share of its visitors in the window who stopped at one
	 * page. COHORT_SHARE: the share of the page's direct landings in the
	 * window it has to make up.
	 */
	private const BURST_FLOOR          = 100;
	private const BURST_DAY_FLOOR      = 300;
	private const BURST_MULTIPLIER     = 10;
	private const BURST_DAY_MULTIPLIER = 5;
	private const BURST_BASELINE_DAYS  = 14;
	private const BURST_SINGLE_PAGE    = 0.9;
	private const BURST_COHORT_SHARE   = 0.8;

	/** Bot category for hits over a burst. */
	public const BURST_CATEGORY = 'burst';

	private static ?Aggregator $instance = null;

	/** @var array<string, object{pageviews:int, visitors:int}> date => counts */
	private array $site_rollup = [];

	/** Option holding, per connected site, how many new pages were added today: `[site_id => ['date' => Y-m-d, 'count' => n]]`. */
	public const NEW_PATHS_OPTION = 'vireo_store_new_paths';

	/** @var array<string,bool> Paths the store's pages table already has, for the site in context, this run. */
	private array $known_store_paths = [];

	/** @var array<string, array<string, object{pageviews:int, visitors:int, post_id:int}>> date => path => counts */
	private array $post_rollup = [];

	/** @var array<string, array<string, object{pageviews:int, visitors:int}>> date => host => counts */
	private array $referrer_rollup = [];

	/** @var array<string, array<string, object{pageviews:int, visitors:int}>> date => country => counts */
	private array $geo_rollup = [];

	/** @var array<string, array<string, object{pageviews:int, visitors:int, browser:string, os:string, device_type:string}>> date => bucket_key => counts */
	private array $device_rollup = [];

	/** @var array<string, array<string, object{pageviews:int, visitors:int, source:string, country:string}>> date => "source|country" => counts */
	private array $source_geo_rollup = [];

	/** @var array<string, array<string, object{pageviews:int, visitors:int, source:string, browser:string, os:string, device_type:string}>> date => "source|bucket_key" => counts */
	private array $source_device_rollup = [];

	/** @var array<string, array<string, object{pageviews:int, visitors:int, source:string, hour:int}>> date => "source|hour" => counts */
	private array $source_hour_rollup = [];

	/** @var array<string, array<string, object{count:int, unique_count:int, name:string, value:string}>> date => event_key => counts */
	private array $event_rollup = [];

	/** @var array<string, array<string, object{page:string, target:string, label:string, kind:string, clicks:int}>> date => click_hash => counts */
	private array $click_rollup = [];

	/** @var array<string, array<int, object{completions:int, unique_completions:int, total_value:float}>> date => goal_id => counts */
	private array $goal_rollup = [];

	/** @var array<string, array<string, object{hits:int}>> date => category => counts */
	private array $bot_rollup = [];

	private ?bool $datacenter_filter = null;

	/** @var array<string, float> "date|browser|os|device_type" => usual direct pageviews a day, for the run. */
	private array $burst_baseline = [];

	/** @var array<string, array<int, object{pageviews:int, visitors:int, hour:int}>> date => hour => counts */
	private array $hour_rollup = [];

	/** @var array<int,int> Minute start => pageviews, for Realtime. */
	private array $minute_rollup = [];

	/** @var array<string, array<string, object{pageviews:int, visitors:int, post_id:int, host:string}>> date => "post_id|host" => counts */
	private array $post_referrer_rollup = [];

	/** @var array<string, array<string, object{samples:int, seconds:int}>> date => path => active time */
	private array $time_rollup = [];

	/** @var array<string, object{visitors:int, multi_page:int}> date => visitors for the bounce rate */
	private array $bounce_rollup = [];

	/** @var array<string, array<string, object{dim:string, dim_value:string, visitors:int, multi_page:int, pageviews:int, samples:int, seconds:int}>> date => "dim|value" => engagement */
	private array $engagement_rollup = [];

	/** @var array<string,int> Referrer host => va_referrer_urls id, for the run. */
	private array $engagement_ref_ids = [];

	/** @var array<int,string> va_referrer_urls id => host, for the run. */
	private array $engagement_ref_hosts = [];

	/**
	 * Within-run cache in front of the va_visitor_seen table, so repeat hits
	 * from the same visitor in one batch don't re-query. The table, not this
	 * array, decides whether a visitor is new — see first_sighting().
	 *
	 * @var array<string, bool>
	 */
	private array $seen_cache = [];

	/**
	 * Pageviews each visitor has contributed per day, overall and per path,
	 * keyed "date|dedupe_key". Seeded from va_visitor_load the first time a key
	 * is met in a run and written back on flush, so the cap holds across
	 * batches. Overlapping runs can each count a few hits past it; the cap is a
	 * ceiling on runaway clients, not an exact quota.
	 *
	 * @var array<string, int>
	 */
	private array $load = [];

	/** @var array<string, int> Increments made this run, written on flush. */
	private array $load_delta = [];

	/** @var array<int, bool> Post IDs already checked this run. */
	private array $post_is_public = [];

	/** Why the last flush failed, kept so the stall record can say. */
	private string $last_write_error = '';

	/**
	 * Core Web Vitals histograms: date => metric => bucket => samples.
	 *
	 * Buckets rather than a running total, because the number that matters for
	 * these is the 75th percentile and an average cannot be recovered into one.
	 * A handful of very slow loads is exactly what a mean hides and a
	 * percentile exposes.
	 *
	 * @var array<string, array<string, array<int,int>>>
	 */
	private array $vitals_rollup = [];

	public static function instance(): self {
		if ( self::$instance === null ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'vireo_flush_buffer', [ $this, 'run' ] );
		add_action( 'vireo_purge_hour_stats', [ $this, 'purge_hour_stats' ] );
		add_action( 'admin_notices', [ __CLASS__, 'stall_notice' ] );
	}

	/**
	 * Daily job. Drops hourly rows older than the retention window (default 7
	 * days). Daily rollups remain the long-term store; the hourly chart is
	 * only meaningful for recent ranges.
	 */
	public function purge_hour_stats(): void {
		$this->purge_hour_stats_site();
		foreach ( self::site_ids() as $site_id ) {
			Sites::switch_to( $site_id );
			try {
				$this->purge_hour_stats_site();
			} finally {
				Sites::restore();
			}
		}
	}

	private function purge_hour_stats_site(): void {
		global $wpdb;
		$days   = (int) apply_filters( 'vireo_hour_stats_retention_days', 7 );
		$days   = max( 1, min( 90, $days ) );
		$cutoff = gmdate( 'Y-m-d', time() - ( $days * DAY_IN_SECONDS ) );
		foreach ( [ 'hour_stats', 'source_hour_stats' ] as $name ) {
			$table = Sites::table( $name );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- schema probe, uncacheable
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- maintenance delete
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE date < %s', $table, $cutoff ) );
		}
	}

	/**
	 * Cron entry point. Hooked to `vireo_flush_buffer` (every minute).
	 */
	public function run(): void {
		update_option( 'vireo_last_aggregation_at', time(), false );

		// The main site, then each connected site in its own context. Every
		// table name a writer uses comes from Sites::table() and every buffer
		// path from Collector::upload_dir(), both of which follow the context,
		// so a site's records can only ever land in that site's tables.
		$flushed = $this->run_site();

		foreach ( self::site_ids() as $site_id ) {
			Sites::switch_to( $site_id );
			try {
				$this->run_site();
			} finally {
				Sites::restore();
			}
		}

		// A site removed while a beacon was still writing can leave its
		// directory behind, holding raw IPs that nothing would ever drain.
		Sites::remove_orphan_dirs();

		// Once per run and only for this site's own data: listeners such as the
		// Pro spike detector read the main tables directly.
		if ( $flushed ) {
			do_action( 'vireo_after_flush' );
		}
	}

	/**
	 * Every connected site's id, in the order they were added. Separate so a
	 * test can drive the per-site loop without the option.
	 *
	 * @return array<int,int>
	 */
	public static function site_ids(): array {
		return array_keys( Sites::all() );
	}

	/**
	 * Drain the buffers of the site in context.
	 */
	private function run_site(): bool {
		// Anything a previous run left behind: a cron that died between taking a
		// snapshot and writing it to the DB. Those hits are still on disk (with
		// IP and UA in them), so replay them before doing anything else rather
		// than leaving them to rot in uploads.
		$this->replay_abandoned_snapshots();

		// Usually one file. Two requests that both find no live buffer will each
		// mint one, and draining only the first lets a burst create them faster
		// than they are drained, with each new file carrying its own size
		// allowance.
		$live_buffers = Collector::live_buffers();
		if ( empty( $live_buffers ) ) {
			return false;
		}

		$drained = 0;
		$ok      = false;

		foreach ( $live_buffers as $live_buffer ) {
			if ( $drained >= self::MAX_BUFFERS_PER_RUN ) {
				// The rest keep until the next tick rather than running this one
				// past the cron timeout and leaving snapshots half-written.
				break;
			}

			if ( ! is_file( $live_buffer ) ) {
				continue;
			}

			// Swap the live buffer out of the way so new pageviews land in a fresh
			// file while we process this snapshot. rename() is atomic on POSIX (unlike
			// WP_Filesystem::move()), so concurrent writers can't interleave with our
			// read. The name is unique per run so two overlapping crons can never
			// fight over the same snapshot.
			$snapshot = self::snapshot_name( $live_buffer, 1 );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename,Generic.PHP.NoSilencedErrors.Discouraged -- benign on race; we just skip this tick
			if ( ! @rename( $live_buffer, $snapshot ) ) {
				self::record_stall( 'could not rename the live buffer for processing', $live_buffer );
				continue;
			}

			$drained++;

			if ( $this->process_snapshot( $snapshot ) ) {
				$ok = true;
			}
		}

		if ( $ok ) {
			self::clear_stall();
		}

		return $ok;
	}

	/** Bucket index for a raw metric value. Widths are in VITALS_BUCKETS. */
	public static function vitals_bucket( string $metric, int $value ): int {
		$widths = [
			'lcp' => 100,
			'inp' => 25,
			'cls' => 10,
		];
		$caps   = [
			'lcp' => 100,
			'inp' => 80,
			'cls' => 100,
		];

		$width = $widths[ $metric ] ?? 100;
		$cap   = $caps[ $metric ] ?? 100;

		return (int) max( 0, min( $cap, intdiv( $value, $width ) ) );
	}

	/** The raw value at the top of a bucket, used when reading percentiles back. */
	public static function vitals_bucket_ceiling( string $metric, int $bucket ): int {
		$widths = [
			'lcp' => 100,
			'inp' => 25,
			'cls' => 10,
		];

		return ( $bucket + 1 ) * ( $widths[ $metric ] ?? 100 );
	}

	/**
	 * Is this table actually there?
	 *
	 * The readers all probe before querying; the writers did not, and that
	 * asymmetry is dangerous now that every rollup shares one transaction. A
	 * table that has not been created yet, on a site whose schema migration
	 * has not run, makes its writer set an error, and the error rolls back the
	 * pageviews written beside it. A missing side table should cost its own
	 * rows and nothing else.
	 *
	 * Cached per request: one SHOW TABLES for the life of the process.
	 */
	public static function table_ready( string $table ): bool {
		global $wpdb;

		// Only a positive is remembered. Caching "absent" would mean a process
		// that probed before the migration ran kept skipping the table for the
		// rest of its life, which is exactly what happens when a migration and
		// a flush share a request. A table is almost never missing, so the
		// re-probe costs one query per flush in the rare case and none in the
		// normal one.
		static $present = [];

		if ( isset( $present[ $table ] ) ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- schema probe, uncacheable
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;

		if ( $exists ) {
			$present[ $table ] = true;
		}

		return $exists;
	}

	// -----------------------------------------------------------------------
	//  Normalization helpers
	// -----------------------------------------------------------------------

	/**
	 * Trim a raw request path down to something suitable for the `paths`
	 * table:
	 *   - strip the fragment (`#…`)
	 *   - strip query params except a short allowlist (p, cat, page_id, …)
	 *   - strip the WP subdirectory prefix if any
	 *   - fold `/amp/` suffix to the canonical URL
	 *
	 * The query-var allowlist is filterable via `vireo_allowed_query_vars` for
	 * sites that use custom rewrite params they care to preserve.
	 */
	public static function canonicalize_path( string $raw ): string {
		$path = $raw;

		$fragment_pos = strpos( $path, '#' );
		if ( $fragment_pos !== false ) {
			$path = substr( $path, 0, $fragment_pos );
		}

		$qpos = strpos( $path, '?' );
		if ( $qpos !== false ) {
			$query_string = substr( $path, $qpos + 1 );
			$path         = substr( $path, 0, $qpos + 1 );

			$parsed = [];
			parse_str( $query_string, $parsed );

			$allowed_keys = (array) apply_filters(
				'vireo_allowed_query_vars',
				[ 'page_id', 'p', 'tag', 'cat', 'product', 'attachment_id' ]
			);
			$kept         = array_intersect_key( $parsed, array_flip( $allowed_keys ) );

			$path  = rtrim( $path . http_build_query( $kept ), '?' );
		}

		$home_prefix = wp_parse_url( home_url( '' ), PHP_URL_PATH );
		if ( $home_prefix && $home_prefix !== '/' && str_starts_with( $path, $home_prefix ) ) {
			$path = substr( $path, strlen( $home_prefix ) );
		}

		if ( str_ends_with( $path, '/amp/' ) ) {
			$path = substr( $path, 0, -4 );
		}

		return $path;
	}

	/**
	 * Turn a referrer URL into a bare host (lowercase, sans www). Returns ''
	 * for empty input or anything that won't parse.
	 */
	private static function canonicalize_referrer( string $raw ): string {
		// The site's own hosts and internal addresses come back as '': a click
		// from one of our pages to another is not a referral, and until now
		// only the tracker on a headless front end dropped its own host. On a
		// WordPress site every internal click was stored under the site's own
		// host, which then topped its own referrers list.
		if ( function_exists( 'vireo_referrer_host' ) ) {
			return vireo_referrer_host( $raw, function_exists( 'vireo_own_hosts' ) ? vireo_own_hosts() : [] );
		}

		// Without va-filters.php loaded (the zero-dependency runners), the
		// plain host, as before.
		if ( '' === $raw ) {
			return '';
		}
		$parts = wp_parse_url( $raw );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		$host = strtolower( (string) $parts['host'] );
		return str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}
}
