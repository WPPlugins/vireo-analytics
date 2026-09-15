<?php
/**
 * Core Web Vitals for the current range.
 *
 * Locals: $va_vitals (array from Vitals::summary)
 *
 * Shows the 75th percentile, which is what these are graded on. An average
 * would read better and mean less: a page that is quick for three readers in
 * four and dreadful for the fourth still fails, and the mean hides exactly
 * that reader.
 */

defined( 'ABSPATH' ) || exit;

use VireoAnalytics\Vitals;

if ( empty( $va_vitals ) ) {
	return;
}

$va_vitals_samples = 0;
foreach ( $va_vitals as $va_metric_data ) {
	$va_vitals_samples = max( $va_vitals_samples, (int) $va_metric_data['samples'] );
}
?>
<div class="va-card va-vitals">
	<h2 class="va-card-title"><?php esc_html_e( 'Speed, as your readers got it', 'vireo-analytics' ); ?></h2>

	<div class="va-vitals-grid">
		<?php foreach ( [ 'lcp', 'inp', 'cls' ] as $va_metric ) : ?>
			<?php
			if ( empty( $va_vitals[ $va_metric ] ) ) {
				continue;
			}
			$va_data = $va_vitals[ $va_metric ];
			?>
			<div class="va-vitals-metric va-vitals-<?php echo esc_attr( $va_data['rating'] ); ?>">
				<span class="va-vitals-value"><?php echo esc_html( $va_data['display'] ); ?></span>
				<span class="va-vitals-label"><?php echo esc_html( Vitals::label( $va_metric ) ); ?></span>
				<span class="va-vitals-note"><?php echo esc_html( Vitals::explanation( $va_metric ) ); ?></span>
			</div>
		<?php endforeach; ?>
	</div>

	<p class="va-vitals-footnote">
		<?php
		printf(
			/* translators: %s: formatted number of measured visits */
			esc_html__( 'The slowest quarter of visits is worse than this. Measured from %s real visits, not a test run.', 'vireo-analytics' ),
			'<strong>' . esc_html( number_format_i18n( $va_vitals_samples ) ) . '</strong>'
		);
		?>
	</p>
</div>
