<?php
/**
 * REST routes.
 *  POST /vsc-khqr/v1/telegram                 Telegram webhook (secret header)
 *  GET  /vsc-khqr/v1/orders/{id}/status?key=   pay page poll (order key)
 *  POST /vsc-khqr/v1/orders/{id}/cancel?key=   customer cancel (order key)
 *  POST /vsc-khqr/v1/orders/{id}/slip?key=     payment slip upload (order key)
 */

defined( 'ABSPATH' ) || exit;

class VSC_KHQR_REST {

	const NS            = 'vsc-khqr/v1';
	const PAYWAY_SENDER = 'paywaybyaba_bot';

	public static function routes() {
		register_rest_route(
			self::NS,
			'/telegram',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'telegram' ),
				'permission_callback' => array( __CLASS__, 'check_secret' ),
			)
		);
		$order_args = array(
			'id'  => array( 'validate_callback' => function ( $v ) { return ctype_digit( (string) $v ); } ),
			'key' => array( 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ),
		);
		register_rest_route(
			self::NS,
			'/orders/(?P<id>\d+)/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'status' ),
				'permission_callback' => array( __CLASS__, 'check_order_key' ),
				'args'                => $order_args,
			)
		);
		register_rest_route(
			self::NS,
			'/orders/(?P<id>\d+)/cancel',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'cancel' ),
				'permission_callback' => array( __CLASS__, 'check_order_key' ),
				'args'                => $order_args,
			)
		);
		register_rest_route(
			self::NS,
			'/orders/(?P<id>\d+)/slip',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'slip' ),
				'permission_callback' => array( __CLASS__, 'check_order_key' ),
				'args'                => $order_args,
			)
		);
	}

	/* ───────────── Permissions ───────────── */

	public static function check_secret( WP_REST_Request $r ) {
		$secret = (string) VSC_KHQR_Plugin::opt( 'webhook_secret', '' );
		$given  = (string) $r->get_header( 'x_telegram_bot_api_secret_token' );
		if ( '' === $secret || '' === $given || ! hash_equals( $secret, $given ) ) {
			VSC_KHQR_Log::add( 'Webhook rejected: bad secret header' );
			return new WP_Error( 'vsc_khqr_forbidden', 'Forbidden', array( 'status' => 401 ) );
		}
		return true;
	}

	public static function check_order_key( WP_REST_Request $r ) {
		return (bool) self::order_from( $r ) ?: new WP_Error( 'vsc_khqr_not_found', 'Order not found', array( 'status' => 404 ) );
	}

	/** The order, only if the key matches and it is a KHQR order. */
	private static function order_from( WP_REST_Request $r ) {
		$order = wc_get_order( (int) $r['id'] );
		$key   = (string) $r->get_param( 'key' );
		if ( ! $order || VSC_KHQR_GATEWAY_ID !== $order->get_payment_method() || '' === $key || ! hash_equals( $order->get_order_key(), $key ) ) {
			return null;
		}
		return $order;
	}

	private static function no_cache( $data, $code = 200 ) {
		do_action( 'litespeed_control_set_nocache', 'vsc-khqr live order status' );
		$res = new WP_REST_Response( $data, $code );
		$res->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		$res->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
		return $res;
	}

	/* ───────────── Telegram webhook ───────────── */

	public static function telegram( WP_REST_Request $r ) {
		$u    = $r->get_json_params();
		$chat = (string) VSC_KHQR_Plugin::opt( 'chat_id', '' );
		// Always answer 200 to a correctly signed request, or Telegram retries it.
		$ok = function ( $what ) {
			return new WP_REST_Response( array( 'ok' => true, 'result' => $what ), 200 );
		};
		if ( ! is_array( $u ) ) {
			return $ok( 'ignored: no update' );
		}

		if ( isset( $u['my_chat_member'] ) ) {
			$m = $u['my_chat_member'];
			if ( '' !== $chat && (string) ( $m['chat']['id'] ?? '' ) === $chat ) {
				$status = sanitize_key( $m['new_chat_member']['status'] ?? '' );
				update_option( 'vsc_khqr_bot_status', array( 'status' => $status, 'at' => time() ), false );
				VSC_KHQR_Log::add( 'Bot status in group is now: ' . $status );
			}
			return $ok( 'chat member noted' );
		}

		$msg = $u['message'] ?? null;
		if ( ! is_array( $msg ) ) {
			return $ok( 'ignored: not a message' );
		}
		if ( '' === $chat || (string) ( $msg['chat']['id'] ?? '' ) !== $chat ) {
			VSC_KHQR_Log::add( 'Ignored message from another chat', array( 'chat' => $msg['chat']['id'] ?? null ) );
			return $ok( 'ignored: wrong chat' );
		}
		$from = $msg['from'] ?? array();
		if ( empty( $from['is_bot'] ) || self::PAYWAY_SENDER !== strtolower( (string) ( $from['username'] ?? '' ) ) ) {
			VSC_KHQR_Log::add( 'Ignored message from ' . sanitize_text_field( (string) ( $from['username'] ?? 'unknown' ) ) );
			return $ok( 'ignored: wrong sender' );
		}

		$text   = (string) ( $msg['text'] ?? ( $msg['caption'] ?? '' ) );
		$parsed = VSC_KHQR_Parser::parse( $text, (int) ( $msg['date'] ?? 0 ) );
		if ( ! $parsed ) {
			VSC_KHQR_Log::add( 'PayWay message not understood', $text );
			return $ok( 'ignored: not a payment' );
		}

		list( $id, $inserted ) = VSC_KHQR_DB::insert_payment( $parsed, $text );
		VSC_KHQR_Log::add( ( $inserted ? 'Stored payment ' : 'Duplicate payment ' ) . $parsed['trx_id'], $parsed );
		$result = $id ? VSC_KHQR_Matcher::match_payment( $id ) : 'none';
		return $ok( ( $inserted ? 'stored' : 'duplicate' ) . ', ' . $result );
	}

	/* ───────────── Customer routes ───────────── */

	public static function status( WP_REST_Request $r ) {
		$order = self::order_from( $r );
		VSC_KHQR_Matcher::match_order( $order );
		$order = wc_get_order( $order->get_id() ); // fresh after a possible payment
		return self::no_cache( self::state( $order ) );
	}

	public static function state( WC_Order $order ) {
		$created = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : time();
		$paid    = $order->is_paid() && '' !== (string) $order->get_meta( '_vsc_aba_trx_id' );
		$status  = $paid ? 'paid' : $order->get_status();
		if ( $order->has_status( 'on-hold' ) && $order->get_meta( '_vsc_khqr_slip_id' ) ) {
			$status = 'review';
		}
		return array(
			'status'     => $status,
			'paid'       => $paid,
			'trxId'      => $paid ? (string) $order->get_meta( '_vsc_aba_trx_id' ) : '',
			'redirect'   => ( $paid || 'review' === $status ) ? $order->get_checkout_order_received_url() : '',
			'slipNeeded' => VSC_KHQR_Matcher::slip_needed( $order ),
			'amount'     => VSC_KHQR_Plugin::format_minor( $order->get_currency(), VSC_KHQR_Plugin::order_minor( $order ) ),
			'expiresAt'  => $created + VSC_KHQR_Plugin::window(),
			'now'        => time(),
		);
	}

	public static function cancel( WP_REST_Request $r ) {
		$order = self::order_from( $r );
		// A payment may have just arrived: never cancel a paid order.
		VSC_KHQR_Matcher::match_order( $order );
		$order = wc_get_order( $order->get_id() );
		if ( $order->has_status( 'pending' ) ) {
			// Cancelling releases held stock / restocks via WooCommerce's own hooks.
			$order->update_status( 'cancelled', __( 'Cancelled by the customer on the KHQR pay page.', 'vsc-khqr' ) );
			VSC_KHQR_Log::add( 'Order ' . $order->get_id() . ' cancelled by customer' );
		}
		$state = self::state( wc_get_order( $order->get_id() ) );
		if ( 'cancelled' === $state['status'] ) {
			$state['redirect'] = wc_get_cart_url();
		}
		return self::no_cache( $state );
	}

	public static function slip( WP_REST_Request $r ) {
		$order = self::order_from( $r );
		$files = $r->get_file_params();
		$res   = VSC_KHQR_Slip::handle( $order, $files['slip'] ?? null );
		if ( is_wp_error( $res ) ) {
			return self::no_cache( array( 'error' => $res->get_error_message() ), 400 );
		}
		return self::no_cache( array_merge( self::state( wc_get_order( $order->get_id() ) ), array( 'slip' => $res ) ) );
	}
}
