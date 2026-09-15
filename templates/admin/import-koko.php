<?php
/**
 * Import from Koko Analytics — page template.
 *
 * Expected in scope:
 *   $importer       Koko_Importer
 *   $is_available   bool    Source tables exist?
 *   $has_plus       bool    koko-analytics-plus tables exist?
 *   $summary        ?array  { days, pageviews, visitors, min_date, max_date }
 *   $plugin_active  bool    Koko Analytics plugin currently active?
 */

defined( 'ABSPATH' ) || exit;


// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime, not true globals.
use VireoAnalytics\Import_Controller;
?>
<div class="wrap va-import">
	<h1><?php esc_html_e( 'Import from Koko Analytics', 'vireo-analytics' ); ?></h1>

	<?php if ( ! $is_available ) : ?>
		<div class="notice notice-warning">
			<p><?php esc_html_e( 'No Koko Analytics data found in this database. If you just activated Koko Analytics, let it collect some pageviews first and come back.', 'vireo-analytics' ); ?></p>
		</div>
	<?php else : ?>
		<div class="va-import-card">
			<div class="va-import-summary">
				<div class="va-import-summary-row">
					<span class="va-import-summary-label"><?php esc_html_e( 'Days of data', 'vireo-analytics' ); ?></span>
					<strong><?php echo esc_html( number_format_i18n( (int) $summary['days'] ) ); ?></strong>
				</div>
				<div class="va-import-summary-row">
					<span class="va-import-summary-label"><?php esc_html_e( 'Pageviews', 'vireo-analytics' ); ?></span>
					<strong><?php echo esc_html( number_format_i18n( (int) $summary['pageviews'] ) ); ?></strong>
				</div>
				<div class="va-import-summary-row">
					<span class="va-import-summary-label"><?php esc_html_e( 'Visitors', 'vireo-analytics' ); ?></span>
					<strong><?php echo esc_html( number_format_i18n( (int) $summary['visitors'] ) ); ?></strong>
				</div>
				<?php if ( ! empty( $summary['min_date'] ) && ! empty( $summary['max_date'] ) ) : ?>
					<div class="va-import-summary-row">
						<span class="va-import-summary-label"><?php esc_html_e( 'Date range', 'vireo-analytics' ); ?></span>
						<strong><?php echo esc_html( $summary['min_date'] . ' — ' . $summary['max_date'] ); ?></strong>
					</div>
				<?php endif; ?>
			</div>

			<?php if ( $has_plus ) : ?>
				<p class="va-import-info">
					<?php esc_html_e( 'Koko Analytics Plus data detected — geo + device stats will also be imported.', 'vireo-analytics' ); ?>
				</p>
			<?php endif; ?>

			<div class="va-import-warnings">
				<p>
					<strong><?php esc_html_e( 'What this does:', 'vireo-analytics' ); ?></strong>
					<?php esc_html_e( 'Copies Koko\'s daily rollups into Vireo Analytics\'s tables. Koko\'s data is not modified.', 'vireo-analytics' ); ?>
				</p>
				<p>
					<strong><?php esc_html_e( 'Re-running is additive.', 'vireo-analytics' ); ?></strong>
					<?php esc_html_e( 'Running the import a second time will double-count — only do it once per Koko install.', 'vireo-analytics' ); ?>
				</p>
			</div>

			<form id="va-import-koko-form" class="va-import-form">
				<?php if ( $has_plus ) : ?>
					<label class="va-import-checkbox">
						<input type="checkbox" name="include_plus" value="1" checked />
						<?php esc_html_e( 'Also import Koko Analytics Plus (geo + device) data', 'vireo-analytics' ); ?>
					</label>
				<?php endif; ?>

				<div class="va-import-actions">
					<button type="submit" class="button button-primary" id="va-import-start">
						<?php esc_html_e( 'Start import', 'vireo-analytics' ); ?>
					</button>
					<button type="button" class="button" id="va-import-cancel" hidden>
						<?php esc_html_e( 'Cancel', 'vireo-analytics' ); ?>
					</button>
					<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=vireo-analytics' ) ); ?>">
						<?php esc_html_e( 'Back to Overview', 'vireo-analytics' ); ?>
					</a>
				</div>
			</form>

			<div id="va-import-progress" class="va-import-progress" hidden>
				<div class="va-import-progress-bar" id="va-import-progress-bar" role="progressbar"
					aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"
					aria-label="<?php esc_attr_e( 'Import progress', 'vireo-analytics' ); ?>">
					<div class="va-import-progress-fill" id="va-import-progress-fill"></div>
				</div>
				<div class="va-import-progress-text">
					<span id="va-import-progress-label"></span>
					<span id="va-import-progress-pct">0%</span>
				</div>
			</div>

			<div id="va-import-result" class="va-import-result" role="status" aria-live="polite" hidden></div>

			<?php if ( $plugin_active ) : ?>
				<div class="va-import-footer" id="va-import-footer" hidden>
					<p><?php esc_html_e( 'Import complete. You can deactivate Koko Analytics from the Plugins screen when you\'re ready — Vireo Analytics is now tracking on its own.', 'vireo-analytics' ); ?></p>
					<a class="button" href="<?php echo esc_url( admin_url( 'plugins.php' ) ); ?>">
						<?php esc_html_e( 'Go to Plugins', 'vireo-analytics' ); ?>
					</a>
				</div>
			<?php endif; ?>
		</div>
	<?php endif; ?>
</div>
