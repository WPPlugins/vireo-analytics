<?php
/**
 * Black Friday offer on the Overview, until dismissed or Pro is active.
 */

defined( 'ABSPATH' ) || exit;

?>
<div class="va-yir-notice va-bfcm-notice" data-va-bfcm-notice>
	<p>
		<?php esc_html_e( '60% off the first year of every Vireo Pro plan, 17 Nov to 1 Dec 2026.', 'vireo-analytics' ); ?>
		<a href="<?php echo esc_url( \VireoAnalytics\Bfcm_Notice::URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See Vireo Pro', 'vireo-analytics' ); ?></a>
	</p>
	<button type="button" class="va-yir-notice-dismiss" data-va-bfcm-dismiss aria-label="<?php esc_attr_e( 'Dismiss', 'vireo-analytics' ); ?>">&times;</button>
</div>
