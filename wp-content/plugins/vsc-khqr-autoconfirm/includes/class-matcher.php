<?php
/**
 * Matches stored payments to waiting orders.
 *
 * Waiting order: payment method vsc_khqr, status pending, created within the
 * payment window, no payment recorded yet.
 * Usable payment: matched_order_id IS NULL, matched_by IS NULL, same
 * currency, amount_minor exactly the order total, and paid_at within
 * [created - 1 min, created + window + 1 min].
 */

defined( 'ABSPATH' ) || exit;

class VSC_KHQR_Matcher {

	const GRACE = 60; // The 1-minute slack on each side of the window.

	/** Is this order waiting for a KHQR payment right now? */
	public static function is_waiting( WC_Order $order ) {
		if ( VSC_KHQR_GATEWAY_ID !== $order->get_payment_method() || ! $order->has_status( 'pending' ) ) {
			return false;
		}
		if ( '' !== (string) $order->get_meta( '_vsc_aba_trx_id' ) ) {
			return false;
		}
		$created = $order->get_date_created();
		return $created && $created->getTimestamp() >= time() - VSC_KHQR_Plugin::window() - self::GRACE;
	}

	/** Does paid_at fall inside this order's window? */
	public static function in_window( WC_Order $order, $paid_ts ) {
		$c = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0;
		return $paid_ts >= $c - self::GRACE && $paid_ts <= $c + VSC_KHQR_Plugin::window() + self::GRACE;
	}

	/** Orders waiting now that this payment could belong to. */
	public static function candidates( $payment ) {
		$ids = wc_get_orders(
			array(
				'payment_method' => VSC_KHQR_GATEWAY_ID,
				'status'         => array( 'pending' ),
				'date_created'   => '>=' . ( time() - VSC_KHQR_Plugin::window() - self::GRACE ),
				'limit'          => -1,
				'return'         => 'ids',
			)
		);
		$paid_ts = VSC_KHQR_Plugin::utc_ts( $payment->paid_at );
		$out     = array();
		foreach ( $ids as $id ) {
			$o = wc_get_order( $id );
			if ( $o && self::is_waiting( $o )
				&& $o->get_currency() === $payment->currency
				&& VSC_KHQR_Plugin::order_minor( $o ) === (int) $payment->amount_minor
				&& self::in_window( $o, $paid_ts ) ) {
				$out[] = $o;
			}
		}
		return $out;
	}

	/**
	 * Try to place one stored payment.
	 *
	 * @return string 'matched' | 'unclear' | 'none' | 'taken'
	 */
	public static function match_payment( $payment_id ) {
		$p = VSC_KHQR_DB::get_payment( $payment_id );
		if ( ! $p || null !== $p->matched_order_id || null !== $p->matched_by ) {
			return 'taken';
		}
		$orders = self::candidates( $p );
		if ( ! $orders ) {
			VSC_KHQR_Log::add( 'Payment ' . $p->trx_id . ': no waiting order for ' . VSC_KHQR_Plugin::format_minor( $p->currency, $p->amount_minor ) );
			return 'none';
		}
		if ( count( $orders ) > 1 ) {
			global $wpdb;
			$t = VSC_KHQR_DB::payments_table();
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET matched_by = 'unclear' WHERE id = %d AND matched_order_id IS NULL AND matched_by IS NULL", $p->id ) );
			VSC_KHQR_Log::add( 'Payment ' . $p->trx_id . ': unclear, ' . count( $orders ) . ' orders wait for the same amount', array_map( function ( $o ) { return $o->get_id(); }, $orders ) );
			return 'unclear';
		}
		return self::claim( $orders[0], $p, 'amount' ) ? 'matched' : 'taken';
	}

	/** Run matching for one order (called by the pay page poll). */
	public static function match_order( WC_Order $order ) {
		if ( ! self::is_waiting( $order ) ) {
			return;
		}
		global $wpdb;
		$t       = VSC_KHQR_DB::payments_table();
		$created = $order->get_date_created()->getTimestamp();
		$ids     = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$t}
				 WHERE matched_order_id IS NULL AND matched_by IS NULL
				   AND currency = %s AND amount_minor = %d
				   AND paid_at BETWEEN %s AND %s
				 ORDER BY paid_at ASC, id ASC",
				$order->get_currency(),
				VSC_KHQR_Plugin::order_minor( $order ),
				gmdate( 'Y-m-d H:i:s', $created - self::GRACE ),
				gmdate( 'Y-m-d H:i:s', $created + VSC_KHQR_Plugin::window() + self::GRACE )
			)
		);
		foreach ( $ids as $id ) {
			if ( 'matched' === self::match_payment( (int) $id ) ) {
				return;
			}
		}
	}

	/** True when an 'unclear' payment fits this order: the customer must send a slip. */
	public static function slip_needed( WC_Order $order ) {
		if ( VSC_KHQR_GATEWAY_ID !== $order->get_payment_method() || ! $order->has_status( 'pending' ) ) {
			return false;
		}
		global $wpdb;
		$t       = VSC_KHQR_DB::payments_table();
		$created = $order->get_date_created()->getTimestamp();
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$t}
				 WHERE matched_order_id IS NULL AND matched_by = 'unclear'
				   AND currency = %s AND amount_minor = %d
				   AND paid_at BETWEEN %s AND %s LIMIT 1",
				$order->get_currency(),
				VSC_KHQR_Plugin::order_minor( $order ),
				gmdate( 'Y-m-d H:i:s', $created - self::GRACE ),
				gmdate( 'Y-m-d H:i:s', $created + VSC_KHQR_Plugin::window() + self::GRACE )
			)
		);
	}

	/**
	 * Claim a payment for an order atomically, then complete the order.
	 *
	 * @param string $by 'amount' or 'slip'.
	 */
	public static function claim( WC_Order $order, $p, $by ) {
		global $wpdb;
		$t        = VSC_KHQR_DB::payments_table();
		$order_id = $order->get_id();

		// One completion at a time per order (webhook and poll can race).
		$lock = 'vsc_khqr_order_' . $order_id;
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
			return false;
		}
		try {
			$prev = ( 'slip' === $by ) ? "(matched_by IS NULL OR matched_by = 'unclear')" : 'matched_by IS NULL';
			$n    = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$t} SET matched_order_id = %d, matched_by = %s, matched_at = UTC_TIMESTAMP()
					 WHERE id = %d AND matched_order_id IS NULL AND {$prev}",
					$order_id,
					$by,
					$p->id
				)
			);
			if ( 1 !== (int) $n ) {
				return false; // Someone else took it.
			}

			// Re-read the order inside the lock: it may have been paid or cancelled meanwhile.
			$order = wc_get_order( $order_id );
			if ( ! $order || VSC_KHQR_GATEWAY_ID !== $order->get_payment_method() || '' !== (string) $order->get_meta( '_vsc_aba_trx_id' )
				|| ! $order->has_status( 'slip' === $by ? array( 'pending', 'on-hold' ) : array( 'pending' ) ) ) {
				self::release( $p, $order_id, $by );
				VSC_KHQR_Log::add( 'Payment ' . $p->trx_id . ' released: order ' . $order_id . ' is no longer waiting' );
				return false;
			}

			$exact = VSC_KHQR_Plugin::order_minor( $order ) === (int) $p->amount_minor && $order->get_currency() === $p->currency;
			try {
				$order->update_meta_data( '_vsc_aba_trx_id', $p->trx_id );
				$order->update_meta_data( '_vsc_aba_apv', $p->apv );
				$order->update_meta_data( '_vsc_aba_payment_id', (int) $p->id );
				$order->update_meta_data( '_vsc_aba_payer', $p->payer_name );
				$order->update_meta_data( '_vsc_aba_payer_account', $p->payer_account );
				$order->update_meta_data( '_vsc_aba_matched_by', $by );
				$order->save();

				$note = sprintf(
					'KHQR payment %1$s from %2$s (*%3$s) via %4$s at %5$s. Trx. ID: %6$s, APV: %7$s. Matched by %8$s.',
					VSC_KHQR_Plugin::format_minor( $p->currency, $p->amount_minor ),
					$p->payer_name,
					$p->payer_account,
					$p->via,
					get_date_from_gmt( $p->paid_at, 'Y-m-d H:i' ),
					$p->trx_id,
					$p->apv,
					$by
				);

				if ( $exact ) {
					if ( ! $order->payment_complete( $p->trx_id ) ) {
						throw new RuntimeException( 'payment_complete() returned false' );
					}
					$order->add_order_note( $note );
				} else {
					// Slip showed a different amount: record it, a person decides.
					$order->set_transaction_id( $p->trx_id );
					$order->update_status( 'on-hold', $note . ' Amount differs from the order total ' . VSC_KHQR_Plugin::format_minor( $order->get_currency(), VSC_KHQR_Plugin::order_minor( $order ) ) . ': check before shipping.' );
				}
			} catch ( Throwable $e ) {
				self::release( $p, $order_id, $by );
				$order = wc_get_order( $order_id );
				if ( $order ) {
					foreach ( array( '_vsc_aba_trx_id', '_vsc_aba_apv', '_vsc_aba_payment_id', '_vsc_aba_payer', '_vsc_aba_payer_account', '_vsc_aba_matched_by' ) as $k ) {
						$order->delete_meta_data( $k );
					}
					$order->save();
				}
				VSC_KHQR_Log::add( 'Completing order ' . $order_id . ' failed; claim released', $e->getMessage() );
				return false;
			}

			VSC_KHQR_Log::add( 'Order ' . $order_id . ' paid by ' . $p->trx_id . ' (' . $by . ')' );
			return true;
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/** Undo a claim. A slip claim goes back to its earlier state ('unclear' stays unclear). */
	private static function release( $p, $order_id, $by ) {
		global $wpdb;
		$t    = VSC_KHQR_DB::payments_table();
		$back = ( 'slip' === $by && 'unclear' === $p->matched_by ) ? 'unclear' : null;
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$t} SET matched_order_id = NULL, matched_by = " . ( $back ? "'unclear'" : 'NULL' ) . ', matched_at = NULL WHERE id = %d AND matched_order_id = %d',
				$p->id,
				$order_id
			)
		);
	}
}
