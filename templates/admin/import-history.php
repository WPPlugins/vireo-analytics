<?php
/**
 * Every import from one source, newest first, each with "Undo this import"
 * when its writes are in the ledger.
 *
 * Expected in scope:
 *   $va_history          array  Import_History entries for the source.
 *   $va_history_heading  ?bool  False to leave out the heading, under a title that already says it.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime.
use VireoAnalytics\Import_Controller;
use VireoAnalytics\Import_History;

if ( empty( $va_history ) ) {
	return;
}
?>
<div class="va-import-history">
	<?php if ( false !== ( $va_history_heading ?? true ) ) : ?>
		<p><strong><?php esc_html_e( 'Already imported', 'vireo-analytics' ); ?></strong></p>
	<?php endif; ?>
	<ul class="va-import-runs">
		<?php foreach ( $va_history as $va_run ) : ?>
			<li>
				<span class="va-import-run-summary"><?php echo esc_html( Import_History::summary( $va_run ) ); ?></span>
				<?php if ( Import_History::undoable( $va_run ) ) : ?>
					<details class="va-import-undo">
						<summary><?php esc_html_e( 'Undo this import', 'vireo-analytics' ); ?></summary>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="<?php echo esc_attr( Import_Controller::UNDO_ACTION ); ?>" />
							<input type="hidden" name="run" value="<?php echo esc_attr( $va_run['run'] ); ?>" />
							<?php wp_nonce_field( Import_Controller::UNDO_ACTION . '_' . $va_run['run'] ); ?>
							<p class="description">
								<?php esc_html_e( 'Takes out exactly what this import added. Vireo Analytics\' own counts and your other imports stay as they are, and these days can be imported again.', 'vireo-analytics' ); ?>
							</p>
							<label class="va-import-checkbox">
								<input type="checkbox" name="confirm_undo" value="1" required />
								<?php esc_html_e( 'Remove what this import added', 'vireo-analytics' ); ?>
							</label>
							<p>
								<button type="submit" class="button"><?php esc_html_e( 'Undo this import', 'vireo-analytics' ); ?></button>
							</p>
						</form>
					</details>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ul>
</div>
