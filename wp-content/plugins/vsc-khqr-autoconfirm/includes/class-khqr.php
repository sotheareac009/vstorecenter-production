<?php
/**
 * KHQR (EMVCo merchant QR) string tools: TLV parse, CRC check, rewrite.
 *
 * Pure PHP, no WordPress calls, so it can be tested on its own.
 */

defined( 'ABSPATH' ) || defined( 'VSC_KHQR_TESTING' ) || exit;

class VSC_KHQR_EMV {

	/** CRC-16/CCITT-FALSE (poly 0x1021, init 0xFFFF) over the UTF-8 bytes. */
	public static function crc16( $data ) {
		$crc = 0xFFFF;
		$len = strlen( $data );
		for ( $i = 0; $i < $len; $i++ ) {
			$crc ^= ( ord( $data[ $i ] ) << 8 );
			for ( $b = 0; $b < 8; $b++ ) {
				$crc = ( $crc & 0x8000 ) ? ( ( $crc << 1 ) ^ 0x1021 ) : ( $crc << 1 );
				$crc &= 0xFFFF;
			}
		}
		return sprintf( '%04X', $crc );
	}

	/**
	 * Parse a TLV string into [ tag => value ] in the order found.
	 * Lengths count characters (KHQR apps do this for Khmer text); for plain
	 * ASCII this is the same as bytes.
	 *
	 * @throws InvalidArgumentException on malformed input.
	 */
	public static function parse( $s ) {
		$out = array();
		$pos = 0;
		$len = mb_strlen( $s, 'UTF-8' );
		while ( $pos < $len ) {
			if ( $pos + 4 > $len ) {
				throw new InvalidArgumentException( 'Truncated TLV header at position ' . $pos );
			}
			$tag = mb_substr( $s, $pos, 2, 'UTF-8' );
			$l   = mb_substr( $s, $pos + 2, 2, 'UTF-8' );
			if ( ! ctype_digit( $tag ) || ! ctype_digit( $l ) ) {
				throw new InvalidArgumentException( 'Bad tag or length at position ' . $pos );
			}
			$n = (int) $l;
			if ( $pos + 4 + $n > $len ) {
				throw new InvalidArgumentException( 'Value of tag ' . $tag . ' runs past the end' );
			}
			if ( isset( $out[ $tag ] ) ) {
				throw new InvalidArgumentException( 'Tag ' . $tag . ' appears twice' );
			}
			$out[ $tag ] = mb_substr( $s, $pos + 4, $n, 'UTF-8' );
			$pos        += 4 + $n;
		}
		return $out;
	}

	/** Encode one TLV field. */
	public static function tlv( $tag, $value ) {
		$value = (string) $value;
		$n     = mb_strlen( $value, 'UTF-8' );
		if ( $n > 99 ) {
			throw new InvalidArgumentException( 'Value of tag ' . $tag . ' is longer than 99' );
		}
		return $tag . sprintf( '%02d', $n ) . $value;
	}

	/**
	 * Check a full KHQR string. Returns an array of problems (empty = valid).
	 */
	public static function validate( $s ) {
		$errors = array();
		try {
			$tags = self::parse( $s );
		} catch ( InvalidArgumentException $e ) {
			return array( $e->getMessage() );
		}
		if ( ( $tags['00'] ?? '' ) !== '01' ) {
			$errors[] = 'Tag 00 (payload format) is not "01"';
		}
		$keys = array_map( 'strval', array_keys( $tags ) ); // PHP turns "63" keys into ints.
		if ( end( $keys ) !== '63' ) {
			$errors[] = 'Tag 63 (CRC) is not the last tag';
		} elseif ( strlen( $tags['63'] ) !== 4 ) {
			$errors[] = 'Tag 63 (CRC) is not 4 characters';
		} else {
			$body = substr( $s, 0, -4 );
			if ( substr( $body, -4 ) !== '6304' || strtoupper( $tags['63'] ) !== self::crc16( $body ) ) {
				$errors[] = 'CRC does not match';
			}
		}
		return $errors;
	}

	/** Build a string from [ tag => value ]: tags sorted by number, 63 (CRC) last. */
	public static function build( array $tags ) {
		unset( $tags['63'] );
		ksort( $tags, SORT_STRING ); // 2-digit tags: string order == numeric order.
		$s = '';
		foreach ( $tags as $tag => $value ) {
			$s .= self::tlv( sprintf( '%02d', $tag ), $value );
		}
		$s .= '6304';
		return $s . self::crc16( $s );
	}

	/** Amount as KHQR text: USD "12.50", KHR whole riel "12500". */
	public static function format_amount( $currency, $amount_minor ) {
		$amount_minor = (int) $amount_minor;
		if ( 'KHR' === $currency ) {
			return (string) intdiv( $amount_minor, 100 );
		}
		return sprintf( '%d.%02d', intdiv( $amount_minor, 100 ), $amount_minor % 100 );
	}

	/**
	 * Rewrite the shop's static KHQR for one order.
	 *
	 * Keeps tag 01 = "11" (ABA rejects "12" for this account), sets currency
	 * (53) and amount (54), sets fresh tag 99 timestamps (created/expires, in
	 * ms — shape proven to scan in khqr-scan-test.php), keeps every other tag.
	 *
	 * @param string $static_emv   Decoded shop QR.
	 * @param string $currency     USD|KHR
	 * @param int    $amount_minor Cents, or riel x 100.
	 * @param int    $created_ts   Unix time the QR is valid from.
	 * @param int    $expires_ts   Unix time the QR expires.
	 */
	public static function rewrite( $static_emv, $currency, $amount_minor, $created_ts, $expires_ts ) {
		$errors = self::validate( $static_emv );
		if ( $errors ) {
			throw new InvalidArgumentException( 'Shop QR is not valid: ' . implode( '; ', $errors ) );
		}
		$codes = array( 'USD' => '840', 'KHR' => '116' );
		if ( ! isset( $codes[ $currency ] ) ) {
			throw new InvalidArgumentException( 'Unsupported currency ' . $currency );
		}
		if ( $amount_minor <= 0 ) {
			throw new InvalidArgumentException( 'Amount must be positive' );
		}
		$tags       = self::parse( $static_emv );
		$tags['01'] = '11';
		$tags['53'] = $codes[ $currency ];
		$tags['54'] = self::format_amount( $currency, $amount_minor );
		$tags['99'] = self::tlv( '00', (string) ( $created_ts * 1000 ) ) . self::tlv( '01', (string) ( $expires_ts * 1000 ) );
		return self::build( $tags );
	}
}
