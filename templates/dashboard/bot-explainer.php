<?php
/**
 * Shows what the bot filter rejected over the current range, and frames why
 * Vireo's totals sit below what a server-log tool reports.
 *
 * Locals: $va_bot_explainer_dismissed (bool), $va_bots (array from
 * Bot_Stats::summary), $va_bot_share (?float).
 */

defined( 'ABSPATH' ) || exit;

$va_bot_total = isset( $va_bots['total'] ) ? (int) $va_bots['total'] : 0;

// Nothing filtered yet on a quiet or freshly installed site. "0 filtered"
// reads as a broken filter, so say nothing until there's something to report.
if ( $va_bot_total < 1 ) {
	return;
}

$va_bot_rows = isset( $va_bots['by_category'] ) && is_array( $va_bots['by_category'] )
	? array_slice( $va_bots['by_category'], 0, 6 )
	: [];

// One line: the count and, when there is a share, the share in brackets.
if ( null === $va_bot_share ) {
	$va_bot_headline = sprintf(
		/* translators: %s: formatted count of filtered requests. */
		_n( '%s bot request filtered', '%s bot requests filtered', $va_bot_total, 'vireo-analytics' ),
		number_format_i18n( $va_bot_total )
	);
} elseif ( $va_bot_share < 0.1 ) {
	$va_bot_headline = sprintf(
		/* translators: %s: formatted count of filtered requests. */
		_n( '%s bot request filtered (under 0.1%% of all requests)', '%s bot requests filtered (under 0.1%% of all requests)', $va_bot_total, 'vireo-analytics' ),
		number_format_i18n( $va_bot_total )
	);
} else {
	$va_bot_headline = sprintf(
		/* translators: 1: formatted count of filtered requests, 2: their share of all requests, as a percentage. */
		_n( '%1$s bot request filtered (%2$s%% of all requests)', '%1$s bot requests filtered (%2$s%% of all requests)', $va_bot_total, 'vireo-analytics' ),
		number_format_i18n( $va_bot_total ),
		number_format_i18n( (float) $va_bot_share, 1 )
	);
}
?>
<div class="va-bot-explainer" data-va-bot-explainer>
	<?php // One line by default; the chips and the three points sit behind the disclosure. ?>
	<details class="va-bot-explainer-more">
		<summary class="va-bot-explainer-headline"><?php echo esc_html( $va_bot_headline ); ?></summary>
		<div class="va-bot-explainer-body">
			<?php if ( $va_bot_rows ) : ?>
				<ul class="va-bot-explainer-breakdown">
					<?php foreach ( $va_bot_rows as $va_bot_row ) : ?>
						<li>
							<span class="va-bot-cat"><?php echo esc_html( (string) $va_bot_row['label'] ); ?></span>
							<span class="va-bot-hits"><?php echo esc_html( number_format_i18n( (int) $va_bot_row['hits'] ) ); ?></span>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<ul class="va-bot-explainer-points">
				<li><?php esc_html_e( 'Not in your visitor or pageview totals.', 'vireo-analytics' ); ?></li>
				<li><?php esc_html_e( 'Why server-log tools show more: they count every crawler as a visit.', 'vireo-analytics' ); ?></li>
				<li><?php esc_html_e( 'Cached pages: crawlers served from cache never reach WordPress, so the real bot numbers are higher.', 'vireo-analytics' ); ?></li>
			</ul>
		</div>
	</details>

	<?php if ( empty( $va_bot_explainer_dismissed ) ) : ?>
		<button type="button" class="button-link va-bot-explainer-dismiss" data-va-bot-explainer-dismiss>
			<?php esc_html_e( 'Got it', 'vireo-analytics' ); ?>
		</button>
	<?php endif; ?>
</div>
