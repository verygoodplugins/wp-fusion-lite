<?php

class WPF_Salesforce {

	/**
	 * The CRM slug.
	 *
	 * @var string
	 */
	public $slug = 'salesforce';

	/**
	 * The CRM name.
	 *
	 * @var string
	 */
	public $name = 'Salesforce';

	/**
	 * The client ID.
	 *
	 * @var string
	 */
	public $client_id = '3MVG9CEn_O3jvv0xMf5rhesocm_5czidz9CFtu_qNZ2V0Zw.bmL0LTRRylD5fhkAKYwGxRDDRXjV4TOowpNmg';

	/**
	 * The client secret.
	 *
	 * @var string
	 */
	public $client_secret = '9BB0BD5237B1EA6ED8AFE2618053BDB181459DD61AB3B49567A8BA5013C35D76';

	/**
	 * Contains API params
	 */

	public $params = array();

	/**
	 * Contains SF instance URL
	 */

	public $instance_url;

	/**
	 * Salesforce API version.
	 *
	 * @var string The version.
	 *
	 * @since 3.43.10
	 */
	public $api_version = '55.0';

	/**
	 * Lets pluggable functions know which features are supported by the CRM
	 */
	public $supports = array();

	/**
	 * Lets outside functions override the object type (Leads for example)
	 */
	public $object_type = 'Contact';

	/**
	 * Allows text to be overridden for CRMs that use different segmentation labels (groups, lists, etc)
	 *
	 * @var tag_type
	 */

	public $tag_type = 'Topic';


	/**
	 * Lets us link directly to editing a contact record.
	 *
	 * @var string
	 */

	public $edit_url = '';

	/**
	 * Used for initial authorization and token refreshes.
	 *
	 * @var string
	 */
	public $auth_url;

	/**
	 * Token storage for migrated connections.
	 *
	 * @since 3.48.5
	 * @var WPF_Salesforce_Tokens
	 */
	public $tokens;

	/**
	 * DPoP proofs for migrated connections.
	 *
	 * @since 3.48.5
	 * @var WPF_Salesforce_DPoP
	 */
	public $dpop;

	/**
	 * Get things started
	 *
	 * @access  public
	 * @since   2.0
	 */
	public function __construct() {

		// Figure out what kinds of tags we're using.

		$tag_type = wpf_get_option( 'sf_tag_type', 'Topics' );

		if ( 'Topics' !== $tag_type ) {
			$this->tag_type = 'Tag';
		}

		if ( 'Picklist' === $tag_type ) {
			$this->supports[] = 'add_tags';
		}

		add_filter( 'http_response', array( $this, 'handle_http_response' ), 50, 3 ); // up here so it can run when testing the connection.

		require_once __DIR__ . '/class-salesforce-tokens.php';
		require_once __DIR__ . '/class-salesforce-dpop.php';

		$this->tokens = new WPF_Salesforce_Tokens();
		$this->dpop   = new WPF_Salesforce_DPoP( $this->tokens );

		add_action( 'wpf_resetting_options', array( $this, 'delete_connection_data' ) );

		// Set up admin options
		if ( is_admin() ) {
			require_once __DIR__ . '/admin/class-admin.php';
			new WPF_Salesforce_Admin( $this->slug, $this->name, $this );
		}
	}

	/**
	 * Sets up hooks specific to this CRM
	 *
	 * @access public
	 * @return void
	 */
	public function init() {

		add_filter( 'wpf_crm_post_data', array( $this, 'format_post_data' ) );
		add_filter( 'wpf_format_field_value', array( $this, 'format_field_value' ), 10, 3 );
		add_action( 'wpf_api_success', array( $this, 'api_success' ), 10, 2 );
		add_action( 'wpf_api_fail', array( $this, 'api_success' ), 10, 2 );

		$instance_url = wpf_get_option( 'sf_instance_url' );

		if ( ! empty( $instance_url ) ) {
			$this->edit_url = trailingslashit( $instance_url ) . 'lightning/r/' . $this->object_type . '/%s/view';
		}

		$this->auth_url    = apply_filters( 'wpf_salesforce_auth_url', 'https://login.salesforce.com/services/oauth2/token' );
		$this->object_type = apply_filters( 'wpf_crm_object_type', wpf_get_option( 'sf_object_type', $this->object_type ) );
	}

	/**
	 * Formats POST data received from HTTP Posts into standard format
	 *
	 * @return array|bool
	 */
	public function format_post_data( $post_data ) {

		if ( isset( $post_data['contact_id'] ) ) {
			return $post_data;
		}

		$input = file_get_contents( 'php://input' );

		if ( empty( $input ) ) {
			return false;
		}

		$xml = simplexml_load_string( $input );

		if ( ! is_object( $xml ) ) {
			wpf_log( 'error', 0, 'Invalid XML payload: ' . esc_html( file_get_contents( 'php://input' ) ) );
			return false;
		}

		$data = $xml->children( 'http://schemas.xmlsoap.org/soap/envelope/' )->Body->children( 'http://soap.sforce.com/2005/09/outbound' )->notifications;

		$notifications_count = count( $data->Notification );

		if ( $notifications_count == 1 ) {

			$post_data['contact_id'] = sanitize_text_field( (string) $data->Notification[0]->sObject->children( 'urn:sobject.enterprise.soap.sforce.com' )->Id );

		} else {

			$debug = '?wpf_action=' . $post_data['wpf_action'];

			if ( isset( $post_data['send_notification'] ) ) {
				$debug .= '&send_notification=' . $post_data['send_notification'];
			}

			wpf_log( 'info', 0, 'Webhook received with <code>' . $debug . '</code>. ' . $notifications_count . ' contact records detected in payload.', array( 'source' => 'api' ) );

			wp_fusion()->batch->includes();
			wp_fusion()->batch->init();

			$contacts_added = array();

			$key = 0;

			$args = array();

			if ( isset( $post_data['role'] ) ) {
				$args['role'] = $post_data['role'];
			}

			if ( isset( $post_data['send_notification'] ) && 'true' == $post_data['send_notification'] ) {
				$args['send_notification'] = true;
			}

			while ( $key !== $notifications_count ) {

				$contact_id = sanitize_text_field( (string) $data->Notification[ $key ]->sObject->children( 'urn:sobject.enterprise.soap.sforce.com' )->Id );

				++$key;

				// Don't import the same one twice
				if ( in_array( $contact_id, $contacts_added ) ) {
					continue;
				}

				$contacts_added[] = $contact_id;

				// Exclude contacts from update if they don't already have an account

				if ( 'update' == $post_data['wpf_action'] ) {

					$user_query_args = array(
						'meta_key'   => WPF_CONTACT_ID_META_KEY,
						'meta_value' => $contact_id,
						'fields'     => array( 'ID' ),
					);

					$users = get_users( $user_query_args );

					if ( empty( $users ) ) {
						wpf_log( 'notice', 0, 'Update webhook received but no matching user found for contact ID <strong>' . $contact_id . '</strong>', array( 'source' => 'api' ) );
						continue;
					}
				}

				wpf_log( 'info', 0, 'Adding contact ID <strong>' . $contact_id . '</strong> to import queue (' . $key . ' of ' . $notifications_count . ').', array( 'source' => 'api' ) );

				$import_args = $args;

				if ( WPF_API::instance() ) {
					$import_args = WPF_API::instance()->prepare_webhook_safe_import_args(
						$import_args,
						$contact_id,
						array(
							'role_fallback'   => ( 'add' === $post_data['wpf_action'] ),
							'lookup_existing' => false,
						)
					);
				}

				wp_fusion()->batch->process->push_to_queue( array( 'wpf_batch_import_users', array( $contact_id, $import_args ) ) );

			}

			wp_fusion()->batch->process->save()->dispatch();

			do_action( 'wpf_api_success', false, false ); // this calls WPF_Salesforce::api_success(), sends the success message, and dies.

		}

		return $post_data;
	}

	/**
	 * Sends a SOAP success after Salesforce API actions so they show as success in the app
	 *
	 * @access public
	 * @return mixed SOAP message
	 */
	public function api_success( $user_id, $method ) {

		if ( doing_wpf_webhook() ) {

			echo '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">';
			echo '<soap:Body>';
			echo '<notificationsResponse xmlns:ns2="urn:sobject.enterprise.soap.sforce.com" xmlns="http://soap.sforce.com/2005/09/outbound">';

			if ( did_action( 'wpf_api_success' ) ) {
				echo '<Ack>true</Ack>';
			} else {
				echo '<Ack>false</Ack>';
			}

			echo '</notificationsResponse>';
			echo '</soap:Body>';
			echo '</soap:Envelope>';

			die();

		}
	}

	/**
	 * Formats user entered data to match Salesforce field formats
	 *
	 * @access public
	 * @return mixed
	 */
	public function format_field_value( $value, $field_type, $field ) {

		if ( in_array( $field, wpf_get_option( 'read_only_fields', array() ) ) ) {

			// Don't sync read only fields, they'll just throw an error anyway.

			return '';

		} elseif ( 'date' === $field_type && empty( $value ) ) {

			// Erases empty dates, since 3.42.12.
			return null;

		} elseif ( 'date' === $field_type && is_numeric( $value ) ) {

			// Adjust formatting for date fields.
			$date = gmdate( 'Y-m-d', $value );

			return $date;

		} elseif ( 'checkbox' === $field_type ) {

			// Handle string '0' and other falsy values that should be false.
			if ( '0' === $value || 0 === $value || false === $value || '' === $value || null === $value || ( is_array( $value ) && empty( $value ) ) ) {
				return 'false';
			}

			if ( ! empty( $value ) ) {
				// If checkbox is selected.
				return 'true';
			}

			// Default to false for empty values.
			return 'false';
		} elseif ( is_array( $value ) ) {

			// Multiselects
			return implode( ';', array_filter( $value ) );

		} elseif ( is_string( $value ) && preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) ) {

			// Convert Gravity Forms Entry Date format (YYYY-MM-DD HH:MM:SS) to Salesforce DateTime format.
			// This fixes sync issues with Gravity Forms Entry Date to Salesforce DateTime fields.
			$datetime = DateTime::createFromFormat( 'Y-m-d H:i:s', $value, new DateTimeZone( 'UTC' ) );
			if ( $datetime ) {
				return $datetime->format( 'Y-m-d\TH:i:s.000\Z' );
			}

			return $value;

		} else {

			return $value;

		}
	}

	/**
	 * Whether the site uses the new connection: PKCE, token rotation and DPoP.
	 *
	 * A connected site keeps the old connection until someone clicks Migrate.
	 *
	 * @since 3.48.5
	 *
	 * @return bool
	 */
	public function is_migrated() {

		$migrated = ! empty( $this->tokens->get() ) || ! wpf_get_option( 'sf_access_token' );

		/**
		 * Filters whether the site uses the new Salesforce connection.
		 *
		 * @since 3.48.5
		 *
		 * @param bool $migrated Whether the site has migrated.
		 */
		return apply_filters( 'wpf_salesforce_is_migrated', $migrated );
	}

	/**
	 * Gets the type of the access token.
	 *
	 * @since 3.48.5
	 *
	 * @return string DPoP or Bearer.
	 */
	private function get_token_type() {

		$tokens = $this->tokens->get();

		return $tokens && $this->is_migrated() ? $tokens['token_type'] : 'Bearer';
	}

	/**
	 * Gets the PKCE code verifier. It's reused until a connection succeeds.
	 *
	 * @since 3.48.5
	 *
	 * @return string
	 */
	public function get_code_verifier() {

		$verifier = get_option( 'wpf_salesforce_code_verifier' );

		if ( empty( $verifier ) ) {
			$verifier = WPF_Salesforce_DPoP::base64url( random_bytes( 32 ) );
			update_option( 'wpf_salesforce_code_verifier', $verifier, false );
		}

		return $verifier;
	}

	/**
	 * Adds the PKCE challenge and the DPoP key thumbprint to the authorize URL.
	 *
	 * @since 3.48.5
	 *
	 * @param array $args The URL arguments.
	 * @return array
	 */
	private function add_security_args( $args ) {

		$args['code_challenge']        = WPF_Salesforce_DPoP::base64url( hash( 'sha256', $this->get_code_verifier(), true ) );
		$args['code_challenge_method'] = 'S256';

		if ( $this->dpop->is_supported() ) {
			$args['dpop_jkt'] = $this->dpop->get_thumbprint();
		}

		return $args;
	}

	/**
	 * Deletes the tokens and keys when the connection is reset.
	 *
	 * @since 3.48.5
	 */
	public function delete_connection_data() {

		$this->tokens->delete();
		$this->dpop->delete_key();

		delete_option( 'wpf_salesforce_code_verifier' );
		delete_transient( 'wpf_salesforce_migrate_dismissed' );
	}

	/**
	 * Gets the OAuth URL for the initial connection.
	 *
	 * If we're using the WP Fusion app, send the request through wpfusion.com,
	 * otherwise allow a custom app.
	 *
	 * @since  3.38.20
	 * @since  3.48.4 Added the $state parameter.
	 * @since  3.48.5 Added the $migrate parameter.
	 *
	 * @param  string $state   Optional. A nonce that shows who started the connection.
	 * @param  bool   $migrate Optional. Whether this is a migration to the new connection.
	 * @return string The URL.
	 */
	public function get_oauth_url( $state = '', $migrate = false ) {

		$url       = apply_filters( 'wpf_salesforce_auth_url', 'https://login.salesforce.com/services/oauth2/token' );
		$admin_url = str_replace( 'http://', 'https://', get_admin_url() ); // must be HTTPS for the redirect to work.

		$args = array(
			'action'   => 'wpf_get_salesforce_token',
			'redirect' => rawurlencode( $admin_url . 'options-general.php?page=wpf-settings&crm=salesforce' ),
		);

		if ( $state ) {
			$args['wpf_state'] = $state;
		}

		$is_wpf_app = in_array( $url, array( 'https://login.salesforce.com/services/oauth2/token', 'https://test.salesforce.com/services/oauth2/token' ), true );

		if ( $is_wpf_app && ( $migrate || $this->is_migrated() ) ) {
			$args = $this->add_security_args( $args );
		}

		if ( 'https://login.salesforce.com/services/oauth2/token' === $url ) {

			// Standard URL.
			return apply_filters( 'wpf_salesforce_init_auth_url', add_query_arg( $args, 'https://wpfusion.com/oauth/' ) );

		} elseif ( 'https://test.salesforce.com/services/oauth2/token' === $url ) {

			$args['sandbox'] = true;

			// Sandbox URLs.
			return apply_filters( 'wpf_salesforce_init_auth_url', add_query_arg( $args, 'https://wpfusion.com/oauth/' ) );

		} else {

			// Custom URL, we don't need to send it through wpfusion.com.
			return $url;

		}
	}

	/**
	 * Sends a request to the token endpoint of a migrated connection.
	 *
	 * @since 3.48.5
	 *
	 * @param array  $body     The request body.
	 * @param bool   $signed   Whether to sign the request with a DPoP proof.
	 * @param string $nonce    The DPoP nonce. Replaced if Salesforce sends a new one.
	 * @param array  $required Optional. Properties that the answer must have.
	 * @return object|WP_Error The decoded answer.
	 */
	public function request_token( $body, $signed, &$nonce = '', $required = array() ) {

		$url         = apply_filters( 'wpf_salesforce_auth_url', 'https://login.salesforce.com/services/oauth2/token' );
		$is_refresh  = 'refresh_token' === $body['grant_type'];
		$nonce_retry = true;
		$retry       = $is_refresh;

		// Prevent the error handling looping on itself.
		remove_filter( 'http_response', array( $this, 'handle_http_response' ), 50 );

		while ( true ) {

			$args = array(
				'user-agent'         => 'WP Fusion; ' . home_url(),
				'timeout'            => 15, // Short enough that a retry reaches Salesforce while it still accepts the same refresh token.
				'body'               => $body,
				'headers'            => array(),
				'reject_unsafe_urls' => ! $is_refresh,
				'wpf_retry'          => true, // The automatic retry would send the same proof again.
			);

			if ( $signed ) {
				$args['headers']['DPoP'] = $this->dpop->create_proof( 'POST', $url, $nonce );
			}

			$response = wp_remote_post( $url, $args );
			$answer   = json_decode( wp_remote_retrieve_body( $response ) );
			$error    = isset( $answer->error ) && is_string( $answer->error ) ? $answer->error : '';

			if ( wp_remote_retrieve_header( $response, 'dpop-nonce' ) ) {
				$nonce = (string) wp_remote_retrieve_header( $response, 'dpop-nonce' );
			}

			if ( $signed && $nonce_retry && 'use_dpop_nonce' === $error ) {
				$nonce_retry = false;
			} elseif ( isset( $body['code_verifier'], $answer->error_description ) && 'unexpected code verifier' === $answer->error_description ) {
				// The challenge never reached Salesforce, for example through an older wpfusion.com helper.
				unset( $body['code_verifier'] );
			} elseif ( $retry && ( is_wp_error( $response ) || 'concurrent_request' === $error ) ) {
				$retry = false;
			} else {
				break;
			}
		}

		add_filter( 'http_response', array( $this, 'handle_http_response' ), 50, 3 );

		$result = WPF_CRM_Base::parse_oauth_token_response( $response, $required );

		if ( is_wp_error( $result ) && $signed ) {

			$date = strtotime( (string) wp_remote_retrieve_header( $response, 'date' ) );
			$skew = $date ? abs( time() - $date ) : 0;

			if ( $skew > MINUTE_IN_SECONDS ) {
				// translators: %1$s is the error message, %2$d is a number of seconds.
				return new WP_Error( 'error', sprintf( __( '%1$s (The server clock is off by %2$d seconds, which stops the connection from working.)', 'wp-fusion-lite' ), $result->get_error_message(), $skew ) );
			}
		}

		return $result;
	}

	/**
	 * Refreshes the access token of a migrated connection. The refresh token is replaced each time.
	 *
	 * @since 3.48.5
	 *
	 * @param string $failed_token The access token that Salesforce rejected.
	 * @return string|WP_Error Access token or error.
	 */
	private function refresh_rotating_token( $failed_token ) {

		if ( wpf_is_staging_mode() ) {
			return new WP_Error( 'error', __( 'The Salesforce access token was not refreshed, because WP Fusion is in staging mode.', 'wp-fusion-lite' ) );
		}

		$locked = $this->tokens->lock();

		try {

			$tokens = $this->tokens->read_fresh();

			// Another request refreshed it while we were waiting.
			if ( $failed_token && $tokens && $failed_token !== $tokens['access_token'] ) {
				$this->get_params( $tokens['access_token'] );
				return $tokens['access_token'];
			}

			if ( ! $locked || ! $tokens ) {
				return new WP_Error( 'error', __( 'Error refreshing access token: another request is still refreshing it.', 'wp-fusion-lite' ) );
			}

			if ( 'DPoP' === $tokens['token_type'] && ! $this->dpop->is_supported() ) {
				return new WP_Error( 'error', __( 'Error refreshing access token: your server is missing the PHP OpenSSL extension, which your Salesforce connection uses. Please ask your host to enable it.', 'wp-fusion-lite' ) );
			}

			$nonce = $tokens['nonce'];

			$body = $this->request_token(
				array(
					'grant_type'    => 'refresh_token',
					'client_id'     => $this->client_id,
					'client_secret' => $this->client_secret,
					'refresh_token' => $tokens['refresh_token'],
				),
				'DPoP' === $tokens['token_type'],
				$nonce
			);

			if ( is_wp_error( $body ) ) {
				return new WP_Error( 'error', 'Error refreshing access token: ' . $body->get_error_message() );
			}

			$current = $this->tokens->read_fresh();

			// An administrator reset or reconnected Salesforce while it was answering.
			if ( ! $current || $current['access_token'] !== $tokens['access_token'] ) {
				return new WP_Error( 'error', __( 'Error refreshing access token: the Salesforce connection was changed in the meantime.', 'wp-fusion-lite' ) );
			}

			$refresh_token = $body->refresh_token ? $body->refresh_token : $tokens['refresh_token'];

			$this->tokens->save( $body->access_token, $refresh_token, $tokens['token_type'], $nonce );
			$this->get_params( $body->access_token );

			return $body->access_token;

		} finally {

			if ( $locked ) {
				$this->tokens->unlock();
			}
		}
	}

	/**
	 * Whether Salesforce rejected the access token, or the proof sent with it.
	 *
	 * @since 3.48.5
	 *
	 * @param mixed $body The decoded response body.
	 * @return bool
	 */
	private function is_rejected_token( $body ) {

		if ( ! is_array( $body ) || empty( $body[0]->errorCode ) ) {
			return false;
		}

		return 'INVALID_AUTH_HEADER' === $body[0]->errorCode || ( 'INVALID_SESSION_ID' === $body[0]->errorCode && false !== strpos( $body[0]->message, 'expired' ) );
	}

	/**
	 * Refreshes the token and sends a failed request again, once.
	 *
	 * @since 3.48.5
	 *
	 * @param array  $args The request arguments.
	 * @param string $url  The request URL.
	 * @return array|WP_Error The response.
	 */
	private function retry_with_new_token( $args, $url ) {

		$parts        = explode( ' ', $args['headers']['Authorization'] );
		$access_token = $this->refresh_token( end( $parts ) );

		if ( is_wp_error( $access_token ) ) {
			return $access_token;
		}

		$args['headers']['Authorization'] = $this->get_token_type() . ' ' . $access_token;
		$args['wpf_sf_refreshed']         = true;

		unset( $args['headers']['DPoP'] );

		return wp_remote_request( $url, $args );
	}

	/**
	 * Refresh an access token from a refresh token
	 *
	 * @since  3.38.17
	 * @since  3.48.5 Added the $failed_token parameter.
	 *
	 * @param  string $failed_token Optional. The access token that Salesforce rejected.
	 * @return string|WP_Error Access token or error.
	 */
	public function refresh_token( $failed_token = '' ) {

		if ( $this->tokens->get() && $this->is_migrated() ) {
			return $this->refresh_rotating_token( $failed_token );
		}

		$refresh_token = wpf_get_option( 'sf_refresh_token' );

		if ( ! empty( $refresh_token ) ) {

			// New OAuth flow since 3.38.17.

			$params = array(
				'user-agent' => 'WP Fusion; ' . home_url(),
				'body'       => array(
					'grant_type'    => 'refresh_token',
					'client_id'     => $this->client_id,
					'client_secret' => $this->client_secret,
					'refresh_token' => $refresh_token,
				),
			);

			// Prevent the error handling looping on itself.
			remove_filter( 'http_response', array( $this, 'handle_http_response' ), 50, 3 );

			$response = wp_remote_post( $this->auth_url, $params );

			add_filter( 'http_response', array( $this, 'handle_http_response' ), 50, 3 );

			$body = WPF_CRM_Base::parse_oauth_token_response( $response );

			if ( is_wp_error( $body ) ) {
				return new WP_Error( 'error', 'Error refreshing access token: ' . $body->get_error_message() );
			}

			$this->get_params( $body->access_token );

			wp_fusion()->settings->set( 'sf_access_token', $body->access_token );

			// Salesforce can replace the refresh token, which retires the old one.
			if ( $body->refresh_token ) {
				wp_fusion()->settings->set( 'sf_refresh_token', $body->refresh_token );
			}

			return $body->access_token;

		} else {

			// Old password based refresh, for people who haven't re-authorized via OAuth yet.

			$token    = wpf_get_option( 'sf_combined_token' );
			$username = wpf_get_option( 'sf_username' );

			$auth_args = array(
				'grant_type'    => 'password',
				'client_id'     => '3MVG9CEn_O3jvv0xMf5rhesocmw9vf_OV6x9fHYfh4bnqRC1zUohKbulHXLyuMdCaXEliMqXtW6XVAMiNa55K',
				'client_secret' => '6100590890846411326',
				'username'      => rawurlencode( $username ),
				'password'      => rawurlencode( htmlspecialchars_decode( $token ) ),
			);

			$auth_url = add_query_arg( $auth_args, $this->auth_url );
			$response = wp_remote_post( $auth_url );

			$body = WPF_CRM_Base::parse_oauth_token_response( $response, array( 'instance_url' ) );

			if ( is_wp_error( $body ) ) {
				return $body;
			}

			wp_fusion()->settings->set( 'sf_access_token', $body->access_token );
			wp_fusion()->settings->set( 'sf_instance_url', $body->instance_url );

			// Set params for subsequent ops.
			$this->get_params( $body->access_token );

			return $body->access_token;

		}
	}

	/**
	 * Puts the body of an error response in the usual format.
	 *
	 * The API sends a list of errors, each with a code and a message. A proxy or
	 * the login server can send something else, or nothing at all.
	 *
	 * @since 3.48.5
	 *
	 * @param mixed $body The decoded response body.
	 * @return array A list with at least one error.
	 */
	private function normalize_errors( $body ) {

		$error   = is_array( $body ) ? reset( $body ) : $body;
		$error   = is_object( $error ) ? get_object_vars( $error ) : array();
		$code    = isset( $error['errorCode'] ) && is_string( $error['errorCode'] ) ? $error['errorCode'] : '';
		$message = '';

		foreach ( array( 'message', 'error_description', 'error' ) as $key ) {
			if ( ! empty( $error[ $key ] ) && is_string( $error[ $key ] ) ) {
				$message = $error[ $key ];
				break;
			}
		}

		return array(
			(object) array(
				'errorCode' => $code,
				'message'   => $message,
			),
		);
	}

	/**
	 * Check HTTP Response for errors and return WP_Error if found
	 *
	 * @access public
	 * @return HTTP Response
	 */
	public function handle_http_response( $response, $args, $url ) {

		if ( strpos( $url, 'salesforce' ) !== false && 'WP Fusion; ' . home_url() === $args['user-agent'] ) {

			$response_code    = wp_remote_retrieve_response_code( $response );
			$response_message = wp_remote_retrieve_response_message( $response );
			$body             = json_decode( wp_remote_retrieve_body( $response ) );
			$body             = (int) $response_code >= 400 ? $this->normalize_errors( $body ) : $body;

			if ( 401 === $response_code && $this->tokens->get() && $this->is_migrated() && $this->is_rejected_token( $body ) ) {

				if ( empty( $args['wpf_sf_refreshed'] ) ) {
					$response = $this->retry_with_new_token( $args, $url );
				} else {
					$response = new WP_Error( 403, 'Invalid API credentials: ' . $body[0]->message );
				}
			} elseif ( 401 === $response_code && 'INVALID_SESSION_ID' === $body[0]->errorCode ) {

				if ( strpos( $body[0]->message, 'expired' ) !== false ) {

					// Refresh the access token.
					$access_token = $this->refresh_token();

					if ( is_wp_error( $access_token ) ) {
						return $access_token;
					}

					$args['headers']['Authorization'] = 'Bearer ' . $access_token;

					$response = wp_remote_request( $url, $args );

				} else {
					// For example: "This session is not valid for use with the REST API".
					$response = new WP_Error( 403, 'Invalid API credentials: ' . $body[0]->message );
				}
			} elseif ( 'Not Found' === $response_message && 'GET' !== $args['method'] ) {

				// For updates to deleted or merged contacts, this will trigger a re-lookup by email address.
				$response = new WP_Error( 'not_found', 'Not found: ' . $body[0]->message );

			} elseif ( $response_code != 200 && $response_code != 201 && $response_code != 204 && ! empty( $response_message ) ) {

				if ( is_array( $body ) && ! empty( $body[0] ) && ! empty( $body[0]->message ) ) {

					$response_message = $response_message . ' - ' . $body[0]->message;

				} elseif ( is_object( $body ) && isset( $body->error_description ) ) {

					$response_message = $response_message . ' - ' . $body->error_description;

				}

				$response = new WP_Error( (int) $response_code, $response_message );

			} elseif ( isset( $body->{'compositeResponse'} ) ) {

				// Composite requests (like from Enhanced Ecommerce) have errors in an array.

				$errors = array();

				foreach ( $body->{'compositeResponse'} as $res ) {

					if ( 200 !== $res->{'httpStatusCode'} && 201 !== $res->{'httpStatusCode'} ) {
						$errors[] = '<pre>' . wpf_print_r( $res->body, true ) . '</pre>';
					}
				}

				if ( ! empty( $errors ) ) {
					return new WP_Error( 'error', implode( '', $errors ) );
				}
			}
		}

		return $response;
	}


	/**
	 * Gets params for API calls
	 *
	 * @access  public
	 * @return  array Params
	 */
	public function get_params( $access_token = null ) {

		// Get saved data from DB.
		if ( empty( $access_token ) ) {
			$access_token = wpf_get_option( 'sf_access_token' );
		}

		$this->params = array(
			'user-agent' => 'WP Fusion; ' . home_url(),
			'timeout'    => 20,
			'headers'    => array(
				'Authorization' => $this->get_token_type() . ' ' . $access_token,
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			),
		);

		$this->instance_url = apply_filters( 'wpf_salesforce_instance_url', wpf_get_option( 'sf_instance_url' ) );
		$this->object_type  = apply_filters( 'wpf_crm_object_type', wpf_get_option( 'sf_object_type', $this->object_type ) ); // set it again in case it's changed.

		return $this->params;
	}


	/**
	 * Check a record ID before it goes into a query or a URL.
	 *
	 * Salesforce record IDs are 15 or 18 letters and numbers.
	 *
	 * @since 3.48.4
	 *
	 * @param mixed  $id   The record ID.
	 * @param string $code The error code. With "not_found", WP Fusion looks the contact up again by email.
	 * @return true|WP_Error True if the ID is valid, or an error.
	 */
	private function check_id( $id, $code = 'not_found' ) {

		if ( is_string( $id ) && preg_match( '/^[a-z0-9]{15}(?:[a-z0-9]{3})?$/iD', $id ) ) {
			return true;
		}

		return new WP_Error( $code, 'Invalid Salesforce ID: ' . esc_html( is_scalar( $id ) ? (string) $id : gettype( $id ) ) );
	}

	/**
	 * Escape text for a quoted string in a SOQL query, and encode it for the URL.
	 *
	 * @since 3.48.4
	 *
	 * @link https://developer.salesforce.com/docs/atlas.en-us.soql_sosl.meta/soql_sosl/sforce_api_calls_soql_select_reservedcharacters.htm
	 *
	 * @param string $value The text.
	 * @return string The escaped and encoded text.
	 */
	private function escape_soql( $value ) {
		return rawurlencode( addcslashes( $value, "\\'" ) );
	}

	/**
	 * Test the connection.
	 *
	 * @since  3.2.0
	 *
	 * @param  string $instance_url The instance url.
	 * @param  string $access_token The access token.
	 * @param  bool   $test         Whether to test the connection.
	 * @return bool|WP_Error The connection result.
	 */
	public function connect( $instance_url = null, $access_token = null, $test = false ) {

		if ( ! $this->params ) {
			$this->get_params( $access_token );
		}

		if ( ! $test ) {
			return true;
		}

		$response = wp_remote_get( $this->instance_url . '/services/data/v' . $this->api_version . '/search/', $this->params );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return true;
	}


	/**
	 * Performs initial sync once connection is configured
	 *
	 * @access public
	 * @return bool
	 */
	public function sync() {

		if ( is_wp_error( $this->connect() ) ) {
			return false;
		}

		$this->sync_objects();
		$this->sync_tags();
		$this->sync_crm_fields();
		$this->sync_record_types();

		do_action( 'wpf_sync' );

		return true;
	}

	/**
	 * Gets all available objects and saves them to options.
	 *
	 * @since 3.41.6
	 *
	 * @return array Objects.
	 */
	public function sync_objects() {

		$response = wp_remote_get( $this->instance_url . '/services/data/v' . $this->api_version . '/sobjects/', $this->get_params() );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ) );

		$objects = array();

		foreach ( $body->sobjects as $object ) {

			if ( $object->createable && $object->searchable && $object->updateable ) {
				$objects[ $object->name ] = $object->{'labelPlural'};
			}
		}

		update_option( 'wpf_salesforce_objects', $objects, false );

		return $objects;
	}

	/**
	 * Gets all available tags and saves them to options
	 *
	 * @access public
	 * @return array Lists
	 */
	public function sync_tags() {

		if ( ! $this->params ) {
			$this->get_params();
		}

		$available_tags = array();

		$tag_type = wpf_get_option( 'sf_tag_type', 'Topics' );

		if ( 'Topics' === $tag_type ) {

			$continue   = true;
			$query_args = array( 'q' => 'SELECT%20Name,%20Id%20from%20Topic' );
			$url        = $this->instance_url . '/services/data/v' . $this->api_version . '/query';

			while ( $continue ) {

				$request  = add_query_arg( $query_args, $url );
				$response = wp_remote_get( $request, $this->params );

				if ( is_wp_error( $response ) ) {

					// For accounts without topics.
					if ( strpos( $response->get_error_message(), "'Topic' is not supported" ) !== false ) {
						return array();
					}

					return $response;
				}

				$response = json_decode( wp_remote_retrieve_body( $response ) );

				if ( ! empty( $response->records ) ) {

					foreach ( $response->records as $tag ) {
						$available_tags[ $tag->Id ] = $tag->Name;
					}
				}

				if ( ! empty( $response->{'nextRecordsUrl'} ) ) {
					$url = $this->instance_url . $response->{'nextRecordsUrl'};
				} else {
					$continue = false;
				}
			}
		} elseif ( 'Picklist' === $tag_type ) {

			$request  = $this->instance_url . '/services/data/v' . $this->api_version . '/sobjects/' . $this->object_type . '/describe/';
			$response = wp_remote_get( $request, $this->params );

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$response = json_decode( wp_remote_retrieve_body( $response ) );

			foreach ( $response->fields as $field ) {

				if ( wpf_get_option( 'sf_tag_picklist' ) === $field->name ) {

					if ( 'multipicklist' !== $field->type ) {
						return new WP_Error( 'error', 'The selected field ' . $field->name . ' is not a <code>multipicklist</code> field.' );
					}

					foreach ( $field->{'picklistValues'} as $value ) {
						$available_tags[ $value->label ] = $value->label;
					}

					break;
				}
			}
		} else {

			$query_args = array( 'q' => 'SELECT%20Name,%20Id%20from%20TagDefinition' );

			$request = add_query_arg( $query_args, $this->instance_url . '/services/data/v' . $this->api_version . '/query' );

			$response = wp_remote_get( $request, $this->params );

			if ( is_wp_error( $response ) ) {

				// For accounts without tags
				if ( strpos( $response->get_error_message(), "'TagDefinition' is not supported" ) !== false ) {
					return array();
				}

				return $response;
			}

			$response = json_decode( wp_remote_retrieve_body( $response ) );

			if ( ! empty( $response->records ) ) {

				foreach ( $response->records as $tag ) {
					$available_tags[ $tag->Id ] = $tag->Name;
				}
			}
		}

		wp_fusion()->settings->set( 'available_tags', $available_tags );

		return $available_tags;
	}


	/**
	 * Loads all custom fields from CRM and merges with local list
	 *
	 * @access public
	 * @return array CRM Fields
	 */
	public function sync_crm_fields() {

		if ( ! $this->params ) {
			$this->get_params();
		}

		$standard_fields  = array();
		$custom_fields    = array();
		$read_only_fields = array();
		$required_fields  = array();

		$request  = $this->instance_url . '/services/data/v' . $this->api_version . '/sobjects/' . $this->object_type . '/describe/';
		$response = wp_remote_get( $request, $this->params );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$response = json_decode( wp_remote_retrieve_body( $response ) );

		foreach ( $response->fields as $field ) {

			if ( false === $field->updateable ) {
				$field->label      .= ' (' . __( 'read only', 'wp-fusion-lite' ) . ')';
				$read_only_fields[] = $field->name;
			}

			if ( 'address' === $field->type ) {
				$field->label .= ' (' . __( 'compound field', 'wp-fusion-lite' ) . ')';
			}

			if ( true === $field->custom ) {
				$custom_fields[ $field->name ] = $field->label;
			} else {
				$standard_fields[ $field->name ] = $field->label;
			}

			if ( false === $field->nillable && true === $field->createable && false === $field->{'defaultedOnCreate'} ) {
				$required_fields[] = $field->name;
			}
		}

		asort( $standard_fields );
		asort( $custom_fields );

		$crm_fields = array(
			'Standard Fields' => $standard_fields,
			'Custom Fields'   => $custom_fields,
		);

		wp_fusion()->settings->set( 'crm_fields', $crm_fields );
		wp_fusion()->settings->set( 'read_only_fields', $read_only_fields );
		wp_fusion()->settings->set( 'required_fields', $required_fields );

		return $crm_fields;
	}

	/**
	 * Gets all available record types for the selected object
	 *
	 * @since  3.44.14
	 *
	 * @return array Record Types
	 */
	public function sync_record_types() {

		$record_types = array();

		$request  = $this->instance_url . '/services/data/v' . $this->api_version . '/sobjects/' . $this->object_type . '/describe/';
		$response = wp_remote_get( $request, $this->get_params() );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$response = json_decode( wp_remote_retrieve_body( $response ) );

		if ( ! empty( $response->{'recordTypeInfos'} ) ) {
			foreach ( $response->{'recordTypeInfos'} as $record_type ) {
				if ( $record_type->available && ! $record_type->master ) {
					$record_types[ $record_type->{'recordTypeId'} ] = $record_type->name;
				}
			}
		}

		update_option( 'wpf_salesforce_record_types', $record_types, false );

		return $record_types;
	}


	/**
	 * Gets contact ID for a user based on email address
	 *
	 * @access public
	 * @return int Contact ID
	 */
	public function get_contact_id( $email_address ) {

		if ( ! $this->params ) {
			$this->get_params();
		}

		// Allow using a different field than email address for lookups.

		$lookup_field = wp_fusion()->crm->get_crm_field( 'user_email', 'Email' );

		$lookup_field = apply_filters( 'wpf_salesforce_lookup_field', $lookup_field );

		$email_address = $this->escape_soql( $email_address );

		$query_args = array( 'q' => "SELECT Id from {$this->object_type} WHERE {$lookup_field} = '{$email_address}'" );

		$query_args = apply_filters( 'wpf_salesforce_query_args', $query_args, 'get_contact_id', $email_address );

		$request = add_query_arg( $query_args, $this->instance_url . '/services/data/v' . $this->api_version . '/query' );

		$response = wp_remote_get( $request, $this->params );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$response = json_decode( wp_remote_retrieve_body( $response ) );

		if ( empty( $response ) || empty( $response->records ) ) {
			return false;
		}

		return $response->records[0]->Id;
	}


	/**
	 * Gets all tags currently applied to the user, also update the list of available tags
	 *
	 * @param string $contact_id Salesforce contact ID.
	 * @return array|WP_Error Tags
	 */
	public function get_tags( $contact_id ) {

		$valid = $this->check_id( $contact_id );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		if ( ! $this->params ) {
			$this->get_params();
		}

		$contact_tags = array();
		$tag_type     = wpf_get_option( 'sf_tag_type', 'Topics' );

		if ( 'Topics' === $tag_type ) {

			$query_args = array( 'q' => "SELECT TopicId from TopicAssignment WHERE EntityId = '" . $contact_id . "'" );

			$query_args = apply_filters( 'wpf_salesforce_query_args', $query_args, 'get_topics', $contact_id );

			$request = add_query_arg( $query_args, $this->instance_url . '/services/data/v' . $this->api_version . '/query' );

			$response = wp_remote_get( $request, $this->params );

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$response = json_decode( wp_remote_retrieve_body( $response ) );

			if ( empty( $response ) || empty( $response->records ) ) {
				return $contact_tags;
			}

			foreach ( $response->records as $tag ) {
				$contact_tags[] = $tag->{'TopicId'};
			}
		} elseif ( 'Personal' === $tag_type || 'Public' === $tag_type ) {

			$query_args = array( 'q' => "SELECT TagDefinitionId from ContactTag WHERE ItemId = '" . $contact_id . "'" );

			$query_args = apply_filters( 'wpf_salesforce_query_args', $query_args, 'get_tags', $contact_id );

			$request = add_query_arg( $query_args, $this->instance_url . '/services/data/v' . $this->api_version . '/query' );

			$response = wp_remote_get( $request, $this->params );

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$response = json_decode( wp_remote_retrieve_body( $response ) );

			if ( empty( $response ) || empty( $response->records ) ) {
				return $contact_tags;
			}

			foreach ( $response->records as $tag ) {

				$contact_tags[] = $tag->{'TagDefinitionId'};

			}
		} elseif ( 'Picklist' === $tag_type ) {

			$tags_field = wpf_get_option( 'sf_tag_picklist' );

			$response = wp_remote_get( $this->instance_url . '/services/data/v' . $this->api_version . '/sobjects/' . $this->object_type . '/' . $contact_id, $this->params );

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$body = json_decode( wp_remote_retrieve_body( $response ) );

			if ( ! empty( $body->{ $tags_field } ) ) {
				$contact_tags = explode( ';', $body->{ $tags_field } );
			}
		}

		return $contact_tags;
	}

	/**
	 * Applies tags to a contact
	 *
	 * @access public
	 * @return bool|WP_Error
	 */
	public function apply_tags( $tags, $contact_id ) {

		$valid = $this->check_id( $contact_id );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$params = $this->get_params();

		$tag_type = wpf_get_option( 'sf_tag_type', 'Topics' );

		if ( 'Topics' === $tag_type ) {

			foreach ( $tags as $tag_id ) {

				$body = array(
					'EntityId' => $contact_id,
					'TopicId'  => $tag_id,
				);

				$params['body'] = wp_json_encode( $body );

				$response = wp_remote_post( $this->instance_url . '/services/data/v' . $this->api_version . '/sobjects/TopicAssignment/', $params );

			}
		} elseif ( 'Picklist' === $tag_type ) {

			$current_tags = $this->get_tags( $contact_id );

			if ( is_wp_error( $current_tags ) ) {
				$current_tags = array(); // if loading them failed for some reason.
			}

			// Filter out tags that already exist on the contact.
			$tags_to_apply = array_diff( $tags, $current_tags );

			// If no new tags to apply, return early.
			if ( empty( $tags_to_apply ) ) {
				return true;
			}

			// Merge current tags with new tags.
			$tags  = array_merge( $current_tags, $tags_to_apply );
			$tags  = implode( ';', array_filter( $tags ) );
			$field = wpf_get_option( 'sf_tag_picklist' );

			$data = array( $field => $tags );

			$params['body']   = wp_json_encode( $data );
			$params['method'] = 'PATCH';

			$response = wp_remote_request( $this->instance_url . '/services/data/v' . $this->api_version . '/sobjects/' . $this->object_type . '/' . $contact_id, $params );

		} else {

			foreach ( $tags as $tag_id ) {

				$label = wp_fusion()->user->get_tag_label( $tag_id );

				$body = array(
					'Type'   => $tag_type,
					'ItemID' => $contact_id,
					'Name'   => $label,
				);

				$params['body'] = wp_json_encode( $body );

				$response = wp_remote_post( $this->instance_url . '/services/data/v' . $this->api_version . '/sobjects/ContactTag/', $params );

			}
		}

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return true;
	}

	/**
	 * Removes tags from a contact
	 *
	 * @access public
	 * @return bool|WP_Error
	 */
	public function remove_tags( $tags, $contact_id ) {

		$valid = $this->check_id( $contact_id );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$params               = $this->get_params();
		$sf_tag_ids_to_remove = array();

		// First get the tag type.
		$tag_type = wpf_get_option( 'sf_tag_type', 'Topics' );

		if ( 'Topics' === $tag_type ) {

			$query_args = array( 'q' => "SELECT Id, TopicId from TopicAssignment WHERE EntityId = '" . $contact_id . "'" );
			$request    = add_query_arg( $query_args, $this->instance_url . '/services/data/v' . $this->api_version . '/query' );

			$response = wp_remote_get( $request, $this->params );

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$response = json_decode( wp_remote_retrieve_body( $response ) );

			if ( empty( $response ) || empty( $response->records ) ) {
				return false;
			}

			foreach ( $response->records as $tag ) {

				if ( in_array( $tag->TopicId, $tags ) ) {
					$sf_tag_ids_to_remove[] = $tag->Id;
				}
			}

			if ( ! empty( $sf_tag_ids_to_remove ) ) {

				$params['method'] = 'DELETE';

				foreach ( $sf_tag_ids_to_remove as $tag_id ) {

					$response = wp_remote_request( $this->instance_url . '/services/data/v' . $this->api_version . '/sobjects/TopicAssignment/' . rawurlencode( $tag_id ), $params );

					if ( is_wp_error( $response ) ) {
						return $response;
					}
				}
			}
		} elseif ( 'Picklist' === $tag_type ) {

			$current_tags = $this->get_tags( $contact_id );

			$tags = array_diff( $current_tags, $tags );

			$tags = implode( ';', array_filter( $tags ) );

			$data = array(
				wpf_get_option( 'sf_tag_picklist' ) => $tags,
			);

			$params['body']   = wp_json_encode( $data );
			$params['method'] = 'PATCH';

			$response = wp_remote_request( $this->instance_url . '/services/data/v' . $this->api_version . '/sobjects/' . $this->object_type . '/' . $contact_id, $params );
		} else {

			$query_args = array( 'q' => "SELECT Id, TagDefinitionId from ContactTag WHERE ItemId = '" . $contact_id . "'" );
			$request    = add_query_arg( $query_args, $this->instance_url . '/services/data/v' . $this->api_version . '/query' );

			$response = wp_remote_get( $request, $this->params );

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$response = json_decode( wp_remote_retrieve_body( $response ) );

			if ( empty( $response ) || empty( $response->records ) ) {
				return false;
			}

			foreach ( $response->records as $tag ) {

				if ( in_array( $tag->TagDefinitionId, $tags ) ) {
					$sf_tag_ids_to_remove[] = $tag->Id;
				}
			}

			if ( ! empty( $sf_tag_ids_to_remove ) ) {

				$params['method'] = 'DELETE';

				foreach ( $sf_tag_ids_to_remove as $tag_id ) {

					$response = wp_remote_request( $this->instance_url . '/services/data/v' . $this->api_version . '/sobjects/ContactTag/' . rawurlencode( $tag_id ), $params );

					if ( is_wp_error( $response ) ) {
						return $response;
					}
				}
			}
		}

		return true;
	}


	/**
	 * Adds a new contact
	 *
	 * @access public
	 * @return int Contact ID
	 */
	public function add_contact( $data ) {

		$params = $this->get_params();

		// LastName and RecordType are required to create a new contact.
		if ( 'Contact' === $this->object_type ) {

			if ( ! isset( $data['LastName'] ) ) {
				$data['LastName'] = 'unknown';
			}

			if ( ! isset( $data['RecordTypeId'] ) && wpf_get_option( 'sf_record_type' ) ) {
				$data['RecordTypeId'] = wpf_get_option( 'sf_record_type' );
			}
		}

		// Since 3.41.45 we support checking against all required fields.
		$required_fields = wpf_get_option( 'required_fields', array() );

		foreach ( $required_fields as $field ) {

			if ( ! array_key_exists( $field, $data ) ) {
				$data[ $field ] = '-';
			}
		}

		$default_account = wpf_get_option( 'salesforce_account' );

		if ( ! empty( $default_account ) ) {
			$data['accountId'] = $default_account;
		}

		// format_field_value() can pass empty values for updates, but we can't create
		// a contact with empty values, so we'll remove them here.
		$data = array_filter( $data );

		$params['body'] = wp_json_encode( $data );
		$response       = wp_remote_post( $this->instance_url . '/services/data/v' . $this->api_version . '/sobjects/' . $this->object_type . '/', $params );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ) );

		return $body->id;
	}

	/**
	 * Update contact
	 *
	 * @access public
	 * @return bool|WP_Error
	 */
	public function update_contact( $contact_id, $data ) {

		$valid = $this->check_id( $contact_id );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$params = $this->get_params();

		foreach ( $data as $key => $value ) {
			// Allows erasing fields during updates.
			if ( '' === $value ) {
				$data[ $key ] = null;
			}

			if ( is_array( $value ) ) {
				// Salesforce can't handle arrays.
				$value = implode( ';', array_filter( $value ) );
			}
		}

		$params['body']   = wp_json_encode( $data );
		$params['method'] = 'PATCH';

		$response = wp_remote_request( $this->instance_url . '/services/data/v' . $this->api_version . '/sobjects/' . $this->object_type . '/' . $contact_id, $params );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return true;
	}

	/**
	 * Loads a contact and updates local user meta
	 *
	 * @access public
	 * @return array|WP_Error User meta data that was returned
	 */
	public function load_contact( $contact_id ) {

		$valid = $this->check_id( $contact_id );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		if ( ! $this->params ) {
			$this->get_params();
		}

		$response = wp_remote_get( $this->instance_url . '/services/data/v' . $this->api_version . '/sobjects/' . $this->object_type . '/' . $contact_id, $this->params );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$user_meta      = array();
		$contact_fields = wpf_get_option( 'contact_fields' );
		$body           = json_decode( wp_remote_retrieve_body( $response ), true );

		foreach ( $contact_fields as $field_id => $field_data ) {

			if ( $field_data['active'] && array_key_exists( $field_data['crm_field'], $body ) ) {

				if ( 'multiselect' === $field_data['type'] || 'checkboxes' == $field_data['type'] ) {
					$user_meta[ $field_id ] = explode( ';', $body[ $field_data['crm_field'] ] );
				} elseif ( 'checkbox' === $field_data['type'] && false === $body[ $field_data['crm_field'] ] ) {
					$user_meta[ $field_id ] = null; // this lets us pass the is_null() check in WPF_User::set_user_meta() and load the empty value.
				} else {
					$user_meta[ $field_id ] = $body[ $field_data['crm_field'] ];
				}
			}
		}

		return $user_meta;
	}


	/**
	 * Gets a list of contact IDs based on tag
	 *
	 * @access public
	 * @return array|WP_Error Contact IDs returned
	 */
	public function load_contacts( $tag = false ) {

		if ( ! $this->params ) {
			$this->get_params();
		}

		$contact_ids = array();

		$tag_type = wpf_get_option( 'sf_tag_type', 'Topics' );

		// Topics and tags are record IDs. Picklist tags are text.
		$valid = $tag && 'Picklist' !== $tag_type ? $this->check_id( $tag, 'error' ) : true;
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		// Limited to 2000 contacts right now
		if ( 'Topics' === $tag_type ) {
			if ( ! $tag ) {
				$query_args = array( 'q' => 'SELECT EntityId from TopicAssignment' );
			} else {
				$query_args = array( 'q' => "SELECT EntityId from TopicAssignment WHERE TopicId = '" . $tag . "'" );
			}

			$query_args = apply_filters( 'wpf_salesforce_query_args', $query_args, 'load_contacts', $tag );

			$request = add_query_arg( $query_args, $this->instance_url . '/services/data/v' . $this->api_version . '/query' );

			$response = wp_remote_get( $request, $this->params );

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$response = json_decode( wp_remote_retrieve_body( $response ) );

			if ( ! empty( $response->records ) ) {

				foreach ( $response->records as $contact ) {
					$contact_ids[] = $contact->EntityId;
				}
			}
		} elseif ( 'Personal' === $tag_type || 'Public' === $tag_type ) {
			if ( ! $tag ) {
				$query_args = array( 'q' => 'SELECT ItemId, TagDefinitionId from ContactTag' );
			} else {
				$query_args = array( 'q' => "SELECT ItemId, TagDefinitionId from ContactTag where TagDefinitionId = '" . $tag . "'" );
			}

			$query_args = apply_filters( 'wpf_salesforce_query_args', $query_args, 'load_contacts', $tag );

			$request = add_query_arg( $query_args, $this->instance_url . '/services/data/v' . $this->api_version . '/query' );

			$response = wp_remote_get( $request, $this->params );
			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$response = json_decode( wp_remote_retrieve_body( $response ) );

			if ( ! empty( $response->records ) ) {

				foreach ( $response->records as $contact ) {
					$contact_ids[] = $contact->{'ItemId'};
				}
			}
		} elseif ( 'Picklist' === $tag_type ) {

			$tags_field = wpf_get_option( 'sf_tag_picklist' );

			if ( ! $tag ) {
				$query_args = array( 'q' => 'SELECT Id from Contact' );
			} else {
				$query_args = array( 'q' => "SELECT Id from Contact where {$tags_field} includes ('{$this->escape_soql( $tag )}')" );
			}

			$query_args = apply_filters( 'wpf_salesforce_query_args', $query_args, 'load_contacts', $tag );

			$request  = add_query_arg( $query_args, $this->instance_url . '/services/data/v' . $this->api_version . '/query' );
			$response = wp_remote_get( $request, $this->params );

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$response = json_decode( wp_remote_retrieve_body( $response ) );

			if ( ! empty( $response->records ) ) {

				foreach ( $response->records as $contact ) {

					$contact_ids[] = $contact->{'Id'};

				}
			}
		}

		return array_unique( $contact_ids );
	}
}
