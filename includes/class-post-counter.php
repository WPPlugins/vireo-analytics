<?php
/**
 * The view count a post shows to visitors: appended to the content for the
 * post types picked in Settings, and shifted by a per-post offset.
 *
 * The offset changes what a visitor reads and nothing else. Reports, the REST
 * API, abilities and exports read the stored numbers.
 */

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class Post_Counter {

	public const META_KEY = '_vireo_count_offset';

	private const NONCE_ACTION = 'vireo_count_offset';
	private const NONCE_FIELD  = 'vireo_count_offset_nonce';
	private const LIMIT        = 1000000000;

	public static function boot(): void {
		add_filter( 'the_content', [ self::class, 'append' ], 20 );
		add_action( 'add_meta_boxes', [ self::class, 'add_meta_box' ] );
		add_action( 'save_post', [ self::class, 'save_offset' ] );
	}

	/**
	 * Shown count: the stored count plus the offset, never below zero.
	 */
	public static function apply_offset( int $count, int $offset ): int {
		return max( 0, $count + $offset );
	}

	/**
	 * @param mixed $value
	 */
	public static function sanitize_offset( $value ): int {
		if ( is_string( $value ) ) {
			$value = trim( $value );
		}
		if ( ! is_numeric( $value ) ) {
			return 0;
		}
		return max( -self::LIMIT, min( self::LIMIT, (int) $value ) );
	}

	/**
	 * Post types ticked for the automatic counter, kept to the public ones.
	 *
	 * @param mixed                $raw
	 * @param array<int,string>    $public_types
	 * @return array<int,string>
	 */
	public static function sanitize_types( $raw, array $public_types ): array {
		if ( ! is_array( $raw ) ) {
			return [];
		}
		$types = [];
		foreach ( $raw as $type ) {
			if ( is_string( $type ) && in_array( $type, $public_types, true ) ) {
				$types[ $type ] = $type;
			}
		}
		return array_values( $types );
	}

	/**
	 * Whether the automatic counter goes under this content. Needs the public
	 * counters switch, a ticked post type and a single post's main content.
	 *
	 * @param array<string,mixed> $settings
	 */
	public static function should_append( array $settings, string $post_type, bool $in_main_post, string $content ): bool {
		if ( empty( $settings['public_counters'] ) || ! $in_main_post ) {
			return false;
		}
		$types = $settings['auto_counter_types'] ?? [];
		if ( ! is_array( $types ) || ! in_array( $post_type, $types, true ) ) {
			return false;
		}
		// A counter the author placed by hand stays the only one.
		return false === strpos( $content, 'vireo-views' ) && false === strpos( $content, '[vireo_views' );
	}

	public static function offset_for( int $post_id ): int {
		return self::sanitize_offset( get_post_meta( $post_id, self::META_KEY, true ) );
	}

	/**
	 * @param string $content
	 */
	public static function append( $content ): string {
		$content = (string) $content;
		$post    = get_post();
		if ( ! $post instanceof \WP_Post ) {
			return $content;
		}
		$in_main_post = is_singular() && is_main_query() && in_the_loop() && (int) get_queried_object_id() === (int) $post->ID;
		if ( ! self::should_append( vireo_get_settings(), $post->post_type, $in_main_post, $content ) ) {
			return $content;
		}
		if ( ! Popular_Posts::can_show_views( (int) $post->ID ) ) {
			return $content;
		}
		$count = self::apply_offset( Popular_Posts::counter( 'post', (string) $post->ID, null, 'pageviews' ), self::offset_for( (int) $post->ID ) );
		return $content . '<p class="vireo-views">' . esc_html( Popular_Posts::views_label( $count ) ) . '</p>';
	}

	/**
	 * @param string $post_type
	 */
	public static function add_meta_box( $post_type ): void {
		$post_type = (string) $post_type;
		$object    = get_post_type_object( $post_type );
		if ( ! $object || empty( $object->public ) || 'attachment' === $post_type ) {
			return;
		}
		add_meta_box( 'vireo_count_offset', __( 'View count', 'vireo-analytics' ), [ self::class, 'render_meta_box' ], $post_type, 'side', 'low' );
	}

	public static function render_meta_box( \WP_Post $post ): void {
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		?>
		<p>
			<label for="vireo_count_offset"><?php esc_html_e( 'Add to the displayed count', 'vireo-analytics' ); ?></label>
			<input type="number" class="widefat" id="vireo_count_offset" name="vireo_count_offset" step="1" value="<?php echo esc_attr( (string) self::offset_for( (int) $post->ID ) ); ?>" />
		</p>
		<p class="description"><?php esc_html_e( 'Shown to visitors with the count on this post. Reports and exports use the recorded numbers.', 'vireo-analytics' ); ?></p>
		<?php
	}

	/**
	 * @param int|string $post_id
	 */
	public static function save_offset( $post_id ): void {
		$post_id = (int) $post_id;
		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST[ self::NONCE_FIELD ] ) ), self::NONCE_ACTION ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$offset = self::sanitize_offset( isset( $_POST['vireo_count_offset'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['vireo_count_offset'] ) ) : 0 );
		if ( 0 === $offset ) {
			delete_post_meta( $post_id, self::META_KEY );
			return;
		}
		update_post_meta( $post_id, self::META_KEY, $offset );
	}
}
