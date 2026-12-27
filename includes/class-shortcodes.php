<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

class WPF_Shortcodes {

	/**
	 * The [user_meta] shortcodes that aren't provided by another plugin.
	 *
	 * @since 3.48.4
	 * @var string[]
	 */
	private $user_meta_shortcodes = array();

	/**
	 * The posts that an excerpt is being generated for, with the innermost one last.
	 *
	 * @since 3.48.4
	 * @var array
	 */
	private $excerpt_posts = array();

	/**
	 * The current post at the start of each widget area that's being printed.
	 *
	 * @since 3.48.4
	 * @var array
	 */
	private $sidebars = array();

	public function __construct() {

		add_shortcode( 'wpf', array( $this, 'shortcodes' ) );
		add_shortcode( 'wpf_update_tags', array( $this, 'shortcode_update_tags' ) );
		add_shortcode( 'wpf_update_meta', array( $this, 'shortcode_update_meta' ) );

		add_shortcode( 'wpf_loggedin', array( $this, 'shortcode_loggedin' ) );
		add_shortcode( 'wpf_loggedout', array( $this, 'shortcode_loggedout' ) );

		add_shortcode( 'wpf_user_can_access', array( $this, 'shortcode_user_can_access' ) );

		if ( ! shortcode_exists( 'user_meta' ) ) {
			add_shortcode( 'user_meta', array( $this, 'shortcode_user_meta' ) );
			add_shortcode( 'wpf_limited_user_meta', array( $this, 'shortcode_user_meta' ) );
			$this->user_meta_shortcodes[] = 'user_meta';
		}

		if ( ! shortcode_exists( 'user_meta_if' ) ) {
			add_shortcode( 'user_meta_if', array( $this, 'shortcode_user_meta_if' ) );
			add_shortcode( 'wpf_limited_user_meta_if', array( $this, 'shortcode_user_meta_if' ) );
			$this->user_meta_shortcodes[] = 'user_meta_if';
		}

		// Text that a page can print before the page's own shortcodes run.
		$hooks = array( 'the_title', 'get_the_excerpt', 'comment_text', 'get_comment_excerpt', 'get_comment_author', 'the_author', 'get_search_query', 'embed_oembed_html' );

		foreach ( array( 'display_name', 'nickname', 'first_name', 'last_name', 'description', 'user_description' ) as $field ) {
			$hooks[] = 'get_the_author_' . $field;
		}

		foreach ( $hooks as $hook ) {
			add_filter( $hook, array( $this, 'contain_user_meta_shortcodes' ), PHP_INT_MIN, 2 ); // Some sites run shortcodes in titles or comments.
			add_filter( $hook, array( $this, 'contain_user_meta_shortcodes' ), PHP_INT_MAX, 2 );
		}

		// Generating an excerpt runs the shortcodes of a post that isn't always the current one.
		add_action( 'dynamic_sidebar_before', array( $this, 'start_sidebar' ) );
		add_action( 'dynamic_sidebar_after', array( $this, 'end_sidebar' ) );
		add_filter( 'get_the_excerpt', array( $this, 'start_excerpt' ), PHP_INT_MIN, 2 );
		add_filter( 'get_the_excerpt', array( $this, 'end_excerpt' ), PHP_INT_MAX );

		add_filter( 'the_content', array( $this, 'contain_user_meta_shortcodes' ), PHP_INT_MAX );
		add_filter( 'render_block', array( $this, 'contain_user_meta_shortcodes_in_block' ), PHP_INT_MAX, 2 );
		add_filter( 'block_bindings_source_value', array( $this, 'contain_user_meta_shortcodes_in_binding' ), PHP_INT_MAX, 2 );

		if ( ! shortcode_exists( 'the_excerpt' ) ) {
			add_shortcode( 'the_excerpt', array( $this, 'shortcode_the_excerpt' ) );
		}
	}


	/**
	 * Handles content restriction shortcodes
	 *
	 * @access public
	 * @return mixed
	 */
	public function shortcodes( $atts, $content = '' ) {

		if ( ( is_array( $atts ) && in_array( 'logged_out', $atts ) ) || $atts == 'logged_out' ) {
			$atts['logged_out'] = true;
		}

		$atts = shortcode_atts(
			array(
				'tag'        => '',
				'not'        => '',
				'method'     => '',
				'logged_out' => false,
			),
			$atts,
			'wpf'
		);

		$atts = wpf_shortcode_atts( $atts );

		if ( false !== strpos( $atts['tag'], '“' ) || false !== strpos( $atts['not'], '“' ) ) {
			// translators: %s is the name of the shortcode.
			return '<pre>' . sprintf( __( 'Oops! Curly quotes were found in a shortcode parameter of the %s shortcode. Curly quotes do not work with shortcode attributes.', 'wp-fusion-lite' ), '[wpf]' ) . '</pre>';
		}

		// Hide content for non-logged in users.
		if ( ! wpf_is_user_logged_in() && false === $atts['logged_out'] ) {
			return false;
		}

		$user_tags = wp_fusion()->user->get_tags();

		$user_tags = str_replace( '[', '(', $user_tags );
		$user_tags = str_replace( ']', ')', $user_tags );

		$proceed_tag = false;
		$proceed_not = false;

		if ( ! empty( $atts['tag'] ) ) {

			$tags       = array();
			$tags_split = explode( ',', $atts['tag'] );

			// Get tag IDs where needed
			foreach ( $tags_split as $tag ) {
				if ( is_numeric( $tag ) ) {
					$tags[] = $tag;
				} else {
					$tags[] = wp_fusion()->user->get_tag_id( $tag );
				}
			}

			foreach ( $tags as $tag ) {

				if ( in_array( $tag, $user_tags ) ) {
					$proceed_tag = true;

					if ( $atts['method'] == 'any' ) {
						break;
					}
				} else {
					$proceed_tag = false;

					if ( $atts['method'] != 'any' ) {
						break;
					}
				}
			}

			// If we're overriding.
			if ( get_query_var( 'wpf_tag' ) ) {
				if ( in_array( get_query_var( 'wpf_tag' ), $tags ) ) {
					$proceed_tag = true;
				}
			}
		} else {
			$proceed_tag = true;
		}

		if ( ! empty( $atts['not'] ) ) {

			$tags       = array();
			$tags_split = explode( ',', $atts['not'] );

			// Get tag IDs where needed
			foreach ( $tags_split as $tag ) {
				if ( is_numeric( $tag ) ) {
					$tags[] = $tag;
				} else {
					$tags[] = wp_fusion()->user->get_tag_id( trim( $tag ) );
				}
			}

			foreach ( $tags as $tag ) {
				if ( in_array( $tag, $user_tags ) ) {
					$proceed_not = false;
					break;
				} else {
					$proceed_not = true;
				}
			}

			// If we're overriding.
			if ( get_query_var( 'wpf_tag' ) ) {
				if ( in_array( get_query_var( 'wpf_tag' ), $tags ) ) {
					return false;
				}
			}
		} else {
			$proceed_not = true;
		}

		// Check for else condition.

		if ( false !== strpos( $content, '[else]' ) ) {

			// Clean up old [/else] from pre 3.33.19.
			$content = str_replace( '[/else]', '', $content );

			$else_content = explode( '[else]', $content );

			// Remove the else content from the main content.
			$content      = $else_content[0];
			$else_content = $else_content[1];

		}

		if ( $proceed_tag == true && $proceed_not == true ) {
			$can_access = true;
		} else {
			$can_access = false;
		}

		global $post;

		// If admins are excluded from restrictions.
		if ( wpf_admin_override() ) {
			$can_access = true;
		}

		$can_access = apply_filters( 'wpf_user_can_access', $can_access, wpf_get_current_user_id(), false );

		if ( true === $can_access ) {

			return do_shortcode( shortcode_unautop( $content ) );

		} elseif ( ! empty( $else_content ) ) {

			return do_shortcode( shortcode_unautop( $else_content ) );

		}
	}


	/**
	 * Update tags shortcode
	 *
	 * @access public
	 * @return null
	 */
	public function shortcode_update_tags() {

		if ( wpf_is_user_logged_in() && ! is_admin() ) {
			wp_fusion()->user->get_tags( wpf_get_current_user_id(), true );
		}

		return '<!-- wpf_update_tags -->';
	}

	/**
	 * Update meta data shortcode
	 *
	 * @access public
	 * @return null
	 */
	public function shortcode_update_meta() {

		if ( wpf_is_user_logged_in() && ! is_admin() ) {
			wp_fusion()->user->pull_user_meta( wpf_get_current_user_id() );
		}

		return '<!-- wpf_update_meta -->';
	}

	/**
	 * Keeps [user_meta] shortcodes in someone else's text from running with the access of the page that prints it.
	 *
	 * Lists of posts, comments and so on are printed before the page's own shortcodes run, so shortcodes left
	 * in them would run as if they were written by the author of the page.
	 *
	 * @since 3.48.4
	 *
	 * @param mixed       $text The text. Other plugins sometimes filter it to something else.
	 * @param int|WP_Post $post The post, for the_title and get_the_excerpt.
	 * @return string The text.
	 */
	public function contain_user_meta_shortcodes( $text, $post = null ) {

		if ( ! is_string( $text ) || false === strpos( $text, '[' ) ) {
			return $text;
		}

		$hook    = current_filter();
		$runs    = false !== has_filter( $hook, 'do_shortcode' );
		$trusted = false; // Anyone can write a comment or change their name.
		$example = false;

		if ( 'the_content' === $hook ) {
			$trusted = ! $runs && $this->is_trusted_context();
			$runs    = ! $runs; // The post's own shortcodes have run already, so any that are left are text, like [[user_meta]].

			// Unless this is printed in something that still has to run its shortcodes, like another page.
			$outer   = array_filter( array_slice( $GLOBALS['wp_current_filter'], 0, -1 ), static fn( $filter ) => false !== has_filter( $filter, 'do_shortcode' ) );
			$example = ! $outer && $this->is_trusted_context();
		} elseif ( 'get_the_excerpt' === $hook || 'the_title' === $hook ) {
			$trusted = $this->is_trusted_author( get_post( $post ) );
			$runs    = $runs || 'get_the_excerpt' === $hook;
		}

		return $trusted ? $text : $this->replace_user_meta_shortcodes( $text, $runs, $example );
	}

	/**
	 * Does the same for blocks that print someone else's text without any of those filters.
	 *
	 * @since 3.48.4
	 *
	 * @param mixed $html  The rendered block. Other plugins sometimes filter it to something else.
	 * @param array  $block The parsed block.
	 * @return string The rendered block.
	 */
	public function contain_user_meta_shortcodes_in_block( $html, $block ) {

		if ( ! is_string( $html ) || false === strpos( $html, '[user_meta' ) || ! isset( $block['blockName'] ) ) {
			return $html;
		}

		$attrs = isset( $block['attrs'] ) ? $block['attrs'] : array();
		$name  = 'core/legacy-widget' === $block['blockName'] && isset( $attrs['idBase'] ) ? 'core/' . $attrs['idBase'] : $block['blockName'];

		// Comments, feeds, and terms, which Authors can create.
		if ( preg_match( '/^core\/(?:avatar|breadcrumbs|categories|latest-comments|post-terms|query-title|rss|tag[-_]cloud|term-(?:description|name))$/', $name ) ) {
			return $this->replace_user_meta_shortcodes( $html, false );
		}

		if ( 'core/block' === $name && ! empty( $attrs['ref'] ) ) {
			$trusted = $this->is_trusted_author( get_post( $attrs['ref'] ) );
		} elseif ( 'core/page-list' === $name || ( 'core/latest-posts' === $name && isset( $attrs['displayPostContentRadio'] ) && 'full_post' === $attrs['displayPostContentRadio'] ) ) {
			$trusted = false; // The raw text of several posts (before WordPress 7.1 for the latest posts), so there's no telling who wrote what.
		} else {
			// Text that isn't in the block itself, like a shortened excerpt, a footnote or a custom field, belongs to the current post.
			$trusted = ! empty( $block['innerBlocks'] ) || false !== strpos( wp_json_encode( $block ), '[user_meta' ) || $this->is_trusted_author( get_post() );
		}

		return $trusted ? $html : $this->replace_user_meta_shortcodes( $html, true );
	}

	/**
	 * Does the same for the name or description of a term that a block is connected to.
	 *
	 * The rest of the block, like its caption or link text, was written by the author of the page. Connecting
	 * a block to a term needs WordPress 6.9, and this filter exists since 6.7.
	 *
	 * @since 3.48.4
	 *
	 * @param mixed  $value  The value for the block.
	 * @param string $source The name of the source that the value comes from.
	 * @return mixed The value.
	 */
	public function contain_user_meta_shortcodes_in_binding( $value, $source ) {
		return 'core/term-data' === $source && is_string( $value ) ? $this->replace_user_meta_shortcodes( $value, false ) : $value;
	}

	/**
	 * Replaces the [user_meta] shortcodes in a text that can't use the access of the page that prints it.
	 *
	 * @since 3.48.4
	 *
	 * @param string $text    The text.
	 * @param bool   $run     True to limit the shortcodes wherever they run, false to show them as text.
	 * @param bool   $example True to keep an example in an attribute as it is, so it can be copied. Only for text by a trusted author.
	 * @return string The text.
	 */
	private function replace_user_meta_shortcodes( $text, $run, $example = false ) {

		$html = '(?:<[^>]*+>)*+'; // Shortening a text strips its tags, which would join "[user_<b></b>meta" back together.

		foreach ( $this->user_meta_shortcodes as $tag ) {

			if ( ! $run && ! $example && false !== strpos( $text, $tag ) ) {
				// Inside a tag, like in a link, wp_kses() would turn "&#091;" back into "[" since WordPress 7.0.
				$text = preg_replace_callback( '/<[^<>]++/', static fn( $html_tag ) => preg_replace( '/\[(?=\/?' . $tag . '(?![\w-]))/', '[_', $html_tag[0] ), $text );
			}

			// "&#091;" looks the same as "[" but doesn't start a shortcode. do_shortcode() would turn "&#91;" back into "[".
			$text = preg_replace( '/\[(' . $html . '\/?' . $html . ')(?=' . implode( $html, str_split( $tag ) ) . '(?![\w-]))/', $run ? '[$1wpf_limited_' : '&#091;$1', $text );
		}

		return $text;
	}

	/**
	 * Remembers which post an excerpt is generated for.
	 *
	 * @since 3.48.4
	 *
	 * @param string      $excerpt The excerpt.
	 * @param int|WP_Post $post    The post.
	 * @return string The excerpt.
	 */
	public function start_excerpt( $excerpt, $post = null ) {

		$this->excerpt_posts[] = get_post( $post );

		return $excerpt;
	}

	/**
	 * Forgets the post again when its excerpt is done.
	 *
	 * @since 3.48.4
	 *
	 * @param string $excerpt The excerpt.
	 * @return string The excerpt.
	 */
	public function end_excerpt( $excerpt ) {

		array_pop( $this->excerpt_posts );

		return $excerpt;
	}

	/**
	 * Notes that a widget area is being printed.
	 *
	 * @since 3.48.4
	 */
	public function start_sidebar() {
		$this->sidebars[] = isset( $GLOBALS['post'] ) ? $GLOBALS['post'] : null;
	}

	/**
	 * Notes that a widget area is done.
	 *
	 * @since 3.48.4
	 */
	public function end_sidebar() {
		array_pop( $this->sidebars );
	}

	/**
	 * Whether the author of a post is trusted with other people's data.
	 *
	 * @since 3.48.4
	 *
	 * @param WP_Post|null $post The post. Content without an author, like a template, is trusted.
	 * @return bool Whether or not the author is trusted.
	 */
	private function is_trusted_author( $post ) {
		return ! $post || empty( $post->post_author )
			|| 'nav_menu_item' === $post->post_type // Only administrators can edit menus.
			|| user_can( (int) $post->post_author, 'edit_others_posts' )
			|| user_can( (int) $post->post_author, 'unfiltered_html' );
	}

	/**
	 * Whether the author of the current post is trusted, and the author of every post that an excerpt is being generated for.
	 *
	 * @since 3.48.4
	 *
	 * @return bool Whether or not all of the authors are trusted.
	 */
	private function is_trusted_context() {

		$posts = $this->excerpt_posts;

		// Only administrators can edit widgets, but the current post is still the one next to them. A widget
		// that prints other posts changes it, even if one of those is the same post.
		if ( ! $this->sidebars || doing_filter( 'the_content' ) || end( $this->sidebars ) !== ( isset( $GLOBALS['post'] ) ? $GLOBALS['post'] : null ) ) {
			$posts[] = get_post();
		}

		foreach ( $posts as $post ) {
			if ( ! $this->is_trusted_author( $post ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the [user_meta] and [user_meta_if] shortcodes can read a field of the current user.
	 *
	 * Secrets can never be read. A shortcode runs for whoever views it, so if the author of the current
	 * post isn't trusted with other people's data, like a Contributor, it can only read the usual display
	 * fields and the fields enabled for sync. While an excerpt is generated, its author has to be trusted too.
	 *
	 * @since 3.48.4
	 *
	 * @param string $field   The users table column or user meta key.
	 * @param string $tag     The shortcode. The wpf_limited_ ones never have a trusted author.
	 * @param array  $display Additional fields that any author can use.
	 * @return bool Whether or not the field can be read.
	 */
	private function can_read_user_field( $field, $tag, $display = array() ) {

		if ( wpf_is_restricted_user_field( $field ) ) {
			return false;
		}

		$post    = get_post();
		$display = array_merge( $display, array( 'ID', 'user_id', 'user_login', 'user_nicename', 'user_email', 'user_url', 'user_registered', 'display_name', 'nickname', 'first_name', 'last_name', 'description' ) );

		// The contact ID can start an auto-login session, so enabling it for sync isn't enough.
		$allowed = in_array( $field, $display, true )
			|| ( WPF_CONTACT_ID_META_KEY !== $field && wpf_is_field_active( $field ) )
			|| ( 0 !== strpos( $tag, 'wpf_limited_' ) && $this->is_trusted_context() );

		/**
		 * Filters whether the [user_meta] and [user_meta_if] shortcodes can read a field.
		 *
		 * Doesn't apply to secrets, see wpf_is_restricted_user_field().
		 *
		 * @since 3.48.4
		 *
		 * @param bool         $allowed Whether or not the field can be read.
		 * @param string       $field   The users table column or user meta key.
		 * @param WP_Post|null $post    The current post, if any.
		 */
		return (bool) apply_filters( 'wpf_user_meta_shortcode_allowed', $allowed, $field, $post );
	}

	/**
	 * Show a piece of user meta
	 *
	 * The output is safe in HTML text. Values without HTML are also safe in a quoted attribute. When
	 * running this shortcode from PHP to fill an attribute, wrap the result in esc_attr().
	 *
	 * @access public
	 *
	 * @param array  $atts    Shortcode atts.
	 * @param string $content The content to display if the field is empty.
	 * @param string $tag     The shortcode.
	 * @return string
	 */
	public function shortcode_user_meta( $atts, $content = null, $tag = '' ) {

		$atts = shortcode_atts(
			array(
				'field'           => '',
				'date-format'     => '',
				'format'          => '',
				'timezone-offset' => '0',
				'sync_if_empty'   => false,
			),
			$atts
		);

		$atts = wpf_shortcode_atts( $atts );

		if ( false !== strpos( $atts['field'], '“' ) || false !== strpos( $atts['format'], '“' ) ) {
			// translators: %s is the name of the shortcode.
			return '<pre>' . sprintf( __( 'Oops! Curly quotes were found in a shortcode parameter of the %s shortcode. Curly quotes do not work with shortcode attributes.', 'wp-fusion-lite' ), '[user_meta]' ) . '</pre>';
		}

		if ( empty( $atts['field'] ) ) {
			return;
		}

		if ( ! wpf_is_user_logged_in() || ! $this->can_read_user_field( $atts['field'], $tag ) ) {
			return do_shortcode( $content );
		}

		if ( 'user_id' === $atts['field'] ) {
			$atts['field'] = 'ID';
		}

		$user_id   = wpf_get_current_user_id();
		$user_data = get_userdata( $user_id );

		if ( is_object( $user_data ) && property_exists( $user_data->data, $atts['field'] ) ) {

			$value = $user_data->data->{$atts['field']};

		} else {

			$value = get_user_meta( $user_id, $atts['field'], true );

		}

		// Maybe refresh the data once from the CRM if the key doesn't exist at all.
		if ( empty( $value ) && $atts['sync_if_empty'] && ! did_action( 'wpf_user_updated' ) && wp_fusion()->crm->is_field_active( $atts['field'] ) ) {

			if ( ! metadata_exists( 'user', $user_id, $atts['field'] ) ) {

				if ( ! empty( wp_fusion()->user->get_contact_id() ) ) {

					$user_meta = wp_fusion()->user->pull_user_meta();

					if ( isset( $user_meta[ $atts['field'] ] ) ) {
						$value = $user_meta[ $atts['field'] ];
					}
				}
			}
		}

		$value = apply_filters( 'wpf_user_meta_shortcode_value', $value, $atts['field'] );

		// Prevent array-to-string conversion warnings when this value is an array.

		if ( is_array( $value ) ) {
			$value = implode( ', ', $value );
		}

		if ( ! empty( $atts['date-format'] ) && ! empty( $value ) ) {

			if ( ! is_numeric( $value ) || 8 >= strlen( strval( $value ) ) ) {
				// Allows for dates like 2024 or 20240101 to not be treated as timestamps.
				$value = strtotime( $value );
			}

			if ( ! empty( $atts['timezone-offset'] ) ) {
				$value += intval( $atts['timezone-offset'] ) * HOUR_IN_SECONDS;
			}

			// At this point the date is in GMT, let's switch it to local timezone for display.
			$value = date_i18n( $atts['date-format'], $value );

		}

		if ( 'ucwords' === $atts['format'] ) {
			$value = ucwords( $value );
		}

		if ( empty( $value ) && ! is_numeric( $value ) ) {
			return do_shortcode( $content );
		} elseif ( ! preg_match( '/<[a-z\/!?]/i', $value ) ) {
			return esc_html( $value ); // This isn't HTML, but it can have a "<", like "5 < 10".
		} else {
			return wp_kses( $value, apply_filters( 'wpf_wp_kses_allowed_html', wp_kses_allowed_html( 'post' ) ) ); // Rich text keeps its formatting.
		}
	}

	/**
	 * User can access shortcode
	 *
	 * @access public
	 * @return mixed
	 */
	public function shortcode_user_can_access( $atts, $content = '' ) {

		$defaults = array(
			'id' => false,
		);

		$atts = shortcode_atts( $defaults, $atts, 'wpf_user_can_access' );

		if ( false === $atts['id'] ) {
			$atts['id'] = get_the_ID();
		} else {
			$atts['id'] = absint( $atts['id'] );
		}

		// Check for else condition.
		if ( false !== strpos( $content, '[else]' ) ) {

			$else_content = explode( '[else]', $content );

			// Remove the else content from the main content.
			$content      = $else_content[0];
			$else_content = $else_content[1];

		}

		$can_access = wp_fusion()->access->user_can_access( $atts['id'] );

		// If admins are excluded from restrictions.
		if ( wpf_admin_override() ) {
			$can_access = true;
		}

		$can_access = apply_filters( 'wpf_user_can_access', $can_access, wpf_get_current_user_id(), $atts['id'] );

		if ( true == $can_access ) {

			return do_shortcode( shortcode_unautop( $content ) );

		} elseif ( ! empty( $else_content ) ) {

			return do_shortcode( shortcode_unautop( $else_content ) );

		}
	}

	/**
	 * Show content only for logged in users
	 *
	 * @access public
	 * @return string Content
	 */
	public function shortcode_loggedin( $atts, $content = null ) {

		if ( ( wpf_is_user_logged_in() && ! is_null( $content ) ) || is_feed() ) {
			return do_shortcode( $content );
		}
	}


	/**
	 * Show content only for logged out users
	 *
	 * @access public
	 * @return string Content
	 */
	public function shortcode_loggedout( $atts, $content = null ) {

		if ( ( ! wpf_is_user_logged_in() && ! is_null( $content ) ) || is_feed() ) {
			return do_shortcode( $content );
		}
	}


	/**
	 * [usermeta_if] shortcode.
	 *
	 * @since  3.36.5
	 *
	 * @param  array  $atts    Shortcode atts.
	 * @param  string $content The content to display if the condition matches.
	 * @param  string $tag     The shortcode.
	 * @return string The content.
	 */
	public function shortcode_user_meta_if( $atts, $content = null, $tag = '' ) {

		$atts = shortcode_atts(
			array(
				'field'        => '',
				'field_format' => '', // format for the value from meta.
				'value'        => '',
				'value_format' => 'strval', // format for the value we enter.
				'compare'      => '=',
			),
			$atts,
			'user_meta_if'
		);

		$atts = wpf_shortcode_atts( $atts );

		// Check for curly quotes.

		foreach ( $atts as $att ) {

			if ( false !== strpos( $att, '“' ) ) {
				// translators: %s is the name of the shortcode.
				return '<pre>' . sprintf( __( 'Oops! Curly quotes were found in a shortcode parameter of the %s shortcode. Curly quotes do not work with shortcode attributes.', 'wp-fusion-lite' ), '[usermeta_if]' ) . '</pre>';
			}
		}

		$user_id = wpf_get_current_user_id();

		if ( ! $user_id ) {
			return '';
		}

		if ( ! $atts['field'] || ! $this->can_read_user_field( $atts['field'], $tag, array( 'role', WPF_TAGS_META_KEY ) ) ) {
			return '';
		}

		$user_meta = wp_fusion()->user->get_user_meta( $user_id );

		if ( isset( $user_meta[ $atts['field'] ] ) ) {
			$meta_value = $user_meta[ $atts['field'] ];
		} else {
			$meta_value = '';
		}

		$allowed_functions = array(
			'strtolower',
			'strotoupper',
			'strval',
			'abs',
			'ceil',
			'floor',
			'round',
			'strtotime',
		);

		$meta_value = $atts['field_format'] && in_array( $atts['field_format'], $allowed_functions, true ) ? call_user_func( $atts['field_format'], $meta_value ) : $meta_value;
		$value      = $atts['value_format'] && in_array( $atts['value_format'], $allowed_functions, true ) ? call_user_func( $atts['value_format'], $atts['value'] ) : $atts['value'];

		if ( 'strtotime' === $atts['field_format'] && false === $meta_value ) {
			return sprintf( wp_kses_post( 'Oops! Your input string to the <code>%s</code> attribute was not successfully <a href="https://www.php.net/manual/en/function.strtotime.php" target="_blank">parsed by <code>strtotime()</code></a>.', 'wp-fusion-lite' ), $atts['field'] );
		} elseif ( 'strtotime' === $atts['value_format'] && false === $value ) {
			return sprintf( wp_kses_post( 'Oops! Your input string to the <code>%s</code> attribute was not successfully <a href="https://www.php.net/manual/en/function.strtotime.php" target="_blank">parsed by <code>strtotime()</code></a>.', 'wp-fusion-lite' ), $atts['field'] );
		}

		$atts['compare'] = wp_specialchars_decode( $atts['compare'] );

		$show_content = false;
		switch ( $atts['compare'] ) {
			case '<':
			case 'less':
				$show_content = $meta_value < $value;
				break;
			case '<=':
				$show_content = $meta_value <= $value;
				break;
			case '>':
			case 'greater':
				$show_content = $meta_value > $value;
				break;
			case '>=':
				$show_content = $meta_value >= $value;
				break;
			case 'IN':
				if ( is_array( $meta_value ) ) {
					$value = explode( ',', $value );
					$value = array_intersect( $meta_value, $value );
					if ( empty( $value ) ) {
						$show_content = false;
					} else {
						$show_content = true;
					}
				} else {

					$value = explode( ',', $value );

					foreach ( $value as $search ) {
						if ( false !== strpos( $meta_value, trim( $search ) ) ) {
							$show_content = true;
							break;
						}
					}
				}
				break;
			case 'NOT IN':
				if ( is_array( $meta_value ) ) {
					$value = explode( ',', $value );
					$value = array_map( 'trim', $value );
					$value = array_intersect( $meta_value, $value );
					if ( empty( $value ) ) {
						$show_content = true;
					} else {
						$show_content = false;
					}
				} else {
					$value = explode( ',', $value );

					foreach ( $value as $search ) {
						if ( false !== strpos( trim( $meta_value ), trim( $search ) ) ) {
							$show_content = false;
							break;
						} else {
							$show_content = true;
						}
					}
				}
				break;
			case 'ALL':
				if ( is_array( $meta_value ) ) {
					$value = explode( ',', $value );
					$value = array_map( 'trim', $value );
					if ( count( $value ) === count( $meta_value ) ) {
						$value = array_diff( $meta_value, $value );
						if ( empty( $value ) ) {
							$show_content = true;
						}
					}
				} else {
					$value      = explode( ',', $value );
					$value      = array_map( 'trim', $value );
					$meta_value = explode( ',', $meta_value );
					$meta_value = array_map( 'trim', $meta_value );

					if ( count( $value ) === count( $meta_value ) ) {
						$value = array_diff( $meta_value, $value );
						if ( empty( $value ) ) {
							$show_content = true;
						} else {
							$show_content = false;
						}
					}
				}
				break;
			case 'EMPTY':
				$show_content = empty( $meta_value );
				break;
			case 'NOT EMPTY':
				$show_content = ! empty( $meta_value );
				break;
			case '!=':
				$show_content = $meta_value !== $value;
				break;
			default:
				$show_content = $meta_value === $value;
				break;
		}

		if ( ! $show_content ) {
			return '';
		}

		return do_shortcode( $content );
	}

	/**
	 * [the_excerpt] shortcode.
	 *
	 * @since 3.40.7
	 *
	 * @param array $atts   Shortcode atts.
	 * @return string The excerpt.
	 */
	public function shortcode_the_excerpt( $atts ) {

		if ( doing_filter( 'get_the_excerpt' ) ) {
			return false; // prevent looping.
		}

		$atts = shortcode_atts(
			array(
				'length' => '',
			),
			$atts,
			'the_excerpt'
		);

		$atts = wpf_shortcode_atts( $atts );

		if ( ! empty( $atts['length'] ) ) {

			// Possibly modify the excerpt length.

			$length = $atts['length'];

			add_filter(
				'excerpt_length',
				function () use ( &$length ) {
					return $length;
				},
				4242 // 4242 so it's hopefully unique when we remove it.
			);
		}

		$excerpt = get_the_excerpt();

		// Remove the filter.
		remove_all_filters( 'excerpt_length', 4242 );

		return $excerpt;
	}
}

new WPF_Shortcodes();
