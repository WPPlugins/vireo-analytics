<?php
/**
 * What came of "Undo this import", shown at the top of the source's screen
 * after the redirect. Whitelisted states only, so a crafted link can't put
 * words on the screen.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime.

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which notice to show; whitelisted below
$va_undo_state = isset( $_GET['vireo_undo'] ) ? sanitize_key( wp_unslash( (string) $_GET['vireo_undo'] ) ) : '';
?>
<?php if ( 'done' === $va_undo_state ) : ?>
	<div class="notice notice-success"><p><?php esc_html_e( 'Import undone. Its figures are out of your reports, and its days can be imported again.', 'vireo-analytics' ); ?></p></div>
<?php elseif ( 'unconfirmed' === $va_undo_state ) : ?>
	<div class="notice notice-error"><p><?php esc_html_e( 'Tick the box beside "Undo this import" to confirm, then try again. Your reports are as they were.', 'vireo-analytics' ); ?></p></div>
<?php elseif ( 'failed' === $va_undo_state ) : ?>
	<div class="notice notice-error"><p><?php esc_html_e( 'The database stopped the undo part way, so none of it was applied. Your reports are as they were; try again.', 'vireo-analytics' ); ?></p></div>
<?php elseif ( 'gone' === $va_undo_state ) : ?>
	<div class="notice notice-warning"><p><?php esc_html_e( 'That import is already out of the list. Your reports are as they were.', 'vireo-analytics' ); ?></p></div>
<?php endif; ?>
