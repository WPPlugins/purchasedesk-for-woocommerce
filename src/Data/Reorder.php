<?php
/**
 * The reorder list: products at or below their reorder point.
 *
 * Visibility of what needs buying is the reason the plugin is worth
 * installing: what is low, what is already on its way, and what a draft order
 * already holds. The list reads; it never orders anything itself.
 *
 * @package ErenLabs\PurchaseDesk
 */

namespace ErenLabs\PurchaseDesk\Data;

use ErenLabs\PurchaseDesk\Bootstrap;

use ErenLabs\PurchaseDesk\Product\Fields;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem\Suite;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem\VariableStock;

defined( 'ABSPATH' ) || exit;

final class Reorder {

	/**
	 * Products that genuinely need buying: stock at or below the reorder point,
	 * AND not already covered by what is on its way, AND not snoozed.
	 *
	 * @param bool $include_snoozed Show snoozed rows too (the "Show snoozed" toggle).
	 * @return array<int, array{
	 *   product_id:int, name:string, sku:string, stock:float,
	 *   reorder_point:float, on_order:float, on_draft:float, suggested_qty:float,
	 *   min_order_qty:float, supplier_id:int, supplier:string, snoozed_until:int
	 * }>
	 */
	public static function due( bool $include_snoozed = false ): array {
		$ids = get_posts(
			array(
				'post_type'      => array( 'product', 'product_variation' ),
				'post_status'    => 'publish',
				'posts_per_page' => (int) apply_filters( 'purchasedesk_reorder_scan_cap', 2000 ),
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- reorder scan is an admin-triggered report, not a front-end query.
					array(
						'key'     => Fields::META_REORDER,
						'compare' => 'EXISTS',
					),
				),
			)
		);

		// One read each for the posts and their meta, instead of two per product
		// inside wc_get_product() below: with the minute-long count expired, the
		// dashboard spent a third of a second here on 176 products.
		_prime_post_caches( array_map( 'intval', $ids ), true, true );

		$out      = array();
		$on_order = self::on_order();
		$on_draft = self::on_draft();
		$snoozed  = self::snoozed();

		// A variation with a reorder point of its own is found TWICE: through its
		// variable product, which fans out to it below, and by the scan itself.
		// The variation panel invites exactly that ("leave empty to inherit"), and
		// the second row doubled the dashboard count, the list, and whatever is
		// ordered from it. One row per product.
		$seen = array();

		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}

			$point = (float) get_post_meta( $id, Fields::META_REORDER, true );

			// A variable PARENT reports managing_stock() === false while each of
			// its variations tracks its own stock. Skipping it there made the whole
			// list blind to variable products: the parent was ineligible and the
			// variations were never reached. Fan out to the variations instead,
			// letting each inherit the parent's reorder point.
			//
			// The fan-out happens for EVERY variable product, also one that manages
			// a stock figure itself: its variations that keep their own stock are
			// rows either way, and one with an empty field inherits the point here
			// (the scan below leaves it to this loop). Whether the product's OWN
			// figure is a row as well is decided after the loop.
			if ( $product->is_type( 'variable' ) ) {
				$children = array_map( 'intval', $product->get_children() );
				_prime_post_caches( $children, true, true );

				foreach ( $children as $child_id ) {
					$child = wc_get_product( $child_id );
					if ( ! $child instanceof \WC_Product || true !== $child->managing_stock() || isset( $seen[ $child_id ] ) ) {
						continue;
					}
					$seen[ $child_id ] = true;

					$child_point = get_post_meta( $child_id, Fields::META_REORDER, true );
					$child_point = ( '' === $child_point || null === $child_point ) ? $point : (float) $child_point;

					if ( $child_point <= 0 || (float) $child->get_stock_quantity() > $child_point ) {
						continue;
					}

					$row = self::row( $child, $child_point, $on_order, $snoozed, $on_draft );
					if ( self::keep( $row, $include_snoozed ) ) {
						$out[] = $row;
					}
				}

				// The product's own figure is a row only when something draws on it.
				// Managed, with EVERY variation keeping its own stock, it is a
				// leftover nothing sells from (Ecosystem\VariableStock): listed, it
				// asked the buyer to reorder stock no option holds.
				if ( ! $product->managing_stock() || VariableStock::options_own_stock( $product ) ) {
					continue;
				}
			}

			if ( ! $product->managing_stock() ) {
				continue;
			}

			// A variation keeps the status "publish" when its product is taken off
			// sale, so the scan still finds it: nobody restocks what is withdrawn.
			if ( $product->is_type( 'variation' ) && 'publish' !== get_post_status( $product->get_parent_id() ) ) {
				continue;
			}

			// A variation that draws on its product's stock holds none of its own.
			// WooCommerce answers 'parent' for it, which is truthy, so the test above
			// let it through - and the row then read the POOL's quantity under the
			// variation's id, where what is on order for that pool (keyed by the
			// product, see on_order()) never covered it. The pool is the product's
			// row; a variation is a row only when it keeps its own stock.
			if ( $product->is_type( 'variation' ) && true !== $product->managing_stock() ) {
				continue;
			}

			// A variation whose own field is present but EMPTY has no point of its
			// own - it inherits. That is the fan-out's decision to make, with the
			// product's point in hand; claiming the row here (at a point of zero)
			// would hide it from the fan-out and drop it from the list altogether.
			if ( $product->is_type( 'variation' ) && '' === (string) get_post_meta( $id, Fields::META_REORDER, true ) ) {
				continue;
			}

			if ( isset( $seen[ (int) $id ] ) ) {
				continue;
			}
			$seen[ (int) $id ] = true;

			$stock = (float) $product->get_stock_quantity();

			if ( $stock > $point ) {
				continue;
			}

			$row = self::row( $product, $point, $on_order, $snoozed, $on_draft );
			if ( self::keep( $row, $include_snoozed ) ) {
				$out[] = $row;
			}
		}

		// Cheapest to action first: group by supplier so a buyer works one at a time.
		usort(
			$out,
			static function ( $a, $b ) {
				return array( $a['supplier'], $a['name'] ) <=> array( $b['supplier'], $b['name'] );
			}
		);

		return $out;
	}

	/**
	 * How many products need reordering, WITHOUT building the list.
	 *
	 * The dashboard used to call due() purely to count it and to show six rows —
	 * which hydrates every reorder-pointed product in the catalogue on the first
	 * screen a merchant ever opens. On a few thousand SKUs that is the eleven
	 * seconds reviewers complain about in competing plugins.
	 *
	 * Cached for a minute: a dashboard tile that is sixty seconds stale is fine;
	 * a dashboard that takes ten seconds is not.
	 */
	public static function due_count(): int {
		$cached = get_transient( self::count_transient() );

		if ( false !== $cached ) {
			return (int) $cached;
		}

		$count = count( self::due() );
		set_transient( self::count_transient(), $count, MINUTE_IN_SECONDS );

		return $count;
	}

	/** Drop the cached count after anything that could change it. */
	public static function flush_count(): void {
		delete_transient( self::count_transient() );
	}

	/**
	 * Derived, never typed. A literal that happens to match today's derivation is
	 * the dangerous kind of correct: it drifts silently the day Core::id() changes
	 * and the plugin starts reading a key nothing writes.
	 */
	private static function count_transient(): string {
		return Bootstrap::core()->id( 'reorder_due_count' );
	}

	/**
	 * Has ANY product been given a reorder point?
	 *
	 * Lets an empty reorder list say which kind of empty it is: "nothing is low"
	 * versus "you have not set this up yet". Those look identical and mean
	 * opposite things, and the second one is why a new user decides the feature
	 * does not work.
	 */
	public static function has_any_points(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single existence probe for an empty-state message.
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT 1 FROM %i WHERE meta_key = %s AND meta_value <> %s LIMIT 1',
				$wpdb->postmeta,
				Fields::META_REORDER,
				''
			)
		);
	}

	/**
	 * Outstanding quantity per product across every OPEN purchase order.
	 *
	 * Without this the list compares stock to the reorder point and nothing
	 * else, so a product ordered yesterday keeps appearing until it physically
	 * arrives — and two people acting on the same alarm order it twice. That is
	 * the single most common real-world cause of duplicate purchasing.
	 *
	 * A variation that keeps no stock of its own is in the map under its own id as
	 * well, for the order picker: the list never looks one up.
	 *
	 * @return array<int, float> keyed by the product/variation id that holds stock
	 */
	public static function on_order(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom-table aggregate; a cached figure here would re-create the duplicate ordering this prevents.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT l.product_id, l.variation_id, ms.meta_value AS variation_manages,
				        SUM( l.qty_ordered - l.qty_received ) AS outstanding
				 FROM %i l INNER JOIN %i o ON o.id = l.order_id
				 LEFT JOIN %i ms ON ms.post_id = l.variation_id AND ms.meta_key = %s
				 WHERE o.status IN (%s, %s) AND ( l.qty_ordered - l.qty_received ) > 0
				 GROUP BY l.product_id, l.variation_id, ms.meta_value',
				Tables::lines(),
				Tables::orders(),
				$wpdb->postmeta,
				'_manage_stock',
				Orders::STATUS_ORDERED,
				Orders::STATUS_PARTIAL
			)
		);

		$map = array();
		foreach ( $rows as $row ) {
			// Key by whatever holds the STOCK, because that is the product the
			// reorder walk looks up. A line carries both ids, and a variation that
			// defers to its parent's pool keeps no stock of its own - its receipts
			// are routed to the parent too (Receiver::stocked_product). Keying such
			// a line by the variation left a hundred units on the water invisible to
			// the list, which then kept asking for them: the duplicate purchasing
			// this map exists to prevent.
			$own_stock   = $row->variation_id && 'yes' === (string) $row->variation_manages;
			$key         = $own_stock ? (int) $row->variation_id : (int) $row->product_id;
			$map[ $key ] = ( $map[ $key ] ?? 0.0 ) + (float) $row->outstanding;

			if ( $row->variation_id && ! $own_stock ) {
				$own         = (int) $row->variation_id;
				$map[ $own ] = ( $map[ $own ] ?? 0.0 ) + (float) $row->outstanding;
			}
		}

		return $map;
	}

	/**
	 * Quantity per product on DRAFT purchase orders, keyed like on_order().
	 *
	 * A draft is not an order yet, so it does not cover a shortfall. It is why
	 * a product is still on the list, though, and the buyer has to be told.
	 *
	 * @return array<int, float> keyed by the product/variation id that holds stock
	 */
	public static function on_draft(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom-table aggregate, read fresh for the same reason as on_order().
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT l.product_id, l.variation_id, ms.meta_value AS variation_manages,
				        SUM( l.qty_ordered ) AS outstanding
				 FROM %i l INNER JOIN %i o ON o.id = l.order_id
				 LEFT JOIN %i ms ON ms.post_id = l.variation_id AND ms.meta_key = %s
				 WHERE o.status = %s AND l.qty_ordered > 0
				 GROUP BY l.product_id, l.variation_id, ms.meta_value',
				Tables::lines(),
				Tables::orders(),
				$wpdb->postmeta,
				'_manage_stock',
				Orders::STATUS_DRAFT
			)
		);

		$map = array();
		foreach ( $rows as $row ) {
			$own_stock   = $row->variation_id && 'yes' === (string) $row->variation_manages;
			$key         = $own_stock ? (int) $row->variation_id : (int) $row->product_id;
			$map[ $key ] = ( $map[ $key ] ?? 0.0 ) + (float) $row->outstanding;
		}

		return $map;
	}

	/**
	 * What of a row's suggested quantity no draft order holds yet.
	 *
	 * - Nothing on a draft: all of it.
	 * - A draft holds all of it (or more): nothing.
	 * - A draft holds part of it: the rest - unless the product is ordered by a
	 *   default quantity, which is a pack and is not split.
	 *
	 * One rule for the screen and for whatever turns the list into orders, so
	 * the number that is shown is the number that is ordered. A rest that
	 * rounds away in the store's stock unit is nothing.
	 *
	 * @param array $row A row of due().
	 */
	public static function uncovered( array $row ): float {
		$suggested = (float) ( $row['suggested_qty'] ?? 0 );
		$on_draft  = (float) ( $row['on_draft'] ?? 0 );

		if ( $on_draft <= 0 ) {
			return $suggested;
		}
		// With a tolerance, here and below: 4.1 - 0.1 is not 4 in floating
		// point, and a store that counts in decimals was left with a rest of
		// 0.0000000000000004 - a ticked box, and a draft line for it.
		if ( $on_draft >= $suggested - 0.000001 ) {
			return 0.0;
		}
		if ( (float) ( $row['min_order_qty'] ?? 0 ) > 0 ) {
			return $suggested;
		}

		return self::rest( $suggested - $on_draft );
	}

	/**
	 * A quantity left to order, in the store's stock unit: nothing when what is
	 * left is floating-point dust.
	 */
	public static function rest( float $left ): float {
		return $left > 0.000001 ? max( 0.0, (float) wc_stock_amount( round( $left, 6 ) ) ) : 0.0;
	}

	/** Option key holding "don't show this product until" timestamps. */
	/** Derived, never typed — see count_transient(). */
	private static function snooze_option(): string {
		return Bootstrap::core()->id( 'reorder_snooze' );
	}

	/** @return array<int, int> product id => timestamp it becomes visible again */
	public static function snoozed(): array {
		$stored = (array) get_option( self::snooze_option(), array() );
		$now    = time();
		$live   = array();

		foreach ( $stored as $id => $until ) {
			if ( (int) $until > $now ) {
				$live[ (int) $id ] = (int) $until;
			}
		}

		// Expired entries are dropped on read, so the option cannot grow forever.
		if ( count( $live ) !== count( $stored ) ) {
			update_option( self::snooze_option(), $live, false );
		}

		return $live;
	}

	public static function snooze( int $product_id, int $days = 14 ): void {
		if ( $product_id <= 0 ) {
			return;
		}

		$live                = self::snoozed();
		$live[ $product_id ] = time() + ( max( 1, $days ) * DAY_IN_SECONDS );

		update_option( self::snooze_option(), $live, false );
		self::flush_count();
	}

	public static function unsnooze( int $product_id ): void {
		$live = self::snoozed();
		unset( $live[ $product_id ] );
		update_option( self::snooze_option(), $live, false );
		self::flush_count();
	}

	/**
	 * One reorder row. Shared by the simple-product and variation paths so both
	 * always produce the same shape — a consumer must not have to care which
	 * path found the product.
	 */
	private static function row( \WC_Product $product, float $point, array $on_order = array(), array $snoozed = array(), array $on_draft = array() ): array {
		$id    = $product->get_id();
		$stock = (float) $product->get_stock_quantity();

		$incoming = (float) ( $on_order[ $id ] ?? 0.0 );

		$default_qty = (float) get_post_meta( $id, Fields::META_MIN_ORDER, true );

		// A variation inherits its parent's default order quantity when it has
		// none of its own — the field is only rendered on the parent today.
		if ( $default_qty <= 0 && $product->is_type( 'variation' ) ) {
			$default_qty = (float) get_post_meta( $product->get_parent_id(), Fields::META_MIN_ORDER, true );
		}

		// The shortfall is measured against stock PLUS what is already coming,
		// so a delivery in transit counts as covering the gap.
		$shortfall = $point - ( $stock + $incoming );

		// Standing exactly ON the point is due ("at or below"), and the sum above
		// says zero for it, which dropped the row. Nothing on its way: at least one
		// unit. With a delivery on its way that reaches the point, it is covered.
		if ( $point > 0 && $incoming <= 0 && $shortfall <= 0 ) {
			$shortfall = 1.0;
		}

		if ( $default_qty > 0 ) {
			// A default order quantity still applies, but never suggest another
			// box when the incoming delivery already clears the point.
			$suggested = $shortfall > 0 ? $default_qty : 0.0;
		} else {
			$suggested = max( 0.0, $shortfall );
		}

		$supplier_id = Suite::supplier_of( $product );

		return array(
			'product_id'    => (int) $id,
			'name'          => $product->get_name(),
			'sku'           => (string) $product->get_sku(),
			'stock'         => $stock,
			'reorder_point' => $point,
			'on_order'      => $incoming,
			// What already sits on a DRAFT order for it. Not counted as on its way
			// (nothing has been asked of the supplier yet), but shown, and the row
			// is not ticked again: the list kept offering what was already on a
			// draft, and a second press made a second draft of the same goods.
			'on_draft'      => (float) ( $on_draft[ $id ] ?? 0.0 ),
			'suggested_qty' => (float) wc_stock_amount( $suggested ),
			// Which branch produced suggested_qty. The screen has to explain the
			// number it prints, and re-deriving this from the other columns would
			// only be guessing at it.
			'min_order_qty' => (float) wc_stock_amount( $default_qty ),
			'supplier_id'   => $supplier_id,
			'supplier'      => Suite::supplier_name( $supplier_id ),
			// A product that holds the stock of all its options is a row, but which
			// option to buy is the buyer's choice: no order line can name the product.
			'orderable'     => ! $product->is_type( 'variable' ),
			'snoozed_until' => (int) ( $snoozed[ $id ] ?? 0 ),
		);
	}

	/**
	 * Should this row be shown?
	 *
	 * A product whose incoming delivery already covers the shortfall is dropped
	 * SILENTLY rather than shown greyed — a list that keeps recommending what
	 * you bought yesterday is one people learn to ignore, and an ignored alarm
	 * is worse than no alarm.
	 */
	private static function keep( array $row, bool $include_snoozed ): bool {
		if ( $row['suggested_qty'] <= 0 ) {
			return false;
		}

		if ( $row['snoozed_until'] > 0 && ! $include_snoozed ) {
			return false;
		}

		return true;
	}
}
