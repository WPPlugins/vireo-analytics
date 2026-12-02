<?php
/**
 * Daily chart for the public view. The same host node the admin chart emits,
 * so dashboard.js draws it, without the granularity switch and the wp-admin
 * URLs the admin metric buttons carry; the script handles those in the page.
 *
 * Locals: $chart, $chart_prev, $compare, $va_public_metric.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime, not true globals.
$has_data = false;
foreach ( $chart as $row ) {
	if ( (int) ( $row['pageviews'] ?? 0 ) > 0 ) {
		$has_data = true;
		break;
	}
}

$metric_labels = [
	'pv'   => __( 'Pageviews', 'vireo-analytics' ),
	'vis'  => __( 'Visitors', 'vireo-analytics' ),
	'both' => __( 'Both', 'vireo-analytics' ),
];
?>
<div class="va-card va-chart-card">
	<div class="va-card-head">
		<h2 class="va-card-title"><?php esc_html_e( 'Daily traffic', 'vireo-analytics' ); ?></h2>
		<div class="va-chart-head-right">
			<div class="va-chart-metric" role="group" aria-label="<?php esc_attr_e( 'Chart metric', 'vireo-analytics' ); ?>">
				<?php foreach ( $metric_labels as $k => $label ) : ?>
					<a class="va-chart-metric-btn<?php echo $k === $va_public_metric ? ' is-active' : ''; ?>"
						href="#"
						data-va-metric="<?php echo esc_attr( $k ); ?>"
						aria-pressed="<?php echo $k === $va_public_metric ? 'true' : 'false'; ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</div>
			<div class="va-chart-legend">
				<span class="va-legend-dot va-legend-pv"></span><?php esc_html_e( 'Pageviews', 'vireo-analytics' ); ?>
				<span class="va-legend-dot va-legend-vis"></span><?php esc_html_e( 'Visitors', 'vireo-analytics' ); ?>
				<?php if ( $compare && ! empty( $chart_prev ) ) : ?>
					<span class="va-legend-dot va-legend-prior"></span><?php esc_html_e( 'Prior period', 'vireo-analytics' ); ?>
				<?php endif; ?>
			</div>
		</div>
	</div>

	<div class="va-chart-host" data-va-chart
		data-va-annotations="{}"
		data-va-series="<?php echo esc_attr( wp_json_encode( $chart ) ); ?>"
		data-va-metric="<?php echo esc_attr( $va_public_metric ); ?>"
		data-va-mode="day"
		<?php if ( $compare && ! empty( $chart_prev ) ) : ?>
			data-va-series-prev="<?php echo esc_attr( wp_json_encode( $chart_prev ) ); ?>"
		<?php endif; ?>>
		<?php if ( ! $has_data ) : ?>
			<div class="va-empty">
				<div class="va-empty-title"><?php esc_html_e( 'No traffic yet', 'vireo-analytics' ); ?></div>
				<div class="va-empty-sub"><?php esc_html_e( 'Pageviews for the selected range will plot here as they are recorded.', 'vireo-analytics' ); ?></div>
			</div>
		<?php endif; ?>
	</div>
</div>
