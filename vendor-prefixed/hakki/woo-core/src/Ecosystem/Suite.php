<?php
/**
 * The suite bus: how co-installed factory plugins announce themselves, report
 * stock movements, and agree on where a product's supplier is stored.
 *
 * Like Ecosystem\Cost, every identifier here is a FIXED `erenlabs_` string
 * rather than Core::id() output — a slug-prefixed hook is by construction
 * unlistenable by a sibling plugin. Everything NOT in docs/ECOSYSTEM.md stays
 * slug-prefixed.
 *
 * @package Hakki\WooCore
 */

namespace ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem;

defined( 'ABSPATH' ) || exit;

final class Suite {

	/** Supplier post type — owned by PurchaseDesk, readable by anyone. */
	public const SUPPLIER_POST_TYPE = 'erenlabs_supplier';

	/** Product meta: the supplier a product is bought from. */
	public const SUPPLIER_META = '_erenlabs_supplier_id';

	/** Product meta: the supplier's own article number for this product. */
	public const SUPPLIER_SKU_META = '_erenlabs_supplier_sku';

	/** Known reasons for a stock movement. Consumers must tolerate new ones. */
	public const REASONS = array( 'sale', 'refund', 'goods_receipt', 'count', 'manual', 'return' );

	/**
	 * Announce this plugin to the suite. Informational only — never gate a
	 * feature on a sibling's presence in a way that renders a locked surface in
	 * the free build (that is the Guideline 5 trap in a different hat).
	 *
	 * @param string $slug Plugin slug.
	 * @param array  $info ['name' => string, 'version' => string, 'provides' => string[]].
	 */
	public static function register_module( string $slug, array $info ): void {
		add_filter(
			'erenlabs_suite_modules',
			static function ( $modules ) use ( $slug, $info ) {
				$modules          = is_array( $modules ) ? $modules : array();
				$modules[ $slug ] = wp_parse_args(
					$info,
					array(
						'name'     => $slug,
						'version'  => '',
						'provides' => array(),
					)
				);
				return $modules;
			}
		);
	}

	/** Every suite plugin active on this store, keyed by slug. */
	public static function modules(): array {
		return (array) apply_filters( 'erenlabs_suite_modules', array() );
	}

	/** Is a sibling module active? */
	public static function has_module( string $slug ): bool {
		return array_key_exists( $slug, self::modules() );
	}

	/**
	 * Announce a stock movement AFTER writing it through WooCommerce.
	 *
	 * Core tracks stock level, not stock history. This is the suite's audit
	 * trail: PurchaseDesk fires it on receipt, Stocktake on an adjustment,
	 * SalesDesk on a sale — so one ledger can be built from all of them.
	 *
	 * @param array $movement See docs/ECOSYSTEM.md for the shape.
	 */
	public static function stock_moved( array $movement ): void {
		$movement = wp_parse_args(
			$movement,
			array(
				'product_id'   => 0,
				'variation_id' => 0,
				'delta'        => 0,
				'from'         => null,
				'to'           => null,
				'reason'       => 'manual',
				'source'       => '',
				'ref'          => 0,
				'user_id'      => get_current_user_id(),
				'note'         => '',
			)
		);

		if ( ! $movement['product_id'] || ! is_numeric( $movement['delta'] ) ) {
			return;
		}

		/**
		 * Fires after any suite plugin changes stock.
		 *
		 * @param array $movement Normalised movement record.
		 */
		do_action( 'erenlabs_stock_moved', $movement );
	}

	/**
	 * The supplier linked to a product, or 0. Reads the variation first, then
	 * the parent, so a variation inherits its product's supplier.
	 *
	 * @param int|\WC_Product $product
	 */
	public static function supplier_of( $product ): int {
		$id = $product instanceof \WC_Product ? $product->get_id() : (int) $product;
		if ( ! $id ) {
			return 0;
		}

		$supplier = (int) get_post_meta( $id, self::SUPPLIER_META, true );

		if ( ! $supplier ) {
			$parent = wp_get_post_parent_id( $id );
			if ( $parent ) {
				$supplier = (int) get_post_meta( $parent, self::SUPPLIER_META, true );
			}
		}

		return $supplier > 0 ? $supplier : 0;
	}

	/**
	 * Supplier display name, or '' when PurchaseDesk is not installed / the
	 * supplier is gone. Consumers must treat that as "unknown", never an error.
	 */
	public static function supplier_name( int $supplier_id ): string {
		if ( ! $supplier_id || ! post_type_exists( self::SUPPLIER_POST_TYPE ) ) {
			return '';
		}
		$post = get_post( $supplier_id );

		return ( $post && self::SUPPLIER_POST_TYPE === $post->post_type ) ? $post->post_title : '';
	}
}
