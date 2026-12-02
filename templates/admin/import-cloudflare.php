<?php
/**
 * Import from Cloudflare Web Analytics page template.
 *
 * Expected in scope:
 *   $importer           Cloudflare_Importer
 *   $saved              array   Previously-saved params (never includes the token).
 *   $has_token          bool    A token is already stored.
 *   $vireo_import_error string  Error from the form-post redirect.
 *   $own_since          ?string First day Vireo recorded itself, or null.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime.

?>
<div class="wrap va-import">
	<?php include VIREO_DIR . 'templates/admin/import-brand.php'; ?>
	<h1><?php esc_html_e( 'Import from Cloudflare Web Analytics', 'vireo-analytics' ); ?></h1>

	<?php include VIREO_DIR . 'templates/admin/import-undo-notice.php'; ?>

	<?php if ( '' !== $vireo_import_error ) : ?>
		<div class="notice notice-error"><p><?php echo esc_html( $vireo_import_error ); ?></p></div>
	<?php endif; ?>

	<div class="va-import-card">
		<p class="va-import-info">
			<?php esc_html_e( 'Brings across daily visits and pageviews, your pages, referrers, countries, browsers, operating systems and device types. Everything is stored in your own database, the same as traffic recorded from here on.', 'vireo-analytics' ); ?>
		</p>

		<details class="va-import-help">
			<summary><?php esc_html_e( 'How to get the token and account ID', 'vireo-analytics' ); ?></summary>
			<p><strong><?php esc_html_e( 'Log in to your Cloudflare dashboard', 'vireo-analytics' ); ?></strong></p>
			<ol>
				<li><?php esc_html_e( 'Open My Profile, then API Tokens, and create a custom token with the permission Account, Account Analytics, Read.', 'vireo-analytics' ); ?></li>
				<li><?php esc_html_e( 'Copy your account ID from Account home: press Ctrl or Cmd + K, search for "Copy account ID" and select it.', 'vireo-analytics' ); ?></li>
			</ol>
			<p>
				<?php esc_html_e( 'The token stays in your database and is used to ask Cloudflare for your own data. Cloudflare decides how many days of history your account can read, and the import brings in all of them.', 'vireo-analytics' ); ?>
			</p>
		</details>

		<form id="va-import-cloudflare-form" class="va-import-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="vireo_start_cloudflare_import" />
			<?php wp_nonce_field( 'vireo_start_cloudflare_import' ); ?>

			<p>
				<label for="va-cloudflare-token"><?php esc_html_e( 'API token', 'vireo-analytics' ); ?></label><br />
				<input type="password" id="va-cloudflare-token" name="api_token" value="" class="regular-text code" autocomplete="off"
					placeholder="<?php echo esc_attr( $has_token ? __( 'A token is saved. Leave this empty to keep it.', 'vireo-analytics' ) : '' ); ?>" />
			</p>

			<p>
				<label for="va-cloudflare-account"><?php esc_html_e( 'Account ID', 'vireo-analytics' ); ?></label><br />
				<input type="text" id="va-cloudflare-account" name="account_id" value="<?php echo esc_attr( $saved['account_id'] ); ?>"
					class="regular-text code" autocomplete="off" required />
			</p>

			<p>
				<label for="va-cloudflare-site"><?php esc_html_e( 'Website', 'vireo-analytics' ); ?></label><br />
				<input type="text" id="va-cloudflare-site" name="website" value="<?php echo esc_attr( '' !== $saved['website'] ? $saved['website'] : $importer::normalize_host( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ); ?>"
					class="regular-text code" autocomplete="off" required /><br />
				<span class="description"><?php esc_html_e( 'The site as it appears in Cloudflare Web Analytics. The www version is included.', 'vireo-analytics' ); ?></span>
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
		$va_history = \VireoAnalytics\Import_History::all( 'cloudflare' );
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

		<?php if ( $has_token ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="va-import-forget">
				<input type="hidden" name="action" value="vireo_forget_cloudflare_token" />
				<?php wp_nonce_field( 'vireo_forget_cloudflare_token' ); ?>
				<button type="submit" class="button-link">
					<?php esc_html_e( 'Remove the saved token', 'vireo-analytics' ); ?>
				</button>
				<span class="description">
					<?php esc_html_e( 'The token is used while importing. Data already brought across stays in your reports.', 'vireo-analytics' ); ?>
				</span>
			</form>
		<?php endif; ?>
	</div>
</div>
