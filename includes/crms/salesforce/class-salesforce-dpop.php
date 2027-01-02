<?php
/**
 * WP Fusion - Salesforce DPoP proofs
 *
 * @package   WP Fusion
 * @copyright Copyright (c) 2026, Very Good Plugins, https://verygoodplugins.com
 * @license   GPL-3.0+
 * @since     3.48.5
 */

/**
 * Proof of possession (DPoP, RFC 9449) for the Salesforce API.
 *
 * @since 3.48.5
 */
class WPF_Salesforce_DPoP {

	/**
	 * The option that holds the site's private key.
	 *
	 * @since 3.48.5
	 * @var string
	 */
	const KEY_OPTION = 'wpf_salesforce_dpop_key';

	/**
	 * The token storage.
	 *
	 * @since 3.48.5
	 * @var WPF_Salesforce_Tokens
	 */
	private $tokens;

	/**
	 * Get things started.
	 *
	 * @since 3.48.5
	 *
	 * @param WPF_Salesforce_Tokens $tokens The token storage.
	 */
	public function __construct( $tokens ) {

		$this->tokens = $tokens;

		add_filter( 'http_request_args', array( $this, 'add_proof' ), 10, 2 );
	}

	/**
	 * Encodes data as base64url.
	 *
	 * @since 3.48.5
	 *
	 * @param string $data The data.
	 * @return string
	 */
	public static function base64url( $data ) {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Gets the site's private key, creating it on first use.
	 *
	 * @since 3.48.5
	 *
	 * @return string The key in PEM format, or an empty string if the server can't create one.
	 */
	private function get_private_key() {

		// A site can lose the extension after it has connected.
		if ( ! function_exists( 'openssl_pkey_get_private' ) ) {
			return '';
		}

		$pem = get_option( self::KEY_OPTION );

		if ( ! empty( $pem ) ) {
			return $pem;
		}

		if ( ! function_exists( 'openssl_pkey_new' ) ) {
			return '';
		}

		$key = openssl_pkey_new(
			array(
				'private_key_type' => OPENSSL_KEYTYPE_EC,
				'curve_name'       => 'prime256v1',
			)
		);

		if ( ! $key || ! openssl_pkey_export( $key, $pem ) ) {
			return '';
		}

		update_option( self::KEY_OPTION, $pem, false );

		return $pem;
	}

	/**
	 * Whether this server can sign DPoP proofs.
	 *
	 * @since 3.48.5
	 *
	 * @return bool
	 */
	public function is_supported() {
		return '' !== $this->get_private_key();
	}

	/**
	 * Deletes the private key.
	 *
	 * @since 3.48.5
	 */
	public function delete_key() {
		delete_option( self::KEY_OPTION );
	}

	/**
	 * Gets the public key as a JSON Web Key, with the members in thumbprint order.
	 *
	 * @since 3.48.5
	 *
	 * @param resource|OpenSSLAsymmetricKey $key The private key.
	 * @return array
	 */
	private function get_jwk( $key ) {

		$ec = openssl_pkey_get_details( $key )['ec'];

		return array(
			'crv' => 'P-256',
			'kty' => 'EC',
			'x'   => self::base64url( str_pad( $ec['x'], 32, "\0", STR_PAD_LEFT ) ),
			'y'   => self::base64url( str_pad( $ec['y'], 32, "\0", STR_PAD_LEFT ) ),
		);
	}

	/**
	 * Gets the thumbprint of the public key (RFC 7638).
	 *
	 * @since 3.48.5
	 *
	 * @return string The thumbprint, or an empty string without a key.
	 */
	public function get_thumbprint() {

		$pem = $this->get_private_key();

		if ( ! $pem ) {
			return '';
		}

		return self::base64url( hash( 'sha256', wp_json_encode( $this->get_jwk( openssl_pkey_get_private( $pem ) ) ), true ) );
	}

	/**
	 * Creates a proof for one request.
	 *
	 * @since 3.48.5
	 *
	 * @param string $method       The HTTP method.
	 * @param string $url          The request URL.
	 * @param string $nonce        Optional. The nonce from Salesforce.
	 * @param string $access_token Optional. The access token sent with the request.
	 * @return string The proof, or an empty string without a key.
	 */
	public function create_proof( $method, $url, $nonce = '', $access_token = '' ) {

		$pem = $this->get_private_key();

		if ( ! $pem ) {
			return '';
		}

		$key = openssl_pkey_get_private( $pem );

		$header = array(
			'typ' => 'dpop+jwt',
			'alg' => 'ES256',
			'jwk' => $this->get_jwk( $key ),
		);

		$claims = array(
			'jti' => self::base64url( random_bytes( 16 ) ),
			'htm' => strtoupper( $method ),
			'htu' => strtok( $url, '?#' ),
			'iat' => time(),
		);

		if ( $nonce ) {
			$claims['nonce'] = $nonce;
		}

		if ( $access_token ) {
			$claims['ath'] = self::base64url( hash( 'sha256', $access_token, true ) );
		}

		$input = self::base64url( wp_json_encode( $header ) ) . '.' . self::base64url( wp_json_encode( $claims ) );

		if ( ! openssl_sign( $input, $der, $key, OPENSSL_ALGO_SHA256 ) ) {
			return '';
		}

		// OpenSSL signs in DER format. A JWT needs r and s as 32 bytes each.
		$r_length  = ord( $der[3] );
		$r         = substr( $der, 4, $r_length );
		$s         = substr( $der, 6 + $r_length );
		$signature = str_pad( ltrim( $r, "\0" ), 32, "\0", STR_PAD_LEFT ) . str_pad( ltrim( $s, "\0" ), 32, "\0", STR_PAD_LEFT );

		return $input . '.' . self::base64url( $signature );
	}

	/**
	 * Adds a new proof to every DPoP request to the connected org, including retries.
	 *
	 * @since 3.48.5
	 *
	 * @param array  $args The request arguments.
	 * @param string $url  The request URL.
	 * @return array
	 */
	public function add_proof( $args, $url ) {

		if ( ! isset( $args['headers']['Authorization'] ) || 0 !== strpos( $args['headers']['Authorization'], 'DPoP ' ) ) {
			return $args;
		}

		$instance = wp_parse_url( (string) apply_filters( 'wpf_salesforce_instance_url', wpf_get_option( 'sf_instance_url' ) ) );
		$request  = wp_parse_url( $url );

		if ( empty( $instance['host'] ) || empty( $request['host'] ) || 'https' !== $request['scheme'] || 0 !== strcasecmp( $instance['host'], $request['host'] ) ) {
			return $args;
		}

		$tokens = $this->tokens->get();

		$args['headers']['DPoP'] = $this->create_proof(
			$args['method'],
			$url,
			isset( $tokens['nonce'] ) ? $tokens['nonce'] : '',
			substr( $args['headers']['Authorization'], 5 )
		);

		return $args;
	}
}
