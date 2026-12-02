<?php
/**
 * The lede. What matters, before any number.
 *
 * The first part of the opening card: the headline and its cause. The Pro
 * narrative and the week's highlights follow it inside the same card, so the
 * top of the page reads as one statement rather than three boxes.
 *
 * Locals: $insight (string), $drivers (array), $start, $end (Y-m-d), $compare (bool).
 */

defined( 'ABSPATH' ) || exit;


// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime.

// Drivers only produces a headline when there is a comparison to draw on. With
// no comparison, or on a brand new install, the one-line insight is all there
// is and it still deserves the top of the page.
[ $va_head, $va_detail ] = \VireoAnalytics\Insights::lede(
	(string) ( $insight ?? '' ),
	is_array( $drivers ?? null ) ? $drivers : []
);

if ( '' === $va_head ) {
	return;
}

// Tell the drivers card its headline has already been said up here, so the two
// don't print the same sentence twice on one screen.
$va_insight_promoted = true;

// What the numbers are measured against goes in the title: "compared with the
// period before, up to the same time of day" is true of every comparison on
// the page and was the third line of the headline card.
$va_lede_has_data = (int) ( $hero['pageviews'] ?? 0 ) > 0 && (int) ( $hero['prior']['pageviews'] ?? 0 ) > 0;
$va_partial       = \VireoAnalytics\Dashboard::compare_weight( (string) $start, (string) $end ) < 1.0;
$va_year          = 'year' === \VireoAnalytics\Dashboard::compare_mode();
if ( empty( $compare ) || ! $va_lede_has_data ) {
	$va_range = '';
} elseif ( $va_year ) {
	$va_range = $va_partial
		? __( 'Compared with the same period last year, up to the same time of day.', 'vireo-analytics' )
		: __( 'Compared with the same period last year.', 'vireo-analytics' );
} else {
	$va_range = $va_partial
		? __( 'Compared with the period before, up to the same time of day.', 'vireo-analytics' )
		: __( 'Compared with the period before.', 'vireo-analytics' );
}
?>
<div class="va-lede<?php echo $va_lede_has_data ? '' : ' va-lede-quiet'; ?>"<?php echo '' !== $va_range ? ' title="' . esc_attr( $va_range ) . '"' : ''; ?>>
	<h2 class="va-lede-head"><?php echo esc_html( $va_head ); ?></h2>
	<?php if ( '' !== $va_detail ) : ?>
		<p class="va-lede-detail"><?php echo esc_html( $va_detail ); ?></p>
	<?php endif; ?>
</div>
