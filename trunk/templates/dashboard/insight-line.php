<?php
/**
 * The one-sentence lede above the hero row. Always rendered — the composer
 * (VireoAnalytics\Insights::line) guarantees a non-empty string.
 *
 * Locals: $insight (string).
 */

defined( 'ABSPATH' ) || exit;

$va_insight = (string) ( $insight ?? '' );
if ( '' === $va_insight ) {
	return;
}
?>
<p class="va-insight-line"><?php echo esc_html( $va_insight ); ?></p>
