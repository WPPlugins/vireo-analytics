<?php
/**
 * The lede. What matters, before any number.
 *
 * This used to render a single grey sentence between the filters and the hero
 * row, while the fuller version of the same thought sat inside the "What
 * changed" card far below the fold. Both are generated from the same range, so
 * the richer one leads here and the card no longer repeats it.
 *
 * Locals: $insight (string), $drivers (array), $start, $end (Y-m-d), $compare (bool).
 */

defined( 'ABSPATH' ) || exit;


// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime.

$va_d       = is_array( $drivers ?? null ) ? $drivers : [];
$va_head    = trim( (string) ( $va_d['headline'] ?? '' ) );
$va_detail  = trim( (string) ( $va_d['detail'] ?? '' ) );
$va_fallback = trim( (string) ( $insight ?? '' ) );

// Drivers only produces a headline when there is a comparison to draw on. With
// no comparison, or on a brand new install, the one-line insight is all there
// is and it still deserves the top of the page.
if ( '' === $va_head ) {
	$va_head   = $va_fallback;
	$va_detail = '';
}

if ( '' === $va_head ) {
	return;
}

// Tell the drivers card its headline has already been said up here, so the two
// don't print the same sentence twice on one screen.
$va_insight_promoted = true;

// The dates are already printed under the page title, by a helper that resolves
// them in the site's timezone. Repeating them here produced a second, different
// range on the same screen, so this line says only the thing the header doesn't:
// what the numbers are measured against.
$va_range = ! empty( $compare ) ? __( 'Compared with the period before', 'vireo-analytics' ) : '';
?>
<div class="va-card va-lede">
	<?php if ( '' !== $va_range ) : ?>
		<div class="va-lede-range"><?php echo esc_html( $va_range ); ?></div>
	<?php endif; ?>
	<h2 class="va-lede-head"><?php echo esc_html( $va_head ); ?></h2>
	<?php if ( '' !== $va_detail ) : ?>
		<p class="va-lede-detail"><?php echo esc_html( $va_detail ); ?></p>
	<?php endif; ?>
</div>
