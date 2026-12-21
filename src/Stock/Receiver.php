<?php
/**
 * Goods receipt — the one place in this plugin that writes stock.
 *
 * Three decisions here were made by looking at what the rest of the suite
 * already does, not by preference:
 *
 * 1. Stock is read fresh under the lock and written as a CHANGE (+5), not as a
 *    result (17): shift_stock(). A sale takes no lock of ours, so a result
 *    worked out from a figure read a moment ago put the sold units back.
 * 2. The delta is computed against LIVE stock and recorded on the line, so
 *    posting the same receipt twice cannot double-count.
 * 3. Cost goes through the shared resolver, so the number lands where SalesDesk
 *    and Stocktake read it (docs/ECOSYSTEM.md).
 *
 * @package ErenLabs\PurchaseDesk
 */

namespace ErenLabs\PurchaseDesk\Stock;

use ErenLabs\PurchaseDesk\Bootstrap;
use ErenLabs\PurchaseDesk\Data\Orders;
use ErenLabs\PurchaseDesk\Data\Reorder;
use ErenLabs\PurchaseDesk\Data\Tables;
use ErenLabs\PurchaseDesk\Support\Settings;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem\Cost;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem\Suite;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem\VariableStock;

defined( 'ABSPATH' ) || exit;

final class Receiver {

	private const SLUG = 'purchasedesk-for-woocommerce';

	/** Seconds after which a lock left behind by a crashed request is reclaimed. */
	private const LOCK_TTL = 120;

	/**
	 * Receive a quantity against one order line.
	 *
	 * @param int   $line_id Line to receive against.
	 * @param float $qty     Quantity arriving now (clamped to what is outstanding).
	 * @param array $args    ['unit_cost' => float, 'note' => string,
	 *                       'expect_received' => float: what the caller saw as
	 *                       already received; the receipt is refused when the
	 *                       line has moved since].
	 * @return array|\WP_Error Receipt summary, or an error that is safe to show.
	 */
	public static function receive_line( int $line_id, float $qty, array $args = array() ) {
		$receive = static function () use ( $line_id, $qty, $args ) {
			return self::receive_line_now( $line_id, $qty, $args );
		};

		/**
		 * Take over HOW a line is received, without replacing what receiving does.
		 *
		 * A host that keeps its own books around a receipt (a database
		 * transaction, row locks, an approval rule) returns the result of calling
		 * $receive inside its own boundary; returning null leaves the receipt to
		 * run as it always has. $receive never re-enters this filter.
		 *
		 * @param array|\WP_Error|null $result  Null to receive normally.
		 * @param callable             $receive Receives the line: array|\WP_Error.
		 * @param int                  $line_id Line being received.
		 * @param float                $qty     Quantity arriving.
		 * @param array                $args    Caller's arguments.
		 */
		$result = apply_filters( 'purchasedesk_pre_receive_line', null, $receive, $line_id, $qty, $args );

		return self::host_result( $result, $receive, __( 'The stock change could not be recorded, so it was rolled back. Nothing was received.', 'purchasedesk-for-woocommerce' ) );
	}

	/**
	 * What a `…_pre_…` filter answered, held to its contract.
	 *
	 * Null runs the native operation. A WP_Error or an array is the host's
	 * result. Anything else (a `false` from a callback that meant "no") is not
	 * a result at all - and must not be read as one: every caller treats
	 * "not an error" as "it happened", and a receipt that did not happen would
	 * be reported received.
	 *
	 * @param mixed    $result  The filter's answer.
	 * @param callable $run     The native operation.
	 * @param string   $refused What to say when the answer is not a result.
	 * @return array|\WP_Error
	 */
	private static function host_result( $result, callable $run, string $refused ) {
		if ( null === $result ) {
			return $run();
		}

		if ( is_array( $result ) || is_wp_error( $result ) ) {
			return $result;
		}

		return new \WP_Error( 'pdwc_not_recorded', $refused );
	}

	/**
	 * The receipt itself. See receive_line() for the contract.
	 *
	 * @param int   $line_id Line to receive against.
	 * @param float $qty     Quantity arriving now.
	 * @param array $args    ['unit_cost' => float, 'note' => string].
	 * @return array|\WP_Error
	 */
	private static function receive_line_now( int $line_id, float $qty, array $args ) {
		$line = Orders::get_line( $line_id );
		if ( ! $line ) {
			return new \WP_Error( 'pdwc_no_line', __( 'That order line no longer exists.', 'purchasedesk-for-woocommerce' ) );
		}

		$order = Orders::get( (int) $line->order_id );
		if ( ! $order ) {
			return new \WP_Error( 'pdwc_no_order', __( 'That purchase order no longer exists.', 'purchasedesk-for-woocommerce' ) );
		}

		if ( Orders::STATUS_CANCELLED === $order->status ) {
			return new \WP_Error( 'pdwc_cancelled', __( 'This purchase order was cancelled, so nothing can be received against it.', 'purchasedesk-for-woocommerce' ) );
		}

		$qty = (float) wc_stock_amount( $qty );
		if ( $qty <= 0 ) {
			return new \WP_Error( 'pdwc_bad_qty', __( 'Enter how many units arrived.', 'purchasedesk-for-woocommerce' ) );
		}

		if ( Orders::remaining( $line ) <= 0 ) {
			return new \WP_Error( 'pdwc_complete', __( 'This line has already been received in full.', 'purchasedesk-for-woocommerce' ) );
		}

		$costed = self::costed_product( $line );
		if ( ! $costed ) {
			return new \WP_Error( 'pdwc_no_product', __( 'The product on this line no longer exists.', 'purchasedesk-for-woocommerce' ) );
		}

		// A variation that defers to its parent keeps its stock on the parent,
		// but its COST still belongs to the variation.
		$stocked = self::stocked_product( $costed );

		$bill_lock = 0;

		// Lock the PRODUCT, not the order. The contended resource is the stock
		// field: two different purchase orders containing the same SKU, received
		// at the same moment, would otherwise both read the same "before" and
		// both write the same "after" — silently losing one delivery.
		$lock_id = $stocked->get_id();

		if ( ! self::lock( $lock_id ) ) {
			return new \WP_Error( 'pdwc_busy', __( 'Another receipt for this product is still being posted. Try again in a moment.', 'purchasedesk-for-woocommerce' ) );
		}

		try {
			// RE-READ inside the lock. Everything checked above came from a
			// snapshot taken before we held it, and a concurrent receipt may have
			// consumed the line in between — trusting the stale copy is exactly
			// how the same delivery gets counted twice.
			$line = Orders::get_line( $line_id );
			if ( ! $line ) {
				return new \WP_Error( 'pdwc_no_line', __( 'That order line no longer exists.', 'purchasedesk-for-woocommerce' ) );
			}

			$remaining = Orders::remaining( $line );
			if ( $remaining <= 0 ) {
				return new \WP_Error( 'pdwc_complete', __( 'This line has already been received in full.', 'purchasedesk-for-woocommerce' ) );
			}

			// The caller says how much of the line it SAW received when the buyer
			// typed the quantity. If that has moved, somebody received against the
			// line in between - most often the same buyer, with a double click: the
			// second request found six of ten still outstanding and booked the same
			// four boxes again. The clamp to what is outstanding only ever stopped a
			// FULL delivery from being counted twice. Checked here, under the lock:
			// outside it both requests would read the line before either wrote.
			if ( isset( $args['expect_received'] ) && abs( (float) $line->qty_received - (float) $args['expect_received'] ) > 0.000001 ) {
				// "Has changed", not "was received": an undo in another tab moves the
				// line the other way, and is refused for the same reason.
				return new \WP_Error( 'pdwc_stale', __( 'This line has changed since the page was opened, so nothing was added. Check what is still outstanding and enter it again.', 'purchasedesk-for-woocommerce' ) );
			}

			// Over-delivery is a real thing, but silently inflating stock is worse
			// than making someone edit the ordered quantity first.
			if ( $qty > $remaining ) {
				$qty = $remaining;
			}

			// Re-read stock inside the lock too, for the same reason.
			$stocked = self::fresh( $stocked->get_id() );
			if ( ! $stocked instanceof \WC_Product ) {
				return new \WP_Error( 'pdwc_no_product', __( 'The product on this line no longer exists.', 'purchasedesk-for-woocommerce' ) );
			}

			// ...and the product the COST is read from. With core Cost of Goods on
			// the cost is a property of the object; one loaded before the lock
			// still holds the figure from before another delivery of the same
			// product, and this receipt would then work from a cost that delivery
			// has already replaced.
			$costed = $costed->get_id() === $stocked->get_id() ? $stocked : self::fresh( $costed->get_id() );
			if ( ! $costed instanceof \WC_Product ) {
				return new \WP_Error( 'pdwc_no_product', __( 'The product on this line no longer exists.', 'purchasedesk-for-woocommerce' ) );
			}

			// The same rule Adjuster states: a variable parent holds no stock of its
			// own. Receiving against one turned its stock management ON and wrote a
			// pool figure nobody counted, which is a silent change to how the whole
			// product is stocked — not just a wrong number.
			//
			// That rationale stops exactly where the parent ALREADY manages stock.
			// stocked_product() routes a variation that defers to its parent here on
			// purpose: the parent is then the native WooCommerce stock pool, the one
			// figure the shop does count, and refusing it told a merchant to "pick a
			// specific variation" when they already had. Nothing is switched on and
			// no uncounted figure is invented — the delivery lands in the pool.
			// Adjuster gets this right by testing the product the LINE names; this
			// tested the product the routing found.
			if ( $stocked->is_type( 'variable' ) && true !== $stocked->get_manage_stock( 'edit' ) ) {
				return new \WP_Error( 'pdwc_variable', __( 'Pick a specific variation — a variable product does not hold stock itself.', 'purchasedesk-for-woocommerce' ) );
			}

			// ...and where it manages a figure nothing draws on. Once EVERY
			// variation keeps its own stock, the product's own number is a leftover:
			// a delivery put there is counted by no variation, sold by none, and
			// still tells WooCommerce the product is "in stock" with every size
			// sold out.
			if ( VariableStock::options_own_stock( $stocked ) ) {
				return new \WP_Error( 'pdwc_variable', self::options_own_stock_message() );
			}

			// The cost is settled BEFORE anything is written. It used to be read
			// after the stock and the order line had already moved, so a figure
			// that could not be booked was discovered with the delivery half done.
			$unit_cost = isset( $args['unit_cost'] ) ? (float) wc_format_decimal( $args['unit_cost'] ) : (float) $line->unit_cost;

			// The order's freight and duty land on the goods as they arrive. Added
			// only to a cost that is valid by itself: a share must not turn a
			// refused "-5" into an accepted figure.
			$landed_unit = 0.0;
			if ( $unit_cost >= 0 && Orders::extra_cost( $order ) > 0 ) {
				// One bill, several products: two people booking in different lines of
				// this order would each hand out the same rest of it. The product lock
				// does not keep them apart, so the order has one too.
				if ( ! self::acquire( -1 * (int) $order->id, 8 ) ) {
					return new \WP_Error( 'pdwc_busy', __( 'Another receipt for this product is still being posted. Try again in a moment.', 'purchasedesk-for-woocommerce' ) );
				}
				$bill_lock   = -1 * (int) $order->id;
				$landed_unit = Orders::landed_share( $line, $order );
				$unit_cost  += $landed_unit;
			}

			/**
			 * The unit cost this receipt books, before it is validated.
			 *
			 * For costs that are known only at the dock. The order's own extra costs
			 * (landed cost) are already in it; see Orders::landed_share().
			 *
			 * @param float  $unit_cost Cost per unit, in the order's currency.
			 * @param object $line      The order line being received.
			 * @param object $order     Its purchase order.
			 */
			$unit_cost = (float) apply_filters( 'purchasedesk_receipt_unit_cost', $unit_cost, $line, $order );

			if ( ! is_finite( $unit_cost ) || $unit_cost < 0 || $unit_cost > 999999999 ) {
				return new \WP_Error( 'pdwc_bad_cost', __( 'Enter a unit cost of zero or more.', 'purchasedesk-for-woocommerce' ) );
			}

			/**
			 * Last call before a receipt writes anything, under the product lock.
			 *
			 * A listener that needs the state BEFORE the delivery (its own audit
			 * trail, its own evidence) reads it here: purchasedesk_line_received
			 * fires only once everything has moved.
			 *
			 * @param object      $line    The order line, re-read under the lock.
			 * @param \WC_Product $costed  The product the cost belongs to.
			 * @param \WC_Product $stocked The product that holds the stock.
			 * @param float       $qty     Quantity about to be received.
			 */
			do_action( 'purchasedesk_before_line_receive', $line, $costed, $stocked, $qty );

			$before     = $stocked->get_stock_quantity();
			$was_status = (string) $stocked->get_stock_status();
			// Whether the product kept stock: its OWN switch. managing_stock() also
			// answers "no" for every product while the store-wide stock setting is
			// off - a product that keeps a real figure then looked like one that
			// keeps none, and handing it "back" would have thrown the figure away.
			$was_managed = (bool) $stocked->managing_stock() || true === $stocked->get_manage_stock( 'edit' );
			if ( ! $was_managed ) {
				$stocked->set_manage_stock( true );
			}
			$before = (float) ( null === $before ? 0 : $before );
			$after  = (float) wc_stock_amount( $before + $qty );

			// Putting the stock back when the receipt cannot be completed. A product
			// that did not keep stock until this receipt switched it on goes back to
			// NOT keeping stock: left on with the "before" of zero, WooCommerce marks
			// it out of stock and it can no longer be bought - for a delivery the
			// screen has just said was not received.
			// Its stock STATUS goes back too: the write turned "out of stock" into
			// "in stock", and WooCommerce leaves the status alone once management
			// is off again.
			$put_back = static function () use ( $stocked, $qty, $was_managed, $was_status ): void {
				if ( $was_managed ) {
					self::shift_stock( $stocked, -$qty );
					return;
				}
				$stocked->set_manage_stock( false );
				$stocked->set_stock_quantity( null );
				$stocked->set_stock_status( $was_status );
				$stocked->save();
			};

			// What the product cost before this delivery. Kept on the receipt so
			// undoing it can put the cost back as well as the stock.
			$cost_before = Cost::get( $costed );
			// ...and whether that figure is the product's OWN. get() also answers
			// with a parent's cost for a variation that inherits, and with another
			// plugin's key; an undo that wrote such a figure back would make it the
			// product's own, and it would stop following its parent (or the other
			// plugin) from then on. Only a cost the product itself held can be put
			// back exactly.
			//
			// So the row records HOW an undo may put the cost back:
			// 1 - the product itself held that figure: write it back;
			// 2 - the product held nothing of its own (it had no cost, or followed
			//     its parent or another plugin's key): clear what this receipt
			//     wrote, and it has none, or follows its source, again;
			// 0 - neither is exact (a figure that ADDS to its product's, a figure of
			//     its own that is not the one it resolved to): the cost is left.
			$cost_own = Cost::own( $costed );
			if ( null !== $cost_before && null !== $cost_own && abs( $cost_own - $cost_before ) < 0.000001 ) {
				$restore_how = 1;
			} elseif ( ! Cost::has_own( $costed ) ) {
				$restore_how = 2;
			} else {
				$restore_how = 0;
			}

			$landed = self::shift_stock( $stocked, $qty );
			if ( abs( $landed - $after ) > 0.000001 ) {
				// Something was sold between the read above and the write: the
				// receipt records what the stock really went from and to.
				$before = (float) wc_stock_amount( $landed - $qty );
				$after  = $landed;
			}

			// If the ledger write fails we must NOT leave inflated stock behind —
			// the line would still read as outstanding and the same delivery could
			// be received again. Compensate and report instead.
			$recorded = Orders::update_line( $line_id, array( 'qty_received' => (float) $line->qty_received + $qty ) );

			if ( ! $recorded ) {
				$put_back();

				return new \WP_Error(
					'pdwc_not_recorded',
					__( 'The stock change could not be recorded, so it was rolled back. Nothing was received.', 'purchasedesk-for-woocommerce' )
				);
			}

			// The history row goes in BEFORE the cost moves, and the receipt stands
			// or falls with it. Its insert was never checked: when it failed, stock
			// and the order line had moved, the cost had been rewritten, and no row
			// existed to show it or to undo it by. Written first, a failure still
			// has only the stock and the line to put back.
			$has_cost_before = false;
			$receipt_row     = array(
				'order_id'     => (int) $order->id,
				'line_id'      => $line_id,
				'product_id'   => (int) $line->product_id,
				'variation_id' => (int) $line->variation_id,
				'qty'          => $qty,
				'unit_cost'    => $unit_cost,
				'cost_before'  => $cost_before,
				'stock_before' => $before,
				'stock_after'  => $after,
				'note'         => isset( $args['note'] ) ? sanitize_text_field( $args['note'] ) : '',
			);
			// This receipt is what switched stock keeping ON: the row keeps the stock
			// status the product had, so an undo can hand the product back as it was
			// (see reverse_receipt_now()). Absent on every other row - also on the
			// row of a product that kept a figure of its own while stock keeping
			// was switched off for the whole store ($was_managed).
			if ( ! $was_managed ) {
				$receipt_row['unmanaged_status'] = $was_status;
			}
			if ( $landed_unit > 0 ) {
				$receipt_row['landed_unit'] = $landed_unit;
			}
			$receipt_id = self::log_receipt( $receipt_row, $has_cost_before );

			if ( ! $receipt_id ) {
				Orders::update_line( $line_id, array( 'qty_received' => (float) $line->qty_received ) );
				$put_back();

				return new \WP_Error(
					'pdwc_not_recorded',
					__( 'The stock change could not be recorded, so it was rolled back. Nothing was received.', 'purchasedesk-for-woocommerce' )
				);
			}

			// A line without a price carries only its freight. That is no more the
			// product's cost than the zero alone is (see apply_cost()): five free
			// replacements with 5 of postage made a product that costs 10 cost 1.
			$only_freight = $landed_unit > 0 && $unit_cost - $landed_unit < 0.000001 && ! Cost::zero_is_known();

			$cost_written = ! $only_freight && self::apply_cost(
				$costed,
				$unit_cost,
				(int) $order->id
			);

			// What the product's cost became AFTER this delivery, read once
			// apply_cost() has run. cost_written says whether this receipt is the
			// one that set it, which is what makes the cost safe to put back on an
			// undo.
			$cost_after = Cost::get( $costed );
			self::stamp_cost( $receipt_id, $cost_after, ( $cost_written && $has_cost_before ) ? $restore_how : 0 );

			Suite::stock_moved(
				array(
					'product_id'   => (int) $line->product_id,
					'variation_id' => (int) $line->variation_id,
					'delta'        => $qty,
					'from'         => $before,
					'to'           => $after,
					'reason'       => 'goods_receipt',
					'source'       => self::SLUG,
					'ref'          => (int) $order->id,
				)
			);

			// A stock change is exactly what makes the reorder count stale.
			Reorder::flush_count();

			// How this receipt arrived at the product's cost, for listeners.
			$cost_method = $cost_written ? 'last_cost' : 'unchanged';

			/**
			 * Fires after a line has been received and stock written.
			 *
			 * @param int   $line_id
			 * @param float $qty
			 * @param array $context order_id, receipt_id, before/after (stock),
			 *                       costed_id, stocked_id, unit_cost, cost_before,
			 *                       cost_after, and cost_method: how the product's
			 *                       cost was arrived at - 'unchanged' when this
			 *                       receipt did not set it, else the costing
			 *                       method ('last_cost': what the delivery cost).
			 */
			do_action(
				'purchasedesk_line_received',
				$line_id,
				$qty,
				array(
					'order_id'    => (int) $order->id,
					'receipt_id'  => $receipt_id,
					'before'      => $before,
					'after'       => $after,
					'costed_id'   => $costed->get_id(),
					'stocked_id'  => $stocked->get_id(),
					'unit_cost'   => $unit_cost,
					'cost_before' => $cost_before,
					'cost_after'  => $cost_after,
					'cost_method' => $cost_method,
				)
			);

			return array(
				'line_id'    => $line_id,
				'order_id'   => (int) $order->id,
				'receipt_id' => $receipt_id,
				'qty'        => $qty,
				'before'     => $before,
				'after'      => $after,
				'unit_cost'  => $unit_cost,
			);
		} finally {
			if ( $bill_lock ) {
				self::unlock( $bill_lock );
			}
			// Must be the SAME id the lock was taken with, or the row is orphaned
			// and that product can never be received against again.
			self::unlock( $lock_id );
		}
	}

	/**
	 * Undo a receipt.
	 *
	 * Receiving was one-way until this existed, which is the loudest complaint
	 * in every inventory tool users were asked about: someone types 100 when 10
	 * arrived, stock is wrong, the order marks itself Received and disappears
	 * from every open list, and nothing in the UI can take it back. A stock
	 * adjustment "fixes" WooCommerce but leaves the order permanently lying.
	 *
	 * The reversal is written as a NEW row with a negative quantity — the
	 * original is never edited or deleted, because the mistake and its
	 * correction are both part of the history someone will need to read later.
	 *
	 * The COST goes back too, but only when that is provably the truth: this
	 * receipt set the product's cost, the cost is still the figure it left, and
	 * no later delivery of the same product stands (see cost_to_restore()).
	 * Then nothing has built on the number and the one before it is simply what
	 * the product cost. In every other case the cost is left alone and the
	 * result says so: the honest arithmetic would need every later receipt
	 * replayed, and quietly writing an approximation into a figure other plugins
	 * read would be worse than leaving it.
	 *
	 * @param int   $receipt_id The receipt to undo.
	 * @param array $data       Passed through to purchasedesk_pre_reverse_receipt
	 *                          (a host's own confirmation data); unused here.
	 * @return array|\WP_Error
	 */
	public static function reverse_receipt( int $receipt_id, array $data = array() ) {
		$reverse = static function () use ( $receipt_id ) {
			return self::reverse_receipt_now( $receipt_id );
		};

		/**
		 * Take over HOW a receipt is reversed. The mirror of
		 * purchasedesk_pre_receive_line: return the result of calling $reverse
		 * inside your own boundary, or null to reverse normally.
		 *
		 * @param array|\WP_Error|null $result     Null to reverse normally.
		 * @param callable             $reverse    Reverses it: array|\WP_Error.
		 * @param int                  $receipt_id The receipt being undone.
		 * @param array                $data       The caller's own data.
		 */
		$result = apply_filters( 'purchasedesk_pre_reverse_receipt', null, $reverse, $receipt_id, $data );

		return self::host_result( $result, $reverse, __( 'The reversal could not be recorded, so it was rolled back.', 'purchasedesk-for-woocommerce' ) );
	}

	/**
	 * The reversal itself. See reverse_receipt() for the contract.
	 *
	 * @return array|\WP_Error
	 */
	private static function reverse_receipt_now( int $receipt_id ) {
		global $wpdb;

		if ( $receipt_id <= 0 ) {
			return new \WP_Error( 'pdwc_no_receipt', __( 'That receipt no longer exists.', 'purchasedesk-for-woocommerce' ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom-table read of the row being reversed.
		$receipt = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Tables::receipts(), $receipt_id )
		);

		if ( ! $receipt ) {
			return new \WP_Error( 'pdwc_no_receipt', __( 'That receipt no longer exists.', 'purchasedesk-for-woocommerce' ) );
		}

		if ( (float) $receipt->qty <= 0 ) {
			return new \WP_Error( 'pdwc_already_reversed', __( 'That row is itself a reversal, so there is nothing to undo.', 'purchasedesk-for-woocommerce' ) );
		}

		// A receipt may be undone ONCE. The old guard only asked "is this row
		// itself a reversal", which says nothing about whether this row has
		// already BEEN reversed — so a second click took the stock out a second
		// time and wrote a second negative row, and the order line went down
		// twice for one delivery that arrived once.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom-table read of the reversal that may already exist.
		$undone = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM %i WHERE reverses_id = %d LIMIT 1', Tables::receipts(), $receipt_id )
		);

		if ( $undone ) {
			// NOT 'pdwc_already_reversed': that code is the screen's way of saying
			// "the row you clicked is itself a reversal", which is a different
			// thing and a false statement about this row.
			return new \WP_Error( 'pdwc_receipt_undone', __( 'That receipt has already been reversed.', 'purchasedesk-for-woocommerce' ) );
		}

		$line = Orders::get_line( (int) $receipt->line_id );
		if ( ! $line ) {
			return new \WP_Error( 'pdwc_no_line', __( 'The order line for that receipt no longer exists.', 'purchasedesk-for-woocommerce' ) );
		}

		$target  = $receipt->variation_id ? (int) $receipt->variation_id : (int) $receipt->product_id;
		$product = $target ? wc_get_product( $target ) : null;

		if ( ! $product instanceof \WC_Product ) {
			return new \WP_Error( 'pdwc_no_product', __( 'The product on that receipt no longer exists.', 'purchasedesk-for-woocommerce' ) );
		}

		$stocked = self::stock_target( $product );
		$lock_id = $stocked->get_id();
		$qty     = (float) $receipt->qty;

		if ( ! self::acquire( $lock_id ) ) {
			return new \WP_Error( 'pdwc_busy', __( 'Another stock change for this product is still being written. Try again in a moment.', 'purchasedesk-for-woocommerce' ) );
		}

		try {
			// RE-READ inside the lock, as receiving does. The two checks above ran
			// on a snapshot: of two clicks on the same Undo, the second passed
			// "not reversed yet" while the first was still writing, then took the
			// stock out again once the lock was free - and a receipt posted to the
			// same line in between had its quantity overwritten from the stale
			// copy of the line.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom-table read of the reversal that may exist by now.
			$undone = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT id FROM %i WHERE reverses_id = %d LIMIT 1', Tables::receipts(), $receipt_id )
			);
			if ( $undone ) {
				return new \WP_Error( 'pdwc_receipt_undone', __( 'That receipt has already been reversed.', 'purchasedesk-for-woocommerce' ) );
			}

			$line = Orders::get_line( (int) $receipt->line_id );
			if ( ! $line ) {
				return new \WP_Error( 'pdwc_no_line', __( 'The order line for that receipt no longer exists.', 'purchasedesk-for-woocommerce' ) );
			}

			$stocked = self::fresh( $lock_id );
			if ( ! $stocked instanceof \WC_Product ) {
				return new \WP_Error( 'pdwc_no_product', __( 'The product on that receipt no longer exists.', 'purchasedesk-for-woocommerce' ) );
			}

			// The cost is read off this object below, so it is read again too.
			$product = $product->get_id() === $lock_id ? $stocked : self::fresh( $product->get_id() );
			if ( ! $product instanceof \WC_Product ) {
				return new \WP_Error( 'pdwc_no_product', __( 'The product on that receipt no longer exists.', 'purchasedesk-for-woocommerce' ) );
			}

			$before = (float) $stocked->get_stock_quantity();
			$after  = (float) wc_stock_amount( $before - $qty );

			// A product that did not keep stock until this receipt switched it on
			// goes back to NOT keeping stock - when the receipt is all that has
			// happened to it. Taken out as a quantity, its five units left it
			// stock-managed at zero: WooCommerce marked it out of stock and it could
			// no longer be bought, under a notice saying the stock was back where it
			// was. (Receiving has done this for a receipt that fails since 1.0.16;
			// the undo is the same promise.)
			$unmanage = self::unmanaged_before( $receipt, $stocked, $before );

			if ( null !== $unmanage ) {
				$stocked->set_manage_stock( false );
				$stocked->set_stock_quantity( null );
				$stocked->set_stock_status( $unmanage );
				$stocked->save();
			} else {
				$left = self::shift_stock( $stocked, -$qty );
				if ( abs( $left - $after ) > 0.000001 ) {
					$before = (float) wc_stock_amount( $left + $qty );
					$after  = $left;
				}
			}

			// Putting it back when the reversal cannot be completed.
			$put_back = static function () use ( $stocked, $before, $qty, $unmanage ): void {
				if ( null === $unmanage ) {
					self::shift_stock( $stocked, $qty );
					return;
				}
				$stocked->set_manage_stock( true );
				$stocked->set_stock_quantity( $before );
				$stocked->save();
			};

			$recorded = Orders::update_line(
				(int) $receipt->line_id,
				array( 'qty_received' => max( 0.0, (float) $line->qty_received - $qty ) )
			);

			if ( ! $recorded ) {
				// Same contract as receiving: an unrecorded stock change is worse
				// than no stock change.
				$put_back();

				return new \WP_Error( 'pdwc_not_recorded', __( 'The reversal could not be recorded, so it was rolled back.', 'purchasedesk-for-woocommerce' ) );
			}

			// Decided under the lock, from the cost as it stands now.
			$cost_now = Cost::get( $product );
			$restore  = self::cost_to_restore( $receipt, $cost_now, $before );
			// The freight it booked is open again, for the goods still to come.
			$undo_landed = empty( $receipt->landed_unit ) ? array() : array( 'landed_unit' => (float) $receipt->landed_unit );

			$reversal_id = self::log_receipt(
				$undo_landed + array(
					'order_id'     => (int) $receipt->order_id,
					'line_id'      => (int) $receipt->line_id,
					'product_id'   => (int) $receipt->product_id,
					'variation_id' => (int) $receipt->variation_id,
					'qty'          => -$qty,
					'reverses_id'  => $receipt_id,
					'unit_cost'    => (float) $receipt->unit_cost,
					'cost_before'  => $cost_now,
					'stock_before' => $before,
					'stock_after'  => $after,
					'note'         => sprintf(
						/* translators: %d: the id of the receipt being reversed. */
						__( 'Reversal of receipt #%d', 'purchasedesk-for-woocommerce' ),
						$receipt_id
					),
				)
			);

			if ( ! $reversal_id ) {
				// Without its row the reversal could be clicked again and take the
				// stock out a second time: reverses_id is the only thing that says
				// this receipt has been undone.
				Orders::update_line( (int) $receipt->line_id, array( 'qty_received' => (float) $line->qty_received ) );
				$put_back();

				return new \WP_Error( 'pdwc_not_recorded', __( 'The reversal could not be recorded, so it was rolled back.', 'purchasedesk-for-woocommerce' ) );
			}

			$cost_restored = false;
			if ( $restore['restore'] ) {
				$cost_restored = Cost::set(
					$product,
					$restore['cost'],
					array(
						'source' => self::SLUG,
						'reason' => 'receipt_reversal',
						'ref'    => (int) $receipt->order_id,
					)
				);
			}
			self::stamp_cost( $reversal_id, Cost::get( $product ), $cost_restored ? 1 : 0 );

			Suite::stock_moved(
				array(
					'product_id'   => (int) $receipt->product_id,
					'variation_id' => (int) $receipt->variation_id,
					'delta'        => -$qty,
					'from'         => $before,
					'to'           => $after,
					'reason'       => 'goods_receipt',
					'source'       => self::SLUG,
					'ref'          => (int) $receipt->order_id,
					'note'         => __( 'Receipt reversed', 'purchasedesk-for-woocommerce' ),
				)
			);

			// The stock moved back, so the reorder count is stale.
			Reorder::flush_count();

			/**
			 * Fires after a receipt has been reversed.
			 *
			 * @param int   $receipt_id  The original receipt.
			 * @param int   $reversal_id The row written to undo it.
			 * @param array $context     cost_restored (bool), cost_before,
			 *                           cost_after, before/after (stock).
			 */
			do_action(
				'purchasedesk_receipt_reversed',
				$receipt_id,
				$reversal_id,
				array(
					'cost_restored' => $cost_restored,
					'cost_before'   => $cost_now,
					'cost_after'    => Cost::get( $product ),
					'before'        => $before,
					'after'         => $after,
				)
			);

			return array(
				'reversal_id'   => $reversal_id,
				'qty'           => $qty,
				'before'        => $before,
				'after'         => $after,
				'cost_restored' => $cost_restored,
			);
		} finally {
			self::release( $lock_id );
		}
	}

	/**
	 * The purchase order a receipt belongs to, or 0 when there is no such row.
	 */
	public static function order_of( int $receipt_id ): int {
		global $wpdb;

		if ( $receipt_id <= 0 ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom-table read of one row's owner.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT order_id FROM %i WHERE id = %d', Tables::receipts(), $receipt_id ) );
	}

	/**
	 * Receive several lines of one order.
	 *
	 * @param int   $order_id
	 * @param array $quantities line_id => qty. Empty means "everything outstanding".
	 * @param array $seen       line_id => the quantity already received that the
	 *                          caller was looking at. A line that has moved since
	 *                          is refused instead of received a second time (see
	 *                          receive_line_now()); a line not named is not checked.
	 * @return array{received: array, errors: array}
	 */
	public static function receive_order( int $order_id, array $quantities = array(), array $seen = array() ): array {
		$out = array(
			'received' => array(),
			'errors'   => array(),
		);

		foreach ( Orders::lines( $order_id ) as $line ) {
			$id = (int) $line->id;

			if ( $quantities && ! array_key_exists( $id, $quantities ) ) {
				continue;
			}

			$qty = $quantities ? (float) $quantities[ $id ] : Orders::remaining( $line );
			if ( $qty <= 0 ) {
				continue;
			}

			$result = self::receive_line( $id, $qty, array_key_exists( $id, $seen ) ? array( 'expect_received' => (float) $seen[ $id ] ) : array() );

			if ( is_wp_error( $result ) ) {
				$out['errors'][ $id ] = $result->get_error_message();
			} else {
				$out['received'][ $id ] = $result;
			}
		}

		return $out;
	}

	/* --------------------------------------------------------------------- *
	 * Cost
	 * --------------------------------------------------------------------- */

	/**
	 * Write the cost of the units that just arrived, as the product's cost.
	 *
	 * A unit cost of zero writes NOTHING, on purpose. A line stores 0 when the
	 * product had no cost and nobody typed one, so zero on a receipt means "not
	 * entered" far more often than "free of charge" - and booking it would wipe
	 * a real cost with a blank. (A site that records costs only where a zero is
	 * somebody's decision says so through Cost::zero_is_known(); there a
	 * delivery at no charge is booked like any other.)
	 *
	 * @return bool Whether this receipt set the product's cost.
	 */
	private static function apply_cost(
		\WC_Product $product,
		float $unit_cost,
		int $order_id
	): bool {
		if ( $unit_cost < 0 || ( $unit_cost <= 0 && ! Cost::zero_is_known() ) ) {
			return false;
		}

		// Honour the "update the product cost when goods are received" setting.
		// It shipped as a checkbox that changed nothing, so a store keeping its
		// costs from an accountant's import had them silently overwritten by
		// every receipt — the worst kind of bug, because it looks like it worked.
		if ( ! ( new Settings( Bootstrap::core() ) )->is( 'update_cost' ) ) {
			return false;
		}

		return Cost::set(
			$product,
			$unit_cost,
			array(
				'source' => self::SLUG,
				'reason' => 'goods_receipt',
				'ref'    => $order_id,
			)
		);
	}

	/**
	 * Should undoing this receipt put the product's cost back, and to what?
	 *
	 * Only when it is provably the truth:
	 * - the receipt is the one that set the cost (cost_written). A row from
	 *   before this column existed never says so, and is left as it always was;
	 * - the cost is STILL the figure that receipt left. Anything else means a
	 *   person or another delivery has changed it since, and their number wins;
	 * - no later delivery of the same product still stands. A later receipt
	 *   wrote its own cost on top of this one, so the earlier figure is no
	 *   longer what the product cost - even if the two happen to be equal;
	 * - the stock is still what this receipt left. Units have moved in between
	 *   at the cost this receipt left, so the old figure would be a guess at
	 *   what the ones that remain are worth.
	 *
	 * @param object     $receipt   The receipt row being reversed.
	 * @param float|null $cost_now  The product's cost at this moment.
	 * @param float      $stock_now The stock, before this reversal takes it out.
	 * @return array{restore:bool,cost:?float}
	 */
	private static function cost_to_restore( object $receipt, ?float $cost_now, float $stock_now ): array {
		global $wpdb;

		$no = array(
			'restore' => false,
			'cost'    => null,
		);

		if ( empty( $receipt->cost_written ) || null === $receipt->cost_after || null === $cost_now ) {
			return $no;
		}

		if ( abs( (float) $receipt->cost_after - $cost_now ) > 0.000001 ) {
			return $no;
		}

		if ( null === $receipt->stock_after || abs( (float) $receipt->stock_after - $stock_now ) > 0.000001 ) {
			return $no;
		}

		if ( self::has_later_receipt( $receipt ) ) {
			return $no;
		}

		// 2: the product held no cost of its own before the receipt, so the exact
		// way back is to clear the one the receipt wrote (see receive_line_now()).
		$clear = 2 === (int) $receipt->cost_written || null === $receipt->cost_before;

		return array(
			'restore' => true,
			'cost'    => $clear ? null : (float) $receipt->cost_before,
		);
	}

	/**
	 * Does a later delivery of the same product still stand on top of this one?
	 *
	 * @param object $receipt A receipt row.
	 */
	private static function has_later_receipt( object $receipt ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom-table read; must see the receipts as they are now.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i r
				 WHERE r.id > %d AND r.product_id = %d AND r.variation_id = %d AND r.qty > 0
				   AND NOT EXISTS ( SELECT 1 FROM %i u WHERE u.reverses_id = r.id )',
				Tables::receipts(),
				(int) $receipt->id,
				(int) $receipt->product_id,
				(int) $receipt->variation_id,
				Tables::receipts()
			)
		) > 0;
	}

	/**
	 * The stock status to hand a product back with when the receipt being undone
	 * is the one that switched its stock keeping ON - or null when the product
	 * goes on keeping stock and the units are simply taken out.
	 *
	 * Only when that receipt is ALL that has happened to the figure: the stock
	 * is still what the receipt left, and no later delivery stands on it. Units
	 * sold, counted or received since were sold, counted or received under
	 * stock keeping, and switching it off would throw that away.
	 *
	 * @param object      $receipt   The receipt row being reversed.
	 * @param \WC_Product $stocked   The product that holds the stock.
	 * @param float       $stock_now Its stock, before this reversal.
	 */
	private static function unmanaged_before( object $receipt, \WC_Product $stocked, float $stock_now ): ?string {
		// The product's OWN switch, as on the receiving side: managing_stock() is
		// "no" for every product while stock keeping is off store-wide, and the
		// undo then took the units out as a quantity after all (stock keeping on,
		// zero, out of stock - the very state this is here to prevent).
		if ( empty( $receipt->unmanaged_status ) || true !== $stocked->get_manage_stock( 'edit' ) ) {
			return null;
		}

		if ( null === $receipt->stock_after || abs( (float) $receipt->stock_after - $stock_now ) > 0.000001 ) {
			return null;
		}

		if ( self::has_later_receipt( $receipt ) ) {
			return null;
		}

		$status = sanitize_key( (string) $receipt->unmanaged_status );

		return array_key_exists( $status, wc_get_product_stock_status_options() ) ? $status : null;
	}

	/** Why a variable product whose variations all keep their own stock is refused. */
	public static function options_own_stock_message(): string {
		return __( 'Each variation of this product keeps its own stock, so the product itself holds none. Pick the variation instead.', 'purchasedesk-for-woocommerce' );
	}


	/* --------------------------------------------------------------------- *
	 * Plumbing
	 * --------------------------------------------------------------------- */

	/** The product the COST belongs to: the variation when there is one. */
	private static function costed_product( object $line ): ?\WC_Product {
		$target  = $line->variation_id ? (int) $line->variation_id : (int) $line->product_id;
		$product = $target ? wc_get_product( $target ) : null;

		return $product instanceof \WC_Product ? $product : null;
	}

	/**
	 * The product the STOCK belongs to: the parent when a variation defers.
	 * Shared with Adjuster so both writers agree on the target.
	 */
	public static function stock_target( \WC_Product $product ): \WC_Product {
		return self::stocked_product( $product );
	}

	/**
	 * Take the per-product stock mutex. Public so Adjuster serialises against
	 * receiving on the same product rather than racing it.
	 *
	 * Two kinds of id no product has are used for other queues: 0 for writing
	 * drafts from the reorder list, and an order's id with a minus for its freight.
	 *
	 * @param int $product_id What to lock.
	 * @param int $tries      How often to try, a quarter of a second apart.
	 */
	public static function acquire( int $product_id, int $tries = 1 ): bool {
		$locked = self::lock( $product_id );

		while ( ! $locked && --$tries > 0 ) {
			usleep( 250000 );
			$locked = self::lock( $product_id );
		}

		return $locked;
	}

	/** Release the mutex taken by acquire(). */
	public static function release( int $product_id ): void {
		self::unlock( $product_id );
	}

	/**
	 * A product as the DATABASE has it now.
	 *
	 * wc_get_product() alone answers from this request's own cache: loaded before
	 * the lock, the "re-read" under it returned the same old figure, and three
	 * units sold in between came back with the delivery.
	 */
	public static function fresh( int $product_id ): ?\WC_Product {
		clean_post_cache( $product_id );
		$product = wc_get_product( $product_id );

		return $product instanceof \WC_Product ? $product : null;
	}

	/**
	 * Add to (or take from) a product's stock and return what it became.
	 *
	 * One SQL "+ 5", the way WooCommerce books a sale, so neither can overwrite
	 * the other. A product that is only now being switched to keeping stock has no
	 * figure to add to, and one whose store keeps no stock is skipped by
	 * WooCommerce's function: both are written through the object.
	 */
	public static function shift_stock( \WC_Product $stocked, float $delta ): float {
		if ( $stocked->managing_stock() && ! $stocked->get_changes() && is_numeric( $stocked->get_stock_quantity() ) ) {
			return (float) wc_update_product_stock( $stocked, abs( $delta ), $delta < 0 ? 'decrease' : 'increase' );
		}

		$stocked->set_stock_quantity( wc_stock_amount( (float) $stocked->get_stock_quantity() + $delta ) );
		$stocked->save();

		return (float) $stocked->get_stock_quantity();
	}

	/** The product the STOCK belongs to: the parent when a variation defers. */
	private static function stocked_product( \WC_Product $product ): \WC_Product {
		// get_manage_stock(), not managing_stock(): the latter is "no" for every
		// product while stock keeping is off store-wide, and a variation on its
		// product's pool then became its own stock target - while the quantity
		// it reads is still the pool's. A receipt of 5 over a pool of 50 gave
		// the variation a stock of its own of 55 and left the pool at 50; an
		// undo wrote 50 onto the variation and left 55 in the pool.
		if ( 'parent' === $product->get_manage_stock() ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( $parent instanceof \WC_Product ) {
				return $parent;
			}
		}

		return $product;
	}

	/**
	 * Write a history row.
	 *
	 * @return int The row id, or 0 when it could not be written - which the
	 *             caller MUST treat as "the receipt did not happen".
	 */
	private static function log_receipt( array $row, bool &$has_cost_before = false ): int {
		global $wpdb;

		$row['user_id']    = get_current_user_id();
		$row['created_at'] = current_time( 'mysql' );

		$has_cost_before = array_key_exists( 'cost_before', $row );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom-table audit row; never cached.
		$written = $wpdb->insert( Tables::receipts(), $row );

		if ( false === $written && $has_cost_before && false !== stripos( (string) $wpdb->last_error, 'cost_before' ) ) {
			// One more try without the newest column - and ONLY when the column is
			// what the database refused. A site whose database user may not ALTER
			// never got it (the migration could not add it), and receiving must
			// not stop working there: the row is the same history as before
			// 1.0.16, only without a cost to put back on an undo. The caller is
			// told, so it never marks such a row as safe to restore from - "no
			// cost recorded" and "the cost was nothing" look the same. Any other
			// failure is a failure: retried, a receipt would go through that a
			// host running it inside a transaction is entitled to see fail.
			unset( $row['cost_before'] );
			$has_cost_before = false;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- as above.
			$written = $wpdb->insert( Tables::receipts(), $row );
		}

		if ( false === $written && array_key_exists( 'unmanaged_status', $row ) && false !== stripos( (string) $wpdb->last_error, 'unmanaged_status' ) ) {
			// The same allowance for the column after it (after, so that a
			// database missing both sheds them one at a time): without it the
			// receipt is the history it always was, and its undo leaves the
			// product keeping stock, as before.
			unset( $row['unmanaged_status'] );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- as above.
			$written = $wpdb->insert( Tables::receipts(), $row );
		}

		if ( false === $written ) {
			return 0;
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Record on a history row what the product's cost became, and whether that
	 * row is what set it. A separate write because the row has to exist before
	 * the cost may move (see receive_line_now()).
	 */
	private static function stamp_cost( int $receipt_id, ?float $cost_after, int $cost_written ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom-table audit row; never cached.
		$stamped = $wpdb->update(
			Tables::receipts(),
			array(
				'cost_after'   => $cost_after,
				'cost_written' => $cost_written,
			),
			array( 'id' => $receipt_id ),
			array( '%f', '%d' ), // A null cost_after is written as NULL whatever its format.
			array( '%d' )
		);

		if ( false === $stamped && false !== stripos( (string) $wpdb->last_error, 'cost_written' ) ) {
			// A database that never got the 1.0.16 columns (see log_receipt()).
			// "What the cost became" is older than they are and must not be lost
			// with them: the history would read "not recorded" for every receipt.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- as above.
			$wpdb->update(
				Tables::receipts(),
				array( 'cost_after' => $cost_after ),
				array( 'id' => $receipt_id ),
				array( '%f' ),
				array( '%d' )
			);
		}
	}

	private static function lock_key( int $product_id ): string {
		// Derived, never typed: the lock key must track Core::id() or a future
		// derivation change silently hands out a second, unrelated mutex.
		return Bootstrap::core()->id( 'receive_lock_' ) . $product_id;
	}

	/**
	 * Per-PRODUCT mutex.
	 *
	 * A raw INSERT is used rather than add_option() on purpose: add_option
	 * upserts, so under a genuine race both callers would believe they hold the
	 * lock. The unique index on option_name is what makes this atomic — the same
	 * trick the shared migration Runner uses.
	 */
	private static function lock( int $product_id, bool $retry = true ): bool {
		global $wpdb;

		$key = self::lock_key( $product_id );

		$prev = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic lock: relies on the unique index, cannot go through the options API.
		$acquired = (bool) $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)',
				$wpdb->options,
				$key,
				(string) time(),
				'no'
			)
		);
		$wpdb->suppress_errors( $prev );

		if ( $acquired ) {
			return true;
		}

		if ( $retry ) {
			// Read the row DIRECTLY, not through get_option(). The lock row is
			// written by a raw INSERT that never primes the cache, so an earlier
			// miss can leave the key in the persistent `notoptions` cache — and
			// delete_option() does not clear that. get_option() would then keep
			// answering 0, the stale-lock reclaim below would never fire, and a
			// product whose receipt died mid-flight would stay locked forever.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above: the options cache cannot be trusted for this key.
			$held = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $key )
			);

			if ( $held && ( time() - $held ) > self::LOCK_TTL ) {
				self::unlock( $product_id );
				return self::lock( $product_id, false );
			}
		}

		return false;
	}

	private static function unlock( int $product_id ): void {
		global $wpdb;

		$key = self::lock_key( $product_id );

		// Delete directly for the same reason the read is direct, then clear the
		// options cache entry so a later get_option() cannot serve a ghost.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lock row is written by raw INSERT; keep both sides symmetrical.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', $wpdb->options, $key ) );

		wp_cache_delete( $key, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
}
