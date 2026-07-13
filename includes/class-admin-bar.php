<?php
/**
 * Admin-bar sparkline — last 14 days of pageviews + today's count.
 *
 * adapted to Vireo Analytics.
 */

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class Admin_Bar {

	private const CACHE_KEY = 'vireo_admin_bar_stats';
	private const CACHE_TTL = HOUR_IN_SECONDS;

	private static ?self $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		if ( ! is_admin_bar_showing() && ! is_admin() ) {
			return;
		}
		add_action( 'admin_bar_menu', [ $this, 'add_menu' ], 100 );
		// Admin bar shows on both front-end (when toolbar is enabled) and
		// admin — enqueue on both, gated on the same capability check
		// add_menu() uses so users who can't see the sparkline don't get
		// the CSS either.
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
	}

	public function enqueue_assets(): void {
		if ( ! is_admin_bar_showing() ) {
			return;
		}
		if ( ! current_user_can( Installer::CAPABILITY ) && ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$ver = (int) @filemtime( VIREO_DIR . 'assets/css/admin-bar.css' ) ?: VIREO_VERSION;
		wp_enqueue_style(
			'va-admin-bar',
			VIREO_URL . 'assets/css/admin-bar.css',
			[],
			$ver
		);
	}

	/**
	 * Render the sparkline node into the admin bar.
	 *
	 * @param \WP_Admin_Bar $wp_admin_bar
	 */
	public function add_menu( $wp_admin_bar ): void {
		if ( ! current_user_can( Installer::CAPABILITY ) && ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$stats = $this->get_stats();
		if ( empty( $stats ) ) {
			return;
		}

		$svg       = $this->render_sparkline( $stats );
		$today_val = (int) end( $stats );
		$label     = number_format_i18n( $today_val );

		$wp_admin_bar->add_node(
			[
				'id'    => 'va-stats',
				'title' => '<span class="va-ab-wrap">' . $svg . '<span class="va-ab-count">' . esc_html( $label ) . '</span></span>',
				'href'  => admin_url( 'admin.php?page=vireo-analytics' ),
				'meta'  => [ 'title' => __( 'Pageviews today (Vireo Analytics)', 'vireo-analytics' ) ],
			]
		);
	}

	/**
	 * Fetch the last 14 days of pageviews. Cached for an hour — admin-bar
	 * loads on every admin page view and this is the most common query.
	 *
	 * @return int[] 14 values, oldest first, today last.
	 */
	private function get_stats(): array {
		$cached = get_transient( self::CACHE_KEY );
		if ( is_array( $cached ) && count( $cached ) === 14 ) {
			return $cached;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'va_site_stats';
		$today = vireo_bucket_date();
		$start = gmdate( 'Y-m-d', strtotime( '-13 days', strtotime( $today ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregator output, transient-cached at caller
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT date, pageviews FROM %i WHERE date BETWEEN %s AND %s ORDER BY date ASC',
				$table,
				$start,
				$today
			),
			OBJECT_K
		);

		$stats = [];
		for ( $i = 13; $i >= 0; $i-- ) {
			$d       = gmdate( 'Y-m-d', strtotime( "-{$i} days", strtotime( $today ) ) );
			$stats[] = isset( $rows[ $d ] ) ? (int) $rows[ $d ]->pageviews : 0;
		}

		set_transient( self::CACHE_KEY, $stats, self::CACHE_TTL );
		return $stats;
	}

	/**
	 * @param int[] $data
	 */
	private function render_sparkline( array $data ): string {
		$w     = 120;
		$h     = 24;
		$count = count( $data );
		$max   = max( 1, max( $data ) );
		$step  = $w / max( 1, $count - 1 );

		$points = [];
		$coords = [];
		foreach ( $data as $i => $val ) {
			$x        = round( $i * $step, 1 );
			$y        = round( $h - ( $val / $max * ( $h - 2 ) ) - 1, 1 );
			$points[] = "{$x},{$y}";
			$coords[] = [ $x, $y ];
		}
		$polyline = implode( ' ', $points );

		// Closed area path for the gradient fill underneath the line.
		$area = '';
		if ( ! empty( $coords ) ) {
			$area = 'M ' . $coords[0][0] . ' ' . $h;
			foreach ( $coords as $c ) {
				$area .= ' L ' . $c[0] . ' ' . $c[1];
			}
			$area .= ' L ' . $coords[ count( $coords ) - 1 ][0] . ' ' . $h . ' Z';
		}

		return sprintf(
			'<svg class="va-ab-spark" width="%d" height="%d" viewBox="0 0 %d %d" xmlns="http://www.w3.org/2000/svg">'
			. '<defs><linearGradient id="va-ab-gradient" x1="0" y1="0" x2="0" y2="1">'
			. '<stop offset="0%%" stop-color="#72aee6" stop-opacity="0.45"/>'
			. '<stop offset="100%%" stop-color="#72aee6" stop-opacity="0"/>'
			. '</linearGradient></defs>'
			. '<path d="%s" fill="url(#va-ab-gradient)"/>'
			. '<polyline points="%s" fill="none" stroke="#72aee6" stroke-width="1.5" stroke-linejoin="round" stroke-linecap="round" />'
			. '</svg>',
			$w,
			$h,
			$w,
			$h,
			esc_attr( $area ),
			esc_attr( $polyline )
		);
	}

}
