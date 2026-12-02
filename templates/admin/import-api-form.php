<?php
/**
 * Screen shared by the importers that read a hosted service through an API key.
 * The template for each service sets $va_api and includes this one.
 *
 * Expected in scope:
 *   $va_api             array   title, intro, steps (string[]), key_label, target_label, target_placeholder.
 *   $source_slug        string  Importer slug.
 *   $source_name        string  Human name of the service.
 *   $saved              array   Saved params; the key is never printed.
 *   $has_key            bool    A key is already stored.
 *   $vireo_import_error string  Error from the form-post redirect.
 *   $own_since          ?string First day Vireo recorded itself, or null.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime.

$va_nonce_action = 'vireo_start_' . str_replace( '-', '_', $source_slug ) . '_import';
?>
<div class="wrap va-import">
	<?php include VIREO_DIR . 'templates/admin/import-brand.php'; ?>
	<h1><?php echo esc_html( $va_api['title'] ); ?></h1>

	<?php include VIREO_DIR . 'templates/admin/import-undo-notice.php'; ?>

	<?php if ( '' !== $vireo_import_error ) : ?>
		<div class="notice notice-error"><p><?php echo esc_html( $vireo_import_error ); ?></p></div>
	<?php endif; ?>

	<div class="va-import-card">
		<p class="va-import-info"><?php echo esc_html( $va_api['intro'] ); ?></p>

		<details class="va-import-help">
			<summary><?php esc_html_e( 'How to get the key', 'vireo-analytics' ); ?></summary>
			<ol>
				<?php foreach ( $va_api['steps'] as $va_step ) : ?>
					<li><?php echo esc_html( $va_step ); ?></li>
				<?php endforeach; ?>
			</ol>
			<p>
				<?php
				printf(
					/* translators: %s: name of the analytics service */
					esc_html__( 'The key stays in your database until the import finishes, and is used to ask %s for your own data.', 'vireo-analytics' ),
					esc_html( $source_name )
				);
				?>
			</p>
		</details>

		<form id="va-import-api-form" class="va-import-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( $va_nonce_action ); ?>" />
			<?php wp_nonce_field( $va_nonce_action ); ?>

			<p>
				<label for="va-api-key"><?php echo esc_html( $va_api['key_label'] ); ?></label><br />
				<input type="password" id="va-api-key" name="api_key" class="regular-text code" autocomplete="off"
					placeholder="<?php echo esc_attr( $has_key ? __( 'A key is saved. Leave this empty to keep it.', 'vireo-analytics' ) : '' ); ?>"
					<?php echo $has_key ? '' : 'required'; ?> />
			</p>

			<p>
				<label for="va-api-target"><?php echo esc_html( $va_api['target_label'] ); ?></label><br />
				<input type="text" id="va-api-target" name="target" value="<?php echo esc_attr( $saved['target'] ); ?>"
					class="regular-text" placeholder="<?php echo esc_attr( $va_api['target_placeholder'] ); ?>" required />
			</p>

			<p>
				<?php
				printf(
					/* translators: %s: name of the analytics service */
					esc_html__( 'Imports every day %s recorded. Days already imported, from any tool, are skipped, so running it again adds the new days.', 'vireo-analytics' ),
					esc_html( $source_name )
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
		$va_history = \VireoAnalytics\Import_History::all( $source_slug );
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
				<input type="hidden" name="action" value="vireo_forget_api_key" />
				<input type="hidden" name="source" value="<?php echo esc_attr( $source_slug ); ?>" />
				<?php wp_nonce_field( 'vireo_forget_api_key' ); ?>
				<button type="submit" class="button-link">
					<?php esc_html_e( 'Remove the saved key', 'vireo-analytics' ); ?>
				</button>
				<span class="description">
					<?php esc_html_e( 'The key is used while importing. Data already brought across stays in your reports.', 'vireo-analytics' ); ?>
				</span>
			</form>
		<?php endif; ?>
	</div>
</div>
