<?php
/**
 * WooCommerce gateway: KHQR (ABA, ACLEDA, any bank).
 */

defined( 'ABSPATH' ) || exit;

class VSC_KHQR_Gateway extends WC_Payment_Gateway {

	public function __construct() {
		$this->id                 = VSC_KHQR_GATEWAY_ID;
		$this->method_title       = __( 'KHQR (ABA, ACLEDA, any bank)', 'vsc-khqr' );
		$this->method_description = __( 'Customers scan a KHQR with any Cambodian bank app. The order is confirmed automatically from the PayWay by ABA payment alert in your Telegram group.', 'vsc-khqr' );
		$this->has_fields         = false;
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );
		$this->enabled     = $this->get_option( 'enabled' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_receipt_' . $this->id, array( $this, 'receipt_page' ) );
	}

	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'        => array(
				'title'   => __( 'Enable/Disable', 'vsc-khqr' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable KHQR auto-confirm', 'vsc-khqr' ),
				'default' => 'no',
			),
			'title'          => array(
				'title'   => __( 'Title', 'vsc-khqr' ),
				'type'    => 'text',
				'default' => __( 'KHQR (ABA, ACLEDA, any bank)', 'vsc-khqr' ),
			),
			'description'    => array(
				'title'   => __( 'Description', 'vsc-khqr' ),
				'type'    => 'textarea',
				'default' => __( 'Scan the KHQR with ABA, ACLEDA, Wing or any Cambodian bank app. Your order is confirmed automatically.', 'vsc-khqr' ),
			),
			'setup'          => array(
				'title'       => __( 'Setup steps', 'vsc-khqr' ),
				'type'        => 'title',
				'description' => $this->setup_steps_html(),
			),
			'bot_token'      => array(
				'title'       => __( 'Bot token', 'vsc-khqr' ),
				'type'        => 'vsc_secret',
				'description' => __( 'From @BotFather. Leave empty to keep the saved token.', 'vsc-khqr' ),
			),
			'webhook_secret' => array(
				'title'       => __( 'Webhook secret', 'vsc-khqr' ),
				'type'        => 'vsc_secret',
				'description' => __( 'Generated automatically. Telegram sends it with every update. If you change it, press "Register webhook" again.', 'vsc-khqr' ),
			),
			'chat_id'        => array(
				'title'       => __( 'Group chat id', 'vsc-khqr' ),
				'type'        => 'text',
				'description' => __( 'The Telegram group id, e.g. -1001234567890.', 'vsc-khqr' ),
				'placeholder' => '-100…',
			),
			'qr_image'       => array(
				'title'       => __( 'Shop payment QR', 'vsc-khqr' ),
				'type'        => 'vsc_qr',
				'description' => __( 'Upload the static KHQR image from the ABA app (the account linked to the Telegram group).', 'vsc-khqr' ),
			),
			'window'         => array(
				'title'             => __( 'Payment window (minutes)', 'vsc-khqr' ),
				'type'              => 'number',
				'default'           => '30',
				'custom_attributes' => array( 'min' => 5, 'max' => 240, 'step' => 1 ),
			),
			'debug'          => array(
				'title'   => __( 'Debug log', 'vsc-khqr' ),
				'type'    => 'checkbox',
				'label'   => __( 'Keep a debug log (shown below)', 'vsc-khqr' ),
				'default' => 'no',
			),
			'tools'          => array(
				'title' => __( 'Telegram', 'vsc-khqr' ),
				'type'  => 'vsc_tools',
			),
		);
	}

	private function setup_steps_html() {
		return '<ol style="max-width:760px;line-height:1.7;margin-left:18px;">'
			. '<li><strong>' . esc_html__( 'Make a Telegram group and link it to your ABA merchant account.', 'vsc-khqr' ) . '</strong> '
			. esc_html__( 'Add PayWay by ABA (@PayWayByABA_bot) to the group, send', 'vsc-khqr' ) . ' <code>/start@PayWayByABA_bot link</code> '
			. esc_html__( 'and confirm the link in the ABA app. Every payment then appears in the group.', 'vsc-khqr' ) . '</li>'
			. '<li><strong>' . esc_html__( 'Create our bot and add it to the group as an ADMIN.', 'vsc-khqr' ) . '</strong> '
			. esc_html__( 'In @BotFather create a bot, copy its token below, then open BotFather\'s Mini App → your bot → Bot Settings and turn ON "Bot-to-Bot Communication" (Telegram does not pass one bot\'s messages to another bot without it). Then add the bot to the group and make it an administrator.', 'vsc-khqr' ) . '</li>'
			. '<li><strong>' . esc_html__( 'Paste the group id.', 'vsc-khqr' ) . '</strong> '
			. esc_html__( 'Group ids start with -100. You can see it by forwarding a group message to @RawDataBot (or @getidsbot).', 'vsc-khqr' ) . '</li>'
			. '<li><strong>' . esc_html__( 'Upload the payment QR from ABA.', 'vsc-khqr' ) . '</strong> '
			. esc_html__( 'Save the static KHQR of the same ABA account from the ABA app and upload it below.', 'vsc-khqr' ) . '</li>'
			. '<li>' . esc_html__( 'Save, then press "Test connection" and "Register webhook". Pay a small amount to check.', 'vsc-khqr' ) . '</li>'
			. '</ol>';
	}

	/* ───────────── Custom field: masked secret ───────────── */

	public function generate_vsc_secret_html( $key, $data ) {
		$field = $this->get_field_key( $key );
		$saved = (string) $this->get_option( $key );
		$mask  = '' === $saved ? __( 'Not set', 'vsc-khqr' ) : sprintf( __( 'Saved: ••••%s', 'vsc-khqr' ), substr( $saved, -4 ) );
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><label for="<?php echo esc_attr( $field ); ?>"><?php echo esc_html( $data['title'] ); ?></label></th>
			<td class="forminp">
				<input class="input-text regular-input" type="password" autocomplete="new-password" name="<?php echo esc_attr( $field ); ?>" id="<?php echo esc_attr( $field ); ?>" value="" placeholder="<?php echo esc_attr( $mask ); ?>">
				<p class="description"><?php echo esc_html( $mask ); ?> — <?php echo esc_html( $data['description'] ?? '' ); ?></p>
			</td>
		</tr>
		<?php
		return ob_get_clean();
	}

	public function validate_vsc_secret_field( $key, $value ) {
		$value = trim( (string) wp_unslash( $value ) );
		$saved = (string) $this->get_option( $key );
		if ( '' === $value ) {
			return $saved;
		}
		$ok = ( 'bot_token' === $key )
			? (bool) preg_match( '/^\d{5,15}:[A-Za-z0-9_-]{20,}$/', $value )
			: (bool) preg_match( '/^[A-Za-z0-9_-]{16,256}$/', $value );
		if ( ! $ok ) {
			WC_Admin_Settings::add_error( 'bot_token' === $key ? __( 'That bot token does not look right; the old one was kept.', 'vsc-khqr' ) : __( 'Webhook secret must be 16–256 letters, digits, _ or -; the old one was kept.', 'vsc-khqr' ) );
			return $saved;
		}
		return $value;
	}

	/* ───────────── Custom field: shop QR upload ───────────── */

	public function generate_vsc_qr_html( $key, $data ) {
		$field = $this->get_field_key( $key );
		$att   = (int) $this->get_option( $key );
		$img   = $att ? wp_get_attachment_image_url( $att, 'medium' ) : '';
		$info  = get_option( VSC_KHQR_Plugin::EMV_OPTION, array() );
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><label><?php echo esc_html( $data['title'] ); ?></label></th>
			<td class="forminp">
				<input type="hidden" name="<?php echo esc_attr( $field ); ?>" id="vsc-khqr-qr-id" value="<?php echo esc_attr( $att ?: '' ); ?>">
				<img id="vsc-khqr-qr-preview" src="<?php echo esc_url( $img ); ?>" alt="" style="max-width:180px;border:1px solid #ddd;border-radius:8px;<?php echo $img ? '' : 'display:none;'; ?>">
				<p><button type="button" class="button" id="vsc-khqr-qr-pick"><?php esc_html_e( 'Choose QR image', 'vsc-khqr' ); ?></button></p>
				<p class="description"><?php echo esc_html( $data['description'] ?? '' ); ?></p>
				<?php if ( is_array( $info ) && ! empty( $info['emv'] ) ) : ?>
					<div style="margin-top:8px;padding:10px 12px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;max-width:640px;">
						<strong style="color:#15803d;">✓ <?php esc_html_e( 'QR decoded and valid', 'vsc-khqr' ); ?></strong><br>
						<?php foreach ( (array) ( $info['summary'] ?? array() ) as $label => $val ) : ?>
							<span style="color:#475569;"><?php echo esc_html( $label ); ?>:</span> <code><?php echo esc_html( $val ); ?></code><br>
						<?php endforeach; ?>
					</div>
				<?php elseif ( $att ) : ?>
					<p style="color:#b91c1c;font-weight:600;"><?php esc_html_e( 'This image could not be read as a valid KHQR. Upload a clearer image.', 'vsc-khqr' ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
		return ob_get_clean();
	}

	public function validate_vsc_qr_field( $key, $value ) {
		$att  = absint( $value );
		$info = get_option( VSC_KHQR_Plugin::EMV_OPTION, array() );
		if ( ! $att ) {
			delete_option( VSC_KHQR_Plugin::EMV_OPTION );
			return '';
		}
		if ( is_array( $info ) && (int) ( $info['att'] ?? 0 ) === $att && ! empty( $info['emv'] ) ) {
			return $att; // Unchanged: keep the cached decode.
		}
		$path = get_attached_file( $att );
		try {
			if ( ! $path || ! is_readable( $path ) ) {
				throw new RuntimeException( 'Image file not found.' );
			}
			$emv    = VSC_KHQR_QR::decode_file( $path );
			$errors = VSC_KHQR_EMV::validate( $emv );
			if ( $errors ) {
				throw new RuntimeException( 'Not a valid KHQR: ' . implode( '; ', $errors ) );
			}
			$tags = VSC_KHQR_EMV::parse( $emv );
			update_option(
				VSC_KHQR_Plugin::EMV_OPTION,
				array(
					'att'     => $att,
					'emv'     => $emv,
					'summary' => self::summary( $tags ),
					'at'      => time(),
				),
				false
			);
			VSC_KHQR_Log::add( 'Shop QR decoded', self::summary( $tags ) );
		} catch ( Throwable $e ) {
			delete_option( VSC_KHQR_Plugin::EMV_OPTION );
			WC_Admin_Settings::add_error( __( 'Could not read the payment QR:', 'vsc-khqr' ) . ' ' . $e->getMessage() );
		}
		return $att;
	}

	private static function summary( array $tags ) {
		$out = array(
			__( 'Merchant', 'vsc-khqr' ) => $tags['59'] ?? '',
			__( 'City', 'vsc-khqr' )     => $tags['60'] ?? '',
		);
		foreach ( array( '29', '30' ) as $t ) {
			if ( isset( $tags[ $t ] ) ) {
				try {
					$sub = VSC_KHQR_EMV::parse( $tags[ $t ] );
					/* translators: %s: tag number */
					$out[ sprintf( __( 'Account (tag %s)', 'vsc-khqr' ), $t ) ] = implode( ' / ', array_filter( array( $sub['00'] ?? '', $sub['01'] ?? '', $sub['02'] ?? '' ) ) );
				} catch ( Throwable $e ) {
					$out[ 'Tag ' . $t ] = $tags[ $t ];
				}
			}
		}
		$out[ __( 'QR type (tag 01)', 'vsc-khqr' ) ] = ( $tags['01'] ?? '' ) . ( '12' === ( $tags['01'] ?? '' ) ? ' — will be drawn as 11 (static)' : '' );
		$out[ __( 'Tags', 'vsc-khqr' ) ]             = implode( ', ', array_map( 'strval', array_keys( $tags ) ) );
		return $out;
	}

	/* ───────────── Custom field: Telegram tools + log ───────────── */

	public function generate_vsc_tools_html( $key, $data ) {
		$bot = get_option( 'vsc_khqr_bot_status', array() );
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo esc_html( $data['title'] ); ?></th>
			<td class="forminp">
				<p><?php esc_html_e( 'Webhook URL:', 'vsc-khqr' ); ?> <code><?php echo esc_html( VSC_KHQR_Telegram::webhook_url() ); ?></code></p>
				<?php if ( ! empty( $bot['status'] ) ) : ?>
					<p><?php esc_html_e( 'Last bot status reported by Telegram:', 'vsc-khqr' ); ?> <code><?php echo esc_html( $bot['status'] ); ?></code></p>
				<?php endif; ?>
				<p>
					<button type="button" class="button" data-vsc-khqr-action="vsc_khqr_test"><?php esc_html_e( 'Test connection', 'vsc-khqr' ); ?></button>
					<button type="button" class="button button-primary" data-vsc-khqr-action="vsc_khqr_webhook"><?php esc_html_e( 'Register webhook', 'vsc-khqr' ); ?></button>
				</p>
				<p class="description"><?php esc_html_e( 'Save your settings first. Telegram needs a public HTTPS address for the webhook.', 'vsc-khqr' ); ?></p>
				<div id="vsc-khqr-tool-result" style="margin-top:8px;max-width:760px;"></div>
				<?php if ( 'yes' === $this->get_option( 'debug' ) ) : ?>
					<h4 style="margin:18px 0 6px;"><?php esc_html_e( 'Debug log (newest last)', 'vsc-khqr' ); ?></h4>
					<textarea readonly rows="14" style="width:100%;max-width:960px;font:11px/1.45 Menlo,Consolas,monospace;"><?php echo esc_textarea( implode( "\n", VSC_KHQR_Log::lines() ) ); ?></textarea>
					<p><button type="button" class="button" data-vsc-khqr-action="vsc_khqr_clear_log"><?php esc_html_e( 'Clear log', 'vsc-khqr' ); ?></button></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
		return ob_get_clean();
	}

	public function validate_vsc_tools_field( $key, $value ) {
		return '';
	}

	public function process_admin_options() {
		$r = parent::process_admin_options();
		if ( '' === (string) $this->get_option( 'webhook_secret' ) ) {
			$this->update_option( 'webhook_secret', wp_generate_password( 48, false, false ) );
		}
		return $r;
	}

	/* ───────────── Checkout ───────────── */

	public function is_available() {
		if ( ! parent::is_available() ) {
			return false;
		}
		if ( '' === VSC_KHQR_Plugin::static_emv() || '' === (string) $this->get_option( 'bot_token' ) || '' === (string) $this->get_option( 'chat_id' ) ) {
			return false;
		}
		return in_array( get_woocommerce_currency(), array( 'USD', 'KHR' ), true );
	}

	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! in_array( $order->get_currency(), array( 'USD', 'KHR' ), true ) ) {
			wc_add_notice( __( 'KHQR supports USD and KHR only.', 'vsc-khqr' ), 'error' );
			return array( 'result' => 'failure' );
		}
		if ( ! $order->has_status( 'pending' ) ) {
			$order->update_status( 'pending' );
		}
		$order->add_order_note( __( 'Awaiting KHQR payment.', 'vsc-khqr' ) );
		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}
		return array(
			'result'   => 'success',
			'redirect' => $order->get_checkout_payment_url( true ),
		);
	}

	/** The pay card on the order-pay page. */
	public function receipt_page( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		if ( $order->is_paid() ) {
			echo '<p>' . esc_html__( 'This order is already paid. Thank you!', 'vsc-khqr' ) . ' <a href="' . esc_url( $order->get_checkout_order_received_url() ) . '">' . esc_html__( 'View order', 'vsc-khqr' ) . '</a></p>';
			return;
		}
		if ( ! $order->has_status( 'pending' ) ) {
			echo '<p>' . esc_html__( 'This order can no longer be paid by KHQR.', 'vsc-khqr' ) . '</p>';
			return;
		}
		$emv = VSC_KHQR_Plugin::order_emv( $order );
		if ( is_wp_error( $emv ) ) {
			echo '<div class="woocommerce-error">' . esc_html__( 'Sorry, we could not create the payment QR. Please contact us to complete your order.', 'vsc-khqr' ) . '</div>';
			return;
		}
		$png = 'data:image/png;base64,' . base64_encode( VSC_KHQR_QR::png( $emv, 10 ) );
		include VSC_KHQR_DIR . 'includes/view-pay-card.php';
	}
}
