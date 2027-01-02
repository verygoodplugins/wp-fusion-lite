<?php
/**
 * WP Fusion - Activity Log Masking
 *
 * @package   WP Fusion
 * @copyright Copyright (c) 2026, Very Good Plugins, https://verygoodplugins.com
 * @license   GPL-3.0+
 * @since     3.48.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Hides passwords, API keys and tokens in log entries.
 *
 * A value is hidden because of the name it is stored under, or because it is one of the site's own
 * credentials. What is logged is usually also what is being sent, so this only works on copies.
 *
 * @since 3.48.4
 */
class WPF_Log_Masker {

	/**
	 * Names to hide. Case, "_" and "-" don't matter, and "*" stands for any text.
	 *
	 * @since 3.48.4
	 */
	const FIELDS = array(
		'*passw*',
		'*user_pass*',
		'*api_pass',
		'*pwd',
		'pass',
		'pass1*',
		'pass2',
		'repeat_pass',
		'*AccountNumber', // Card numbers in Paid Memberships Pro.
		'*cvv',
		'authorization',
		'proxy_authorization',
		'*http_authorization',
		'authentication',
		'*cookie',
		'cookies',
		'session_tokens',
		'sessionName', // Vtiger.
		'*api_key',
		'*access_key',
		'*secret_key',
		'*private_key',
		'*license_key',
		'*activation_key',
		'*secret',
		'*token',
		'code_verifier',
		'dpop',
	);

	/**
	 * Settings that hold a credential.
	 *
	 * @since 3.48.4
	 */
	const SETTINGS = '/^(?!return_password)(?!.*expires)(?:.*_)?(?:key|secret|token|pass|password|session)(?:_.*)?$|^event_tracking_id$|^mailengine_client_id$/';

	/**
	 * Logged instead of something that could not be checked.
	 *
	 * @since 3.48.4
	 */
	const UNCHECKED = '[masked: this could not be checked for passwords and keys]';

	/**
	 * What to look for in text and what to show instead, in every spelling.
	 *
	 * @since 3.48.4
	 * @var array
	 */
	private static $replacements = array();

	/**
	 * The stored API keys, by what is shown instead.
	 *
	 * @since 3.48.4
	 * @var array
	 */
	private static $keys = array();

	/**
	 * Names that were already checked. The value is empty if the name is not a secret.
	 *
	 * @since 3.48.4
	 * @var array
	 */
	private static $names = array();

	/**
	 * Regular expressions for a name, a name with its value, and an HTTP header in text.
	 *
	 * @since 3.48.4
	 * @var array
	 */
	private static $patterns = array();

	/**
	 * The fields and settings that the above was built from.
	 *
	 * @since 3.48.4
	 * @var array
	 */
	private static $state = array();

	/**
	 * Objects from the current entry and their masked copies, they can contain each other.
	 *
	 * @since 3.48.4
	 * @var array
	 */
	private static $objects = array();

	/**
	 * Whether the replacements have more than the site's own credentials.
	 *
	 * @since 3.48.4
	 * @var bool
	 */
	private static $has_passwords = false;

	/**
	 * Hides the secrets in anything that is about to be logged.
	 *
	 * @since 3.48.4
	 *
	 * @param mixed $data The message, context, or part of an API call.
	 * @return mixed A masked copy, or the same data if there was nothing to hide. If there was an error,
	 *               the data is replaced with a text, inside of an array if it was one.
	 */
	public static function mask( $data ) {

		try {

			// Go again if a password was found, it can also be in a field that came before it.
			do {
				self::prepare();

				$known         = self::$replacements;
				$data          = self::walk( $data );
				self::$objects = array();
			} while ( $known !== self::$replacements );

			return $data;

		} catch ( Throwable $e ) {

			// Logging must not interrupt the page. The credentials may be incomplete now, so load them again next time.
			self::$state   = array();
			self::$objects = array();

			return is_array( $data ) ? array( self::UNCHECKED ) : self::UNCHECKED;
		}
	}

	/**
	 * Hides a value wherever it appears during the rest of the request.
	 *
	 * @since 3.48.4
	 *
	 * @param mixed  $value The value.
	 * @param string $name  What the value is, for example the name of the setting.
	 */
	public static function add_secret( $value, $name = 'password' ) {

		// Shorter values would also match ordinary words.
		if ( ! is_string( $value ) || strlen( $value ) < 6 || ! preg_match( '/.{8}|[^a-z]/s', $value ) || isset( self::$replacements[ $value ] ) || self::has_mask( $value ) ) {
			return;
		}

		// An import can go through thousands of passwords. Start over, the settings are loaded again.
		if ( count( self::$replacements ) > 500 ) {
			self::$replacements = array();
			self::$state        = array();
		}

		self::$has_passwords = true;

		$mask = self::get_mask( $value, $name );
		$json = substr( (string) wp_json_encode( $value ), 1, -1 );

		foreach ( array( $value, rawurlencode( $value ), urlencode( $value ), $json, str_replace( '\/', '/', $json ), base64_encode( $value ) ) as $spelling ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			self::$replacements[ $spelling ]                                 = $mask;
			self::$replacements[ htmlspecialchars( $spelling, ENT_QUOTES ) ] = $mask; // Older entries have the JSON escaped for HTML.
		}

		unset( self::$replacements[''] );
		uksort( self::$replacements, fn( $a, $b ) => strlen( $b ) - strlen( $a ) ); // One secret can be the start of another.

		if ( '[masked]' !== $mask ) {
			self::$keys[ $mask ] = $value;
		}
	}

	/**
	 * Checks if a password was found, or added, since the last call to forget_passwords().
	 *
	 * @since 3.48.4
	 *
	 * @return bool Whether there are any besides the site's own credentials.
	 */
	public static function has_passwords() {
		return self::$has_passwords;
	}

	/**
	 * Forgets the passwords that were found, so they aren't looked for in unrelated entries.
	 *
	 * @since 3.48.4
	 */
	public static function forget_passwords() {
		self::$replacements  = array();
		self::$keys          = array();
		self::$state         = array(); // The credentials are loaded again with the next entry.
		self::$has_passwords = false;
	}

	/**
	 * Puts the site's own API keys back into a logged URL or request body, so it can be sent again.
	 *
	 * @since 3.48.4
	 *
	 * @param mixed $data The data.
	 * @return mixed The data. Passwords and unknown keys are still masked.
	 */
	public static function restore( $data ) {

		self::prepare();

		if ( is_array( $data ) ) {
			return array_map( array( __CLASS__, 'restore' ), $data );
		}

		foreach ( is_string( $data ) ? self::$keys : array() as $mask => $key ) {
			$data = $data === $mask ? $key : str_replace( array( '=' . $mask, '"' . $mask . '"' ), array( '=' . rawurlencode( $key ), wp_json_encode( $key ) ), $data );
		}

		return $data;
	}

	/**
	 * Checks for masked values.
	 *
	 * @since 3.48.4
	 *
	 * @param mixed $data The data.
	 * @return bool Whether something in the data was masked.
	 */
	public static function has_mask( $data ) {
		return false !== strpos( (string) maybe_serialize( $data ), '[masked' );
	}

	/**
	 * Loads the names and credentials, if they changed since the last entry.
	 *
	 * @since 3.48.4
	 */
	private static function prepare() {

		static $is_filtering = false;

		if ( $is_filtering ) {
			self::$patterns = self::$patterns ? self::$patterns : self::get_patterns( self::FIELDS );
			return; // The filter below logged something itself.
		}

		$is_filtering = true;

		try {

			/**
			 * Filters the names of the fields that are masked in the activity log.
			 *
			 * @since 3.48.4
			 *
			 * @param string[] $fields The names, for example "*_token". Case, "_" and "-" don't matter.
			 */
			$fields = (array) apply_filters( 'wpf_log_masked_fields', self::FIELDS );
		} finally {
			$is_filtering = false;
		}

		$settings = (array) wp_fusion()->settings->options;
		$state    = array( $fields, $settings, count( $GLOBALS['wp_filter'] ) );

		// This is quick, PHP doesn't look inside of an array that is still the same one.
		if ( $state === self::$state ) {
			return;
		}

		self::$state    = $state; // Set first, reading a setting can log something.
		self::$patterns = self::get_patterns( $fields );
		self::$names    = array();

		// Passwords are sent under the ID of a CRM field, which doesn't say that they are passwords.
		$contact_fields = wpf_get_option( 'contact_fields', array() );

		foreach ( array( wpf_get_option( 'return_password_field' ), $contact_fields['user_pass']['crm_field'] ?? '' ) as $field ) {

			if ( ! $field || ! is_scalar( $field ) ) {
				continue;
			}

			self::$names[ $field ] = 'password';

			// ActiveCampaign returns "field[12,0]" as 12.
			if ( preg_match( '/^field\[(\d+)/', $field, $matches ) ) {
				self::$names[ $matches[1] ] = 'password';
			}

			// Sender uses "name__id", and only one of them in the API.
			if ( 'sender' === wpf_get_option( 'crm' ) ) {
				self::$names += array_fill_keys( array_filter( explode( '__', $field ) ), 'password' );
			}

			// Keap uses numbers in the API, and ignores special characters when it looks them up.
			foreach ( (array) wpf_get_option( 'api_custom_fields', array() ) as $name => $id ) {
				if ( preg_replace( '/[^a-z0-9]/i', '', $name ) === preg_replace( '/[^a-z0-9]/i', '', $field ) ) {
					self::$names[ $id ] = 'password';
				}
			}
		}

		// Settings can also come from a constant or filter. Replaced tokens stay on the list.
		$has_passwords = self::$has_passwords;
		$names         = str_replace( 'wpf_get_setting_', '', preg_grep( '/^wpf_get_setting_/', array_keys( $GLOBALS['wp_filter'] ) ) );

		foreach ( preg_grep( self::SETTINGS, array_merge( array_keys( $settings ), $names ) ) as $name ) {
			self::add_secret( $settings[ $name ] ?? '', $name );
			self::add_secret( wpf_get_option( $name ), $name );
		}

		self::$has_passwords = $has_passwords;
	}

	/**
	 * Builds the regular expressions.
	 *
	 * @since 3.48.4
	 *
	 * @param string[] $fields The names to hide.
	 * @return array The regular expressions.
	 */
	private static function get_patterns( $fields ) {

		$names = array( '(?!)' ); // Matches nothing.
		$ends  = array( '(?!)' );

		foreach ( array_filter( $fields, 'is_string' ) as $field ) {

			$name = preg_replace( '/[_ ]+|(?:\\\\-)+/', '[_\- ]?', preg_quote( ltrim( $field, '*' ), '~' ) );
			$name = str_replace( '\*', '[\w-]*', $name );

			if ( '' === $name ) {
				continue;
			} elseif ( 0 === strpos( $field, '*' ) ) {
				$ends[] = $name; // Looking for all of these at once is a lot faster.
			} else {
				$names[] = $name;
			}
		}

		// Names like "last_password_reset" or "next_page_token" say something about a secret, or aren't one.
		$names = '(?![\w-]*(?:strength|reset|changed|protected|required|expir[a-z]*|page[_-]?token)(?![\w-]))[\w-]*(?:' . implode( '|', $ends ) . ')|' . implode( '|', $names );

		return array(
			'name'    => '~^(?:' . str_replace( array( '[\w-]*', '(?![\w-])' ), array( '.*', '$' ), $names ) . ')$~isD',
			'pairs'   => '~(?:(?<![\w-])|(?<=%5B))(' . $names . ')(?|'
				. '((?:\]|%5D)*=["\'])([^"\'<>]++)' // Attributes, as in name="value".
				. '|((?:\]|%5D)*=(?!=|>|&gt;))([^&\s"\'<>\\\\]++)' // URLs and forms, as in name=value.
				. '|("\s*:\s*")((?:[^"\\\\]|\\\\.)++)' // JSON.
				. '|(\\\\+"\s*:\s*\\\\+")((?:[^"\\\\]|\\\\(?!"))++)' // JSON inside of JSON.
				. '|(&quot;\s*:\s*&quot;)((?:(?!&quot;).)++)' // JSON that was escaped for HTML.
				. '|(";s:\d+:")([^"]++)' // Serialized data.
				. '|((?::[^\]\r\n]*)?\]\s*=(?:>|&gt;) )(?!Array\b|[\w\\\\]+ Object\b)([^\r\n]++)' // The output of print_r().
				. ')~i',
			'headers' => '~(?<![\w-])(?|'
				. '((?:(?:proxy-)?authorization|authentication|x-[\w-]*(?:key|token)|api-(?:key|token))\s*:\s*(?:[\w-]+:?\s+)?)(?=\S*\d)([\w+/=.\~|:-]{8,})'
				. '|(Bearer\s+)(?=\S*\d)([\w+/=.\~|-]{16,})'
				. '|(Basic\s+)(?=\S*(?:[\d+/=]|(?-i:[a-z][A-Z]\S*[a-z][A-Z])))(?=\S*(?-i:[A-Z]))(?=\S*(?-i:[a-z]))([a-z\d+/=]{16,})(?![\w-])'
				. ')~i',
		);
	}

	/**
	 * Masks a value of any type.
	 *
	 * @since 3.48.4
	 *
	 * @param mixed  $value  The value.
	 * @param string $secret The name of the secret, to mask everything inside of the value.
	 * @param string $field  The name of the field the value is in.
	 * @param int    $depth  How deep the value is nested.
	 * @return mixed The same value if there was nothing to hide, otherwise a masked copy.
	 */
	private static function walk( $value, $secret = '', $field = '', $depth = 0 ) {

		if ( is_scalar( $value ) && ! is_bool( $value ) ) {

			$masked = '' === $secret ? self::mask_text( (string) $value, $depth ) : self::get_mask( (string) $value, $secret );

			return (string) $value === $masked ? $value : $masked;
		}

		if ( is_object( $value ) && ! $value instanceof Closure ) {

			$id = spl_object_id( $value ) . $secret;

			if ( isset( self::$objects[ $id ] ) ) {
				return self::$objects[ $id ][1];
			}

			// The object is kept with it, so that its ID isn't used again.
			self::$objects[ $id ] = array( $value, '*RECURSION*' );
			$properties           = array();

			foreach ( (array) $value as $key => $item ) {
				$properties[ substr( strrchr( "\0" . $key, "\0" ), 1 ) ] = $item; // Without the prefix of private properties.
			}

			$masked = self::walk( $properties, $secret, $field, $depth );

			if ( $masked === $properties ) {
				$masked = $value;
			} elseif ( $value instanceof stdClass && is_array( $masked ) ) {
				$masked = (object) $masked;
			}

			self::$objects[ $id ][1] = $masked;

			return $masked;
		}

		if ( ! is_array( $value ) || $depth > 30 ) {
			return is_array( $value ) ? '*RECURSION*' : $value;
		}

		$copy = array(); // Built from scratch, writing to a reference in the original would change it.
		$pair = '';

		// Most APIs use records with the ID of a field and its value.
		foreach ( array( 'id', 'name', 'Name', 'name_std', 'field', 'field_identifier', 'property', 'key', 'customFieldId', 'custom_field_id', 'custom_field_definition_id', 'definition' ) as $label ) {
			if ( '' === $pair && isset( $value[ $label ] ) ) {
				$id   = (array) $value[ $label ];
				$id   = $id['id'] ?? $id[0] ?? ''; // Capsule has the ID inside of the definition.
				$pair = is_scalar( $id ) ? self::get_secret_name( (string) $id ) : '';
			}
		}

		foreach ( $value as $key => $item ) {

			$name = $secret;

			// CRM field IDs can be numbers, those only mean something in a list of fields.
			if ( '' === $name && ( is_string( $key ) || in_array( $field, array( 'meta_array', 'meta_array_nofilter' ), true ) ) ) {
				$name = self::get_secret_name( $key );
			}

			if ( '' === $name && in_array( $key, array( 'value', 'Value', 'values', 'content', 'field_value', 'fieldValue', 'val' ), true ) ) {
				$name = $pair;
			} elseif ( '' === $name && 'code' === $key && isset( $value['grant_type'] ) ) {
				$name = 'code'; // OAuth authorization code.
			}

			// The same password is probably about to be sent to the CRM.
			if ( '' === $secret && preg_match( '/(?:pass|pwd)(?!.*hint)/i', $name ) ) {
				self::add_secret( $item );
			}

			$copy[ $key ] = self::walk( $item, $name, (string) $key, $depth + 1 );
		}

		return $copy === $value ? $value : $copy;
	}

	/**
	 * Masks the secrets in a text, URL, or request body.
	 *
	 * @since 3.48.4
	 *
	 * @param string $text  The text.
	 * @param int    $depth How deep the text is nested.
	 * @return string The masked text.
	 */
	private static function mask_text( $text, $depth ) {

		if ( strlen( $text ) < 6 ) {
			return $text;
		}

		$text = str_replace( array_keys( self::$replacements ), self::$replacements, $text );

		if ( false !== strpbrk( $text, '=:' ) ) {
			$text = preg_replace_callback(
				self::$patterns['pairs'],
				fn( $matches ) => $matches[1] . $matches[2] . self::get_mask( $matches[3], $matches[1] ),
				$text
			);
		}

		if ( is_string( $text ) && strlen( $text ) >= 16 ) {
			$text = preg_replace_callback(
				self::$patterns['headers'],
				fn( $matches ) => $matches[1] . self::get_mask( $matches[2], preg_match( '/basic/i', $matches[1] ) ? 'password' : 'key' ),
				$text
			);
		}

		// Decoding a request body also finds nested fields.
		if ( is_string( $text ) && in_array( substr( ltrim( $text ), 0, 1 ), array( '{', '[' ), true ) ) {

			$decoded = json_decode( $text );
			$masked  = self::walk( $decoded, '', '', $depth + 1 );

			if ( $masked !== $decoded ) {
				$text = wp_json_encode( $masked );
			}
		}

		// Don't log what we couldn't check.
		return is_string( $text ) ? $text : self::UNCHECKED;
	}

	/**
	 * Checks if a name belongs to a secret.
	 *
	 * @since 3.48.4
	 *
	 * @param string|int $name The name.
	 * @return string The name to use for get_mask(), or an empty string.
	 */
	private static function get_secret_name( $name ) {

		if ( isset( self::$names[ $name ] ) ) {
			return self::$names[ $name ];
		}

		if ( count( self::$names ) > 1000 ) {
			self::$names = array_filter( self::$names ); // Some CRMs use record IDs as names.
		}

		self::$names[ $name ] = preg_match( self::$patterns['name'], $name ) ? (string) $name : '';

		return self::$names[ $name ];
	}

	/**
	 * Gets the text shown instead of a secret.
	 *
	 * @since 3.48.4
	 *
	 * @param string $value The secret.
	 * @param string $name  The name of the secret. The last characters are only shown for keys.
	 * @return string The mask. It never has to be escaped or encoded.
	 */
	private static function get_mask( $value, $name ) {

		$is_key = preg_match( '/key|token|secret|auth|_id$/i', $name ) && ! preg_match( '/pass|pwd/i', $name );
		$scheme = '';

		// Keep the first word of "Bearer 1a2b3c".
		if ( $is_key && preg_match( '/^([a-z][\w-]{2,19}:?\s+)(\S+)$/iD', $value, $matches ) ) {
			list( , $scheme, $value ) = $matches;
		}

		if ( '' === $value || preg_match( '/^\[masked(?:\.{3}[\w-]{4})?\]$/D', $value ) ) {
			return $scheme . $value;
		}

		// Basic authentication ends with a password.
		if ( $is_key && strlen( $value ) >= 16 && 0 !== stripos( $scheme, 'basic' ) && preg_match( '/[\w-]{4}$/D', rawurldecode( $value ), $matches ) ) {
			return $scheme . '[masked...' . $matches[0] . ']';
		}

		return $scheme . '[masked]';
	}
}
