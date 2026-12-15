<?php
/**
 * Debug log. Writes only when debug is on. Kept in a non-autoloaded option
 * (last 300 lines) so nothing sits in a public file. Never logs the token.
 */

defined( 'ABSPATH' ) || exit;

class VSC_KHQR_Log {

	const OPTION = 'vsc_khqr_log';
	const MAX    = 300;

	public static function add( $message, $context = null ) {
		if ( 'yes' !== VSC_KHQR_Plugin::opt( 'debug', 'no' ) ) {
			return;
		}
		$line = gmdate( 'Y-m-d H:i:s' ) . ' UTC  ' . $message;
		if ( null !== $context ) {
			$line .= '  ' . wp_json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}
		$line = self::redact( $line );

		$lines   = get_option( self::OPTION, array() );
		$lines   = is_array( $lines ) ? $lines : array();
		$lines[] = $line;
		if ( count( $lines ) > self::MAX ) {
			$lines = array_slice( $lines, -self::MAX );
		}
		update_option( self::OPTION, $lines, false );
	}

	public static function lines() {
		$lines = get_option( self::OPTION, array() );
		return is_array( $lines ) ? $lines : array();
	}

	public static function clear() {
		delete_option( self::OPTION );
	}

	/** Remove the bot token and webhook secret from any text. */
	public static function redact( $text ) {
		foreach ( array( 'bot_token', 'webhook_secret' ) as $key ) {
			$secret = (string) VSC_KHQR_Plugin::opt( $key, '' );
			if ( strlen( $secret ) >= 6 ) {
				$text = str_replace( $secret, '[redacted]', $text );
			}
		}
		// Belt and braces: anything shaped like a bot token.
		return preg_replace( '/\b\d{6,12}:[A-Za-z0-9_-]{30,}\b/', '[redacted]', $text );
	}
}
