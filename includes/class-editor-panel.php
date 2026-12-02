<?php
/**
 * Stats panel in the block editor's document sidebar.
 *
 * The script is only enqueued for users who hold the analytics capability on
 * a post editing screen. The panel fetches the post's numbers from the
 * existing /stats/post and /stats/search-console REST routes when it is
 * opened; both run the same capability and post-visibility checks as the
 * dashboard.
 */

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class Editor_Panel {

	public const HANDLE = 'va-editor-panel';

	/** Days the panel covers. */
	public const DAYS = 30;

	private static ?self $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'enqueue_block_editor_assets', [ $this, 'enqueue' ] );
	}

	/**
	 * Does this editor screen get the panel? Post editing only, for a post
	 * type with a public page to count views on, and only for a user who may
	 * open the analytics dashboard.
	 */
	public static function applies( ?\WP_Screen $screen ): bool {
		if ( ! current_user_can( Installer::CAPABILITY ) ) {
			return false;
		}
		return $screen instanceof \WP_Screen
			&& 'post' === $screen->base
			&& is_post_type_viewable( $screen->post_type );
	}

	public function enqueue(): void {
		if ( ! self::applies( get_current_screen() ) ) {
			return;
		}

		$ver = (string) ( @filemtime( VIREO_DIR . 'assets/js/editor-panel.js' ) ?: VIREO_VERSION );
		wp_enqueue_script(
			self::HANDLE,
			VIREO_URL . 'assets/js/editor-panel.js',
			[ 'wp-plugins', 'wp-editor', 'wp-element', 'wp-components', 'wp-data', 'wp-api-fetch', 'wp-i18n' ],
			$ver,
			true
		);
		wp_set_script_translations( self::HANDLE, 'vireo-analytics', VIREO_DIR . 'languages' );

		wp_localize_script(
			self::HANDLE,
			'vireoEditorPanel',
			[
				'days'    => self::DAYS,
				'start'   => (string) Post_Columns::start_date( self::DAYS ),
				'end'     => vireo_bucket_date(),
				'postUrl' => admin_url( 'admin.php?page=vireo-analytics&view=post&post_id=' ),
			]
		);
	}
}
