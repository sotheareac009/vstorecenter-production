<?php
/**
 * Custom tables. Additive only: dbDelta never drops anything.
 */

defined( 'ABSPATH' ) || exit;

class VSC_KHQR_DB {

	const OPTION = 'vsc_khqr_db_version';

	public static function payments_table() {
		global $wpdb;
		return $wpdb->prefix . 'vsc_aba_payments';
	}

	public static function checks_table() {
		global $wpdb;
		return $wpdb->prefix . 'vsc_khqr_slip_checks';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$p       = self::payments_table();
		$c       = self::checks_table();

		dbDelta(
			"CREATE TABLE {$p} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  trx_id varchar(32) NOT NULL,
  apv varchar(32) NOT NULL DEFAULT '',
  amount_minor bigint(20) NOT NULL,
  currency char(3) NOT NULL,
  payer_name varchar(191) NOT NULL DEFAULT '',
  payer_account varchar(8) NOT NULL DEFAULT '',
  via varchar(191) NOT NULL DEFAULT '',
  payee varchar(191) NOT NULL DEFAULT '',
  paid_at datetime NOT NULL,
  raw text NOT NULL,
  matched_order_id bigint(20) unsigned DEFAULT NULL,
  matched_by varchar(10) DEFAULT NULL,
  matched_at datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY trx_id (trx_id),
  KEY lookup (currency,amount_minor,paid_at),
  KEY matched_order_id (matched_order_id)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$c} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_id bigint(20) unsigned NOT NULL,
  payment_id bigint(20) unsigned DEFAULT NULL,
  attachment_id bigint(20) unsigned DEFAULT NULL,
  run_id varchar(32) NOT NULL DEFAULT '',
  check_name varchar(20) NOT NULL,
  telegram_value varchar(191) NOT NULL DEFAULT '',
  ocr_value varchar(191) NOT NULL DEFAULT '',
  passed tinyint(1) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY order_id (order_id),
  KEY payment_id (payment_id)
) {$charset};"
		);

		update_option( self::OPTION, VSC_KHQR_VERSION, false );
	}

	public static function maybe_upgrade() {
		if ( get_option( self::OPTION ) !== VSC_KHQR_VERSION ) {
			self::install();
		}
	}

	/** Store a parsed payment once. Returns [ row id, inserted? ]. */
	public static function insert_payment( array $p, $raw ) {
		global $wpdb;
		$t = self::payments_table();
		$n = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$t} (trx_id, apv, amount_minor, currency, payer_name, payer_account, via, payee, paid_at, raw, created_at)
				 VALUES (%s, %s, %d, %s, %s, %s, %s, %s, %s, %s, UTC_TIMESTAMP())",
				$p['trx_id'],
				$p['apv'],
				$p['amount_minor'],
				$p['currency'],
				$p['payer_name'],
				$p['payer_account'],
				$p['via'],
				$p['payee'],
				$p['paid_at'],
				$raw
			)
		);
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE trx_id = %s", $p['trx_id'] ) );
		return array( $id, 1 === (int) $n );
	}

	public static function get_payment( $id ) {
		global $wpdb;
		$t = self::payments_table();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ) );
	}
}
