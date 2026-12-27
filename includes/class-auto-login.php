<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Handles the auto login functionality.
 *
 * @link  https://wpfusion.com/documentation/tutorials/auto-login-links/
 *
 * @since 2.9.0
 */
class WPF_Auto_Login {

	/**
	 * The lowest ID a temporary user can have.
	 *
	 * @since 3.48.4
	 * @var int
	 */
	const MIN_TEMP_USER_ID = 100000000;

	/**
	 * The highest ID a temporary user can have.
	 *
	 * @since 3.48.4
	 * @var int
	 */
	const MAX_TEMP_USER_ID = 1000000000;

	/**
	 * Shown in the settings instead of the saved ThriveCart secret word.
	 *
	 * @since 3.48.4
	 * @var string
	 */
	const SECRET_MASK = '****************';

	/**
	 * Auto login user
	 */
	public $auto_login_user = array();

	/**
	 * The enrollment callbacks that were unhooked for the session.
	 *
	 * @since 3.48.4
	 * @var array
	 */
	private $unhooked_callbacks = array();

	/**
	 * Get things started.
	 *
	 * @since 2.9.0
	 */
	public function __construct() {

		// Track URL session logins.
		add_action( 'init', array( $this, 'start_auto_login' ), 1 );
		add_filter( 'wpf_end_auto_login', array( $this, 'maybe_end' ), 10, 2 );
		add_filter( 'wpf_skip_auto_login', array( $this, 'maybe_skip' ), 10, 2 );

		// phpcs:ignore
		// add_action( 'wp_head', array( $this, 'hide_auto_login_parameter' ) );

		// Session cleanup cron.
		add_action( 'clear_auto_login_metadata', array( $this, 'clear_auto_login_metadata' ) );

		// End the session when someone logs in.
		add_action( 'set_logged_in_cookie', array( $this, 'end_auto_login' ), 1 );
		add_action( 'wp_logout', array( $this, 'end_auto_login' ), 1 );

		add_action( 'wpf_get_tags_start', array( $this, 'unhook_tags_modified' ), 1 );
		add_action( 'user_register', array( $this, 'rehook_tags_modified' ), 1 ); // Before WP Fusion syncs the new user.

		add_filter( 'wpf_configure_settings', array( $this, 'register_settings' ), 10, 2 );

		// ThriveCart secret word.
		add_action( 'wpf_settings_notices', array( $this, 'thrivecart_secret_notice' ) );
		add_action( 'show_field_thrivecart_secret', array( $this, 'show_field_thrivecart_secret' ), 10, 2 );
		add_filter( 'validate_field_thrivecart_secret', array( $this, 'validate_field_thrivecart_secret' ) );

		add_action( 'wp_head', array( $this, 'debug_mode' ), 1 );

		add_action( 'wp_head', array( $this, 'maybe_doing_it_wrong' ), 100 );
	}

	/**
	 * Gets contact ID from URL.
	 *
	 * @access public
	 * @return string Contact ID
	 */
	public function get_contact_id_from_url() {

		$contact_id = false;

		$query_var = apply_filters( 'wpf_auto_login_query_var', 'cid' );

		if ( isset( $_GET[ $query_var ] ) ) {

			// Parse raw query before sanitization so encoded plus signs are preserved.
			// Sanitized after decoding matched parameter.
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$raw_query = isset( $_SERVER['QUERY_STRING'] ) ? wp_unslash( $_SERVER['QUERY_STRING'] ) : '';

			if ( ! empty( $raw_query ) && preg_match( '/(?:^|&)' . preg_quote( $query_var, '/' ) . '=([^&]*)/', $raw_query, $matches ) ) {
				$contact_id = sanitize_text_field( rawurldecode( $matches[1] ) );
			} else {
				$contact_id = sanitize_text_field( wp_unslash( $_GET[ $query_var ] ) );
			}
		}

		$contact_id = apply_filters( 'wpf_auto_login_contact_id', $contact_id );

		return $contact_id;
	}


	/**
	 * Is this ID a valid temporary session user ID?
	 *
	 * Some sites have real accounts in the same range, so the ID must also have
	 * no row in the users table. The table is read directly because
	 * get_userdata() finds temporary users in the core users cache.
	 *
	 * @since 3.48.4
	 *
	 * @param mixed $user_id The user ID.
	 * @return bool Whether the ID can only belong to a temporary user.
	 */
	public function is_temp_user_id( $user_id ) {

		global $wpdb;

		$user_id = filter_var(
			$user_id,
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => self::MIN_TEMP_USER_ID,
					'max_range' => self::MAX_TEMP_USER_ID,
				),
			)
		);

		if ( false === $user_id ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$accounts = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->users WHERE ID = %d", $user_id ) );

		// A failed query returns null, which doesn't prove that there's no account.
		return null !== $accounts && 0 === (int) $accounts;
	}

	/**
	 * Is this ID the temporary user of the current auto-login session?
	 *
	 * @since 3.48.4
	 *
	 * @param int $user_id The user ID.
	 * @return bool Whether the ID is the verified temporary session user.
	 */
	public function is_session_user( $user_id ) {

		if ( empty( $this->auto_login_user['user_id'] ) || (int) $user_id !== (int) $this->auto_login_user['user_id'] ) {
			return false;
		}

		return $this->is_temp_user_id( $user_id );
	}

	/**
	 * Generates an unused ID for a temporary user.
	 *
	 * @since 3.48.4
	 *
	 * @return int|WP_Error The user ID, or error if no unused ID was found.
	 */
	private function generate_temp_user_id() {

		for ( $i = 0; $i < 10; $i++ ) {

			$user_id = wp_rand( self::MIN_TEMP_USER_ID, self::MAX_TEMP_USER_ID );

			// If there's metadata then the ID belongs to another visitor's session.
			if ( $this->is_temp_user_id( $user_id ) && empty( get_user_meta( $user_id ) ) ) {
				return $user_id;
			}
		}

		return new WP_Error( 'error', 'Unable to find an unused temporary user ID.' );
	}

	/**
	 * Signs the contents of the session cookie.
	 *
	 * @since 3.48.4
	 *
	 * @param string $contact_id The contact ID.
	 * @param int    $user_id    The temporary user ID.
	 * @return string The signature.
	 */
	private function get_cookie_signature( $contact_id, $user_id ) {

		$crm = wp_fusion()->crm->slug;

		// In a multisite network these sites can each have their own CRM account, but they share the salt and maybe the cookie.
		if ( wpf_get_option( 'multisite_prefix_keys' ) ) {
			$crm .= '|' . get_current_blog_id();
		}

		// The contact ID goes last since it's the only part that could contain the separator.
		return hash_hmac( 'sha256', (int) $user_id . '|' . $crm . '|' . $contact_id, wp_salt( 'auth' ) );
	}

	/**
	 * Gets the signed value for the session cookie.
	 *
	 * @since 3.48.4
	 *
	 * @param string $contact_id The contact ID.
	 * @param int    $user_id    The temporary user ID.
	 * @return string The JSON encoded cookie value.
	 */
	public function get_cookie_value( $contact_id, $user_id ) {

		return wp_json_encode(
			array(
				'contact_id' => (string) $contact_id,
				'user_id'    => (int) $user_id,
				'signature'  => $this->get_cookie_signature( $contact_id, $user_id ),
			)
		);
	}

	/**
	 * Gets the session from the visitor's cookie.
	 *
	 * A cookie that we didn't sign, or that was signed for another CRM, is
	 * ignored, and the visitor continues without a session.
	 *
	 * @since 3.48.4
	 *
	 * @return array The contact ID and temporary user ID, or an empty array.
	 */
	private function get_session_from_cookie() {

		if ( ! isset( $_COOKIE['wpf_contact'] ) ) {
			return array();
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The signature covers the raw value. Sanitized below.
		$data = is_string( $_COOKIE['wpf_contact'] ) ? json_decode( wp_unslash( $_COOKIE['wpf_contact'] ), true ) : false;

		if (
			is_array( $data )
			&& isset( $data['contact_id'], $data['user_id'], $data['signature'] )
			&& is_string( $data['contact_id'] )
			&& is_int( $data['user_id'] )
			&& is_string( $data['signature'] )
			&& hash_equals( $this->get_cookie_signature( $data['contact_id'], $data['user_id'] ), $data['signature'] )
			&& $this->is_temp_user_id( $data['user_id'] )
		) {
			return array(
				'contact_id' => sanitize_text_field( $data['contact_id'] ),
				'user_id'    => $data['user_id'],
			);
		}

		// Other sites in the network can share this cookie, and then it could be a session there.
		if ( is_multisite() && wpf_get_option( 'multisite_prefix_keys' ) ) {
			unset( $_COOKIE['wpf_contact'] );
		} else {
			$this->clear_cookies();
		}

		return array();
	}

	/**
	 * Clears the session cookies.
	 *
	 * @since 3.48.4
	 */
	private function clear_cookies() {

		unset( $_COOKIE['wpf_contact'] );

		$this->send_cookie( 'wpf_contact', '', time() - ( 15 * 60 ) );
		$this->send_cookie( 'wordpress_logged_in_wpfusioncachebuster', '', time() - ( 15 * 60 ) );
	}

	/**
	 * Sends a cookie to the visitor, if it's not too late to do so.
	 *
	 * @since 3.48.4
	 *
	 * @param string $name   The cookie name.
	 * @param string $value  The cookie value.
	 * @param int    $expire The expiration timestamp.
	 */
	protected function send_cookie( $name, $value, $expire ) {

		if ( ! headers_sent() ) {
			setcookie( $name, $value, $expire, COOKIEPATH, COOKIE_DOMAIN );
		}
	}


	/**
	 * Hides the ?cid= login parameter from the URL. Not currently in use but
	 * can be registered by adding add_action( 'wp_head', array(
	 * wp_fusion()->auto_login, 'hide_auto_login_parameter' ) ); to
	 * functions.php
	 *
	 * @since 3.36.5
	 */
	public function hide_auto_login_parameter() {

		if ( doing_wpf_auto_login() && isset( $_GET['cid'] ) ) {
			echo "
			<!-- WP Fusion auto login -->
			<script>
			if( typeof window.history.replaceState == 'function') {
				const url = new URL(location);
				url.searchParams.delete('cid');
				history.replaceState(null, null, url)
			}
			</script>
			<!-- END WP Fusion auto login -->";
		}
	}

	/**
	 * Starts a session if contact ID is passed in URL
	 *
	 * @access public
	 * @return void
	 */
	public function start_auto_login( $contact_id = false ) {

		if ( wpf_is_user_logged_in() || ( is_admin() && ! wp_doing_ajax() ) ) {
			return;
		}

		if ( empty( $contact_id ) && ! wpf_get_option( 'auto_login' ) && ! wpf_get_option( 'auto_login_forms' ) ) {
			return;
		}

		$query_var = apply_filters( 'wpf_auto_login_query_var', 'cid' );

		// Try finding a contact ID in the URL.
		if ( empty( $contact_id ) && wpf_get_option( 'auto_login' ) ) {
			$contact_id = $this->get_contact_id_from_url();
		} elseif ( empty( $contact_id ) && isset( $_GET[ $query_var ] ) ) {
			wpf_log( 'notice', 0, 'An auto-login link was visited, but it was ignored because <strong>Allow URL Login</strong> is disabled in the WP Fusion settings.', array( 'source' => 'auto-login' ) );
		}

		// Resume the visitor's session, if they have one.
		$this->auto_login_user = $this->get_session_from_cookie();

		if ( empty( $contact_id ) && empty( $this->auto_login_user ) ) {

			if ( isset( $_GET[ $query_var ] ) && wpf_get_option( 'auto_login' ) ) {

				// An auto-login link was visited but the contact ID couldn't be found.
				wpf_log( 'notice', 0, 'Unable to determine contact ID from provided URL parameter <code>' . sanitize_text_field( wp_unslash( $_GET[ $query_var ] ) ) . '</code>' );
			}

			return;
		}

		// Allow permanently ending the session.
		if ( true === apply_filters( 'wpf_end_auto_login', false, $this->auto_login_user ) ) {
			$this->end_auto_login();
			return;
		}

		// If CID has changed, start a new session.
		if ( ! empty( $this->auto_login_user ) && ! empty( $contact_id ) && $contact_id != $this->auto_login_user['contact_id'] ) {
			$this->end_auto_login();
			$this->auto_login_user = array();
		}

		if ( empty( $this->auto_login_user ) && empty( $contact_id ) ) {

			// Nothing to do.
			return;

		} elseif ( empty( $this->auto_login_user ) && ! empty( $contact_id ) ) {

			// Do first time autologin.

			$user_id = $this->create_temp_user( $contact_id );

			if ( is_wp_error( $user_id ) ) {
				$url = esc_url( home_url( $_SERVER['REQUEST_URI'] ) );
				wpf_log( 'error', 0, 'Unable to create temporary user for auto-login contact #' . $contact_id . ' at <a href="' . $url . '" target="_blank">' . $url . '</a>: ' . $user_id->get_error_message(), array( 'source' => 'auto-login' ) );
				return;
			}

			$this->auto_login_user = array(
				'contact_id' => $contact_id,
				'user_id'    => $user_id,
			);

		} elseif ( isset( $this->auto_login_user['user_id'] ) && ! empty( $this->auto_login_user['contact_id'] ) ) {

			// If data already exists, make sure the user hasn't expired.

			$contact_id_from_db = get_user_meta( $this->auto_login_user['user_id'], WPF_CONTACT_ID_META_KEY, true );

			if ( empty( $contact_id_from_db ) || $contact_id_from_db !== $this->auto_login_user['contact_id'] ) {

				$user_id = $this->create_temp_user( $this->auto_login_user['contact_id'] );

				if ( is_wp_error( $user_id ) ) {
					return;
				}

				$this->auto_login_user['user_id'] = $user_id;

			} elseif ( ! empty( $contact_id ) ) {

				// If the temp user already exists but ?cid= is in the URL, update their tags anyway.

				if ( ! isset( $_SERVER['HTTP_CACHE_CONTROL'] ) && empty( $_POST ) ) {

					// We don't need to do this if the page was refreshed
					// (HTTP_CACHE_CONTROL = max-age=0), or if a form is being
					// submitted.

					wp_fusion()->user->get_tags( $this->auto_login_user['user_id'], true, false );

				}
			}
		}

		// Allow temporarily skipping the session on a single page.
		if ( true === apply_filters( 'wpf_skip_auto_login', false, $this->auto_login_user ) ) {
			return;
		}

		// Set the user in the cache, and maybe set the $current_user global.
		if ( wpf_get_option( 'auto_login_current_user' ) ) {
			$this->set_current_user();
		} else {
			$this->cache_session_user();
		}

		// Hide admin bar.
		add_filter( 'show_admin_bar', '__return_false' );

		add_filter( 'wp_get_current_commenter', array( $this, 'get_current_commenter' ) );

		do_action( 'wpf_started_auto_login', $this->auto_login_user['user_id'], $contact_id );

		return $this->auto_login_user['user_id'];
	}

	/**
	 * Lets WordPress and other plugins load the temporary user by its ID.
	 *
	 * Many of them use get_userdata() without checking the result. The entry is
	 * only for this request, and is removed at shutdown so that a persistent
	 * object cache doesn't keep it. It also expires after a minute, in case the
	 * request dies before then.
	 *
	 * @since 3.48.4
	 *
	 * @return WP_User|false The temporary user, or false if there's no session.
	 */
	private function cache_session_user() {

		$user = wpf_get_current_user();

		// Never write to the cache for a real account.
		if ( ! $user || ! $this->is_session_user( $user->ID ) ) {
			return false;
		}

		wp_cache_set( $user->ID, $user, 'users', MINUTE_IN_SECONDS );

		add_action( 'shutdown', array( $this, 'uncache_session_user' ), PHP_INT_MAX );

		return $user;
	}

	/**
	 * Removes the temporary user from the core users cache.
	 *
	 * @since 3.48.4
	 */
	public function uncache_session_user() {

		if ( ! empty( $this->auto_login_user['user_id'] ) ) {
			wp_cache_delete( $this->auto_login_user['user_id'], 'users' );
		}
	}

	/**
	 * Makes the temporary user the current user for the rest of the request.
	 *
	 * WordPress and other plugins load the current user again by ID, and some
	 * crash if there's no result. If that would happen then the visitor stays
	 * logged out. Tags and content access still work.
	 *
	 * @since 3.48.4
	 */
	public function set_current_user() {

		$user   = $this->cache_session_user();
		$loaded = $user ? get_userdata( $user->ID ) : false;

		if ( $loaded && (int) $loaded->ID === (int) $user->ID ) {
			$GLOBALS['current_user'] = $user; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	/**
	 * Permanently ends the auto login session in certain scenarios
	 *
	 * @access public
	 * @return bool Whether or not to end the session.
	 */
	public function maybe_end( $end, $contact_data ) {

		if ( isset( $_GET['wpf-end-auto-login'] ) ) {
			return true;
		}

		$request_uris = array(
			'login',
			'register',
			'order-received',
			'purchase-confirmation',
		);

		$request_uris = apply_filters( 'wpf_end_auto_login_request_uris', $request_uris );

		if ( ! empty( $_SERVER['REQUEST_URI'] ) ) {

			foreach ( $request_uris as $uri ) {

				if ( strpos( $_SERVER['REQUEST_URI'], $uri ) !== false ) {
					$end = true;
				}
			}
		}

		// Check transient.
		if ( isset( $contact_data['contact_id'] ) ) {

			$transient = get_option( 'wpf_end_auto_login_' . $contact_data['contact_id'] );

			if ( $transient ) {

				$end = true;
				delete_option( 'wpf_end_auto_login_' . $contact_data['contact_id'] );

			}
		}

		return $end;
	}

	/**
	 * Skips the auto login session in certain scenarios
	 *
	 * @access public
	 * @return void
	 */
	public function maybe_skip( $skip, $contact_data ) {

		$request_uris = apply_filters( 'wpf_skip_auto_login_request_uris', array() );

		foreach ( $request_uris as $uri ) {

			if ( false !== strpos( $_SERVER['REQUEST_URI'], $uri ) ) {
				$skip = true;
			}
		}

		return $skip;
	}

	/**
	 * Creates a temporary user for auto login sessions.
	 *
	 * @param string $contact_id The contact ID.
	 * @return int|WP_Error Temporary user ID or error.
	 */
	public function create_temp_user( $contact_id ) {

		$user_tags = wp_fusion()->crm->get_tags( $contact_id );

		if ( is_wp_error( $user_tags ) ) {
			return $user_tags;
		}

		$user_tags = array_map( 'sanitize_text_field', $user_tags );

		$user_id = $this->generate_temp_user_id();

		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		update_user_meta( $user_id, WPF_TAGS_META_KEY, $user_tags );
		update_user_meta( $user_id, WPF_CONTACT_ID_META_KEY, $contact_id );

		$url = esc_url( home_url( $_SERVER['REQUEST_URI'] ) );

		wpf_log( 'info', $user_id, 'Starting auto-login session for contact #' . $contact_id . ' at <a href="' . $url . '" target="_blank">' . $url . '</a> with tags:', array( 'tag_array' => $user_tags ) );

		// Allow other integrations to quickly access the auto login user ID.
		$this->auto_login_user['user_id'] = $user_id;

		// Load meta data.
		$user = wp_fusion()->user->pull_user_meta( $user_id );

		if ( is_wp_error( $user ) || false === $user ) {
			return $user;
		}

		// This will always be set except during an auto-login session.
		if ( ! empty( $user['user_email'] ) && is_email( $user['user_email'] ) ) {
			update_user_meta( $user_id, 'user_email', $user['user_email'] );
		}

		$expire = time() + apply_filters( 'wpf_auto_login_cookie_expiration', DAY_IN_SECONDS * 180 );

		$this->send_cookie( 'wpf_contact', $this->get_cookie_value( $contact_id, $user_id ), $expire );
		$this->send_cookie( 'wordpress_logged_in_wpfusioncachebuster', '1', time() + DAY_IN_SECONDS );

		// Schedule cleanup after one day.
		wp_schedule_single_event( time() + 86400, 'clear_auto_login_metadata', array( $user_id ) );

		return $user_id;
	}

	/**
	 * Sets the current commenter based on the auto-login user data.
	 *
	 * @since  3.37.27
	 *
	 * @param  array $comment_author_data The comment author data.
	 * @return array The comment author data.
	 */
	public function get_current_commenter( $comment_author_data ) {

		if ( empty( array_filter( $comment_author_data ) ) ) {
			$comment_author_data = array(
				'comment_author'       => get_user_meta( $this->auto_login_user['user_id'], 'first_name', true ),
				'comment_author_email' => get_user_meta( $this->auto_login_user['user_id'], 'user_email', true ),
				'comment_author_url'   => get_user_meta( $this->auto_login_user['user_id'], 'user_url', true ),
			);
		}

		return $comment_author_data;
	}


	/**
	 * Ends session on user login or logout.
	 *
	 * @since 2.9
	 * @since 3.39.4 Moved to set_logged_in_cookie hook.
	 */
	public function end_auto_login() {

		if ( doing_wpf_auto_login() && $this->is_temp_user_id( $this->auto_login_user['user_id'] ) ) {

			$contact_id = $this->auto_login_user['contact_id'];
			$this->clear_auto_login_metadata( $this->auto_login_user['user_id'] );
			$this->auto_login_user = false;
			$this->rehook_tags_modified();

			if ( ! headers_sent() ) {

				// Clear the cookies if headers haven't been sent yet.
				$this->clear_cookies();

				wp_destroy_current_session();
				wp_clear_auth_cookie();

			} else {

				// If headers have been sent, set a transient to clear the cookie on next load (since 3.36.1 we'll use update_option instead of set_transient).
				update_option( 'wpf_end_auto_login_' . $contact_id, true );

			}
		}
	}

	/**
	 * Un-hooks any automated enrollments that might be tied to tags being
	 * modified, since the temporary user can't be enrolled in anything.
	 *
	 * @since unknown
	 * @since 3.48.4 Only runs for the temporary user, not whenever there's a contact ID in the URL.
	 *
	 * @param int $user_id The user whose tags are being loaded.
	 */
	public function unhook_tags_modified( $user_id ) {

		global $wp_filter;

		if ( empty( $this->auto_login_user['user_id'] ) || (int) $user_id !== (int) $this->auto_login_user['user_id'] ) {
			return;
		}

		foreach ( array( 'wpf_tags_modified', 'wpf_tags_applied', 'wpf_tags_removed' ) as $hook ) {

			if ( ! empty( $wp_filter[ $hook ]->callbacks[10] ) ) {
				$this->unhooked_callbacks[] = array( $hook, $wp_filter[ $hook ]->callbacks[10] );
				remove_all_actions( $hook, 10 );
			}
		}
	}

	/**
	 * Restores the automated enrollments once the session has ended, for
	 * members who log in or register during the same request.
	 *
	 * @since 3.48.4
	 */
	public function rehook_tags_modified() {

		foreach ( $this->unhooked_callbacks as list( $hook, $callbacks ) ) {
			foreach ( $callbacks as $callback ) {
				add_action( $hook, $callback['function'], 10, $callback['accepted_args'] );
			}
		}

		$this->unhooked_callbacks = array();
	}

	/**
	 * Clear orphaned metadata for auto-login users.
	 *
	 * Does nothing unless the ID is a valid temporary user ID.
	 *
	 * @access public
	 *
	 * @param int $user_id The temporary user ID.
	 * @return void
	 */
	public function clear_auto_login_metadata( $user_id ) {

		global $wpdb;

		$user_id = (int) $user_id;

		if ( ! $this->is_temp_user_id( $user_id ) ) {
			return;
		}

		$meta = $wpdb->get_col( $wpdb->prepare( "SELECT umeta_id FROM $wpdb->usermeta WHERE user_id = %d", $user_id ) );

		foreach ( $meta as $mid ) {
			delete_metadata_by_mid( 'user', $mid );
		}

		wp_cache_delete( $user_id, 'users' );
	}

	/**
	 * Adds auto-login settings to the WPF settings page.
	 *
	 * @since  3.37.12
	 *
	 * @param  array $settings The settings.
	 * @param  array $options  The options.
	 * @return array The settings.
	 */
	public function register_settings( $settings, $options ) {

		$new_settings = array();

		$new_settings['auto_login_header'] = array(
			'title'   => __( 'Auto Login / Tracking Links', 'wp-fusion-lite' ),
			'type'    => 'heading',
			'section' => 'advanced',
		);

		$new_settings['auto_login'] = array(
			'title'   => __( 'Allow URL Login', 'wp-fusion-lite' ),
			'desc'    => __( 'Track user activity and unlock content by passing a Contact ID in a URL. See <a href="https://wpfusion.com/documentation/tutorials/auto-login-links/" target="_blank">this tutorial</a> for more info.', 'wp-fusion-lite' ),
			'type'    => 'checkbox',
			'section' => 'advanced',
		);

		$new_settings['auto_login_forms'] = array(
			'title'   => __( 'Form Auto Login', 'wp-fusion-lite' ),
			'desc'    => __( 'Start an auto-login session whenever a visitor submits a form configured with WP Fusion.', 'wp-fusion-lite' ),
			'type'    => 'checkbox',
			'section' => 'advanced',
		);

		$new_settings['auto_login_thrivecart'] = array(
			'title'   => __( 'ThriveCart Auto Login', 'wp-fusion-lite' ),
			'desc'    => __( 'Automatically log in new users with a ThriveCart success URL. See <a href="https://wpfusion.com/documentation/tutorials/thrivecart/" target="_blank">this tutorial</a> for more info.', 'wp-fusion-lite' ),
			'type'    => 'checkbox',
			'section' => 'advanced',
			'unlock'  => array( 'thrivecart_secret' ),
		);

		$new_settings['thrivecart_secret'] = array(
			'title'    => __( 'ThriveCart Secret Word', 'wp-fusion-lite' ),
			'desc'     => __( 'Used to check that orders really came from ThriveCart. Copy it from Settings &raquo; API &amp; Webhooks &raquo; ThriveCart order validation in your ThriveCart account. Once saved, each success URL stops logging in 15 minutes after it was first opened.', 'wp-fusion-lite' ),
			'type'     => 'text',
			'section'  => 'advanced',
			'disabled' => ! wpf_get_option( 'auto_login_thrivecart' ),
		);

		if ( $this->thrivecart_needs_secret() ) {
			$new_settings['thrivecart_secret']['desc'] .= '<br /><strong>' . __( 'Warning: without a secret word WP Fusion can\'t verify orders, so customers who already have an account are not logged in and don\'t get their tags.', 'wp-fusion-lite' ) . '</strong>';
		}

		$new_settings['auto_login_current_user'] = array(
			'title'   => __( 'Set Current User', 'wp-fusion-lite' ),
			'desc'    => __( 'Sets the <code>$current_user</code> global for the auto-login user. Makes auto-login work better with form plugins, but may cause other plugins to crash.', 'wp-fusion-lite' ),
			'type'    => 'checkbox',
			'section' => 'advanced',
		);

		$new_settings['auto_login_debug_mode'] = array(
			'title'   => __( 'Debug Mode', 'wp-fusion-lite' ),
			'desc'    => __( 'Output information about the current auto-login session to the HTML comments in the header of your site.', 'wp-fusion-lite' ),
			'type'    => 'checkbox',
			'section' => 'advanced',
		);

		$settings = wp_fusion()->settings->insert_setting_before( 'system_header', $settings, $new_settings );

		return $settings;
	}

	/**
	 * Whether ThriveCart Auto Login is enabled without a secret word. WP Fusion
	 * Lite has the setting, but not WPF_API, so it never logs customers in.
	 *
	 * @since 3.48.4
	 *
	 * @return bool True if ThriveCart success URLs can't be verified.
	 */
	private function thrivecart_needs_secret() {
		return class_exists( 'WPF_API' ) && WPF_API::instance() && wpf_get_option( 'auto_login_thrivecart' ) && ! wpf_get_option( 'thrivecart_secret' );
	}

	/**
	 * Tells administrators what stopped working, and how to fix it.
	 *
	 * @since 3.48.4
	 */
	public function thrivecart_secret_notice() {

		$screen = get_current_screen();

		// The hook also runs on the users and orders lists.
		if ( ! $screen || 'settings_page_wpf-settings' !== $screen->id || ! current_user_can( 'manage_options' ) || ! $this->thrivecart_needs_secret() ) {
			return;
		}

		echo '<div class="notice notice-warning"><p>' . wp_kses_post( __( '<strong>ThriveCart Auto Login needs your attention.</strong> To protect your customers\' accounts, ThriveCart success URLs no longer log in or tag customers who already have an account on this site, including accounts that a webhook created moments earlier. New customers still get an account and are logged in. To log in existing customers again, copy the secret word from ThriveCart (Settings &raquo; API &amp; Webhooks &raquo; ThriveCart order validation) into the <strong>ThriveCart Secret Word</strong> setting on the Advanced tab. You don\'t need to change your success URLs.', 'wp-fusion-lite' ) ) . '</p></div>';
	}

	/**
	 * Shows the ThriveCart Secret Word field, without printing the saved word.
	 *
	 * @since 3.48.4
	 *
	 * @param string $id    The field ID.
	 * @param array  $field The field.
	 */
	public function show_field_thrivecart_secret( $id, $field ) {

		echo '<input id="' . esc_attr( $id ) . '" class="form-control" type="password" autocomplete="new-password" name="wpf_options[' . esc_attr( $id ) . ']" value="' . esc_attr( wpf_get_option( $id ) ? self::SECRET_MASK : '' ) . '" ' . disabled( ! empty( $field['disabled'] ), true, false ) . '>';
	}

	/**
	 * Keeps the saved ThriveCart secret word when the field wasn't changed, and
	 * removes what is left of the mask when a new word was pasted next to it.
	 *
	 * @since 3.48.4
	 *
	 * @param string $input The submitted value.
	 * @return string The secret word.
	 */
	public function validate_field_thrivecart_secret( $input ) {

		$input = trim( sanitize_text_field( $input ) );

		// ThriveCart generates the words from letters and numbers, so asterisks are never part of one.
		$word = trim( $input, '* ' );

		return '' === $word && '' !== $input ? wpf_get_option( 'thrivecart_secret', '' ) : $word;
	}


	/**
	 * Debug mode output.
	 *
	 * @since 3.37.12
	 */
	public function debug_mode() {

		if ( ! wpf_get_option( 'auto_login_debug_mode' ) ) {
			return;
		}

		echo '<!-- WP FUSION - AUTO LOGIN DEBUG INFO:' . PHP_EOL . PHP_EOL;

		// URL login enabled?

		echo '* ' . esc_html__( 'Auto login enabled?' ) . ' ';

		if ( ! wpf_get_option( 'auto_login' ) ) {
			echo esc_html__( 'No' ) . ' ❌';
		} else {
			echo esc_html__( 'Yes' ) . ' ✅';
		}

		echo PHP_EOL;

		// Form login enabled?

		echo '* ' . esc_html__( 'Form auto login enabled?' ) . ' ';

		if ( ! wpf_get_option( 'auto_login_forms' ) ) {
			echo esc_html__( 'No' ) . ' ❌';
		} else {
			echo esc_html__( 'Yes' ) . ' ✅';
		}

		echo PHP_EOL;

		// Set current user enabled?

		echo '* ' . esc_html__( 'Set Current User enabled?', 'wp-fusion-lite' ) . ' ';

		if ( ! wpf_get_option( 'auto_login_current_user' ) ) {
			echo esc_html__( 'No', 'wp-fusion-lite' ) . ' ❌';
		} else {
			echo esc_html__( 'Yes', 'wp-fusion-lite' ) . ' ✅';
		}

		echo PHP_EOL;

		// URL parameter.

		echo '* ' . esc_html__( 'URL parameter set?', 'wp-fusion-lite' ) . ' ';

		$contact_id = $this->get_contact_id_from_url();

		if ( empty( $contact_id ) ) {
			echo esc_html__( 'No', 'wp-fusion-lite' );
		} else {
			echo esc_html__( 'Yes', 'wp-fusion-lite' ) . ' - Contact ID ' . esc_html( $contact_id ) . ' ✅';
		}

		echo PHP_EOL;

		// Auto-login cookie.

		echo '* ' . esc_html__( 'wpf_contact cookie set?', 'wp-fusion-lite' ) . ' ';

		if ( empty( $_COOKIE['wpf_contact'] ) ) {
			echo esc_html__( 'No', 'wp-fusion-lite' ) . ' ❌';
		} else {
			echo esc_html__( 'Yes', 'wp-fusion-lite' ) . ' ✅';
		}

		echo PHP_EOL;

		// Auto-login user.

		echo '* ' . esc_html__( 'Auto login user ID set?', 'wp-fusion-lite' ) . ' ';

		if ( empty( $this->auto_login_user['user_id'] ) ) {
			echo esc_html__( 'No', 'wp-fusion-lite' ) . ' ❌';
		} else {
			echo esc_html__( 'Yes', 'wp-fusion-lite' ) . ' - User ID ' . intval( $this->auto_login_user['user_id'] ) . ' ✅';
		}

		echo PHP_EOL;

		if ( doing_wpf_auto_login() ) {

			// Tags.

			echo '* ' . esc_html__( 'Auto login tags: ', 'wp-fusion-lite' ) . PHP_EOL;

			echo wp_kses_post( wpf_print_r( wp_fusion()->user->get_tags(), true ) );

			echo PHP_EOL;

			// Fields.

			echo '* ' . esc_html__( 'Auto login usermeta: ', 'wp-fusion-lite' ) . PHP_EOL;

			$meta = wp_fusion()->user->get_user_meta( wpf_get_current_user_id() );

			unset( $meta[ WPF_TAGS_META_KEY ] ); // we just displayed this above

			echo wp_kses_post( wpf_print_r( $meta, true ) );

			echo PHP_EOL;

		}

		echo PHP_EOL;

		echo ' END WP FUSION AUTO LOGIN DEBUG INFO -->';
	}


	/**
	 * Display a warning if auto login links are used by a logged in admin
	 *
	 * @access public
	 * @return mixed HTML message
	 */
	public function maybe_doing_it_wrong() {

		if ( is_admin() ) {
			return;
		}

		if ( ! wpf_get_option( 'auto_login' ) ) {
			return;
		}

		if ( ! empty( $this->get_contact_id_from_url() ) && current_user_can( 'manage_options' ) ) {

			echo '<div style="padding: 20px; border: 4px solid #ff0000; text-align: center;">';

			echo '<strong>' . esc_html__( 'Heads up: It looks like you\'re using a WP Fusion auto-login link, but you\'re already logged into the site, so nothing will happen. Always test auto-login links in a private browser tab.', 'wp-fusion-lite' ) . '</strong><br /><br />';

			echo '<em>(' . esc_html__( 'This message is only shown to admins and won\'t be visible to regular users.', 'wp-fusion-lite' ) . ')</em>';

			echo '</div>';

		}
	}
}
