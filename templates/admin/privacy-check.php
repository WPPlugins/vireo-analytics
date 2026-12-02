<?php
defined( 'ABSPATH' ) || exit;

use VireoAnalytics\Privacy_Check;
use VireoAnalytics\Settings;

$va_pc_context   = Privacy_Check::context();
$va_pc_rows      = Privacy_Check::rows( $settings, $va_pc_context );
$va_pc_statement = Privacy_Check::statement( $settings, $va_pc_context );
?>
<h2 class="va-section-title"><?php esc_html_e( 'Privacy check', 'vireo-analytics' ); ?></h2>
<p class="description"><?php esc_html_e( 'Read from this site\'s current settings each time the screen opens.', 'vireo-analytics' ); ?></p>
<table class="widefat striped va-privacy-check" role="presentation">
	<tbody>
	<?php foreach ( $va_pc_rows as $va_pc_row ) : ?>
		<tr>
			<td class="va-privacy-check__status">
				<strong><?php echo Privacy_Check::GOOD === $va_pc_row['status'] ? esc_html__( 'Good', 'vireo-analytics' ) : esc_html__( 'Worth a look', 'vireo-analytics' ); ?></strong>
			</td>
			<td>
				<strong><?php echo esc_html( $va_pc_row['label'] ); ?></strong><br />
				<?php echo esc_html( $va_pc_row['value'] ); ?>
				<?php foreach ( $va_pc_row['links'] as $va_pc_link ) : ?>
					<a class="va-privacy-check__link" href="<?php echo esc_url( Settings::url( $va_pc_link['tab'] ) . '#' . $va_pc_link['anchor'] ); ?>"><?php echo esc_html( $va_pc_link['label'] ); ?></a>
				<?php endforeach; ?>
			</td>
		</tr>
	<?php endforeach; ?>
	</tbody>
</table>

<h3><?php esc_html_e( 'What this site collects', 'vireo-analytics' ); ?></h3>
<p class="description"><?php esc_html_e( 'Written from the settings above. Copy it into your privacy policy.', 'vireo-analytics' ); ?></p>
<div class="va-copy-wrap">
	<pre id="va-privacy-statement" class="va-privacy-statement"><?php echo esc_html( $va_pc_statement ); ?></pre>
	<button type="button" class="button va-copy" data-va-copy="#va-privacy-statement"><?php esc_html_e( 'Copy', 'vireo-analytics' ); ?></button>
</div>
<p>
	<a class="va-privacy-check__link" href="<?php echo esc_url( admin_url( 'options-privacy.php?tab=policyguide' ) ); ?>"><?php esc_html_e( 'See the suggested privacy policy text', 'vireo-analytics' ); ?></a>
</p>
