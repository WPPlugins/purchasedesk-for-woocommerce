<?php
/**
 * Stock changes that are not a purchase receipt: damage, loss, customer
 * returns, corrections, found stock.
 *
 * Without this a store that installs only PurchaseDesk can bring stock IN but
 * has no honest way to take it OUT again — so the first broken carton turns
 * into someone editing the product screen with no record of why.
 *
 * It deliberately reuses Receiver's proven machinery: the same per-product
 * mutex, the same WooCommerce CRUD write path, the same suite movement event.
 * Two ways of writing stock in one plugin would be two things to keep correct.
 *
 * @package ErenLabs\PurchaseDesk
 */

namespace ErenLabs\PurchaseDesk\Stock;

use ErenLabs\PurchaseDesk\Data\Reorder;
use ErenLabs\PurchaseDesk\Data\Tables;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem\Cost;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem\Suite;

defined( 'ABSPATH' ) || exit;

final class Adjuster {

	private const SLUG = 'purchasedesk-for-woocommerce';

	/**
	 * Why stock moved. Some reasons say which way it went (see direction()); for
	 * the others the caller states it.
	 */
	public static function reasons(): array {
		return array(
			'damage'     => __( 'Damaged', 'purchasedesk-for-woocommerce' ),
			'loss'       => __( 'Lost or stolen', 'purchasedesk-for-woocommerce' ),
			'return_in'  => __( 'Customer return (back into stock)', 'purchasedesk-for-woocommerce' ),
			'return_out' => __( 'Returned to supplier', 'purchasedesk-for-woocommerce' ),
			'found'      => __( 'Found / recount', 'purchasedesk-for-woocommerce' ),
			'correction' => __( 'Manual correction', 'purchasedesk-for-woocommerce' ),
		);
	}

	/**
	 * Which way a reason moves stock: 'in', 'out', or null when it can be either.
	 *
	 * "Customer return (back into stock)" with the direction box left on "Remove"
	 * took the returned goods out a second time.
	 */
	public static function direction( string $reason ): ?string {
		$known = array(
			'damage'     => 'out',
			'loss'       => 'out',
			'return_in'  => 'in',
			'return_out' => 'out',
		);

		return $known[ $reason ] ?? null;
	}

	public static function sanitize_reason( $reason ): string {
		$reason = sanitize_key( (string) $reason );

		return array_key_exists( $reason, self::reasons() ) ? $reason : 'correction';
	}

	/**
	 * Apply a signed stock change.
	 *
	 * @param int    $product_id Product or variation.
	 * @param float  $delta      Signed: negative removes stock.
	 * @param string $reason     One of reasons().
	 * @param string $note       Free text for the audit row.
	 * @return array|\WP_Error
	 */
	public static function adjust( int $product_id, float $delta, string $reason, string $note = '' ) {
		$product = $product_id ? wc_get_product( $product_id ) : null;
		if ( ! $product instanceof \WC_Product ) {
			return new \WP_Error( 'pdwc_no_product', __( 'That product no longer exists.', 'purchasedesk-for-woocommerce' ) );
		}

		if ( $product->is_type( 'variable' ) ) {
			return new \WP_Error( 'pdwc_variable', __( 'Pick a specific variation — a variable product does not hold stock itself.', 'purchasedesk-for-woocommerce' ) );
		}

		$delta = (float) wc_stock_amount( $delta );
		if ( 0.0 === $delta ) {
			return new \WP_Error( 'pdwc_bad_qty', __( 'Enter how many units to add or remove.', 'purchasedesk-for-woocommerce' ) );
		}

		$reason = self::sanitize_reason( $reason );
		$way    = self::direction( $reason );
		if ( null !== $way && ( 'in' === $way ) !== ( $delta > 0 ) ) {
			return new \WP_Error( 'pdwc_direction', __( 'That reason moves stock the other way: a customer return adds to stock; damaged, lost and returned to supplier take it out. Nothing was changed.', 'purchasedesk-for-woocommerce' ) );
		}

		// Stock lives on the parent when a variation defers to it — the same
		// rule receiving follows.
		$stocked = Receiver::stock_target( $product );
		$lock_id = $stocked->get_id();

		if ( ! Receiver::acquire( $lock_id ) ) {
			return new \WP_Error( 'pdwc_busy', __( 'Another stock change for this product is still being written. Try again in a moment.', 'purchasedesk-for-woocommerce' ) );
		}

		try {
			$stocked = Receiver::fresh( $lock_id );
			if ( ! $stocked instanceof \WC_Product ) {
				return new \WP_Error( 'pdwc_no_product', __( 'That product no longer exists.', 'purchasedesk-for-woocommerce' ) );
			}

			$before = $stocked->get_stock_quantity();
			if ( ! $stocked->managing_stock() ) {
				$stocked->set_manage_stock( true );
				$before = null === $before ? 0 : $before;
			}
			$before = (float) $before;
			$after  = (float) wc_stock_amount( $before + $delta );

			// Refuse to invent negative stock silently. A store CAN go negative
			// through overselling, but an adjustment that would push it there is
			// almost always a typo, and a wrong write-off is expensive to unpick.
			if ( $after < 0 && $before >= 0 ) {
				return new \WP_Error(
					'pdwc_negative',
					sprintf(
						/* translators: 1: requested quantity, 2: quantity in stock. */
						__( 'That would remove %1$s units but only %2$s are in stock.', 'purchasedesk-for-woocommerce' ),
						abs( $delta ),
						$before
					)
				);
			}

			$left = Receiver::shift_stock( $stocked, $delta );
			if ( abs( $left - $after ) > 0.000001 ) {
				// Sold in the moment between the read and the write: log the truth.
				$before = (float) wc_stock_amount( $left - $delta );
				$after  = $left;
			}

			$id = self::log(
				array(
					'product_id'   => $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id(),
					'variation_id' => $product->is_type( 'variation' ) ? $product->get_id() : 0,
					'delta'        => $delta,
					'reason'       => $reason,
					'stock_before' => $before,
					'stock_after'  => $after,
					'unit_cost'    => Cost::get( $product ),
					'note'         => sanitize_text_field( $note ),
				)
			);

			if ( ! $id ) {
				// Same contract as receiving: an unrecorded stock change is worse
				// than no stock change, so put it back.
				Receiver::shift_stock( $stocked, -$delta );

				return new \WP_Error( 'pdwc_not_recorded', __( 'The stock change could not be recorded, so it was rolled back.', 'purchasedesk-for-woocommerce' ) );
			}

			Suite::stock_moved(
				array(
					'product_id'   => $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id(),
					'variation_id' => $product->is_type( 'variation' ) ? $product->get_id() : 0,
					'delta'        => $delta,
					'from'         => $before,
					'to'           => $after,
					'reason'       => self::movement_reason( $reason ),
					'source'       => self::SLUG,
					'ref'          => $id,
					'note'         => $note,
				)
			);

			// A stock change is exactly what makes the reorder count stale.
			Reorder::flush_count();

			/**
			 * Fires after a stock adjustment has been written.
			 *
			 * @param int   $id      Adjustment row id.
			 * @param array $context Product, delta, reason and levels.
			 */
			do_action(
				'purchasedesk_stock_adjusted',
				$id,
				array(
					'product_id' => $product->get_id(),
					'delta'      => $delta,
					'reason'     => $reason,
					'before'     => $before,
					'after'      => $after,
				)
			);

			return array(
				'id'     => $id,
				'delta'  => $delta,
				'before' => $before,
				'after'  => $after,
				'reason' => $reason,
			);
		} finally {
			Receiver::release( $lock_id );
		}
	}

	/** Map our reason onto the suite bus vocabulary (docs/ECOSYSTEM.md). */
	private static function movement_reason( string $reason ): string {
		if ( 'return_in' === $reason || 'return_out' === $reason ) {
			return 'return';
		}

		return 'manual';
	}

	/** How many adjustments exist, so a list can page rather than silently truncate. */
	public static function history_count( int $product_id = 0 ): int {
		global $wpdb;

		if ( $product_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom-table count.
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE product_id = %d OR variation_id = %d',
					Tables::adjustments(),
					$product_id,
					$product_id
				)
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom-table count.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Tables::adjustments() ) );
	}

	/** @return object[] */
	public static function history( int $limit = 100, int $product_id = 0, int $offset = 0 ): array {
		global $wpdb;

		$limit  = max( 1, min( 500, $limit ) );
		$offset = max( 0, $offset );

		if ( $product_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom-table audit read.
			return (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE product_id = %d OR variation_id = %d ORDER BY id DESC LIMIT %d OFFSET %d',
					Tables::adjustments(),
					$product_id,
					$product_id,
					$limit,
					$offset
				)
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom-table audit read.
		return (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d OFFSET %d', Tables::adjustments(), $limit, $offset )
		);
	}

	private static function log( array $row ): int {
		global $wpdb;

		$row['user_id']    = get_current_user_id();
		$row['created_at'] = current_time( 'mysql' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom-table audit row; never cached.
		$wpdb->insert( Tables::adjustments(), $row );

		return (int) $wpdb->insert_id;
	}
}
