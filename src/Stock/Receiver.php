<?php
/**
 * Goods receipt — the one place in this plugin that writes stock.
 *
 * Three decisions here were made by looking at what the rest of the suite
 * already does, not by preference:
 *
 * 1. Stock is written through the CRUD object (`set_stock_quantity()` +
 *    `save()`), the same path Stocktake's apply-session uses. The one-line
 *    `wc_update_product_stock()` is atomic at SQL level but bypasses the CRUD
 *    object that Stocktake's backup/undo machinery depends on — and both
 *    plugins write the same field.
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
	 * @param array $args    ['unit_cost' => float, 'note' => string].
	 * @return array|\WP_Error Receipt summary, or an error that is safe to show.
	 */
	public static function receive_line( int $line_id, float $qty, array $args = array() ) {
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

			// Over-delivery is a real thing, but silently inflating stock is worse
			// than making someone edit the ordered quantity first.
			if ( $qty > $remaining ) {
				$qty = $remaining;
			}

			// Re-read stock inside the lock too, for the same reason.
			$stocked = wc_get_product( $stocked->get_id() );
			if ( ! $stocked instanceof \WC_Product ) {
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
			if ( $stocked->is_type( 'variable' ) && ! $stocked->managing_stock() ) {
				return new \WP_Error( 'pdwc_variable', __( 'Pick a specific variation — a variable product does not hold stock itself.', 'purchasedesk-for-woocommerce' ) );
			}

			$before = $stocked->get_stock_quantity();
			if ( ! $stocked->managing_stock() ) {
				$stocked->set_manage_stock( true );
				$before = null === $before ? 0 : $before;
			}
			$before = (float) $before;
			$after  = (float) wc_stock_amount( $before + $qty );

			// How many units this COST applies to, read BEFORE the stock write.
			// Null when the costed product has no stock figure of its own (a
			// variation deferring to its parent) — see weighted_average().
			$cost_basis = self::cost_basis_qty( $costed, $stocked, $before );

			$stocked->set_stock_quantity( $after );
			$stocked->save();

			// If the ledger write fails we must NOT leave inflated stock behind —
			// the line would still read as outstanding and the same delivery could
			// be received again. Compensate and report instead.
			$recorded = Orders::update_line( $line_id, array( 'qty_received' => (float) $line->qty_received + $qty ) );

			if ( ! $recorded ) {
				$stocked->set_stock_quantity( $before );
				$stocked->save();

				return new \WP_Error(
					'pdwc_not_recorded',
					__( 'The stock change could not be recorded, so it was rolled back. Nothing was received.', 'purchasedesk-for-woocommerce' )
				);
			}

			$unit_cost = isset( $args['unit_cost'] ) ? (float) wc_format_decimal( $args['unit_cost'] ) : (float) $line->unit_cost;
			self::apply_cost( $costed, $cost_basis, $qty, $unit_cost, (int) $order->id );

			$receipt_id = self::log_receipt(
				array(
					'order_id'     => (int) $order->id,
					'line_id'      => $line_id,
					'product_id'   => (int) $line->product_id,
					'variation_id' => (int) $line->variation_id,
					'qty'          => $qty,
					'unit_cost'    => $unit_cost,
					// What the product's cost became AFTER this delivery. Logged
					// after apply_cost() ran, so on Pro it captures the blended
					// figure — which is the only way a merchant can see what
					// weighted-average costing actually did.
					'cost_after'   => Cost::get( $costed ),
					'stock_before' => $before,
					'stock_after'  => $after,
					'note'         => isset( $args['note'] ) ? sanitize_text_field( $args['note'] ) : '',
				)
			);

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

			/**
			 * Fires after a line has been received and stock written.
			 *
			 * @param int   $line_id
			 * @param float $qty
			 * @param array $context
			 */
			do_action(
				'purchasedesk_line_received',
				$line_id,
				$qty,
				array(
					'order_id'   => (int) $order->id,
					'receipt_id' => $receipt_id,
					'before'     => $before,
					'after'      => $after,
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
	 * Cost is deliberately NOT recalculated: the honest arithmetic would need
	 * every subsequent receipt replayed, and quietly writing an approximation
	 * into a figure other plugins read would be worse than leaving it. The UI
	 * says so out loud.
	 *
	 * @return array|\WP_Error
	 */
	public static function reverse_receipt( int $receipt_id ) {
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
			$stocked = wc_get_product( $lock_id );
			if ( ! $stocked instanceof \WC_Product ) {
				return new \WP_Error( 'pdwc_no_product', __( 'The product on that receipt no longer exists.', 'purchasedesk-for-woocommerce' ) );
			}

			$before = (float) $stocked->get_stock_quantity();
			$after  = (float) wc_stock_amount( $before - $qty );

			$stocked->set_stock_quantity( $after );
			$stocked->save();

			$recorded = Orders::update_line(
				(int) $receipt->line_id,
				array( 'qty_received' => max( 0.0, (float) $line->qty_received - $qty ) )
			);

			if ( ! $recorded ) {
				// Same contract as receiving: an unrecorded stock change is worse
				// than no stock change.
				$stocked->set_stock_quantity( $before );
				$stocked->save();

				return new \WP_Error( 'pdwc_not_recorded', __( 'The reversal could not be recorded, so it was rolled back.', 'purchasedesk-for-woocommerce' ) );
			}

			$reversal_id = self::log_receipt(
				array(
					'order_id'     => (int) $receipt->order_id,
					'line_id'      => (int) $receipt->line_id,
					'product_id'   => (int) $receipt->product_id,
					'variation_id' => (int) $receipt->variation_id,
					'qty'          => -$qty,
					'reverses_id'  => $receipt_id,
					'unit_cost'    => (float) $receipt->unit_cost,
					'cost_after'   => Cost::get( $product ),
					'stock_before' => $before,
					'stock_after'  => $after,
					'note'         => sprintf(
						/* translators: %d: the id of the receipt being reversed. */
						__( 'Reversal of receipt #%d', 'purchasedesk-for-woocommerce' ),
						$receipt_id
					),
				)
			);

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

			/**
			 * Fires after a receipt has been reversed.
			 *
			 * @param int $receipt_id  The original receipt.
			 * @param int $reversal_id The row written to undo it.
			 */
			do_action( 'purchasedesk_receipt_reversed', $receipt_id, $reversal_id );

			return array(
				'reversal_id' => $reversal_id,
				'qty'         => $qty,
				'before'      => $before,
				'after'       => $after,
			);
		} finally {
			self::release( $lock_id );
		}
	}

	/**
	 * Receive several lines of one order.
	 *
	 * @param int   $order_id
	 * @param array $quantities line_id => qty. Empty means "everything outstanding".
	 * @return array{received: array, errors: array}
	 */
	public static function receive_order( int $order_id, array $quantities = array() ): array {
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

			$result = self::receive_line( $id, $qty );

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
	 * Write the cost of the units that just arrived.
	 *
	 * Free records what this delivery cost (last cost). Pro can value the whole
	 * on-hand quantity instead.
	 */
	private static function apply_cost( \WC_Product $product, ?float $cost_basis, float $qty, float $unit_cost, int $order_id ): void {
		if ( $unit_cost <= 0 ) {
			return;
		}

		// Honour the "update the product cost when goods are received" setting.
		// It shipped as a checkbox that changed nothing, so a store keeping its
		// costs from an accountant's import had them silently overwritten by
		// every receipt — the worst kind of bug, because it looks like it worked.
		if ( ! ( new Settings( Bootstrap::core() ) )->is( 'update_cost' ) ) {
			return;
		}

		$new_cost = $unit_cost;


		Cost::set(
			$product,
			$new_cost,
			array(
				'source' => self::SLUG,
				'reason' => 'goods_receipt',
				'ref'    => $order_id,
			)
		);
	}


	/* --------------------------------------------------------------------- *
	 * Plumbing
	 * --------------------------------------------------------------------- */

	/**
	 * How many units the cost being written applies to, read BEFORE the receipt.
	 *
	 * Only meaningful when the costed product is the one holding the stock. A
	 * variation that defers stock to its parent shares that figure with every
	 * sibling, so there is no quantity that belongs to this cost — null says so
	 * rather than inventing one.
	 *
	 * @param \WC_Product $costed  The product the cost is written to.
	 * @param \WC_Product $stocked The product the stock is written to.
	 * @param float       $before  $stocked's quantity before the receipt.
	 */
	private static function cost_basis_qty( \WC_Product $costed, \WC_Product $stocked, float $before ): ?float {
		return $costed->get_id() === $stocked->get_id() ? $before : null;
	}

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
	 */
	public static function acquire( int $product_id ): bool {
		return self::lock( $product_id );
	}

	/** Release the mutex taken by acquire(). */
	public static function release( int $product_id ): void {
		self::unlock( $product_id );
	}

	/** The product the STOCK belongs to: the parent when a variation defers. */
	private static function stocked_product( \WC_Product $product ): \WC_Product {
		if ( 'parent' === $product->managing_stock() ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( $parent instanceof \WC_Product ) {
				return $parent;
			}
		}

		return $product;
	}

	private static function log_receipt( array $row ): int {
		global $wpdb;

		$row['user_id']    = get_current_user_id();
		$row['created_at'] = current_time( 'mysql' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom-table audit row; never cached.
		$wpdb->insert( Tables::receipts(), $row );

		return (int) $wpdb->insert_id;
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
