<?php
/**
 * Shared helpers and WordPress/WooCommerce wiring.
 */

defined( 'ABSPATH' ) || exit;

class VSC_KHQR_Plugin {

	const SETTINGS   = 'woocommerce_vsc_khqr_settings';
	const EMV_OPTION = 'vsc_khqr_static_emv';

	public static function init() {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			return; // WooCommerce not active: do nothing.
		}
		require_once VSC_KHQR_DIR . 'includes/class-gateway.php';

		add_filter( 'woocommerce_payment_gateways', array( __CLASS__, 'register_gateway' ) );
		add_action( 'rest_api_init', array( 'VSC_KHQR_REST', 'routes' ) );
		add_action( 'woocommerce_thankyou_' . VSC_KHQR_GATEWAY_ID, array( __CLASS__, 'thankyou' ), 5 );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( __CLASS__, 'admin_order_box' ) );
		VSC_KHQR_Admin::init();
	}

	public static function register_gateway( $gateways ) {
		$gateways[] = 'VSC_KHQR_Gateway';
		return $gateways;
	}

	/** Read a gateway setting without instantiating the gateway. */
	public static function opt( $key, $default = '' ) {
		$s = get_option( self::SETTINGS, array() );
		return ( is_array( $s ) && isset( $s[ $key ] ) && '' !== $s[ $key ] ) ? $s[ $key ] : $default;
	}

	/** Payment window in seconds. */
	public static function window() {
		$min = (int) self::opt( 'window', 30 );
		return max( 5, min( 240, $min ) ) * MINUTE_IN_SECONDS;
	}

	/** Order total in minor units: cents, or riel x 100. Integer maths only. */
	public static function order_minor( WC_Order $order ) {
		$total = number_format( (float) $order->get_total(), 2, '.', '' );
		list( $whole, $frac ) = explode( '.', $total );
		if ( 'KHR' === $order->get_currency() ) {
			return (int) round( (float) $total ) * 100;
		}
		return (int) $whole * 100 + (int) $frac;
	}

	public static function format_minor( $currency, $minor ) {
		if ( 'KHR' === $currency ) {
			return '៛' . number_format( intdiv( (int) $minor, 100 ) );
		}
		return '$' . number_format( $minor / 100, 2 );
	}

	/** The shop's decoded static KHQR, or '' if none is set. */
	public static function static_emv() {
		$o = get_option( self::EMV_OPTION, array() );
		return is_array( $o ) && ! empty( $o['emv'] ) ? (string) $o['emv'] : '';
	}

	/**
	 * The KHQR string for an order. Built once and stored on the order, so a
	 * reload shows the same QR.
	 *
	 * @return string|WP_Error
	 */
	public static function order_emv( WC_Order $order ) {
		$saved = (string) $order->get_meta( '_vsc_khqr_emv' );
		if ( '' !== $saved ) {
			return $saved;
		}
		$static = self::static_emv();
		if ( '' === $static ) {
			return new WP_Error( 'vsc_khqr_no_qr', 'The shop payment QR has not been uploaded.' );
		}
		$created = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : time();
		try {
			$emv = VSC_KHQR_EMV::rewrite( $static, $order->get_currency(), self::order_minor( $order ), $created, $created + self::window() );
		} catch ( Throwable $e ) {
			VSC_KHQR_Log::add( 'QR build failed for order ' . $order->get_id(), $e->getMessage() );
			return new WP_Error( 'vsc_khqr_build', $e->getMessage() );
		}
		$order->update_meta_data( '_vsc_khqr_emv', $emv );
		$order->save();
		return $emv;
	}

	/** Order-received page: "Payment received" + ABA Trx. ID. */
	public static function thankyou( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$trx = (string) $order->get_meta( '_vsc_aba_trx_id' );
		if ( $order->is_paid() && '' !== $trx ) {
			echo '<div class="vsc-khqr-received" style="border:1px solid #bbf7d0;background:#f0fdf4;border-radius:14px;padding:16px 18px;margin:0 0 20px;">';
			echo '<strong style="display:block;font-size:17px;color:#15803d;">&#10003; ' . esc_html__( 'Payment received', 'vsc-khqr' ) . '</strong>';
			echo '<span style="font-size:14px;color:#334155;">' . esc_html__( 'ABA Trx. ID:', 'vsc-khqr' ) . ' <code>' . esc_html( $trx ) . '</code></span>';
			echo '</div>';
		} elseif ( $order->has_status( 'on-hold' ) && $order->get_meta( '_vsc_khqr_slip_id' ) ) {
			echo '<div class="vsc-khqr-received" style="border:1px solid #fde68a;background:#fffbeb;border-radius:14px;padding:16px 18px;margin:0 0 20px;">';
			echo '<strong style="display:block;font-size:16px;color:#92400e;">' . esc_html__( 'Payment slip received', 'vsc-khqr' ) . '</strong>';
			echo '<span style="font-size:14px;color:#334155;">' . esc_html__( 'We will confirm your payment shortly.', 'vsc-khqr' ) . '</span>';
			echo '</div>';
		}
	}

	/** Admin order screen: payment details. */
	public static function admin_order_box( $order ) {
		if ( ! $order instanceof WC_Order || VSC_KHQR_GATEWAY_ID !== $order->get_payment_method() ) {
			return;
		}
		$trx  = (string) $order->get_meta( '_vsc_aba_trx_id' );
		$slips = (array) $order->get_meta( '_vsc_khqr_slips' );
		echo '<div class="vsc-khqr-admin" style="margin-top:12px;"><h3>' . esc_html__( 'KHQR payment', 'vsc-khqr' ) . '</h3><p>';
		if ( '' !== $trx ) {
			echo '<strong>' . esc_html__( 'ABA Trx. ID:', 'vsc-khqr' ) . '</strong> ' . esc_html( $trx ) . '<br>';
			echo '<strong>' . esc_html__( 'APV:', 'vsc-khqr' ) . '</strong> ' . esc_html( (string) $order->get_meta( '_vsc_aba_apv' ) ) . '<br>';
			echo '<strong>' . esc_html__( 'Payer:', 'vsc-khqr' ) . '</strong> ' . esc_html( (string) $order->get_meta( '_vsc_aba_payer' ) ) . ' (*' . esc_html( (string) $order->get_meta( '_vsc_aba_payer_account' ) ) . ')<br>';
			echo '<strong>' . esc_html__( 'Matched by:', 'vsc-khqr' ) . '</strong> ' . esc_html( (string) $order->get_meta( '_vsc_aba_matched_by' ) );
		} else {
			esc_html_e( 'No payment matched yet.', 'vsc-khqr' );
		}
		foreach ( array_values( array_filter( $slips ) ) as $i => $name ) {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=vsc_khqr_slip&order=' . $order->get_id() . '&n=' . $i ), 'vsc_khqr_slip_' . $order->get_id() );
			/* translators: %d: slip number */
			echo '<br><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( sprintf( __( 'View payment slip %d', 'vsc-khqr' ), $i + 1 ) ) . '</a>';
		}
		echo '</p></div>';
	}

	/** Timestamp (UTC) a stored UTC datetime string. */
	public static function utc_ts( $datetime ) {
		return (int) strtotime( $datetime . ' UTC' );
	}
}
