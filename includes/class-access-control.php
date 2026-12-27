<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

class WPF_Access_Control {

	/**
	 * Redirect setting that returns a 404 Not Found response instead of redirecting.
	 *
	 * Non-numeric, since get_redirect() treats numeric values as post IDs.
	 *
	 * @since 3.48.2
	 * @var string
	 */
	const REDIRECT_404 = 'wpf-404';

	/**
	 * Cache of post IDs the user can or can't access
	 *
	 * @since 3.37.4
	 * @var array
	 */

	public $can_access_posts = array();

	/**
	 * Determine if the current post has a content area that's filterable by
	 * the_content.
	 *
	 * @since 3.37.30
	 * @var  bool
	 */
	public $can_filter_content = false;

	/**
	 * Keep the taxonomy rules here to avoid hitting the DB multiple times.
	 *
	 * @since 3.41.46
	 * @var  bool|array
	 */
	public $taxonomy_rules = false;

	/**
	 * Keep track of whether we've refreshed the tags for the current user.
	 *
	 * @since 3.43.7
	 * @var  bool
	 */
	public $refreshed_tags = false;

	/**
	 * The priority for the filter queries hook.
	 *
	 * @since 3.43.15
	 * @var  int
	 */
	public $filter_queries_priority = 10;

	/**
	 * Get things started
	 *
	 * @access  public
	 * @since   2.0
	 */
	public function __construct() {

		add_filter( 'map_meta_cap', array( $this, 'protect_settings_meta' ), 10, 4 );

		// Apply tags on view scripts
		add_action( 'wp_enqueue_scripts', array( $this, 'apply_tags_on_view' ) );

		add_action( 'template_redirect', array( $this, 'handle_refresh' ), 10 );

		if ( ! wpf_get_option( 'restrict_content', true ) ) {
			return;
		}

		add_filter( 'wp_get_nav_menu_items', array( $this, 'hide_menu_items' ), 10, 3 );

		// This is expensive so we'll only filter terms if rules are set.
		if ( $this->get_taxonomy_rules() ) {
			add_filter( 'get_terms_args', array( $this, 'get_terms_args' ), 10, 2 );
		}

		// Query / archive filtering
		add_action( 'pre_get_posts', array( $this, 'filter_queries' ), $this->filter_queries_priority );
		add_filter( 'posts_where', array( $this, 'posts_where_restricted_terms' ), 10, 2 );
		add_filter( 'the_posts', array( $this, 'exclude_restricted_posts' ), 10, 2 );

		// Protect pseudo-pages
		add_filter( 'wpf_redirect_post_id', array( $this, 'protect_blog_index' ) );

		// Cache the access
		add_action( 'wpf_tags_modified', array( $this, 'clear_access_cache' ) );
		add_action( 'wpf_started_auto_login', array( $this, 'clear_access_cache' ) );
		add_action( 'set_current_user', array( $this, 'clear_access_cache' ) );

		// Protect post types
		add_filter( 'wpf_post_access_meta', array( $this, 'check_post_type' ), 10, 2 );

		// Protect REST API responses, for the existing post types and for those that are registered later.
		foreach ( get_post_types() as $post_type ) {
			$this->protect_post_type_in_rest( $post_type );
		}

		add_action( 'registered_post_type', array( $this, 'protect_post_type_in_rest' ) );
		add_filter( 'rest_prepare_comment', array( $this, 'protect_rest_comment_response' ), 100, 2 );

		// Protect the embed data, which SEO plugins add a description to.
		add_filter( 'oembed_response_data', array( $this, 'protect_embed_data' ), 100, 2 );

		// Protect feeds. Not in template_redirect(), since archives and other plugins can end that early.
		add_filter( 'the_content_feed', array( $this, 'restrict_rss_feed_content' ) );
		add_filter( 'the_excerpt_rss', array( $this, 'restrict_rss_feed_excerpt' ) );
		add_filter( 'rss_enclosure', array( $this, 'restrict_rss_feed_enclosure' ) );
		add_filter( 'atom_enclosure', array( $this, 'restrict_rss_feed_enclosure' ) );
		add_action( 'wp', array( $this, 'restrict_comment_feed' ) );

		// Protect comments.
		add_filter( 'the_comments', array( $this, 'hide_restricted_comments' ) );
		add_filter( 'woocommerce_cached_widget_id', array( $this, 'separate_widget_cache' ) );
		add_filter( 'widget_update_callback', array( $this, 'clear_widget_cache' ), 10, 4 );
		add_filter( 'comments_open', array( $this, 'restrict_comment_submission' ), 10, 2 );

		// Protect events in The Events Calendar, which has its own REST API, structured data, and calendar exports.
		foreach ( array( 'event', 'venue', 'organizer' ) as $type ) {
			add_filter( "tribe_rest_{$type}_data", array( $this, 'protect_event_rest_data' ), 100, 2 );
		}

		foreach ( array( 'event', 'place', 'person' ) as $type ) {
			add_filter( "tribe_json_ld_{$type}_object", array( $this, 'protect_event_structured_data' ), 100, 3 );
		}

		add_filter( 'tribe_events_views_v2_should_cache_html', array( $this, 'protect_calendar_cache' ), 100 );
		add_filter( 'tribe_events_views_v2_cache_html_key', array( $this, 'rename_calendar_cache' ), 100 );
		add_action( 'tribe_events_ical_before', array( $this, 'protect_calendar_export' ) );
		add_filter( 'tec_views_v2_single_event_gcal_link_parameters', array( $this, 'protect_google_calendar_link' ), 100, 2 );
		add_filter( 'tec_events_ical_outlook_include_event_description', array( $this, 'protect_outlook_calendar_link' ), 100 );
		add_filter( 'tec_events_virtual_export_should_show', array( $this, 'protect_virtual_event_link' ), 100, 2 );
		add_filter( 'tribe_events_virtual_show_virtual_content', array( $this, 'protect_virtual_event_link' ), 100, 2 );
		add_filter( 'tec_events_virtual_show_virtual_content', array( $this, 'protect_virtual_event_link' ), 100, 2 );

		// Protect content in WPGraphQL.
		add_filter( 'graphql_return_field_from_model', array( $this, 'protect_graphql_field' ), 100, 4 );
		add_filter( 'graphql_resolve_field', array( $this, 'protect_graphql_product_meta' ), 100, 7 );
		add_filter( 'graphql_data_is_private', array( $this, 'protect_graphql_comment' ), 100, 3 );
		add_filter( 'wpgraphql_content_blocks_resolver_content', array( $this, 'protect_graphql_blocks' ), 100, 2 );

		// Page / post / widget access control
		add_action( 'template_redirect', array( $this, 'template_redirect' ), 15 );
		add_filter( 'widget_display_callback', array( $this, 'hide_restricted_widgets' ), 10, 3 );

		// Site lockout
		add_action( 'template_redirect', array( $this, 'maybe_do_lockout' ), 13 );

		// Tags as body classes.
		add_filter( 'body_class', array( $this, 'body_class' ) );

		// Return after login

		if ( wpf_get_option( 'return_after_login' ) ) {

			$priority = wpf_get_option( 'return_after_login_priority', 10 );
			add_action( 'wp_login', array( $this, 'return_after_login' ), absint( $priority ) );
			add_filter( 'login_redirect', array( $this, 'login_redirect' ), 10, 3 );
			add_action( 'wpf_started_auto_login', array( $this, 'return_after_login' ) );

		}

		// Check to see if a page is protected but no redirect is specified, and there's no content area
		add_filter( 'the_content', array( $this, 'test_the_content' ) );
		add_action( 'wp_footer', array( $this, 'maybe_doing_it_wrong' ) );
	}


	/**
	 * Keeps WP Fusion's post settings out of the Custom Fields box and XML-RPC, where anyone who
	 * can edit a post could set them without the checks in our own forms.
	 *
	 * @since 3.48.4
	 *
	 * @param string[] $caps    The capabilities the user needs.
	 * @param string   $cap     The capability being checked.
	 * @param int      $user_id The user ID.
	 * @param array    $args    The post ID and meta key.
	 * @return string[] The capabilities the user needs.
	 */
	public function protect_settings_meta( $caps, $cap, $user_id, $args ) {

		// Matches wpf-settings, wpf_settings_event, wpf_ticket_settings and so on, and wpf-séttings, which
		// is the same key to the database. Meta that is registered with its own rules is left alone.
		if ( in_array( $cap, array( 'add_post_meta', 'edit_post_meta', 'delete_post_meta' ), true ) && ! empty( $args[1] )
			&& preg_match( '/^wpf[-_](.*settings|woo_addons)/i', remove_accents( $args[1] ) )
			&& ! has_filter( "auth_post_meta_{$args[1]}" )
			&& ! has_filter( "auth_post_meta_{$args[1]}_for_" . get_post_type( $args[0] ) ) ) {
			$caps[] = 'manage_options';
		}

		return $caps;
	}

	/**
	 * Gets the post access settings.
	 *
	 * @since 3.37.26
	 *
	 * @param int    $post_id     The post ID.
	 * @param string $object_type What the ID belongs to, see user_can_access().
	 * @return array The access settings.
	 */
	public function get_post_access_meta( $post_id, $object_type = 'post' ) {

		if ( 'post' !== $object_type ) {
			return wp_parse_args( apply_filters( "wpf_{$object_type}_access_meta", array(), $post_id ), WPF_Admin_Interfaces::$meta_box_defaults );
		}

		$settings = wp_parse_args( get_post_meta( $post_id, 'wpf-settings', true ), WPF_Admin_Interfaces::$meta_box_defaults );
		$settings = apply_filters( 'wpf_post_access_meta', $settings, $post_id ); // also see WPF_Access_Control::check_post_type().

		// Parse args again in case the filter messed them up.
		return wp_parse_args( $settings, WPF_Admin_Interfaces::$meta_box_defaults );
	}


	/**
	 * Gets the taxonomy rules.
	 *
	 * Since 3.38.22, taxonomy rules are set to autoload. That means if they
	 * aren't in the object cache, there aren't any taxonomy rules configured,
	 * and we can avoid a database hit.
	 *
	 * @since  3.38.22
	 * @since  3.38.25 Added filter on the return value.
	 *
	 * @return array The taxonomy rules.
	 */
	public function get_taxonomy_rules() {

		if ( false === $this->taxonomy_rules ) {

			$rules = (array) get_option( 'wpf_taxonomy_rules', array() );

			foreach ( $rules as $i => $rule ) {

				if ( empty( array_filter( $rule ) ) ) {
					unset( $rules[ $i ] );
				}
			}

			$this->taxonomy_rules = apply_filters( 'wpf_taxonomy_rules', $rules );

		}

		return $this->taxonomy_rules;
	}

	/**
	 * Checks if a user can access a given post.
	 *
	 * Things that aren't posts, like BuddyPress groups, have IDs that can be the
	 * same as the ID of an unrelated post. With their own object type they only
	 * get the rules from the wpf_{$object_type}_access_meta filter.
	 *
	 * @since  1.0.0
	 * @since  3.48.4 Added the $object_type parameter.
	 *
	 * @param  int       $post_id     The post ID.
	 * @param  int|false $user_id     The user identifier, or false for current user.
	 * @param  string    $object_type What the ID belongs to, if it's not a post.
	 * @return bool      Whether or not a user can access the content.
	 */
	public function user_can_access( $post_id, $user_id = false, $object_type = 'post' ) {

		if ( empty( $post_id ) ) {
			return true;
		}

		// If admins are excluded from restrictions.
		if ( wpf_admin_override() && ! $user_id ) {
			return true;
		}

		if ( ! $user_id ) {
			$user_id = wpf_get_current_user_id();
		}

		$is_post = 'post' === $object_type;

		// Allow inheriting protections from another post.

		if ( $is_post ) {
			$post_id = apply_filters( 'wpf_user_can_access_post_id', $post_id );
		}

		// Use the cache if we're checking for the current user.

		if ( $is_post && wpf_get_current_user_id() === $user_id ) {

			if ( isset( $this->can_access_posts[ $post_id ] ) ) {
				return $this->can_access_posts[ $post_id ];
			}
		}

		$can_access = true;

		if ( $is_post && ! $this->user_can_access_term( $post_id, $user_id ) ) {

			// See if taxonomy restrictions are in effect.
			$can_access = false;

		} elseif ( $is_post && ! $this->user_can_access_post_type( get_post_type( $post_id ), $user_id ) ) {

			// See if post type restrictions are in effect.
			$can_access = false;

		}

		if ( true === $can_access ) {

			// If we passed for the post type and terms, we can check the setting on the individual post.

			$settings = $this->get_post_access_meta( $post_id, $object_type );

			if ( empty( array_filter( $settings ) ) ) {

				// If no settings are set.
				$can_access = true;

			} if ( ! empty( $user_id ) && wpf_has_tag( $settings['allow_tags_not'], $user_id ) ) {

				// If user is logged in and a Not tag is specified.
				$can_access = false;

			} elseif ( empty( $settings['lock_content'] ) ) {

				// If content isn't locked.
				$can_access = true;

			} elseif ( ! wpf_is_user_logged_in() && empty( $user_id ) ) {

				// If not logged in.
				$can_access = false;

			} elseif ( empty( $settings['allow_tags'] ) && empty( $settings['allow_tags_all'] ) ) {

				// If no tags specified for restriction, but user is logged in, allow access.
				$can_access = true;

			} elseif ( empty( wpf_get_tags( $user_id ) ) ) {

				// If user has no tags.
				$can_access = false;

			} elseif ( ! empty( $settings['allow_tags_all'] ) && count( array_intersect( $settings['allow_tags_all'], wpf_get_tags( $user_id ) ) ) !== count( $settings['allow_tags_all'] ) ) {

				// If Required Tags (all) are specified and the user doesn't have all of them.
				$can_access = false;

			} elseif ( ! empty( $settings['allow_tags'] ) && ! wpf_has_tag( $settings['allow_tags'], $user_id ) ) {

				// If user has at least one of the required tags.
				$can_access = false;

			}

			// Possibly refresh the tags, but only once per page load.

			if ( false === $can_access && $user_id && doing_action( 'template_redirect' ) && ! empty( $settings['check_tags'] ) && ! $this->refreshed_tags ) {

				wpf_get_tags( $user_id, true );
				$this->refreshed_tags = true;

				$can_access = $this->user_can_access( $post_id, $user_id, $object_type );

			}
		}

		/**
		 * Determine whether a user can access a post.
		 *
		 * @since 1.0.0
		 * @since 3.48.4 Added the $object_type parameter.
		 *
		 * @link  https://wpfusion.com/documentation/filters/wpf_user_can_access/
		 *
		 * @param bool   $can_access  Whether or not the user can access the post.
		 * @param int    $user_id     The user ID.
		 * @param int    $post_id     The post ID.
		 * @param string $object_type What the ID belongs to, "post" or for example "bp_group".
		 */

		$can_access = apply_filters( 'wpf_user_can_access', $can_access, $user_id, $post_id, $object_type );

		// Cache the result for cases where we need to check the same post ID in
		// a single page load, this will save a few database hits.

		if ( $is_post ) {
			$this->cache_can_access( $can_access, $user_id, $post_id );
		}

		return $can_access;
	}

	/**
	 * Checks if a user can access a given archive
	 *
	 * @access public
	 * @return bool Whether or not a user can access specified content.
	 */
	public function user_can_access_archive( $term_id, $user_id = false ) {

		if ( $term_id == null ) {
			return false;
		}

		$taxonomy_rules = $this->get_taxonomy_rules();

		if ( ! isset( $taxonomy_rules[ $term_id ] ) ) {
			return true;
		}

		$archive_restrictions = $taxonomy_rules[ $term_id ];

		// If content isn't locked
		if ( empty( $archive_restrictions ) || empty( $archive_restrictions['lock_content'] ) ) {
			return true;
		}

		if ( empty( $user_id ) ) {
			$user_id = wpf_get_current_user_id();
		}

		// If not logged in
		if ( ! wpf_is_user_logged_in() && empty( $user_id ) ) {
			return apply_filters( 'wpf_user_can_access_archive', false, $user_id, $term_id );
		}

		// If no tags specified for restriction, but user is logged in, allow access
		if ( empty( $archive_restrictions['allow_tags'] ) ) {
			return apply_filters( 'wpf_user_can_access_archive', true, $user_id, $term_id );
		}

		// If admins are excluded from restrictions
		if ( wpf_admin_override() ) {
			return true;
		}

		$user_tags = wpf_get_tags( $user_id );

		// If user has no valid tags
		if ( empty( $user_tags ) ) {
			return apply_filters( 'wpf_user_can_access_archive', false, $user_id, $term_id );
		}

		// Check if user has required tags for archive
		$result = array_intersect( (array) $archive_restrictions['allow_tags'], $user_tags );

		if ( ! empty( $result ) ) {
			$can_access = true;
		} else {
			$can_access = false;
		}

		// If no tags matched
		return apply_filters( 'wpf_user_can_access_archive', $can_access, $user_id, $term_id );
	}

	/**
	 * Checks if a user can access a given post based on restrictions configured
	 * for the taxonomy terms.
	 *
	 * @since  3.0.3
	 *
	 * @param  int  $post_id The post ID.
	 * @param  bool $user_id The user ID.
	 * @return bool Whether or not a user can access specified content.
	 */
	public function user_can_access_term( $post_id, $user_id = false ) {

		$restricted_terms = $this->get_restricted_terms( $user_id );

		if ( empty( $restricted_terms ) ) {
			return true;
		}

		// Now we've determined which terms the user can't access. Let's see if
		// this post has any of those terms. This is better for performance than
		// getting all the terms on the post first and checking them for
		// permissions.

		global $wpdb;

		// See if the post has the term.

		$in_str = implode( ',', array_map( 'absint', $restricted_terms ) );

		$result = $wpdb->get_var(
			$wpdb->prepare(
				"
				SELECT COUNT(*) FROM
				$wpdb->term_relationships
				WHERE object_id = %s
				AND term_taxonomy_id IN ($in_str)
				",
				$post_id
			)
		);

		// NB: this has to be $in_str and not %s because $wpdb->prepare will
		// place single quotes around %s and this breaks the query.

		if ( ! empty( $result ) ) {

			$can_access = false;

		} else {

			$can_access = true;

		}

		return apply_filters( 'wpf_user_can_access_term', $can_access, $user_id, $post_id );
	}

	/**
	 * Checks if a user can access a given post type based on the post type rules
	 *
	 * @access public
	 * @return bool Whether or not a user can access specified content.
	 */
	public function user_can_access_post_type( $post_type, $user_id = false ) {

		if ( false == $user_id ) {
			$user_id = wpf_get_current_user_id();
		}

		$settings = wpf_get_option( 'post_type_rules', array() );
		$settings = apply_filters( 'wpf_post_type_rules', $settings );

		$can_access = true;

		if ( ! empty( $settings[ $post_type ] ) && ! empty( $settings[ $post_type ]['allow_tags'] ) ) {

			if ( ! wpf_is_user_logged_in() && empty( $user_id ) ) {

				$can_access = false;

			} else {

				$user_tags = wpf_get_tags( $user_id );

				$result = array_intersect( $settings[ $post_type ]['allow_tags'], $user_tags );

				if ( empty( $result ) ) {
					$can_access = false;
				}
			}
		}

		return apply_filters( 'wpf_user_can_access_post_type', $can_access, $user_id, $post_type );
	}

	/**
	 * Finds redirect for a given post
	 *
	 * @access public
	 * @return mixed
	 */
	public function get_redirect( $post_id ) {

		// Get settings.
		$post_restrictions = $this->get_post_access_meta( $post_id );

		// If term restrictions are in place, they override the post restrictions.
		$term_restrictions = $this->get_redirect_term( $post_id );

		// The term redirect only applies if no post redirect is set.
		if ( ! empty( $term_restrictions ) && empty( $post_restrictions['redirect'] ) ) {
			$post_restrictions = array_merge( $post_restrictions, $term_restrictions );
		}

		// Not logged in redirect.

		$redirect = wpf_get_option( 'default_not_logged_in_redirect' );

		if ( ! wpf_is_user_logged_in() && ! empty( $redirect ) && ! doing_action( 'wp_login' ) ) {
			return $redirect;
		}

		$default_redirect = $this->get_default_redirect();

		// Get redirect URL if one is set. (old data storage, pre 3.41.0)
		if ( ! empty( $post_restrictions['redirect_url'] ) ) {

			$redirect = $post_restrictions['redirect_url'];

		} elseif ( ! empty( $post_restrictions['redirect'] ) ) {

			// Don't allow infinite redirect.
			if ( absint( $post_restrictions['redirect'] ) === absint( $post_id ) ) {
				return false;
			}

			if ( self::is_404_redirect( $post_restrictions['redirect'] ) ) {
				$redirect = self::REDIRECT_404;
			} elseif ( 'home' === $post_restrictions['redirect'] ) {
				$redirect = home_url();
			} elseif ( 'login' === $post_restrictions['redirect'] ) {
				$redirect = wp_login_url();
			} elseif ( is_numeric( $post_restrictions['redirect'] ) ) {
				$redirect = get_permalink( $post_restrictions['redirect'] );
			} else {
				$redirect = $post_restrictions['redirect'];
			}
		} elseif ( ! empty( $default_redirect ) ) {

			$redirect = $default_redirect;

		} else {

			$redirect = false;

		}

		return apply_filters( 'wpf_redirect_url', $redirect, $post_id );
	}

	/**
	 * Whether a redirect setting means "return a 404 Not Found".
	 *
	 * @since 3.48.2
	 *
	 * @param mixed $redirect The redirect setting or URL.
	 * @return bool Whether the redirect is the 404 option.
	 */
	public static function is_404_redirect( $redirect ) {
		return self::REDIRECT_404 === $redirect;
	}

	/**
	 * Gets the default redirect for when access is denied.
	 *
	 * @since 3.48.2
	 *
	 * @return string|false The 404 sentinel, the Default Generic Redirect URL, or false.
	 */
	public function get_default_redirect() {

		if ( wpf_get_option( 'default_redirect_404' ) ) {
			return self::REDIRECT_404;
		}

		return wpf_get_option( 'default_redirect' );
	}

	/**
	 * Turns the current front-end request into a 404 Not Found.
	 *
	 * Empties the main query so nothing about the protected content is
	 * rendered, and leaves template loading to WordPress so the theme's 404
	 * template (or a page builder's 404 location) is used.
	 *
	 * @since 3.48.2
	 *
	 * @param int|false $post_id The protected post ID, if there is one.
	 */
	public function set_404( $post_id = false ) {

		global $wp_query;

		if ( $wp_query instanceof WP_Query ) {
			$wp_query->set_404();

			$wp_query->posts             = array();
			$wp_query->post              = null;
			$wp_query->post_count        = 0;
			$wp_query->found_posts       = 0;
			$wp_query->max_num_pages     = 0;
			$wp_query->queried_object    = null;
			$wp_query->queried_object_id = 0;
		}

		// wp_reset_postdata() would put the protected post back, so clear the global too.
		$GLOBALS['post'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		if ( ! headers_sent() ) {
			status_header( 404 );
			nocache_headers();

			// Core's REST and shortlink Link headers name the post ID.
			header_remove( 'Link' );
		}

		/**
		 * Fires when access is denied with a 404 Not Found response.
		 *
		 * @since 3.48.2
		 *
		 * @param int|false $post_id The protected post ID, or false for archives.
		 */
		do_action( 'wpf_access_denied_404', $post_id );
	}

	/**
	 * Sends a 404 Not Found page and ends the request.
	 *
	 * For requests that don't reach the template loader, such as file downloads.
	 *
	 * @since 3.48.2
	 *
	 * @param int|false $post_id The protected post ID, if there is one.
	 */
	public function render_404( $post_id = false ) {

		$this->set_404( $post_id );

		$template = get_404_template();

		if ( empty( $template ) ) {
			$template = get_index_template();
		}

		/** This filter is documented in wp-includes/template-loader.php */
		$template = apply_filters( 'template_include', $template ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

		if ( $template ) {
			include $template;
		}

		exit();
	}

	/**
	 * Finds redirect for a given term
	 *
	 * @access public
	 * @return mixed
	 */
	public function get_redirect_term( $post_id ) {

		$taxonomy_rules = $this->get_taxonomy_rules();

		// Skip early if no taxonomy rules supplied
		if ( empty( $taxonomy_rules ) ) {
			return false;
		}

		$taxonomies = get_object_taxonomies( get_post_type( $post_id ) );

		$terms = wp_get_post_terms( $post_id, $taxonomies, array( 'fields' => 'ids' ) );

		$user_tags = wpf_get_tags();

		foreach ( $terms as $term_id ) {

			if ( ! isset( $taxonomy_rules[ $term_id ] ) || ! isset( $taxonomy_rules[ $term_id ]['lock_content'] ) || ! isset( $taxonomy_rules[ $term_id ]['lock_posts'] ) ) {
				continue;
			}

			if ( ! wpf_is_user_logged_in() && empty( $taxonomy_rules[ $term_id ]['allow_tags'] ) ) {

				return $taxonomy_rules[ $term_id ];

			} elseif ( ! empty( $taxonomy_rules[ $term_id ]['allow_tags'] ) ) {

				// If user doesn't have the tags to access that term, return the redirect for that term
				$result = array_intersect( $taxonomy_rules[ $term_id ]['allow_tags'], $user_tags );

				if ( empty( $result ) ) {
					return $taxonomy_rules[ $term_id ];
				}
			}
		}

		return false;
	}


	/**
	 * Handles redirects for locked content.
	 *
	 * @since 1.0.0
	 *
	 * @param int|false $post_id The post ID to check. If false, the current post will be used.
	 *
	 * @return bool
	 */
	public function template_redirect( $post_id = false ) {

		// Allow bypassing redirect.

		if ( apply_filters( 'wpf_begin_redirect', false, wpf_get_current_user_id() ) ) {
			return true;
		}

		if ( is_admin() || is_search() || ( is_front_page() && is_home() ) ) { // Don't run if the front page is the blog index page
			return true;

		} elseif ( is_post_type_archive() ) {

			// Check the post type rules
			$queried_object = get_queried_object();

			if ( true == $this->user_can_access_post_type( $queried_object->name ) ) {
				return true;
			}

			$settings = wpf_get_option( 'post_type_rules', array() );
			$settings = apply_filters( 'wpf_post_type_rules', $settings );

			$redirect = false;

			if ( ! empty( $settings[ $queried_object->name ] ) && ! empty( $settings[ $queried_object->name ]['redirect'] ) ) {

				$redirect = $settings[ $queried_object->name ]['redirect'];

				if ( ! self::is_404_redirect( $redirect ) ) {
					$redirect = get_permalink( $redirect );
				}
			} elseif ( ! empty( $this->get_default_redirect() ) ) {

				$redirect = $this->get_default_redirect();

			}

			$redirect = apply_filters( 'wpf_redirect_url', $redirect, false );

			if ( self::is_404_redirect( $redirect ) ) {

				$this->set_404();
				return true;

			} elseif ( ! empty( $redirect ) ) {

				wp_redirect( $redirect, 302, 'WP Fusion; Post Type ' . $queried_object->name );
				exit();

			}

			// Don't do anything for post type archives if no redirect specified
			return true;

		} elseif ( is_archive() ) {

			// Archive / taxonomy redirects
			$queried_object = get_queried_object();

			if ( ! isset( $queried_object->term_id ) ) {
				return true;
			}

			if ( $this->user_can_access_archive( $queried_object->term_id ) == true ) {
				return true;
			}

			$taxonomy_rules       = $this->get_taxonomy_rules();
			$archive_restrictions = $taxonomy_rules[ $queried_object->term_id ];

			$redirect         = false;
			$default_redirect = $this->get_default_redirect();

			// Get redirect URL if one is set
			if ( ! empty( $archive_restrictions['redirect_url'] ) ) {

				$redirect = $archive_restrictions['redirect_url'];

			} elseif ( self::is_404_redirect( $archive_restrictions['redirect'] ?? false ) ) {

				$redirect = self::REDIRECT_404;

			} elseif ( ! empty( $archive_restrictions['redirect'] ) ) {

				$redirect = get_permalink( $archive_restrictions['redirect'] );

			} elseif ( ! empty( $default_redirect ) ) {

				$redirect = $default_redirect;

			}

			$redirect = apply_filters( 'wpf_redirect_url', $redirect, false );

			if ( self::is_404_redirect( $redirect ) ) {

				$this->set_404();
				return true;

			} elseif ( ! empty( $redirect ) ) {

				wp_redirect( $redirect, 302, 'WP Fusion; Term ID ' . $queried_object->term_id );
				exit();

			}

			// Don't do anything for archives if no redirect specified.
			return true;

		} elseif ( is_feed() ) {

			return true; // Each post is checked in restrict_rss_feed_content().

		} else {

			// Single post redirects.

			if ( ! empty( $post_id ) ) {
				$post = get_post( $post_id );
			} else {
				global $post;
			}

			if ( empty( $post ) || ! is_a( $post, 'WP_Post' ) ) {
				return true;
			}

			// For inheriting restrictions from another post.
			$post_id = apply_filters( 'wpf_redirect_post_id', $post->ID );

			if ( empty( $post_id ) ) {
				return true;
			}

			// If user can access, return without doing anything.
			if ( $this->user_can_access( $post_id ) ) {
				return true;
			}

			// Allow search engines to see excerpts.
			if ( wpf_get_option( 'seo_enabled' ) && $this->verify_bot() ) {

				add_filter( 'the_content', array( $this, 'seo_content_filter' ) );
				return true;

			}

			// Return after login.
			$this->set_return_after_login( $post_id );

			// Get redirect URL for the post.
			$redirect = $this->get_redirect( $post_id );

			if ( self::is_404_redirect( $redirect ) ) {

				$this->set_404( $post_id );
				return true;

			} elseif ( ! empty( $redirect ) ) {

				wp_redirect( $redirect, 302, 'WP Fusion; Post ID ' . $post_id );
				exit();

			} else {

				add_filter( 'the_content', array( $this, 'restricted_content_filter' ) );

				// Hide comments on restricted posts.
				add_filter( 'comments_open', '__return_false' );
				add_filter( 'comments_array', '__return_empty_array' );

				do_action( 'wpf_filtering_page_content', $post_id );

				return true;

			}
		}
	}

	/**
	 * Sets the cookie to redirect a user after login
	 *
	 * @access public
	 * @return void
	 */
	public function set_return_after_login( $post_id ) {

		if ( wpf_is_user_logged_in() || ! wpf_get_option( 'return_after_login' ) || empty( $post_id ) ) {
			return;
		}

		$post_id = apply_filters( 'wpf_return_after_login_post_id', $post_id );

		setcookie( 'wpf_return_to', absint( $post_id ), time() + 5 * MINUTE_IN_SECONDS, COOKIEPATH, COOKIE_DOMAIN );
	}

	/**
	 * Restricts feed content based on access control.
	 *
	 * @since 3,44,17
	 *
	 * @param string $content The content to filter.
	 * @return string The filtered content.
	 */
	public function restrict_rss_feed_content( $content ) {

		global $post;

		if ( is_a( $post, 'WP_Post' ) && ! $this->user_can_access( $post->ID ) ) {
			return $this->get_restricted_content_message( $post->ID );
		}

		return $content;
	}

	/**
	 * Hides generated excerpts of restricted posts in feeds.
	 *
	 * @since 3.48.4
	 *
	 * @param string $excerpt The excerpt.
	 * @return string The excerpt.
	 */
	public function restrict_rss_feed_excerpt( $excerpt ) {

		global $post;

		if ( is_a( $post, 'WP_Post' ) && ! $this->user_can_access( $post->ID ) ) {
			return $this->get_restricted_excerpt( $excerpt, $post, 'feed' );
		}

		return $excerpt;
	}

	/**
	 * Hides the media files of restricted posts in feeds.
	 *
	 * @since 3.48.4
	 *
	 * @param string $enclosure The enclosure tag.
	 * @return string The enclosure tag, or an empty string.
	 */
	public function restrict_rss_feed_enclosure( $enclosure ) {

		global $post;

		if ( is_a( $post, 'WP_Post' ) && ! $this->user_can_access( $post->ID ) ) {
			return '';
		}

		return $enclosure;
	}

	/**
	 * Removes comments on restricted posts from comment feeds.
	 *
	 * WordPress loads these without a comment query, so the_comments doesn't run.
	 *
	 * @since 3.48.4
	 */
	public function restrict_comment_feed() {

		global $wp_query;

		if ( is_comment_feed() && ! empty( $wp_query->comments ) ) {
			$wp_query->comments      = $this->hide_restricted_comments( $wp_query->comments );
			$wp_query->comment_count = count( $wp_query->comments );
		}
	}

	/**
	 * Removes comments on restricted posts from comment lists.
	 *
	 * @since 3.48.4
	 *
	 * @param array $comments The comments.
	 * @return array The comments.
	 */
	public function hide_restricted_comments( $comments ) {

		if ( ( is_admin() && ! wp_doing_ajax() ) || defined( 'DOING_CRON' ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return $comments;
		}

		if ( doing_filter( 'wpf_user_can_access' ) ) {
			return $comments; // Something needs the comments to check the access.
		}

		return array_values( array_filter( $comments, array( $this, 'is_comment_visible' ) ) );
	}

	/**
	 * Keeps the product and review widgets that a member sees out of the saved copy for visitors.
	 *
	 * WooCommerce saves one copy of these for everyone, so visitors would get a member's reviews of
	 * restricted products. What a member can see depends on too much to save it, so their copy is
	 * deleted before every use.
	 *
	 * @since 3.48.4
	 *
	 * @param string $widget_id The cache key of the widget.
	 * @return string The cache key.
	 */
	public function separate_widget_cache( $widget_id ) {

		// WooCommerce clears the visitors' copy during these actions.
		if ( ! wpf_is_user_logged_in() || doing_action( 'save_post' ) || doing_action( 'deleted_post' ) || doing_action( 'switch_theme' ) ) {
			return $widget_id;
		}

		$widget_id .= '-wpf-' . wpf_get_current_user_id();

		wp_cache_delete( $widget_id, 'widget' );

		return $widget_id;
	}

	/**
	 * Clears the visitors' copy of a WooCommerce widget when its settings are saved.
	 *
	 * @since 3.48.4
	 *
	 * @param array     $instance     The new settings.
	 * @param array     $new_instance The submitted settings.
	 * @param array     $old_instance The old settings.
	 * @param WP_Widget $widget       The widget.
	 * @return array The new settings.
	 */
	public function clear_widget_cache( $instance, $new_instance, $old_instance, $widget ) {

		if ( is_callable( array( $widget, 'flush_widget_cache' ) ) ) {
			remove_filter( 'woocommerce_cached_widget_id', array( $this, 'separate_widget_cache' ) );
			$widget->flush_widget_cache();
			add_filter( 'woocommerce_cached_widget_id', array( $this, 'separate_widget_cache' ) );
		}

		return $instance;
	}

	/**
	 * Closes restricted posts for new comments.
	 *
	 * Only when a comment is submitted, so the status that themes show in lists of posts doesn't change.
	 *
	 * @since 3.48.4
	 *
	 * @param bool $open    Whether comments are open.
	 * @param int  $post_id The post ID.
	 * @return bool Whether comments are open.
	 */
	public function restrict_comment_submission( $open, $post_id ) {

		global $pagenow;

		$is_submission = in_array( $pagenow, array( 'wp-comments-post.php', 'xmlrpc.php' ), true )
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( function_exists( 'is_graphql_request' ) && is_graphql_request() );

		if ( $is_submission ) {
			return $open && $this->can_read_content( $post_id );
		}

		return $open;
	}

	/**
	 * Whether the current user can read a post, because they have access or because they can edit it.
	 *
	 * An editor without access has to get the content in the block editor, or saving would erase it.
	 *
	 * @since 3.48.4
	 *
	 * @param int $post_id The post ID.
	 * @return bool Whether the user can read the content.
	 */
	private function can_read_content( $post_id ) {
		return $this->user_can_access( $post_id ) || current_user_can( 'edit_post', $post_id );
	}

	/**
	 * Whether the current user can read a comment.
	 *
	 * @since 3.48.4
	 *
	 * @param WP_Comment $comment The comment.
	 * @return bool Whether the comment can be shown.
	 */
	private function is_comment_visible( $comment ) {

		// Other types are left alone. Some plugins store data as comments, for example the course progress in Sensei.
		$hide = in_array( $comment->comment_type, array( '', 'comment', 'review', 'pingback', 'trackback' ), true )
			&& ! $this->can_read_content( (int) $comment->comment_post_ID )
			&& ! current_user_can( 'moderate_comments' );

		/**
		 * Filters whether a comment is hidden because the user can't access its post.
		 *
		 * @since 3.48.4
		 *
		 * @param bool       $hide    Whether to hide the comment.
		 * @param WP_Comment $comment The comment.
		 */
		return ! apply_filters( 'wpf_hide_restricted_comment', $hide, $comment );
	}

	/**
	 * Gets the excerpt to show for a restricted post.
	 *
	 * @since 3.48.4
	 *
	 * @param string  $excerpt The excerpt from WordPress.
	 * @param WP_Post $post    The post.
	 * @param string  $context Where it's shown: "rest", "feed", "embed", "structured_data" or "graphql".
	 * @return string The excerpt.
	 */
	private function get_restricted_excerpt( $excerpt, $post, $context ) {

		// Without a typed excerpt (or with only spaces) WordPress makes one from the content, at any length in the REST API.
		if ( empty( trim( $post->post_excerpt ) ) ) {
			$excerpt = '';
		}

		/**
		 * Filters the excerpt of a restricted post outside of its own page, for example in feeds and API responses.
		 *
		 * Return an empty string to hide typed excerpts, or a teaser of your own for posts without one.
		 *
		 * @since 3.48.4
		 *
		 * @param string  $excerpt The excerpt the author typed, or an empty string if there isn't one.
		 * @param WP_Post $post    The post.
		 * @param string  $context Where it's shown: "rest", "feed", "embed", "structured_data" or "graphql".
		 */
		return apply_filters( 'wpf_restricted_excerpt', $excerpt, $post, $context );
	}

	/**
	 * Outputs "restricted" message on restricted content
	 *
	 * @access public
	 * @return mixed
	 */
	public function restricted_content_filter( $content ) {

		// Remove the filter so the call to do_shortcode() doesn't run another content filter (Reusable Blocks for Gutenberg).

		remove_filter( 'the_content', array( $this, 'restricted_content_filter' ) );

		$content = $this->get_restricted_content_message();

		add_filter( 'the_content', array( $this, 'restricted_content_filter' ) );

		return $content;
	}

	/**
	 * Get restricted content message for a post
	 *
	 * @access public
	 * @return mixed
	 */
	public function get_restricted_content_message( $post_id = false ) {

		if ( empty( $post_id ) ) {
			$post_id = get_the_ID();
		}

		$message = false;

		if ( wpf_get_option( 'per_post_messages' ) ) {

			$settings = get_post_meta( $post_id, 'wpf-settings', true );

			if ( ! empty( $settings['message'] ) && is_string( $settings['message'] ) ) {

				// Decode legacy esc_textarea() storage, then strip disallowed HTML.
				$message = wp_specialchars_decode( $settings['message'], ENT_QUOTES );
				$message = wp_kses_post( $message );

			}
		}

		if ( false === $message ) {
			$message = wpf_get_option( 'restricted_message' );
		}

		$extended = get_extended( get_post_field( 'post_content', $post_id, 'display' ) );

		if ( ! empty( $extended['extended'] ) ) {
			$message = $extended['main'] . trim( preg_replace( '/\[the_excerpt .*\]/', '', $message ) ); // Remove any [the_excerpt] shortcodes.
		}

		$content = do_shortcode( stripslashes( $message ) );

		$content = apply_filters( 'wpf_restricted_content_message', $content, $post_id );

		return $content;
	}


	/**
	 * Handles site lockout functionality
	 *
	 * @access public
	 * @return void
	 */
	public function maybe_do_lockout() {

		// If the user is an admin and exclude admins is enabled, return.
		if ( wpf_admin_override() ) {
			return;
		}

		if ( ! wpf_is_user_logged_in() ) {
			return;
		}

		$lockout_tags = wpf_get_option( 'lockout_tags', array() );

		if ( empty( $lockout_tags ) ) {
			return;
		}

		$user_tags = wpf_get_tags();

		$result = array_intersect( $lockout_tags, $user_tags );

		if ( ! empty( $result ) ) {

			$lockout_url = trailingslashit( wpf_get_option( 'lockout_redirect' ) );

			if ( empty( $lockout_url ) || ! wp_http_validate_url( $lockout_url ) ) {
				$lockout_url = wp_login_url();
			}

			if ( $lockout_url === wp_login_url() && $GLOBALS['pagenow'] === 'wp-login.php' ) {
				return;
			}

			$lockout_urls = array( $lockout_url );

			$additional_urls = wpf_get_option( 'lockout_allowed_urls' );

			if ( ! empty( $additional_urls ) ) {

				$additional_urls = explode( PHP_EOL, $additional_urls );
				$additional_urls = array_map( 'trim', $additional_urls );
				$lockout_urls    = array_merge( $lockout_urls, $additional_urls );

			}

			// Get the requested URL

			$requested_url  = is_ssl() ? 'https://' : 'http://';
			$requested_url .= $_SERVER['HTTP_HOST'];
			$requested_url .= $_SERVER['REQUEST_URI'];

			// Check the current post to see if it's allowed

			foreach ( $lockout_urls as $url ) {

				if ( fnmatch( $url, $requested_url ) ) {
					return;
				}
			}

			wp_redirect( $lockout_url, 302, 'WP Fusion; Lockout' );
			exit();

		}
	}

	/**
	 * Applies the current user's tags as CSS classes to the <body> element.
	 *
	 * @since 3.42.1
	 *
	 * @param array $classes The CSS classes.
	 * @return array The CSS classes.
	 */
	public function body_class( $classes ) {

		if ( ! wpf_get_option( 'tags_as_classes' ) || ! wpf_is_user_logged_in() ) {
			return $classes;
		}

		foreach ( wpf_get_tags() as $tag_id ) {

			$tag_name  = sanitize_title( wpf_get_tag_label( $tag_id ) );
			$classes[] = 'tag-' . $tag_name;

		}

		return $classes;
	}

	/**
	 * Determines whether a search engine or bot is trying to crawl the page
	 *
	 * @access public
	 * @return bool
	 */
	public function verify_bot() {

		$agent = 'no-agent-found';

		if ( ! empty( $_SERVER['HTTP_USER_AGENT'] ) ) {
			$agent = strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) );
		}

		$known_engines = array( 'google', 'bing', 'msn', 'yahoo', 'ask', 'facebook' );

		foreach ( $known_engines as $engine ) {

			if ( strpos( $agent, $engine ) !== false && ! empty( $_SERVER['REMOTE_ADDR'] ) ) {

				$ip_to_check = $_SERVER['REMOTE_ADDR'];

				// Lookup the host by this IP address.
				$hostname = gethostbyaddr( $ip_to_check );

				if ( $engine === 'google' && ! preg_match( '#^.*\.googlebot\.com$#', $hostname ) ) {
					break;
				}

				if ( $engine === 'facebook' && ! preg_match( '#^.*\.fbsv\.net$#', $hostname ) ) {
					break;
				}

				if ( ( $engine === 'bing' || $engine === 'msn' ) && ! preg_match( '#^.*\.search\.msn\.com$#', $hostname ) ) {
					break;
				}

				if ( $engine === 'ask' && ! preg_match( '#^.*\.ask\.com$#', $hostname ) ) {
					break;
				}

				// Even though yahoo is contracted with bingbot, they do still send out slurp to update some entries etc
				if ( ( $engine === 'yahoo' || $engine === 'slurp' ) && ! preg_match( '#^.*\.crawl\.yahoo\.net$#', $hostname ) ) {
					break;
				}

				if ( $hostname !== false && $hostname !== $ip_to_check ) {

					// Do the reverse lookup.
					$ip_to_verify = gethostbyname( $hostname );

					if ( $ip_to_verify != $hostname && $ip_to_verify == $ip_to_check ) {
						return true;
					}
				}
			}
		}

		// Otherwise return false.
		return false;
	}

	/**
	 * Outputs excerpt for bots and search engines
	 *
	 * @access public
	 * @return mixed
	 */
	public function seo_content_filter( $content ) {

		$length = wpf_get_option( 'seo_excerpt_length', 55 );

		if ( ! empty( $length ) ) {

			return wp_trim_words( $content, $length );

		} else {

			return wp_trim_words( $content );

		}
	}


	/**
	 * Removes restricted pages from menu
	 *
	 * @access public
	 * @return array Menu items
	 */
	public function hide_menu_items( $items, $menu, $args ) {

		if ( is_admin() ) {
			return $items;
		}

		// General menu item hiding.

		if ( wpf_get_option( 'hide_restricted' ) ) {

			foreach ( $items as $key => $item ) {

				if ( $item->type == 'taxonomy' && $this->user_can_access_archive( $item->object_id ) === false ) {

					unset( $items[ $key ] );

				} elseif ( $item->type == 'post_type' && $this->user_can_access( $item->object_id ) === false ) {

					unset( $items[ $key ] );

				}
			}
		}

		// Specific item access rules.

		if ( wpf_get_option( 'enable_menu_items', true ) ) {

			foreach ( $items as $key => $item ) {

				$item_id = $item->ID;

				$settings = get_post_meta( $item->ID, 'wpf-settings', true );

				if ( empty( $settings ) ) {

					$item_id = $item->menu_item_parent;

					// Also hide if parent is hidden.
					$parent_settings = get_post_meta( $item_id, 'wpf-settings', true );

					if ( ! empty( $parent_settings ) ) {
						$settings = $parent_settings;
					}
				}

				// Skip for loggedout setting.
				if ( isset( $settings['loggedout'] ) && ! wpf_is_user_logged_in() ) {
					continue;
				}

				if ( isset( $settings['loggedout'] ) && wpf_is_user_logged_in() ) {

					unset( $items[ $key ] );

				} elseif ( ! $this->user_can_access( $item_id ) ) {

					unset( $items[ $key ] );

				}
			}
		}

		return $items;
	}


	/**
	 * Filters out restricted term items
	 *
	 * @access  public
	 * @return  array Args
	 */
	public function get_terms_args( $args, $taxonomies ) {

		if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
			return $args;
		}

		// Stop this from breaking things if it's called before pluggable.php is loaded.

		if ( ! function_exists( 'wp_get_current_user' ) ) {
			return $args;
		}

		if ( wpf_admin_override() ) { // if we're currently an admin and Exclude Admins is on.
			return $args;
		}

		$taxonomy_rules = $this->get_taxonomy_rules();

		if ( empty( $taxonomy_rules ) ) {
			return $args;
		}

		$user_tags = wpf_get_tags();

		foreach ( $taxonomy_rules as $term_id => $rule ) {

			if ( ! isset( $rule['lock_content'] ) || ! isset( $rule['hide_term'] ) || empty( $rule['allow_tags'] ) ) {
				continue;
			}

			if ( ! wpf_is_user_logged_in() ) {

				if ( ! is_array( $args['exclude'] ) ) {
					$args['exclude'] = array();
				}

				$args['exclude'][] = $term_id;

			} else {

				$result = array_intersect( $rule['allow_tags'], $user_tags );

				if ( empty( $result ) ) {

					if ( ! is_array( $args['exclude'] ) ) {
						$args['exclude'] = array();
					}

					$args['exclude'][] = $term_id;
				}
			}
		}

		return $args;
	}

	/**
	 * Is a post type eligible for query filtering?
	 *
	 * @since  3.37.6
	 *
	 * @param  array|string $post_types The post types to check.
	 * @return bool         Whether or not the post type is eligible.
	 */
	public function is_post_type_eligible_for_query_filtering( $post_types = array() ) {

		$is_eligible = true;

		// Some queries use multiple post types.

		if ( ! empty( $post_types ) && ! is_array( $post_types ) ) {
			$post_types = array( $post_types );
		} elseif ( empty( $post_types ) ) {
			$post_types = array();
		}

		// Don't run on non-public post types.

		$public_post_types = array_values( get_post_types( array( 'public' => true ) ) );

		// We'll also consider "any" to be a valid post type, during searches.

		$public_post_types[] = 'any';

		if ( ! empty( $post_types ) && empty( array_intersect( $post_types, $public_post_types ) ) ) {
			$is_eligible = false;
		}

		// See if the post type is enabled in the WPF settings.

		if ( $is_eligible ) {

			$allowed_post_types = wpf_get_option( 'query_filter_post_types', array() );

			if ( ! empty( $allowed_post_types ) ) {

				// We'll also consider "any" to be a valid post type, during searches.

				$allowed_post_types[] = 'any';

				if ( empty( array_intersect( $post_types, $allowed_post_types ) ) ) {
					$is_eligible = false;
				}
			}
		}

		/**
		 * Is post type eligible for query filtering?
		 *
		 * @since 3.37.6
		 *
		 * @param bool  $is_eligible Whether or not the post types are eligible.
		 * @param array $post_types  The post types.
		 */

		return apply_filters( 'is_post_type_eligible_for_query_filtering', $is_eligible, $post_types );
	}

	/**
	 * Is a query eligible for query filtering?
	 *
	 * @since 3.37.6
	 *
	 * @param WP_Query $query  The query.
	 * @return bool  To filter the query or not.
	 */
	public function should_filter_query( $query ) {

		if ( empty( $query ) || ! is_object( $query ) ) {
			return false;
		}

		if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
			return false;
		}

		if ( defined( 'DOING_CRON' ) ) {
			return false;
		}

		if ( doing_filter( 'wpf_user_can_access' ) ) {
			return false; // if we're already inside the access check filter, don't filter queries again.
		}

		if ( $query->is_main_query() && ! $query->is_archive() && ! $query->is_search() && ! $query->is_home() ) {
			return false;
		}

		if ( doing_wpf_webhook() ) {
			return false; // Don't want to hide any auto-enrollment content during a webhook.
		}

		// If the setting isn't enabled.
		if ( ! wpf_get_option( 'hide_archives' ) ) {
			return false;
		}

		// Don't bother doing anything if we're not restricting access to admins anyway.
		if ( wpf_admin_override() ) {
			return false;
		}

		// See if the post type is eligible.
		$post_type = $query->get( 'post_type', 'post' );

		if ( ! $this->is_post_type_eligible_for_query_filtering( $post_type ) ) {
			return false;
		}

		/**
		 * Should filter query?
		 *
		 * Sometimes query filtering just doesn't work. We can quit early if
		 * needed.
		 *
		 * @since 3.37.6
		 *
		 * @link  https://wpfusion.com/documentation/filters/wpf_should_filter_query/
		 *
		 * @param bool     $should_filter Whether or not to filter the query.
		 * @param WP_Query $query         The query.
		 */

		return apply_filters( 'wpf_should_filter_query', true, $query );
	}

	/**
	 * Gets the restricted posts for a post type.
	 *
	 * Used with Filter Queries - Advanced to pass an array of post IDs into
	 * post__not_in.
	 *
	 * This only gets posts that are restricted directly via their postmeta, not
	 * posts inheriting protetcions or posts protected by taxonomy terms.
	 *
	 * @since  3.37.6
	 * @since  3.40.28 Added second parameter $in.
	 *
	 * @param  array $post_types The post types.
	 * @param  array $in         Optionally limit it to specific posts.
	 * @return array The restricted post IDs.
	 */
	public function get_restricted_posts( $post_types, $in = array() ) {

		if ( ! is_array( $post_types ) ) {
			$post_types = array( $post_types );
		}

		// Save a query if the user is an admin and admins are excluded.

		if ( wpf_admin_override() ) {
			return array();
		}

		$post_types = array_values( $post_types );

		$user_id = wpf_get_current_user_id();
		$not_in  = wp_cache_get( "wpf_query_filter_{$user_id}_{$post_types[0]}" );

		if ( false === $not_in ) {

			$args = array(
				'post_type'      => $post_types,
				'posts_per_page' => 200, // 200 sounds like a safe place for performance?
				'fields'         => 'ids',
				'post__in'       => $in,
				'meta_query'     => array(
					array(
						'key'     => 'wpf-settings',
						'compare' => 'EXISTS',
					),
				),
			);

			/**
			 * Query get post args.
			 *
			 * In case you need to change a parameter with the pre-query to find
			 * the restricted posts.
			 *
			 * @since 3.37.6
			 *
			 * @param array $args   Array of WP_Query args.
			 */

			$args = apply_filters( 'wpf_query_filter_get_posts_args', $args );

			// Don't loop back on this or it will be bad.

			remove_action( 'pre_get_posts', array( $this, 'filter_queries' ), $this->filter_queries_priority );

			// Get the posts.

			$post_ids = get_posts( $args );

			add_action( 'pre_get_posts', array( $this, 'filter_queries' ), $this->filter_queries_priority );

			if ( count( $post_ids ) === $args['posts_per_page'] ) {
				wpf_log( 'notice', wpf_get_current_user_id(), 'Filter Queries is running on the <strong>' . implode( ', ', $post_types ) . '</strong> post type(s), but more than ' . $args['posts_per_page'] . ' posts were found with WP Fusion access rules. To protect the stability of your site, additional posts beyond the first ' . $args['posts_per_page'] . ' will not be filtered. This can be modified with the <a href="https://wpfusion.com/documentation/filters/wpf_query_filter_get_posts_args/" target="_blank"><code>wpf_query_filter_get_posts_args</code> filter</a>.' );
			}

			$not_in = array();

			foreach ( $post_ids as $post_id ) {

				if ( ! $this->user_can_access( $post_id, $user_id ) ) {

					$not_in[] = $post_id;

				}
			}

			// Cache it so we can use it later.

			$cache_time = apply_filters( 'wpf_query_filter_cache_time', MINUTE_IN_SECONDS, $user_id, $post_types );

			wp_cache_set( "wpf_query_filter_{$user_id}_{$post_types[0]}", $not_in, '', $cache_time );

		}

		return $not_in;
	}

	/**
	 * Extends the WHERE clause on queries filtered in Advanced mode to exclude
	 * post IDs the user can't access based on the taxonomy rules.
	 *
	 * @since  3.38.17
	 *
	 * @param  string   $where  The where clause.
	 * @param  WP_Query $query  The query.
	 * @return string   The where clause.
	 */
	public function posts_where_restricted_terms( $where, $query ) {

		if ( ! $query->get( 'wpf_filtering_query' ) ) {
			return $where; // only relevant when Filter Queries is running on the query.

		}

		$restricted_terms = $this->get_restricted_terms();

		if ( ! empty( $restricted_terms ) ) {

			global $wpdb;

			$not_in = implode( ',', array_map( 'absint', $restricted_terms ) );

			$where .= " AND ( {$wpdb->posts}.ID NOT IN ( SELECT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN ($not_in) ) )";

		}

		return $where;
	}

	/**
	 * Gets all of the terms that the current user does not have access to.
	 *
	 * @since  3.38.17
	 * @since  3.38.25 Added filter on the return value.
	 *
	 * @param  int $user_id The user ID to check.
	 * @return array  The restricted termm IDs.
	 */
	public function get_restricted_terms( $user_id = false ) {

		$taxonomy_rules = $this->get_taxonomy_rules();

		// Skip early if no taxonomy rules supplied.
		if ( empty( $taxonomy_rules ) ) {
			return array();
		}

		if ( empty( $user_id ) ) {
			$user_id = wpf_get_current_user_id();
		}

		$term_ids = array();

		foreach ( $taxonomy_rules as $term_id => $settings ) {

			if ( empty( $settings['lock_posts'] ) ) {
				continue;
			}

			if ( empty( $user_id ) ) {

				$term_ids[] = $term_id; // lock posts is checked and user isn't logged in.

			} elseif ( ! empty( $settings['allow_tags'] ) && ! wpf_has_tag( $settings['allow_tags'], $user_id ) ) {

				// User is logged in and doesn't have the required tags.
				$term_ids[] = $term_id;

			}
		}

		return apply_filters( 'wpf_restricted_terms_for_user', $term_ids, $user_id );
	}

	/**
	 * Handles Filter Queries.
	 *
	 * @access  public
	 * @return  void
	 */
	public function filter_queries( $query ) {

		if ( $this->should_filter_query( $query ) ) {

			$setting = wpf_get_option( 'hide_archives' );

			/**
			 * Query filtering mode.
			 *
			 * Lets you change the query filtering mode between standard /
			 * advanced / off depending on the query object. For example
			 * disabling query filtering on bbPress topics in favor of the
			 * parent forum.
			 *
			 * @since 3.37.0
			 *
			 * @param string   $setting The seting.
			 * @param WP_Query $query   The query.
			 */

			$setting = apply_filters( 'wpf_query_filtering_mode', $setting, $query );

			if ( 'standard' === $setting ) {

				$query->set( 'suppress_filters', false );

			} elseif ( 'advanced' === $setting ) {

				$post_types = $query->get( 'post_type', 'post' );

				if ( ! is_array( $post_types ) ) {
					$post_types = array( $post_types );
				}

				$allowed_post_types = wpf_get_option( 'query_filter_post_types', array() );

				if ( ! empty( $allowed_post_types ) ) {
					$post_types = array_intersect( $post_types, $allowed_post_types );
				}

				if ( empty( $post_types ) && $query->is_search() ) {

					if ( empty( $allowed_post_types ) ) {

						$post_types = 'any'; // This will be slower but allows filtering to work on search results.

					} else {
						$post_types = $allowed_post_types;
					}
				} elseif ( empty( $post_types ) ) {
					return;
				}

				$not_in = $this->get_restricted_posts( $post_types, $query->get( 'post__in' ) );

				if ( ! empty( $not_in ) ) {

					// Maybe merge existing.

					if ( ! empty( $query->get( 'post__not_in' ) ) ) {
						$not_in = array_merge( $query->get( 'post__not_in' ), $not_in );
					}

					$query->set( 'post__not_in', $not_in );

					$query->set( 'wpf_filtering_query', true );

					// If the query has a post__in, that will take priority, so we'll adjust for that here.

					if ( ! empty( $query->get( 'post__in' ) ) ) {
						$in = array_diff( $query->get( 'post__in' ), $not_in );
						$query->set( 'post__in', $in );
					}
				}
			}
		}
	}

	/**
	 * Removes restricted posts if Filter Queries is on (standard mode)
	 *
	 * @access  public
	 * @return  array Posts
	 */
	public function exclude_restricted_posts( $posts, $query ) {

		if ( ! is_array( $posts ) ) {
			return $posts;
		}

		if ( ! $this->should_filter_query( $query ) ) {
			return $posts;
		}

		// Woo variations bug fixed.
		if ( isset( $_REQUEST['action'] ) && 'woocommerce_load_variations' === $_REQUEST['action'] ) {
			return $posts;
		}

		// Sometimes we may want to change the mode depending on the post type (for example bbPress topics).

		$setting = wpf_get_option( 'hide_archives' );

		/**
		 * Query filtering mode.
		 *
		 * Lets you change the query filtering mode between standard /
		 * advanced / off depending on the query object. For example
		 * disabling query filtering on bbPress topics in favor of the
		 * parent forum.
		 *
		 * @since 3.37.0
		 *
		 * @param string   $setting The seting.
		 * @param WP_Query $query   The query.
		 */

		$setting = apply_filters( 'wpf_query_filtering_mode', $setting, $query );

		if ( 'standard' === $setting ) {

			foreach ( $posts as $index => $post ) {

				if ( ! $this->user_can_access( $post->ID ) ) {
					unset( $posts[ $index ] );
				}
			}

			$posts = array_values( $posts );

		}

		return $posts;
	}

	/**
	 * Protect blog index page
	 *
	 * @access  public
	 * @return  int Post ID
	 */
	public function protect_blog_index( $post_id ) {

		if ( is_home() && ! is_front_page() ) {
			return get_option( 'page_for_posts' );
		}

		return $post_id;
	}

	/**
	 * Check post type restrictions for post
	 *
	 * @access public
	 * @return array Access Meta
	 */
	public function check_post_type( $access_meta, $post_id ) {

		$settings = wpf_get_option( 'post_type_rules', array() );

		$settings = apply_filters( 'wpf_post_type_rules', $settings );

		if ( empty( $settings ) ) {
			return $access_meta;
		}

		$post_type = get_post_type( $post_id );

		if ( ! isset( $settings[ $post_type ] ) ) {
			return $access_meta;
		}

		// Let the post redirect override the global redirect if applicable.
		if ( ! empty( $access_meta['redirect'] ) ) {
			unset( $settings[ $post_type ]['redirect'] );
		}

		$access_meta = array_merge( $access_meta, array_filter( $settings[ $post_type ] ) );

		return $access_meta;
	}

	/**
	 * Protects the REST API responses of a post type.
	 *
	 * Plugins can also serve types that are not shown in REST, so this runs for all of them.
	 *
	 * @since 3.48.4
	 *
	 * @param string $post_type The post type.
	 */
	public function protect_post_type_in_rest( $post_type ) {
		add_filter( 'rest_prepare_' . $post_type, array( $this, 'protect_rest_content_response' ), 100, 2 );
	}

	/**
	 * Protects restricted post content when accessed over the REST API.
	 *
	 * @since 3.42.2
	 *
	 * @param WP_REST_Response|WP_Error $response The REST response object.
	 * @param WP_Post|object            $post     Post object, or for example a block template.
	 * @return WP_REST_Response|WP_Error The REST response object.
	 */
	public function protect_rest_content_response( $response, $post ) {

		if ( ! is_a( $response, 'WP_REST_Response' ) || ! is_a( $post, 'WP_Post' ) || $this->can_read_content( $post->ID ) ) {
			return $response;
		}

		$meta      = array( 'meta.footnotes', 'meta._et_pb_old_content', 'meta._elementor_data', 'meta._EventURL', 'meta._tribe_events_virtual_url' ); // The others are from Divi, Elementor and The Events Calendar.
		$seo       = array( 'yoast_head', 'yoast_head_json' ); // These can have a description made from the content.
		$learndash = array( 'materials', 'video_url', 'course_materials', 'lesson_materials', 'topic_materials', 'quiz_materials', 'lesson_video_url' );

		/**
		 * Filters the REST API fields that are emptied for restricted posts, in addition to the content.
		 *
		 * @since 3.48.4
		 *
		 * @param array   $fields The field names. Use "meta.{key}" for a post meta key.
		 * @param WP_Post $post   The post.
		 */
		$fields = (array) apply_filters( 'wpf_rest_protected_fields', array_merge( $meta, $seo, $learndash ), $post );

		$excerpt        = isset( $response->data['excerpt'] ) ? $response->data['excerpt'] : array();
		$response->data = $this->empty_rest_fields( $response->data, array_merge( $fields, array( 'content', 'excerpt' ) ) );

		if ( isset( $response->data['meta'] ) ) {
			$response->data['meta'] = $this->empty_rest_fields( (array) $response->data['meta'], preg_filter( '/^meta\./', '', $fields ) );
		}

		if ( isset( $response->data['content']['rendered'] ) ) {
			$response->data['content']['rendered'] = '<!-- protected by WP Fusion, post ID ' . $post->ID . ' -->';
		}

		if ( isset( $excerpt['rendered'] ) ) {
			$response->data['excerpt']['rendered'] = $this->get_restricted_excerpt( $excerpt['rendered'], $post, 'rest' );
		}

		return $response;
	}

	/**
	 * Protects comments on restricted posts when accessed over the REST API.
	 *
	 * @since 3.48.4
	 *
	 * @param WP_REST_Response|WP_Error $response The REST response object.
	 * @param WP_Comment                $comment  The comment.
	 * @return WP_REST_Response|WP_Error The REST response object.
	 */
	public function protect_rest_comment_response( $response, $comment ) {

		if ( is_a( $response, 'WP_REST_Response' ) && ! $this->is_comment_visible( $comment ) ) {
			$response->remove_link( 'author' );
			$response->data = $this->empty_rest_fields( $response->data, array( 'author', 'author_name', 'author_url', 'author_avatar_urls', 'content' ) );
		}

		return $response;
	}

	/**
	 * Hides generated descriptions of restricted posts in the data for embeds.
	 *
	 * @since 3.48.4
	 *
	 * @param array          $data The embed data.
	 * @param WP_Post|object $post The post.
	 * @return array The embed data.
	 */
	public function protect_embed_data( $data, $post ) {

		if ( ! empty( $data['description'] ) && is_a( $post, 'WP_Post' ) && ! $this->can_read_content( $post->ID ) ) {
			$data['description'] = $this->get_restricted_excerpt( $data['description'], $post, 'embed' );
		}

		return $data;
	}

	/**
	 * Protects restricted events, venues and organizers in the REST API of The Events Calendar.
	 *
	 * Its newer API (tec/v1) uses the WordPress post controller, see protect_rest_content_response().
	 *
	 * @since 3.48.4
	 *
	 * @param array         $data The data.
	 * @param WP_Post|mixed $post The event, venue or organizer.
	 * @return array The data.
	 */
	public function protect_event_rest_data( $data, $post ) {

		if ( ! is_array( $data ) || ! is_a( $post, 'WP_Post' ) || $this->can_read_content( $post->ID ) ) {
			return $data;
		}

		$excerpt = isset( $data['excerpt'] ) ? $data['excerpt'] : '';

		foreach ( array( 'description', 'excerpt', 'virtual_url' ) as $field ) {
			if ( isset( $data[ $field ] ) ) {
				$data[ $field ] = '';
			}
		}

		foreach ( array( 'custom_fields', 'meetings' ) as $field ) {
			if ( isset( $data[ $field ] ) ) {
				$data[ $field ] = array();
			}
		}

		// The website of an event can be the page to join it.
		if ( isset( $data['website'] ) && 'tribe_events' === $post->post_type ) {
			$data['website'] = '';
		}

		if ( ! empty( $excerpt ) ) {
			$data['excerpt'] = $this->get_restricted_excerpt( $excerpt, $post, 'rest' );
		}

		return $data;
	}

	/**
	 * Hides generated descriptions and online meeting links of restricted events in the structured data.
	 *
	 * @since 3.48.4
	 *
	 * @param object        $data The structured data.
	 * @param array         $args The arguments.
	 * @param WP_Post|mixed $post The event, venue or organizer.
	 * @return object The structured data.
	 */
	public function protect_event_structured_data( $data, $args = array(), $post = null ) {

		if ( ! is_object( $data ) || ! is_a( $post, 'WP_Post' ) || $this->can_read_content( $post->ID ) ) {
			return $data;
		}

		if ( ! empty( $data->description ) ) {
			$data->description = $this->get_restricted_excerpt( $data->description, $post, 'structured_data' );
		}

		// Hybrid events have a list with the venue and the online location.
		if ( ! empty( $data->location ) ) {
			foreach ( is_array( $data->location ) ? $data->location : array( $data->location ) as $location ) {
				if ( is_object( $location ) && isset( $location->{'@type'} ) && 'VirtualLocation' === $location->{'@type'} ) {
					$location->url = esc_url( get_permalink( $post->ID ) );
				}
			}
		}

		return $data;
	}

	/**
	 * Keeps logged in users out of the month view cache of The Events Calendar.
	 *
	 * The cached page is shared, so visitors would get the content of a member who opened it first.
	 *
	 * @since 3.48.4
	 *
	 * @param bool $should_cache Whether to use the cache.
	 * @return bool Whether to use the cache.
	 */
	public function protect_calendar_cache( $should_cache ) {
		return $should_cache && ! wpf_is_user_logged_in();
	}

	/**
	 * Renames the month view cache of The Events Calendar, so copies from before the update aren't shown.
	 *
	 * @since 3.48.4
	 *
	 * @param string $key The cache key.
	 * @return string The cache key.
	 */
	public function rename_calendar_cache( $key ) {
		return $key . 'wpf';
	}

	/**
	 * Protects events when someone downloads or subscribes to a calendar.
	 *
	 * The Events Calendar sends these before template_redirect() runs.
	 *
	 * @since 3.48.4
	 */
	public function protect_calendar_export() {
		add_filter( 'tribe_ical_feed_item', array( $this, 'protect_calendar_export_item' ), 100, 2 );
	}

	/**
	 * Removes the description of a restricted event from calendar exports.
	 *
	 * @since 3.48.4
	 *
	 * @param array         $item  The lines of the event.
	 * @param WP_Post|mixed $event The event.
	 * @return array The lines of the event.
	 */
	public function protect_calendar_export_item( $item, $event ) {

		if ( is_array( $item ) && is_a( $event, 'WP_Post' ) && ! $this->can_read_content( $event->ID ) ) {
			unset( $item['DESCRIPTION'] );
		}

		return $item;
	}

	/**
	 * Removes the description of a restricted event from the Google Calendar link on its page.
	 *
	 * @since 3.48.4
	 *
	 * @param array         $params The URL parameters.
	 * @param WP_Post|mixed $event  The event.
	 * @return array The URL parameters.
	 */
	public function protect_google_calendar_link( $params, $event ) {

		if ( is_array( $params ) && is_a( $event, 'WP_Post' ) && ! $this->can_read_content( $event->ID ) ) {
			unset( $params['details'] );
		}

		return $params;
	}

	/**
	 * Leaves the description out of the Outlook links on the page of a restricted event.
	 *
	 * @since 3.48.4
	 *
	 * @param bool $show Whether to include the description of the current event.
	 * @return bool Whether to include the description.
	 */
	public function protect_outlook_calendar_link( $show ) {
		return $show && $this->can_read_content( get_the_ID() );
	}

	/**
	 * Hides the online meeting link of a restricted event, on its page and in calendar exports.
	 *
	 * @since 3.48.4
	 *
	 * @param bool        $show  Whether to show the link.
	 * @param WP_Post|int $event The event.
	 * @return bool Whether to show the link.
	 */
	public function protect_virtual_event_link( $show, $event ) {

		$event_id = is_a( $event, 'WP_Post' ) ? $event->ID : absint( $event );

		return $show && ( empty( $event_id ) || $this->can_read_content( $event_id ) );
	}

	/**
	 * Protects the content of restricted posts in WPGraphQL.
	 *
	 * This also runs for products from WooGraphQL.
	 *
	 * @since 3.48.4
	 *
	 * @param mixed         $value The value of the field.
	 * @param string        $field The name of the field.
	 * @param string        $model The name of the model.
	 * @param WP_Post|mixed $post  The post, or for example a term or user.
	 * @return mixed The value, or null.
	 */
	public function protect_graphql_field( $value, $field, $model, $post ) {

		$content  = array( 'contentRendered', 'contentRaw', 'enclosure', 'description', 'descriptionRendered', 'descriptionRaw', 'downloads', 'purchaseNote' );
		$excerpts = array( 'excerptRendered', 'excerptRaw', 'captionRendered', 'captionRaw', 'shortDescription', 'shortDescriptionRaw' );

		if ( empty( $value ) || ! is_a( $post, 'WP_Post' ) || ! in_array( $field, array_merge( $content, $excerpts ), true ) || $this->can_read_graphql_post( $post ) ) {
			return $value;
		}

		$value = in_array( $field, $excerpts, true ) ? $this->get_restricted_excerpt( $value, $post, 'graphql' ) : null;

		return '' === $value ? null : $value;
	}

	/**
	 * Hides the meta data of restricted products in WooGraphQL, which can have content from page builders.
	 *
	 * @since 3.48.4
	 *
	 * @param mixed        $value     The value of the field.
	 * @param object|mixed $source    The WPGraphQL model.
	 * @param array        $args      The arguments of the field.
	 * @param object       $context   The context of the request.
	 * @param object       $info      Information about the query.
	 * @param string       $type_name The name of the type.
	 * @param string       $field     The name of the field.
	 * @return mixed The value, or null.
	 */
	public function protect_graphql_product_meta( $value, $source, $args, $context, $info, $type_name, $field ) {

		if ( 'metaData' !== $field || empty( $value ) || ! is_object( $source ) || empty( $source->ID ) ) {
			return $value;
		}

		// Orders, customers and coupons have meta data too, and their IDs are not always posts.
		$post = is_numeric( $source->ID ) ? get_post( $source->ID ) : false;

		if ( ! $post || ! in_array( $post->post_type, array( 'product', 'product_variation' ), true ) || $this->can_read_graphql_post( $post ) ) {
			return $value;
		}

		return null;
	}

	/**
	 * Hides comments on restricted posts in WPGraphQL.
	 *
	 * @since 3.48.4
	 *
	 * @param bool             $is_private Whether the data is private.
	 * @param string           $model      The name of the model.
	 * @param WP_Comment|mixed $comment    The comment, or for example a post.
	 * @return bool Whether the data is private.
	 */
	public function protect_graphql_comment( $is_private, $model, $comment ) {
		return $is_private || ( is_a( $comment, 'WP_Comment' ) && ! $this->is_comment_visible( $comment ) );
	}

	/**
	 * Protects the content of restricted posts in the WPGraphQL Content Blocks plugin, which reads it directly.
	 *
	 * @since 3.48.4
	 *
	 * @param string|null  $content The content.
	 * @param object|mixed $node    The WPGraphQL model.
	 * @return string|null The content.
	 */
	public function protect_graphql_blocks( $content, $node ) {

		$post = ! empty( $content ) && is_object( $node ) && ! empty( $node->databaseId ) ? get_post( $node->databaseId ) : false; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		return $post && ! $this->can_read_graphql_post( $post ) ? '' : $content;
	}

	/**
	 * Whether the current user can read a post in WPGraphQL.
	 *
	 * Revisions and variations don't have the settings of the post they belong to.
	 *
	 * @since 3.48.4
	 *
	 * @param WP_Post $post The post.
	 * @return bool Whether the user can read the content.
	 */
	private function can_read_graphql_post( $post ) {

		if ( in_array( $post->post_type, array( 'revision', 'product_variation' ), true ) && $post->post_parent && ! $this->can_read_content( $post->post_parent ) ) {
			return false;
		}

		return $this->can_read_content( $post->ID );
	}

	/**
	 * Empties fields in REST API data, and keeps their type so clients can still read them.
	 *
	 * @since 3.48.4
	 *
	 * @param array $data   The data.
	 * @param array $fields The names of the fields. Those that are not in the data are not added.
	 * @return array The data.
	 */
	private function empty_rest_fields( $data, $fields ) {

		foreach ( array_intersect( $fields, array_keys( $data ) ) as $field ) {

			if ( is_array( $data[ $field ] ) ) {
				$data[ $field ] = $this->empty_rest_fields( $data[ $field ], array_keys( $data[ $field ] ) );
			} elseif ( is_int( $data[ $field ] ) ) {
				$data[ $field ] = 0;
			} elseif ( ! is_bool( $data[ $field ] ) ) {
				$data[ $field ] = '';
			}
		}

		return $data;
	}


	/**
	 * Cache the user_can_access check in memory so we don't have to hit the
	 * database twice for the same post.
	 *
	 * The cache is only for the current user.
	 *
	 * @since 3.37.4
	 *
	 * @param bool     $can_access Indicates if user can access.
	 * @param int      $user_id    The user ID.
	 * @param int|bool $post_id    The post ID.
	 * @return bool Whether or not the user can access.
	 */
	public function cache_can_access( $can_access, $user_id, $post_id = false ) {

		if ( (int) wpf_get_current_user_id() !== (int) $user_id ) {
			return $can_access;
		}

		if ( false !== $post_id && ! isset( $this->can_access_posts[ $post_id ] ) ) { // Don't set it twice for the same post ID.
			$this->can_access_posts[ $post_id ] = $can_access;
		}

		return $can_access;
	}

	/**
	 * If tags are applied, new content may be unlocked, so clear the cache.
	 *
	 * @since 3.40.28
	 */
	public function clear_access_cache() {

		$this->can_access_posts = array();
	}


	/**
	 * Redirect back to restricted content after login
	 *
	 * @access public
	 * @return void
	 */
	public function return_after_login( $user_login ) {

		if ( wp_doing_ajax() ) {
			return; // Don't try to do a redirect during an AJAX request.
		}

		if ( isset( $_COOKIE['wpf_return_to_override'] ) ) {

			$user    = get_user_by( 'login', $user_login );
			$post_id = absint( $_COOKIE['wpf_return_to_override'] );
			$url     = get_permalink( $post_id );

			if ( $user && ! empty( $url ) && $this->user_can_access( $post_id, $user->ID ) ) {

				setcookie( 'wpf_return_to_override', '', time() - ( 15 * 60 ) );
				setcookie( 'wpf_return_to', '', time() - ( 15 * 60 ) );

				$url = apply_filters( 'wpf_return_after_login_url', $url, $post_id, $user );

				wp_safe_redirect( $url, 302, 'WP Fusion; Return after login' );
				exit();

			}
		}

		if ( isset( $_COOKIE['wpf_return_to'] ) ) {

			$user = get_user_by( 'login', $user_login ); // Since WordPress 6.0 wp_get_current_user() no longer works at this point.

			if ( ! $user ) {
				return;
			}

			$post_id = absint( $_COOKIE['wpf_return_to'] );

			if ( $this->user_can_access( $post_id, $user->ID ) ) {
				$url = get_permalink( $post_id );
			} else {
				$url = $this->get_redirect( $post_id );

				// There's no page to send them to. Let the normal login redirect run.
				if ( self::is_404_redirect( $url ) ) {
					setcookie( 'wpf_return_to', '', time() - ( 15 * 60 ) );
					return;
				}
			}

			if ( ! empty( $url ) ) {

				setcookie( 'wpf_return_to', '', time() - ( 15 * 60 ) );

				$url = apply_filters( 'wpf_return_after_login_url', $url, $post_id, $user );

				wp_safe_redirect( $url, 302, 'WP Fusion; Return after login' );
				exit();

			}
		}
	}

	/**
	 * This is a fallback on the login_redirect filter for cases where other
	 * plugins might run a login redirect on the wp_login action before our
	 * redirect has a chance to run.
	 *
	 * @since 3.40.21
	 *
	 * @param string  $redirect_to           The redirect URI.
	 * @param string  $requested_redirect_to The requested redirect URI.
	 * @param WP_User $user                  The WP_User (or WP_Error) logging in.
	 * @return string The redirect URI.
	 */
	public function login_redirect( $redirect_to, $requested_redirect_to, $user = false ) {

		if ( false === $user ) {
			$user = wpf_get_current_user();
		}

		if ( isset( $_COOKIE['wpf_return_to'] ) && is_a( $user, 'WP_User' ) ) {

			$post_id = absint( $_COOKIE['wpf_return_to'] );
			$url     = get_permalink( $post_id );

			setcookie( 'wpf_return_to', '', time() - ( 15 * 60 ) );

			if ( ! empty( $url ) && $this->user_can_access( $post_id, $user->ID ) ) {
				return $url;
			}
		}

		return $redirect_to;
	}

	/**
	 * Removes restricted widgets from sidebars
	 *
	 * @access public
	 * @return array Widget Instance
	 */
	public function hide_restricted_widgets( $instance, $widget, $args ) {

		if ( empty( $instance['wpf_conditional'] ) ) {
			return $instance;
		}

		// If not logged in.
		if ( ! wpf_is_user_logged_in() ) {
			return false;
		}

		$can_access = true;

		$widget_tags     = array();
		$widget_tags_not = array();

		if ( isset( $instance[ $widget->id_base . '_wpf_tags' ] ) ) {

			$widget_tags = $instance[ $widget->id_base . '_wpf_tags' ];

			if ( empty( $widget_tags ) ) {
				$widget_tags = array();
			}
		}

		if ( isset( $instance[ $widget->id_base . '_wpf_tags_not' ] ) ) {

			$widget_tags_not = $instance[ $widget->id_base . '_wpf_tags_not' ];

			if ( empty( $widget_tags_not ) ) {
				$widget_tags_not = array();
			}
		}

		// See if user has required tags
		$user_tags = wpf_get_tags();

		if ( ! empty( $widget_tags ) ) {

			$result = array_intersect( $widget_tags, $user_tags );

			if ( empty( $result ) ) {
				$can_access = false;
			}
		}

		if ( $can_access == true && ! empty( $widget_tags_not ) ) {

			$result = array_intersect( $widget_tags_not, $user_tags );

			if ( ! empty( $result ) ) {
				$can_access = false;
			}
		}

		// If admins are excluded from restrictions.
		if ( wpf_admin_override() ) {
			$can_access = true;
		}

		$can_access = apply_filters( 'wpf_user_can_access', $can_access, wpf_get_current_user_id(), false );

		// Widget filter.
		$can_access = apply_filters( 'wpf_user_can_access_widget', $can_access, $instance, $widget );

		if ( $can_access ) {
			return $instance;
		} else {
			return false;
		}
	}

	/**
	 * Applies tags when a page is viewed
	 *
	 * @access public
	 * @return void
	 */
	public function apply_tags_on_view() {

		// We used to check for wpf_is_logged_in() here as well, but we're not going to anymore
		// Since an auto-login session on WP Engine will show as not-logged-in, even though the AJAX call to apply tags (with a delay) works

		if ( is_admin() || ! is_singular() ) {
			return;
		}

		global $post;

		$post_id = is_a( $post, 'WP_Post' ) ? $post->ID : get_queried_object_id();

		if ( empty( $post_id ) ) {
			return;
		}

		// Don't apply tags if restricted.
		if ( ! wp_fusion()->access->user_can_access( $post_id ) ) {
			return;
		}

		if ( false === apply_filters( 'wpf_apply_tags_on_view', true, $post_id ) ) {
			return;
		}

		$defaults = array(
			'apply_tags'  => array(),
			'remove_tags' => array(),
		);

		$settings = get_post_meta( $post_id, 'wpf-settings', true );

		$settings = wp_parse_args( $settings, $defaults );

		// Get term settings.

		$taxonomy_rules = $this->get_taxonomy_rules();

		if ( ! empty( $taxonomy_rules ) ) {

			foreach ( $taxonomy_rules as $term_id => $term_settings ) {

				if ( empty( $term_settings['apply_tags'] ) ) {
					continue;
				}

				// We need to un-hide hidden terms to see if the post is accessible.
				remove_action( 'get_terms_args', array( $this, 'get_terms_args' ), 10, 2 );

				// Now we've determined the term should apply tags when viewed. Let's see if this post has that term
				// This is better for performance than checking every term the post has.

				$term = get_term( $term_id );

				if ( is_a( $term, 'WP_Term' ) && is_object_in_term( $post_id, $term->taxonomy, $term_id ) ) {
					$settings['apply_tags'] = array_merge( $settings['apply_tags'], $term_settings['apply_tags'] );
				}

				add_action( 'get_terms_args', array( $this, 'get_terms_args' ), 10, 2 );

			}
		}

		if ( ! empty( $settings['apply_tags'] ) || ! empty( $settings['remove_tags'] ) ) {

			if ( empty( $settings['apply_delay'] ) ) {

				// Won't do any good applying tags if they aren't logged in.

				if ( ! wpf_is_user_logged_in() ) {
					return;
				}

				if ( ! empty( $settings['apply_tags'] ) ) {

					wp_fusion()->user->apply_tags( $settings['apply_tags'] );

				}

				if ( ! empty( $settings['remove_tags'] ) ) {

					wp_fusion()->user->remove_tags( $settings['remove_tags'] );

				}
			} else {

				wp_enqueue_script( 'wpf-apply-tags', WPF_DIR_URL . 'assets/js/wpf-apply-tags.js', array( 'jquery' ), WP_FUSION_VERSION, true );

				$localize_data = array(
					'ajaxurl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( 'wpf_ajax_nonce' ),
					'delay'   => $settings['apply_delay'],
				);

				if ( ! empty( $settings['apply_tags'] ) ) {
					$localize_data['tags'] = $settings['apply_tags'];
				}

				if ( ! empty( $settings['remove_tags'] ) ) {
					$localize_data['remove'] = $settings['remove_tags'];
				}

				wp_localize_script( 'wpf-apply-tags', 'wpf_ajax', $localize_data );

			}
		}
	}

	/**
	 * Refreshes the users tags and/or metadata based on a query string.
	 *
	 * @since 3.40.55
	 */
	public function handle_refresh() {

		if ( ! wpf_is_user_logged_in() ) {
			return;
		}

		if ( ! isset( $_GET['wpf-refresh'] ) ) {
			return;
		}

		$refresh = sanitize_text_field( wp_unslash( $_GET['wpf-refresh'] ) );

		if ( ( 'all' === $refresh || 'tags' === $refresh ) && $this->can_refresh( 'tags' ) ) {
			wp_fusion()->user->get_tags( wpf_get_current_user_id(), true );
		}

		if ( ( 'all' === $refresh || 'meta' === $refresh ) && $this->can_refresh( 'meta' ) ) {
			wp_fusion()->user->pull_user_meta();
		}

		// Redirect so the query string doesn't stick around.
		if ( wp_safe_redirect( remove_query_arg( 'wpf-refresh' ) ) ) {
			exit;
		}
	}

	/**
	 * Limits how often a user can call the CRM with a refresh link.
	 *
	 * @since 3.48.4
	 *
	 * @param string $type What's being refreshed, "tags" or "meta".
	 * @return bool Whether or not to refresh.
	 */
	private function can_refresh( $type ) {

		/**
		 * Filters how long a user has to wait before the same data is refreshed again.
		 *
		 * @since 3.48.4
		 *
		 * @param int    $seconds The number of seconds. 0 for no limit.
		 * @param string $type    What's being refreshed, "tags" or "meta".
		 */
		$seconds = (int) apply_filters( 'wpf_refresh_interval', 10, $type );

		if ( $seconds < 1 ) {
			return true;
		}

		$transient = 'wpf_refresh_' . $type . '_' . wpf_get_current_user_id();

		if ( get_transient( $transient ) ) {
			return false;
		}

		set_transient( $transient, true, $seconds );

		return true;
	}

	/**
	 * Lets us know if the_content is filterable by WP Fusion for a given page.
	 *
	 * @since  3.37.30
	 *
	 * @param  string $content The content.
	 * @return string The content.
	 */
	public function test_the_content( $content ) {

		if ( in_the_loop() ) {
			$this->can_filter_content = true;
		}

		return $content;
	}

	/**
	 * Display a warning if the page is protected by WP Fusion, but no redirect
	 * was specified, and no content area is found.
	 *
	 * @since 3.37.30
	 *
	 * @return mixed HTML message.
	 */
	public function maybe_doing_it_wrong() {

		if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		global $post;

		if ( ! is_a( $post, 'WP_Post' ) ) {
			return;
		}

		$access_meta = $this->get_post_access_meta( $post->ID );

		if ( true === $access_meta['lock_content'] && false === $this->can_filter_content && empty( $this->get_redirect( $post->ID ) ) ) {

			echo '<div style="padding: 10px 30px; border: 4px solid #ff0000; text-align: center; position: fixed; top: 32px; background: #fff; width: 100%; z-index: 999;">';

			echo '<p>' . wp_kses_post( '<strong>Warning:</strong> You\'ve protected this content with WP Fusion, but <u>you did not specify a redirect</u> for when access is denied. <strong>This content will be publicly accessible</strong>. For more information, see <em><a href="https://wpfusion.com/documentation/getting-started/access-control/#restricted-content-message-vs-redirect" target="_blank">Restricted Content Message vs Redirect</a></em>.', 'wp-fusion-lite' ) . '</p>';

			echo '<p><em><small>(' . esc_html__( 'This message is only shown to admins and won\'t be visible to regular visitors. To remove this message, either specify a redirect, or disable WP Fusion protection on this content.', 'wp-fusion-lite' ) . ')</small></em></p>';

			echo '</div>';

		}
	}

	/**
	 * //
	 * // DEPRECATED
	 * //
	 **/

	/**
	 * Rewrites permalinks for restricted content (deprecated in v3.29.3)
	 *
	 * @access public
	 * @return string URL of permalink
	 */
	public function rewrite_permalinks( $url, $post, $leavename ) {

		// Don't run on admin.
		if ( is_admin() ) {
			return $url;
		}

		if ( is_object( $post ) ) {
			$post = $post->ID;
		}

		if ( $this->user_can_access( $post ) ) {
			return $url;
		}

		$redirect = $this->get_redirect( $post );

		if ( ! empty( $redirect ) && ! self::is_404_redirect( $redirect ) ) {

			return $redirect;

		} else {

			return $url;

		}
	}
}
