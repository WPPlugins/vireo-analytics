<?php
/**
 * WP admin dashboard widget — full-width Vireo Analytics snapshot.
 * Today's totals, 30-day bar chart (visitors + pageviews), period deltas,
 * best day, top pages and top referrers.
 */

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class Dashboard_Widget {

	private const WIDGET_ID = 'vireo_analytics_overview';
	private const CACHE_KEY = 'vireo_dashboard_widget_data_v3';
	private const CACHE_TTL = 300;

	private static ?self $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'wp_dashboard_setup', [ $this, 'register' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
	}

	/**
	 * Enqueue the widget stylesheet on the WP admin dashboard page only.
	 * Capability-gated to the same check that register() uses for visibility —
	 * non-eligible users never see the widget so they don't need the CSS.
	 */
	public function enqueue_assets( string $hook ): void {
		if ( 'index.php' !== $hook ) {
			return;
		}
		if ( ! current_user_can( Installer::CAPABILITY ) ) {
			return;
		}
		$ver = (int) @filemtime( VIREO_DIR . 'assets/css/dashboard-widget.css' ) ?: VIREO_VERSION;
		wp_enqueue_style(
			'va-dashboard-widget',
			VIREO_URL . 'assets/css/dashboard-widget.css',
			[],
			$ver
		);
	}

	public function register(): void {
		if ( ! current_user_can( Installer::CAPABILITY ) ) {
			return;
		}
		wp_add_dashboard_widget(
			self::WIDGET_ID,
			__( 'Vireo Analytics', 'vireo-analytics' ),
			[ $this, 'render' ]
		);

		// Move our widget to the wide "normal" column and hoist it to the top
		// so it takes advantage of the full width when the user is on the main
		// column layout. Falls back gracefully if user has customised order.
		global $wp_meta_boxes;
		if ( isset( $wp_meta_boxes['dashboard']['side']['core'][ self::WIDGET_ID ] ) ) {
			$box = $wp_meta_boxes['dashboard']['side']['core'][ self::WIDGET_ID ];
			unset( $wp_meta_boxes['dashboard']['side']['core'][ self::WIDGET_ID ] );
			$wp_meta_boxes['dashboard']['normal']['core'][ self::WIDGET_ID ] = $box;
		}
	}

	public function render(): void {
		$d = $this->get_data();

		$today_pv = (int) $d['today']['pageviews'];
		$today_v  = (int) $d['today']['visitors'];

		echo '<div class="va-dw">';

		// ---------- Row 1 — hero (signals that change every day) ----------
		$va_pro_active = (bool) apply_filters( 'vireo_pro_is_active', false );
		$has_live      = $va_pro_active && class_exists( '\\VireoAnalytics\\Pro\\Live_Tracker' );
		$live          = $has_live ? (int) \VireoAnalytics\Pro\Live_Tracker::get_live_visitors( 300 ) : null;

		echo '<div class="va-dw-hero' . ( $has_live ? ' va-dw-hero-3' : ' va-dw-hero-2' ) . '">';

		echo '<div class="va-dw-stat">';
		echo '<span class="va-dw-stat-label">' . esc_html__( 'Pageviews today', 'vireo-analytics' ) . '</span>';
		echo '<div class="va-dw-stat-row"><span class="va-dw-stat-value">' . esc_html( number_format_i18n( $today_pv ) ) . '</span>';
		$this->render_delta( $today_pv, (int) $d['yesterday']['pageviews'] );
		echo '</div>';
		echo '</div>';

		echo '<div class="va-dw-stat">';
		echo '<span class="va-dw-stat-label">' . esc_html__( 'Visitors today', 'vireo-analytics' ) . '</span>';
		echo '<div class="va-dw-stat-row"><span class="va-dw-stat-value">' . esc_html( number_format_i18n( $today_v ) ) . '</span>';
		$this->render_delta( $today_v, (int) $d['yesterday']['visitors'] );
		echo '</div>';
		echo '</div>';

		if ( $has_live ) {
			echo '<div class="va-dw-stat va-dw-stat-live">';
			echo '<span class="va-dw-stat-label"><span class="va-dw-live-dot" aria-hidden="true"></span>' . esc_html__( 'Right now', 'vireo-analytics' ) . '</span>';
			echo '<div class="va-dw-stat-row"><span class="va-dw-stat-value">' . esc_html( number_format_i18n( $live ) ) . '</span></div>';
			echo '</div>';
		}

		echo '</div>';

		// ---------- Row 2 — 14-day bar chart (Koko-style overlap) ----------
		echo '<div class="va-dw-chart-head">';
		echo '<div class="va-dw-chart-title">' . esc_html__( 'Last 14 days', 'vireo-analytics' ) . '</div>';
		echo '<div class="va-dw-chart-legend">';
		echo '<span class="va-dw-legend-dot va-dw-legend-pv"></span>' . esc_html__( 'Pageviews', 'vireo-analytics' );
		echo '<span class="va-dw-legend-dot va-dw-legend-vis"></span>' . esc_html__( 'Visitors', 'vireo-analytics' );
		echo '</div>';
		echo '</div>';
		echo $this->render_chart( $d['days_14'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		// ---------- Row 3 — period summaries (compact) ----------
		echo '<div class="va-dw-periods">';
		$this->render_period( __( '7 days', 'vireo-analytics' ), $d['week'], $d['week_prior'] );
		$this->render_period( __( '30 days', 'vireo-analytics' ), $d['month'], $d['month_prior'] );
		$this->render_period( __( '90 days', 'vireo-analytics' ), $d['quarter'], $d['quarter_prior'] );
		echo '</div>';

		// ---------- Row 4 — top pages + top referrers ----------
		echo '<div class="va-dw-tops">';
		echo '<div class="va-dw-top">';
		echo '<div class="va-dw-top-title">' . esc_html__( 'Top pages · last 7 days', 'vireo-analytics' ) . '</div>';
		$this->render_top_list( $d['top_pages'], 'path' );
		echo '</div>';
		echo '<div class="va-dw-top">';
		echo '<div class="va-dw-top-title">' . esc_html__( 'Top referrers · last 7 days', 'vireo-analytics' ) . '</div>';
		$this->render_top_list( $d['top_referrers'], 'url' );
		echo '</div>';
		echo '</div>';

		echo '<p class="va-dw-link"><a href="' . esc_url( admin_url( 'admin.php?page=vireo-analytics' ) ) . '">' . esc_html__( 'View full dashboard →', 'vireo-analytics' ) . '</a></p>';

		echo '</div>';
	}

	private function render_delta( int $current, int $prior ): void {
		if ( $prior <= 0 ) {
			echo '<span class="va-dw-delta va-dw-flat">—</span>';
			return;
		}
		echo self::delta_html( $current, $prior ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in delta_html()
	}

	/**
	 * The change as shown, to one decimal. Colour and sign follow the rounded
	 * figure, so a change that rounds to nothing reads "0.0%" and flat rather
	 * than a red "-0.0%".
	 */
	private static function delta_html( int $current, int $prior ): string {
		$delta = round( ( ( $current - $prior ) / $prior ) * 100, 1 );
		$cls   = $delta > 0 ? 'va-dw-up' : ( $delta < 0 ? 'va-dw-down' : 'va-dw-flat' );
		$sign  = $delta > 0 ? '+' : '';
		return '<span class="va-dw-delta ' . esc_attr( $cls ) . '">' . esc_html( $sign . number_format_i18n( abs( $delta ) < 0.05 ? 0 : $delta, 1 ) . '%' ) . '</span>';
	}

	private function render_period( string $label, array $current, array $prior ): void {
		echo '<div class="va-dw-period">';
		echo '<span class="va-dw-period-label">' . esc_html( $label ) . '</span>';
		echo '<span class="va-dw-period-value">' . esc_html( number_format_i18n( $current['pageviews'] ) ) . '</span>';
		if ( $prior['pageviews'] > 0 ) {
			echo self::delta_html( (int) $current['pageviews'], (int) $prior['pageviews'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in delta_html()
		}
		echo '</div>';
	}

	/**
	 * @param array<int,object> $rows
	 */
	private function render_top_list( array $rows, string $col ): void {
		if ( empty( $rows ) ) {
			echo '<p class="va-dw-no-data">' . esc_html__( 'No data yet.', 'vireo-analytics' ) . '</p>';
			return;
		}
		echo '<ol class="va-dw-list">';
		foreach ( $rows as $row ) {
			$label = (string) ( $row->$col ?? '' );
			$count = (int) ( $row->pageviews ?? 0 );
			if ( $col === 'url' ) {
				$label_short = preg_replace( '#^https?://(www\.)?#', '', $label );
			} elseif ( $col === 'path' && $label === '/' ) {
				$label_short = __( 'Home', 'vireo-analytics' );
			} else {
				$label_short = $label;
			}
			$label_short = mb_strimwidth( (string) $label_short, 0, 50, '…' );
			echo '<li>';
			echo '<span class="va-dw-li-label" title="' . esc_attr( $label ) . '">' . esc_html( $label_short ) . '</span>';
			echo '<span class="va-dw-li-count">' . esc_html( number_format_i18n( $count ) ) . '</span>';
			echo '</li>';
		}
		echo '</ol>';
	}

	/**
	 * @param array<int,array{date:string,pageviews:int,visitors:int}> $days
	 */
	private function render_chart( array $days ): string {
		$w    = 900;
		$h    = 180;
		$padL = 36;
		$padR = 10;
		$padT = 10;
		$padB = 28;
		$innerW = $w - $padL - $padR;
		$innerH = $h - $padT - $padB;

		$count = count( $days );
		if ( $count === 0 ) {
			return '<p class="va-dw-no-data">' . esc_html__( 'No traffic data yet.', 'vireo-analytics' ) . '</p>';
		}

		$max = 1;
		foreach ( $days as $d ) {
			$max = max( $max, (int) $d['pageviews'] );
		}

		// Scale to a round number rather than to the tallest bar. Reading the
		// axis straight off the data put the busiest day's exact total at the
		// top and half of it in the middle, so a peak of 1,396 printed "1.4k"
		// against a midpoint of "698". The top label was abbreviated and the
		// one below it was not, which reads as a glitch rather than a scale.
		$axis_max = $this->nice_axis_max( $max );
		$half     = intdiv( $axis_max, 2 );

		// One bar slot per day. Koko's pattern: two rects at the same x / width,
		// with the visitors rect rendered on top of (shorter than) the pageviews
		// rect. 14 days @ widget width ≈ 20-50px per bar — very scannable.
		$slot = $innerW / $count;
		$barW = max( 4, $slot * 0.72 );
		$gap  = ( $slot - $barW ) / 2;

		$gridlines = '';
		$labels    = '';
		foreach ( [ 0, $half, $axis_max ] as $tick ) {
			$y = $padT + $innerH - ( $tick / $axis_max ) * $innerH;
			$gridlines .= sprintf(
				'<line x1="%d" x2="%d" y1="%s" y2="%s" class="va-dw-grid"/>',
				$padL, $w - $padR, round( $y, 1 ), round( $y, 1 )
			);
			$labels .= sprintf(
				'<text x="%s" y="%s" class="va-dw-axis-label" text-anchor="end">%s</text>',
				$padL - 6, round( $y, 1 ) + 4, esc_html( $this->abbrev( (int) round( $tick ) ) )
			);
		}

		$bars = '';
		$hits = '';
		foreach ( $days as $i => $d ) {
			$pv   = (int) $d['pageviews'];
			$vis  = (int) $d['visitors'];
			$hPv  = $pv > 0 ? ( $pv / $axis_max ) * $innerH : 0;
			$hVis = $vis > 0 ? ( $vis / $axis_max ) * $innerH : 0;
			$x    = $padL + ( $i * $slot ) + $gap;
			$yPv  = $padT + $innerH - $hPv;
			$yVis = $padT + $innerH - $hVis;

			$data_attrs = sprintf(
				'data-date="%s" data-label="%s" data-pv="%d" data-vis="%d"',
				esc_attr( $d['date'] ),
				esc_attr( $this->fmt_full_date( $d['date'] ) ),
				$pv,
				$vis
			);

			// Pageviews rect first (taller, lighter — shows as tint above the visitors rect).
			$bars .= sprintf(
				'<rect class="va-dw-bar va-dw-bar-pv" x="%s" y="%s" width="%s" height="%s" rx="2" %s/>',
				round( $x, 1 ), round( $yPv, 1 ), round( $barW, 1 ), round( $hPv, 1 ), $data_attrs
			);
			// Visitors rect on top (shorter, darker — overlaps pv from the bottom).
			$bars .= sprintf(
				'<rect class="va-dw-bar va-dw-bar-vis" x="%s" y="%s" width="%s" height="%s" rx="2" %s/>',
				round( $x, 1 ), round( $yVis, 1 ), round( $barW, 1 ), round( $hVis, 1 ), $data_attrs
			);

			// Invisible hit target spanning the whole day slot — catches hover
			// regardless of bar height, including zero-traffic days.
			$hits .= sprintf(
				'<rect class="va-dw-hit" x="%s" y="%s" width="%s" height="%s" fill="transparent" %s/>',
				round( $padL + ( $i * $slot ), 1 ), $padT,
				round( $slot, 1 ), $innerH,
				$data_attrs
			);
		}

		// X-axis: first + last date only (14 per-day labels would be unreadable).
		$first_date = $days[0]['date'];
		$last_date  = $days[ $count - 1 ]['date'];
		$xaxis = sprintf(
			'<text x="%s" y="%s" class="va-dw-axis-label" text-anchor="start">%s</text>'
			. '<text x="%s" y="%s" class="va-dw-axis-label" text-anchor="end">%s</text>',
			$padL, $h - 8, esc_html( $this->fmt_short_date( $first_date ) ),
			$w - $padR, $h - 8, esc_html( $this->fmt_short_date( $last_date ) )
		);

		$crosshair = sprintf(
			'<line class="va-dw-crosshair" x1="0" x2="0" y1="%d" y2="%d" style="opacity:0"/>',
			$padT, $padT + $innerH
		);

		return sprintf(
			'<div class="va-dw-chart-wrap" data-va-dw-chart>'
			. '<svg class="va-dw-chart" viewBox="0 0 %d %d" preserveAspectRatio="none">%s%s%s%s%s%s</svg>'
			. '<div class="va-dw-tooltip" role="tooltip" aria-hidden="true"></div>'
			. '</div>',
			$w, $h, $gridlines, $labels, $bars, $crosshair, $hits, $xaxis
		);
	}

	private function fmt_full_date( string $ymd ): string {
		return vireo_format_day( $ymd, 'l, M j' );
	}

	private function fmt_short_date( string $ymd ): string {
		return vireo_format_day( $ymd, 'M j' );
	}

	/**
	 * Round the top of the axis up so both labels read as round numbers.
	 *
	 * Works on the midpoint rather than the maximum, because the midpoint is
	 * the label most likely to come out ugly, and doubling a tidy midpoint
	 * always yields a tidy top. The ladder includes 3, 6 and 7 so a peak like
	 * 1,396 lands on 1,400 and not on the 1,500 a plain 1/2/5 ladder forces,
	 * which would leave the tallest bar visibly short of the top gridline.
	 */
	private function nice_axis_max( int $max ): int {
		if ( $max < 2 ) {
			return 2;
		}

		$half = $max / 2;
		$mag  = pow( 10, floor( log10( $half ) ) );
		$norm = $half / $mag;
		$step = 10 * $mag;

		foreach ( [ 1, 1.2, 1.4, 1.5, 1.6, 1.8, 2, 2.5, 3, 3.5, 4, 5, 6, 7, 8, 9, 10 ] as $candidate ) {
			if ( $norm <= $candidate + 0.000001 ) {
				$step = $candidate * $mag;
				break;
			}
		}

		return max( 2, (int) ceil( $step ) * 2 );
	}

	private function abbrev( int $n ): string {
		if ( $n >= 1_000_000 ) return rtrim( rtrim( number_format( $n / 1_000_000, 1 ), '0' ), '.' ) . 'M';
		if ( $n >= 10_000 )    return (string) round( $n / 1000 ) . 'k';
		if ( $n >= 1000 )      return rtrim( rtrim( number_format( $n / 1000, 1 ), '0' ), '.' ) . 'k';
		return (string) $n;
	}

	private function get_data(): array {
		$cached = get_transient( self::CACHE_KEY );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		// All queries below use $wpdb->prepare() with %i for table identifiers
		// (table names are code-controlled wp_la_* constants). Aggregate widget
		// data is cached via the surrounding transient — no per-query caching.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		global $wpdb;
		$t = $wpdb->prefix . 'va_site_stats';

		$today    = vireo_bucket_date();
		$yday     = gmdate( 'Y-m-d', strtotime( '-1 day', strtotime( $today ) ) );
		$w_start  = gmdate( 'Y-m-d', strtotime( '-6 days',  strtotime( $today ) ) );
		$wp_start = gmdate( 'Y-m-d', strtotime( '-13 days', strtotime( $today ) ) );
		$wp_end   = gmdate( 'Y-m-d', strtotime( '-7 days',  strtotime( $today ) ) );
		$m_start  = gmdate( 'Y-m-d', strtotime( '-29 days', strtotime( $today ) ) );
		$mp_start = gmdate( 'Y-m-d', strtotime( '-59 days', strtotime( $today ) ) );
		$mp_end   = gmdate( 'Y-m-d', strtotime( '-30 days', strtotime( $today ) ) );
		$q_start  = gmdate( 'Y-m-d', strtotime( '-89 days', strtotime( $today ) ) );
		$qp_start = gmdate( 'Y-m-d', strtotime( '-179 days', strtotime( $today ) ) );
		$qp_end   = gmdate( 'Y-m-d', strtotime( '-90 days', strtotime( $today ) ) );

		$period = function ( string $start, string $end ) use ( $wpdb, $t ) {
			$r = $wpdb->get_row( $wpdb->prepare(
				'SELECT COALESCE(SUM(pageviews),0) pv, COALESCE(SUM(visitors),0) v FROM %i WHERE date BETWEEN %s AND %s',
				$t, $start, $end
			) );
			return [ 'pageviews' => (int) ( $r->pv ?? 0 ), 'visitors' => (int) ( $r->v ?? 0 ) ];
		};

		// 14-day daily series for the overlap bar chart.
		$spark_start = gmdate( 'Y-m-d', strtotime( '-13 days', strtotime( $today ) ) );
		$rows14      = $wpdb->get_results( $wpdb->prepare(
			'SELECT date, pageviews, visitors FROM %i WHERE date BETWEEN %s AND %s',
			$t, $spark_start, $today
		), OBJECT_K );
		$days_14 = [];
		$ts      = strtotime( $spark_start );
		for ( $i = 0; $i < 14; $i++ ) {
			$d          = gmdate( 'Y-m-d', $ts );
			$row        = $rows14[ $d ] ?? null;
			$days_14[]  = [
				'date'      => $d,
				'pageviews' => $row ? (int) $row->pageviews : 0,
				'visitors'  => $row ? (int) $row->visitors : 0,
			];
			$ts += DAY_IN_SECONDS;
		}

		// Best day ever.
		$best_row = $wpdb->get_row( $wpdb->prepare(
			'SELECT date, pageviews, visitors FROM %i ORDER BY pageviews DESC LIMIT 1',
			$t
		) );
		$best = $best_row
			? [
				'pageviews' => (int) $best_row->pageviews,
				'visitors'  => (int) $best_row->visitors,
				'date'      => vireo_format_day( (string) $best_row->date, 'M j, Y' ),
			]
			: [ 'pageviews' => 0, 'visitors' => 0, 'date' => '—' ];

		// Lifetime totals.
		$life = $wpdb->get_row( $wpdb->prepare(
			'SELECT COALESCE(SUM(pageviews),0) pv, COALESCE(SUM(visitors),0) v FROM %i',
			$t
		) );

		// Top pages + referrers last 7 days.
		$post_t    = $wpdb->prefix . 'va_post_stats';
		$paths_t   = $wpdb->prefix . 'va_paths';
		$top_pages = $wpdb->get_results( $wpdb->prepare(
			'SELECT p.path AS path, SUM(ps.pageviews) AS pageviews FROM %i ps JOIN %i p ON ps.path_id = p.id WHERE ps.date BETWEEN %s AND %s GROUP BY ps.path_id ORDER BY pageviews DESC LIMIT 5',
			$post_t, $paths_t, $w_start, $today
		) );
		$ref_s         = $wpdb->prefix . 'va_referrer_stats';
		$ref_u         = $wpdb->prefix . 'va_referrer_urls';
		$top_referrers = $wpdb->get_results( $wpdb->prepare(
			'SELECT r.url AS url, SUM(rs.pageviews) AS pageviews FROM %i rs JOIN %i r ON rs.url_id = r.id WHERE rs.date BETWEEN %s AND %s GROUP BY rs.url_id ORDER BY pageviews DESC LIMIT 5',
			$ref_s, $ref_u, $w_start, $today
		) );

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$data = [
			'today'         => $period( $today, $today ),
			'yesterday'     => $period( $yday, $yday ),
			'week'          => $period( $w_start, $today ),
			'week_prior'    => $period( $wp_start, $wp_end ),
			'month'         => $period( $m_start, $today ),
			'month_prior'   => $period( $mp_start, $mp_end ),
			'quarter'       => $period( $q_start, $today ),
			'quarter_prior' => $period( $qp_start, $qp_end ),
			'best'          => $best,
			'lifetime'      => [ 'pageviews' => (int) ( $life->pv ?? 0 ), 'visitors' => (int) ( $life->v ?? 0 ) ],
			'days_14'       => $days_14,
			'top_pages'     => $top_pages ?: [],
			'top_referrers' => $top_referrers ?: [],
		];

		set_transient( self::CACHE_KEY, $data, self::CACHE_TTL );
		return $data;
	}

}
