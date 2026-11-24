<?php
/**
 * Which product actually holds the stock of a variable product.
 *
 * WooCommerce lets a variable product keep a stock figure of its own, and it
 * draws on that figure only for variations left on "use the product's stock".
 * Once EVERY variation manages its own stock, the product's figure is drawn on
 * by nothing - yet it still decides the product's "In stock" badge, still
 * shows up in a stock valuation, and is still a line somebody can count or
 * receive into. A live store had 32 products reading "In stock" with every
 * size sold out, and a stock value at twice the real figure, from exactly
 * that leftover number.
 *
 * So the tools that WRITE stock refuse to give such a product a figure of its
 * own, and the reports that READ stock leave its leftover out. One rule, here,
 * so a count, a delivery and a valuation agree on it.
 *
 * @package Hakki\WooCore
 */

namespace ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem;

defined( 'ABSPATH' ) || exit;

final class VariableStock {

	/**
	 * A variable product whose EVERY variation manages its own stock.
	 *
	 * Every, not any: with even one variation drawing on the product's pool,
	 * the product's figure is real stock and must stay countable.
	 *
	 * Of the PUBLISHED variations, as sql_holds_stock() counts them: a disabled
	 * (private) variation cannot be sold, so it draws on nothing. The two forms
	 * of the rule must give one answer, or a delivery is accepted into a figure
	 * the valuation then leaves out.
	 *
	 * @param mixed $product Anything; only a variable WC_Product can answer true.
	 */
	public static function options_own_stock( $product ): bool {
		$own = false;

		if ( $product instanceof \WC_Product && $product->is_type( 'variable' ) ) {
			$children = array();
			foreach ( $product->get_children() as $id ) {
				if ( 'publish' === get_post_status( (int) $id ) ) {
					$children[] = (int) $id;
				}
			}
			$own = (bool) $children;
			foreach ( $children as $id ) {
				if ( 'yes' !== get_post_meta( (int) $id, '_manage_stock', true ) ) {
					$own = false;
					break;
				}
			}
		}

		/**
		 * Whether this product's variations all keep their own stock, leaving the
		 * product itself holding none. A fixed hook name on purpose (see Cost).
		 *
		 * @param bool  $own     The rule's answer.
		 * @param mixed $product The product asked about.
		 */
		return (bool) apply_filters( 'erenlabs_options_own_stock', $own, $product );
	}

	/**
	 * Does this product's own stock figure count: is it a line to count, to
	 * receive into, to value?
	 *
	 * It must manage its own stock (a variation on its product's pool does
	 * not), and it must not be a product whose variations all keep their own.
	 *
	 * @param mixed $product Anything; only a WC_Product can answer true.
	 */
	public static function holds_stock( $product ): bool {
		if ( ! $product instanceof \WC_Product || (int) $product->get_stock_managed_by_id() !== (int) $product->get_id() ) {
			return false;
		}

		return ! self::options_own_stock( $product );
	}

	/**
	 * SQL for "this row is NOT a variable product whose variations all keep
	 * their own stock", for reports that read the lookup table in bulk.
	 *
	 * The same EVERY rule as options_own_stock(): the product is left out only
	 * when it has published variations and none of them is without
	 * `_manage_stock = yes`. Returns a fragment with three %i placeholders and
	 * the arguments for them, in placeholder order, for the caller's prepare().
	 *
	 * @param string $id_column The column holding the product id, e.g. "l.product_id".
	 *                          A fixed string from the caller, never user input.
	 * @return array{sql:string,args:string[]}
	 */
	public static function sql_holds_stock( string $id_column ): array {
		global $wpdb;

		$id_column = preg_replace( '/[^A-Za-z0-9_.]/', '', $id_column );

		return array(
			'sql'  => "NOT ( EXISTS ( SELECT 1 FROM %i ev WHERE ev.post_parent = {$id_column} AND ev.post_type = 'product_variation' AND ev.post_status = 'publish' )"
				. " AND NOT EXISTS ( SELECT 1 FROM %i nv LEFT JOIN %i nm ON nm.post_id = nv.ID AND nm.meta_key = '_manage_stock'"
				. " WHERE nv.post_parent = {$id_column} AND nv.post_type = 'product_variation' AND nv.post_status = 'publish'"
				. " AND ( nm.meta_value IS NULL OR nm.meta_value <> 'yes' ) ) )",
			'args' => array( $wpdb->posts, $wpdb->posts, $wpdb->postmeta ),
		);
	}
}
