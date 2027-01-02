<?php
/**
 * WP Fusion - Salesforce token storage
 *
 * @package   WP Fusion
 * @copyright Copyright (c) 2026, Very Good Plugins, https://verygoodplugins.com
 * @license   GPL-3.0+
 * @since     3.48.5
 */

/**
 * Stores the Salesforce tokens of a migrated connection.
 *
 * @since 3.48.5
 */
class WPF_Salesforce_Tokens {

	/**
	 * The option that holds the tokens.
	 *
	 * @since 3.48.5
	 * @var string
	 */
	const OPTION = 'wpf_salesforce_tokens';

	/**
	 * The option that serializes token refreshes.
	 *
	 * @since 3.48.5
	 * @var string
	 */
	const LOCK_OPTION = 'wpf_salesforce_token_lock';

	/**
	 * Get things started.
	 *
	 * @since 3.48.5
	 */
	public function __construct() {

		add_filter( 'wpf_get_setting_sf_access_token', array( $this, 'filter_access_token' ) );
		add_filter( 'wpf_get_setting_sf_refresh_token', array( $this, 'filter_refresh_token' ) );
	}

	/**
	 * Gets the saved tokens.
	 *
	 * @since 3.48.5
	 *
	 * @return array The tokens, or an empty array if the site hasn't migrated.
	 */
	public function get() {

		$tokens = get_option( self::OPTION );

		return is_array( $tokens ) && ! empty( $tokens['access_token'] ) ? $tokens : array();
	}

	/**
	 * Gets the tokens from the database, in case another request has changed them.
	 *
	 * @since 3.48.5
	 *
	 * @return array
	 */
	public function read_fresh() {

		wp_cache_delete( self::OPTION, 'options' );

		$notoptions = wp_cache_get( 'notoptions', 'options' );

		if ( is_array( $notoptions ) && isset( $notoptions[ self::OPTION ] ) ) {
			unset( $notoptions[ self::OPTION ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}

		return $this->get();
	}

	/**
	 * Saves the tokens.
	 *
	 * @since 3.48.5
	 *
	 * @param string $access_token  The access token.
	 * @param string $refresh_token The refresh token.
	 * @param string $token_type    DPoP or Bearer.
	 * @param string $nonce         The last DPoP nonce.
	 */
	public function save( $access_token, $refresh_token, $token_type, $nonce = '' ) {

		$tokens = array(
			'access_token'  => $access_token,
			'refresh_token' => $refresh_token,
			'token_type'    => $token_type,
			'nonce'         => $nonce,
		);

		update_option( self::OPTION, $tokens, false );

		// Kept in the main settings for display, and in case the plugin is downgraded.
		wp_fusion()->settings->set( 'sf_access_token', $access_token );
		wp_fusion()->settings->set( 'sf_refresh_token', $refresh_token );
	}

	/**
	 * Deletes the tokens.
	 *
	 * @since 3.48.5
	 */
	public function delete() {
		delete_option( self::OPTION );
	}

	/**
	 * Uses the saved access token in place of the one in the main settings.
	 *
	 * @since 3.48.5
	 *
	 * @param string $value The setting.
	 * @return string
	 */
	public function filter_access_token( $value ) {

		$tokens = $this->get();

		return $tokens ? $tokens['access_token'] : $value;
	}

	/**
	 * Uses the saved refresh token in place of the one in the main settings.
	 *
	 * @since 3.48.5
	 *
	 * @param string $value The setting.
	 * @return string
	 */
	public function filter_refresh_token( $value ) {

		$tokens = $this->get();

		return $tokens ? $tokens['refresh_token'] : $value;
	}

	/**
	 * Takes the refresh lock, waiting for another request to release it.
	 *
	 * @since 3.48.5
	 *
	 * @param int $wait The most seconds to wait.
	 * @return bool True if this request holds the lock.
	 */
	public function lock( $wait = 20 ) {

		global $wpdb;

		$give_up = microtime( true ) + $wait;

		do {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			// A lock left behind by a request that died.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value < %d", self::LOCK_OPTION, time() - 60 ) );

			$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %d, 'no')", self::LOCK_OPTION, time() ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			if ( 1 === (int) $inserted ) {
				return true;
			}

			usleep( 250000 );

		} while ( microtime( true ) < $give_up );

		return false;
	}

	/**
	 * Releases the refresh lock.
	 *
	 * @since 3.48.5
	 */
	public function unlock() {

		global $wpdb;

		$wpdb->delete( $wpdb->options, array( 'option_name' => self::LOCK_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}
}
