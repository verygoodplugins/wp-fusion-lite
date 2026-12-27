<?php

class WPF_NationBuilder_Admin {

	private $slug;
	private $name;
	private $crm;

	/**
	 * Get things started
	 *
	 * @access  public
	 * @since   1.0
	 */
	public function __construct( $slug, $name, $crm ) {

		$this->slug = $slug;
		$this->name = $name;
		$this->crm  = $crm;

		// Settings
		add_filter( 'wpf_configure_settings', array( $this, 'register_connection_settings' ), 15, 2 );
		add_action( 'show_field_nationbuilder_header_begin', array( $this, 'show_field_nationbuilder_header_begin' ), 10, 2 );

		// AJAX
		add_action( 'wp_ajax_wpf_test_connection_' . $this->slug, array( $this, 'test_connection' ) );

		if ( wpf_get_option( 'crm' ) == $this->slug ) {
			$this->init();
		}

		// OAuth
		add_action( 'admin_init', array( $this, 'maybe_oauth_complete' ) );
	}

	/**
	 * Gets the OAuth URL for the initial connection.
	 *
	 * If we're using the WP Fusion app, send the request through wpfusion.com,
	 * otherwise allow a custom app.
	 *
	 * @since  3.38.44
	 *
	 * @return string The URL.
	 */
	public function get_oauth_url() {

		$admin_url = str_replace( 'http://', 'https://', get_admin_url() ); // must be HTTPS for the redirect to work.

		$args = array(
			'redirect'  => rawurlencode( $admin_url . 'options-general.php?page=wpf-settings' ),
			'action'    => "wpf_get_{$this->slug}_token",
			'slug'      => wpf_get_option( 'nationbuilder_slug', 'unknown' ),
			'version'   => 'v2',
			'wpf_state' => wp_create_nonce( 'wpf_oauth_' . $this->slug ),
		);

		return apply_filters( "wpf_{$this->slug}_auth_url", add_query_arg( $args, 'https://wpfusion.com/oauth/' ) );
	}

	/**
	 * Hooks to run when this CRM is selected as active
	 *
	 * @access  public
	 * @since   1.0
	 */
	public function init() {

		add_filter( 'wpf_initialize_options_contact_fields', array( $this, 'add_default_fields' ), 10 );
	}

	/**
	 * Hooks to run when this CRM is selected as active
	 *
	 * @access  public
	 * @since   1.0
	 */
	public function maybe_oauth_complete() {

		if ( isset( $_GET['code'] ) && isset( $_GET['slug'] ) && isset( $_GET['state'] ) && 'wpfnationbuilder' === $_GET['state'] ) {

			$slug = sanitize_text_field( wp_unslash( $_GET['slug'] ) );

			if ( ! WPF_CRM_Base::verify_oauth_return( $this->slug, $this->name, 'https://' . $slug . '.nationbuilder.com', array( '.nationbuilder.com' ) ) ) {
				return;
			}

			$code    = sanitize_text_field( wp_unslash( $_GET['code'] ) );
			$version = isset( $_GET['version'] ) ? sanitize_text_field( wp_unslash( $_GET['version'] ) ) : '';
			$is_v2   = ( 'v2' === $version );

			$redirect_uri = apply_filters( 'wpf_nationbuilder_token_redirect_uri', 'https://wpfusion.com/oauth/?action=wpf_get_nationbuilder_token' );

			// Use v2 credentials when the OAuth helper confirms v2 flow.
			$client_id     = $is_v2 ? $this->crm->client_id_v2 : $this->crm->client_id;
			$client_secret = $is_v2 ? $this->crm->client_secret_v2 : $this->crm->client_secret;

			$body = array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'client_id'     => $client_id,
				'client_secret' => $client_secret,
				'redirect_uri'  => $redirect_uri,
			);

			wpf_log( 'info', 0, 'Requesting authorization token from NationBuilder:', array( 'meta_array_nofilter' => $body ) );

			$params = array(
				'timeout'    => 30,
				'user-agent' => 'WP Fusion; ' . home_url(),
				'headers'    => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'       => wp_json_encode( $body ),
			);

			$response = wp_safe_remote_post( 'https://' . $slug . '.nationbuilder.com/oauth/token', $params );

			if ( is_wp_error( $response ) ) {
				wp_fusion()->admin_notices->add_notice( 'Error requesting authorization code: ' . $response->get_error_message() );
				wpf_log( 'error', 0, 'Error getting authorization token: ' . $response->get_error_message() );
				return false;
			}

		$body_raw = wp_remote_retrieve_body( $response );

		// Detect Cloudflare challenge pages (bot protection).
		if ( false !== strpos( $body_raw, 'cf-mitigated' ) || false !== strpos( $body_raw, 'cf_chl_opt' ) ) {
			$message = __( 'NationBuilder\'s firewall (Cloudflare) is blocking requests from your server. This usually means your hosting server\'s IP address has a low reputation score. Please contact NationBuilder support and ask them to whitelist your server IP, or try a different hosting provider.', 'wp-fusion-lite' );
			wp_fusion()->admin_notices->add_notice( $message );
			wpf_log( 'error', 0, $message );
			return false;
		}

		$response = WPF_CRM_Base::parse_oauth_token_response( $response );

		if ( is_wp_error( $response ) ) {
			return WPF_CRM_Base::oauth_return_failed( $this->name, $response );
		}

			wp_fusion()->settings->set( 'nationbuilder_slug', $slug );
			wp_fusion()->settings->set( 'nationbuilder_token', $response->access_token );
			wp_fusion()->settings->set( 'nationbuilder_use_v2', $is_v2 );
			wp_fusion()->settings->set( 'crm', $this->slug );

			// Store refresh token and expiry for v2 connections.
			if ( $is_v2 ) {
				if ( ! empty( $response->refresh_token ) ) {
					wp_fusion()->settings->set( 'nationbuilder_refresh_token', $response->refresh_token );
				}

				if ( ! empty( $response->expires_in ) ) {
					wp_fusion()->settings->set( 'nationbuilder_token_expires', time() + (int) $response->expires_in );
				}
			}

			wp_safe_redirect( get_admin_url() . 'options-general.php?page=wpf-settings#setup' );
			exit;

		}
	}


	/**
	 * Loads NationBuilder connection information on settings page
	 *
	 * @access  public
	 * @since   1.0
	 */
	public function register_connection_settings( $settings, $options ) {

		$new_settings = array();

		$new_settings['nationbuilder_header'] = array(
			// translators: %s is the name of the CRM.
			'title'   => sprintf( __( '%s Configuration', 'wp-fusion-lite' ), $this->name ),
			'type'    => 'heading',
			'section' => 'setup',
		);

		$new_settings['nationbuilder_slug'] = array(
			'title'   => __( 'Nation Slug', 'wp-fusion-lite' ),
			'type'    => 'text',
			'section' => 'setup',
			'desc'    => 'Your slug is found in your NationBuilder URL, like https://{slug}.nationbuilder.com/',
		);

		if ( empty( $options['nationbuilder_token'] ) && ! isset( $_GET['code'] ) ) {

			$new_settings['nationbuilder_auth'] = array(
				'title'   => __( 'Authorize', 'wp-fusion-lite' ),
				'type'    => 'oauth_authorize',
				'section' => 'setup',
				'url'     => $this->get_oauth_url(),
				'name'    => $this->name,
				'slug'    => $this->slug,
				'dis'     => true,
			);
		} else {

			$new_settings['nationbuilder_token'] = array(
				'title'       => __( 'Access Token', 'wp-fusion-lite' ),
				'type'        => 'api_validate',
				'section'     => 'setup',
				'class'       => 'api_key',
				'post_fields' => array( 'nationbuilder_token', 'nationbuilder_slug' ),
				'desc'        => '<a href="' . esc_url( $this->get_oauth_url() ) . '">' . sprintf( esc_html__( 'Re-authorize with %s', 'wp-fusion-lite' ), $this->crm->name ) . '</a>',
			);

		}

		$settings = wp_fusion()->settings->insert_setting_after( 'crm', $settings, $new_settings );

		return $settings;
	}



	/**
	 * Loads standard NationBuilder field names and attempts to match them up with standard local ones
	 *
	 * @access  public
	 * @since   1.0
	 */
	public function add_default_fields( $options ) {

		if ( $options['connection_configured'] == true ) {

			require_once __DIR__ . '/nationbuilder-fields.php';

			foreach ( $options['contact_fields'] as $field => $data ) {

				if ( isset( $nationbuilder_fields[ $field ] ) && empty( $options['contact_fields'][ $field ]['crm_field'] ) ) {
					$options['contact_fields'][ $field ] = array_merge( $options['contact_fields'][ $field ], $nationbuilder_fields[ $field ] );
				}
			}
		}

		return $options;
	}


	/**
	 * Puts a div around the Infusionsoft configuration section so it can be toggled
	 *
	 * @access  public
	 * @since   1.0
	 */
	public function show_field_nationbuilder_header_begin( $id, $field ) {

		echo '</table>';
		$crm = wpf_get_option( 'crm' );
		echo '<div id="' . esc_attr( $this->slug ) . '" class="crm-config ' . ( $crm == false || $crm != $this->slug ? 'hidden' : 'crm-active' ) . '" data-name="' . esc_attr( $this->name ) . '" data-crm="' . esc_attr( $this->slug ) . '">';
	}


	/**
	 * Verify connection credentials
	 *
	 * @access public
	 * @return bool
	 */
	public function test_connection() {

		check_ajax_referer( 'wpf_settings_nonce' );
		WPF_CRM_Base::require_manage_options();

		$access_token = sanitize_text_field( $_POST['nationbuilder_token'] );
		$slug         = sanitize_text_field( $_POST['nationbuilder_slug'] );

		if ( ! empty( $slug ) && ! WPF_CRM_Base::is_allowed_url( 'https://' . $slug . '.nationbuilder.com', array( '.nationbuilder.com' ), $this->slug ) ) {
			wp_send_json_error( __( 'The nation slug can only have letters, numbers and hyphens.', 'wp-fusion-lite' ) );
		}

		$connection = $this->crm->connect( $access_token, $slug, true );

		if ( is_wp_error( $connection ) ) {

			wp_send_json_error( $connection->get_error_message() );

		} else {

			$options                          = array();
			$options['nationbuilder_token']   = $access_token;
			$options['nationbuilder_slug']    = $slug;
			$options['nationbuilder_use_v2']  = false;
			$options['crm']                   = $this->slug;
			$options['connection_configured'] = true;

			wp_fusion()->settings->set_multiple( $options );

			wp_send_json_success();

		}

		die();
	}
}
