<?php
/**
 * Parses the payment alert PayWay by ABA posts in Telegram, e.g.
 * "$0.03 paid by NAME (*688) on Nov 04, 03:05 PM via ABA KHQR (ACLBKHPPXXX)
 *  at PAYEE. Trx. ID: 179377950698387, APV: 754139."
 */

defined( 'ABSPATH' ) || defined( 'VSC_KHQR_TESTING' ) || exit;

class VSC_KHQR_Parser {

	const PATTERN = '/
		(?P<cur>\$|៛|USD|KHR)\s*(?P<amt>\d[\d,]*(?:\.\d+)?)\s*(?P<cur2>USD|KHR|៛)?\s+
		paid\s+by\s+(?P<name>.+?)\s*\(\s*\*\s*(?P<acct>\d{2,6})\s*\)\s*
		on\s+(?P<mon>[A-Za-z]{3,9})\.?\s+(?P<day>\d{1,2}),?\s+(?P<hm>\d{1,2}:\d{2})\s*(?P<ampm>[AP]\.?M\.?)\s+
		via\s+(?P<via>.+?)\s+
		at\s+(?P<payee>.+?)\s*\.?\s*
		Trx\.?\s*ID\s*:?\s*(?P<trx>\d{6,32})\s*[,.]?\s*
		APV\s*:?\s*(?P<apv>\d+)
	/xiu';

	/**
	 * @param string $text     Message text.
	 * @param int    $msg_date Telegram message.date (unix) — used to choose the year.
	 * @return array|null Payment fields, or null if it is not a payment alert.
	 */
	public static function parse( $text, $msg_date ) {
		$text = preg_replace( '/\s+/u', ' ', (string) $text );
		if ( ! preg_match( self::PATTERN, $text, $m ) ) {
			return null;
		}

		$sym      = strtoupper( $m['cur'] );
		$currency = ( '$' === $sym || 'USD' === $sym ) ? 'USD' : 'KHR';
		$amount   = str_replace( ',', '', $m['amt'] );
		if ( ! is_numeric( $amount ) ) {
			return null;
		}
		// Integer maths on the text, never floats: "12.5" -> 1250, "100" riel -> 10000.
		$parts = explode( '.', $amount . '.' );
		$frac  = substr( str_pad( $parts[1], 2, '0' ), 0, 2 );
		$minor = (int) $parts[0] * 100 + (int) $frac;
		if ( $minor <= 0 ) {
			return null;
		}

		$paid_at = self::to_utc( $m['mon'], (int) $m['day'], $m['hm'], $m['ampm'], (int) $msg_date );
		if ( ! $paid_at ) {
			return null;
		}

		return array(
			'trx_id'        => $m['trx'],
			'apv'           => $m['apv'],
			'amount_minor'  => $minor,
			'currency'      => $currency,
			'payer_name'    => trim( $m['name'] ),
			'payer_account' => $m['acct'],
			'via'           => trim( $m['via'] ),
			'payee'         => trim( rtrim( trim( $m['payee'] ), '.' ) ),
			'paid_at'       => $paid_at,
		);
	}

	/**
	 * Phnom Penh "Nov 04, 03:05 PM" -> UTC "Y-m-d H:i:s".
	 * The year is the one that puts the date closest to, but not after, the
	 * message time (a few minutes of clock skew allowed).
	 */
	public static function to_utc( $mon, $day, $hm, $ampm, $ref_ts ) {
		$months = array( 'jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12 );
		$k      = strtolower( substr( $mon, 0, 3 ) );
		if ( ! isset( $months[ $k ] ) ) {
			return null;
		}
		list( $h, $i ) = array_map( 'intval', explode( ':', $hm ) );
		if ( $h < 1 || $h > 12 || $i > 59 || $day < 1 || $day > 31 ) {
			return null;
		}
		$pm = ( 'P' === strtoupper( $ampm[0] ) );
		if ( 12 === $h ) {
			$h = $pm ? 12 : 0;
		} elseif ( $pm ) {
			$h += 12;
		}

		$tz  = new DateTimeZone( 'Asia/Phnom_Penh' );
		$ref = $ref_ts > 0 ? $ref_ts : time();
		$y   = (int) ( new DateTime( '@' . $ref ) )->setTimezone( $tz )->format( 'Y' );
		foreach ( array( $y, $y - 1 ) as $year ) {
			if ( ! checkdate( $months[ $k ], $day, $year ) ) {
				continue;
			}
			$dt = new DateTime( sprintf( '%04d-%02d-%02d %02d:%02d:00', $year, $months[ $k ], $day, $h, $i ), $tz );
			if ( $dt->getTimestamp() <= $ref + 600 ) {
				return $dt->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
			}
		}
		return null;
	}
}
