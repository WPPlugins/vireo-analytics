<?php
/**
 * Import from Jetpack Stats — page template.
 *
 * Expected in scope:
 *   $importer         Jetpack_Importer
 *   $is_available     bool        Jetpack plugin currently active?
 *   $home_host        string      Default value for blog_uri.
 *   $saved            array       Previously-saved params (if any).
 *   $connected        bool        Can the import use this site's Jetpack connection?
 *   $vireo_import_error  string      Error from the form-post redirect.
 *   $own_since           ?string     First day Vireo recorded itself, or null.
 *   $running             bool        This load is the redirect that starts a run.
 */

defined( 'ABSPATH' ) || exit;


// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime, not true globals.
use VireoAnalytics\Import_Controller;

$blog_uri  = '' !== $saved['blog_uri'] ? $saved['blog_uri'] : $home_host;
// Never render the key back into the page. It's a live WordPress.com API key,
// and a password input still carries its value in the HTML source. Show only
// whether one is held.
$has_key   = '' !== $saved['api_key'];
// With a connection, it's the default unless a key import is being resumed.
$use_key   = ! $connected || ( $has_key && 'key' === $saved['source'] );
?>
<div class="wrap va-import">
	<?php include VIREO_DIR . 'templates/admin/import-brand.php'; ?>
	<h1><?php esc_html_e( 'Import from Jetpack Stats', 'vireo-analytics' ); ?></h1>

	<?php include VIREO_DIR . 'templates/admin/import-undo-notice.php'; ?>

	<?php if ( '' !== $vireo_import_error ) : ?>
		<div class="notice notice-error is-dismissible"><p><?php echo esc_html( $vireo_import_error ); ?></p></div>
	<?php endif; ?>

	<?php if ( ! $is_available ) : ?>
		<?php // Not a problem, just the route this import takes, so no warning colour. ?>
		<p class="va-import-note">
			<?php esc_html_e( 'With Jetpack switched off here, the import uses your WordPress.com API key.', 'vireo-analytics' ); ?>
		</p>
	<?php endif; ?>

	<div class="va-import-card">
		<p class="va-import-info">
			<?php esc_html_e( 'Pulls daily pageviews and referrers from the Jetpack / WordPress.com stats API. Vireo Analytics records countries and devices itself from installation onward.', 'vireo-analytics' ); ?>
			<?php esc_html_e( 'Jetpack Stats counts pageviews, so imported days show pageviews.', 'vireo-analytics' ); ?>
		</p>

		<form id="va-import-jetpack-form" class="va-import-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="vireo_start_jetpack_import" />
			<?php wp_nonce_field( 'vireo_start_jetpack_import' ); ?>

			<?php if ( $connected ) : ?>
				<fieldset class="va-import-modes">
					<legend><strong><?php esc_html_e( 'How to read the stats', 'vireo-analytics' ); ?></strong></legend>
					<label class="va-import-checkbox">
						<input type="radio" name="source" value="connection" <?php checked( ! $use_key ); ?> data-va-jetpack-source />
						<?php esc_html_e( 'Use this site\'s Jetpack connection. Vireo reads the stats the way Jetpack\'s own Stats screen does, so no key is needed.', 'vireo-analytics' ); ?>
					</label>
					<label class="va-import-checkbox">
						<input type="radio" name="source" value="key" <?php checked( $use_key ); ?> data-va-jetpack-source />
						<?php esc_html_e( 'Use a WordPress.com API key.', 'vireo-analytics' ); ?>
					</label>
				</fieldset>
			<?php else : ?>
				<input type="hidden" name="source" value="key" />
			<?php endif; ?>

			<div data-va-jetpack-key <?php echo $use_key ? '' : 'hidden'; ?>>
				<div class="va-import-field">
					<label for="va-jetpack-api-key">
						<strong><?php esc_html_e( 'WordPress.com API key', 'vireo-analytics' ); ?></strong>
					</label>
					<input type="password" id="va-jetpack-api-key" name="api_key" value="" class="regular-text" autocomplete="off"
						placeholder="<?php echo $has_key ? esc_attr__( 'A key is saved for this import. Leave this empty to reuse it.', 'vireo-analytics' ) : ''; ?>"
						<?php echo $has_key ? '' : 'required'; ?> <?php disabled( ! $use_key ); ?> />
					<p class="description">
						<?php
						echo wp_kses(
							__( 'Find this under <strong>Jetpack → Settings → Security → Akismet</strong>, or in your WordPress.com account under <strong>Security → Application Passwords</strong>.', 'vireo-analytics' ),
							[ 'strong' => [] ]
						);
						?>
					</p>
				</div>

				<div class="va-import-field">
					<label for="va-jetpack-blog-uri">
						<strong><?php esc_html_e( 'Blog URI', 'vireo-analytics' ); ?></strong>
					</label>
					<input type="text" id="va-jetpack-blog-uri" name="blog_uri" value="<?php echo esc_attr( $blog_uri ); ?>" class="regular-text" required <?php disabled( ! $use_key ); ?> />
					<p class="description"><?php esc_html_e( 'The domain Jetpack is tracking. Usually your site\'s host.', 'vireo-analytics' ); ?></p>
				</div>
			</div>

			<p>
				<?php
				printf(
					/* translators: %s: name of the analytics service */
					esc_html__( 'Imports every day %s recorded. Days already imported, from any tool, are skipped, so running it again adds only the new days.', 'vireo-analytics' ),
					esc_html( $importer->name() )
				);
				?>
			</p>

			<?php include VIREO_DIR . 'templates/admin/import-own-data.php'; ?>

			<div class="va-import-actions">
				<button type="submit" class="button button-primary" id="va-import-start">
					<?php esc_html_e( 'Start import', 'vireo-analytics' ); ?>
				</button>
				<button type="button" class="button" id="va-import-cancel" hidden>
					<?php esc_html_e( 'Cancel', 'vireo-analytics' ); ?>
				</button>
				<a class="button" href="<?php echo esc_url( \VireoAnalytics\Settings::url( 'data' ) ); ?>">
					<?php esc_html_e( 'Back to import & export', 'vireo-analytics' ); ?>
				</a>
			</div>
		</form>

		<?php
		$va_history = \VireoAnalytics\Import_History::all( 'jetpack' );
		include VIREO_DIR . 'templates/admin/import-history.php';
		?>

		<div id="va-import-progress" class="va-import-progress" <?php echo $running ? '' : 'hidden'; ?>>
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
	</div>
</div>
