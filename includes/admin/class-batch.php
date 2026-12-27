<?php

/**
 * Runs batch processing jobs (like imports, exports, etc)
 */
class WPF_Batch {

	/**
	 * @var WPF_Background_Process
	 */
	public $process;

	/**
	 * @var WPF_Async_Process
	 */
	public $async;

	/**
	 * Get things started
	 *
	 * @since 3.0
	 * @return void
	 */
	public function __construct() {

		// Status monitor.
		add_action( 'wpf_settings_notices', array( $this, 'batch_status_bar' ) );

		// Global handlers.
		add_action( 'wp_ajax_wpf_batch_init', array( $this, 'ajax_batch_init' ) );
		add_action( 'wp_ajax_wpf_batch_status', array( $this, 'batch_status' ) );
		add_action( 'wp_ajax_wpf_batch_cancel', array( $this, 'batch_cancel' ) );

		// Error handling.
		add_action( 'wpf_handle_log', array( $this, 'handle_error' ), 10, 5 );

		// Export users.
		add_filter( 'wpf_batch_users_register_init', array( $this, 'users_register_init' ) );
		add_action( 'wpf_batch_users_register', array( $this, 'users_register_step' ) );

		// Tag all users with registration tags.
		add_filter( 'wpf_batch_users_register_tags_init', array( $this, 'users_sync_init' ) );
		add_action( 'wpf_batch_users_register_tags', array( $this, 'users_register_tags_step' ) );

		// Push user meta.
		add_filter( 'wpf_batch_users_meta_init', array( 'WPF_User', 'get_users_with_contact_ids' ) );
		add_action( 'wpf_batch_users_meta', array( $this, 'users_meta_step' ) );

		// Pull user meta.
		add_filter( 'wpf_batch_pull_users_meta_init', array( 'WPF_User', 'get_users_with_contact_ids' ) );
		add_action( 'wpf_batch_pull_users_meta', array( $this, 'pull_users_meta_step' ), 10, 2 );

		// Sync users (just CIDs).
		add_filter( 'wpf_batch_users_cid_sync_init', array( $this, 'users_sync_init' ) );
		add_action( 'wpf_batch_users_cid_sync', array( $this, 'users_cid_sync_step' ) );

		// Sync users (just tags).
		add_filter( 'wpf_batch_users_tags_sync_init', array( 'WPF_User', 'get_users_with_contact_ids' ) );
		add_action( 'wpf_batch_users_tags_sync', array( $this, 'users_tags_sync_step' ), 10, 2 );

		// Sync users.
		add_filter( 'wpf_batch_users_sync_init', array( $this, 'users_sync_init' ) );
		add_action( 'wpf_batch_users_sync', array( $this, 'users_sync_step' ) );

		// Import contacts.
		add_filter( 'wpf_batch_import_users_init', array( $this, 'import_users_init' ) );
		add_filter( 'wpf_batch_import_users_args', array( $this, 'import_users_args' ), 10, 2 );
		add_action( 'wpf_batch_import_users', array( $this, 'import_users_step' ), 10, 2 );

		// Enqueue scripts.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );

		$this->includes();
		$this->init();
	}

	/**
	 * Enqueue scripts.
	 *
	 * @since 3.44.6
	 */
	public function enqueue_scripts() {
		$screen = get_current_screen();

		if ( $screen && in_array( $screen->id, array( 'settings_page_wpf-settings', 'users', 'woocommerce_page_wc-orders', 'edit-shop_order', 'forms_page_gf_entries' ), true ) ) {
			$localize_data = array(
				'ajaxurl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'wpf_batch_nonce' ), // Other roles can open these screens, so they don't get the settings nonce.
				'strings' => array(
					'batchErrorsEncountered'  => __( 'errors encountered. Check the logs for more details.', 'wp-fusion-lite' ),
					'batchOperationComplete'  => sprintf(
						'<strong>%s</strong> %s...',
						__( 'Batch operation complete.', 'wp-fusion-lite' ),
						__( 'Terminating...', 'wp-fusion-lite' )
					),
					'backgroundWorkerBlocked' => __( 'The background worker is being blocked by your server. Starting alternate (slower) method. Please do not refresh the page until the process completes.', 'wp-fusion-lite' ),
					'processing'              => __( 'Processing', 'wp-fusion-lite' ),
					'beginningProcessing'     => sprintf( __( 'Beginning %s processing', 'wp-fusion-lite' ), 'ACTIONTITLE' ),
					'startBatchWarning'       => __( "Heads Up: These background operations can potentially alter a lot of data and are irreversible. If you're not sure you need to run one, please contact our support.\n\nIf you want to resynchronize the dropdowns of available tags and fields, click \"Resynchronize Tags & Fields\" from the setup tab.\n\nPress OK to proceed or Cancel to cancel.", 'wp-fusion-lite' ),
					'atleastOneBatch'         => __( 'Please select at least one', 'wp-fusion-lite' ),
				),
			);

			wp_enqueue_script( 'wpf-batch', WPF_DIR_URL . 'assets/js/wpf-batch.js', array( 'jquery' ), WP_FUSION_VERSION, true );
			wp_localize_script( 'wpf-batch', 'wpf_batch_ajax', $localize_data );
		}
	}

	/**
	 * Get core batch options
	 *
	 * @since 3.33.16
	 * @return array Options.
	 */
	public function get_export_options() {

		$options = array(
			'users_cid_sync'      => array(
				'label'   => __( 'Resync contact IDs for every user', 'wp-fusion-lite' ),
				'title'   => __( 'Users', 'wp-fusion-lite' ),
				'tooltip' => sprintf( __( 'Looks up every WordPress user by email address in %s, and updates their cached contact ID. Does not modify any tags or trigger any automated enrollments.', 'wp-fusion-lite' ), wp_fusion()->crm->name ),
			),
			'users_tags_sync'     => array(
				'label'   => __( 'Resync tags for every user', 'wp-fusion-lite' ),
				'title'   => __( 'Users', 'wp-fusion-lite' ),
				'tooltip' => sprintf( __( 'Updates tags for all WordPress users who already have a saved contact ID, and triggers any automated enrollments via linked tags.', 'wp-fusion-lite' ) ),
			),
			'users_sync'          => array(
				'label'   => __( 'Resync contact IDs and tags for every user', 'wp-fusion-lite' ),
				'title'   => __( 'Users', 'wp-fusion-lite' ),
				'tooltip' => sprintf( __( 'All WordPress users will have their contact IDs checked / updated based on email address and tags will be loaded from their %s contact record. Will trigger automated enrollments based on linked tags.', 'wp-fusion-lite' ), wp_fusion()->crm->name ),
			),
			'users_register'      => array(
				'label'   => __( 'Export users', 'wp-fusion-lite' ),
				'title'   => __( 'Users', 'wp-fusion-lite' ),
				'tooltip' => sprintf( __( 'Queries any WordPress users without a saved %s contact ID, and either creates new contacts or updates existing ones based on email address. Any registration tags will be applied to new contacts. Any existing contacts will have their tags loaded and cached.', 'wp-fusion-lite' ), wp_fusion()->crm->name ),
			),
			'users_register_tags' => array(
				'label'   => __( 'Apply registration tags', 'wp-fusion-lite' ),
				'title'   => __( 'Users', 'wp-fusion-lite' ),
				'tooltip' => __( 'For every registered user on the site, apply the tags configured in the <strong>Assign Tags</strong> setting on the General options tab.<br /><br />Does not create any new contact records.', 'wp-fusion-lite' ),
			),
			'users_meta'          => array(
				'label'   => __( 'Push user meta', 'wp-fusion-lite' ),
				'title'   => __( 'Users', 'wp-fusion-lite' ),
				'tooltip' => sprintf( __( 'All WordPress users with a contact record will have their meta data pushed to %s, overriding any data on the contact record with the values from WordPress.', 'wp-fusion-lite' ), wp_fusion()->crm->name ),
			),
			'pull_users_meta'     => array(
				'label'   => __( 'Pull user meta', 'wp-fusion-lite' ),
				'title'   => __( 'Users', 'wp-fusion-lite' ),
				'tooltip' => sprintf( __( 'All WordPress users with a contact record will have their meta data loaded from %s, overriding any data in their user meta with the values from their contact record.', 'wp-fusion-lite' ), wp_fusion()->crm->name ),
			),
		);

		return apply_filters( 'wpf_export_options', $options );
	}

	/**
	 * Get the title of a batch operation, by ID
	 *
	 * @since 3.35.7
	 * @return string Name of the batch operation
	 */
	public function get_operation_title( $id ) {

		$operations = $this->get_export_options();

		if ( isset( $operations[ $id ] ) ) {
			return $operations[ $id ]['title'];
		} else {
			return false;
		}
	}

	/**
	 * Include required files
	 *
	 * @since 3.0
	 * @return void
	 */
	public function includes() {

		require_once WPF_DIR_PATH . 'includes/admin/batch/class-async-request.php';
		require_once WPF_DIR_PATH . 'includes/admin/batch/class-background-process.php';
	}

	/**
	 * Initialize batch processing library.
	 *
	 * @since 3.0
	 * @return void
	 */
	public function init() {

		$this->process = new WPF_Background_Process();
	}


	/**
	 * Show batch status bar at the top of settings page
	 *
	 * @since 3.0
	 * @return mixed
	 */
	public function batch_status_bar() {

		$active = false;

		$status = array(
			'total'     => 0,
			'remaining' => 0,
		);

		$keys = $this->process->get_keys();

		if ( ! empty( $keys ) ) {
			$status = $this->process->get_status( $keys[0] );
			$active = true;
		}

		$can_cancel_all = isset( $_GET['wpf-cancel-batch'] ) && current_user_can( 'manage_options' );

		if ( $can_cancel_all && ( empty( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_key( $_GET['_wpnonce'] ), 'wpf_cancel_batch' ) ) ) {

			// Ask first, so that opening a link can't cancel anything.
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'This will cancel every WP Fusion background operation.', 'wp-fusion-lite' ) . ' ';
			echo '<a class="button" href="' . esc_url( wp_nonce_url( add_query_arg( 'wpf-cancel-batch', '1' ), 'wpf_cancel_batch' ) ) . '">' . esc_html__( 'Cancel all background operations', 'wp-fusion-lite' ) . '</a></p></div>';

			return; // Showing the status would restart a stalled operation.

		} elseif ( $can_cancel_all ) {

			echo '<pre>Cancelled:<br/>';
			print_r( $keys );
			echo '</pre>';

			foreach ( $keys as $key ) {
				$this->process->cancel_process( $key );
			}

			delete_transient( 'wpf_background_process_process_lock' );

			return;

		}

		// Try and restart it if it's stalled.
		if ( ! $this->process->is_queue_empty() && ! $this->process->is_process_running() ) {
			$this->process->dispatch();
		}

		if ( ! is_array( $status ) ) {
			$status = array(
				'total'     => 0,
				'remaining' => 0,
				'key'       => 0,
			);
		}

		$total     = absint( $status['total'] );
		$remaining = absint( $status['remaining'] );
		$done      = $total - $remaining;

		echo '<div id="wpf-batch-status" class="notice notice-info gf-notice ' . ( $active ? 'active' : 'hidden' ) . '" ' . ( $active ? 'data-remaining="' . esc_attr( $remaining ) . '"' : '' ) . ' ' . ( $active ? 'data-key="' . esc_attr( $status['key'] ) . '"' : '' ) . '>';
		echo '<p><span class="dashicons dashicons-update-alt wpf-spin"></span><span class="title"><strong>' . esc_html__( 'Background operation running:', 'wp-fusion-lite' ) . '</strong></span> <span class="status">';

		$title = 'records';

		// Get the title from the status.
		if ( ! empty( $status['next_step'] ) ) {
			$title = $this->get_operation_title( $status['next_step'][0] );
		}

		if ( $active ) {
			echo esc_html__( 'Processing', 'wp-fusion-lite' ) . esc_html( ' ' . $done . ' / ' . $total . ' ' . $title );
		}

		echo '</span><a id="cancel-batch" class="button button-small">' . esc_html__( 'Cancel', 'wp-fusion-lite' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * Gets every operation that can be started, including the user import.
	 *
	 * @since 3.48.4
	 *
	 * @return array The operations.
	 */
	private function get_operations() {

		$operations = $this->get_export_options();

		// This one we'll hardcode since it doesn't show up in the usual list.
		$operations['import_users'] = array(
			'label' => 'Import users',
			'title' => 'Contacts',
		);

		return $operations;
	}

	/**
	 * Checks the nonce on the batch AJAX requests.
	 *
	 * The settings page can also send its own nonce.
	 *
	 * @since 3.48.4
	 */
	private function verify_ajax_nonce() {

		if ( ! check_ajax_referer( 'wpf_batch_nonce', false, false ) ) {
			check_ajax_referer( 'wpf_settings_nonce' );
		}
	}

	/**
	 * Whether the current user can process Gravity Forms entries.
	 *
	 * @since 3.48.4
	 *
	 * @return bool Whether they can edit entries.
	 */
	private function current_user_can_edit_entries() {

		return class_exists( 'GFCommon' ) && GFCommon::current_user_can_any( 'gravityforms_edit_entries' );
	}

	/**
	 * Whether the current user can sync another user from the Users screen.
	 *
	 * @since 3.48.4
	 *
	 * @param int $user_id The user ID.
	 * @return bool Whether they can sync the user.
	 */
	private function current_user_can_sync_user( $user_id ) {

		if ( ! current_user_can( 'list_users' ) ) {
			return false;
		}

		if ( current_user_can( 'edit_user', $user_id ) ) {
			return true;
		}

		// On multisite only network admins can edit users, so let shop managers sync the site's customers and members.
		return is_multisite() && is_user_member_of_blog( $user_id ) && ! user_can( $user_id, 'edit_posts' );
	}

	/**
	 * Gets the records that someone who isn't an administrator can process.
	 *
	 * These are the bulk actions on the Users and Gravity Forms Entries screens.
	 *
	 * @since 3.48.4
	 *
	 * @param string $hook       The operation.
	 * @param array  $object_ids The requested record IDs.
	 * @return array The permitted record IDs.
	 */
	private function get_permitted_object_ids( $hook, $object_ids ) {

		$permitted = array();

		if ( in_array( $hook, array( 'users_sync', 'users_meta', 'pull_users_meta' ), true ) ) {
			$permitted = array_values( array_filter( array_map( 'absint', $object_ids ), array( $this, 'current_user_can_sync_user' ) ) );
		} elseif ( 'gravity_forms' === $hook && $this->current_user_can_edit_entries() ) {
			$permitted = $object_ids;
		}

		/**
		 * Filters the records that someone who isn't an administrator can process.
		 *
		 * @since 3.48.4
		 *
		 * @param array  $permitted  The permitted record IDs.
		 * @param string $hook       The operation.
		 * @param array  $object_ids The requested record IDs.
		 */
		return apply_filters( 'wpf_batch_permitted_object_ids', $permitted, $hook, $object_ids );
	}

	/**
	 * Starts a batch operation from the settings page or a list screen.
	 *
	 * @since 3.48.4
	 */
	public function ajax_batch_init() {

		$this->verify_ajax_nonce();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified above.
		$hook       = isset( $_POST['hook'] ) ? sanitize_key( $_POST['hook'] ) : '';
		$args       = isset( $_POST['args'] ) && is_array( $_POST['args'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['args'] ) ) : array();
		$object_ids = isset( $_POST['object_ids'] ) && is_array( $_POST['object_ids'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['object_ids'] ) ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( ! array_key_exists( $hook, $this->get_operations() ) ) {
			wp_send_json_error( __( 'This is not a valid background operation.', 'wp-fusion-lite' ), 400 );
		}

		$can_manage = current_user_can( 'manage_options' );

		if ( ! $can_manage ) {
			$args       = array(); // Only administrators can change how an operation runs.
			$object_ids = $this->get_permitted_object_ids( $hook, $object_ids );
		}

		if ( ( ! $can_manage && empty( $object_ids ) ) || ( 'import_users' === $hook && ! current_user_can( 'promote_users' ) ) ) {
			wp_send_json_error( __( 'You do not have permission to run this operation on the selected records.', 'wp-fusion-lite' ), 403 );
		}

		if ( ! empty( $object_ids ) ) {
			$args['object_ids'] = $object_ids;
		}

		wp_send_json_success( $this->batch_init( $hook, $args ) );
	}

	/**
	 * Initialize batch process and return the objects to be processed.
	 *
	 * @since 3.0
	 * @since 3.48.4 No longer reads the request, see ajax_batch_init().
	 *
	 * @param string|bool $hook The operation.
	 * @param array       $args The arguments. Pass object_ids to process specific records.
	 * @return array|bool The objects, or false if there are none.
	 */
	public function batch_init( $hook = false, $args = array() ) {

		if ( isset( $args['object_ids'] ) && is_array( $args['object_ids'] ) ) {
			// Allow passing specific records, for example via the Users or Orders screens.
			$objects = array_map( 'sanitize_text_field', $args['object_ids'] );
			unset( $args['object_ids'] );
		} else {
			$objects = apply_filters( 'wpf_batch_' . $hook . '_init', $args );
		}

		$objects = apply_filters( 'wpf_batch_objects', $objects, $args );

		$args = apply_filters( 'wpf_batch_' . $hook . '_args', $args, $objects );
		$args = apply_filters( 'wpf_batch_args', $args, $objects );

		if ( empty( $objects ) ) {
			return false;
		}

		reset( $objects ); // fix the pointer in cases where objects might have been removed by the filter.

		$operations = $this->get_operations();

		wpf_log(
			'info',
			wpf_get_current_user_id(),
			sprintf(
				// translators: 1: Operation title, 2: Count of records to be processed, 3: Type of records being processed ("users", "orders", etc).
				__( 'Beginning %1$s batch operation on %2$d %3$s.', 'wp-fusion-lite' ),
				'<strong>' . $operations[ $hook ]['label'] . '</strong>',
				count( $objects ),
				strtolower( $operations[ $hook ]['title'] )
			),
			array( 'source' => 'batch-process' )
		);

		// Store the timestamp for when this batch operation was last run.
		$batch_timestamps          = get_option( 'wpf_batch_timestamps', array() );
		$batch_timestamps[ $hook ] = time();
		update_option( 'wpf_batch_timestamps', $batch_timestamps, false );

		// Int IDs are smaller in the DB than strings, but sometimes we'll still need to use strings (i.e. Drip subscriber IDs).
		if ( is_numeric( $objects[0] ) ) {
			$objects = array_map( 'intval', $objects );
		} else {
			$objects = array_map( 'sanitize_text_field', $objects );
		}

		if ( isset( $args['skip_processed'] ) ) {
			// We only need this for the initial query, can remove it now and save some space.
			unset( $args['skip_processed'] );
		}

		foreach ( $objects as $object ) {

			// This is the new smaller array to help with max_allowed_packet issues.

			$data = array( $hook, array( $object ) );

			if ( ! empty( $args ) ) {
				$data[1][] = $args;
			}

			$this->process->push_to_queue( $data );

		}

		$this->process->save()->dispatch();

		return $objects;
	}

	/**
	 * Stops the request unless the user works on a screen that shows the status bar.
	 *
	 * @since 3.48.4
	 */
	private function verify_status_request() {

		$this->verify_ajax_nonce();

		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'list_users' ) && ! current_user_can( 'edit_shop_orders' ) && ! $this->current_user_can_edit_entries() ) {
			wp_send_json_error( null, 403 );
		}
	}

	/**
	 * Returns number of remaining items in the queue.
	 *
	 * @since 3.0.0
	 */
	public function batch_status() {

		$this->verify_status_request();

		$key = false;

		if ( isset( $_POST['key'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
			$key = sanitize_key( $_POST['key'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
		} else {

			$keys = $this->process->get_keys();

			if ( ! empty( $keys ) ) {
				$key = $keys[0];
			}
		}

		$status = $this->process->get_status( $key );

		if ( ! empty( $status['next_step'] ) ) {
			$status['title'] = $this->get_operation_title( $status['next_step'][0] );
		} elseif ( isset( $status['title'] ) ) {
			$status['title'] = false;
		}

		echo wp_json_encode( $status );

		die();
	}

	/**
	 * Cancels current batch process.
	 *
	 * @since 3.0.0
	 */
	public function batch_cancel() {

		$this->verify_status_request();

		$keys = $this->process->get_keys();

		if ( isset( $_POST['key'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.

			$key = sanitize_key( $_POST['key'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.

		} elseif ( ! empty( $keys ) ) {

			$key = $keys[0];

		}

		if ( ! empty( $key ) && in_array( $key, $keys, true ) ) {

			// We'll set this in the DB and then the background worker will pick up on it on the next operation.

			$this->process->cancel( $key );

		}

		wp_send_json_success();
	}

	/**
	 * Quick add a single item for async request
	 *
	 * @since 3.24.2
	 * @since 3.37.23 Added $start.
	 *
	 * @param string $action The action to perform.
	 * @param arrat  $args   The arguments.
	 * @param bool   $start  Whether or not to start it right away.
	 */
	public function quick_add( $action, $args, $start = true ) {

		if ( empty( $this->process ) ) {
			$this->includes();
			$this->init();
		}

		$this->process->push_to_queue( array( $action, $args ) )->save();

		if ( $start && ! wpf_get_option( 'enable_cron' ) ) {
			$this->process->dispatch();
		}
	}

	/**
	 * Record errors to the status tracker.
	 *
	 * @since 3.29.3
	 *
	 * @param string $timestamp Log timestamp.
	 * @param string $level     emergency|alert|critical|error|warning|notice|info|debug
	 * @param string $message   Log message.
	 * @param array  $context   Additional information for log handlers.
	 */
	public function handle_error( $timestamp, $level, $user, $message, $context ) {

		if ( 'error' == $level ) {

			$keys = $this->process->get_keys();

			if ( empty( $keys ) ) {
				return;
			}

			$status = get_site_option( $this->process->get_status_key( $keys[0] ) );

			if ( ! is_array( $status ) ) {
				return;
			}

			if ( ! isset( $status['errors'] ) ) {
				$status['errors'] = 0;
			}

			++$status['errors'];

			update_site_option( $this->process->get_status_key( $keys[0] ), $status );

		}
	}

	/**
	 * Import users batch init
	 *
	 * @since 3.0
	 * @return array Contact IDs
	 */
	public function import_users_init( $args ) {

		if ( 'false' === $args['tag'] ) {
			$args['tag'] = false; // allow importing all contacts.
		}

		$contact_ids = wp_fusion()->crm->load_contacts( $args['tag'] );

		if ( is_wp_error( $contact_ids ) ) {

			wpf_log( 'error', 0, 'Error performing batch operation: ' . $contact_ids->get_error_message(), array( 'source' => 'batch-process' ) );
			return false;

		} elseif ( empty( $contact_ids ) ) {
			return false;
		}

		$removed = 0;

		// Remove existing users if the option is not set to update existing users.
		if ( empty( $args['update_existing_users'] ) || 'false' === $args['update_existing_users'] ) {

			foreach ( $contact_ids as $i => $contact_id ) {

				if ( wp_fusion()->user->get_user_id( $contact_id ) ) {

					unset( $contact_ids[ $i ] );
					++$removed;

				}
			}
		}

		// Logging
		$message = 'Beginning <strong>Import Contacts</strong> batch operation on ' . count( $contact_ids ) . ' contacts with tag <strong>' . wp_fusion()->user->get_tag_label( $args['tag'] ) . '</strong>.';

		if ( $removed ) {
			$message .= ' ' . $removed . ' contacts were excluded from the import because they already have user accounts.';
		}

		wpf_log( 'info', 0, $message, array( 'source' => 'batch-process' ) );

		return array_values( $contact_ids );
	}

	/**
	 * Filters the args for the import users batch operation.
	 *
	 * @since 3.43.3
	 *
	 * @param array $args The args.
	 * @param array $objects The objects.
	 * @return array The args.
	 */
	public function import_users_args( $args, $objects ) {

		// Keep track of import groups so they can be removed later.
		$import_groups = get_option( 'wpf_import_groups', array() );

		$params               = new stdClass();
		$params->import_users = array( $args['tag'] );

		$import_id = current_time( 'timestamp' );

		$import_groups[ $import_id ] = array(
			'params'   => $params,
			'user_ids' => array(),
			'role'     => $args['role'],
		);

		update_option( 'wpf_import_groups', $import_groups, false );

		$args['import_id'] = $import_id;

		unset( $args['tag'] ); // don't need this anymore and it will save some space in the DB not to have it.

		return $args;
	}

	/**
	 * Import users batch process - single step
	 *
	 * @since 3.0
	 * @return void
	 */
	public function import_users_step( $contact_id, $args = array() ) {

		$was_safe_import = ! empty( $GLOBALS['wpf_webhook_safe_import'] );

		if ( ! empty( $args['wpf_webhook_safe_import'] ) && class_exists( 'WPF_API' ) && WPF_API::instance() ) {
			$args                               = WPF_API::instance()->complete_deferred_safe_import_snapshot( $args, $contact_id );
			$GLOBALS['wpf_webhook_safe_import'] = true;
		} elseif ( ! empty( $args['wpf_webhook_safe_import'] ) ) {
			$GLOBALS['wpf_webhook_safe_import'] = true;
		}

		if ( ! isset( $args['notify'] ) && isset( $args['send_notification'] ) ) {
			$args['notify'] = $args['send_notification'];
		}

		if ( ! isset( $args['notify'] ) || $args['notify'] === 'false' ) {
			$args['notify'] = false;
		}

		if ( ! isset( $args['role'] ) ) {
			$args['role'] = false;
		}

		$user_id = wp_fusion()->user->import_user( $contact_id, $args['notify'], $args['role'] );

		if ( ! empty( $args['wpf_webhook_safe_import'] ) ) {
			do_action( 'wpf_webhook_safe_import_complete', $user_id, $args );
		}

		if ( ! $was_safe_import ) {
			unset( $GLOBALS['wpf_webhook_safe_import'] ); // The next item in the queue might not be from a webhook.
		}

		if ( ! is_wp_error( $user_id ) && isset( $args['import_id'] ) ) {

			// Track the imported users.
			$import_groups = get_option( 'wpf_import_groups', array() );

			if ( ! isset( $import_groups[ $args['import_id'] ]['user_ids'] ) ) {
				$import_groups[ $args['import_id'] ]['user_ids'] = array();
			}

			if ( ! in_array( $user_id, $import_groups[ $args['import_id'] ]['user_ids'] ) ) {
				// In case the data was loaded for an existing user.
				$import_groups[ $args['import_id'] ]['user_ids'][] = $user_id;
			}

			update_option( 'wpf_import_groups', $import_groups, false );

		} elseif ( is_wp_error( $user_id ) ) {

			wpf_log( 'error', 0, 'Error importing contact #' . $contact_id . ': ' . $user_id->get_error_message() );

		}
	}


	/**
	 * Users sync batch process - single step
	 *
	 * @since 3.0
	 * @return void
	 */
	public function users_cid_sync_step( $user_id ) {

		wp_fusion()->user->get_contact_id( $user_id, true );
	}

	/**
	 * Users (just tags) sync batch process - single step
	 *
	 * @since 3.0
	 * @return void
	 */
	public function users_tags_sync_step( $user_id, $args = array() ) {

		$args = $this->maybe_add_safe_webhook_snapshot( $user_id, $args );

		wp_fusion()->user->get_tags( $user_id, true, false );

		$this->maybe_complete_safe_webhook_update( $user_id, $args, 'batch tags sync' );
	}

	/**
	 * Users sync batch process init
	 *
	 * @since 3.0
	 * @return array Users
	 */
	public function users_sync_init() {

		$args = array(
			'fields'  => 'ID',
			'orderby' => 'ID',
		);

		return get_users( $args );
	}

	/**
	 * Users sync batch process - single step
	 *
	 * @since 3.0
	 * @return void
	 */
	public function users_sync_step( $user_id ) {

		// In case they've reset the CRM while the sync was running.
		if ( wp_fusion()->user ) {
			wp_fusion()->user->get_tags( $user_id, true );
		}
	}

	/**
	 * Users register batch process init
	 *
	 * @since 3.0
	 * @return array Users
	 */
	public function users_register_init() {

		$args = array(
			'fields'     => 'ID',
			'meta_query' => array(
				'relation' => 'OR',
				array(
					'key'     => WPF_CONTACT_ID_META_KEY,
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'   => WPF_CONTACT_ID_META_KEY,
					'value' => false,
				),
			),
		);

		return get_users( $args );
	}

	/**
	 * Users register batch process - single step
	 *
	 * @since 3.0
	 * @return void
	 */
	public function users_register_step( $user_id ) {

		wp_fusion()->user->user_register( $user_id );
	}

	/**
	 * Users register batch process - single step
	 *
	 * @since 3.35.17
	 *
	 * @param $user_id The ID of the user to process
	 * @return void
	 */
	public function users_register_tags_step( $user_id ) {

		$assign_tags = wpf_get_option( 'assign_tags' );

		if ( ! empty( $assign_tags ) ) {
			wp_fusion()->user->apply_tags( $assign_tags, $user_id );
		}
	}

	/**
	 * Users meta batch process - single step
	 *
	 * @since 3.0
	 * @return void
	 */
	public function users_meta_step( $user_id ) {

		wp_fusion()->user->push_user_meta( $user_id );
	}

	/**
	 * Users meta batch process - single step
	 *
	 * @since 3.0
	 * @return void
	 */
	public function pull_users_meta_step( $user_id, $args = array() ) {

		$args = $this->maybe_add_safe_webhook_snapshot( $user_id, $args );

		$enable_safe_import_context = ! empty( $args['wpf_webhook_safe_update'] )
			&& empty( $GLOBALS['wpf_webhook_safe_import'] );

		if ( $enable_safe_import_context ) {
			$GLOBALS['wpf_webhook_safe_import'] = true;
		}

		try {
			wp_fusion()->user->pull_user_meta( $user_id );
		} finally {
			if ( $enable_safe_import_context ) {
				unset( $GLOBALS['wpf_webhook_safe_import'] );
			}
		}

		$this->maybe_complete_safe_webhook_update( $user_id, $args, 'batch meta pull' );
	}

	/**
	 * Records a user's roles and tags before a webhook-safe update, if that wasn't done when it was queued.
	 *
	 * Needed for api.php, which doesn't load users. Without the snapshot, the
	 * rollback would take away the roles that staff already had.
	 *
	 * @since 3.48.4
	 *
	 * @param int   $user_id The user ID.
	 * @param array $args    The args for the batch step.
	 * @return array The args.
	 */
	private function maybe_add_safe_webhook_snapshot( $user_id, $args ) {

		if ( empty( $args['wpf_webhook_safe_update'] ) || isset( $args['wpf_previous_roles'] ) ) {
			return $args;
		}

		$user = get_userdata( $user_id );

		if ( $user ) {
			$args['wpf_previous_roles'] = (array) $user->roles;
			$args['wpf_tags_before']    = wp_fusion()->user->get_tags( $user_id );
		}

		return $args;
	}

	/**
	 * Runs privilege rollback after an async webhook-safe update batch step.
	 *
	 * @since 3.47.14
	 *
	 * @param int    $user_id The user ID.
	 * @param array  $args    Optional safe-update snapshot args.
	 * @param string $context Log context label.
	 * @return void
	 */
	private function maybe_complete_safe_webhook_update( $user_id, $args = array(), $context = 'batch update' ) {

		if ( empty( $args['wpf_webhook_safe_update'] ) || empty( $user_id ) ) {
			return;
		}

		if ( ! class_exists( 'WPF_API' ) || ! WPF_API::instance() ) {
			return;
		}

		$tags_before    = isset( $args['wpf_tags_before'] ) ? (array) $args['wpf_tags_before'] : array();
		$previous_roles = isset( $args['wpf_previous_roles'] ) ? (array) $args['wpf_previous_roles'] : array();

		WPF_API::instance()->maybe_rollback_request_privilege(
			$user_id,
			$tags_before,
			$previous_roles,
			$context
		);
	}
}
