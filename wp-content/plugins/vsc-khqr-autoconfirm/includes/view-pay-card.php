<?php
/**
 * Pay card. Variables: $order (WC_Order), $png (data URI).
 */

defined( 'ABSPATH' ) || exit;

$vk_amount = VSC_KHQR_Plugin::format_minor( $order->get_currency(), VSC_KHQR_Plugin::order_minor( $order ) );
$vk_rest   = rest_url( 'vsc-khqr/v1/orders/' . $order->get_id() );
$vk_config = array(
	'statusUrl' => $vk_rest . '/status',
	'cancelUrl' => $vk_rest . '/cancel',
	'slipUrl'   => $vk_rest . '/slip',
	'key'       => $order->get_order_key(),
	'state'     => VSC_KHQR_REST::state( $order ),
	'fileName'  => 'khqr-order-' . $order->get_order_number() . '.png',
	'maxBytes'  => VSC_KHQR_Slip::MAX_BYTES,
	'i18n'      => array(
		'shareTitle' => __( 'KHQR payment', 'vsc-khqr' ),
		'shareText'  => sprintf( /* translators: 1: amount 2: order number */ __( 'Pay %1$s for order #%2$s', 'vsc-khqr' ), $vk_amount, $order->get_order_number() ),
		'paid'       => __( 'Payment received', 'vsc-khqr' ),
		'expired'    =>__( 'Payment time is over. If you already paid, upload your payment slip.', 'vsc-khqr' ),
		'uploading'  => __( 'Uploading your slip…', 'vsc-khqr' ),
		'slipOk'     => __( 'Slip received. We are checking your payment.', 'vsc-khqr' ),
		'slipBad'    => __( 'Please choose a JPEG, PNG or WebP image up to 8 MB.', 'vsc-khqr' ),
		'error'      => __( 'Something went wrong. Please try again.', 'vsc-khqr' ),
		'cancelled'  => __( 'Order cancelled.', 'vsc-khqr' ),
	),
);
$vk_banks  = array(
	array( 'ABA', '#005e7f', '#fff' ),
	array( 'ACLEDA', '#0b3c84', '#ffd24c' ),
	array( 'Wing', '#a6ce39', '#16330b' ),
	array( 'KB Prasac', '#ffcd00', '#4b3c2f' ),
	array( 'PPCBank', '#c8102e', '#fff' ),
	array( 'AMK', '#f47920', '#fff' ),
);
?>
<div id="vsc-khqr" class="vk wp-dark-mode-ignore" data-config="<?php echo esc_attr( wp_json_encode( $vk_config ) ); ?>">
	<div class="vk-card">
		<div class="vk-head">
			<img src="<?php echo esc_url( VSC_KHQR_URL . 'assets/img/khqr.svg' ); ?>" alt="KHQR" class="vk-logo">
			<img src="<?php echo esc_url( VSC_KHQR_URL . 'assets/img/aba_pay.svg' ); ?>" alt="ABA PAY" class="vk-logo">
		</div>
		<div class="vk-rule"></div>

		<div class="vk-amount">
			<span class="vk-label"><?php esc_html_e( 'AMOUNT', 'vsc-khqr' ); ?></span>
			<strong class="vk-total"><?php echo esc_html( $vk_amount ); ?></strong>
			<span class="vk-order"><?php
				/* translators: %s: order number */
				printf( esc_html__( 'Order #%s', 'vsc-khqr' ), esc_html( $order->get_order_number() ) );
			?></span>
		</div>

		<div class="vk-notice" hidden>
			<p><?php
				/* translators: %s: amount */
				printf( esc_html__( 'Others are paying %s right now. After you pay, upload your payment slip.', 'vsc-khqr' ), '<b>' . esc_html( $vk_amount ) . '</b>' );
			?></p>
			<button type="button" class="vk-btn vk-btn-slip" data-vk="slip"><?php esc_html_e( 'UPLOAD PAYMENT SLIP', 'vsc-khqr' ); ?></button>
		</div>

		<div class="vk-qr">
			<img src="<?php echo esc_attr( $png ); ?>" alt="<?php esc_attr_e( 'KHQR payment code', 'vsc-khqr' ); ?>" class="vk-qr-img" width="260" height="260">
			<div class="vk-tick" aria-hidden="true">
				<svg viewBox="0 0 52 52"><circle cx="26" cy="26" r="24"/><path d="M15 27l7 7 15-16"/></svg>
			</div>
		</div>

		<div class="vk-banks">
			<span class="vk-banks-title"><?php esc_html_e( 'PAY WITH ANY KHQR BANK APP', 'vsc-khqr' ); ?></span>
			<div class="vk-bank-row">
				<?php foreach ( $vk_banks as $b ) : ?>
					<span class="vk-bank" style="background:<?php echo esc_attr( $b[1] ); ?>;color:<?php echo esc_attr( $b[2] ); ?>"><?php echo esc_html( $b[0] ); ?></span>
				<?php endforeach; ?>
				<span class="vk-bank vk-bank-more"><?php esc_html_e( '+ more', 'vsc-khqr' ); ?></span>
			</div>
		</div>

		<div class="vk-wait" role="status" aria-live="polite">
			<span class="vk-spin" aria-hidden="true"></span>
			<span class="vk-wait-text"><?php esc_html_e( 'Waiting for payment…', 'vsc-khqr' ); ?></span>
			<span class="vk-timer">--:--</span>
		</div>
		<p class="vk-msg" hidden></p>

		<button type="button" class="vk-btn vk-btn-share" data-vk="share">
			<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12M7 8l5-5 5 5M5 13v6a2 2 0 002 2h10a2 2 0 002-2v-6"/></svg>
			<?php esc_html_e( 'Share QR', 'vsc-khqr' ); ?>
		</button>
		<button type="button" class="vk-link" data-vk="slip"><?php esc_html_e( 'Paid a different amount? Send your slip instead', 'vsc-khqr' ); ?></button>
		<button type="button" class="vk-cancel" data-vk="cancel"><?php esc_html_e( 'CANCEL ORDER', 'vsc-khqr' ); ?></button>
	</div>

	<input type="file" class="vk-file" accept="image/jpeg,image/png,image/webp" hidden>

	<div class="vk-modal" data-modal="cancel" hidden role="dialog" aria-modal="true" aria-labelledby="vk-cancel-title">
		<div class="vk-dialog">
			<h3 id="vk-cancel-title"><?php esc_html_e( 'Cancel this order?', 'vsc-khqr' ); ?></h3>
			<p><?php esc_html_e( 'Only cancel if you have not paid.', 'vsc-khqr' ); ?></p>
			<div class="vk-dialog-actions">
				<button type="button" class="vk-btn vk-btn-ghost" data-vk="close"><?php esc_html_e( 'Keep order', 'vsc-khqr' ); ?></button>
				<button type="button" class="vk-btn vk-btn-danger" data-vk="cancel-yes"><?php esc_html_e( 'Cancel order', 'vsc-khqr' ); ?></button>
			</div>
		</div>
	</div>

	<div class="vk-modal" data-modal="big" hidden role="dialog" aria-modal="true">
		<div class="vk-dialog vk-dialog-big">
			<img src="<?php echo esc_attr( $png ); ?>" alt="<?php esc_attr_e( 'KHQR payment code', 'vsc-khqr' ); ?>">
			<p><?php esc_html_e( 'Press and hold the QR to save or share it.', 'vsc-khqr' ); ?></p>
			<button type="button" class="vk-btn vk-btn-ghost" data-vk="close"><?php esc_html_e( 'Close', 'vsc-khqr' ); ?></button>
		</div>
	</div>
</div>
