<?php
/**
 * Plugin Name:       Guest Order Assigner
 * Plugin URI:        https://www.kazverse.com/plugins/guest-order-assigner
 * Description:       Automatically attaches WooCommerce guest orders to matching user accounts by billing email.
 * Version:           1.0.3.9
 * Author:            Kazmi
 * Author URI:        https://www.kazverse.com
 * Text Domain:       guest-order-assigner
 * Domain Path:       /languages
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'GOA_AUTO_CREATE_ACCOUNT_OPTION', 'goa_auto_create_account_enabled' );
define( 'GOA_FRONTEND_DEBUG_OPTION', 'goa_frontend_debug_enabled' );
define( 'GOA_DEBUG_MESSAGES_META', '_goa_frontend_debug_messages' );
define( 'GOA_ORDER_PROCESSED_META', '_goa_guest_checkout_processed' );
define( 'GOA_NEW_ACCOUNT_EMAIL_SENT_META', '_goa_new_account_email_sent' );
define( 'GOA_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Enqueue our admin CSS only on the GOA settings page.
 */
add_action( 'admin_enqueue_scripts', 'goa_enqueue_admin_assets' );
function goa_enqueue_admin_assets( $hook_suffix ) {
	$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';

	if ( 'goa_settings' === $action ) {
		wp_enqueue_style(
			'goa-admin-css',
			plugin_dir_url( __FILE__ ) . 'assets/css/goa-admin.css',
			array(),
			'1.0.3.9'
		);
	}
}

/**
 * Check whether guest checkout account creation is enabled.
 */
function goa_is_auto_create_account_enabled() {
	return '1' === get_option( GOA_AUTO_CREATE_ACCOUNT_OPTION, '0' );
}

/**
 * Check whether frontend debug messages are enabled.
 */
function goa_is_frontend_debug_enabled() {
	return '1' === get_option( GOA_FRONTEND_DEBUG_OPTION, '0' );
}

/**
 * Attach this order to $user if it's still marked as a guest.
 *
 * @param WC_Order $order Order object.
 * @param WP_User  $user  User object.
 */
function goa_attach_if_guest( $order, $user ) {
	if ( ! $order instanceof WC_Order || ! $user instanceof WP_User ) {
		return;
	}

	// Only run on guest orders.
	if ( 0 !== (int) $order->get_user_id() ) {
		return;
	}

	$email = sanitize_email( $order->get_billing_email() );
	if ( ! $email ) {
		return;
	}

	// Confirm the passed-in user matches the billing email.
	if ( strtolower( $user->user_email ) !== strtolower( $email ) ) {
		return;
	}

	$order->set_customer_id( $user->ID );
	$order->save();
}

/**
 * Back-fill all past guest orders sharing this user’s billing email.
 *
 * @param WP_User $user User object.
 */
function goa_backfill_guest_orders( $user ) {
	if ( ! $user instanceof WP_User ) {
		return;
	}

	if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_orders' ) ) {
		return;
	}

	$email = sanitize_email( $user->user_email );
	if ( ! $email ) {
		return;
	}

	$orders = wc_get_orders(
		array(
			'limit'         => -1,
			'status'        => array_keys( wc_get_order_statuses() ),
			'billing_email' => $email,
		)
	);

	foreach ( $orders as $order ) {
		if ( $order instanceof WC_Order ) {
			goa_attach_if_guest( $order, $user );
		}
	}
}

/**
 * Store a debug message on the order for frontend display.
 *
 * @param WC_Order $order   Order object.
 * @param string   $message Debug message.
 * @param string   $type    Message type.
 */
function goa_add_order_debug_message( $order, $message, $type = 'notice' ) {
	if ( ! $order instanceof WC_Order || ! goa_is_frontend_debug_enabled() ) {
		return;
	}

	$messages = $order->get_meta( GOA_DEBUG_MESSAGES_META, true );
	$messages = is_array( $messages ) ? $messages : array();

	$messages[] = array(
		'type'    => ( 'error' === $type ) ? 'error' : 'notice',
		'message' => wp_strip_all_tags( (string) $message ),
	);

	$order->update_meta_data( GOA_DEBUG_MESSAGES_META, $messages );
	$order->save();
}

/**
 * Get sanitized debug messages for an order.
 *
 * @param WC_Order $order Order object.
 * @return array
 */
function goa_get_order_debug_messages( $order ) {
	if ( ! $order instanceof WC_Order ) {
		return array();
	}

	$messages = $order->get_meta( GOA_DEBUG_MESSAGES_META, true );

	if ( ! is_array( $messages ) ) {
		return array();
	}

	$clean = array();

	foreach ( $messages as $message ) {
		if ( ! is_array( $message ) ) {
			continue;
		}

		$text = isset( $message['message'] ) ? wp_strip_all_tags( (string) $message['message'] ) : '';
		if ( '' === $text ) {
			continue;
		}

		$clean[] = array(
			'type'    => ( isset( $message['type'] ) && 'error' === $message['type'] ) ? 'error' : 'notice',
			'message' => $text,
		);
	}

	return $clean;
}

/**
 * Process guest order after classic checkout.
 */
add_action( 'woocommerce_checkout_order_processed', 'goa_process_guest_order_after_classic_checkout', 20, 3 );
function goa_process_guest_order_after_classic_checkout( $order_id, $posted_data, $order ) {
	if ( $order instanceof WC_Order ) {
		goa_process_guest_order_after_checkout( $order, 'classic' );
		return;
	}

	if ( function_exists( 'wc_get_order' ) ) {
		$order = wc_get_order( $order_id );

		if ( $order instanceof WC_Order ) {
			goa_process_guest_order_after_checkout( $order, 'classic' );
		}
	}
}

/**
 * Process guest order after block-based / Store API checkout.
 */
add_action( 'woocommerce_store_api_checkout_order_processed', 'goa_process_guest_order_after_blocks_checkout', 20, 1 );
function goa_process_guest_order_after_blocks_checkout( $order ) {
	if ( $order instanceof WC_Order ) {
		goa_process_guest_order_after_checkout( $order, 'blocks' );
	}
}

/**
 * Shared guest order handling for classic and block checkout.
 *
 * @param WC_Order $order   Order object.
 * @param string   $context Checkout context.
 */
function goa_process_guest_order_after_checkout( $order, $context = 'unknown' ) {
	if ( ! $order instanceof WC_Order ) {
		return;
	}

	if ( 'yes' === $order->get_meta( GOA_ORDER_PROCESSED_META, true ) ) {
		return;
	}

	goa_add_order_debug_message(
		$order,
		sprintf(
			/* translators: %s: checkout context */
			__( 'Processing guest order in the %s checkout flow.', 'guest-order-assigner' ),
			$context
		)
	);

	// If the order is already assigned, there is nothing to do.
	if ( 0 !== (int) $order->get_user_id() ) {
		goa_add_order_debug_message( $order, __( 'Order already belongs to a user account. No guest handling required.', 'guest-order-assigner' ) );
		$order->update_meta_data( GOA_ORDER_PROCESSED_META, 'yes' );
		$order->save();
		return;
	}

	$billing_email = sanitize_email( $order->get_billing_email() );
	if ( ! $billing_email ) {
		goa_add_order_debug_message( $order, __( 'Account creation skipped: billing email is missing.', 'guest-order-assigner' ), 'error' );
		$order->update_meta_data( GOA_ORDER_PROCESSED_META, 'yes' );
		$order->save();
		return;
	}

	$user = get_user_by( 'email', $billing_email );

	// Existing account: just assign the order.
	if ( $user instanceof WP_User ) {
		goa_attach_if_guest( $order, $user );

		goa_add_order_debug_message(
			$order,
			sprintf(
				/* translators: %d: user ID */
				__( 'Existing user found. Order assigned to user ID %d.', 'guest-order-assigner' ),
				$user->ID
			)
		);

		$order->update_meta_data( GOA_ORDER_PROCESSED_META, 'yes' );
		$order->save();
		return;
	}

	// No user exists and auto-create is disabled.
	if ( ! goa_is_auto_create_account_enabled() ) {
		goa_add_order_debug_message( $order, __( 'No matching user found and automatic account creation is disabled.', 'guest-order-assigner' ) );
		$order->update_meta_data( GOA_ORDER_PROCESSED_META, 'yes' );
		$order->save();
		return;
	}

	// Create a new customer account.
	$user = goa_create_customer_for_guest_order( $order );

	if ( ! $user instanceof WP_User ) {
		$order->update_meta_data( GOA_ORDER_PROCESSED_META, 'yes' );
		$order->save();
		return;
	}

	goa_attach_if_guest( $order, $user );

	goa_add_order_debug_message(
		$order,
		sprintf(
			/* translators: %d: user ID */
			__( 'New customer account created and order assigned to user ID %d.', 'guest-order-assigner' ),
			$user->ID
		)
	);

	$order->update_meta_data( GOA_ORDER_PROCESSED_META, 'yes' );
	$order->save();
}

/**
 * Create a WooCommerce customer account from a guest order.
 *
 * Uses an empty password so WooCommerce generates one. We then trigger the
 * standard WooCommerce new account email with password_generated = true.
 *
 * @param WC_Order $order Order object.
 * @return WP_User|false
 */
function goa_create_customer_for_guest_order( $order ) {
	if ( ! $order instanceof WC_Order ) {
		return false;
	}

	if ( ! function_exists( 'wc_create_new_customer' ) ) {
		goa_add_order_debug_message( $order, __( 'Account creation failed: WooCommerce customer creation function is unavailable.', 'guest-order-assigner' ), 'error' );
		return false;
	}

	$email = sanitize_email( $order->get_billing_email() );
	if ( ! $email ) {
		goa_add_order_debug_message( $order, __( 'Account creation failed: billing email is missing.', 'guest-order-assigner' ), 'error' );
		return false;
	}

	$existing_user = get_user_by( 'email', $email );
	if ( $existing_user instanceof WP_User ) {
		goa_add_order_debug_message( $order, __( 'Account creation skipped: a user with this billing email already exists.', 'guest-order-assigner' ) );
		return $existing_user;
	}

	$new_customer_data = array(
		'first_name' => sanitize_text_field( (string) $order->get_billing_first_name() ),
		'last_name'  => sanitize_text_field( (string) $order->get_billing_last_name() ),
	);

	if ( function_exists( 'wc_create_new_customer_username' ) ) {
		$username = wc_create_new_customer_username( $email, $new_customer_data );
	} else {
		$email_parts = explode( '@', $email );
		$username    = sanitize_user( $email_parts[0], true );

		if ( ! $username ) {
			$username = 'customer';
		}

		$base_username = $username;
		$suffix        = 1;

		while ( username_exists( $username ) ) {
			$username = $base_username . $suffix;
			$suffix++;
		}
	}

	$customer_id = wc_create_new_customer(
		$email,
		$username,
		'',
		$new_customer_data
	);

	if ( is_wp_error( $customer_id ) ) {
		// Safe fallback for race conditions.
		$raced_user = get_user_by( 'email', $email );
		if ( $raced_user instanceof WP_User ) {
			goa_add_order_debug_message( $order, __( 'A matching user was created by another process. Using the existing account.', 'guest-order-assigner' ) );
			return $raced_user;
		}

		goa_add_order_debug_message(
			$order,
			sprintf(
				/* translators: %s: error message */
				__( 'Account creation failed: %s', 'guest-order-assigner' ),
				$customer_id->get_error_message()
			),
			'error'
		);

		return false;
	}

	$user = get_user_by( 'ID', $customer_id );

	if ( ! $user instanceof WP_User ) {
		goa_add_order_debug_message( $order, __( 'Account creation failed: the new user could not be loaded.', 'guest-order-assigner' ), 'error' );
		return false;
	}

	goa_add_order_debug_message(
		$order,
		sprintf(
			/* translators: %d: customer ID */
			__( 'Customer account created successfully. User ID: %d.', 'guest-order-assigner' ),
			$customer_id
		)
	);

	goa_send_new_account_email( $customer_id, $order );

	return $user;
}

/**
 * Trigger WooCommerce's standard new-account email once.
 *
 * @param int      $customer_id Customer ID.
 * @param WC_Order $order       Order object.
 * @return bool
 */
function goa_send_new_account_email( $customer_id, $order ) {
	if ( ! $order instanceof WC_Order ) {
		return false;
	}

	if ( 'yes' === $order->get_meta( GOA_NEW_ACCOUNT_EMAIL_SENT_META, true ) ) {
		goa_add_order_debug_message( $order, __( 'New account email was already triggered for this order, so it was not sent again.', 'guest-order-assigner' ) );
		return true;
	}

	if ( ! function_exists( 'WC' ) || ! WC() ) {
		goa_add_order_debug_message( $order, __( 'New account email failed: WooCommerce mailer is unavailable.', 'guest-order-assigner' ), 'error' );
		return false;
	}

	$mailer = WC()->mailer();
	$emails = ( is_object( $mailer ) && method_exists( $mailer, 'get_emails' ) ) ? $mailer->get_emails() : array();
	$email  = isset( $emails['WC_Email_Customer_New_Account'] ) ? $emails['WC_Email_Customer_New_Account'] : null;

	if ( ! is_object( $email ) || ! method_exists( $email, 'trigger' ) ) {
		goa_add_order_debug_message( $order, __( 'New account email failed: WooCommerce new account email class was not found.', 'guest-order-assigner' ), 'error' );
		return false;
	}

	if ( method_exists( $email, 'is_enabled' ) && ! $email->is_enabled() ) {
		goa_add_order_debug_message( $order, __( 'New account email was not sent because it is disabled in WooCommerce email settings.', 'guest-order-assigner' ), 'error' );
		return false;
	}

	$sent = null;

	$capture_email_result = function ( $return, $email_id ) use ( &$sent ) {
		if ( 'customer_new_account' === $email_id ) {
			$sent = (bool) $return;
		}
	};

	add_action( 'woocommerce_email_sent', $capture_email_result, 10, 2 );

	/*
	 * Trigger WooCommerce's normal new-customer notification flow.
	 * Third argument MUST be true so the email template includes the password setup link.
	 */
	do_action(
		'woocommerce_created_customer_notification',
		$customer_id,
		array(
			'user_pass' => '',
		),
		true
	);

	remove_action( 'woocommerce_email_sent', $capture_email_result, 10 );

	if ( true === $sent ) {
		$order->update_meta_data( GOA_NEW_ACCOUNT_EMAIL_SENT_META, 'yes' );
		$order->save();

		goa_add_order_debug_message( $order, __( 'WooCommerce new account email was sent with a password setup link.', 'guest-order-assigner' ) );

		return true;
	}

	if ( false === $sent ) {
		goa_add_order_debug_message( $order, __( 'WooCommerce new account email was triggered, but wp_mail returned false.', 'guest-order-assigner' ), 'error' );
		return false;
	}

	goa_add_order_debug_message( $order, __( 'WooCommerce new account email notification ran, but no email send result was captured.', 'guest-order-assigner' ), 'error' );
	return false;
}

/**
 * Show debug messages on classic thank-you pages.
 */
add_action( 'woocommerce_thankyou', 'goa_display_frontend_debug_messages', 5 );
function goa_display_frontend_debug_messages( $order_id ) {
	if ( ! goa_is_frontend_debug_enabled() || ! function_exists( 'wc_get_order' ) ) {
		return;
	}

	$order = wc_get_order( $order_id );
	if ( ! $order instanceof WC_Order ) {
		return;
	}

	$messages = goa_get_order_debug_messages( $order );
	if ( empty( $messages ) ) {
		return;
	}

	echo '<div id="goa-frontend-debug" class="woocommerce-info goa-frontend-debug" data-goa-debug-output="1">';
	echo '<strong>' . esc_html__( 'Guest Order Assigner debug:', 'guest-order-assigner' ) . '</strong>';
	echo '<ul style="margin:8px 0 0 18px;padding:0;">';

	foreach ( $messages as $message ) {
		$prefix = ( 'error' === $message['type'] ) ? __( 'Error: ', 'guest-order-assigner' ) : '';
		echo '<li>' . esc_html( $prefix . $message['message'] ) . '</li>';
	}

	echo '</ul>';
	echo '</div>';
}

/**
 * Get the current order on the order-received page.
 *
 * Works for classic and block-based confirmation pages.
 *
 * @return WC_Order|false
 */
function goa_get_order_received_page_order() {
	if ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() || ! function_exists( 'wc_get_order' ) ) {
		return false;
	}

	$order_id = absint( get_query_var( 'order-received' ) );

	if ( ! $order_id && isset( $_GET['order-received'] ) ) {
		$order_id = absint( wp_unslash( $_GET['order-received'] ) );
	}

	if ( ! $order_id ) {
		return false;
	}

	$order = wc_get_order( $order_id );

	if ( ! $order instanceof WC_Order ) {
		return false;
	}

	if ( isset( $_GET['key'] ) ) {
		$order_key = wc_clean( wp_unslash( $_GET['key'] ) );

		if ( $order_key && $order->get_order_key() !== $order_key ) {
			return false;
		}
	}

	return $order;
}

/**
 * Output universal frontend debug JS.
 *
 * - Logs messages to browser console.
 * - Injects a visible debug box on block-based confirmation pages.
 * - Does nothing if classic PHP output already rendered the box.
 */
add_action( 'wp_footer', 'goa_output_order_received_debug_script', 99 );
function goa_output_order_received_debug_script() {
	if ( ! goa_is_frontend_debug_enabled() ) {
		return;
	}

	$order = goa_get_order_received_page_order();
	if ( ! $order instanceof WC_Order ) {
		return;
	}

	$messages = goa_get_order_debug_messages( $order );
	if ( empty( $messages ) ) {
		return;
	}

	$messages_json = wp_json_encode( $messages );
	if ( false === $messages_json ) {
		return;
	}
	?>
	<script>
	(function() {
		var messages = <?php echo $messages_json; ?>;
		if (!Array.isArray(messages) || !messages.length) {
			return;
		}

		if (window.console && typeof console.groupCollapsed === 'function') {
			console.groupCollapsed('Guest Order Assigner debug');
			messages.forEach(function(item) {
				var text = ((item && item.type === 'error') ? 'Error: ' : '') + ((item && item.message) ? item.message : '');
				if (item && item.type === 'error' && typeof console.error === 'function') {
					console.error(text);
				} else if (typeof console.log === 'function') {
					console.log(text);
				}
			});
			console.groupEnd();
		}

		function injectDebugBox() {
			if (document.getElementById('goa-frontend-debug')) {
				return;
			}

			var wrapper = document.createElement('div');
			wrapper.id = 'goa-frontend-debug';
			wrapper.className = 'woocommerce-info goa-frontend-debug';
			wrapper.setAttribute('data-goa-debug-output', '1');

			var heading = document.createElement('strong');
			heading.textContent = 'Guest Order Assigner debug:';
			wrapper.appendChild(heading);

			var list = document.createElement('ul');
			list.style.margin = '8px 0 0 18px';
			list.style.padding = '0';

			messages.forEach(function(item) {
				var li = document.createElement('li');
				var prefix = (item && item.type === 'error') ? 'Error: ' : '';
				li.textContent = prefix + ((item && item.message) ? item.message : '');
				list.appendChild(li);
			});

			wrapper.appendChild(list);

			var target =
				document.querySelector('.wp-block-woocommerce-order-confirmation-status') ||
				document.querySelector('.wp-block-woocommerce-order-confirmation-summary') ||
				document.querySelector('.woocommerce-order') ||
				document.querySelector('main .wp-block-post-content') ||
				document.querySelector('main');

			if (target && target.parentNode) {
				target.parentNode.insertBefore(wrapper, target.nextSibling);
			} else if (document.body) {
				document.body.appendChild(wrapper);
			}
		}

		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', injectDebugBox);
		} else {
			injectDebugBox();
		}
	})();
	</script>
	<?php
}

/**
 * Back-fill as soon as an account is created.
 */
add_action( 'woocommerce_created_customer', 'goa_backfill_on_created_customer', 20, 1 );
function goa_backfill_on_created_customer( $customer_id ) {
	$user = get_user_by( 'ID', $customer_id );

	if ( $user instanceof WP_User ) {
		goa_backfill_guest_orders( $user );
	}
}

/**
 * Back-fill on user login as well.
 */
add_action( 'wp_login', 'goa_backfill_on_login', 20, 2 );
function goa_backfill_on_login( $login, $user ) {
	if ( $user instanceof WP_User ) {
		goa_backfill_guest_orders( $user );
	}
}

/**
 * On activation, backfill every existing guest order in WooCommerce.
 */
function goa_run_on_activation() {
	if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_orders' ) ) {
		return;
	}

	if ( class_exists( 'ActionScheduler' ) ) {
		as_schedule_single_action( time(), 'goa_process_guest_orders_batch', array( 'offset' => 0 ) );
	} else {
		goa_process_guest_orders_batch( 0 );
	}
}
register_activation_hook( __FILE__, 'goa_run_on_activation' );

/**
 * Batch process guest orders.
 *
 * @param int $offset Offset.
 */
function goa_process_guest_orders_batch( $offset = 0 ) {
	$batch_size = 50;

	$orders = wc_get_orders(
		array(
			'limit'    => $batch_size,
			'offset'   => $offset,
			'status'   => array_keys( wc_get_order_statuses() ),
			'customer' => 0,
		)
	);

	foreach ( $orders as $order ) {
		if ( ! $order instanceof WC_Order ) {
			continue;
		}

		$email = sanitize_email( $order->get_billing_email() );
		if ( ! $email ) {
			continue;
		}

		$user = get_user_by( 'email', $email );
		if ( $user instanceof WP_User ) {
			goa_attach_if_guest( $order, $user );
		}
	}

	if ( count( $orders ) === $batch_size ) {
		if ( class_exists( 'ActionScheduler' ) ) {
			as_schedule_single_action( time() + 5, 'goa_process_guest_orders_batch', array( 'offset' => $offset + $batch_size ) );
		} else {
			goa_process_guest_orders_batch( $offset + $batch_size );
		}
	}
}
add_action( 'goa_process_guest_orders_batch', 'goa_process_guest_orders_batch', 10, 1 );

/**
 * Add “Settings” link to plugin row meta.
 */
add_filter( 'plugin_row_meta', 'goa_plugin_row_meta', 10, 2 );
function goa_plugin_row_meta( $links, $file ) {
	if ( plugin_basename( __FILE__ ) === $file ) {
		$url     = admin_url( 'admin.php?action=goa_settings' );
		$links[] = sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url( $url ),
			esc_html__( 'Settings', 'guest-order-assigner' )
		);
	}

	return $links;
}

/**
 * Render settings page via admin action.
 */
add_action( 'admin_action_goa_settings', 'goa_render_settings_page' );
function goa_render_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'guest-order-assigner' ) );
	}

	require_once ABSPATH . 'wp-admin/admin-header.php';

	settings_errors( 'goa_status' );

	if ( isset( $_GET['settings-updated'] ) ) {
		?>
		<div class="notice notice-success is-dismissible">
			<p><?php esc_html_e( 'Guest Order Assigner settings saved.', 'guest-order-assigner' ); ?></p>
		</div>
		<?php
	}
	?>

	<div class="wrap">
		<h1 style="display: none;"><?php esc_html_e( 'Guest Order Assigner Settings', 'guest-order-assigner' ); ?></h1>

		<div class="goa-settings-container">
			<div class="goa-admin-header">
				<div class="goa-header">
					<h1><?php esc_html_e( 'Guest Order Assigner', 'guest-order-assigner' ); ?></h1>
					<p class="subtitle"><?php esc_html_e( 'Streamline your WooCommerce order management', 'guest-order-assigner' ); ?></p>
				</div>
			</div>

			<div class="goa-content">
				<div class="goa-status-card">
					<div class="goa-status-icon">✓</div>
					<div class="goa-status-text">
						<h3><?php esc_html_e( 'Plugin Active & Working', 'guest-order-assigner' ); ?></h3>
						<p>
							<?php esc_html_e( 'Since ', 'guest-order-assigner' ); ?>
							<span class="plugin-name"><?php esc_html_e( 'Guest Order Assigner', 'guest-order-assigner' ); ?></span>
							<?php esc_html_e( ' is already active. All existing guest orders have already been attached to their matching user accounts, and any future guest checkouts will continue to be automatically linked based on billing email.', 'guest-order-assigner' ); ?>
						</p>
					</div>
				</div>

				<?php if ( get_option( 'goa_promo_notice_dismissed' ) !== '1' ) : ?>
					<div class="goa-promo-card">
						<div class="goa-promo-icon">🚀</div>
						<div class="goa-promo-text">
							<h3><?php esc_html_e( 'Need Custom Development?', 'guest-order-assigner' ); ?></h3>
							<p>
								<?php esc_html_e( 'Hire expert WordPress designers and developers from ', 'guest-order-assigner' ); ?>
								<a href="https://www.kazverse.com" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Kazverse', 'guest-order-assigner' ); ?></a>
								<?php esc_html_e( ' for your next project.', 'guest-order-assigner' ); ?>
							</p>
						</div>
					</div>
				<?php endif; ?>

				<div class="goa-settings-card">
					<h3><?php esc_html_e( 'Guest Account Creation', 'guest-order-assigner' ); ?></h3>
					<p><?php esc_html_e( 'Choose whether Guest Order Assigner should create a customer account when a guest places an order with an email address that does not already belong to a user.', 'guest-order-assigner' ); ?></p>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'goa_save_settings', 'goa_settings_nonce' ); ?>
						<input type="hidden" name="action" value="goa_save_settings" />

						<label class="goa-toggle-row">
							<input
								type="checkbox"
								name="<?php echo esc_attr( GOA_AUTO_CREATE_ACCOUNT_OPTION ); ?>"
								value="1"
								<?php checked( goa_is_auto_create_account_enabled() ); ?>
							/>
							<span>
								<strong><?php esc_html_e( 'Automatically create customer accounts for guest orders', 'guest-order-assigner' ); ?></strong>
								<small><?php esc_html_e( 'Customers will receive the standard WooCommerce account email so they can set their password.', 'guest-order-assigner' ); ?></small>
							</span>
						</label>

						<label class="goa-toggle-row">
							<input
								type="checkbox"
								name="<?php echo esc_attr( GOA_FRONTEND_DEBUG_OPTION ); ?>"
								value="1"
								<?php checked( goa_is_frontend_debug_enabled() ); ?>
							/>
							<span>
								<strong><?php esc_html_e( 'Show account creation debug messages on the frontend', 'guest-order-assigner' ); ?></strong>
								<small><?php esc_html_e( 'Use this only while testing. Debug messages will appear on the order received page.', 'guest-order-assigner' ); ?></small>
							</span>
						</label>

						<?php submit_button( __( 'Save Settings', 'guest-order-assigner' ), 'primary', 'submit', false ); ?>
					</form>
				</div>

				<div class="goa-features-grid">
					<div class="goa-feature-card">
						<div class="goa-feature-icon">🔄</div>
						<h4><?php esc_html_e( 'Automatic Order Assignment', 'guest-order-assigner' ); ?></h4>
						<p><?php esc_html_e( 'Seamlessly connects guest orders to customer accounts when they register or login, based on matching email addresses.', 'guest-order-assigner' ); ?></p>
					</div>

					<div class="goa-feature-card">
						<div class="goa-feature-icon">📋</div>
						<h4><?php esc_html_e( 'Historical Order Recovery', 'guest-order-assigner' ); ?></h4>
						<p><?php esc_html_e( 'Automatically back-fills historic guest orders when customers create accounts, ensuring complete order history.', 'guest-order-assigner' ); ?></p>
					</div>

					<div class="goa-feature-card">
						<div class="goa-feature-icon">⚡</div>
						<h4><?php esc_html_e( 'Real-time Processing', 'guest-order-assigner' ); ?></h4>
						<p><?php esc_html_e( 'Orders are processed and assigned instantly without any manual intervention or delays.', 'guest-order-assigner' ); ?></p>
					</div>

					<div class="goa-feature-card">
						<div class="goa-feature-icon">🛡️</div>
						<h4><?php esc_html_e( 'Secure & Reliable', 'guest-order-assigner' ); ?></h4>
						<p><?php esc_html_e( 'Built with WordPress and WooCommerce best practices, ensuring data integrity and security.', 'guest-order-assigner' ); ?></p>
					</div>
				</div>
			</div>
		</div>
	</div>

	<?php
	require_once ABSPATH . 'wp-admin/admin-footer.php';
	exit;
}

/**
 * Save GOA settings.
 */
add_action( 'admin_post_goa_save_settings', 'goa_save_settings' );
function goa_save_settings() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'guest-order-assigner' ) );
	}

	check_admin_referer( 'goa_save_settings', 'goa_settings_nonce' );

	update_option(
		GOA_AUTO_CREATE_ACCOUNT_OPTION,
		isset( $_POST[ GOA_AUTO_CREATE_ACCOUNT_OPTION ] ) ? '1' : '0'
	);

	update_option(
		GOA_FRONTEND_DEBUG_OPTION,
		isset( $_POST[ GOA_FRONTEND_DEBUG_OPTION ] ) ? '1' : '0'
	);

	wp_safe_redirect( admin_url( 'admin.php?action=goa_settings&settings-updated=1' ) );
	exit;
}

/**
 * Register settings page under Settings.
 */
add_action( 'admin_menu', 'goa_register_settings_page' );
function goa_register_settings_page() {
	$settings_action_url = admin_url( 'admin.php?action=goa_settings' );

	add_options_page(
		__( 'Guest Order Assigner Settings', 'guest-order-assigner' ),
		__( 'Guest Order Assigner Settings', 'guest-order-assigner' ),
		'manage_options',
		$settings_action_url
	);
}

/**
 * Enqueue deactivation feedback scripts and styles.
 */
add_action( 'admin_enqueue_scripts', 'goa_enqueue_deactivation_assets' );
function goa_enqueue_deactivation_assets( $hook ) {
	$screen = get_current_screen();
	if ( ! $screen ) {
		return;
	}

	if ( ! in_array( $screen->id, array( 'dashboard', 'plugins', 'toplevel_page_woocommerce' ), true ) ) {
		return;
	}

	wp_enqueue_script(
		'goa-deactivation-js',
		plugin_dir_url( __FILE__ ) . 'assets/js/goa-deactivation.js',
		array( 'jquery' ),
		'1.0.3.9',
		true
	);

	wp_localize_script(
		'goa-deactivation-js',
		'goaDeactivation',
		array(
			'nonce'             => wp_create_nonce( 'goa_deactivation_feedback' ),
			'deactivationNonce' => wp_create_nonce( 'goa_promo_dismiss' ),
			'goaPromo'          => array(
				'promoNonce'    => wp_create_nonce( 'goa_promo_dismiss' ),
				'dismissAction' => 'goa_dismiss_promo_notice',
				'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
			),
			'pluginSlug'        => GOA_PLUGIN_BASENAME,
			'feedbackUrl'       => admin_url( 'admin-ajax.php' ),
			'action'            => 'goa_deactivation_feedback',
		)
	);

	wp_enqueue_style(
		'goa-deactivation-css',
		plugin_dir_url( __FILE__ ) . 'assets/css/goa-deactivation.css',
		array(),
		'1.0.3.9'
	);
}

/**
 * Handle deactivation feedback via AJAX.
 */
add_action( 'wp_ajax_goa_deactivation_feedback', 'goa_handle_deactivation_feedback' );
function goa_handle_deactivation_feedback() {
	check_ajax_referer( 'goa_deactivation_feedback', 'nonce' );

	if ( ! current_user_can( 'deactivate_plugin', GOA_PLUGIN_BASENAME ) ) {
		wp_send_json_error( null, 403 );
	}

	$reason  = isset( $_POST['reason'] ) && is_string( $_POST['reason'] ) ? sanitize_key( wp_unslash( $_POST['reason'] ) ) : '';
	$details = isset( $_POST['details'] ) && is_string( $_POST['details'] ) ? sanitize_textarea_field( wp_unslash( $_POST['details'] ) ) : '';
	if ( ! in_array( $reason, array( 'temporary', 'not-working', 'found-better', 'missing-feature', 'other' ), true ) || ( 'other' === $reason && '' === trim( $details ) ) ) {
		wp_send_json_error( null, 400 );
	}

	$plugin_data = get_file_data( __FILE__, array( 'version' => 'Version' ) );
	$site_email  = sanitize_email( get_option( 'admin_email', '' ) );
	$user_email  = sanitize_email( wp_get_current_user()->user_email );
	$message     = sprintf(
		"Reason: %s\nDetails: %s\nSite URL: %s\nPlugin version: %s\nSite admin email: %s\nDeactivating user email: %s",
		$reason,
		$details,
		home_url(),
		$plugin_data['version'],
		$site_email,
		$user_email
	);

	// Let the site's mail configuration choose its deliverable From address.
	wp_mail( 'contact@kazverse.com', 'Guest Order Assigner Deactivation Feedback', $message );

	wp_send_json_success();
}

/**
 * Set option on activation to show promo notice.
 */
function goa_set_promo_notice_on_activation() {
	if ( false === get_option( 'goa_promo_notice_dismissed', false ) ) {
		add_option( 'goa_promo_notice_dismissed', '0' );
	}
}
register_activation_hook( __FILE__, 'goa_set_promo_notice_on_activation' );

/**
 * Reset promo notice on deactivation.
 */
register_deactivation_hook( __FILE__, 'goa_reset_promo_notice' );
function goa_reset_promo_notice() {
	update_option( 'goa_promo_notice_dismissed', '0' );
}

/**
 * Display dismissible admin promo notice.
 */
add_action( 'admin_notices', 'goa_display_promo_notice' );
function goa_display_promo_notice() {
	if ( '0' !== get_option( 'goa_promo_notice_dismissed' ) ) {
		return;
	}

	$screen = get_current_screen();
	if ( ! $screen ) {
		return;
	}

	if ( ! in_array( $screen->id, array( 'dashboard', 'plugins', 'toplevel_page_woocommerce' ), true ) ) {
		return;
	}
	?>
	<div class="notice notice-info is-dismissible goa-promo-notice">
		<p>
			<?php esc_html_e( 'Need custom WordPress development? Hire expert designers and developers from ', 'guest-order-assigner' ); ?>
			<a href="https://www.kazverse.com" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Kazverse', 'guest-order-assigner' ); ?></a>.
		</p>
	</div>
	<?php
}

/**
 * AJAX handler to dismiss promo notice.
 */
add_action( 'wp_ajax_goa_dismiss_promo_notice', 'goa_dismiss_promo_notice' );
function goa_dismiss_promo_notice() {
	check_ajax_referer( 'goa_promo_dismiss', 'nonce' );
	update_option( 'goa_promo_notice_dismissed', '1' );
	wp_send_json_success();
}
