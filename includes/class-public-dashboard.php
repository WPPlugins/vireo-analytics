<?php
/**
 * Read-only public dashboard, off until the owner turns it on in Settings.
 *
 * Served from template_redirect on ?vireo_public=1, as a standalone document
 * with no theme and no wp_head, so nothing a theme prints ends up on it. It
 * answers GET and HEAD only and reads the same query layer as the admin
 * Overview, but shows numbers and nothing else: no notes, no drivers, no 404
 * paths, no events, and no links into wp-admin.
 *
 * Who gets in follows the REST routes: a user with the dashboard capability
 * always does, and the `vireo_rest_permission_callback` filter can narrow
 * that. Switching the setting on is what opens it to everyone else. Anyone
 * without the capability gets the date range clamped, so a visitor can't ask
 * for ten years of daily rows.
 *
 * Pro's password-protected share links are separate and live at ?vireo_share.
 */

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class Public_Dashboard {

	public const QUERY_VAR = 'vireo_public';

	public const SETTING = 'public_dashboard';

	private const MAX_LOOKBACK_DAYS = 730;
	private const MAX_SPAN_DAYS     = 366;

	public const PRESETS = [ 'today', 'yesterday', 'last_7', 'last_14', 'last_30', 'last_90', 'this_month', 'last_month', 'ytd' ];

	private const METRICS = [ 'pv', 'vis', 'both' ];

	/** A referrer sending fewer visits than this isn't listed on a public page. */
	public const MIN_REFERRER_VIEWS = 3;

	public static function boot(): void {
		add_action( 'template_redirect', [ self::class, 'maybe_render' ], 0 );
	}

	public static function enabled(): bool {
		return ! empty( vireo_get_settings()[ self::SETTING ] );
	}

	/** @param array<string,string> $args */
	public static function url( array $args = [] ): string {
		return add_query_arg( [ self::QUERY_VAR => '1' ] + $args, home_url( '/' ) );
	}

	/**
	 * Whether this request may see the page. The capability holder always
	 * may, subject to the same narrowing filter the REST routes use.
	 */
	public static function allowed( $request = null ): bool {
		if ( current_user_can( Installer::CAPABILITY ) ) {
			return (bool) apply_filters( 'vireo_rest_permission_callback', true, $request );
		}
		return self::enabled() && (bool) apply_filters( 'vireo_public_dashboard_allowed', true );
	}

	/**
	 * The query string every equivalent request collapses to: known keys
	 * only, values validated, sorted. A cache sees one URL per view. A viewer
	 * without the capability gets the presets only: custom ranges are an
	 * unbounded set of distinct pages.
	 *
	 * @param array<string,mixed> $get
	 */
	public static function canonical_query( array $get, bool $allow_custom = true ): string {
		$scalar = static fn( string $key ): string => isset( $get[ $key ] ) && is_scalar( $get[ $key ] ) ? (string) $get[ $key ] : '';

		$out    = [ self::QUERY_VAR => '1' ];
		$period = sanitize_key( $scalar( 'period' ) );
		if ( 'custom' === $period ) {
			$start = $scalar( 'start_date' );
			$end   = $scalar( 'end_date' );
			if ( $allow_custom && self::valid_date( $start ) && self::valid_date( $end ) ) {
				$out['period']     = 'custom';
				$out['start_date'] = $start;
				$out['end_date']   = $end;
			}
		} elseif ( in_array( $period, self::PRESETS, true ) ) {
			$out['period'] = $period;
		}
		$metric = sanitize_key( $scalar( 'chart_metric' ) );
		if ( in_array( $metric, self::METRICS, true ) && 'both' !== $metric ) {
			$out['chart_metric'] = $metric;
		}
		ksort( $out );
		return http_build_query( $out, '', '&' );
	}

	/**
	 * Whether a request path is the site's front page. The dashboard lives
	 * there and nowhere else, so /a1/?vireo_public=1 and /a2/?vireo_public=1
	 * can't each be a page of their own.
	 */
	public static function is_root_path( string $request_uri, string $home_path ): bool {
		$path = (string) strtok( $request_uri, '?#' );
		return trailingslashit( $path ) === trailingslashit( '' === $home_path ? '/' : $home_path );
	}

	/**
	 * The range to show. A viewer without the capability gets it clamped to
	 * two years back, to today and to a year's span.
	 *
	 * @return array{0:string,1:string,2:string} [start, end, preset-key]
	 */
	public static function resolve_range( string $period, string $start, string $end, \DateTimeImmutable $today, bool $clamp, string $floor = Dashboard::EARLIEST_DAY ): array {
		$today = $today->setTime( 0, 0, 0 );
		$fmt   = 'Y-m-d';

		if ( 'custom' === $period && self::valid_date( $start ) && self::valid_date( $end ) ) {
			// Every viewer: real days, never past today, never before there is data.
			[ $start, $end ] = Dashboard::clamp_range( $start, $end, $today->format( $fmt ), $floor );
			if ( $clamp ) {
				$start = max( $start, $today->modify( '-' . self::MAX_LOOKBACK_DAYS . ' days' )->format( $fmt ) );
				$end   = min( $end, $today->format( $fmt ) );
				if ( strcmp( $end, $start ) < 0 ) {
					return self::preset( 'last_30', $today );
				}
				if ( self::days_between( $start, $end ) > self::MAX_SPAN_DAYS ) {
					$start = ( new \DateTimeImmutable( $end, new \DateTimeZone( 'UTC' ) ) )
						->modify( '-' . ( self::MAX_SPAN_DAYS - 1 ) . ' days' )
						->format( $fmt );
				}
			}
			return [ $start, $end, 'custom' ];
		}

		return self::preset( in_array( $period, self::PRESETS, true ) ? $period : 'last_30', $today );
	}

	/** @return array{0:string,1:string,2:string} */
	private static function preset( string $key, \DateTimeImmutable $today ): array {
		$range = Dashboard::preset_range( $key );
		if ( null === $range ) {
			$range = Dashboard::preset_range( 'last_30' );
			$key   = 'last_30';
		}
		return [ $range['start'], $range['end'], $key ];
	}

	private static function valid_date( string $s ): bool {
		return Dashboard::valid_date( $s );
	}

	public static function days_between( string $start, string $end ): int {
		$s = strtotime( $start . ' 00:00:00 UTC' );
		$e = strtotime( $end . ' 00:00:00 UTC' );
		return $s && $e && $e >= $s ? (int) ( ( ( $e - $s ) / DAY_IN_SECONDS ) + 1 ) : 0;
	}

	/**
	 * A path safe to show anyone: a plain path, no query string or fragment,
	 * which is where preview links and tokens live.
	 */
	public static function path_is_plain( string $path ): bool {
		return '' !== $path && '/' === $path[0] && false === strpbrk( $path, '?#' );
	}

	/**
	 * Keep the rows $is_public accepts, in order, up to $limit.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,array<string,mixed>>
	 */
	public static function filter_pages( array $rows, callable $is_public, int $limit ): array {
		$out = [];
		foreach ( $rows as $row ) {
			if ( $is_public( (string) ( $row['path'] ?? '' ), (int) ( $row['post_id'] ?? 0 ) ) ) {
				$out[] = $row;
				if ( count( $out ) >= $limit ) {
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Whether a page row may be listed publicly: a published post with no
	 * password, the front page, or a category or tag archive that exists.
	 * Anything else, a draft or private post the aggregator kept only the
	 * path of included, is left out rather than named.
	 */
	public static function page_is_public( string $path, int $post_id ): bool {
		if ( ! self::path_is_plain( $path ) ) {
			return false;
		}
		if ( 0 === $post_id && '/' === $path ) {
			return true;
		}
		if ( 0 === $post_id ) {
			$post_id = (int) url_to_postid( home_url( $path ) );
			if ( 0 === $post_id ) {
				return self::archive_exists( $path );
			}
		}
		// A path attributed to a post is only that post's own address. An
		// endpoint on a page (an order-received or view-order URL under the
		// checkout page) is stored against the page and carries an order ID.
		$link = (string) wp_parse_url( (string) get_permalink( $post_id ), PHP_URL_PATH );
		return self::post_is_public( $post_id )
			&& self::path_matches_permalink( $path, $link, (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
	}

	/**
	 * Whether a stored path is the permalink's path. Stored paths have the
	 * site's own subdirectory taken off, so the permalink loses it too.
	 */
	public static function path_matches_permalink( string $stored, string $permalink_path, string $home_path ): bool {
		$home = untrailingslashit( $home_path );
		if ( '' !== $home && 0 === strpos( $permalink_path, $home . '/' ) ) {
			$permalink_path = substr( $permalink_path, strlen( $home ) );
		}
		if ( '' === $permalink_path ) {
			$permalink_path = '/';
		}
		return trailingslashit( rawurldecode( $stored ) ) === trailingslashit( rawurldecode( $permalink_path ) );
	}

	/**
	 * Referrer rows without the hosts the junk check flags and without hosts
	 * that sent almost nobody. A public page shouldn't advertise a spammer or
	 * name a one-off; see Referrer_Spam::is_public_referrer().
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @param array<int,string>              $suspects
	 * @return array<int,array<string,mixed>>
	 */
	public static function filter_referrers( array $rows, array $suspects, int $min_views, int $limit ): array {
		$out = [];
		foreach ( $rows as $row ) {
			$host = (string) ( $row['host'] ?? '' );
			if ( '' === $host || (int) ( $row['pageviews'] ?? 0 ) < $min_views || ! Referrer_Spam::is_public_referrer( $row, $suspects ) ) {
				continue;
			}
			$out[] = $row;
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	private static function post_is_public( int $post_id ): bool {
		$post = get_post( $post_id );
		return $post instanceof \WP_Post && 'publish' === $post->post_status && '' === $post->post_password && is_post_type_viewable( $post->post_type );
	}

	/** /category/news/ and the like, for a term that exists in a public taxonomy. */
	private static function archive_exists( string $path ): bool {
		$parts = array_values( array_filter( explode( '/', trim( $path, '/' ) ), 'strlen' ) );
		if ( 2 !== count( $parts ) ) {
			return false;
		}
		foreach ( get_taxonomies( [ 'public' => true ], 'objects' ) as $tax ) {
			$slug = is_array( $tax->rewrite ) ? (string) ( $tax->rewrite['slug'] ?? '' ) : '';
			if ( '' !== $slug && $slug === $parts[0] && get_term_by( 'slug', rawurldecode( $parts[1] ), $tax->name ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The Cache-Control for the page. Short everywhere, so a dashboard that is
	 * switched off is gone from browsers in a minute and from a CDN in five.
	 */
	public static function cache_control( bool $logged_in ): string {
		return $logged_in ? 'no-store, no-cache, must-revalidate, max-age=0, private' : 'public, max-age=60, s-maxage=300';
	}

	/** Seconds the whole anonymous render is kept. */
	public const PAGE_TTL = 300;

	/** The transient holding one canonical view's HTML. */
	public static function page_cache_key( string $canonical ): string {
		return 'vireo_public_' . md5( Sites::current() . '|' . determine_locale() . '|' . Dashboard::cache_generation() . '|' . $canonical );
	}

	public static function maybe_render(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public, read-only view; nothing here changes state
		if ( ! isset( $_GET[ self::QUERY_VAR ] ) ) {
			return;
		}
		if ( ! self::allowed() ) {
			// Carry on as a normal request: the page is the home page, which
			// says nothing about whether this view exists.
			return;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			status_header( 405 );
			header( 'Allow: GET, HEAD' );
			exit;
		}

		$can = current_user_can( Installer::CAPABILITY );
		$ua  = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		if ( ! $can && ( '' === $ua || Bot_Filter::is_bot_request( $ua ) ) ) {
			status_header( 403 );
			header( 'X-Robots-Tag: noindex, nofollow' );
			exit;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- as above
		$canonical = self::canonical_query( wp_unslash( $_GET ), $can );
		$query     = isset( $_SERVER['QUERY_STRING'] ) ? (string) wp_unslash( $_SERVER['QUERY_STRING'] ) : '';
		$uri       = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
		if ( $canonical !== $query || ! self::is_root_path( $uri, (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ) ) {
			wp_safe_redirect( home_url( '/?' . $canonical ), 301 );
			exit;
		}

		// The same few views are asked for again and again by people who can't
		// pick a range of their own, so each is built once and kept.
		$key = self::page_cache_key( $canonical );
		if ( ! $can ) {
			$cached = get_transient( $key );
			if ( is_string( $cached ) && '' !== $cached ) {
				self::send_headers( false );
				echo $cached; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the page as built and escaped below
				exit;
			}
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- as above
		$period = isset( $_GET['period'] ) && is_scalar( $_GET['period'] ) ? sanitize_key( (string) $_GET['period'] ) : '';
		$start  = isset( $_GET['start_date'] ) && is_scalar( $_GET['start_date'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['start_date'] ) ) : '';
		$end    = isset( $_GET['end_date'] ) && is_scalar( $_GET['end_date'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['end_date'] ) ) : '';
		$metric = isset( $_GET['chart_metric'] ) && is_scalar( $_GET['chart_metric'] ) ? sanitize_key( (string) $_GET['chart_metric'] ) : 'both';
		// phpcs:enable
		if ( ! in_array( $metric, self::METRICS, true ) ) {
			$metric = 'both';
		}

		$tz                       = wp_timezone();
		[ $start, $end, $preset ] = self::resolve_range( $period, $start, $end, new \DateTimeImmutable( 'now', $tz ), ! $can, Dashboard::floor_day() );

		$html = self::render( $start, $end, $preset, $metric, $can );
		if ( ! $can ) {
			set_transient( $key, $html, self::PAGE_TTL );
		}
		self::send_headers( is_user_logged_in() );
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the page as built and escaped by its templates
		exit;
	}

	private static function send_headers( bool $logged_in ): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) && $logged_in ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the cache plugins' own opt-out constant.
		}
		status_header( 200 );
		header( 'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ) );
		header( 'X-Robots-Tag: noindex, nofollow, noarchive' );
		header( 'Cache-Control: ' . self::cache_control( $logged_in ) );
	}

	/** The page as a string. */
	private static function render( string $start, string $end, string $preset, string $metric, bool $custom_ranges ): string {
		$dash    = Dashboard::instance();
		$compare = true;

		$hero       = $dash->get_hero_stats( $start, $end, $compare );
		$chart      = $dash->get_chart_data( $start, $end );
		$chart_prev = $dash->get_chart_data_prior( $start, $end );
		// Over-fetched: rows that name something unpublished are dropped.
		$pages      = self::filter_pages( $dash->get_top_pages( $start, $end, 40, $compare ), [ self::class, 'page_is_public' ], 10 );
		$ref_rows   = $dash->get_top_referrers( $start, $end, 40, $compare );
		$suspects   = Referrer_Spam::suspects( array_column( $ref_rows, 'host' ), $start, $end );
		$referrers  = self::filter_referrers( $ref_rows, $suspects, self::MIN_REFERRER_VIEWS, 10 );
		$countries  = $dash->get_countries( $start, $end, 10, $compare );
		$devices    = $dash->get_devices( $start, $end, $compare );

		$va_public_metric = $metric;
		$va_public_title  = get_bloginfo( 'name' );
		$va_public_custom = $custom_ranges;

		self::register_assets();

		ob_start();
		include VIREO_DIR . 'templates/public/page.php';
		return (string) ob_get_clean();
	}

	/**
	 * Registered, not enqueued: the template prints these handles itself,
	 * because there is no wp_head or wp_footer on this page to enqueue into.
	 */
	private static function register_assets(): void {
		wp_register_style( 'va-dashboard', CSS_Hash::dashboard_url(), [ CSS_Hash::controls_style() ], CSS_Hash::dashboard_version() );
		wp_register_style(
			'va-public-dashboard',
			VIREO_URL . 'assets/css/public-dashboard.css',
			[ 'va-dashboard' ],
			(string) ( @filemtime( VIREO_DIR . 'assets/css/public-dashboard.css' ) ?: VIREO_VERSION )
		);
		wp_register_script( 'va-dashboard-icons', VIREO_URL . 'assets/js/icons.js', [], (string) ( @filemtime( VIREO_DIR . 'assets/js/icons.js' ) ?: VIREO_VERSION ), true );
		wp_register_script( 'va-dashboard', VIREO_URL . 'assets/js/dashboard.js', [ 'va-dashboard-icons', 'wp-i18n' ], (string) ( @filemtime( VIREO_DIR . 'assets/js/dashboard.js' ) ?: VIREO_VERSION ), true );
		wp_set_script_translations( 'va-dashboard', 'vireo-analytics', VIREO_DIR . 'languages' );
		// dashboard.js reads this object for its admin-ajax writes. None of
		// them exist here; it only has to be defined.
		wp_localize_script(
			'va-dashboard',
			'vireoDash',
			[
				'ajaxUrl'           => '',
				'botExplainerNonce' => '',
				'sectionOrderNonce' => '',
			]
		);
	}
}
