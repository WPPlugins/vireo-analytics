<?php
/**
 * Pageviews in the last 60 minutes, with a bar per five minutes.
 *
 * Locals: $va_last_hour (from Realtime::last_hour), null on a connected site.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime, not true globals.
if ( ! is_array( $va_last_hour ?? null ) ) {
	return;
}

$va_lh_series = (array) $va_last_hour['series'];
$va_lh_peak   = max( 1, (int) max( $va_lh_series ) );
?>
<div class="va-card va-last-hour" data-va-last-hour>
	<div class="va-last-hour-main">
		<h2 class="va-card-title"><?php esc_html_e( 'Last hour', 'vireo-analytics' ); ?></h2>
		<div class="va-last-hour-num" data-va-last-hour-num><?php echo esc_html( number_format_i18n( (int) $va_last_hour['pageviews'] ) ); ?></div>
		<div class="va-last-hour-sub"><?php esc_html_e( 'pageviews in the last 60 minutes', 'vireo-analytics' ); ?></div>
	</div>
	<div class="va-last-hour-bars" data-va-last-hour-bars role="img" aria-label="<?php esc_attr_e( 'Pageviews per five minutes over the last hour, oldest first', 'vireo-analytics' ); ?>">
		<?php foreach ( $va_lh_series as $va_lh_count ) : ?>
			<span class="va-last-hour-bar" style="height: <?php echo esc_attr( (string) max( 4, (int) round( 100 * (int) $va_lh_count / $va_lh_peak ) ) ); ?>%" title="<?php echo esc_attr( number_format_i18n( (int) $va_lh_count ) ); ?>"></span>
		<?php endforeach; ?>
	</div>
</div>
