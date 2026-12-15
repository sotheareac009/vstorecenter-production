<?php
/**
 * Admin actions (Test connection, Register webhook, Clear log) and assets.
 */

defined( 'ABSPATH' ) || exit;

class VSC_KHQR_Admin {

	const NONCE = 'vsc_khqr_admin';

	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'front_assets' ) );
		add_filter( 'style_loader_tag', array( __CLASS__, 'style_tag' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );
		add_action( 'admin_post_vsc_khqr_slip', array( __CLASS__, 'view_slip' ) );
		foreach ( array( 'vsc_khqr_test', 'vsc_khqr_webhook', 'vsc_khqr_clear_log' ) as $a ) {
			add_action( 'wp_ajax_' . $a, array( __CLASS__, $a ) );
		}
	}

	public static function front_assets() {
		if ( function_exists( 'is_checkout_pay_page' ) && is_checkout_pay_page() ) {
			wp_enqueue_style( 'vsc-khqr-pay', VSC_KHQR_URL . 'assets/pay.css', array(), VSC_KHQR_VERSION . '.' . filemtime( VSC_KHQR_DIR . 'assets/pay.css' ) );
			wp_enqueue_script( 'vsc-khqr-pay', VSC_KHQR_URL . 'assets/pay.js', array(), VSC_KHQR_VERSION . '.' . filemtime( VSC_KHQR_DIR . 'assets/pay.js' ), true );
		}
	}

	/** WP Dark Mode rewrites every stylesheet into a dark copy; keep the pay card's own colours. */
	public static function style_tag( $tag, $handle ) {
		if ( 'vsc-khqr-pay' === $handle && false === strpos( $tag, 'wp-dark-mode-ignore' ) ) {
			$tag = str_replace( '<link ', '<link class="wp-dark-mode-ignore" ', $tag );
		}
		return $tag;
	}

	public static function admin_assets() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which screen gets assets.
		if ( 'wc-settings' !== ( $_GET['page'] ?? '' ) || VSC_KHQR_GATEWAY_ID !== sanitize_key( wp_unslash( $_GET['section'] ?? '' ) ) ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_script( 'vsc-khqr-admin', VSC_KHQR_URL . 'assets/admin.js', array( 'jquery' ), VSC_KHQR_VERSION . '.' . filemtime( VSC_KHQR_DIR . 'assets/admin.js' ), true );
		wp_localize_script(
			'vsc-khqr-admin',
			'vscKhqrAdmin',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( self::NONCE ),
			)
		);
	}

	/** Stream a private slip image to staff. */
	public static function view_slip() {
		$order_id = absint( $_GET['order'] ?? 0 );
		check_admin_referer( 'vsc_khqr_slip_' . $order_id );
		if ( ! current_user_can( 'edit_shop_orders' ) && ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to view this slip.', 'vsc-khqr' ), 403 );
		}
		$order = wc_get_order( $order_id );
		$slips = $order ? array_values( array_filter( (array) $order->get_meta( '_vsc_khqr_slips' ) ) ) : array();
		$name  = $slips[ absint( $_GET['n'] ?? 0 ) ] ?? '';
		$dir   = VSC_KHQR_Slip::private_dir();
		if ( '' === $name || is_wp_error( $dir ) || basename( $name ) !== $name || ! is_file( $dir . $name ) ) {
			wp_die( esc_html__( 'Slip not found.', 'vsc-khqr' ), 404 );
		}
		$info = @getimagesize( $dir . $name );
		nocache_headers();
		header( 'Content-Type: ' . ( $info['mime'] ?? 'application/octet-stream' ) );
		header( 'Content-Length: ' . filesize( $dir . $name ) );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $dir . $name );
		exit;
	}

	private static function guard() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'vsc-khqr' ) ), 403 );
		}
	}

	/** getMe + getChat + is our bot an admin of the group + webhook info. */
	public static function vsc_khqr_test() {
		self::guard();
		$lines = array();
		$me    = VSC_KHQR_Telegram::call( 'getMe' );
		if ( is_wp_error( $me ) ) {
			wp_send_json_error( array( 'message' => 'getMe: ' . $me->get_error_message() ) );
		}
		$lines[] = array( true, sprintf( 'Bot: @%s (id %s)', $me['username'] ?? '?', $me['id'] ?? '?' ) );

		$chat_id = (string) VSC_KHQR_Plugin::opt( 'chat_id', '' );
		if ( '' === $chat_id ) {
			$lines[] = array( false, 'Group chat id is not set.' );
		} else {
			$chat = VSC_KHQR_Telegram::call( 'getChat', array( 'chat_id' => $chat_id ) );
			if ( is_wp_error( $chat ) ) {
				$lines[] = array( false, 'getChat: ' . $chat->get_error_message() . ' (is the bot in the group?)' );
			} else {
				$lines[] = array( true, sprintf( 'Group: %s (%s)', $chat['title'] ?? '?', $chat['type'] ?? '?' ) );
				$member  = VSC_KHQR_Telegram::call( 'getChatMember', array( 'chat_id' => $chat_id, 'user_id' => (int) $me['id'] ) );
				if ( is_wp_error( $member ) ) {
					$lines[] = array( false, 'getChatMember: ' . $member->get_error_message() );
				} else {
					$st      = $member['status'] ?? '';
					$admin   = in_array( $st, array( 'administrator', 'creator' ), true );
					$lines[] = array( $admin, $admin ? 'Bot is an admin of the group.' : 'Bot is NOT an admin (status: ' . $st . '). Make it an administrator.' );
					update_option( 'vsc_khqr_bot_status', array( 'status' => sanitize_key( $st ), 'at' => time() ), false );
				}
			}
		}

		$wh = VSC_KHQR_Telegram::call( 'getWebhookInfo' );
		if ( ! is_wp_error( $wh ) ) {
			$set     = ! empty( $wh['url'] ) && $wh['url'] === VSC_KHQR_Telegram::webhook_url();
			$lines[] = array( $set, $set ? 'Webhook is registered to this site.' : 'Webhook is not registered to this site' . ( ! empty( $wh['url'] ) ? ' (it points elsewhere)' : '' ) . '.' );
			if ( ! empty( $wh['last_error_message'] ) ) {
				$lines[] = array( false, 'Telegram last delivery error: ' . $wh['last_error_message'] . ( ! empty( $wh['last_error_date'] ) ? ' (' . get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $wh['last_error_date'] ), 'Y-m-d H:i' ) . ')' : '' ) );
			}
			if ( ! empty( $wh['pending_update_count'] ) ) {
				$lines[] = array( true, 'Updates waiting: ' . (int) $wh['pending_update_count'] );
			}
		}
		$lines[] = array( true, 'Reminder: "Bot-to-Bot Communication" must be ON in BotFather\'s Mini App, or PayWay\'s messages never reach the bot.' );
		wp_send_json_success( array( 'lines' => $lines ) );
	}

	public static function vsc_khqr_webhook() {
		self::guard();
		if ( '' === (string) VSC_KHQR_Plugin::opt( 'webhook_secret', '' ) ) {
			$s                   = get_option( VSC_KHQR_Plugin::SETTINGS, array() );
			$s                   = is_array( $s ) ? $s : array();
			$s['webhook_secret'] = wp_generate_password( 48, false, false );
			update_option( VSC_KHQR_Plugin::SETTINGS, $s );
		}
		$r = VSC_KHQR_Telegram::register_webhook();
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( array( 'message' => 'setWebhook: ' . $r->get_error_message() ) );
		}
		VSC_KHQR_Log::add( 'Webhook registered', VSC_KHQR_Telegram::webhook_url() );
		wp_send_json_success( array( 'lines' => array( array( true, 'Webhook registered: ' . VSC_KHQR_Telegram::webhook_url() ) ) ) );
	}

	public static function vsc_khqr_clear_log() {
		self::guard();
		VSC_KHQR_Log::clear();
		wp_send_json_success( array( 'lines' => array( array( true, 'Log cleared. Reload to see it empty.' ) ) ) );
	}
}
