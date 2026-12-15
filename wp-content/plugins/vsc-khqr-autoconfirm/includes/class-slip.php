<?php
/**
 * Payment slip fallback: upload, OCR (if tesseract exists), strict matching.
 *
 * Slips hold personal bank details, so they are stored in a private folder
 * (not the media library, which the S3 offload pushes to a public bucket)
 * and linked to the order. Staff open them through a logged-in admin link.
 */

defined( 'ABSPATH' ) || defined( 'VSC_KHQR_TESTING' ) || exit;

class VSC_KHQR_Slip {

	const MAX_BYTES = 8388608; // 8 MB
	const MAX_SLIPS = 5;       // per order
	const TIME_SLACK = 5;      // minutes
	const PASS_SEP   = "\n\f\n"; // between the two OCR passes

	/* ───────────── Upload ───────────── */

	/** @return array|WP_Error */
	public static function handle( WC_Order $order, $file ) {
		if ( ! $order->has_status( array( 'pending', 'on-hold' ) ) || $order->is_paid() ) {
			return new WP_Error( 'vsc_khqr_slip_state', __( 'This order is not waiting for a payment.', 'vsc-khqr' ) );
		}
		if ( (int) $order->get_meta( '_vsc_khqr_slip_count' ) >= self::MAX_SLIPS ) {
			return new WP_Error( 'vsc_khqr_slip_many', __( 'Too many slips for this order. Please contact us.', 'vsc-khqr' ) );
		}
		if ( ! is_array( $file ) || UPLOAD_ERR_OK !== (int) ( $file['error'] ?? -1 ) || empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'vsc_khqr_slip_missing', __( 'Please choose an image of your payment slip.', 'vsc-khqr' ) );
		}
		if ( (int) $file['size'] > self::MAX_BYTES ) {
			return new WP_Error( 'vsc_khqr_slip_big', __( 'The image is larger than 8 MB.', 'vsc-khqr' ) );
		}
		// Trust the bytes, not the browser's type or the file name.
		$info  = @getimagesize( $file['tmp_name'] );
		$types = array( IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp' );
		if ( ! $info || ! isset( $types[ $info[2] ] ) ) {
			return new WP_Error( 'vsc_khqr_slip_type', __( 'Please upload a JPEG, PNG or WebP image.', 'vsc-khqr' ) );
		}

		$dir = self::private_dir();
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		$name = 'order-' . $order->get_id() . '-' . wp_generate_password( 24, false, false ) . '.' . $types[ $info[2] ];
		if ( ! move_uploaded_file( $file['tmp_name'], $dir . $name ) ) {
			return new WP_Error( 'vsc_khqr_slip_save', __( 'Could not save the slip. Please try again.', 'vsc-khqr' ) );
		}
		@chmod( $dir . $name, 0640 );

		$files   = (array) $order->get_meta( '_vsc_khqr_slips' );
		$files[] = $name;
		$order->update_meta_data( '_vsc_khqr_slips', array_values( array_filter( $files ) ) );
		$order->update_meta_data( '_vsc_khqr_slip_id', $name ); // latest slip
		$order->update_meta_data( '_vsc_khqr_slip_count', count( array_filter( $files ) ) );
		$order->save();
		VSC_KHQR_Log::add( 'Slip uploaded for order ' . $order->get_id(), $name );

		return self::process( $order, $dir . $name );
	}

	/** wp-content/uploads/vsc-khqr-private/, closed to the web. */
	public static function private_dir() {
		$up  = wp_upload_dir( null, false );
		$dir = trailingslashit( $up['basedir'] ) . 'vsc-khqr-private/';
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'vsc_khqr_slip_dir', __( 'Could not save the slip. Please contact us.', 'vsc-khqr' ) );
		}
		if ( ! file_exists( $dir . '.htaccess' ) ) {
			file_put_contents( $dir . '.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
		}
		if ( ! file_exists( $dir . 'index.php' ) ) {
			file_put_contents( $dir . 'index.php', "<?php\n// Silence.\n" );
		}
		return $dir;
	}

	/* ───────────── OCR + match ───────────── */

	public static function process( WC_Order $order, $path ) {
		$bin = self::tesseract();
		if ( ! $bin ) {
			self::to_review( $order, __( 'Payment slip uploaded. OCR is not available on this server: please check the slip and confirm the payment manually.', 'vsc-khqr' ) );
			return array( 'ocr' => false, 'matched' => false );
		}

		$text = self::ocr( $bin, $path );
		$pre  = self::preprocess( $path );
		if ( $pre ) {
			$text .= self::PASS_SEP . self::ocr( $bin, $pre ); // keep passes apart: see check_name()
			@unlink( $pre );
		}
		$order->update_meta_data( '_vsc_khqr_slip_ocr', substr( $text, 0, 20000 ) );
		$order->save();

		if ( '' === trim( $text ) ) {
			self::to_review( $order, __( 'Payment slip uploaded but no text could be read. Please check it and confirm manually.', 'vsc-khqr' ) );
			return array( 'ocr' => true, 'matched' => false );
		}

		$run = wp_generate_password( 12, false, false );

		// A slip showing the Trx. ID of a payment already used by another order is refused.
		$used = self::reused_trx( $text, $order->get_id() );
		self::record( $order->get_id(), null, $run, 'trx_reuse', $used ? $used : '-', $used ? $used : 'none found', ! $used );
		if ( $used ) {
			self::to_review( $order, sprintf( 'Payment slip refused: it shows Trx. ID %s, which already paid another order.', $used ) );
			return array( 'ocr' => true, 'matched' => false, 'refused' => true );
		}

		$passed = array();
		foreach ( self::candidates( $order ) as $p ) {
			$checks = self::evaluate( $text, $p );
			$all    = true;
			foreach ( $checks as $c ) {
				self::record( $order->get_id(), (int) $p->id, $run, $c['check'], $c['telegram'], $c['ocr'], $c['passed'] );
				$all = $all && $c['passed'];
			}
			if ( $all ) {
				$passed[] = $p;
			}
		}

		if ( 1 === count( $passed ) && VSC_KHQR_Matcher::claim( $order, $passed[0], 'slip' ) ) {
			return array( 'ocr' => true, 'matched' => true );
		}
		self::to_review(
			$order,
			count( $passed ) > 1
				? 'Payment slip matches more than one payment: please confirm manually.'
				: 'Payment slip uploaded but it did not match a received payment: please check it and confirm manually.'
		);
		return array( 'ocr' => true, 'matched' => false );
	}

	/** Leave the order for a person: on-hold (keeps it from auto-cancelling) + note. */
	private static function to_review( WC_Order $order, $note ) {
		$order = wc_get_order( $order->get_id() );
		if ( $order->has_status( 'pending' ) ) {
			$order->update_status( 'on-hold', $note );
		} else {
			$order->add_order_note( $note );
		}
		VSC_KHQR_Log::add( 'Order ' . $order->get_id() . ': ' . $note );
	}

	/** Payments a slip may claim: unmatched (or unclear), same currency, paid since the order was created. */
	private static function candidates( WC_Order $order ) {
		global $wpdb;
		$t       = VSC_KHQR_DB::payments_table();
		$created = $order->get_date_created()->getTimestamp();
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$t}
				 WHERE matched_order_id IS NULL AND (matched_by IS NULL OR matched_by = 'unclear')
				   AND currency = %s AND paid_at >= %s
				 ORDER BY paid_at DESC LIMIT 50",
				$order->get_currency(),
				gmdate( 'Y-m-d H:i:s', $created - VSC_KHQR_Matcher::GRACE )
			)
		);
	}

	private static function reused_trx( $text, $order_id ) {
		preg_match_all( '/\d{10,32}/', preg_replace( '/(?<=\d)[ \-](?=\d)/', '', $text ), $m );
		if ( empty( $m[0] ) ) {
			return '';
		}
		global $wpdb;
		$t    = VSC_KHQR_DB::payments_table();
		$ids  = array_values( array_unique( $m[0] ) );
		$sql  = "SELECT trx_id FROM {$t} WHERE trx_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%s' ) ) . ') AND matched_order_id IS NOT NULL AND matched_order_id <> %d LIMIT 1';
		$args = array_merge( $ids, array( (int) $order_id ) );
		return (string) $wpdb->get_var( $wpdb->prepare( $sql, $args ) );
	}

	private static function record( $order_id, $payment_id, $run, $check, $tg, $ocr, $passed ) {
		global $wpdb;
		$wpdb->insert(
			VSC_KHQR_DB::checks_table(),
			array(
				'order_id'       => (int) $order_id,
				'payment_id'     => $payment_id,
				'run_id'         => $run,
				'check_name'     => $check,
				'telegram_value' => mb_substr( (string) $tg, 0, 190 ),
				'ocr_value'      => mb_substr( (string) $ocr, 0, 190 ),
				'passed'         => $passed ? 1 : 0,
				'created_at'     => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%s' )
		);
	}

	/* ───────────── Checks (pure, testable) ───────────── */

	/**
	 * Compare OCR text with one payment. All four must pass.
	 *
	 * @param object $p Payment row (amount_minor, currency, payer_name, payee, payer_account, paid_at UTC).
	 * @return array[] each: check, telegram, ocr, passed
	 */
	public static function evaluate( $text, $p ) {
		$up = mb_strtoupper( (string) $text, 'UTF-8' );
		return array(
			self::check_amount( $up, $p ),
			self::check_name( $up, $p ),
			self::check_account( $up, $p ),
			self::check_time( $up, $p ),
		);
	}

	private static function check_amount( $up, $p ) {
		$want = (int) $p->amount_minor;
		$tg   = 'KHR' === $p->currency ? number_format( intdiv( $want, 100 ) ) : number_format( $want / 100, 2 );
		preg_match_all( '/\d[\d,]*(?:\.\d+)?/', $up, $m );
		$seen = array();
		$hit  = '';
		foreach ( $m[0] as $tok ) {
			$n = str_replace( ',', '', $tok );
			if ( ! is_numeric( $n ) ) {
				continue;
			}
			$seen[] = $tok;
			$parts  = explode( '.', $n . '.' );
			$frac   = $parts[1];
			if ( strlen( $frac ) > 2 && (int) substr( $frac, 2 ) > 0 ) {
				continue; // more precision than the amount has
			}
			$minor = (int) $parts[0] * 100 + (int) substr( str_pad( $frac, 2, '0' ), 0, 2 );
			if ( $minor === $want ) {
				$hit = $tok;
				break;
			}
		}
		return array( 'check' => 'amount', 'telegram' => $tg, 'ocr' => $hit ? $hit : implode( ' ', array_slice( array_unique( $seen ), 0, 20 ) ), 'passed' => '' !== $hit );
	}

	private static function words( $s ) {
		preg_match_all( '/\p{L}{2,}/u', mb_strtoupper( (string) $s, 'UTF-8' ), $m );
		return $m[0];
	}

	/**
	 * Every payer word must appear after taking the payee's name out once.
	 * Checked per OCR pass: both passes read the same slip, so joined text
	 * would hold every word twice and the payee's name would never be removed.
	 */
	private static function check_name( $up, $p ) {
		$need = self::words( $p->payer_name );
		$best = null;
		foreach ( explode( "\f", $up ) as $pass ) {
			$pool = self::words( $pass );
			foreach ( self::words( $p->payee ) as $w ) {
				$i = array_search( $w, $pool, true );
				if ( false !== $i ) {
					unset( $pool[ $i ] );
				}
			}
			$missing = array();
			foreach ( $need as $w ) {
				$i = array_search( $w, $pool, true );
				if ( false === $i ) {
					$missing[] = $w;
				} else {
					unset( $pool[ $i ] );
				}
			}
			if ( null === $best || count( $missing ) < count( $best ) ) {
				$best = $missing;
			}
		}
		$ok = $need && array() === $best;
		return array( 'check' => 'name', 'telegram' => $p->payer_name, 'ocr' => $ok ? 'all words found' : 'missing: ' . implode( ' ', (array) $best ), 'passed' => $ok );
	}

	private static function check_account( $up, $p ) {
		$d  = preg_replace( '/\D/', '', (string) $p->payer_account );
		$ok = '' !== $d && preg_match( '/(?<!\d)\d*' . preg_quote( $d, '/' ) . '(?!\d)/', $up, $m );
		return array( 'check' => 'account', 'telegram' => '*' . $d, 'ocr' => $ok ? $m[0] : 'not found', 'passed' => (bool) $ok );
	}

	private static function check_time( $up, $p ) {
		$pp   = ( new DateTime( $p->paid_at, new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( 'Asia/Phnom_Penh' ) );
		$want = (int) $pp->format( 'G' ) * 60 + (int) $pp->format( 'i' );
		preg_match_all( '/(?<!\d)(\d{1,2})[ \t]?:[ \t]?(\d{2})(?::\d{2})?(?:[ \t]*([AP])\.?[ \t]?M\b\.?)?/u', $up, $m, PREG_SET_ORDER );
		$best = null;
		$bt   = '';
		foreach ( $m as $x ) {
			$h = (int) $x[1];
			$i = (int) $x[2];
			if ( $h > 23 || $i > 59 ) {
				continue;
			}
			$opts = array();
			if ( ! empty( $x[3] ) && $h >= 1 && $h <= 12 ) {
				$opts[] = ( 12 === $h ? 0 : $h ) + ( 'P' === $x[3] ? 12 : 0 );
			} else {
				$opts[] = $h;
				if ( $h >= 1 && $h <= 11 ) {
					$opts[] = $h + 12; // 12-hour clock without AM/PM
				} elseif ( 12 === $h ) {
					$opts[] = 0;       // 12:xx without AM/PM may be just after midnight
				}
			}
			foreach ( $opts as $hh ) {
				$diff = abs( $hh * 60 + $i - $want );
				$diff = min( $diff, 1440 - $diff );
				if ( null === $best || $diff < $best ) {
					$best = $diff;
					$bt   = trim( $x[0] );
				}
			}
		}
		return array( 'check' => 'time', 'telegram' => $pp->format( 'H:i' ) . ' (Phnom Penh)', 'ocr' => $bt ? $bt . ' (' . $best . ' min off)' : 'no time found', 'passed' => null !== $best && $best <= self::TIME_SLACK );
	}

	/* ───────────── Tesseract ───────────── */

	/** Path to tesseract, or '' if OCR is not possible here. */
	public static function tesseract() {
		$found = '';
		if ( function_exists( 'exec' ) && ! in_array( 'exec', array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) ), true ) ) {
			foreach ( array( '/usr/bin/tesseract', '/usr/local/bin/tesseract', '/opt/homebrew/bin/tesseract' ) as $b ) {
				if ( @is_executable( $b ) ) {
					$found = $b;
					break;
				}
			}
			if ( '' === $found ) {
				$out = array();
				@exec( 'command -v tesseract 2>/dev/null', $out );
				$found = ( ! empty( $out[0] ) && @is_executable( $out[0] ) ) ? $out[0] : '';
			}
		}
		return (string) apply_filters( 'vsc_khqr_tesseract', $found );
	}

	private static function ocr( $bin, $path ) {
		$out = array();
		@exec( escapeshellarg( $bin ) . ' ' . escapeshellarg( $path ) . ' stdout --psm 11 2>/dev/null', $out );
		return implode( "\n", $out );
	}

	private static function tmp() {
		$dir = function_exists( 'get_temp_dir' ) ? get_temp_dir() : sys_get_temp_dir();
		$tmp = tempnam( $dir, 'vsc-khqr-' );
		return $tmp ? $tmp : $dir . 'vsc-khqr-' . uniqid() . '.png';
	}

	/**
	 * Greyscale, enlarge to >= 1600 px wide, stretch contrast. Bank apps print
	 * amounts in colour (ACLEDA red) that Tesseract misses on white.
	 *
	 * @return string|null Temp PNG path.
	 */
	public static function preprocess( $path ) {
		if ( class_exists( 'Imagick' ) ) {
			try {
				$im = new Imagick( $path );
				$im->setImageColorspace( Imagick::COLORSPACE_GRAY );
				if ( $im->getImageWidth() < 1600 ) {
					$im->resizeImage( 1600, 0, Imagick::FILTER_LANCZOS, 1 );
				}
				$im->normalizeImage();
				$im->setImageFormat( 'png' );
				$tmp = self::tmp();
				$im->writeImage( $tmp );
				$im->clear();
				return $tmp;
			} catch ( Throwable $e ) {
				VSC_KHQR_Log::add( 'Imagick preprocess failed', $e->getMessage() );
			}
		}
		if ( ! function_exists( 'imagecreatefromstring' ) ) {
			return null;
		}
		$img = @imagecreatefromstring( (string) file_get_contents( $path ) );
		if ( ! $img ) {
			return null;
		}
		$w = imagesx( $img );
		if ( $w < 1600 ) {
			$scaled = imagescale( $img, 1600, -1, IMG_BICUBIC );
			imagedestroy( $img );
			$img = $scaled;
		}
		imagefilter( $img, IMG_FILTER_GRAYSCALE );

		// Contrast stretch: darkest/brightest grey (ignoring 0.1% outliers), remapped through the palette.
		// Slips are mostly white, so text is a tiny share of pixels: keep the cut-off small.
		$w     = imagesx( $img );
		$h     = imagesy( $img );
		$hist  = array_fill( 0, 256, 0 );
		$step  = max( 1, (int) floor( sqrt( $w * $h / 40000 ) ) );
		$count = 0;
		for ( $y = 0; $y < $h; $y += $step ) {
			for ( $x = 0; $x < $w; $x += $step ) {
				$hist[ imagecolorat( $img, $x, $y ) & 0xFF ]++;
				$count++;
			}
		}
		$lo  = 0;
		$hi  = 255;
		$acc = 0;
		for ( $v = 0; $v < 256; $v++ ) {
			$acc += $hist[ $v ];
			if ( $acc >= $count * 0.001 ) {
				$lo = $v;
				break;
			}
		}
		$acc = 0;
		for ( $v = 255; $v >= 0; $v-- ) {
			$acc += $hist[ $v ];
			if ( $acc >= $count * 0.001 ) {
				$hi = $v;
				break;
			}
		}
		imagetruecolortopalette( $img, false, 256 );
		$span = max( 1, $hi - $lo );
		$n    = imagecolorstotal( $img );
		for ( $c = 0; $c < $n; $c++ ) {
			$rgb = imagecolorsforindex( $img, $c );
			$v   = (int) round( ( $rgb['red'] + $rgb['green'] + $rgb['blue'] ) / 3 );
			$g   = (int) max( 0, min( 255, round( ( $v - $lo ) * 255 / $span ) ) );
			imagecolorset( $img, $c, $g, $g, $g );
		}
		$tmp = self::tmp();
		imagepng( $img, $tmp );
		imagedestroy( $img );
		return $tmp;
	}
}
