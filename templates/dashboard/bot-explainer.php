<?php
/**
 * Explains why Vireo's totals sit below what server-log or pixel tools report:
 * it counts real browsers only, so bots that never run JavaScript are never
 * counted. There is deliberately no live tally — Vireo cannot honestly count
 * bots it never sees.
 *
 * Locals: $va_bot_explainer_dismissed (bool).
 */

defined( 'ABSPATH' ) || exit;

if ( ! empty( $va_bot_explainer_dismissed ) ) {
	return;
}
?>
<div class="va-bot-explainer" data-va-bot-explainer>
	<p class="va-bot-explainer-text">
		<?php esc_html_e( 'Vireo counts real visitors who load your pages in a browser. Tools that read server logs or fire a pixel on every request also count bots that never run JavaScript — uptime monitors, SEO crawlers, AI scrapers — typically 20-40% of the total. Those are not filtered here; they are never counted.', 'vireo-analytics' ); ?>
	</p>
	<button type="button" class="button-link va-bot-explainer-dismiss" data-va-bot-explainer-dismiss>
		<?php esc_html_e( 'Got it', 'vireo-analytics' ); ?>
	</button>
</div>
