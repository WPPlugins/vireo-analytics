<?php
/**
 * Top pages for the public view. Public_Dashboard::filter_pages has already
 * removed anything that is not a published post, the front page or a public
 * archive, so every row here may be named.
 *
 * Locals: $pages (rows from Dashboard::get_top_pages).
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime, not true globals.
use VireoAnalytics\Dashboard;
?>
<div class="va-card va-board">
	<h2 class="va-card-title"><?php esc_html_e( 'Top pages', 'vireo-analytics' ); ?></h2>
	<?php if ( empty( $pages ) ) : ?>
		<div class="va-empty va-empty-inline">
			<div class="va-empty-title"><?php esc_html_e( 'No pages tracked yet', 'vireo-analytics' ); ?></div>
		</div>
	<?php else : ?>
		<ul class="va-board-list">
			<?php foreach ( $pages as $row ) :
				$path    = (string) $row['path'];
				$post_id = (int) ( $row['post_id'] ?? 0 );
				// Rows are already limited to public pages; a post gets its title.
				$title   = $post_id > 0 ? (string) $row['title'] : $path;
				$url     = $post_id > 0 ? (string) $row['url'] : '';
				if ( '/' === $path && '/' === $title ) {
					$title = __( 'Home', 'vireo-analytics' );
				}
				$count = (int) $row['pageviews'];
			?>
				<li class="va-board-row">
					<span class="va-board-lead">
						<span class="va-board-label">
							<span class="va-board-label-main" title="<?php echo esc_attr( $title ); ?>">
								<?php if ( '' !== $url ) : ?>
									<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $title ); ?></a>
								<?php else : ?>
									<?php echo esc_html( $title ); ?>
								<?php endif; ?>
							</span>
							<?php if ( '' !== $path && $path !== $title ) : ?>
								<span class="va-board-label-sub" title="<?php echo esc_attr( $path ); ?>"><?php echo esc_html( $path ); ?></span>
							<?php endif; ?>
						</span>
					</span>
					<span class="va-board-tail">
						<span class="va-board-count" title="<?php echo esc_attr( number_format_i18n( $count ) ); ?>"><?php echo esc_html( Dashboard::abbrev( $count ) ); ?></span>
					</span>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</div>
