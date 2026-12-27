<?php

abstract class WPF_Integrations_Base {

	/**
	 * The slug name for WP Fusion's module tracking.
	 *
	 * @since 1.0.0
	 * @var string $slug
	 */
	public $slug;

	/**
	 * The plugin name for WP Fusion's module tracking.
	 *
	 * @since 1.0.0
	 * @var string $name
	 */
	public $name;

	/**
	 * The link to the documentation on the WP Fusion website.
	 *
	 * @since 3.38.14
	 * @var string|bool $docs_url The URL.
	 */
	public $docs_url = false;

	public function __construct() {

		// Make the object globally available.

		if ( $this->slug ) {
			wp_fusion()->integrations->{$this->slug} = $this;
		}

		if ( $this->is_integration_active() ) {
			$this->init();
		}

		add_filter( 'wpf_compatibility_notices', array( $this, 'compatibility_notices' ) );
		add_filter( 'wpf_meta_field_groups', array( $this, 'add_meta_field_group' ) );
		add_filter( 'wpf_meta_fields', array( $this, 'add_meta_fields' ) );
	}

	/**
	 * Gets things started
	 *
	 * @access  public
	 * @since   1.0
	 * @return  void
	 */
	abstract protected function init();

	/**
	 * Adds compatibility notices.
	 *
	 * @since 3.44.6
	 *
	 * @param array $notices The notices.
	 */
	public function compatibility_notices( $notices ) {
		return $notices;
	}

	/**
	 * Adds a meta field group.
	 *
	 * @since 3.44.22
	 *
	 * @param array $field_groups The field groups.
	 */
	public function add_meta_field_group( $field_groups ) {
		return $field_groups;
	}

	/**
	 * Adds meta fields.
	 *
	 * @since 3.44.22
	 *
	 * @param array $meta_fields The meta fields.
	 */
	public function add_meta_fields( $meta_fields ) {
		return $meta_fields;
	}

	/**
	 * Keeps the integration's fields from being synced from a submitted form.
	 *
	 * Hook this to wpf_request_protected_fields when the fields are saved as they're loaded from the
	 * CRM, but aren't up to the user, like points. Changes made by the other plugin are still synced.
	 *
	 * @since 3.48.4
	 *
	 * @see WPF_User::filter_request_fields()
	 *
	 * @param string[] $fields The protected field keys.
	 * @return string[] The protected field keys.
	 */
	public function protect_request_fields( $fields ) {
		return array_merge( $fields, array_keys( $this->add_meta_fields( array() ) ) );
	}

	/**
	 * Map meta fields collected at registration / profile update to internal fields
	 *
	 * @access  public
	 * @since   3.0
	 * @return  array Meta Fields
	 */
	protected function map_meta_fields( $meta_fields, $field_map ) {

		foreach ( $field_map as $key => $field ) {

			if ( ! empty( $meta_fields[ $key ] ) && empty( $meta_fields[ $field ] ) ) {
				$meta_fields[ $field ] = $meta_fields[ $key ];
			}
		}

		return $meta_fields;
	}

	/**
	 * Checks if the integration is active.
	 *
	 * @since 3.42.6
	 *
	 * @return bool Is the integration active.
	 */
	public function is_integration_active() {

		if ( false === $this->docs_url ) {
			return true; // some integrations don't show up in the settings and can't be disabled.
		}

		$integrations = wpf_get_option( 'integrations', array() );

		if ( isset( $integrations[ $this->slug ] ) && false === $integrations[ $this->slug ] ) {
			return false;
		} else {
			return true;
		}
	}

	/**
	 * Gets the link that processes the WP Fusion actions for a record again.
	 *
	 * @since 3.48.4
	 *
	 * @param int    $object_id The order, subscription, or ticket ID.
	 * @param string $query_arg The query arg that triggers the action.
	 * @return string The URL. Not escaped.
	 */
	public function get_process_again_url( $object_id, $query_arg = 'order_action' ) {

		return add_query_arg(
			array(
				$query_arg  => 'wpf_process',
				'wpf_nonce' => wp_create_nonce( 'wpf_process_' . $object_id ),
			)
		);
	}

	/**
	 * Checks if the request came from a record's process again link.
	 *
	 * An expired or missing nonce is ignored and does not end the request, since
	 * this runs while the edit screen is being output.
	 *
	 * @since 3.48.4
	 *
	 * @param int    $object_id The order, subscription, or ticket ID.
	 * @param string $query_arg The query arg that triggers the action.
	 * @return bool Whether to process the actions again.
	 */
	public function is_process_again_request( $object_id, $query_arg = 'order_action' ) {

		if ( ! isset( $_GET[ $query_arg ], $_GET['wpf_nonce'] ) || 'wpf_process' !== $_GET[ $query_arg ] ) {
			return false;
		}

		return false !== wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['wpf_nonce'] ) ), 'wpf_process_' . $object_id );
	}

	/**
	 * Gets dynamic tags to be applied from update data
	 *
	 * @access  public
	 * @since   3.32.2
	 * @return  array Tags
	 */
	public function get_dynamic_tags( $update_data ) {

		$apply_tags = array();

		if ( ! wp_fusion()->crm->supports( 'add_tags' ) ) {
			return $apply_tags;
		}

		foreach ( $update_data as $key => $value ) {

			$crm_field = wp_fusion()->crm->get_crm_field( $key );

			if ( false === $crm_field ) {
				continue;
			}

			if ( false !== strpos( $crm_field, 'add_tag_' ) ) {

				if ( is_array( $value ) ) {

					$apply_tags = array_merge( $apply_tags, $value );

				} elseif ( ! empty( $value ) ) {

					$apply_tags[] = $value;

				}
			}
		}

		return $apply_tags;
	}

	/**
	 * Whether the current user can see WP Fusion's settings on posts.
	 *
	 * @since 3.48.4
	 *
	 * @return bool
	 */
	protected function can_see_wpf_post_settings() {
		return ! wpf_get_option( 'admin_permissions' ) || current_user_can( 'manage_options' );
	}

	/**
	 * Prints the nonce that save_wpf_post_settings() requires. Call this in the meta box.
	 *
	 * @since 3.48.4
	 */
	protected function wpf_post_settings_nonce_field() {
		wp_nonce_field( 'wpf_settings_' . $this->slug, 'wpf_settings_nonce_' . $this->slug, false );
	}

	/**
	 * Saves or clears the settings from this integration's meta box on a post.
	 *
	 * Other plugins also save posts from their public forms. Those requests don't have the
	 * nonce from the meta box, so they can't choose the tags or remove the saved ones.
	 *
	 * @since 3.48.4
	 *
	 * @param int    $post_id The post ID.
	 * @param string $key     The name of the posted settings, and of the meta key.
	 */
	protected function save_wpf_post_settings( $post_id, $key ) {

		$nonce = 'wpf_settings_nonce_' . $this->slug;

		if ( ! isset( $_POST[ $nonce ] ) || ! wp_verify_nonce( sanitize_key( $_POST[ $nonce ] ), 'wpf_settings_' . $this->slug ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) || ! $this->can_see_wpf_post_settings() ) {
			return;
		}

		if ( empty( $_POST[ $key ] ) ) {
			delete_post_meta( $post_id, $key );
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by sanitize_wpf_settings().
		update_post_meta( $post_id, $key, wp_slash( $this->sanitize_wpf_settings( wp_unslash( $_POST[ $key ] ) ) ) );
	}

	/**
	 * Sanitizes posted settings, where every array is a list of tags.
	 *
	 * @since 3.48.4
	 *
	 * @param mixed $posted The posted settings, without slashes.
	 * @return array The settings.
	 */
	protected function sanitize_wpf_settings( $posted ) {

		$settings = array();

		foreach ( (array) $posted as $id => $value ) {
			$settings[ sanitize_key( $id ) ] = is_array( $value ) ? array_values( wpf_clean_tags( $value ) ) : sanitize_text_field( $value );
		}

		return $settings;
	}

	/**
	 * Whether the request is the edit form of a term, by someone who can change its settings.
	 *
	 * Quick Edit, and other plugins that update a term, don't have the WP Fusion fields, so
	 * saving those requests would remove the settings.
	 *
	 * @since 3.48.4
	 *
	 * @param int $term_id The term ID.
	 * @return bool Whether the settings can be saved.
	 */
	protected function can_save_wpf_term_settings( $term_id ) {

		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['_wpnonce'] ), 'update-tag_' . $term_id ) ) {
			return false;
		}

		// The edit_term capability needs WordPress 4.7.
		$can_edit = current_user_can( 'edit_term', $term_id ) || current_user_can( get_taxonomy( get_term( $term_id )->taxonomy )->cap->edit_terms );

		return $can_edit && $this->can_see_wpf_post_settings();
	}

	/**
	 * Saves or clears the settings from this integration's fields on a term.
	 *
	 * @since 3.48.4
	 *
	 * @param int    $term_id The term ID.
	 * @param string $key     The name of the posted settings, and of the meta key.
	 */
	protected function save_wpf_term_settings( $term_id, $key ) {

		if ( ! $this->can_save_wpf_term_settings( $term_id ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked by can_save_wpf_term_settings().
		if ( empty( $_POST[ $key ] ) ) {
			delete_term_meta( $term_id, $key );
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by sanitize_wpf_settings().
		update_term_meta( $term_id, $key, wp_slash( $this->sanitize_wpf_settings( wp_unslash( $_POST[ $key ] ) ) ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Migrates tag IDs in this integration's storage.
	 *
	 * Override in integrations with complex or non-standard tag
	 * storage (JSON blobs, custom tables, etc.). The migration
	 * wizard calls this for every active integration.
	 *
	 * @since 3.47.8
	 *
	 * @param array $id_map Legacy-to-new tag ID mapping.
	 * @return int Number of settings updated.
	 */
	public function migrate_tag_ids( $id_map ) {
		return 0;
	}


	/**
	 * Handles signups from plugins which support guest registrations
	 *
	 * @since   3.26.6
	 * @since   3.48.4 Submitted roles and lists are removed. Use the filter to set the lists.
	 *
	 * @param string $email_address The email address of the contact.
	 * @param array  $update_data   The update data.
	 *
	 * @return string|bool Contact ID on success or false in case of error.
	 */
	public function guest_registration( $email_address, $update_data ) {

		$contact_id = wp_fusion()->crm->get_contact_id( $email_address );

		if ( is_wp_error( $contact_id ) ) {
			wpf_log( $contact_id->get_error_code(), 0, 'Error looking up contact ID for email address <strong>' . $email_address . '</strong>: ' . $contact_id->get_error_message() );
			return false;
		}

		$update_data = wp_fusion()->user->remove_role_fields( (array) $update_data, 0 );
		$update_data = apply_filters( "wpf_{$this->slug}_guest_registration_data", $update_data, $email_address, $contact_id );

		// Log whether we're creating or updating a contact, with edit link.
		if ( false !== $contact_id ) {
			$log_text = ' Updating existing contact #' . $contact_id . ': ';
		} else {
			$log_text = ' Creating new contact: ';
		}

		wpf_log( 'info', 0, $this->name . ' guest registration.' . $log_text, array( 'meta_array' => $update_data ) );

		if ( empty( $contact_id ) ) {

			$contact_id = wp_fusion()->crm->add_contact( $update_data );

			if ( ! is_wp_error( $contact_id ) ) {
				do_action( 'wpf_guest_contact_created', $contact_id, $email_address );
			}
		} else {

			wp_fusion()->crm->update_contact( $contact_id, $update_data );

			do_action( 'wpf_guest_contact_updated', $contact_id, $email_address );

		}

		if ( is_wp_error( $contact_id ) ) {

			wpf_log( $contact_id->get_error_code(), 0, 'Error adding contact: ' . $contact_id->get_error_message() );
			return false;

		}

		return $contact_id;
	}


	/**
	 * Returns a declarative description of where this integration stores tag IDs.
	 *
	 * Override in subclasses that have non-standard tag storage (e.g. Elementor
	 * JSON blobs, custom tables). The returned array is used by migration tooling
	 * and the future tag-report feature to locate and update tag references.
	 *
	 * The format mirrors the registry returned by
	 * WPF_Admin_Tag_Migration::get_postmeta_tag_keys() — an associative array of
	 * meta/option key → array of sub-keys that contain tag ID arrays.  Return an
	 * empty array when the integration relies entirely on standard postmeta/
	 * usermeta storage already covered by the generic migration engine.
	 *
	 * @since 3.47.8
	 *
	 * @return array<string, array<string>> Storage definitions.
	 */
	public function get_tag_settings() {
		return array();
	}


	/**
	 * Returns all tag IDs currently configured for this integration.
	 *
	 * Override in subclasses to provide an accurate list of every tag ID
	 * referenced by this integration across all of its settings. Used by the
	 * migration engine to build an ID-map and by the tag-report tool to give
	 * administrators a cross-plugin view of configured tags.
	 *
	 * @since 3.47.8
	 *
	 * @return array<int|string> Flat array of tag IDs (deduplicated).
	 */
	public function get_configured_tag_ids() {
		return array();
	}
}
