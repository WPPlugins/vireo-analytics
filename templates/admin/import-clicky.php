<?php
/**
 * Import from Clicky page template.
 *
 * Expected in scope:
 *   $importer           Clicky_Importer
 *   $saved              array   Previously-saved params (never includes the key).
 *   $has_key            bool    A sitekey is already stored.
 *   $detected_id        string  Site ID found in the Clicky WordPress plugin, or ''.
 *   $plugin_active      bool    Is a Clicky WordPress plugin active here?
 *   $vireo_import_error string  Error from the form-post redirect.
 *   $own_since          ?string First day Vireo recorded itself, or null.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime.

$site_id_val = '' !== $saved['site_id'] ? $saved['site_id'] : $detected_id;
?>
<div class="wrap va-import">
	<?php include VIREO_DIR . 'templates/admin/import-brand.php'; ?>
	<h1><?php esc_html_e( 'Import from Clicky', 'vireo-analytics' ); ?></h1>

	<?php include VIREO_DIR . 'templates/admin/import-undo-notice.php'; ?>

	<?php if ( '' !== $vireo_import_error ) : ?>
		<div class="notice notice-error"><p><?php echo esc_html( $vireo_import_error ); ?></p></div>
	<?php endif; ?>

	<div class="va-import-card">
		<p class="va-import-info">
			<?php esc_html_e( 'Brings across daily pageviews and visitors, your pages, referrers, countries and browsers from Clicky. Everything is stored in your own database, the same as traffic recorded from here on.', 'vireo-analytics' ); ?>
		</p>

		<details class="va-import-help">
			<summary><?php esc_html_e( 'Where to find the site ID and sitekey', 'vireo-analytics' ); ?></summary>
			<ol>
				<li><?php esc_html_e( 'Sign in to Clicky and open the website you want to import.', 'vireo-analytics' ); ?></li>
				<li><?php esc_html_e( 'Open the site\'s preferences page. The Site ID and the Sitekey are listed there.', 'vireo-analytics' ); ?></li>
				<li><?php esc_html_e( 'Copy both into the form below. The sitekey stays in your database and is used to ask Clicky for your own data.', 'vireo-analytics' ); ?></li>
			</ol>
		</details>

		<form id="va-import-clicky-form" class="va-import-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="vireo_start_clicky_import" />
			<?php wp_nonce_field( 'vireo_start_clicky_import' ); ?>

			<p>
				<label for="va-clicky-site-id"><?php esc_html_e( 'Site ID', 'vireo-analytics' ); ?></label><br />
				<input type="text" id="va-clicky-site-id" name="site_id" value="<?php echo esc_attr( $site_id_val ); ?>"
					class="regular-text" inputmode="numeric" placeholder="1234567" required />
				<?php if ( '' !== $detected_id && $detected_id === $site_id_val ) : ?>
					<span class="description">
						<?php
						echo esc_html(
							$plugin_active
								? __( 'Filled in from the Clicky plugin on this site.', 'vireo-analytics' )
								: __( 'Filled in from the settings the Clicky plugin left on this site.', 'vireo-analytics' )
						);
						?>
					</span>
				<?php endif; ?>
			</p>

			<p>
				<label for="va-clicky-sitekey"><?php esc_html_e( 'Sitekey', 'vireo-analytics' ); ?></label><br />
				<input type="password" id="va-clicky-sitekey" name="sitekey" value="" class="regular-text" autocomplete="off"
					placeholder="<?php echo esc_attr( $has_key ? __( 'A sitekey is saved. Leave this empty to keep it.', 'vireo-analytics' ) : '' ); ?>" />
			</p>

			<p>
				<label for="va-clicky-start"><?php esc_html_e( 'Start date (optional)', 'vireo-analytics' ); ?></label><br />
				<input type="date" id="va-clicky-start" name="date_start" value="" />
				<span class="description"><?php esc_html_e( 'Leave it empty and the import starts at the first day Clicky has visitors.', 'vireo-analytics' ); ?></span>
			</p>

			<p>
				<?php
				printf(
					/* translators: %s: name of the analytics service */
					esc_html__( 'Imports every day %s recorded. Days already imported, from any tool, are skipped, so running it again adds the new days.', 'vireo-analytics' ),
					esc_html( $importer->name() )
				);
				?>
			</p>

			<?php include VIREO_DIR . 'templates/admin/import-own-data.php'; ?>

			<p>
				<button type="submit" class="button button-primary" id="va-import-start">
					<?php esc_html_e( 'Start import', 'vireo-analytics' ); ?>
				</button>
				<button type="button" class="button" id="va-import-cancel" hidden>
					<?php esc_html_e( 'Cancel', 'vireo-analytics' ); ?>
				</button>
			</p>
		</form>

		<?php
		$va_history = \VireoAnalytics\Import_History::all( 'clicky' );
		include VIREO_DIR . 'templates/admin/import-history.php';
		?>

		<div id="va-import-progress" class="va-import-progress" hidden>
			<div class="va-import-progress-bar" id="va-import-progress-bar" role="progressbar"
				aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"
				aria-label="<?php esc_attr_e( 'Import progress', 'vireo-analytics' ); ?>">
				<div class="va-import-progress-fill" id="va-import-progress-fill"></div>
			</div>
			<p class="va-import-progress-text">
				<span id="va-import-progress-label"></span>
				<span id="va-import-progress-pct">0%</span>
			</p>
		</div>

		<div id="va-import-result" class="va-import-result" role="status" aria-live="polite" hidden></div>

		<?php if ( $has_key ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="va-import-forget">
				<input type="hidden" name="action" value="vireo_forget_clicky_key" />
				<?php wp_nonce_field( 'vireo_forget_clicky_key' ); ?>
				<button type="submit" class="button-link">
					<?php esc_html_e( 'Remove the saved sitekey', 'vireo-analytics' ); ?>
				</button>
				<span class="description">
					<?php esc_html_e( 'The sitekey is used while importing. Data already brought across stays in your reports.', 'vireo-analytics' ); ?>
				</span>
			</form>
		<?php endif; ?>
	</div>
</div>
