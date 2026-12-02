<?php
/**
 * Import from Matomo page template.
 *
 * Expected in scope:
 *   $importer           Matomo_Importer
 *   $saved              array   Previously-saved params (never includes the token).
 *   $has_token          bool    A token is already stored.
 *   $local_url          string  Import page for Matomo for WordPress, '' when it isn't on this site.
 *   $vireo_import_error string  Error from the form-post redirect.
 *   $own_since          ?string First day Vireo recorded itself, or null.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime.
?>
<div class="wrap va-import">
	<?php include VIREO_DIR . 'templates/admin/import-brand.php'; ?>
	<h1><?php esc_html_e( 'Import from Matomo', 'vireo-analytics' ); ?></h1>

	<?php include VIREO_DIR . 'templates/admin/import-undo-notice.php'; ?>

	<?php if ( '' !== $vireo_import_error ) : ?>
		<div class="notice notice-error"><p><?php echo esc_html( $vireo_import_error ); ?></p></div>
	<?php endif; ?>

	<?php if ( '' !== $local_url ) : ?>
		<div class="notice notice-info">
			<p>
				<?php esc_html_e( 'Matomo for WordPress keeps its history in this site\'s database, and Vireo Analytics reads it from there directly.', 'vireo-analytics' ); ?>
				<a href="<?php echo esc_url( $local_url ); ?>"><?php esc_html_e( 'Import from Matomo for WordPress', 'vireo-analytics' ); ?></a>
			</p>
		</div>
	<?php endif; ?>

	<div class="va-import-card">
		<p class="va-import-info">
			<?php esc_html_e( 'Brings across daily pageviews and visitors, your pages, referrers from websites, search engines and social networks, countries and device types, from Matomo on your own server or Matomo Cloud. Everything is stored in your own database, the same as traffic recorded from here on.', 'vireo-analytics' ); ?>
		</p>

		<details class="va-import-help">
			<summary><?php esc_html_e( 'How to connect Matomo', 'vireo-analytics' ); ?></summary>
			<ol>
				<li><?php esc_html_e( 'In Matomo, open Administration, then Personal, then Security, and create a new auth token.', 'vireo-analytics' ); ?></li>
				<li><?php esc_html_e( 'Use the option that limits the token to POST requests, so it stays out of every URL.', 'vireo-analytics' ); ?></li>
				<li><?php esc_html_e( 'The token acts as your Matomo user, which needs view access to the site you\'re importing.', 'vireo-analytics' ); ?></li>
				<li><?php esc_html_e( 'The site ID is the number shown next to the site under Administration, then Websites, then Manage.', 'vireo-analytics' ); ?></li>
				<li><?php esc_html_e( 'The address is where you open Matomo, for example https://matomo.example.com or https://example.matomo.cloud.', 'vireo-analytics' ); ?></li>
			</ol>
			<p>
				<?php esc_html_e( 'The token stays in your database and is used to ask your Matomo for your own data. Remove it below when the import is done.', 'vireo-analytics' ); ?>
			</p>
		</details>

		<form id="va-import-matomo-form" class="va-import-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="vireo_start_matomo_import" />
			<?php wp_nonce_field( 'vireo_start_matomo_import' ); ?>

			<p>
				<label for="va-matomo-url"><?php esc_html_e( 'Matomo address', 'vireo-analytics' ); ?></label><br />
				<input type="url" id="va-matomo-url" name="site_url" value="<?php echo esc_attr( $saved['site_url'] ); ?>"
					class="regular-text" placeholder="https://matomo.example.com" required />
			</p>

			<p>
				<label for="va-matomo-site"><?php esc_html_e( 'Site ID', 'vireo-analytics' ); ?></label><br />
				<input type="text" id="va-matomo-site" name="site_id" value="<?php echo esc_attr( $saved['site_id'] ); ?>"
					class="small-text" inputmode="numeric" placeholder="1" required />
			</p>

			<p>
				<label for="va-matomo-token"><?php esc_html_e( 'Auth token', 'vireo-analytics' ); ?></label><br />
				<input type="password" id="va-matomo-token" name="token" value="" class="regular-text code" autocomplete="off"
					placeholder="<?php echo esc_attr( $has_token ? __( 'A token is saved. Leave this empty to keep it.', 'vireo-analytics' ) : '' ); ?>" />
			</p>

			<p>
				<?php esc_html_e( 'Imports every day Matomo recorded. Days already imported, from any tool, are skipped, so running it again adds the new days.', 'vireo-analytics' ); ?>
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
		$va_history = \VireoAnalytics\Import_History::all( 'matomo' );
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
				<input type="hidden" name="action" value="vireo_forget_matomo_token" />
				<?php wp_nonce_field( 'vireo_forget_matomo_token' ); ?>
				<button type="submit" class="button-link">
					<?php esc_html_e( 'Remove the saved token', 'vireo-analytics' ); ?>
				</button>
				<span class="description">
					<?php esc_html_e( 'The token is needed while importing. Data already brought across stays in your reports.', 'vireo-analytics' ); ?>
				</span>
			</form>
		<?php endif; ?>
	</div>
</div>
