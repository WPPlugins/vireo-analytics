<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * The visitor opt-out: a block and a shortcode that print a checkbox.
 *
 * The choice lives in the visitor's browser, in one localStorage flag that
 * tracker.js and vitals.js read before every beacon. Vireo sets no cookie.
 * The markup carries nothing about the visitor and ships hidden, so a cached
 * page is right for everyone; assets/js/opt-out.js reveals it and reads the
 * state in the browser.
 */
final class Opt_Out {

	public const SHORTCODE = 'vireo_opt_out';
	public const SCRIPT    = 'vireo-opt-out';

	private const IN_USE_TRANSIENT = 'vireo_opt_out_in_use';

	public static function boot(): void {
		add_action( 'init', [ self::class, 'register' ] );
		add_action( 'save_post', [ self::class, 'forget_in_use' ] );
		add_action( 'deleted_post', [ self::class, 'forget_in_use' ] );
		add_action( 'update_option_widget_block', [ self::class, 'forget_in_use' ] );
		add_action( 'update_option_widget_text', [ self::class, 'forget_in_use' ] );
	}

	public static function register(): void {
		wp_register_script( self::SCRIPT, VIREO_URL . 'assets/js/opt-out.js', [], VIREO_VERSION, true );

		register_block_type(
			VIREO_DIR . 'blocks/opt-out',
			[ 'render_callback' => [ self::class, 'render_block' ] ]
		);
		wp_set_script_translations( 'vireo-opt-out-editor-script', 'vireo-analytics', VIREO_DIR . 'languages' );

		add_shortcode( self::SHORTCODE, [ self::class, 'shortcode' ] );
	}

	public static function default_label(): string {
		return __( 'Don\'t count my visits to this site', 'vireo-analytics' );
	}

	/**
	 * @param array<string,mixed> $attributes
	 */
	public static function render_block( array $attributes = [] ): string {
		return self::render( (string) ( $attributes['label'] ?? '' ), get_block_wrapper_attributes() );
	}

	/**
	 * @param array<string,string>|string $atts
	 */
	public static function shortcode( $atts = [] ): string {
		$atts = shortcode_atts( [ 'label' => '' ], (array) $atts, self::SHORTCODE );
		return self::render( (string) $atts['label'], 'class="wp-block-vireo-opt-out"' );
	}

	/**
	 * @param string $wrapper_attributes Escaped attribute string for the wrapper.
	 */
	public static function render( string $label, string $wrapper_attributes ): string {
		$label = trim( wp_strip_all_tags( $label ) );
		if ( '' === $label ) {
			$label = self::default_label();
		}

		wp_enqueue_script( self::SCRIPT );

		return sprintf(
			'<div %1$s data-vireo-opt-out data-in="%2$s" data-out="%3$s" data-error="%4$s" hidden>'
			. '<label><input type="checkbox"> <span>%5$s</span></label>'
			. '<p data-vireo-opt-out-status role="status"></p>'
			. '</div>',
			$wrapper_attributes, // Built by get_block_wrapper_attributes() or fixed above.
			esc_attr__( 'Your visits to this site are counted.', 'vireo-analytics' ),
			esc_attr__( 'Your visits to this site are not counted.', 'vireo-analytics' ),
			esc_attr__( 'This browser could not save your choice.', 'vireo-analytics' ),
			esc_html( $label )
		);
	}

	/**
	 * Is the opt-out placed anywhere on the site? Decides whether the suggested
	 * privacy text mentions it. Checked in content, block widgets and text
	 * widgets, and remembered until a post or widget is saved.
	 */
	public static function in_use(): bool {
		$cached = get_transient( self::IN_USE_TRANSIENT );
		if ( false !== $cached ) {
			return (bool) apply_filters( 'vireo_opt_out_in_use', '1' === $cached );
		}

		global $wpdb;
		$found = null !== $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_status IN ('publish','private') AND post_type NOT IN ('revision','nav_menu_item') AND (post_content LIKE %s OR post_content LIKE %s) LIMIT 1",
				'%' . $wpdb->esc_like( 'wp:vireo/opt-out' ) . '%',
				'%' . $wpdb->esc_like( '[' . self::SHORTCODE ) . '%'
			)
		);
		if ( ! $found ) {
			$widgets = maybe_serialize( [ get_option( 'widget_block', [] ), get_option( 'widget_text', [] ) ] );
			$found   = false !== strpos( $widgets, 'wp:vireo/opt-out' ) || false !== strpos( $widgets, '[' . self::SHORTCODE );
		}

		set_transient( self::IN_USE_TRANSIENT, $found ? '1' : '0', 12 * HOUR_IN_SECONDS );
		return (bool) apply_filters( 'vireo_opt_out_in_use', $found );
	}

	public static function forget_in_use(): void {
		delete_transient( self::IN_USE_TRANSIENT );
	}
}
