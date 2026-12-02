<?php
/**
 * Connected sites.
 *
 * A connected site is another site, usually not WordPress at all (a static
 * Astro or Hugo site, a landing page), whose visits this install counts and
 * reports on their own. It is not the headless front end in class-headless.php:
 * that one mirrors this site's posts and its pageviews are this site's own.
 * A connected site has its own numbers, its own pages keyed by path, and no
 * post matching.
 *
 * Each connected site gets its own copy of the stats tables, named
 * `{$wpdb->prefix}va_s{ID}_{table}`. The main site keeps the names it has
 * always had, so an existing install changes nothing. Every table name in the
 * plugin is resolved through table() below against the site in context, which
 * is set by the aggregator while it drains that site's buffer and by the
 * dashboard while it renders that site's reports. Code that never switches
 * context reads and writes the main site, as it always did.
 *
 * Loaded on the SHORTINIT endpoint as well as under full WordPress, so the
 * request-side methods only use get_option(), apply_filters() and plain string
 * work. The write methods (add, delete) run from the settings screen only.
 */

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class Sites {

	/** Option holding `['next' => int, 'sites' => [id => site]]`. Autoloaded; the beacon reads it. */
	public const OPTION = 'vireo_connected_sites';

	/** Per-user meta: the site id the dashboard last showed them. */
	public const USER_META = 'vireo_selected_site';

	/** How many connected sites an install may have. Free allows one; Pro raises it here. */
	public const LIMIT_FILTER = 'vireo_connected_sites_limit';

	/** The beacon parameter that carries a connected site's key. */
	public const BEACON_PARAM = 'site';

	/** Option name prefix for the last beacon a connected site sent: `{prefix}{id}` holds `['ts' => int, 'build' => int]`. */
	public const HIT_OPTION = 'vireo_site_hit_';

	/**
	 * The tracker.js build this plugin ships. Bump it whenever the tracker
	 * changes in a way a connected site should pick up; assets/js/src/tracker.js
	 * carries the same number and test-tracker-build.php keeps them equal.
	 */
	public const TRACKER_BUILD = 1;

	/** The main site, whose tables carry no site segment. */
	public const MAIN = 0;

	/**
	 * What kind of site a connected site is.
	 *
	 * A plain site pastes the script tag. A Shopify store cannot: its pages
	 * run no outside scripts, so it gets a custom pixel instead, pasted into
	 * the Shopify admin, which sends the same pageview beacons and, on a
	 * completed checkout, an order beacon that only an add-on records.
	 */
	public const KIND_SITE    = 'site';
	public const KIND_SHOPIFY = 'shopify';
	public const KINDS        = [ self::KIND_SITE, self::KIND_SHOPIFY ];

	/**
	 * Fired for a pageview accepted for a connected site, after it is buffered.
	 *
	 * Only reachable on the admin-ajax route, where add-ons are loaded; the
	 * fast endpoint has nothing listening. The Shopify pixel posts there for
	 * that reason.
	 */
	public const PAGEVIEW_ACTION = 'vireo_connected_pageview';

	/**
	 * Fired for an order beacon from a connected site. This plugin stores
	 * nothing from it: orders and revenue are an add-on's to record.
	 */
	public const ORDER_ACTION = 'vireo_connected_order';

	/**
	 * Tables each connected site gets its own copy of.
	 *
	 * Everything else (the IP-to-country cache, Search Console rows, anything
	 * Pro creates) is shared and always resolves to the main site's table,
	 * whatever the context. Installer::create_tables() creates exactly these
	 * for a connected site and delete() drops exactly these, so the list is
	 * the one place that says what a connected site owns.
	 */
	public const PER_SITE = [
		'site_stats',
		'bot_stats',
		'annotations',
		'vitals_stats',
		'visitor_seen',
		'visitor_load',
		'paths',
		'post_stats',
		'referrer_urls',
		'referrer_stats',
		'geo_stats',
		'device_stats',
		'404_stats',
		'event_stats',
		'click_stats',
		'hour_stats',
		'source_geo_stats',
		'source_device_stats',
		'source_hour_stats',
		'post_referrer_stats',
		'page_time',
		'bounce_stats',
		'engagement_dims',
	];

	/** Longest name a site can have. */
	public const MAX_NAME = 80;

	/** The site in context. */
	private static int $current = self::MAIN;

	/** @var array<int,int> Contexts to restore, innermost last. */
	private static array $stack = [];

	/** @var array<int,array<string,mixed>>|null Sites by id, read once per request. */
	private static ?array $cache = null;

	// ---------------------------------------------------------------------
	//  Table names
	// ---------------------------------------------------------------------

	/**
	 * The full table name for a stats table, for the site in context or the
	 * site given.
	 *
	 * @param string   $name    Short name, without the `va_` prefix: `site_stats`.
	 * @param int|null $site_id A site id, or null for the one in context.
	 */
	public static function table( string $name, ?int $site_id = null ): string {
		global $wpdb;

		$site_id = null === $site_id ? self::$current : $site_id;

		if ( self::MAIN === $site_id || ! in_array( $name, self::PER_SITE, true ) ) {
			return $wpdb->prefix . 'va_' . $name;
		}

		// The id is the only variable part and it is an int, so the name can
		// never carry anything a caller did not put in PER_SITE.
		return $wpdb->prefix . 'va_s' . max( 1, (int) $site_id ) . '_' . $name;
	}

	// ---------------------------------------------------------------------
	//  Context
	// ---------------------------------------------------------------------

	public static function current(): int {
		return self::$current;
	}

	/** Whether the site in context is a connected site rather than this one. */
	public static function is_connected(): bool {
		return self::MAIN !== self::$current;
	}

	/**
	 * Make a site the one every table name resolves to, until restore().
	 *
	 * Nested like switch_to_blog(): each switch_to() pairs with one restore().
	 * The id is not validated here, so the aggregator can drain a site that
	 * was deleted a moment ago without failing; table() still names tables
	 * that may no longer exist, and the writers probe before they write.
	 */
	public static function switch_to( int $site_id ): void {
		self::$stack[] = self::$current;
		self::$current = max( self::MAIN, $site_id );
	}

	public static function restore(): void {
		if ( [] === self::$stack ) {
			self::$current = self::MAIN;
			return;
		}
		self::$current = (int) array_pop( self::$stack );
	}

	// ---------------------------------------------------------------------
	//  The list
	// ---------------------------------------------------------------------

	/**
	 * Every connected site, keyed by id, in the order they were added.
	 *
	 * @return array<int,array{id:int,name:string,origin:string,key:string,kind:string,created:int}>
	 */
	public static function all(): array {
		if ( null !== self::$cache ) {
			return self::$cache;
		}

		$stored = get_option( self::OPTION, [] );
		$sites  = is_array( $stored ) && isset( $stored['sites'] ) && is_array( $stored['sites'] ) ? $stored['sites'] : [];

		$out = [];
		foreach ( $sites as $site ) {
			if ( ! is_array( $site ) ) {
				continue;
			}
			$id     = (int) ( $site['id'] ?? 0 );
			$origin = (string) ( $site['origin'] ?? '' );
			$key    = (string) ( $site['key'] ?? '' );
			// A row that cannot identify itself cannot accept a beacon or own a
			// table, so it is left out rather than half-shown.
			if ( $id <= 0 || '' === $origin || 1 !== preg_match( '/^[a-f0-9]{32}$/', $key ) ) {
				continue;
			}
			// Sites added before kinds existed carry none and are plain sites.
			$kind = (string) ( $site['kind'] ?? self::KIND_SITE );
			$out[ $id ] = [
				'id'      => $id,
				'name'    => (string) ( $site['name'] ?? '' ),
				'origin'  => $origin,
				'key'     => $key,
				'kind'    => in_array( $kind, self::KINDS, true ) ? $kind : self::KIND_SITE,
				'created' => (int) ( $site['created'] ?? 0 ),
			];
		}

		self::$cache = $out;
		return $out;
	}

	/** @return array{id:int,name:string,origin:string,key:string,kind:string,created:int}|null */
	public static function get( int $site_id ): ?array {
		return self::all()[ $site_id ] ?? null;
	}

	/** Whether any connected site is of a kind. An add-on asks this before it listens for that kind's beacons. */
	public static function has_kind( string $kind ): bool {
		foreach ( self::all() as $site ) {
			if ( $site['kind'] === $kind ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The site a beacon's key names, or null.
	 *
	 * The key alone is not enough to accept a beacon: the caller also checks
	 * the request Origin against the site's origin. Both have to agree.
	 *
	 * @return array{id:int,name:string,origin:string,key:string,created:int}|null
	 */
	public static function find_by_key( string $key ): ?array {
		$key = strtolower( trim( $key ) );
		if ( 1 !== preg_match( '/^[a-f0-9]{32}$/', $key ) ) {
			return null;
		}
		foreach ( self::all() as $site ) {
			if ( hash_equals( $site['key'], $key ) ) {
				return $site;
			}
		}
		return null;
	}

	/**
	 * Whether a beacon carrying a site's key may be counted for that site.
	 *
	 * The request Origin has to be the site's registered address, exactly:
	 * same scheme, host and port, the way the headless front end is checked.
	 * No Origin at all, an opaque one, this WordPress site's own host or any
	 * other address is refused, so a key copied into another page records
	 * nothing.
	 *
	 * @param array<string,mixed>  $server $_SERVER or an equivalent map.
	 * @param array{origin:string} $site   From find_by_key().
	 */
	public static function request_matches( array $server, array $site ): bool {
		$verdict = Headless::classify_request( $server, [ (string) $site['origin'] ], [] );
		if ( 'headless' === $verdict['kind'] ) {
			return true;
		}
		// Shopify runs a custom pixel in an iframe sandboxed without
		// allow-same-origin, so its requests arrive with the literal Origin
		// "null" (observed on live stores; Shopify documents only that the
		// sandbox cannot see the top frame). That is the only other Origin a
		// Shopify store may send: a real origin that is not the store's is
		// still refused, as is a request with no Origin at all, so the key
		// pasted into an ordinary page elsewhere records nothing.
		return self::KIND_SHOPIFY === (string) ( $site['kind'] ?? '' )
			&& 'null' === trim( (string) ( $server['HTTP_ORIGIN'] ?? '' ) );
	}

	/**
	 * Hold a Shopify store's pageview path to the shapes a storefront has.
	 *
	 * The pixel's key is in code the whole internet can read, and the origin
	 * check cannot tell the sandbox from a forger (both send "null"), so a
	 * forged beacon could otherwise invent pages without limit. Shopify's own
	 * URL layout is fixed: everything a shopper can open sits under a known
	 * first segment, optionally behind a market's language prefix. A path
	 * that matches is kept whole; anything else is counted under one bucket,
	 * so the visit is not lost and the pages table cannot be flooded.
	 */
	public static function storefront_path( string $path ): string {
		$path = (string) preg_replace( '/[\s]+/', '', $path );
		if ( '' === $path || '/' !== $path[0] || strlen( $path ) > 200 ) {
			return self::OTHER_PATH;
		}
		// A market prefix such as /en-fr/ or /de/ sits in front of the rest.
		$rest = (string) preg_replace( '#^/[a-z]{2}(-[a-z]{2})?(?=/|$)#i', '', $path );
		if ( '' === $rest || '/' === $rest ) {
			return $path;
		}
		$first = strtolower( (string) explode( '/', ltrim( $rest, '/' ), 2 )[0] );
		return in_array( $first, self::STOREFRONT_SEGMENTS, true ) ? $path : self::OTHER_PATH;
	}

	/** Where a Shopify pageview lands when its path is none a storefront has. */
	public const OTHER_PATH = '/other/';

	/** First path segments a Shopify storefront serves. Checkouts are collapsed to /checkouts/ by the pixel. */
	public const STOREFRONT_SEGMENTS = [
		'collections',
		'products',
		'pages',
		'blogs',
		'cart',
		'checkouts',
		'checkout',
		'search',
		'account',
		'policies',
		'apps',
		'a',
		'community',
		'tools',
		'discount',
		'orders',
		'password',
		'gift_cards',
		'challenge',
		'wallets',
		'services',
		'collections.atom',
		'sitemap.xml',
		'robots.txt',
	];

	/**
	 * The origins of every connected site of a kind. The tracker on this
	 * site gets the Shopify ones, to mark links to the store with the page
	 * they were clicked on.
	 *
	 * @return array<int,string>
	 */
	public static function origins_of_kind( string $kind ): array {
		$out = [];
		foreach ( self::all() as $site ) {
			if ( $site['kind'] === $kind ) {
				$out[] = $site['origin'];
			}
		}
		return $out;
	}

	/** Forget the per-request copy of the list after a write. */
	public static function flush_cache(): void {
		self::$cache = null;
	}

	/**
	 * The most connected sites this install may have.
	 *
	 * Free allows one. Pro raises it through the filter; there is no license
	 * check here, this plugin only reads the number.
	 */
	public static function limit(): int {
		/**
		 * How many connected sites may be added.
		 *
		 * @param int $limit Default 1.
		 */
		$limit = (int) apply_filters( self::LIMIT_FILTER, 1 );
		return max( 0, min( 100, $limit ) );
	}

	public static function can_add(): bool {
		return count( self::all() ) < self::limit();
	}

	// ---------------------------------------------------------------------
	//  Adding and removing
	// ---------------------------------------------------------------------

	/**
	 * Add a site and create its tables.
	 *
	 * @param string $kind One of KINDS; anything else is refused.
	 * @return int|\WP_Error The new site's id.
	 */
	public static function add( string $name, string $origin, string $kind = self::KIND_SITE ) {
		$name = trim( sanitize_text_field( $name ) );
		if ( '' === $name ) {
			return new \WP_Error( 'vireo_site_name', __( 'Give the site a name.', 'vireo-analytics' ) );
		}
		$name = mb_substr( $name, 0, self::MAX_NAME );

		if ( ! in_array( $kind, self::KINDS, true ) ) {
			return new \WP_Error( 'vireo_site_kind', __( 'Choose whether this is a website or a Shopify store.', 'vireo-analytics' ) );
		}

		$origin = Headless::normalize_origin( $origin );
		if ( '' === $origin ) {
			return new \WP_Error( 'vireo_site_origin', __( 'Enter the full address of the site, starting with http:// or https://, for example https://www.example.com.', 'vireo-analytics' ) );
		}

		if ( ! self::can_add() ) {
			return new \WP_Error( 'vireo_site_limit', __( 'This install has reached its number of connected sites.', 'vireo-analytics' ) );
		}

		// One address, one set of numbers. The same origin as another connected
		// site, as the headless front end, or as this WordPress site itself
		// would have two places claiming the same visits.
		foreach ( self::all() as $site ) {
			if ( $site['origin'] === $origin ) {
				return new \WP_Error( 'vireo_site_duplicate', __( 'That address is already connected.', 'vireo-analytics' ) );
			}
		}
		if ( in_array( $origin, Headless::allowed_origins(), true ) ) {
			return new \WP_Error( 'vireo_site_headless', __( 'That address is set as the headless front end. A site is either the front end for this WordPress site or a connected site with its own numbers, not both.', 'vireo-analytics' ) );
		}
		$origin_host = (string) substr( $origin, strpos( $origin, '://' ) + 3 );
		if ( in_array( (string) preg_replace( '/:(80|443)$/', '', $origin_host ), Headless::own_hosts( [] ), true ) ) {
			return new \WP_Error( 'vireo_site_self', __( 'That is this site\'s own address. Its pages are already counted.', 'vireo-analytics' ) );
		}

		$stored = get_option( self::OPTION, [] );
		$stored = is_array( $stored ) ? $stored : [];
		$sites  = isset( $stored['sites'] ) && is_array( $stored['sites'] ) ? $stored['sites'] : [];

		// Ids are never reused: a deleted site's number stays retired so a
		// buffer or a selection that still names it cannot land on a new site.
		$id = max( 1, (int) ( $stored['next'] ?? 1 ) );
		foreach ( $sites as $site ) {
			$id = max( $id, (int) ( $site['id'] ?? 0 ) + 1 );
		}

		$sites[ $id ] = [
			'id'      => $id,
			'name'    => $name,
			'origin'  => $origin,
			'key'     => bin2hex( random_bytes( 16 ) ),
			'kind'    => $kind,
			'created' => time(),
		];

		update_option(
			self::OPTION,
			[
				'next'  => $id + 1,
				'sites' => $sites,
			],
			true
		);
		self::flush_cache();

		Installer::create_tables( $id );

		return $id;
	}

	/**
	 * Remove a site, drop its tables and delete its buffer.
	 *
	 * Only this site's tables: the names come from table() with the id given,
	 * and that only ever names `va_s{ID}_` tables from PER_SITE.
	 */
	public static function delete( int $site_id ): bool {
		global $wpdb;

		if ( $site_id <= 0 || null === self::get( $site_id ) ) {
			return false;
		}

		$stored = get_option( self::OPTION, [] );
		$stored = is_array( $stored ) ? $stored : [];
		$sites  = isset( $stored['sites'] ) && is_array( $stored['sites'] ) ? $stored['sites'] : [];
		unset( $sites[ $site_id ] );
		update_option(
			self::OPTION,
			[
				'next'  => max( (int) ( $stored['next'] ?? 1 ), $site_id + 1 ),
				'sites' => $sites,
			],
			true
		);
		self::flush_cache();

		delete_option( self::HIT_OPTION . $site_id );

		foreach ( self::PER_SITE as $name ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- explicit teardown of this site's tables
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table( $name, $site_id ) ) );
		}

		self::remove_data_dir( $site_id );

		// Anyone who had this site selected goes back to the main site.
		delete_metadata( 'user', 0, self::USER_META, (string) $site_id, true );

		return true;
	}

	// ---------------------------------------------------------------------
	//  Last beacon
	// ---------------------------------------------------------------------

	/**
	 * Note that a connected site's tracker just reported, and which build it is.
	 *
	 * One small autoloaded option per site, rewritten at most once an hour, so
	 * the common beacon costs a cached read and nothing else. Per site rather
	 * than inside the sites list so two sites writing at once cannot overwrite
	 * each other and the list is never rewritten from the request path. Holds
	 * no visitor data. update_option() is available on the SHORTINIT endpoint,
	 * which loads wp-includes/option.php and a working $wpdb.
	 *
	 * @param string $build The `tb` beacon parameter; empty from a tracker that predates it.
	 */
	public static function record_hit( int $site_id, string $build = '' ): void {
		if ( $site_id <= 0 ) {
			return;
		}
		$now  = time();
		$last = self::last_hit( $site_id );
		if ( null !== $last && $now - $last['ts'] < HOUR_IN_SECONDS ) {
			return;
		}
		update_option(
			self::HIT_OPTION . $site_id,
			[
				'ts'    => $now,
				'build' => 1 === preg_match( '/^\d{1,6}$/', $build ) ? (int) $build : 0,
			],
			true
		);
	}

	/** @return array{ts:int,build:int}|null Null when the site has never reported. */
	public static function last_hit( int $site_id ): ?array {
		$hit = get_option( self::HIT_OPTION . $site_id, null );
		if ( ! is_array( $hit ) || (int) ( $hit['ts'] ?? 0 ) <= 0 ) {
			return null;
		}
		return [
			'ts'    => (int) $hit['ts'],
			'build' => (int) ( $hit['build'] ?? 0 ),
		];
	}

	/** Whether the site's tracker reported a build older than this plugin's. False if it never reported. */
	public static function tracker_is_stale( int $site_id ): bool {
		$hit = self::last_hit( $site_id );
		return null !== $hit && $hit['build'] < self::TRACKER_BUILD;
	}

	// ---------------------------------------------------------------------
	//  Dashboard selection
	// ---------------------------------------------------------------------

	/**
	 * The site a user's dashboard shows: what they last picked, if it still
	 * exists, otherwise the main site.
	 */
	public static function selected_for( int $user_id ): int {
		if ( $user_id <= 0 ) {
			return self::MAIN;
		}
		$site_id = (int) get_user_meta( $user_id, self::USER_META, true );
		return null === self::get( $site_id ) ? self::MAIN : $site_id;
	}

	/** Remember which site a user's dashboard shows. Returns false for an unknown site. */
	public static function select_for( int $user_id, int $site_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( self::MAIN === $site_id ) {
			delete_user_meta( $user_id, self::USER_META );
			return true;
		}
		if ( null === self::get( $site_id ) ) {
			return false;
		}
		update_user_meta( $user_id, self::USER_META, $site_id );
		return true;
	}

	// ---------------------------------------------------------------------
	//  Buffer files
	// ---------------------------------------------------------------------

	/**
	 * Where a site's buffer files live: the main data directory for the main
	 * site, a `site-{ID}` directory inside it for a connected site.
	 *
	 * A separate directory per site is what keeps one site's visits out of
	 * another's tables: the aggregator drains each directory in that site's
	 * context, and a record never moves between directories.
	 */
	public static function data_dir( ?int $site_id = null ): string {
		$site_id = null === $site_id ? self::$current : $site_id;
		$base    = function_exists( 'vireo_data_dir' ) ? vireo_data_dir() : '';
		if ( '' === $base || self::MAIN === $site_id ) {
			return $base;
		}
		return $base . '/site-' . max( 1, (int) $site_id );
	}

	/**
	 * Remove `site-{ID}` directories whose site no longer exists.
	 *
	 * delete() removes the directory itself, but a beacon in flight can
	 * recreate it a moment later, and those lines hold raw IPs and UAs that
	 * nothing drains. Ids are never reused, so a directory for an id that is
	 * not in the list is an orphan for good. Only directories older than a
	 * few minutes go, so a site added by another request just now, before
	 * this request's copy of the list, keeps its first buffer. Run from the
	 * aggregator, once per tick.
	 *
	 * @return array<int,int> The ids whose directories were removed.
	 */
	public static function remove_orphan_dirs(): array {
		$base = self::data_dir( self::MAIN );
		if ( '' === $base || ! is_dir( $base ) ) {
			return [];
		}

		// Read the list afresh: the per-request cache may predate an add.
		self::flush_cache();
		$known   = self::all();
		$settled = time() - ( 10 * MINUTE_IN_SECONDS );
		$removed = [];

		foreach ( (array) scandir( $base ) as $entry ) {
			if ( 1 !== preg_match( '/^site-(\d+)$/', (string) $entry, $m ) ) {
				continue;
			}
			$site_id = (int) $m[1];
			if ( isset( $known[ $site_id ] ) ) {
				continue;
			}
			// phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- a vanished directory is nothing to clean
			if ( (int) @filemtime( $base . '/' . $entry ) > $settled ) {
				continue;
			}
			self::remove_data_dir( $site_id );
			if ( ! is_dir( $base . '/' . $entry ) ) {
				$removed[] = $site_id;
			}
		}

		return $removed;
	}

	private static function remove_data_dir( int $site_id ): void {
		$dir = self::data_dir( $site_id );
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$path = $dir . '/' . $name;
			if ( is_file( $path ) ) {
				wp_delete_file( $path );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir,Generic.PHP.NoSilencedErrors.Discouraged -- best effort; a leftover empty dir is harmless
		@rmdir( $dir );
	}

	// ---------------------------------------------------------------------
	//  The snippet
	// ---------------------------------------------------------------------

	/**
	 * The tags to paste into the connected site: the tracker, and the Core Web
	 * Vitals collector on its own line so it can be left out.
	 *
	 * Same shape as the headless tag, plus `data-site` carrying the key. The
	 * key is not a secret on its own: the endpoint also requires the request
	 * Origin to be the site's registered address, so a copied key sent from
	 * anywhere else is refused.
	 *
	 * @param array{key:string} $site
	 */
	public static function snippet( array $site, string $endpoint_url, string $tracker_url, string $vitals_url = '' ): string {
		$key  = esc_attr( (string) ( $site['key'] ?? '' ) );
		$tags = sprintf(
			'<script defer src="%s" data-endpoint="%s" data-site="%s"></script>', // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- text for the owner to paste into another site, not output on this one.
			esc_url_raw( $tracker_url ),
			esc_url_raw( $endpoint_url ),
			$key
		);
		if ( '' !== $vitals_url ) {
			$tags .= "\n" . sprintf(
				'<script defer src="%s" data-endpoint="%s" data-site="%s"></script>', // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- same, pasted elsewhere.
				esc_url_raw( $vitals_url ),
				esc_url_raw( $endpoint_url ),
				$key
			);
		}
		return $tags;
	}

	/**
	 * The custom pixel to paste into a Shopify store's admin, under Settings,
	 * Customer events.
	 *
	 * Shopify runs custom pixels in a sandbox of its own, so the tracker script
	 * cannot be loaded there; this is a small stand-alone equivalent built on
	 * Shopify's `analytics.subscribe()`. Every `page_viewed` becomes the same
	 * pageview beacon the tracker sends, with the key as `site` and, when the
	 * shopper followed a marked link from this site, the page it was on, and a
	 * `checkout_completed` becomes an order beacon carrying the order id, the
	 * total, the currency and the line items. Nothing about the customer is
	 * read: no email, name or address, and the pixel sets no cookie and keeps
	 * nothing in the browser.
	 *
	 * The endpoint has to be the admin-ajax route, not the fast endpoint: the
	 * order beacon is only recorded by an add-on listening on ORDER_ACTION, and
	 * nothing is loaded to listen on the fast endpoint. The template passes it.
	 *
	 * @param array{key:string,origin:string} $site
	 */
	public static function pixel( array $site, string $endpoint_url ): string {
		$quote    = [ "'", '\\', "\n", "\r" ];
		$endpoint = str_replace( $quote, '', esc_url_raw( $endpoint_url ) );
		$key      = (string) preg_replace( '/[^a-f0-9]/', '', (string) ( $site['key'] ?? '' ) );
		$origin   = str_replace( $quote, '', esc_url_raw( (string) ( $site['origin'] ?? '' ) ) );

		// A JS template, not PHP: the only substitutions are the three values
		// above, each reduced to characters that cannot close a JS string.
		$js = <<<'JS'
// Vireo Analytics custom pixel for __ORIGIN__.
// Sends pageviews and completed checkouts to the WordPress site running
// Vireo Analytics. No cookies, no browser storage, no customer details.
const VIREO_ENDPOINT = '__ENDPOINT__';
const VIREO_SITE = '__KEY__';

const vireoSend = function ( fields ) {
	const body = new URLSearchParams( fields );
	body.set( 'action', 'vireo_collect' );
	body.set( 'site', VIREO_SITE );
	// A form-encoded POST needs no preflight. keepalive lets it finish
	// while the page changes.
	fetch( VIREO_ENDPOINT, { method: 'POST', body: body, keepalive: true, credentials: 'omit' } ).catch( function () {} );
};

const vireoDigits = function ( value ) {
	return String( value || '' ).replace( /\D/g, '' );
};

// Do Not Track and Global Privacy Control are honoured here as on the
// WordPress site; the server declines such a beacon regardless.
const vireoOptedOut = typeof navigator !== 'undefined' && ( navigator.doNotTrack === '1' || navigator.globalPrivacyControl === true );

analytics.subscribe( 'page_viewed', function ( event ) {
	if ( vireoOptedOut ) {
		return;
	}
	const doc = ( event.context && event.context.document ) || {};
	let url;
	try {
		url = new URL( doc.location.href );
	} catch ( e ) {
		return;
	}
	// Every checkout has an address of its own, with a token in it. One page
	// stands for all of them, as "/checkouts/", so the pages report stays
	// readable and no token is kept.
	const path = /^\/checkouts\//.test( url.pathname ) ? '/checkouts/' : ( url.pathname || '/' );
	let referrer = doc.referrer || '';
	try {
		if ( referrer && new URL( referrer ).host === url.host ) {
			referrer = '';
		}
	} catch ( e ) {
		referrer = '';
	}
	const fields = { kind: 'pageview', path: path, referrer: referrer };
	[ 'utm_source', 'utm_medium', 'utm_campaign' ].forEach( function ( name ) {
		const value = url.searchParams.get( name );
		if ( value ) {
			fields[ name ] = value;
		}
	} );
	// A link from the WordPress site carries the page it was on as
	// vireo_ref, because browsers send only the site, not the page, as the
	// referrer across domains. It is a page path, nothing about the reader.
	const ref = url.searchParams.get( 'vireo_ref' ) || '';
	if ( referrer && ref.charAt( 0 ) === '/' ) {
		fields.ref = ref.slice( 0, 200 );
	}
	vireoSend( fields );
} );

analytics.subscribe( 'checkout_completed', function ( event ) {
	if ( vireoOptedOut ) {
		return;
	}
	const checkout = ( event.data && event.data.checkout ) || null;
	const orderId = checkout && checkout.order ? vireoDigits( checkout.order.id ) : '';
	if ( ! orderId ) {
		return;
	}
	const items = ( checkout.lineItems || [] ).slice( 0, 40 ).map( function ( line ) {
		const variant = line.variant || {};
		return {
			id: vireoDigits( variant.id ),
			q: line.quantity || 1,
			t: String( line.title || '' ).slice( 0, 60 ),
			p: variant.price ? variant.price.amount : 0
		};
	} );
	const total = checkout.totalPrice || {};
	vireoSend( {
		kind: 'order',
		order_id: orderId,
		total: total.amount || 0,
		currency: total.currencyCode || checkout.currencyCode || '',
		items: JSON.stringify( items )
	} );
} );
JS;

		return str_replace( [ '__ENDPOINT__', '__KEY__', '__ORIGIN__' ], [ $endpoint, $key, $origin ], $js );
	}

	/**
	 * The Astro integration to add to astro.config.mjs. With a site key the
	 * pages are counted as that connected site; without one they are the
	 * headless front end of this WordPress site.
	 */
	public static function astro_snippet( string $wordpress_url, string $key = '' ): string {
		$options = "wordpress: '" . esc_url_raw( $wordpress_url ) . "'";
		if ( '' !== $key ) {
			$options .= ", site: '" . preg_replace( '/[^a-f0-9]/', '', strtolower( $key ) ) . "'";
		}
		return "import vireo from '@jgnpm/vireo-astro';\n\n// in defineConfig({ integrations: [ ... ] })\nvireo({ " . $options . ' })';
	}
}
