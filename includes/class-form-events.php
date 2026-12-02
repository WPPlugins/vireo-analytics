<?php
/**
 * Form submissions that actually went through.
 *
 * The tracker's `form_submit` auto-event listens for the browser's submit
 * event, which fires before validation, so a form that bounced on a required
 * field counts the same as one that sent. Each form plugin has a server-side
 * hook that runs only once the submission has been accepted; these listen to
 * that and record a `form_success` event carrying the form's id and title,
 * nothing the visitor typed.
 *
 * Only the plugins that are active get a listener. Breakdance has no hook
 * for this, so it gets an action in its own "Actions after submission" list
 * instead, the same way Independent Analytics does it.
 */

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class Form_Events {

	public const EVENT = 'form_success';

	/**
	 * Which plugins are present, as slug => name. Checked on plugins_loaded,
	 * when every plugin's main file has run.
	 *
	 * @return array<string,string>
	 */
	public static function active(): array {
		$all = [
			'cf7'        => [ 'Contact Form 7', defined( 'WPCF7_VERSION' ) ],
			'wpforms'    => [ 'WPForms', defined( 'WPFORMS_VERSION' ) ],
			'gravity'    => [ 'Gravity Forms', class_exists( '\GFForms' ) ],
			'fluent'     => [ 'Fluent Forms', defined( 'FLUENTFORM' ) ],
			'elementor'  => [ 'Elementor Pro', defined( 'ELEMENTOR_PRO_VERSION' ) ],
			'breakdance' => [ 'Breakdance', defined( '__BREAKDANCE_VERSION' ) ],
			'ninja'      => [ 'Ninja Forms', class_exists( '\Ninja_Forms' ) ],
			'formidable' => [ 'Formidable Forms', class_exists( '\FrmAppHelper' ) ],
			'forminator' => [ 'Forminator', defined( 'FORMINATOR_VERSION' ) ],
			'jetpack'    => [ 'Jetpack Forms', class_exists( '\Automattic\Jetpack\Forms\ContactForm\Contact_Form' ) ],
			'sureforms'  => [ 'SureForms', defined( 'SRFM_VER' ) ],
			'kadence'    => [ 'Kadence Blocks', defined( 'KADENCE_BLOCKS_VERSION' ) ],
			'wsform'     => [ 'WS Form', defined( 'WS_FORM_VERSION' ) ],
			'mailpoet'   => [ 'MailPoet', defined( 'MAILPOET_VERSION' ) ],
			'fluentcrm'  => [ 'FluentCRM', defined( 'FLUENTCRM_PLUGIN_VERSION' ) ],
			'mc4wp'      => [ 'Mailchimp for WP', defined( 'MC4WP_VERSION' ) ],
		];

		$out = [];
		foreach ( $all as $slug => [ $name, $present ] ) {
			if ( $present ) {
				$out[ $slug ] = $name;
			}
		}
		return $out;
	}

	/**
	 * How each plugin marks its forms in the page, so the tracker's generic
	 * submit listener can leave those forms to the server-side hook.
	 *
	 * @return array<string,string>
	 */
	public static function selectors(): array {
		return [
			'cf7'        => '.wpcf7-form',
			'wpforms'    => '.wpforms-form',
			'gravity'    => 'form[id^="gform_"]',
			'fluent'     => '.frm-fluent-form',
			'elementor'  => '.elementor-form',
			'breakdance' => '.breakdance-form',
			'ninja'      => '.nf-form-cont',
			'formidable' => '.frm-show-form',
			'forminator' => '.forminator-custom-form',
			'jetpack'    => 'form.jetpack-contact-form__form',
			'sureforms'  => '.srfm-form',
			'kadence'    => '.kb-form, .kb-advanced-form',
			'wsform'     => '.wsf-form',
			'mailpoet'   => 'form.mailpoet_form',
			'mc4wp'      => '.mc4wp-form',
		];
	}

	/** Is this on at all? Default yes whenever one of the plugins is active. */
	public static function enabled(): bool {
		return [] !== self::active() && (bool) apply_filters( 'vireo_track_form_success', true );
	}

	public static function boot(): void {
		if ( ! self::enabled() ) {
			return;
		}
		$active = self::active();

		if ( isset( $active['cf7'] ) ) {
			add_action(
				'wpcf7_mail_sent',
				static function ( $form ): void {
					if ( is_object( $form ) && method_exists( $form, 'id' ) && method_exists( $form, 'title' ) ) {
						self::record( (int) $form->id(), (string) $form->title() );
					}
				}
			);
		}

		if ( isset( $active['wpforms'] ) ) {
			add_action(
				'wpforms_process_complete',
				static function ( $fields, $entry, $form_data ): void {
					$form_data = (array) $form_data;
					self::record( (int) ( $form_data['id'] ?? 0 ), (string) ( $form_data['settings']['form_title'] ?? '' ) );
				},
				10,
				3
			);
		}

		if ( isset( $active['gravity'] ) ) {
			add_action(
				'gform_after_submission',
				static function ( $entry, $form ): void {
					$form = (array) $form;
					self::record( (int) ( $form['id'] ?? 0 ), (string) ( $form['title'] ?? '' ) );
				},
				10,
				2
			);
		}

		if ( isset( $active['fluent'] ) ) {
			add_action(
				'fluentform/submission_inserted',
				static function ( $entry_id, $form_data, $form ): void {
					self::record( (int) ( $form->id ?? 0 ), (string) ( $form->title ?? '' ) );
				},
				10,
				3
			);
		}

		if ( isset( $active['elementor'] ) ) {
			add_action(
				'elementor_pro/forms/new_record',
				static function ( $record ): void {
					if ( ! is_object( $record ) || ! method_exists( $record, 'get_form_settings' ) ) {
						return;
					}
					// Elementor ids are short hex strings, not integers.
					self::record( (string) $record->get_form_settings( 'id' ), (string) $record->get_form_settings( 'form_name' ) );
				}
			);
		}

		if ( isset( $active['ninja'] ) ) {
			// Runs only after every field and action has passed; a failed
			// submission answers with its errors before reaching this.
			add_action(
				'ninja_forms_after_submission',
				static function ( $data ): void {
					$data = (array) $data;
					if ( ! empty( $data['settings']['is_preview'] ) ) {
						return;
					}
					self::record( (int) ( $data['form_id'] ?? 0 ), (string) ( $data['settings']['title'] ?? '' ) );
				}
			);
		}

		if ( isset( $active['formidable'] ) ) {
			add_action(
				'frm_after_create_entry',
				static function ( $entry_id, $form_id ): void {
					// Drafts and entries flagged as spam are saved too, and fire this hook.
					$entry = class_exists( '\FrmEntry' ) ? \FrmEntry::getOne( $entry_id ) : null;
					if ( ! is_object( $entry ) || 0 !== (int) $entry->is_draft ) {
						return;
					}
					self::record( (int) $form_id, (string) ( $entry->form_name ?? '' ) );
				},
				10,
				2
			);
		}

		if ( isset( $active['forminator'] ) ) {
			add_action(
				'forminator_form_after_save_entry',
				static function ( $form_id, $response ): void {
					// Fires for failed submissions too; spam and drafts use their own hook names.
					if ( ! is_array( $response ) || empty( $response['success'] ) ) {
						return;
					}
					// A preview from the form builder runs the same hook under its own ajax action.
					$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
					if ( 0 === strpos( $action, 'forminator_submit_preview_form_' ) ) {
						return;
					}
					$form = class_exists( '\Forminator_API' ) ? \Forminator_API::get_form( $form_id ) : null;
					self::record( (int) $form_id, is_object( $form ) ? (string) ( $form->name ?? '' ) : '' );
				},
				10,
				2
			);
		}

		if ( isset( $active['jetpack'] ) ) {
			add_action(
				'grunion_after_feedback_post_inserted',
				static function ( $post_id, $fields, $is_spam ): void {
					// Spam and blocklisted entries are saved too, under their own status.
					$entry = $is_spam ? null : get_post( (int) $post_id );
					if ( ! $entry instanceof \WP_Post || ! in_array( $entry->post_status, [ 'publish', 'jp-temp-feedback' ], true ) ) {
						return;
					}
					$parent = (int) $entry->post_parent;
					self::record( $parent, $parent > 0 ? (string) get_the_title( $parent ) : '' );
				},
				10,
				3
			);
		}

		if ( isset( $active['sureforms'] ) ) {
			add_action(
				'srfm_submission_accepted',
				static function ( $entry_id, $form_id ): void {
					self::record( (int) $form_id, (string) get_the_title( (int) $form_id ) );
				},
				10,
				2
			);
		}

		if ( isset( $active['kadence'] ) ) {
			// The classic form block passes its block id and the page it sits on.
			add_action(
				'kadence_blocks_form_submission',
				static function ( $form_args, $fields, $form_id, $post_id ): void {
					self::record( (string) $form_id, (string) get_the_title( (int) $post_id ) );
				},
				10,
				4
			);
			// The advanced form block is its own post.
			add_action(
				'kadence_blocks_advanced_form_submission',
				static function ( $form_args, $fields, $post_id ): void {
					self::record( (int) $post_id, (string) get_the_title( (int) $post_id ) );
				},
				10,
				3
			);
		}

		if ( isset( $active['wsform'] ) ) {
			add_action(
				'wsf_submit_post_complete',
				static function ( $submit ): void {
					// Fires for saved drafts and for submissions that failed validation too.
					if ( ! is_object( $submit ) || 'submit' !== ( $submit->post_mode ?? '' ) || ! empty( $submit->error_validation_actions ) ) {
						return;
					}
					$label = is_object( $submit->form_object ?? null ) ? (string) ( $submit->form_object->label ?? '' ) : '';
					self::record( (int) ( $submit->form_id ?? 0 ), $label );
				}
			);
		}

		if ( isset( $active['mailpoet'] ) ) {
			// Fires once the subscriber is stored and any confirmation email has gone.
			add_action(
				'mailpoet_subscription_after_subscribe',
				static function ( $subscriber, $data, $segment_ids, $form ): void {
					if ( ! is_object( $form ) || ! method_exists( $form, 'getId' ) ) {
						return;
					}
					self::record( (int) $form->getId(), method_exists( $form, 'getName' ) ? (string) $form->getName() : '' );
				},
				10,
				4
			);
		}

		if ( isset( $active['fluentcrm'] ) ) {
			add_action(
				'fluent_crm/contact_created',
				static function ( $contact ): void {
					if ( ! is_object( $contact ) || ! in_array( $contact->status ?? '', [ 'subscribed', 'pending' ], true ) ) {
						return;
					}
					// Fluent Forms submissions are already counted as form_success.
					if ( 'FluentForms' === ( $contact->source ?? '' ) ) {
						return;
					}
					// Imports, WP-CLI, cron and an administrator adding a contact are not sign-ups.
					if ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() || current_user_can( 'manage_options' ) ) {
						return;
					}
					self::record( '', 'FluentCRM subscription' );
				}
			);
		}

		if ( isset( $active['mc4wp'] ) ) {
			// Fires only when Mailchimp accepted the address, for new and updated subscribers alike.
			add_action(
				'mc4wp_form_subscribed',
				static function ( $form ): void {
					if ( ! is_object( $form ) ) {
						return;
					}
					self::record( (int) ( $form->ID ?? 0 ), (string) ( $form->name ?? '' ) );
				}
			);
		}

		if ( isset( $active['breakdance'] ) ) {
			add_action( 'init', [ self::class, 'register_breakdance_action' ] );
		}
	}

	/**
	 * Breakdance runs the actions a form has ticked once the submission has
	 * passed its checks. This adds "Vireo Analytics" to that list; the site
	 * owner ticks it on each form they want counted.
	 */
	public static function register_breakdance_action(): void {
		if ( ! function_exists( '\Breakdance\Forms\Actions\registerAction' ) || ! class_exists( '\Breakdance\Forms\Actions\Action' ) ) {
			return;
		}

		$action = new class() extends \Breakdance\Forms\Actions\Action {
			public static function name() {
				return 'Vireo Analytics';
			}

			public static function slug() {
				return 'vireo_form_success';
			}

			/**
			 * @param mixed $form
			 * @param mixed $settings
			 * @param mixed $extra
			 * @return array{type:string,message:string}
			 */
			public function run( $form, $settings, $extra ) {
				$extra    = (array) $extra;
				$settings = (array) $settings;
				Form_Events::record( (string) ( $extra['formId'] ?? '' ), (string) ( $settings['form']['form_name'] ?? '' ) );
				return [
					'type'    => 'success',
					'message' => 'Submission counted',
				];
			}
		};

		\Breakdance\Forms\Actions\registerAction( $action );
	}

	/**
	 * The event value: the form's id and title, clipped to the column. Titles
	 * are the site owner's own labels, so they carry nothing personal.
	 *
	 * @param int|string $id
	 */
	public static function value( $id, string $title ): string {
		$id    = trim( (string) $id );
		$title = trim( sanitize_text_field( wp_strip_all_tags( $title ) ) );

		$value = '' === $id ? $title : '#' . $id . ( '' === $title ? '' : ' ' . $title );
		return Collector::clip( $value, 100 );
	}

	/**
	 * The page the visitor submitted from. Most forms post to admin-ajax.php
	 * or a REST route, so the request path says nothing about the page; the
	 * excluded-paths rule is checked against the same-site Referer instead.
	 * Without one, a backend request path is left unchecked rather than
	 * matched against the default /wp-admin/* rule.
	 */
	private static function visitor_path(): string {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '';
		$from = isset( $_SERVER['HTTP_REFERER'] ) ? (string) wp_unslash( $_SERVER['HTTP_REFERER'] ) : '';
		if ( '' !== $from ) {
			$parts = wp_parse_url( $from );
			$home  = wp_parse_url( home_url(), PHP_URL_HOST );
			if ( is_array( $parts ) && ! empty( $home ) && isset( $parts['host'] ) && 0 === strcasecmp( (string) $parts['host'], (string) $home ) && ! empty( $parts['path'] ) ) {
				return sanitize_text_field( (string) $parts['path'] );
			}
		}
		if ( preg_match( '~/wp-(admin|login)(/|\.php)~', $uri ) ) {
			return '';
		}
		return $uri;
	}

	/**
	 * @param int|string $id
	 */
	public static function record( $id, string $title ): void {
		$value = self::value( $id, $title );
		if ( '' === $value || ! function_exists( 'vireo_track_event' ) ) {
			return;
		}

		// The same gate the beacon applies: a bot, an excluded address or an
		// excluded role testing the form does not count.
		$ua   = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$ip   = function_exists( 'vireo_get_client_ip' ) ? vireo_get_client_ip() : '';
		if ( function_exists( 'vireo_visitor_opted_out' ) && vireo_visitor_opted_out( $_SERVER ) ) {
			return;
		}
		if ( Bot_Filter::request_is_excluded( [ 'ua' => $ua, 'ip' => $ip, 'path' => self::visitor_path() ] ) ) {
			return;
		}

		vireo_track_event( self::EVENT, $value );

		/**
		 * A form submission was accepted and counted.
		 *
		 * @param string $value The event value: form id and title.
		 * @param string $id    The form plugin's id for the form.
		 * @param string $title The form's title, as the site owner named it.
		 */
		do_action( 'vireo_form_success', $value, trim( (string) $id ), $title );
	}
}
