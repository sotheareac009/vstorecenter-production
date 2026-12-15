<?php
/**
 * Read a QR image to its string, and draw a string as a PNG.
 * Wraps chillerlan/php-qrcode (GD only).
 */

defined( 'ABSPATH' ) || defined( 'VSC_KHQR_TESTING' ) || exit;

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;

class VSC_KHQR_QR {

	/**
	 * Decode a QR image file. Phone screenshots are large and busy, so try a
	 * few scales and a greyscale copy before giving up.
	 *
	 * @return string Decoded text.
	 * @throws RuntimeException when no QR is found.
	 */
	public static function decode_file( $path ) {
		if ( ! extension_loaded( 'gd' ) ) {
			throw new RuntimeException( 'The GD PHP extension is required to read the QR image.' );
		}
		$blob = file_get_contents( $path );
		if ( false === $blob ) {
			throw new RuntimeException( 'Could not read the image file.' );
		}
		$reader = new QRCode( new QROptions( array( 'readerUseImagickIfAvailable' => false ) ) );

		$tries = array();
		$img   = @imagecreatefromstring( $blob );
		if ( $img ) {
			$w = imagesx( $img );
			foreach ( array( 1000, 700, 1400, 500 ) as $target ) {
				if ( abs( $w - $target ) < 50 ) {
					continue;
				}
				$scaled = imagescale( $img, $target );
				if ( $scaled ) {
					imagefilter( $scaled, IMG_FILTER_GRAYSCALE );
					ob_start();
					imagepng( $scaled );
					$tries[] = ob_get_clean();
					imagedestroy( $scaled );
				}
			}
			imagedestroy( $img );
		}
		$tries[] = $blob; // full size last: slowest on big screenshots

		$last = null;
		foreach ( $tries as $data ) {
			try {
				$text = (string) $reader->readFromBlob( $data );
				if ( '' !== $text ) {
					return $text;
				}
			} catch ( Throwable $e ) {
				$last = $e;
			}
		}
		throw new RuntimeException( 'No QR code could be read from the image' . ( $last ? ' (' . $last->getMessage() . ')' : '' ) . '.' );
	}

	/** Decode PNG bytes (used by tests). */
	public static function decode_blob( $blob ) {
		$reader = new QRCode( new QROptions( array( 'readerUseImagickIfAvailable' => false ) ) );
		return (string) $reader->readFromBlob( $blob );
	}

	/** Draw a string as PNG bytes, ECC level M. */
	public static function png( $text, $scale = 10 ) {
		$options = new QROptions(
			array(
				'outputType'      => QROutputInterface::GDIMAGE_PNG,
				'eccLevel'        => EccLevel::M,
				'scale'           => (int) $scale,
				'quietzoneSize'   => 2,
				'outputBase64'    => false,
			)
		);
		return ( new QRCode( $options ) )->render( $text );
	}
}
