<?php
/**
 * Row 2 — Main daily chart. The heavy lifting (bars, axes, tooltip) happens in
 * dashboard.js via VaChart; this template just emits a host node with the
 * data serialised as JSON.
 *
 * Locals: $chart (array of {date,pageviews,visitors}), $chart_prev (same shape
 * or []), $compare (bool).
 */

defined( 'ABSPATH' ) || exit;


// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime, not true globals.
use VireoAnalytics\Dashboard;

$has_data = false;
foreach ( $chart as $row ) {
	if ( (int) ( $row['pageviews'] ?? 0 ) > 0 ) {
		$has_data = true;
		break;
	}
}

// Metric toggle. Persisted via URL (with the view nonce) so links retain the
// chosen view; honored only on a trusted request.
$metric_allowed = [ 'pv', 'vis', 'both' ];
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state behind the capability check
$metric         = ( Dashboard::request_is_trusted() && isset( $_GET['chart_metric'] ) ) ? sanitize_key( (string) $_GET['chart_metric'] ) : 'both';
if ( ! in_array( $metric, $metric_allowed, true ) ) {
	$metric = 'both';
}

// Under a filter that adds up many pages the visitor counts are a per-page
// sum, so the chart draws pageviews only, as the hero does, and the series
// carry no visitor figure to show.
$va_no_visitors = ! empty( $hero['no_visitors'] );
$va_series      = $chart;
$va_series_prev = $chart_prev;
if ( $va_no_visitors ) {
	$metric    = 'pv';
	$va_strip  = static function ( array $rows ): array {
		foreach ( $rows as $i => $row ) {
			unset( $rows[ $i ]['visitors'] );
		}
		return $rows;
	};
	$va_series      = $va_strip( (array) $chart );
	$va_series_prev = $va_strip( (array) $chart_prev );
}

$metric_labels = [
	'pv'   => __( 'Pageviews', 'vireo-analytics' ),
	'vis'  => __( 'Visitors', 'vireo-analytics' ),
	'both' => __( 'Both', 'vireo-analytics' ),
];

$build_metric_url = static function ( string $m ): string {
	$args = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- building a URL, not mutating state.
	$args = is_array( $args ) ? array_map( 'sanitize_text_field', wp_unslash( $args ) ) : [];
	$args['page']         = 'vireo-analytics';
	$args['chart_metric'] = $m;
	return add_query_arg( $args, admin_url( 'admin.php' ) );
};

$chart_mode  = isset( $va_chart_mode ) ? (string) $va_chart_mode : 'day';
$chart_modes = isset( $va_chart_modes ) && is_array( $va_chart_modes ) ? $va_chart_modes : [ 'day' ];

$mode_labels = [
	'day'   => __( 'Day', 'vireo-analytics' ),
	'hour'  => __( 'Hour', 'vireo-analytics' ),
	'week'  => __( 'Week', 'vireo-analytics' ),
	'month' => __( 'Month', 'vireo-analytics' ),
	'year'  => __( 'Year', 'vireo-analytics' ),
];
$mode_titles = [
	'day'   => __( 'Daily traffic', 'vireo-analytics' ),
	'hour'  => __( 'Hourly traffic', 'vireo-analytics' ),
	'week'  => __( 'Weekly traffic', 'vireo-analytics' ),
	'month' => __( 'Monthly traffic', 'vireo-analytics' ),
	'year'  => __( 'Yearly traffic', 'vireo-analytics' ),
];

// A filter combination no rollup can answer leaves the chart blank, with the
// reason, rather than drawing the whole site under a filter chip.
$chart_unavailable = isset( $va_unavailable['totals'] ) ? (string) $va_unavailable['totals'] : '';
$prior_legend      = 'year' === (string) ( $hero['compare_mode'] ?? 'prior' )
	? __( 'Same period last year', 'vireo-analytics' )
	: __( 'Prior period', 'vireo-analytics' );

$build_mode_url = static function ( string $mode ): string {
	$args = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- building a URL only.
	$args = is_array( $args ) ? array_map( 'sanitize_text_field', wp_unslash( $args ) ) : [];
	$args['page'] = 'vireo-analytics';
	$args['chart_mode'] = $mode;
	return add_query_arg( $args, admin_url( 'admin.php' ) );
};
?>
<div class="va-card va-chart-card">
	<div class="va-card-head">
		<?php echo Dashboard::card_title( $mode_titles[ $chart_mode ] ?? $mode_titles['day'], $va_period ?? [ 'label' => '', 'title' => '', 'short' => '' ], $compare && ! empty( $chart_prev ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside ?>
		<div class="va-chart-head-right">
			<?php
			// The granularity switch only appears when there's a choice. A greyed-out
			// Hour that explained itself in a hover title was invisible on phones and
			// to keyboards; a range too short for a mode simply doesn't offer it.
			?>
			<?php if ( count( $chart_modes ) > 1 ) : ?>
			<div class="va-chart-mode" role="group" aria-label="<?php esc_attr_e( 'Chart granularity', 'vireo-analytics' ); ?>">
				<?php foreach ( $chart_modes as $mode_key ) : ?>
				<a class="va-chart-mode-btn<?php echo $mode_key === $chart_mode ? ' is-active' : ''; ?>"
				   href="<?php echo esc_url( $build_mode_url( $mode_key ) ); ?>"
				   aria-pressed="<?php echo $mode_key === $chart_mode ? 'true' : 'false'; ?>"><?php echo esc_html( $mode_labels[ $mode_key ] ); ?></a>
				<?php endforeach; ?>
			</div>
			<?php endif; ?>
			<?php if ( ! $va_no_visitors ) : ?>
			<div class="va-chart-metric" role="group" aria-label="<?php esc_attr_e( 'Chart metric', 'vireo-analytics' ); ?>">
				<?php foreach ( $metric_labels as $k => $label ) :
					$is_active = ( $k === $metric );
				?>
					<a class="va-chart-metric-btn<?php echo $is_active ? ' is-active' : ''; ?>"
					   href="<?php echo esc_url( $build_metric_url( $k ) ); ?>"
					   data-va-metric="<?php echo esc_attr( $k ); ?>"
					   aria-pressed="<?php echo $is_active ? 'true' : 'false'; ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</div>
			<?php endif; ?>
			<div class="va-chart-legend">
				<span class="va-legend-dot va-legend-pv"></span><?php esc_html_e( 'Pageviews', 'vireo-analytics' ); ?>
				<?php if ( ! $va_no_visitors ) : ?>
				<span class="va-legend-dot va-legend-vis"></span><?php esc_html_e( 'Visitors', 'vireo-analytics' ); ?>
				<?php endif; ?>
				<?php foreach ( ( $va_extra ?? [] ) as $va_extra_item ) : ?>
					<button type="button" class="va-legend-toggle" data-va-extra-toggle="<?php echo esc_attr( $va_extra_item['key'] ); ?>"
						aria-pressed="<?php echo $va_extra_item['enabled'] ? 'true' : 'false'; ?>"
						style="--va-extra-color:<?php echo esc_attr( $va_extra_item['color'] ); ?>">
						<span class="va-mark va-mark-<?php echo esc_attr( $va_extra_item['shape'] ); ?>" aria-hidden="true"></span><?php echo esc_html( $va_extra_item['label'] ); ?>
					</button>
				<?php endforeach; ?>
				<?php if ( $compare && ! empty( $chart_prev ) ) : ?>
					<span class="va-legend-dot va-legend-prior"></span><?php
					// The line is whole prior days even when the range ends today,
					// which the headline above compares only up to this hour.
					echo \VireoAnalytics\Dashboard::compare_weight( (string) $start, (string) $end ) < 1.0 && 'day' === $chart_mode
						/* translators: %s: the compared period, such as "Prior period" */
						? esc_html( sprintf( __( '%s, whole days', 'vireo-analytics' ), $prior_legend ) )
						: esc_html( $prior_legend );
					?>
				<?php endif; ?>
			</div>
		</div>
	</div>

	<?php if ( '' !== $chart_unavailable ) : ?>
	<div class="va-chart-host">
		<?php $va_unavailable_card( $chart_unavailable ); ?>
	</div>
	<?php else : ?>
	<div class="va-chart-host" data-va-chart
		data-va-annotations="<?php echo esc_attr( (string) wp_json_encode( isset( $va_annotation_map ) ? $va_annotation_map : [] ) ); ?>"
		data-va-annotations-auto="<?php echo esc_attr( (string) wp_json_encode( isset( $va_annotation_auto ) ? (object) $va_annotation_auto : new \stdClass() ) ); ?>"
		data-va-series="<?php echo esc_attr( wp_json_encode( $va_series ) ); ?>"
		data-va-metric="<?php echo esc_attr( $metric ); ?>"
		<?php if ( $va_no_visitors ) : ?>
			data-va-no-visitors="1"
		<?php endif; ?>
		data-va-mode="<?php echo esc_attr( $chart_mode ); ?>"
		data-va-partial="<?php echo esc_attr( 'day' === $chart_mode ? (string) ( $hero['today'] ?? '' ) : '' ); ?>"
		<?php if ( ! empty( $va_extra ) ) : ?>
			data-va-extra="<?php echo esc_attr( (string) wp_json_encode( \VireoAnalytics\Chart_Series::for_script( $va_extra ) ) ); ?>"
		<?php endif; ?>
		data-va-prior-label="<?php echo esc_attr( $prior_legend ); ?>"
		<?php if ( $compare && ! empty( $chart_prev ) ) : ?>
			data-va-series-prev="<?php echo esc_attr( wp_json_encode( $va_series_prev ) ); ?>"
		<?php endif; ?>>
		<?php if ( ! $has_data ) : ?>
			<div class="va-empty">
				<div class="va-empty-art">
					<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64" width="48" height="48" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
						<path d="M4 52h56" opacity="0.55"/>
						<path d="M12 42v10M22 36v16M32 28v24M42 32v20M52 22v30" opacity="0.6"/>
					</svg>
				</div>
				<div class="va-empty-title"><?php esc_html_e( 'No traffic yet', 'vireo-analytics' ); ?></div>
				<div class="va-empty-sub"><?php esc_html_e( 'Pageviews for the selected range will plot here as they are recorded.', 'vireo-analytics' ); ?></div>
			</div>
		<?php endif; ?>
	</div>
	<?php endif; ?>
</div>
