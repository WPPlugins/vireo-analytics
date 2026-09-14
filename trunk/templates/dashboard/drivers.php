<?php
/**
 * Drivers of change — the answer to the question the hero row provokes.
 *
 * Locals: $drivers (array from Drivers::get), $compare (bool), $va_pro_active (bool).
 */

defined( 'ABSPATH' ) || exit;


// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime.
use VireoAnalytics\Dashboard;

$va_d       = is_array( $drivers ?? null ) ? $drivers : [];
$va_pages   = $va_d['pages'] ?? [ 'gained' => [], 'lost' => [] ];
$va_sources = $va_d['sources'] ?? [ 'gained' => [], 'lost' => [] ];
$va_health  = $va_d['health'] ?? [];
$va_head    = (string) ( $va_d['headline'] ?? '' );
$va_detail  = (string) ( $va_d['detail'] ?? '' );
$va_mix     = (string) ( $va_d['mix'] ?? '' );

$va_has_pages   = ! empty( $va_pages['gained'] ) || ! empty( $va_pages['lost'] );
$va_has_sources = ! empty( $va_sources['gained'] ) || ! empty( $va_sources['lost'] );

// Nothing moved and nothing is broken: don't render an empty card telling the
// user we have nothing to say.
if ( '' === $va_head && ! $va_has_pages && ! $va_has_sources && empty( $va_health ) ) {
	return;
}

$va_row = static function ( array $r, string $dir ): void {
	$delta = (int) $r['delta'];
	$label = (string) $r['label'];
	$url   = (string) ( $r['url'] ?? '' );
	?>
	<li class="va-driver-row">
		<span class="va-driver-label" title="<?php echo esc_attr( $label ); ?>">
			<?php if ( '' !== $url ) : ?>
				<a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $label ); ?></a>
			<?php else : ?>
				<?php echo esc_html( $label ); ?>
			<?php endif; ?>
		</span>
		<span class="va-driver-delta va-driver-<?php echo esc_attr( $dir ); ?>">
			<?php echo esc_html( ( $delta > 0 ? '+' : '' ) . number_format_i18n( $delta ) ); ?>
		</span>
	</li>
	<?php
};

// One labelled group (Pages or Sources) with its own gained/lost columns. Pages
// and sources are never mixed: they measure the same pageviews from two angles,
// so one merged list double-counts and confuses cause with effect.
$va_group = static function ( string $title, array $group ) use ( $va_row ): void {
	?>
	<div class="va-drivers-group">
		<h3 class="va-drivers-group-head"><?php echo esc_html( $title ); ?></h3>
		<div class="va-drivers-cols">
			<div class="va-drivers-col">
				<div class="va-drivers-col-head"><?php esc_html_e( 'Gained', 'vireo-analytics' ); ?></div>
				<?php if ( empty( $group['gained'] ) ) : ?>
					<div class="va-drivers-none"><?php esc_html_e( 'Nothing grew.', 'vireo-analytics' ); ?></div>
				<?php else : ?>
					<ul class="va-driver-list">
						<?php foreach ( $group['gained'] as $r ) { $va_row( $r, 'up' ); } ?>
					</ul>
				<?php endif; ?>
			</div>
			<div class="va-drivers-col">
				<div class="va-drivers-col-head"><?php esc_html_e( 'Lost', 'vireo-analytics' ); ?></div>
				<?php if ( empty( $group['lost'] ) ) : ?>
					<div class="va-drivers-none"><?php esc_html_e( 'Nothing fell.', 'vireo-analytics' ); ?></div>
				<?php else : ?>
					<ul class="va-driver-list">
						<?php foreach ( $group['lost'] as $r ) { $va_row( $r, 'down' ); } ?>
					</ul>
				<?php endif; ?>
			</div>
		</div>
	</div>
	<?php
};
?>
<div class="va-card va-drivers">
	<h2 class="va-card-title"><?php esc_html_e( 'What changed', 'vireo-analytics' ); ?></h2>

	<?php if ( '' !== $va_head ) : ?>
		<p class="va-drivers-headline">
			<?php echo esc_html( $va_head ); ?>
			<?php if ( '' !== $va_detail ) : ?>
				<span class="va-drivers-detail"><?php echo esc_html( $va_detail ); ?></span>
			<?php endif; ?>
		</p>
	<?php endif; ?>

	<?php
	if ( $va_has_pages ) {
		$va_group( __( 'Pages', 'vireo-analytics' ), $va_pages );
	}
	if ( $va_has_sources ) {
		$va_group( __( 'Sources', 'vireo-analytics' ), $va_sources );
	}
	?>

	<?php if ( '' !== $va_mix ) : ?>
		<p class="va-drivers-mix"><?php echo esc_html( $va_mix ); ?></p>
	<?php endif; ?>

	<?php
	/**
	 * Pro hooks its narrative in here, underneath the rows it summarises.
	 *
	 * Args: ( array $drivers ).
	 */
	do_action( 'vireo_drivers_after_rows', $va_d );
	?>

	<?php if ( ! empty( $va_health ) ) : ?>
		<ul class="va-health-strip">
			<?php foreach ( $va_health as $h ) : ?>
				<li class="va-health-item va-health-<?php echo esc_attr( (string) $h['level'] ); ?>">
					<span class="va-health-icon" aria-hidden="true">&#9888;</span>
					<span class="va-health-text"><?php echo esc_html( (string) $h['text'] ); ?></span>
					<?php if ( '' !== (string) ( $h['url'] ?? '' ) ) : ?>
						<a class="va-health-link" href="<?php echo esc_url( (string) $h['url'] ); ?>"><?php esc_html_e( 'Fix this', 'vireo-analytics' ); ?></a>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</div>
