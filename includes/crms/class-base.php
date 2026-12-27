<?php

class WPF_CRM_Base {

	/**
	 * Contains an array of installed CRMs and their details.
	 *
	 * @var available_crms
	 */

	public $available_crms = array();

	/**
	 * Contains the class object for the currently active CRM.
	 *
	 * @var crm
	 */
	public $crm = false;

	/**
	 * Contains the field mapping array between WordPress fields and their corresponding CRM fields
	 *
	 * @since 3.35.14
	 * @var contact_fields
	 */

	public $contact_fields = array();

	/**
	 * When WPF has created an email via a guest form submission or checkout, this allows
	 * us to pass it to tracking scripts in the footer.
	 *
	 * @since 3.41.0
	 * @var guest_email
	 */
	public $guest_email = '';

	/**
	 * Buffer for queued API calls.
	 *
	 * @since 3.39.6
	 * @var   buffer
	 */

	private $buffer = array();

	/**
	 * Constructs a new instance.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {

		$this->includes(); // load the integration classes.

		$this->init(); // initiate the CRM and set $this->crm.

		if ( $this->crm && method_exists( $this->crm, 'init' ) ) {
			add_action( 'init', array( $this->crm, 'init' ), 1 ); // 1 so it runs before other init actions, like Ultimate Member's account activation.
		}

		add_filter( 'wpf_configure_setting_crm', array( $this, 'configure_setting_crm' ) );
		add_filter( 'wpf_configure_setting_type_heading', array( $this, 'configure_setting_type_heading' ), 10, 3 );

		// Guest tracking.
		add_action( 'wpf_guest_contact_created', array( $this, 'set_guest_email' ), 10, 2 );
		add_action( 'wpf_guest_contact_updated', array( $this, 'set_guest_email' ), 10, 2 );

		// Default field value formatting.
		// 5 so it runs before wpf_format_field_value at priority 10 in the individual CRM integrations.
		add_filter( 'wpf_format_field_value', array( $this, 'format_field_value' ), 5, 4 );

		// AJAX CRM connection and sync.
		add_action( 'wp_ajax_wpf_sync', array( $this, 'ajax_sync' ) );

		// Process queued actions at PHP shutdown.
		add_action( 'shutdown', array( $this, 'shutdown' ), -1 );

		// Global transient error handler for all CRMs.
		// Priority 80 so it after before individual CRM handle_http_response methods (usually priority 50).
		add_filter( 'http_response', array( $this, 'handle_transient_errors_global' ), 80, 3 );

		// Load the field mapping into memory.
		$this->contact_fields = wpf_get_option( 'contact_fields', array() );
	}


	/**
	 * Passes get requests to the active CRM.
	 *
	 * @since  3.39.6
	 *
	 * @param  string $name   The parameter name.
	 * @return mixed The value.
	 */
	public function __get( $name ) {

		if ( is_object( $this->crm ) && property_exists( $this->crm, $name ) ) {
			return $this->crm->$name;
		} elseif ( 'object_type' === $name ) {
			return 'Contact'; // default in case it's not set.
		} elseif ( 'supports' === $name ) {
			return array();
		} else {
			return false;
		}
	}

	/**
	 * Passes set requests to the active CRM.
	 *
	 * @since 3.39.6
	 *
	 * @param <type> $key    The key.
	 * @param <type> $value  The value.
	 */
	public function __set( $key, $value ) {

		if ( is_object( $this->crm ) ) {
			$this->crm->{$key} = $value;
		}
	}

	/**
	 * Check for properties in the active CRM.
	 *
	 * @since  3.39.6
	 *
	 * @param  string $name   The parameter name.
	 * @return bool Whether or not it's set.
	 */
	public function __isset( $name ) {

		if ( is_object( $this->crm ) && property_exists( $this->crm, $name ) ) {
			return true;
		} else {
			return false;
		}
	}

	/**
	 * Handles calls to CRM methods and routes them to the API class.
	 *
	 * @since  3.39.6
	 *
	 * @param  string $method The method.
	 * @param  array  $args   The arguments.
	 * @return mixed  The API result or WP_Error if failed.
	 */
	public function __call( $method, $args ) {

		if ( 'init' === $method ) {
			return $this->init();
		}

		if ( ! $this->crm ) {
			return false; // not connected.
		}

		// Methods we can still call while in staging mode.
		$allowed_methods = array( 'connect', 'sync_tags', 'sync', 'sync_lists', 'sync_crm_fields' );

		if ( wpf_is_staging_mode() && ! in_array( $method, $allowed_methods, true ) ) {

			wpf_log(
				'notice',
				wpf_get_current_user_id(),
				'Staging mode enabled (' . get_site_url() . '). Method <code>' . $method . '</code>.',
				array(
					'source' => $this->crm->slug,
				)
			);

			if ( method_exists( 'WPF_Staging', $method ) ) {
				return call_user_func_array( array( 'WPF_Staging', $method ), $args );
			} else {
				return false;
			}
		}

		// Convert the meta field keys between WordPress fields and CRM fields, and apply formatting.

		if ( 'add_contact' === $method && ( ! isset( $args[1] ) || true === $args[1] ) ) {

			// Add contact.
			$args[0] = $this->map_meta_fields( $args[0] );
			$args[1] = false;

			if ( empty( $args[0] ) ) {
				return new WP_Error( 'error', 'Attempted to add contact with no fields enabled for sync.' );
			}
		} elseif ( 'update_contact' === $method && ( ! isset( $args[2] ) || true === $args[2] ) ) {

			// Update contact.
			$args[1] = $this->map_meta_fields( $args[1] );
			$args[2] = false;

			if ( empty( $args[1] ) ) {
				return false; // no enabled fields.
			}
		} elseif ( 'apply_tags' === $method || 'remove_tags' === $method ) {

			// Reindex the tags array in case any have been removed.
			$args[0] = array_values( $args[0] );

		}

		/**
		 * Allows filtering the API arguments before they are sent to the CRM.
		 *
		 * For example wpf_api_add_contact_args, wpf_api_update_contact_args,
		 * wpf_api_get_contact_id_args, etc.
		 *
		 * @since unknown
		 *
		 * @param array $args   The API arguments
		 */
		$args = apply_filters( 'wpf_api_' . $method . '_args', $args );

		/**
		 * Allows bypassing the API call, for example if a required dependency was deactivated.
		 *
		 * @since 3.35.16
		 *
		 * @param bool|WP_Error $error  The error object
		 * @param string        $method The API method to be performed
		 * @param array         $args   The API arguments
		 */

		$error = apply_filters( 'wpf_api_preflight_check', true, $method, $args );

		if ( is_wp_error( $error ) ) {
			return $error;
		}

		// If the CRM supports custom objects, bypass the queue and call it.

		// This routes calls like wp_fusion()->crm->add_object( $data, 'Lead' ) to
		// wp_fusion()->crm->add_contact( $data, $map_meta_fields = false ), while changing
		// the object type to "Lead".
		//
		// @link https://wpfusion.com/documentation/functions/add_object/.

		if ( false !== strpos( $method, '_object' ) && isset( $this->crm->object_type ) && ! method_exists( $this->crm, $method ) ) {

			$method      = str_replace( '_object', '', $method );
			$object_type = array_pop( $args );

			// Switch the object type for the API call.
			$old_object_type        = $this->crm->object_type;
			$this->crm->object_type = $object_type;

			// Set $map_meta_fields to always false.

			if ( 'add' === $method ) {
				$args[1] = false;
			} elseif ( 'update' === $method ) {
				$args[2] = false;
			}

			$result = call_user_func_array( array( $this->crm, "{$method}_contact" ), $args ); // "add" becomes "add_contact"
			$result = apply_filters( "wpf_api_{$method}_result", $result, $args );

			$this->crm->object_type = $old_object_type;

			return $result;

		}

		// Make sure the CRM is set up and method exists before proceeding.
		if ( $this->crm && ! method_exists( $this->crm, $method ) ) {
			return new WP_Error( 'invalid_crm', 'Invalid CRM or method.' );
		}

		if ( $this->is_api_queue_enabled( $method, $args ) && ( 'apply_tags' === $method || 'remove_tags' === $method || 'update_contact' === $method ) ) {

			$contact_id = $this->get_contact_id_from_args( $method, $args );

			if ( empty( $contact_id ) || ! is_scalar( $contact_id ) ) {
				// Handle invalid contact IDs.
				wpf_log( 'error', 0, 'Attempted to queue API call <code>' . $method . '</code> with invalid contact ID: <pre>' . wpf_print_r( $contact_id, true ) . '</pre>' );
				return false;
			}

			// If the API queue is enabled and this data can be queued, add it to a buffer to be sent later.
			$this->add_to_buffer( $method, $args );

			return true;

		} else {

			// Can't be queued, execute right away.

			return $this->request( $method, $args );

		}
	}

	/**
	 * Check if the CRM supports a capability.
	 *
	 * @since  3.41.48
	 *
	 * @param  string $capability The capability.
	 * @return bool Whether or not the CRM supports the capability.
	 */
	public function supports( $capability ) {

		if ( false !== $this->crm && in_array( $capability, $this->crm->supports, true ) ) {
			return true;
		} else {
			return false;
		}
	}

	/**
	 * Global handler for transient network errors across all CRMs.
	 *
	 * Runs at priority 80 on the http_response filter, before individual
	 * CRM handlers (usually priority 50). Automatically retries transient
	 * network errors for all WP Fusion API requests.
	 *
	 * @since 3.47.3
	 *
	 * @param WP_Error|array $response The HTTP response or WP_Error.
	 * @param array          $args     The HTTP request arguments.
	 * @param string         $url      The HTTP request URL.
	 * @return WP_Error|array The potentially retried response.
	 */
	public function handle_transient_errors_global( $response, $args, $url ) {

		// Only handle WP Fusion requests.
		if ( empty( $args['user-agent'] ) || false === strpos( $args['user-agent'], 'WP Fusion;' ) ) {
			return $response;
		}

		// Only handle WP_Error responses (cURL errors, not HTTP errors).
		if ( ! is_wp_error( $response ) ) {
			return $response;
		}

		$error_code    = $response->get_error_code();
		$error_message = $response->get_error_message();

		// Define transient error codes worth retrying.
		$transient_errors = array(
			'http_request_failed', // Generic network failure.
		);

		$transient_curl_errors = array(
			'28', // Timeout.
			'52', // Empty reply from server.
			'56', // SSL EOF error (unexpected connection close).
			'7',  // Failed to connect.
			'35', // SSL connect error.
		);

		// Check if it's a transient error.
		$is_transient = in_array( $error_code, $transient_errors, true );

		if ( ! $is_transient ) {
			// Extract cURL error code from message if present.
			foreach ( $transient_curl_errors as $curl_code ) {
				if ( false !== strpos( $error_message, 'cURL error ' . $curl_code ) ) {
					$is_transient = true;
					break;
				}
			}
		}

		// Retry transient errors once.
		if ( $is_transient && ! isset( $args['wpf_retry'] ) ) {

			wpf_log( 'notice', 0, 'Transient network error detected (' . $error_message . '). Retrying request...' );

			// Add retry flag to prevent infinite loops.
			$args['wpf_retry'] = true;

			// Wait briefly before retry.
			sleep( 1 );

			// Retry the request.
			$response = wp_remote_request( $url, $args );

			// If retry still fails, log as warning instead of error.
			if ( is_wp_error( $response ) ) {
				wpf_log( 'warning', 0, 'Retry failed: ' . $response->get_error_message() );
			}
		}

		return $response;
	}

	/**
	 * Runs when a guest has been created/updated, and sets the guest email property
	 * so it can be passed to tracking scripts in the footer.
	 *
	 * @since 3.41.0
	 *
	 * @param string $contact_id The contact ID.
	 * @param string $email_address The email address.
	 */
	public function set_guest_email( $contact_id, $email_address ) {

		$this->guest_email = $email_address;
	}

	/**
	 * Gets the contact ID out of the array of arguments passed to the CRM.
	 *
	 * @since  3.40.2
	 *
	 * @param  string $method The API method.
	 * @param  array  $args   The arguments.
	 * @return string|bool The contact ID or false.
	 */
	public function get_contact_id_from_args( $method, $args ) {

		if ( 'update_contact' === $method || 'load_contact' === $method || 'get_tags' === $method ) {
			$contact_id = $args[0];
		} elseif ( 'apply_tags' === $method || 'remove_tags' === $method ) {
			$contact_id = $args[1];
		} else {
			$contact_id = false;
		}

		return $contact_id;
	}


	/**
	 * Make the request via the CRM class and handle the result.
	 *
	 * @since  3.40.2
	 *
	 * @param  string $method The API method.
	 * @param  array  $args   The arguments.
	 * @return mixed|WP_Error The API response or a WP_Error.
	 */
	private function request( $method, $args ) {

		$call_args = $args;

		if ( isset( $call_args['wpf_not_found_retry'] ) ) {
			unset( $call_args['wpf_not_found_retry'] );
		}

		// Allow short-circuiting the API calls.
		$result = apply_filters( "wpf_api_{$method}", null, $args );

		if ( null === $result ) {
			$result = call_user_func_array( array( $this->crm, $method ), $call_args );
		}

		$contact_id = $this->get_contact_id_from_args( $method, $args );

		// Error recovery handlers.
		if ( is_wp_error( $result ) ) {

			$error_code = $result->get_error_code();

			// Try to recover from known error types.
			if ( 'not_found' === $error_code && false !== $contact_id ) {
				$result = $this->handle_not_found_error( $result, $method, $args, $contact_id );
			} elseif ( 'duplicate' === $error_code ) {
				$result = $this->handle_duplicate_error( $result, $method, $args );
			}

			// Log errors during shutdown processing.
			if ( is_wp_error( $result ) && doing_action( 'shutdown' ) ) {
				$user_id = wpf_get_user_id( $contact_id );
				wpf_log(
					'error',
					$user_id,
					'Error performing <strong>' . $method . '</strong>: ' . $result->get_error_message(),
					array(
						'source' => $this->crm->slug,
						'args'   => $args,
					)
				);
			}

			// Fire error hooks.
			if ( is_wp_error( $result ) ) {
				do_action( 'wpf_api_error', $method, $args, $contact_id, $result );
				do_action( "wpf_api_error_{$method}", $args, $contact_id, $result );
			}
		} else {

			/**
			 * Fires after an API call is made.
			 *
			 * Examples: wpf_did_add_contact, wpf_did_update_contact, wpf_did_apply_tags, wpf_did_remove_tags, etc.
			 *
			 * @since unknown
			 *
			 * @param array  $args The arguments.
			 * @param string $contact_id The contact ID.
			 * @param mixed  $result The result.
			 */
			do_action( "wpf_api_did_{$method}", $args, $contact_id, $result );

		}

		$result = apply_filters( "wpf_api_{$method}_result", $result, $args );

		$result = wpf_clean( $result ); // wp_kses recursive.

		return $result;
	}

	/**
	 * Handle "contact not found" errors by looking up the contact by email and retrying.
	 *
	 * @since 3.47.3
	 *
	 * @param WP_Error $error      The error object.
	 * @param string   $method     The API method.
	 * @param array    $args       The API arguments.
	 * @param string   $contact_id The contact ID.
	 * @return mixed|WP_Error The retry result or error.
	 */
	private function handle_not_found_error( $error, $method, $args, $contact_id ) {

		// Prevent infinite loops.
		if ( isset( $args['wpf_not_found_retry'] ) ) {
			return $error;
		}

		$user_id = wpf_get_user_id( $contact_id );

		if ( false === $user_id ) {
			return $error; // Can't look up without a user ID.
		}

		$new_contact_id = wpf_get_contact_id( $user_id, true ); // Force lookup.

		if ( false === $new_contact_id || $new_contact_id === $contact_id ) {
			return $error; // No new contact found or same ID.
		}

		// Replace the contact ID in args.
		$args = $this->replace_contact_id_in_args( $args, $contact_id, $new_contact_id, $method );

		// Mark as retry to prevent infinite loops.
		$args['wpf_not_found_retry'] = true;

		wpf_log(
			'notice',
			$user_id,
			sprintf(
				'"Contact not found" error while performing <code>%s</code> on contact #%s. Contact was likely deleted or merged. Found new contact #%s. Retrying...',
				$method,
				$contact_id,
				$new_contact_id
			)
		);

		return $this->request( $method, $args );
	}

	/**
	 * Handle duplicate contact errors by updating instead of creating.
	 *
	 * @since 3.47.3
	 *
	 * @param WP_Error $error  The error object.
	 * @param string   $method The API method.
	 * @param array    $args   The API arguments.
	 * @return mixed|WP_Error The update result or error.
	 */
	private function handle_duplicate_error( $error, $method, $args ) {

		if ( 'add_contact' !== $method ) {
			return $error; // Only applies to add_contact.
		}

		$lookup_field = $this->get_lookup_field();

		if ( empty( $args[0][ $lookup_field ] ) ) {
			return $error; // No email to look up.
		}

		$contact_id = $this->crm->get_contact_id( $args[0][ $lookup_field ] );

		if ( empty( $contact_id ) || is_wp_error( $contact_id ) ) {
			return new WP_Error(
				'duplicate',
				sprintf(
					'Duplicate contact error while adding contact, but searching by email (%s) returned no results.',
					$args[0][ $lookup_field ]
				)
			);
		}

		wpf_log(
			'notice',
			wpf_get_user_id_by_email( $args[0][ $lookup_field ] ),
			sprintf(
				'Contact with email %s already exists (ID: %s). Updating instead of creating.',
				$args[0][ $lookup_field ],
				$contact_id
			)
		);

		return $this->crm->update_contact( $contact_id, $args[0] );
	}

	/**
	 * Replace a contact ID in the args array with a new contact ID.
	 *
	 * @since 3.47.3
	 *
	 * @param array  $args           The API arguments.
	 * @param string $old_contact_id The old contact ID.
	 * @param string $new_contact_id The new contact ID.
	 * @param string $method         The API method.
	 * @return array The updated args.
	 */
	private function replace_contact_id_in_args( $args, $old_contact_id, $new_contact_id, $method ) {

		// More efficient: we know exactly where the contact ID is based on the method.
		if ( 'update_contact' === $method || 'load_contact' === $method || 'get_tags' === $method ) {
			$args[0] = $new_contact_id;
		} elseif ( 'apply_tags' === $method || 'remove_tags' === $method ) {
			$args[1] = $new_contact_id;
		}

		return $args;
	}

	/**
	 * Load available CRMs.
	 *
	 * @access private
	 *
	 * @since  1.0
	 */
	private function includes() {

		$slug = sanitize_file_name( wpf_get_option( 'crm' ) );

		if ( wpf_get_option( 'connection_configured' ) && ! empty( $slug ) && ! $this->doing_reset() ) {

			// If the connection is configured then we just need to load the active CRM.

			if ( file_exists( WPF_DIR_PATH . 'includes/crms/' . $slug . '/class-' . $slug . '.php' ) ) {
				require_once WPF_DIR_PATH . 'includes/crms/' . $slug . '/class-' . $slug . '.php';
			}
		} else {

			// Load available CRM classes.
			foreach ( wp_fusion()->get_crms() as $filename => $integration ) {

				$filename = sanitize_file_name( $filename );

				if ( file_exists( WPF_DIR_PATH . 'includes/crms/' . $filename . '/class-' . $filename . '.php' ) ) {
					require_once WPF_DIR_PATH . 'includes/crms/' . $filename . '/class-' . $filename . '.php';
				}
			}
		}

		// Load staging mode if needed.

		if ( wpf_is_staging_mode() ) {
			require_once WPF_DIR_PATH . 'includes/crms/staging/class-staging.php';
		}
	}

	/**
	 * Initialize the active CRM.
	 *
	 * @access private
	 *
	 * @since  3.39.6
	 */
	private function init() {

		$configured_crms = wp_fusion()->get_crms();

		if ( wpf_get_option( 'connection_configured' ) && ! $this->doing_reset() ) {

			// We only need to load the active CRM once the connection has been configured.

			$slug = wpf_get_option( 'crm' );

			if ( ! isset( $configured_crms[ $slug ] ) ) {
				return; // invalid CRM.
			}

			// We just need to load the one once the connection has been configured.

			$configured_crms = array( $slug => $configured_crms[ $slug ] );

		}

		// Build up the list of configured CRMs for the dropdowns.

		foreach ( $configured_crms as $slug => $classname ) {

			if ( class_exists( $classname ) ) {

				$crm = new $classname();

				// 1 so it runs before the module's own handler. Covers modules added via wpf_crms.
				add_action( 'wp_ajax_wpf_test_connection_' . $slug, array( __CLASS__, 'verify_connection_request' ), 1 );

				if ( wpf_get_option( 'crm' ) === $slug ) {
					$this->crm = $crm; // make it globally available.
				}

				$this->available_crms[ $slug ] = array(
					'name'      => $crm->name,
					'menu_name' => isset( $crm->menu_name ) ? $crm->menu_name : $crm->name,
					'docs_url'  => isset( $crm->docs_url ) ? $crm->docs_url : "https://wpfusion.com/documentation/getting-started/installation-guides/how-to-connect-{$slug}-to-wordpress/",
				);

			}
		}
	}

	/**
	 * Refuses an AJAX request unless the user can manage the CRM connection.
	 *
	 * The settings nonce is also printed on screens that other roles can open,
	 * like the Users list, so checking the nonce is not enough.
	 *
	 * @since 3.48.4
	 */
	public static function require_manage_options() {

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'You do not have permission to perform this action.', 'wp-fusion-lite' ), 403 );
		}
	}

	/**
	 * Checks the nonce and the user before a module tests its connection.
	 *
	 * @since 3.48.4
	 */
	public static function verify_connection_request() {

		check_ajax_referer( 'wpf_settings_nonce' );
		self::require_manage_options();
	}

	/**
	 * Checks who came back from a CRM's OAuth screen, before the code is used.
	 *
	 * Modules listen on admin_init, which also runs for logged out visitors on
	 * admin-post.php and admin-ajax.php, and for members on their profile. Without
	 * this check anybody could connect the site to their own CRM account.
	 *
	 * The connect links carry a nonce as the state. The state is not always there
	 * on the way back: wpfusion.com does not return it yet, and marketplace installs
	 * and custom apps start without one. In that case the administrator is asked to
	 * confirm, so a crafted link can't connect the site either.
	 *
	 * @since 3.48.4
	 *
	 * @param string $slug   The CRM slug.
	 * @param string $name   The CRM name.
	 * @param string $server Optional. The URL to connect to, if it came from the request.
	 * @param array  $hosts  Optional. Hosts that $server can be on, see is_allowed_url().
	 * @return bool True if the connection can be completed. Exits if it needs confirmation.
	 */
	public static function verify_oauth_return( $slug, $name, $server = '', $hosts = array() ) {

		global $pagenow;

		// The page may get lost on the way back, but it can't be another plugin's.
		$is_settings = 'options-general.php' === $pagenow && ( ! isset( $_GET['page'] ) || 'wpf-settings' === $_GET['page'] );

		if ( ! $is_settings || ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		// The code, the app's secret and later the tokens are sent there.
		if ( ! empty( $server ) && ! self::is_allowed_url( $server, $hosts, $slug ) ) {
			// translators: %1$s is a URL, %2$s is the name of the CRM.
			return self::oauth_return_failed( $name, new WP_Error( 'error', sprintf( __( '%1$s is not a %2$s server.', 'wp-fusion-lite' ), esc_html( $server ), $name ) ) );
		}

		// CRMs that we connect to directly return the standard state parameter.
		$key = isset( $_GET['wpf_state'] ) ? 'wpf_state' : 'state';

		if ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) && wp_verify_nonce( sanitize_key( $_GET[ $key ] ), 'wpf_oauth_' . $slug ) ) {
			return true;
		}

		if ( isset( $_POST['wpf_oauth_confirm'] ) && is_string( $_POST['wpf_oauth_confirm'] ) && wp_verify_nonce( sanitize_key( $_POST['wpf_oauth_confirm'] ), 'wpf_oauth_confirm_' . $slug ) ) {
			return true;
		}

		self::confirm_oauth_return( $slug, $name, $server );

		return false; // Only if something keeps wp_die() from exiting.
	}

	/**
	 * Asks the administrator whether to finish connecting, and stops.
	 *
	 * The form posts back to the same URL, so the module can carry on from there.
	 *
	 * @since 3.48.4
	 *
	 * @param string $slug   The CRM slug.
	 * @param string $name   The CRM name.
	 * @param string $server The URL to connect to, or an empty string.
	 */
	private static function confirm_oauth_return( $slug, $name, $server ) {

		// translators: %s is the name of the CRM.
		$title = sprintf( __( 'Finish connecting to %s?', 'wp-fusion-lite' ), $name );

		$message  = '<h1>' . esc_html( $title ) . '</h1>';
		$message .= '<p>' . esc_html__( 'This connects WP Fusion to the account that was just authorized, and replaces any existing CRM connection on this site.', 'wp-fusion-lite' ) . '</p>';

		if ( ! empty( $server ) ) {
			$host = wp_parse_url( $server, PHP_URL_HOST );

			// translators: %s is the host name of the server.
			$message .= '<p>' . sprintf( esc_html__( 'Server: %s', 'wp-fusion-lite' ), '<code>' . esc_html( $host ? $host : $server ) . '</code>' ) . '</p>';
		}

		$message .= '<p>' . esc_html__( 'Only continue if you started this connection yourself.', 'wp-fusion-lite' ) . '</p>';
		$message .= '<form method="post">' . wp_nonce_field( 'wpf_oauth_confirm_' . $slug, 'wpf_oauth_confirm', false, false );
		$message .= '<p><button type="submit" class="button button-large">' . esc_html__( 'Finish connecting', 'wp-fusion-lite' ) . '</button> &nbsp; ';
		$message .= '<a href="' . esc_url( admin_url( 'options-general.php?page=wpf-settings#setup' ) ) . '">' . esc_html__( 'Cancel', 'wp-fusion-lite' ) . '</a></p></form>';

		// Some modules run before WordPress sends this, and the button must not be framed.
		send_frame_options_header();

		wp_die( $message, esc_html( $title ), array( 'response' => 200 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
	}

	/**
	 * Checks that a URL is on one of the CRM's own servers.
	 *
	 * @since 3.48.4
	 *
	 * @param string $url   The URL.
	 * @param array  $hosts Host names. One that starts with a dot allows any subdomain.
	 * @param string $slug  The CRM slug.
	 * @return bool
	 */
	public static function is_allowed_url( $url, $hosts, $slug ) {

		/**
		 * Filters the servers a CRM can be on, for example to add a new data center.
		 * Dynamics 365 needs this before the theme is loaded.
		 *
		 * @since 3.48.4
		 *
		 * @param array  $hosts Host names. One that starts with a dot allows any subdomain.
		 * @param string $slug  The CRM slug.
		 */
		$hosts = apply_filters( 'wpf_crm_allowed_hosts', $hosts, $slug );

		// Only a plain host name before the first slash, so that everything that parses the URL agrees on the host.
		if ( ! preg_match( '#^https://([a-z0-9_][a-z0-9_.-]*)(/|$)#iD', $url, $matches ) ) {
			return false;
		}

		$host = strtolower( $matches[1] );

		foreach ( $hosts as $allowed ) {
			if ( $host === $allowed || ( 0 === strpos( $allowed, '.' ) && substr( $host, -strlen( $allowed ) ) === $allowed ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Checks a saved address before it is used.
	 *
	 * Any address could be saved before is_allowed_url() was added. The notice is
	 * keyed by the slug, so it shows once however often this runs.
	 *
	 * @since 3.48.4
	 *
	 * @param string $url   The URL.
	 * @param array  $hosts Hosts that it can be on, see is_allowed_url().
	 * @param string $slug  The CRM slug.
	 * @param string $name  The CRM name.
	 * @return string The URL, or an empty string if it is not one of the CRM's servers.
	 */
	public static function check_saved_url( $url, $hosts, $slug, $name ) {

		if ( empty( $url ) || self::is_allowed_url( $url, $hosts, $slug ) ) {
			return $url;
		}

		if ( wp_fusion()->admin_notices && wpf_get_option( 'crm' ) === $slug ) {
			// translators: %1$s is a URL, %2$s is the name of the CRM.
			wp_fusion()->admin_notices->settings_notices[ $slug ] = sprintf( __( 'WP Fusion does not send data to %1$s because it is not a %2$s server. Someone else may have changed your connection. Please connect to %2$s again.', 'wp-fusion-lite' ), '<code>' . esc_html( $url ) . '</code>', $name );
		}

		return '';
	}

	/**
	 * Checks an answer from a CRM's token endpoint, before anything is saved.
	 *
	 * A rejected code is not a WP_Error. It can even come with status 200, or as a
	 * web page. Saving it would replace a working connection with empty tokens.
	 *
	 * @since 3.48.4
	 *
	 * @param array|WP_Error $response The HTTP response.
	 * @param array          $required Optional. Other properties that can't be empty.
	 * @return object|WP_Error The decoded answer. Without a refresh token, refresh_token is an empty string.
	 */
	public static function parse_oauth_token_response( $response, $required = array() ) {

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( wp_remote_retrieve_body( $response ) );
		$valid  = is_object( $body ) && $status >= 200 && $status < 300;

		foreach ( array_merge( array( 'access_token' ), $required ) as $key ) {
			$valid = $valid && ! empty( $body->$key ) && is_string( $body->$key );
		}

		if ( $valid ) {
			$body->refresh_token = isset( $body->refresh_token ) && is_string( $body->refresh_token ) ? $body->refresh_token : '';

			return $body;
		}

		// Only pass on the error. The rest of the answer could have a token in it.
		if ( ! empty( $body->error ) && is_object( $body->error ) ) {
			$body = $body->error;
		} elseif ( ! empty( $body->errors ) && is_array( $body->errors ) ) {
			$body = reset( $body->errors );
		}

		foreach ( array( 'error_description', 'message', 'error' ) as $key ) {
			if ( ! empty( $body->$key ) && is_string( $body->$key ) ) {
				return new WP_Error( 'error', sanitize_text_field( $body->$key ) );
			}
		}

		// translators: %d is the HTTP status code.
		return new WP_Error( 'error', sprintf( __( 'There was no access token in the response (HTTP status %d).', 'wp-fusion-lite' ), $status ) );
	}

	/**
	 * Tells the administrator that connecting failed. Nothing should be saved after this.
	 *
	 * @since 3.48.4
	 *
	 * @param string   $name  The CRM name.
	 * @param WP_Error $error What went wrong.
	 * @return false
	 */
	public static function oauth_return_failed( $name, $error ) {

		// translators: %1$s is the name of the CRM, %2$s is an error message.
		$message = sprintf( __( 'Could not connect to %1$s. Your settings were not changed, please authorize again. Error: %2$s', 'wp-fusion-lite' ), $name, $error->get_error_message() ? $error->get_error_message() : __( 'Unknown error', 'wp-fusion-lite' ) );

		wp_fusion()->admin_notices->add_notice( $message );
		wpf_log( 'error', wpf_get_current_user_id(), $message );

		return false;
	}

	/**
	 * Determines if API queue is enabled.
	 *
	 * @since  3.39.6
	 *
	 * @param  string $method The API method.
	 * @param  array  $args   The arguments.
	 * @return bool   True if API queue enabled, False otherwise.
	 */
	public function is_api_queue_enabled( $method = false, $args = array() ) {

		$enabled = true;

		if ( defined( 'WPF_DISABLE_QUEUE' ) && true === WPF_DISABLE_QUEUE ) {
			$enabled = false;
		} elseif ( ! wpf_get_option( 'enable_queue', true ) ) {
			$enabled = false;
		} elseif ( $this->supports( 'same_site' ) ) {
			$enabled = false;
		} elseif ( defined( 'DOING_CRON' ) && DOING_CRON ) {
			$enabled = false;
		}

		return apply_filters( 'wpf_use_api_queue', $enabled, $method, $args );
	}

	/**
	 * Some CRMs require an email address to be used instead of a contact ID for
	 * certain operations.
	 *
	 * @since  3.36.17
	 *
	 * @param  string $contact_id The contact ID.
	 * @return string|false The email address or false.
	 */
	public function get_email_from_cid( $contact_id ) {

		$users = get_users(
			array(
				'meta_key'   => "{$this->crm->slug}_contact_id",
				'meta_value' => $contact_id,
				'fields'     => array( 'user_email' ),
			)
		);

		if ( ! empty( $users ) ) {

			return $users[0]->user_email;

		}

		if ( class_exists( 'WooCommerce' ) ) {

			// See if we know it from a Woo order.

			// @TODO As we add more integrations it will be better if these are moved
			// into their own classes and hooked to wpf_get_email_from_contact_id.

			$args = array(
				'limit'      => 1,
				'status'     => array( 'wc-processing', 'wc-completed' ),
				'meta_key'   => "{$this->crm->slug}_contact_id",
				'meta_value' => $contact_id,
			);

			$orders = wc_get_orders( $args );

			if ( ! empty( $orders ) ) {

				return $orders[0]->get_billing_email();

			}
		}

		// Make an API call.

		$contact = $this->crm->load_contact( $contact_id );

		if ( is_wp_error( $contact ) || empty( $contact['user_email'] ) ) {
			return false;
		}

		return apply_filters( 'wpf_get_email_from_contact_id', $contact['user_email'], $contact_id );
	}

	/**
	 * Get marketing consent from email.
	 *
	 * @since 3.44.11
	 *
	 * @param string $email The email address.
	 * @return bool|array The marketing consent data or false if not found.
	 */
	public function get_marketing_consent_from_email( $email ) {

		return apply_filters( 'wpf_get_marketing_consent_from_email', false, $email );
	}

	/**
	 * Creates a new tag in the CRM and syncs the tags list.
	 *
	 * @since  3.45.8
	 *
	 * @param  string $tag_name The tag name to create.
	 * @return int|WP_Error The tag ID or error if failed.
	 */
	public function add_tag( $tag_name ) {

		if ( ! method_exists( $this->crm, 'add_tag' ) ) {
			return new WP_Error( 'error', 'This CRM does not support creating tags via the API.' );
		}

		$tag_id = $this->crm->add_tag( $tag_name );

		if ( is_wp_error( $tag_id ) ) {
			return $tag_id;
		}

		wpf_log( 'info', wpf_get_current_user_id(), 'Created new tag <strong>' . $tag_name . '</strong> with ID <code>' . $tag_id . '</code>' );

		$available_tags = wpf_get_option( 'available_tags', array() );

		if ( is_array( reset( $available_tags ) ) ) {

			// With categories. Just HubSpot for now.

			$available_tags[ $tag_id ] = array(
				'label'    => $tag_name,
				'category' => 'Static Lists',
			);

		} else {

			$available_tags[ $tag_id ] = $tag_name;

		}

		asort( $available_tags );

		wpf_update_option( 'available_tags', $available_tags );

		return $tag_id;
	}

	/**
	 * When resetting the WPF settings page, the old CRM gets loaded before the
	 * save_options() function runs on the init hook to clear out the settings
	 * For lack of a better solution, we'll check here to see if the settings
	 * are being reset, and if so load all CRMs so the next one can be selected.
	 *
	 * This runs on every request, including logged out ones, so it only accepts
	 * the settings form submitted by an administrator.
	 *
	 * @access private
	 *
	 * @since  3.35.3
	 * @since  3.48.4 Requires the settings form nonce and the manage_options capability.
	 *
	 * @return bool  Doing Reset
	 */
	private function doing_reset() {

		if ( empty( $_POST['wpf_options']['reset'] ) || empty( $_POST['wpf_nonce'] ) || ! is_string( $_POST['wpf_nonce'] ) ) {
			return false;
		}

		return current_user_can( 'manage_options' ) && wp_verify_nonce( sanitize_key( $_POST['wpf_nonce'] ), 'wpf' );
	}


	/**
	 * Adds the available CRMs to the select dropdown on the setup page.
	 *
	 * @since 1.0
	 * @since 3.44.5 Moved from wpf_configure_settings to wpf_configure_setting_crm to allow whitelabelling the CRM.
	 *
	 * @param  array $setting The setting.
	 * @return array The setting.
	 */
	public function configure_setting_crm( $setting ) {

		$setting['choices'] = $this->get_crms_for_select();

		// Allows white-labelling the CRM by overriding the name in wp_fusion_init_crm.
		if ( $this->crm ) {

			if ( isset( $this->crm->menu_name ) ) {
				$name = $this->crm->menu_name;
			} else {
				$name = $this->crm->name;
			}

			$setting['choices'][ $this->crm->slug ] = $name;
		}

		return $setting;
	}

	/**
	 * Returns the slug and menu name of each CRM for select fields
	 *
	 * @access  public
	 * @since   1.0
	 * @return  array
	 */
	public function get_crms_for_select() {

		$select_array = array();

		foreach ( $this->available_crms as $slug => $data ) {
			$select_array[ $slug ] = $data['menu_name'];
		}

		asort( $select_array );

		return $select_array;
	}

	/**
	 * Hack-ey method for adding a link to the setup documentation to the CRM configuration section.
	 *
	 * @since 3.44.7
	 *
	 * @param array  $setting The setting parameters.
	 * @param array  $options The options.
	 * @param string $id      The field ID.
	 */
	public function configure_setting_type_heading( $setting, $options, $id ) {

		$crm = str_replace( '_header', '', $id );

		if ( empty( $setting['url'] ) && isset( $this->available_crms[ $crm ] ) ) {

			$setting['url'] = $this->available_crms[ $crm ]['docs_url'];

		}

		return $setting;
	}

	/**
	 * Perform initial app sync
	 *
	 * @access public
	 * @return mixed
	 */
	public function ajax_sync() {

		check_ajax_referer( 'wpf_settings_nonce' );
		self::require_manage_options();

		$result = wp_fusion()->crm->sync();

		if ( true === $result ) {

			wp_send_json_success();

		} elseif ( is_wp_error( $result ) ) {

			wpf_log( 'error', 0, 'Error performing sync: ' . $result->get_error_message() );
			wp_send_json_error( $result->get_error_message() );

		} else {
			wp_send_json_error();
		}
	}

	/**
	 * Maps local fields to CRM field names
	 *
	 * @access public
	 * @return array
	 */
	public function map_meta_fields( $user_meta ) {

		if ( ! is_array( $user_meta ) || empty( $user_meta ) ) {
			return array();
		}

		$update_data = array();

		// Lists pass straight through unless mapped.

		if ( ! empty( $user_meta['lists'] ) ) {
			$update_data['lists'] = $user_meta['lists'];
		}

		foreach ( $this->contact_fields as $field => $field_data ) {

			if ( empty( $field_data['active'] ) || empty( $field_data['crm_field'] ) ) {
				continue;
			}

			// Don't send add_tag_ fields to the CRM as fields.
			if ( strpos( $field_data['crm_field'], 'add_tag_' ) !== false ) {
				continue;
			}

			// If field exists in form and sync is active.
			if ( array_key_exists( $field, $user_meta ) ) {

				if ( empty( $field_data['type'] ) ) {
					$field_data['type'] = 'text';
				}

				$field_data['crm_field'] = strval( $field_data['crm_field'] );

				if ( 'datepicker' === $field_data['type'] ) {

					// We'd been using date and datepicker interchangeably up until
					// 3.38.11, which is confusing. We'll just use "date" going forward.

					$field_data['type'] = 'date';
				}

				/**
				 * Format field value.
				 *
				 * @since 1.0.0
				 * @since 3.46.8 Added $update_data parameter.
				 *
				 * @link  https://wpfusion.com/documentation/filters/wpf_format_field_value/
				 *
				 * @param mixed  $value      The field value.
				 * @param string $type       The field type.
				 * @param string $crm_field  The field ID in the CRM.
				 * @param array  $update_data The full array of data being sent to the CRM.
				 */

				$value = apply_filters( 'wpf_format_field_value', $user_meta[ $field ], $field_data['type'], $field_data['crm_field'], $update_data );

				if ( 'raw' === $field_data['type'] ) {

					// Allow overriding the empty() check by setting the field type to raw.

					$update_data[ $field_data['crm_field'] ] = $value;

				} elseif ( is_null( $value ) ) {

					// Allow overriding empty() check by returning null from wpf_format_field_value.

					$update_data[ $field_data['crm_field'] ] = '';

				} elseif ( false === $value ) {

					// Some CRMs (i.e. Sendinblue) need to be able to sync false as a value to clear checkboxes.

					$update_data[ $field_data['crm_field'] ] = false;

				} elseif ( 0 === $value || '0' === $value ) {

					$update_data[ $field_data['crm_field'] ] = 0;

				} elseif ( empty( $value ) && '' !== $value && ! empty( $user_meta[ $field ] ) && 'date' === $field_data['type'] ) {

					// Date conversion failed.
					wpf_log( 'notice', wpf_get_current_user_id(), 'Failed to create timestamp from value <code>' . $user_meta[ $field ] . '</code>. Try setting the field type to <code>text</code> instead, or fixing the format of the input date.' );

				} elseif ( ! empty( $value ) ) {

					$update_data[ $field_data['crm_field'] ] = $value;

				}
			}
		}

		$update_data = apply_filters( 'wpf_map_meta_fields', $update_data, $user_meta );

		return $update_data;
	}

	/**
	 * Gets the CRM field ID of the primary field used for contact record
	 * lookups (usually email).
	 *
	 * @since  3.37.29
	 *
	 * @return string The field name in the CRM.
	 */
	public function get_lookup_field() {

		$field = ! empty( $this->contact_fields['user_email']['crm_field'] ) ? $this->contact_fields['user_email']['crm_field'] : 'email';

		return $field;
	}

	/**
	 * Get the CRM field for a single key
	 *
	 * @access public
	 * @return string / false
	 */
	public function get_crm_field( $meta_key, $default = false ) {

		if ( ! empty( $this->contact_fields[ $meta_key ] ) && ! empty( $this->contact_fields[ $meta_key ]['crm_field'] ) ) {
			return $this->contact_fields[ $meta_key ]['crm_field'];
		} else {
			return $default;
		}
	}

	/**
	 * Determines if a field is enabled for sync.
	 *
	 * @param  string|array $meta_key The meta key or keys to check.
	 * @return bool Whether or not the field is active.
	 */
	public function is_field_active( $meta_key ) {

		// Ensure $meta_key is always an array.
		$meta_key = (array) $meta_key;

		foreach ( $meta_key as $key ) {
			if ( ! empty( $this->contact_fields[ $key ] ) && ! empty( $this->contact_fields[ $key ]['active'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get the field type (set on the Contact Fields list) for a given field
	 *
	 * @since  3.35.14
	 *
	 * @param  string $meta_key The meta key to look up.
	 * @param  string $default  The default value to return if no type is found.
	 * @return string The field type.
	 */
	public function get_field_type( $meta_key, $default = 'text' ) {

		if ( ! empty( $this->contact_fields[ $meta_key ] ) && ! empty( $this->contact_fields[ $meta_key ]['type'] ) ) {
			return $this->contact_fields[ $meta_key ]['type'];
		} else {
			return $default;
		}
	}

	/**
	 * Get the remote field type, if applicable.
	 *
	 * @since  3.42.5
	 *
	 * @param string $remote_id The field ID to look up.
	 * @param string $default   The default value to return if no type is found.
	 * @return string The field type.
	 */
	public function get_remote_field_type( $remote_id, $default = 'text' ) {

		foreach ( wpf_get_option( 'crm_fields' ) as $field_group => $fields ) {

			if ( ! is_array( $fields ) ) {
				return $default; // doesn't support types.
			}

			if ( isset( $fields[ $remote_id ] ) && isset( $fields[ $remote_id ]['remote_type'] ) ) {
				// was used from 3.42.5 to 3.42.8. Decided to change to crm_label. @todo remove.
				return $fields[ $remote_id ]['remote_type'];
			}

			if ( isset( $fields[ $remote_id ] ) && isset( $fields[ $remote_id ]['crm_type'] ) ) {
				return $fields[ $remote_id ]['crm_type'];
			}
		}

		return $default;
	}

	/**
	 * Get the remote field type, if applicable.
	 *
	 * @since  3.42.5
	 *
	 * @param string $value    The value to search for.
	 * @param string $field_id The CRM field ID.
	 * @return string|bool The value or false if not found.
	 */
	public function get_remote_option_value( $value, $field_id ) {

		foreach ( wpf_get_option( 'crm_fields' ) as $field_group => $fields ) {

			if ( ! is_array( $fields ) ) {
				return false;
			}

			if ( isset( $fields[ $field_id ] ) && isset( $fields[ $field_id ]['choices'] ) ) {

				return array_search( $value, $fields[ $field_id ]['choices'], true );
			}
		}

		return false;
	}

	/**
	 * Is a WordPress meta key a pseudo field and should only be sent to the
	 * CRM, not loaded
	 *
	 * @since  3.35.16
	 *
	 * @param  string $meta_key The meta key to look up.
	 * @return bool   Whether or not the field is a pseudo field.
	 */
	public function is_pseudo_field( $meta_key ) {

		if ( ! empty( $this->contact_fields[ $meta_key ] ) && isset( $this->contact_fields[ $meta_key ]['pseudo'] ) ) {
			return true;
		} else {
			return false;
		}
	}

	/**
	 * Gets the URL to edit the contact in the CRM.
	 *
	 * @since  3.37.29
	 *
	 * @param  string $contact_id The contact ID.
	 * @return bool|string The URL to edit the contact, or false.
	 */
	public function get_contact_edit_url( $contact_id ) {

		if ( empty( $contact_id ) ) {
			return false;
		}

		if ( in_array( 'web_id', $this->supports, true ) ) {

			// Mailchimp and Bento.

			$user_id = wpf_get_user_id( $contact_id );

			if ( ! $user_id ) {
				return false;
			}

			$contact_id = get_user_meta( $user_id, wp_fusion()->crm->slug . '_web_id', true );

			if ( empty( $contact_id ) ) {
				return false;
			}
		}

		if ( isset( $this->crm->edit_url ) && ! empty( $this->crm->edit_url ) ) {
			return sprintf( $this->crm->edit_url, $contact_id );
		} else {
			return false;
		}
	}

	/**
	 * Formats user entered data to match CRM field formats
	 *
	 * @access public
	 * @param  mixed  $value       The field value.
	 * @param  string $field_type  The field type.
	 * @param  string $field       The CRM field ID.
	 * @param  array  $update_data The full array of data being sent to the CRM.
	 * @return mixed  The formatted value.
	 */
	public function format_field_value( $value, $field_type, $field, $update_data = array() ) {

		unset( $update_data );

		if ( 'date' === $field_type ) {

			if ( ! is_numeric( $value ) && ! empty( $value ) ) {

				$original_zone = date_default_timezone_get();
				date_default_timezone_set( 'UTC' ); // @codingStandardsIgnoreLine - We want all timestamp conversions to happen in UTC.
				$value = strtotime( $value );
				date_default_timezone_set( $original_zone ); // @codingStandardsIgnoreLine.

			}

			// intval() in case it's a string timestamp, this will make sure subsequent calls to date() don't throw a warning.
			// can't use absint(), since dates less than 1/1/70 are negative numbers.

			if ( ! empty( $value ) ) {
				$value = intval( $value );
			}

			return $value;

		} elseif ( false !== strpos( $field, 'add_tag_' ) ) {

			// Don't modify it if it's a dynamic tag field
			// (this needs to stay so that WPF_Forms_Helper can still do dynamic tagging).

			return $value;

		} elseif ( is_array( $value ) || 'multiselect' === $field_type ) {

			// Mulitselects.

			if ( 'multiselect' === $field_type ) {

				// Any formatting of arrays is now handled in the CRM integration class.

				if ( ! is_array( $value ) ) { // If it's being synced as multiselect but it's not an array.
					$value = array_map( 'trim', explode( ',', $value ) );
				}

				// Don't sync multidimensional arrays.

				if ( count( $value ) !== count( $value, COUNT_RECURSIVE ) ) {

					foreach ( $value as $i => $x ) {
						if ( is_array( $x ) ) {
							unset( $value[ $i ] );
						}
					}
				}
			} elseif ( 'text' === $field_type && is_array( $value ) ) {

				// If it's explicitly supposed to be text.

				$value = implode( ', ', array_filter( $value ) );

			}

			return $value;

		} elseif ( 'checkbox' === $field_type ) {

			// Handle string '0' and other falsy values that should be false.
			if ( '0' === $value || 0 === $value || false === $value || '' === $value || null === $value || ( is_array( $value ) && empty( $value ) ) ) {
				return null;
			}

			if ( ! empty( $value ) ) {
				// If checkbox is selected.
				return 1;
			}

			// Default to null for empty values.
			return null;
		} elseif ( 'text' === $field_type || 'textarea' === $field_type ) {

			// Preserve null so map_meta_fields() can erase the field. strval( null )
			// returns '', which then fails the is_null() clear-path and the empty()
			// check below it, dropping the field from the payload entirely — so a
			// text field could never be cleared in the CRM with null.
			return is_null( $value ) ? null : strval( $value );

		} elseif ( 'user_pass' === $field ) {

			// Don't update password if it's empty.
			if ( ! empty( $value ) ) {
				return $value;
			}
		} else {

			return $value;

		}
	}

	/**
	 * Adds API requests to the API buffer
	 *
	 * @access  private
	 * @return  void
	 */
	private function add_to_buffer( $method, $args ) {

		if ( $method == 'apply_tags' || $method == 'remove_tags' ) {

			$cid  = $args[1];
			$data = $args[0];

		} elseif ( $method == 'update_contact' ) {

			$cid  = $args[0];
			$data = $args[1];

		}

		if ( in_array( 'combined_updates', $this->crm->supports ) ) {

			// CRMs that support tags and contact data in the same request

			$update_data = array( $method => $data );

			if ( ! isset( $this->buffer['combined_update'] ) ) {

				$this->buffer['combined_update'] = array( $cid => $update_data );

			} elseif ( ! isset( $this->buffer['combined_update'][ $cid ] ) ) {

				$this->buffer['combined_update'][ $cid ] = $update_data;

			} else {

				if ( ! isset( $this->buffer['combined_update'][ $cid ][ $method ] ) ) {

					$this->buffer['combined_update'][ $cid ][ $method ] = $data;

				}

				if ( $method == 'apply_tags' ) {

					// Prevent tags getting added and removed in the same request

					if ( isset( $this->buffer['combined_update'][ $cid ]['remove_tags'] ) ) {

						foreach ( $data as $tag ) {

							$match = array_search( $tag, $this->buffer['combined_update'][ $cid ]['remove_tags'] );

							if ( $match !== false ) {
								unset( $this->buffer['combined_update'][ $cid ]['remove_tags'][ $match ] );
							}
						}
					}

					$this->buffer['combined_update'][ $cid ]['apply_tags'] = array_values( array_unique( array_merge( $this->buffer['combined_update'][ $cid ]['apply_tags'], $data ) ) );

				} elseif ( $method == 'remove_tags' ) {

					// Prevent tags getting added and removed in the same request

					if ( isset( $this->buffer['combined_update'][ $cid ]['apply_tags'] ) ) {

						foreach ( $data as $tag ) {

							$match = array_search( $tag, $this->buffer['combined_update'][ $cid ]['apply_tags'] );

							if ( $match !== false ) {
								unset( $this->buffer['combined_update'][ $cid ]['apply_tags'][ $match ] );
							}
						}
					}

					$this->buffer['combined_update'][ $cid ]['remove_tags'] = array_values( array_unique( array_merge( $this->buffer['combined_update'][ $cid ]['remove_tags'], $data ) ) );

				} elseif ( $method == 'update_contact' ) {

					$this->buffer['combined_update'][ $cid ]['update_contact'] = array_replace( $this->buffer['combined_update'][ $cid ]['update_contact'], $data );

				}
			}
		} else {

			// CRMs that require separate API calls for tags and contact data.

			if ( ! isset( $this->buffer[ $method ] ) ) {

				$this->buffer[ $method ] = array( $cid => $args );

			} elseif ( ! isset( $this->buffer[ $method ][ $cid ] ) ) {

				$this->buffer[ $method ][ $cid ] = $args;

			}

			if ( 'apply_tags' === $method ) {

				// Prevent tags getting added and removed in the same request.

				if ( isset( $this->buffer['remove_tags'] ) && isset( $this->buffer['remove_tags'][ $cid ] ) ) {
					$this->buffer['remove_tags'][ $cid ][0] = array_diff( $this->buffer['remove_tags'][ $cid ][0], $args[0] );
				}

				$this->buffer['apply_tags'][ $cid ][0] = array_values( array_unique( array_merge( $this->buffer['apply_tags'][ $cid ][0], $args[0] ) ) );

			} elseif ( 'remove_tags' === $method ) {

				// Prevent tags getting added and removed in the same request.

				if ( isset( $this->buffer['apply_tags'] ) && isset( $this->buffer['apply_tags'][ $cid ] ) ) {
					$this->buffer['apply_tags'][ $cid ][0] = array_diff( $this->buffer['apply_tags'][ $cid ][0], $args[0] );
				}

				$this->buffer['remove_tags'][ $cid ][0] = array_values( array_unique( array_merge( $this->buffer['remove_tags'][ $cid ][0], $args[0] ) ) );

			} elseif ( 'update_contact' === $method ) {

				$this->buffer[ $method ][ $cid ][1] = array_replace( $this->buffer[ $method ][ $cid ][1], $args[1] );

			}
		}
	}

	/**
	 * Executes the queued API requests on WordPress' shutdown hook.
	 *
	 * @since 3.39.6
	 */
	public function shutdown() {

		if ( empty( $this->buffer ) ) {
			return;
		}

		foreach ( $this->buffer as $method => $contacts ) {

			foreach ( $contacts as $cid => $args ) {

				// Don't send empty data.
				if ( ! empty( $args[0] ) && ! empty( $args[1] ) || $method == 'combined_update' ) {

					if ( 'combined_update' === $method ) {
						$args = array( $cid, $args );
					}

					$this->request( $method, $args );
				}
			}
		}

		$this->buffer = array(); // in case we need to call it again later, clear it out.
	}
}
