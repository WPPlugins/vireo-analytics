<?php
/**
 * "Already imported" state for importers that take everything they find.
 *
 * The page used to look the same before and after a run: the same warning, the
 * same "Start import" button. Someone coming back to it read that as the first
 * run having failed. It now leads with what was brought in.
 *
 * Expected in scope:
 *   $last_run      array   Latest Import_History entry for this source.
 *   $source_name   string  Human name of the source plugin.
 *   $plugin_active bool    Is the source plugin still active?
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime, not true globals.
use VireoAnalytics\Import_History;
?>
<div class="va-import-done" data-va-import-before>
	<p class="va-import-done-title">
		<span class="va-import-done-mark" aria-hidden="true">&#10003;</span>
		<?php
		printf(
			/* translators: %s: name of the analytics plugin that was imported from. */
			esc_html__( '%s history imported', 'vireo-analytics' ),
			esc_html( $source_name )
		);
		?>
	</p>
	<?php
	$va_history         = Import_History::all( $last_run['source'] );
	$va_history_heading = false;
	include VIREO_DIR . 'templates/admin/import-history.php';
	?>
	<p class="description">
		<?php esc_html_e( 'It\'s part of your Vireo Analytics reports now.', 'vireo-analytics' ); ?>
	</p>
	<div class="va-import-actions">
		<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=vireo-analytics' ) ); ?>">
			<?php esc_html_e( 'View your reports', 'vireo-analytics' ); ?>
		</a>
		<?php if ( $plugin_active ) : ?>
			<a class="button" href="<?php echo esc_url( admin_url( 'plugins.php' ) ); ?>">
				<?php esc_html_e( 'Go to Plugins', 'vireo-analytics' ); ?>
			</a>
		<?php endif; ?>
	</div>
</div>
