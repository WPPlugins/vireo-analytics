<?php
/**
 * Dashboard — 404 errors.
 *
 * Two reports, not one. A 404 reached from one of your own pages is a broken
 * link you can go and fix, and the referring page is where the fix goes.
 * Everything else is the internet knocking: someone else's stale link, or far
 * more often a vulnerability scanner walking a wordlist. Mixed together, the
 * handful of actionable rows are buried under thousands of probes.
 *
 * Locals: $rows (flat list, used when the split isn't available)
 *         $prior_by_path (array<string, int> keyed by path)
 *         $broken_links (rows with an internal referrer)
 *         $probe_rows (rows without one)
 *         $split_404 (bool — false on installs predating the internal_ref column)
 */

defined( 'ABSPATH' ) || exit;


// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime, not true globals.
use VireoAnalytics\Dashboard;
use VireoAnalytics\Redirects_404;
use VireoAnalytics\Sites;

$broken_links = isset( $broken_links ) ? (array) $broken_links : [];
$probe_rows   = isset( $probe_rows ) ? (array) $probe_rows : [];
$split_404    = ! empty( $split_404 );

// Redirects change this site, so they are offered only on the site's own data
// and only to people who can change settings. Everyone who can see the report
// sees which paths are already fixed.
$va_own_site    = ! Sites::is_connected();
$va_redirects   = $va_own_site ? Redirects_404::all() : [];
$va_can_fix     = $va_own_site && current_user_can( 'manage_options' );
$va_engine      = $va_can_fix ? Redirects_404::engine() : '';
$va_nonce       = $va_can_fix ? wp_create_nonce( Redirects_404::NONCE ) : '';
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag set by our own redirect after a POST that was nonce-checked
$va_notice      = isset( $_GET[ Redirects_404::NOTICE_ARG ] ) ? sanitize_key( wp_unslash( (string) $_GET[ Redirects_404::NOTICE_ARG ] ) ) : '';
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- as above
$va_notice_code = isset( $_GET['vireo_redirect_code'] ) ? sanitize_key( wp_unslash( (string) $_GET['vireo_redirect_code'] ) ) : '';

// One cell per row: the fixed marker, or the Redirect action.
$va_redirect_cell = static function ( string $path ) use ( $va_redirects, $va_can_fix, $va_engine, $va_nonce ): void {
	$done = $va_redirects[ Redirects_404::key( $path ) ] ?? null;
	if ( null !== $done ) {
		?>
		<span class="va-redirect-fixed" title="<?php echo esc_attr( $done['to'] ); ?>"><?php esc_html_e( 'Fixed', 'vireo-analytics' ); ?></span>
		<?php
		return;
	}
	if ( ! $va_can_fix ) {
		return;
	}
	?>
	<details class="va-redirect">
		<summary><?php esc_html_e( 'Redirect', 'vireo-analytics' ); ?></summary>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( Redirects_404::ACTION_ADD ); ?>">
			<input type="hidden" name="path" value="<?php echo esc_attr( $path ); ?>">
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $va_nonce ); ?>">
			<label>
				<span class="screen-reader-text"><?php esc_html_e( 'Send visitors to', 'vireo-analytics' ); ?></span>
				<input type="text" name="target" list="va-redirect-suggestions" data-va-redirect-target required
					placeholder="<?php esc_attr_e( 'Search a page or type /new-page/', 'vireo-analytics' ); ?>" autocomplete="off">
			</label>
			<button type="submit" class="button"><?php esc_html_e( 'Redirect', 'vireo-analytics' ); ?></button>
			<span class="va-muted">
				<?php
				printf(
					/* translators: %s: name of the plugin that stores the redirect */
					esc_html__( 'Permanent (301). Saved in %s.', 'vireo-analytics' ),
					esc_html( Redirects_404::engine_label( $va_engine ) )
				);
				?>
			</span>
		</form>
	</details>
	<?php
};
?>
<div class="va-card va-table-card">
	<h2 class="va-card-title"><?php esc_html_e( 'Broken links', 'vireo-analytics' ); ?></h2>

	<?php if ( 'created' === $va_notice ) : ?>
		<div class="notice notice-success inline"><p><?php esc_html_e( 'Redirect created. That link is fixed.', 'vireo-analytics' ); ?></p></div>
	<?php elseif ( 'removed' === $va_notice ) : ?>
		<div class="notice notice-success inline"><p><?php esc_html_e( 'Redirect removed.', 'vireo-analytics' ); ?></p></div>
	<?php elseif ( 'error' === $va_notice ) : ?>
		<div class="notice notice-error inline"><p><?php echo esc_html( Redirects_404::error_text( $va_notice_code ) ); ?></p></div>
	<?php endif; ?>

	<?php if ( $va_can_fix ) : ?>
		<datalist id="va-redirect-suggestions"></datalist>
	<?php endif; ?>

	<?php if ( ! $split_404 ) : ?>

		<?php if ( empty( $rows ) ) : ?>
			<div class="va-empty va-empty-inline">
				<div class="va-empty-title"><?php esc_html_e( 'No 404 errors in this period', 'vireo-analytics' ); ?></div>
				<div class="va-empty-sub"><?php esc_html_e( 'Broken links and missing pages hit by visitors will appear here.', 'vireo-analytics' ); ?></div>
			</div>
		<?php else : ?>
			<table class="va-table va-table-fix">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Path', 'vireo-analytics' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Top referring site', 'vireo-analytics' ); ?></th>
						<th scope="col" class="va-num"><?php esc_html_e( 'Hits', 'vireo-analytics' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Fix', 'vireo-analytics' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $rows as $row ) :
						$path     = (string) $row->path;
						$hits     = (int) $row->hits;
						$referrer = isset( $row->top_referrer ) ? (string) $row->top_referrer : '';
						$prior    = isset( $prior_by_path[ $path ] ) ? (int) $prior_by_path[ $path ] : 0;
						// Rise in 404 hits is BAD, so direction = up_bad.
						$chip     = Dashboard::delta_chip( $hits - $prior, $prior, 'up_bad', $va_prior_cover ?? null );
					?>
						<tr>
							<td>
								<span title="<?php echo esc_attr( $path ); ?>"><?php echo esc_html( vireo_display_path( $path ) ); ?></span>
							</td>
							<td>
								<?php if ( '' !== $referrer ) : ?>
									<span title="<?php echo esc_attr( $referrer ); ?>"><?php echo esc_html( $referrer ); ?></span>
								<?php else : ?>
									<span class="va-muted">&mdash;</span>
								<?php endif; ?>
							</td>
							<td class="va-num">
								<?php echo esc_html( number_format_i18n( $hits ) ); ?>
								<?php if ( '' !== $chip ) { echo ' ' . wp_kses_post( $chip ); } ?>
							</td>
							<td><?php $va_redirect_cell( $path ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

	<?php else : ?>

		<?php if ( empty( $broken_links ) ) : ?>
			<div class="va-empty va-empty-inline">
				<div class="va-empty-title"><?php esc_html_e( 'No broken links', 'vireo-analytics' ); ?></div>
				<div class="va-empty-sub">
					<?php esc_html_e( 'Nothing on your site links to a page that is missing.', 'vireo-analytics' ); ?>
				</div>
			</div>
		<?php else : ?>
			<table class="va-table va-table-fix">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Missing page', 'vireo-analytics' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Linked from', 'vireo-analytics' ); ?></th>
						<th scope="col" class="va-num"><?php esc_html_e( 'Hits', 'vireo-analytics' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Fix', 'vireo-analytics' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $broken_links as $row ) :
						$path   = (string) $row->path;
						$hits   = (int) $row->hits;
						$from   = isset( $row->linked_from ) ? (string) $row->linked_from : '';
						$others = isset( $row->linking_pages ) ? max( 0, (int) $row->linking_pages - 1 ) : 0;
					?>
						<tr>
							<td>
								<span title="<?php echo esc_attr( $path ); ?>"><?php echo esc_html( vireo_display_path( $path ) ); ?></span>
							</td>
							<td>
								<?php if ( '' !== $from ) : ?>
									<a href="<?php echo esc_url( home_url( $from ) ); ?>" title="<?php echo esc_attr( $from ); ?>"><?php echo esc_html( $from ); ?></a>
									<?php if ( $others > 0 ) : ?>
										<span class="va-muted">
											<?php
											printf(
												/* translators: %s: number of additional pages linking to the missing page */
												esc_html( _n( '+%s more page', '+%s more pages', $others, 'vireo-analytics' ) ),
												esc_html( number_format_i18n( $others ) )
											);
											?>
										</span>
									<?php endif; ?>
								<?php else : ?>
									<span class="va-muted">&mdash;</span>
								<?php endif; ?>
							</td>
							<td class="va-num"><?php echo esc_html( number_format_i18n( $hits ) ); ?></td>
							<td><?php $va_redirect_cell( $path ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<?php if ( ! empty( $probe_rows ) ) : ?>
			<h3 class="va-card-title" style="margin-top:1.5em;"><?php esc_html_e( 'Requests from elsewhere', 'vireo-analytics' ); ?></h3>
			<table class="va-table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Path', 'vireo-analytics' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Came from', 'vireo-analytics' ); ?></th>
						<th scope="col" class="va-num"><?php esc_html_e( 'Hits', 'vireo-analytics' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $probe_rows as $row ) :
						$path     = (string) $row->path;
						$hits     = (int) $row->hits;
						$referrer = isset( $row->top_referrer ) ? (string) $row->top_referrer : '';
					?>
						<tr>
							<td>
								<span title="<?php echo esc_attr( $path ); ?>"><?php echo esc_html( vireo_display_path( $path ) ); ?></span>
							</td>
							<td>
								<?php if ( '' !== $referrer ) : ?>
									<span title="<?php echo esc_attr( $referrer ); ?>"><?php echo esc_html( $referrer ); ?></span>
								<?php else : ?>
									<span class="va-muted"><?php esc_html_e( 'direct or unknown', 'vireo-analytics' ); ?></span>
								<?php endif; ?>
							</td>
							<td class="va-num"><?php echo esc_html( number_format_i18n( $hits ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

	<?php endif; ?>

	<?php if ( ! empty( $va_redirects ) ) : ?>
		<h3 class="va-card-title" style="margin-top:1.5em;"><?php esc_html_e( 'Redirects from this report', 'vireo-analytics' ); ?></h3>
		<table class="va-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'From', 'vireo-analytics' ); ?></th>
					<th scope="col"><?php esc_html_e( 'To', 'vireo-analytics' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Saved in', 'vireo-analytics' ); ?></th>
					<th scope="col"></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $va_redirects as $va_from => $va_redirect ) : ?>
					<tr>
						<td><span title="<?php echo esc_attr( (string) $va_from ); ?>"><?php echo esc_html( (string) $va_from ); ?></span></td>
						<td><a href="<?php echo esc_url( Redirects_404::origin() . $va_redirect['to'] ); ?>"><?php echo esc_html( $va_redirect['to'] ); ?></a></td>
						<td><?php echo esc_html( Redirects_404::engine_label( $va_redirect['via'] ) ); ?></td>
						<td>
							<?php if ( $va_can_fix && Redirects_404::BUILT_IN === $va_redirect['via'] ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<input type="hidden" name="action" value="<?php echo esc_attr( Redirects_404::ACTION_DELETE ); ?>">
									<input type="hidden" name="path" value="<?php echo esc_attr( (string) $va_from ); ?>">
									<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $va_nonce ); ?>">
									<button type="submit" class="button-link"><?php esc_html_e( 'Remove', 'vireo-analytics' ); ?></button>
								</form>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
</div>
