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

use ErenLabs\PurchaseDesk\Bootstrap;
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

	/** How many orders overdue() is the first twenty of. */
	public static function overdue_count(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom-table count for a dashboard tile.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE status IN (%s, %s) AND expected_date IS NOT NULL AND expected_date < %s',
				Tables::orders(),
				Orders::STATUS_ORDERED,
				Orders::STATUS_PARTIAL,
				current_time( 'Y-m-d' )
			)
		);
	}

	/** Orders whose expected date has passed but which are not fully received: the oldest twenty. */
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

	/** Has a delivery ever been booked in? The first-run guide ends there. */
	public static function anything_received(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-row existence probe on a custom table.
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', Tables::receipts() ) );
	}

	/** Receipts in the last N days, as a count — free of any money figure. */
	public static function receipt_count( int $days = 30 ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				// A receipt that was undone is not a delivery, and neither is the
				// undo: the deliveries of the period are its receipts that still
				// stand. (Netted as +1 / -1 instead, a receipt from before the
				// period undone inside it made the tile read "-1 goods receipts".)
				'SELECT COUNT(*) FROM %i r WHERE r.qty > 0 AND r.created_at >= %s AND NOT EXISTS ( SELECT 1 FROM %i u WHERE u.reverses_id = r.id )',
				Tables::receipts(),
				// Local clock: created_at is written by current_time( 'mysql' ).
				wp_date( 'Y-m-d H:i:s', time() - ( max( 1, $days ) * DAY_IN_SECONDS ) ),
				Tables::receipts()
			)
		);
	}

	/**
	 * What each delivery of a product cost, newest first.
	 *
	 * The answer to "is this supplier's price creeping?" — a question whose
	 * shipped answer elsewhere is "export to CSV and compare in Excel".
	 *
	 * @return object[] receipt rows (created_at, qty, unit_cost, cost_after,
	 *                  cost_written, stock_before, ...) with the order's reference.
	 */
	public static function cost_history( int $product_id, int $limit = 10 ): array {
		global $wpdb;

		if ( $product_id <= 0 ) {
			return array();
		}

		// r.* rather than a column list: a reader must not break on a site where
		// the newest column could not be added (see Receiver::log_receipt()).
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT r.*, o.reference, o.id AS order_id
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
				// A negative row is a receipt being undone, not goods arriving.
				'label'   => (float) $row->qty < 0
					? __( 'Receipt reversed', 'purchasedesk-for-woocommerce' )
					: ( $row->reference
						? sprintf(
							/* translators: %s: purchase order reference. */
							__( 'Received on %s', 'purchasedesk-for-woocommerce' ),
							$row->reference
						)
						: __( 'Goods received', 'purchasedesk-for-woocommerce' ) ),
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


	/* --------------------------------------------------------------------- *
	 * The pipeline: what is coming, and what is stuck
	 * --------------------------------------------------------------------- */

	/**
	 * Open orders whose expected date falls inside the next N days.
	 *
	 * The counterpart to overdue(). A dashboard that shows only what is LATE
	 * answers yesterday's question; the one a buyer opens in the morning is
	 * "what lands this week". The data was already in the column — nothing read
	 * it forwards.
	 *
	 * @return object[] Order rows, each carrying an added `outstanding` unit count.
	 */
	public static function arriving( int $days = 7, int $limit = 20 ): array {
		global $wpdb;

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT o.*,
				        COALESCE( ( SELECT SUM( l.qty_ordered - l.qty_received ) FROM %i l
				                     WHERE l.order_id = o.id AND ( l.qty_ordered - l.qty_received ) > 0 ), 0 ) AS outstanding
				 FROM %i o
				 WHERE o.status IN (%s, %s)
				   AND o.expected_date IS NOT NULL
				   AND o.expected_date >= %s
				   AND o.expected_date <= %s
				 ORDER BY o.expected_date ASC, o.id ASC
				 LIMIT %d',
				Tables::lines(),
				Tables::orders(),
				Orders::STATUS_ORDERED,
				Orders::STATUS_PARTIAL,
				current_time( 'Y-m-d' ),
				self::horizon( $days ),
				max( 1, min( 50, $limit ) )
			)
		);
	}

	/** How many open orders land inside that same window. */
	public static function arriving_count( int $days = 7 ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i
				 WHERE status IN (%s, %s)
				   AND expected_date IS NOT NULL
				   AND expected_date >= %s
				   AND expected_date <= %s',
				Tables::orders(),
				Orders::STATUS_ORDERED,
				Orders::STATUS_PARTIAL,
				current_time( 'Y-m-d' ),
				self::horizon( $days )
			)
		);
	}

	/**
	 * How many open orders carry an expected date at all.
	 *
	 * Lets "nothing arriving this week" say which kind of nothing it is. Zero
	 * because the week is clear and zero because nobody fills the date in look
	 * identical on a tile and mean opposite things — the same distinction
	 * Reorder::has_any_points() exists to draw.
	 */
	public static function dated_open_count(): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE status IN (%s, %s) AND expected_date IS NOT NULL',
				Tables::orders(),
				Orders::STATUS_ORDERED,
				Orders::STATUS_PARTIAL
			)
		);
	}

	/**
	 * Drafts, least-recently-touched first.
	 *
	 * A purchase order raised and never sent is the quietest failure this plugin
	 * has: it reads as work done, the stock never comes, and the reorder list
	 * keeps asking for the same products because a draft is not "on order".
	 *
	 * @return object[] Order rows, each carrying an added `line_count`.
	 */
	public static function drafts( int $limit = 6 ): array {
		global $wpdb;

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT o.*,
				        ( SELECT COUNT(*) FROM %i l WHERE l.order_id = o.id ) AS line_count
				 FROM %i o
				 WHERE o.status = %s
				 ORDER BY o.updated_at ASC, o.id ASC
				 LIMIT %d',
				Tables::lines(),
				Tables::orders(),
				Orders::STATUS_DRAFT,
				max( 1, min( 50, $limit ) )
			)
		);
	}

	/**
	 * Open-order load per supplier: how many orders, how many units, how late.
	 *
	 * Counts and quantities only — the money view of the same question is the
	 * Pro report. This one answers "who am I waiting on", which is an
	 * operational question a free build has no reason to withhold.
	 *
	 * @return array<int, array{supplier_id:int,orders:int,outstanding:float,late:int,next_date:string}>
	 */
	public static function supplier_load( int $limit = 6 ): array {
		global $wpdb;

		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT o.supplier_id,
				        COUNT( DISTINCT o.id ) AS orders,
				        COALESCE( SUM( GREATEST( l.qty_ordered - l.qty_received, 0 ) ), 0 ) AS outstanding,
				        COUNT( DISTINCT CASE WHEN o.expected_date IS NOT NULL AND o.expected_date < %s THEN o.id END ) AS late,
				        MIN( o.expected_date ) AS next_date
				 FROM %i o LEFT JOIN %i l ON l.order_id = o.id
				 WHERE o.status IN (%s, %s)
				 GROUP BY o.supplier_id
				 ORDER BY outstanding DESC, orders DESC, o.supplier_id ASC
				 LIMIT %d',
				current_time( 'Y-m-d' ),
				Tables::orders(),
				Tables::lines(),
				Orders::STATUS_ORDERED,
				Orders::STATUS_PARTIAL,
				max( 1, min( 20, $limit ) )
			)
		);

		$out = array();

		foreach ( $rows as $row ) {
			$out[] = array(
				'supplier_id' => (int) $row->supplier_id,
				'orders'      => (int) $row->orders,
				'outstanding' => (float) $row->outstanding,
				'late'        => (int) $row->late,
				'next_date'   => (string) $row->next_date,
			);
		}

		return $out;
	}

	/**
	 * What the catalogue still owes the buyer: the two fields without which the
	 * reorder list and the purchase-order form cannot do their job.
	 *
	 * Three COUNT(DISTINCT) walks over postmeta, so it is cached for a minute —
	 * the same trade Reorder::due_count() makes, and for the same reason: a
	 * dashboard figure that is sixty seconds stale is fine, a dashboard that
	 * takes ten seconds is not.
	 *
	 * @return array{total:int,no_point:int,no_supplier:int}
	 */
	public static function setup_gaps(): array {
		$key    = Bootstrap::core()->id( 'setup_gaps' );
		$cached = get_transient( $key );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$gaps = array(
			'total'       => Planning::count(),
			'no_point'    => Planning::unplanned_count(),
			'no_supplier' => Planning::unsupplied_count(),
		);

		set_transient( $key, $gaps, MINUTE_IN_SECONDS );

		return $gaps;
	}

	/**
	 * Drop the cached gap figures after anything that fills those fields in.
	 *
	 * Sixty seconds of staleness is fine on a dashboard nobody just acted on.
	 * It is not fine straight after a planning save: the merchant has just
	 * filled in fifty reorder points, and a panel still claiming they are
	 * missing reads as "the save did not work".
	 */
	public static function flush_gaps(): void {
		delete_transient( Bootstrap::core()->id( 'setup_gaps' ) );
	}

	/**
	 * The last day of an N-day window that starts today, on the site's clock.
	 *
	 * expected_date is a DATE written from current_time(), so the window has to
	 * be built from the same clock. Adding days to a UTC timestamp instead put
	 * the boundary a day out for every shop east of Greenwich after 21:00.
	 */
	private static function horizon( int $days ): string {
		return gmdate(
			'Y-m-d',
			(int) strtotime( current_time( 'Y-m-d' ) . ' +' . max( 0, $days ) . ' days' )
		);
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
