<?php
/**
 * The numbers behind the dashboard.
 *
 * Everything here is OPERATIONAL — counts, states and a recent-activity feed —
 * rather than financial. That split is deliberate: the free build gets a
 * dashboard that answers "what needs me today" without carrying any of the
 * money analytics that belong to the paid tier, so there is nothing to grey out
 * and no locked surface (wp.org Guideline 5).
 *
 * @package ErenLabs\PurchaseDesk
 */

namespace ErenLabs\PurchaseDesk\Data;

use ErenLabs\PurchaseDesk\Stock\Adjuster;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- custom-table plugin: these
// aggregate our own tables, every query is prepare()d with %i identifiers, and a
// cached dashboard figure would be a stale dashboard figure.

final class Insights {

	/**
	 * Counts by order status, plus the two that matter operationally.
	 *
	 * @return array<string, int>
	 */
	public static function order_counts(): array {
		global $wpdb;

		$rows = (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i GROUP BY status', Tables::orders() )
		);

		$counts = array_fill_keys( array_keys( Orders::statuses() ), 0 );

		foreach ( $rows as $row ) {
			$counts[ $row->status ] = (int) $row->n;
		}

		// Through the one definition, so this cannot drift from count_by_status().
		$counts[ Orders::STATUS_OPEN ] = 0;
		foreach ( Orders::open_statuses() as $open_status ) {
			$counts[ Orders::STATUS_OPEN ] += (int) ( $counts[ $open_status ] ?? 0 );
		}

		return $counts;
	}

	/** How many units are still outstanding across every open order. */
	public static function outstanding_units(): float {
		global $wpdb;

		return (float) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT SUM( l.qty_ordered - l.qty_received )
				 FROM %i l INNER JOIN %i o ON o.id = l.order_id
				 WHERE o.status IN (%s, %s) AND ( l.qty_ordered - l.qty_received ) > 0',
				Tables::lines(),
				Tables::orders(),
				Orders::STATUS_ORDERED,
				Orders::STATUS_PARTIAL
			)
		);
	}

	/** Orders whose expected date has passed but which are not fully received. */
	public static function overdue(): array {
		global $wpdb;

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i
				 WHERE status IN (%s, %s)
				   AND expected_date IS NOT NULL
				   AND expected_date < %s
				 ORDER BY expected_date ASC
				 LIMIT 20',
				Tables::orders(),
				Orders::STATUS_ORDERED,
				Orders::STATUS_PARTIAL,
				current_time( 'Y-m-d' )
			)
		);
	}

	/** Receipts in the last N days, as a count — free of any money figure. */
	public static function receipt_count( int $days = 30 ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE created_at >= %s',
				Tables::receipts(),
				// Local clock: created_at is written by current_time( 'mysql' ).
				wp_date( 'Y-m-d H:i:s', time() - ( max( 1, $days ) * DAY_IN_SECONDS ) )
			)
		);
	}

	/**
	 * What each delivery of a product cost, newest first.
	 *
	 * The answer to "is this supplier's price creeping?" — a question whose
	 * shipped answer elsewhere is "export to CSV and compare in Excel".
	 *
	 * @return object[] rows of created_at, reference, qty, unit_cost, cost_after
	 */
	public static function cost_history( int $product_id, int $limit = 10 ): array {
		global $wpdb;

		if ( $product_id <= 0 ) {
			return array();
		}

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT r.created_at, r.qty, r.unit_cost, r.cost_after, r.stock_before, o.reference, o.id AS order_id
				 FROM %i r LEFT JOIN %i o ON o.id = r.order_id
				 WHERE r.product_id = %d OR r.variation_id = %d
				 ORDER BY r.id DESC
				 LIMIT %d',
				Tables::receipts(),
				Tables::orders(),
				$product_id,
				$product_id,
				max( 1, min( 100, $limit ) )
			)
		);
	}

	/**
	 * One merged activity feed: receipts and adjustments, newest first.
	 *
	 * Two tables, one story — a merchant asking "what happened to this stock"
	 * should not have to know which of our screens recorded it.
	 *
	 * @return array<int, array{when:string,kind:string,label:string,qty:float,product:string,user:string,ref:int}>
	 */
	public static function activity( int $limit = 12 ): array {
		global $wpdb;

		$limit = max( 1, min( 50, $limit ) );

		$receipts = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT r.id, r.created_at, r.qty, r.product_id, r.variation_id, r.user_id, r.order_id, o.reference
				 FROM %i r LEFT JOIN %i o ON o.id = r.order_id
				 ORDER BY r.id DESC LIMIT %d',
				Tables::receipts(),
				Tables::orders(),
				$limit
			)
		);

		$adjustments = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, created_at, delta, reason, product_id, variation_id, user_id
				 FROM %i ORDER BY id DESC LIMIT %d',
				Tables::adjustments(),
				$limit
			)
		);

		$reasons = Adjuster::reasons();
		$feed    = array();

		foreach ( $receipts as $row ) {
			$feed[] = array(
				'when'    => (string) $row->created_at,
				'kind'    => 'receipt',
				'label'   => $row->reference
					? sprintf(
						/* translators: %s: purchase order reference. */
						__( 'Received on %s', 'purchasedesk-for-woocommerce' ),
						$row->reference
					)
					: __( 'Goods received', 'purchasedesk-for-woocommerce' ),
				'qty'     => (float) $row->qty,
				'product' => self::product_name( $row ),
				'user'    => self::user_name( (int) $row->user_id ),
				'ref'     => (int) $row->order_id,
			);
		}

		foreach ( $adjustments as $row ) {
			$feed[] = array(
				'when'    => (string) $row->created_at,
				'kind'    => 'adjustment',
				'label'   => $reasons[ $row->reason ] ?? $row->reason,
				'qty'     => (float) $row->delta,
				'product' => self::product_name( $row ),
				'user'    => self::user_name( (int) $row->user_id ),
				'ref'     => 0,
			);
		}

		usort(
			$feed,
			static function ( $a, $b ) {
				return strcmp( $b['when'], $a['when'] );
			}
		);

		return array_slice( $feed, 0, $limit );
	}

	/**
	 * A product deleted after the movement was recorded still has history, and
	 * that history is the whole point of an audit trail — so say plainly that
	 * the product is gone rather than printing a bare id nobody can act on.
	 */
	private static function product_name( object $row ): string {
		$target  = ! empty( $row->variation_id ) ? (int) $row->variation_id : (int) $row->product_id;
		$product = $target ? wc_get_product( $target ) : null;

		if ( $product instanceof \WC_Product ) {
			return $product->get_name();
		}

		return sprintf(
			/* translators: %d: product id. */
			__( 'Deleted product (#%d)', 'purchasedesk-for-woocommerce' ),
			$target
		);
	}

	private static function user_name( int $user_id ): string {
		$user = $user_id ? get_userdata( $user_id ) : null;

		return $user ? $user->display_name : '—';
	}
}
