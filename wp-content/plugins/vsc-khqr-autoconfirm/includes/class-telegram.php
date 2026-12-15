<?php
/**
 * Minimal Telegram Bot API client (server side only).
 */

defined( 'ABSPATH' ) || exit;

class VSC_KHQR_Telegram {

	/** @return array|WP_Error The "result" field on success. */
	public static function call( $method, array $params = array() ) {
		$token = (string) VSC_KHQR_Plugin::opt( 'bot_token', '' );
		if ( '' === $token ) {
			return new WP_Error( 'vsc_khqr_no_token', 'Bot token is not set.' );
		}
		$res = wp_remote_post(
			'https://api.telegram.org/bot' . $token . '/' . $method,
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( (object) $params ),
			)
		);
		if ( is_wp_error( $res ) ) {
			// Transport errors can contain the URL, which contains the token.
			return new WP_Error( 'vsc_khqr_http', VSC_KHQR_Log::redact( $res->get_error_message() ) );
		}
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $body ) || empty( $body['ok'] ) ) {
			$desc = is_array( $body ) && isset( $body['description'] ) ? $body['description'] : 'HTTP ' . wp_remote_retrieve_response_code( $res );
			return new WP_Error( 'vsc_khqr_tg', VSC_KHQR_Log::redact( (string) $desc ) );
		}
		return $body['result'];
	}

	public static function webhook_url() {
		return rest_url( 'vsc-khqr/v1/telegram' );
	}

	public static function register_webhook() {
		return self::call(
			'setWebhook',
			array(
				'url'             => self::webhook_url(),
				'secret_token'    => (string) VSC_KHQR_Plugin::opt( 'webhook_secret', '' ),
				'allowed_updates' => array( 'message', 'my_chat_member' ),
				'max_connections' => 10,
			)
		);
	}
}
