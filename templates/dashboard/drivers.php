<?php
/**
 * What changed: the answer to the question the hero row provokes.
 *
 * Channels first, each as before → after, with the hosts that moved inside
 * it one click away. Then the pages and the sources that moved, gainers and
 * losers in one list ranked by the size of the change, on one shared scale
 * per section, so +433 next to -795 reads as about half. Small movers fold
 * into one quiet line, a new post is listed as new rather than as a gain,
 * and a referrer whose visits show no engagement is mentioned only as hidden.
 *
 * Locals: $drivers (array from Drivers::get), $compare (bool), $va_period.
 */

defined( 'ABSPATH' ) || exit;


// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime.
use VireoAnalytics\Dashboard;
use VireoAnalytics\Referrer_Icons;

$va_d        = is_array( $drivers ?? null ) ? $drivers : [];
$va_channels = (array) ( $va_d['channels'] ?? [] );
$va_movers   = (array) ( $va_d['movers'] ?? [ 'pages' => [], 'sources' => [] ] );
$va_folded   = (array) ( $va_d['folded'] ?? [] );
$va_new      = (array) ( $va_d['new_pages'] ?? [] );
$va_junk     = (int) ( $va_d['hidden_junk'] ?? 0 );
$va_health   = (array) ( $va_d['health'] ?? [] );
$va_head     = (string) ( $va_d['headline'] ?? '' );
$va_detail   = (string) ( $va_d['detail'] ?? '' );
$va_mix      = (string) ( $va_d['mix'] ?? '' );

$va_has_pages   = ! empty( $va_movers['pages'] ) || ! empty( $va_new );
$va_has_sources = ! empty( $va_movers['sources'] );
$va_has_body    = [] !== $va_channels || $va_has_pages || $va_has_sources || $va_junk > 0;

// Nothing moved and nothing is broken: don't render an empty card telling the
// user we have nothing to say.
if ( '' === $va_head && ! $va_has_body && empty( $va_health ) ) {
	return;
}

// "(−24%)": the change as a signed percent of the before figure.
$va_change = static function ( int $before, int $after ): string {
	$delta = $after - $before;
	if ( $before <= 0 ) {
		return '<span class="va-change va-change-new">' . esc_html__( 'new', 'vireo-analytics' ) . '</span>';
	}
	$pct = (int) round( $delta / $before * 100 );
	$cls = $delta > 0 ? 'va-change-up' : ( $delta < 0 ? 'va-change-down' : 'va-change-flat' );
	return '<span class="va-change ' . esc_attr( $cls ) . '">' . esc_html( ( $pct > 0 ? '+' : ( $pct < 0 ? '−' : '' ) ) . abs( $pct ) . '%' ) . '</span>';
};
// "4,210 → 3,190".
$va_arrow = static function ( int $before, int $after ): string {
	return '<span class="va-before-after"><span class="va-ba-before">' . esc_html( number_format_i18n( $before ) ) . '</span><span class="va-ba-arrow" aria-hidden="true">→</span><span class="va-ba-after">' . esc_html( number_format_i18n( $after ) ) . '</span></span>';
};

// One mover row: label, a diverging bar centred on zero against the
// section's largest change, before → after and the change.
$va_row = static function ( array $r, int $scale, bool $source = false ) use ( $va_change, $va_arrow ): void {
	$delta = (int) $r['delta'];
	$label = (string) $r['label'];
	$url   = (string) ( $r['url'] ?? '' );
	$pct   = $scale > 0 ? min( 100, (int) round( abs( $delta ) / $scale * 100 ) ) : 0;
	$icon  = $source ? Referrer_Icons::svg( (string) ( $r['host'] ?? '' ) ) : '';
	$note  = $source ? Referrer_Icons::description( (string) ( $r['host'] ?? '' ) ) : '';
	?>
	<li class="va-mover<?php echo $delta < 0 ? ' is-down' : ' is-up'; ?>">
		<span class="va-mover-label" title="<?php echo esc_attr( '' !== $note ? $note : $label ); ?>">
			<?php if ( '' !== $icon ) : ?><span class="va-mover-icon" aria-hidden="true"><?php echo $icon; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- bundled SVG ?></span><?php endif; ?>
			<?php if ( '' !== $url ) : ?>
				<a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $label ); ?></a>
			<?php else : ?>
				<?php echo esc_html( $label ); ?>
			<?php endif; ?>
		</span>
		<span class="va-mover-bar" aria-hidden="true"><span class="va-mover-fill" style="--va-w:<?php echo esc_attr( (string) max( 2, $pct ) ); ?>%"></span></span>
		<span class="va-mover-nums">
			<?php echo $va_arrow( (int) $r['before'], (int) $r['after'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above ?>
			<?php echo $va_change( (int) $r['before'], (int) $r['after'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above ?>
		</span>
	</li>
	<?php
};

$va_scale_of = static function ( array $rows ): int {
	$scale = 0;
	foreach ( $rows as $r ) {
		$scale = max( $scale, abs( (int) ( $r['delta'] ?? 0 ) ) );
	}
	return $scale;
};

$va_folded_line = static function ( array $fold, bool $source ): void {
	if ( empty( $fold['count'] ) ) {
		return;
	}
	$signed = ( (int) $fold['delta'] > 0 ? '+' : '' ) . number_format_i18n( (int) $fold['delta'] );
	echo '<p class="va-folded">' . esc_html(
		$source
			/* translators: 1: number of smaller sources, 2: their combined signed change */
			? sprintf( _n( '+ %1$s smaller source, %2$s combined', '+ %1$s smaller sources, %2$s combined', (int) $fold['count'], 'vireo-analytics' ), number_format_i18n( (int) $fold['count'] ), $signed )
			/* translators: 1: number of smaller pages, 2: their combined signed change */
			: sprintf( _n( '+ %1$s smaller page, %2$s combined', '+ %1$s smaller pages, %2$s combined', (int) $fold['count'], 'vireo-analytics' ), number_format_i18n( (int) $fold['count'] ), $signed )
	) . '</p>';
};
?>
<div class="va-card va-drivers">
	<?php echo Dashboard::card_title( __( 'What changed', 'vireo-analytics' ), $va_period ?? [ 'label' => '', 'title' => '', 'short' => '' ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside ?>

	<?php
	// The opening card already says the headline when it had one to say.
	$va_said_above = ! empty( $va_insight_promoted );
	?>
	<?php if ( '' !== $va_head && ! $va_said_above ) : ?>
		<p class="va-drivers-headline">
			<?php echo esc_html( $va_head ); ?>
			<?php if ( '' !== $va_detail ) : ?>
				<span class="va-drivers-detail"><?php echo esc_html( $va_detail ); ?></span>
			<?php endif; ?>
		</p>
	<?php endif; ?>

	<?php if ( [] !== $va_channels ) : ?>
		<ul class="va-channels">
			<?php foreach ( $va_channels as $va_ch ) : ?>
				<li class="va-channel">
					<?php if ( ! empty( $va_ch['hosts'] ) ) : ?>
						<details class="va-channel-details">
							<summary class="va-channel-row">
								<span class="va-channel-label"><?php echo esc_html( (string) $va_ch['label'] ); ?></span>
								<span class="va-channel-nums">
									<?php echo $va_arrow( (int) $va_ch['before'], (int) $va_ch['after'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above ?>
									<?php echo $va_change( (int) $va_ch['before'], (int) $va_ch['after'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above ?>
								</span>
							</summary>
							<ul class="va-channel-hosts">
								<?php foreach ( $va_ch['hosts'] as $va_h ) : ?>
									<li>
										<span class="va-mover-icon" aria-hidden="true"><?php echo Referrer_Icons::svg( (string) ( $va_h['host'] ?? '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- bundled SVG ?></span>
										<span class="va-channel-host" title="<?php echo esc_attr( (string) ( $va_h['host'] ?? '' ) ); ?>"><?php echo esc_html( (string) $va_h['label'] ); ?></span>
										<span class="va-channel-nums">
											<?php echo $va_arrow( (int) $va_h['before'], (int) $va_h['after'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above ?>
											<?php echo $va_change( (int) $va_h['before'], (int) $va_h['after'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above ?>
										</span>
									</li>
								<?php endforeach; ?>
							</ul>
						</details>
					<?php else : ?>
						<div class="va-channel-row va-channel-row-plain">
							<span class="va-channel-label"><?php echo esc_html( (string) $va_ch['label'] ); ?></span>
							<span class="va-channel-nums">
								<?php echo $va_arrow( (int) $va_ch['before'], (int) $va_ch['after'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above ?>
								<?php echo $va_change( (int) $va_ch['before'], (int) $va_ch['after'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above ?>
							</span>
						</div>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>

	<?php if ( ! $va_has_body ) : ?>
		<p class="va-drivers-none"><?php esc_html_e( 'Nothing changed much between these periods.', 'vireo-analytics' ); ?></p>
	<?php endif; ?>

	<?php if ( $va_has_pages || ! empty( $va_folded['pages']['count'] ) ) : ?>
		<div class="va-movers-group">
			<h3 class="va-movers-head"><?php esc_html_e( 'Pages', 'vireo-analytics' ); ?></h3>
			<?php if ( ! empty( $va_movers['pages'] ) ) : ?>
				<ul class="va-movers">
					<?php $va_scale = $va_scale_of( $va_movers['pages'] ); ?>
					<?php foreach ( $va_movers['pages'] as $va_r ) { $va_row( $va_r, $va_scale ); } ?>
				</ul>
			<?php elseif ( empty( $va_new ) ) : ?>
				<p class="va-drivers-none"><?php esc_html_e( 'No page changed much.', 'vireo-analytics' ); ?></p>
			<?php endif; ?>
			<?php if ( ! empty( $va_new ) ) : ?>
				<ul class="va-new-pages">
					<?php foreach ( $va_new as $va_n ) : ?>
						<li>
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: page title, 2: number of views */
									_n( 'New: %1$s, %2$s view', 'New: %1$s, %2$s views', (int) $va_n['after'], 'vireo-analytics' ),
									(string) $va_n['label'],
									number_format_i18n( (int) $va_n['after'] )
								)
							);
							?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php $va_folded_line( (array) ( $va_folded['pages'] ?? [] ), false ); ?>
		</div>
	<?php endif; ?>

	<?php if ( $va_has_sources || $va_junk > 0 || ! empty( $va_folded['sources']['count'] ) ) : ?>
		<div class="va-movers-group">
			<h3 class="va-movers-head"><?php esc_html_e( 'Sources', 'vireo-analytics' ); ?></h3>
			<?php if ( $va_has_sources ) : ?>
				<ul class="va-movers">
					<?php $va_scale = $va_scale_of( $va_movers['sources'] ); ?>
					<?php foreach ( $va_movers['sources'] as $va_r ) { $va_row( $va_r, $va_scale, true ); } ?>
				</ul>
			<?php else : ?>
				<p class="va-drivers-none"><?php esc_html_e( 'No source changed much.', 'vireo-analytics' ); ?></p>
			<?php endif; ?>
			<?php $va_folded_line( (array) ( $va_folded['sources'] ?? [] ), true ); ?>
			<?php if ( $va_junk > 0 ) : ?>
				<p class="va-folded">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: number of referrers hidden as suspected junk */
							_n( '%s suspected junk source hidden', '%s suspected junk sources hidden', $va_junk, 'vireo-analytics' ),
							number_format_i18n( $va_junk )
						)
					);
					?>
					<a href="#va-top-referrers"><?php esc_html_e( 'review', 'vireo-analytics' ); ?></a>
				</p>
			<?php endif; ?>
		</div>
	<?php endif; ?>

	<?php if ( '' !== $va_mix ) : ?>
		<p class="va-drivers-mix"><?php echo esc_html( $va_mix ); ?></p>
	<?php endif; ?>

	<?php if ( ! empty( $va_health ) ) : ?>
		<ul class="va-health-strip">
			<?php foreach ( $va_health as $va_h ) : ?>
				<li class="va-health-item va-health-<?php echo esc_attr( (string) $va_h['level'] ); ?>">
					<span class="va-health-icon" aria-hidden="true">&#9888;</span>
					<span class="va-health-text"><?php echo esc_html( (string) $va_h['text'] ); ?></span>
					<?php if ( ! empty( $va_h['url'] ) ) : ?>
						<a class="va-health-link" href="<?php echo esc_url( (string) $va_h['url'] ); ?>"><?php esc_html_e( 'Fix this', 'vireo-analytics' ); ?></a>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</div>
