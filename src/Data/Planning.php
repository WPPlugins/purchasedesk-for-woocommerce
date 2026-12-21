<?php
/**
 * The planning grid's data: every stock-managed product with the fields a buyer
 * needs to set before any of this plugin becomes useful.
 *
 * Those fields — reorder point, default order quantity, supplier, supplier SKU,
 * cost — lived only inside WooCommerce's product metabox, one product at a time.
 * On a 3,000-SKU catalogue that is 3,000 page loads, so nobody ever set them,
 * so the reorder list stayed empty and the plugin looked broken. Editing them
 * in bulk is the single most-praised motion in every competing tool.
 *
 * The query is deliberately id-first: find the page's ids in SQL, prime the
 * caches once, then hydrate only those. Loading every product to show fifty is
 * how an inventory screen ends up taking eleven seconds.
 *
 * @package ErenLabs\PurchaseDesk
 */

namespace ErenLabs\PurchaseDesk\Data;

use ErenLabs\PurchaseDesk\Product\Fields;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem\Cost;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem\Suite;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- catalogue paging: WP_Query
// with three meta clauses is slower here and no safer, and a cached page would
// show the merchant stale figures they are in the middle of editing.

final class Planning {

	/**
	 * Build the shared WHERE for the grid.
	 *
	 * @return array{0:string,1:array} SQL fragment and its bound values.
	 */
	private static function where( array $args ): array {
		global $wpdb;

		$where  = array(
			"p.post_type IN ( 'product', 'product_variation' )",
			// Drafts are included on purpose. This is the SETUP screen: a merchant
			// preparing a catalogue has drafts, and silently hiding rows they
			// expected to plan is the failure mode this whole screen exists to
			// end. The reorder LIST stays publish-only — you do not buy stock for
			// a product that is not on sale.
			"p.post_status IN ( 'publish', 'private', 'draft' )",
			"ms.meta_value = 'yes'",
		);
		$params = array();

		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$where[]  = '( p.post_title LIKE %s OR sku.meta_value LIKE %s )';
			$params[] = $like;
			$params[] = $like;
		}

		// Own link first, then the parent's — the same fallback Suite::supplier_of()
		// makes, so this filter and the 'unsupplied' one below partition the grid
		// between them. Reading `sup` alone meant "filter by Acme" hid every
		// variation that inherits Acme from its parent, while "unsupplied" showed
		// them: two filters describing the same rows in opposite ways.
		if ( ! empty( $args['supplier_id'] ) ) {
			$where[]  = "( sup.meta_value = %s OR ( ( sup.meta_value IS NULL OR sup.meta_value = '' OR sup.meta_value = '0' ) AND psup.meta_value = %s ) )";
			$params[] = (string) absint( $args['supplier_id'] );
			$params[] = (string) absint( $args['supplier_id'] );
		}

		// "Not yet planned" is the view that matters on day one: everything with
		// no reorder point is what the merchant still has to fill in.
		if ( ! empty( $args['unplanned'] ) ) {
			// A variation with an empty field follows its product's point, and the
			// reorder list treats it so: it is planned.
			$where[] = "( ( rp.meta_value IS NULL OR rp.meta_value = '' ) AND ( prp.meta_value IS NULL OR prp.meta_value = '' ) )";
		}

		// The other half of "not set up yet". A product with no supplier can be
		// counted and reordered but never actually BOUGHT: the purchase-order
		// form has nobody to raise the order with, and the reorder list groups it
		// under "No supplier set" where it is easy to scroll past forever.
		//
		// BOTH the row's own meta and its PARENT's, because that is what
		// Suite::supplier_of() means by "has a supplier" and therefore what the
		// reorder list and the purchase-order form act on. The product editor
		// offers the supplier select on the parent ALONE, so a stock-managed
		// variation normally has no supplier meta of its own by design: reading
		// only `sup` counted every variation of every supplied variable product
		// as unsupplied. On an all-variable catalogue the dashboard's figure was
		// the whole catalogue, and the only way to clear it was to hand-write a
		// redundant copy of the parent's supplier onto each variation.
		if ( ! empty( $args['unsupplied'] ) ) {
			$where[] = "( ( sup.meta_value IS NULL OR sup.meta_value = '' OR sup.meta_value = '0' )"
				. " AND ( psup.meta_value IS NULL OR psup.meta_value = '' OR psup.meta_value = '0' ) )";
		}

		return array( implode( ' AND ', $where ), $params );
	}

	/**
	 * The joins every query here needs, in one place so they cannot drift.
	 *
	 * Returns the fragment AND its bound args rather than a finished string:
	 * core table names go through `%i` and the meta keys through `%s`, so nothing
	 * is interpolated into SQL at all. The args come FIRST when a caller merges
	 * them, because the JOIN clause is traversed before the WHERE — the same
	 * placeholder-traversal rule the rest of the plugin follows.
	 *
	 * @return array{0:string,1:array}
	 */
	private static function joins(): array {
		global $wpdb;

		// psup is the PARENT's supplier: a variation inherits it (Suite::supplier_of),
		// and the product editor only ever writes the link there.
		$sql = 'FROM %i p
			 INNER JOIN %i ms   ON ms.post_id   = p.ID AND ms.meta_key   = %s
			 LEFT  JOIN %i sku  ON sku.post_id  = p.ID AND sku.meta_key  = %s
			 LEFT  JOIN %i rp   ON rp.post_id   = p.ID AND rp.meta_key   = %s
			 LEFT  JOIN %i prp  ON prp.post_id  = p.post_parent AND prp.meta_key = %s
			 LEFT  JOIN %i sup  ON sup.post_id  = p.ID AND sup.meta_key  = %s
			 LEFT  JOIN %i psup ON psup.post_id = p.post_parent AND psup.meta_key = %s';

		return array(
			$sql,
			array(
				$wpdb->posts,
				$wpdb->postmeta,
				'_manage_stock',
				$wpdb->postmeta,
				'_sku',
				$wpdb->postmeta,
				Fields::META_REORDER,
				$wpdb->postmeta,
				Fields::META_REORDER,
				$wpdb->postmeta,
				Suite::SUPPLIER_META,
				$wpdb->postmeta,
				Suite::SUPPLIER_META,
			),
		);
	}

	public static function count( array $args = array() ): int {
		global $wpdb;

		list( $where, $params )         = self::where( $args );
		list( $join_sql, $join_params ) = self::joins();

		// COUNT(DISTINCT p.ID), not COUNT(*): the joins multiply rows. A product
		// carrying two _manage_stock meta rows -- which a careless importer or a
		// plugin using add_post_meta() instead of update_post_meta() leaves behind
		// -- satisfies the INNER JOIN twice and was counted twice. Measured by
		// adding one duplicate row on this shop: the grid total and the
		// "needs planning" badge each went up by one, and the product appeared in
		// the grid TWICE. Reorder::due() is immune only because get_posts() with a
		// meta_query de-duplicates for us; this hand-written SQL is the path that
		// had to say so itself.
		$sql = 'SELECT COUNT(DISTINCT p.ID) ' . $join_sql . ' WHERE ' . $where;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- literals + placeholders only; every table and value is bound, in traversal order.
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, array_merge( $join_params, $params ) ) );
	}

	/**
	 * One page of the grid.
	 *
	 * @return array<int, array{
	 *   id:int, name:string, sku:string, stock:float, reorder_point:string,
	 *   min_order_qty:string, parent_point:string, supplier_id:int, supplier_sku:string, cost:?float,
	 *   is_variation:bool
	 * }>
	 */
	public static function page( array $args = array() ): array {
		global $wpdb;

		list( $where, $params )         = self::where( $args );
		list( $join_sql, $join_params ) = self::joins();

		$per_page = max( 1, min( 200, (int) ( $args['per_page'] ?? 50 ) ) );
		$offset   = max( 0, (int) ( $args['offset'] ?? 0 ) );

		// GROUP BY p.ID for the same reason count() uses COUNT(DISTINCT): a
		// duplicated meta row made the join return the product once per row, and
		// the grid then rendered that product once per id in the list. GROUP BY
		// rather than DISTINCT because the ORDER BY is on a column that is not
		// selected, and p.post_title is functionally dependent on the grouped
		// primary key.
		$sql = 'SELECT p.ID ' . $join_sql . ' WHERE ' . $where
			. ' GROUP BY p.ID ORDER BY p.post_title ASC, p.ID ASC LIMIT %d OFFSET %d';

		$bound   = array_merge( $join_params, $params );
		$bound[] = $per_page;
		$bound[] = $offset;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- literals + placeholders only; every table and value is bound, in traversal order.
		$ids = $wpdb->get_col( $wpdb->prepare( $sql, $bound ) );
		$ids = array_map( 'intval', (array) $ids );

		if ( ! $ids ) {
			return array();
		}

		// One cache prime for the whole page beats a query per row per field.
		_prime_post_caches( $ids, false, true );

		$out = array();

		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}

			$supplier_id = (int) get_post_meta( $id, Suite::SUPPLIER_META, true );

			$out[] = array(
				'id'            => $id,
				'name'          => $product->get_name(),
				'sku'           => (string) $product->get_sku(),
				'stock'         => (float) $product->get_stock_quantity(),
				'reorder_point' => self::meta_string( $id, Fields::META_REORDER ),
				'min_order_qty' => self::meta_string( $id, Fields::META_MIN_ORDER ),
				// What an empty field follows: shown in it, greyed.
				'parent_point'  => $product->is_type( 'variation' ) ? self::meta_string( $product->get_parent_id(), Fields::META_REORDER ) : '',
				'supplier_id'   => $supplier_id,
				'supplier_sku'  => (string) get_post_meta( $id, Suite::SUPPLIER_SKU_META, true ),
				'cost'          => Cost::get( $product ),
				'is_variation'  => $product->is_type( 'variation' ),
			);
		}

		return $out;
	}

	/** How many stock-managed products still have no reorder point. */
	public static function unplanned_count(): int {
		return self::count( array( 'unplanned' => true ) );
	}

	/** How many stock-managed products still have nobody to buy them from. */
	public static function unsupplied_count(): int {
		return self::count( array( 'unsupplied' => true ) );
	}

	private static function meta_string( int $id, string $key ): string {
		$raw = get_post_meta( $id, $key, true );

		return ( '' === $raw || null === $raw ) ? '' : (string) (float) $raw;
	}
}
