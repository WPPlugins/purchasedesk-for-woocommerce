<?php
/**
 * Product cost, resolved the same way by every factory plugin.
 *
 * Two facts decided this design, and both were discovered rather than assumed:
 *
 * 1. WooCommerce owns the field now. Cost of Goods Sold shipped to core (stable
 *    from WC 10.0) behind the `cost_of_goods_sold` feature toggle. When it is
 *    on, core IS the truth and we go through its accessors — never the
 *    `_cogs_total_value` meta, because core decides when a value is persisted
 *    and how a variation inherits one.
 *
 * 2. Our own plugins already disagreed with each other. Stocktake reads
 *    `_stwc_cost` first, SalesDesk writes `_wc_cog_cost` + `_cost`, Smart
 *    Categories reads `_wc_cog_cost` then `_cost_price`. The ONLY key all three
 *    read is `_wc_cog_cost`. So this class does NOT invent a house key — a new
 *    key would be a cost nobody else can see, which is the exact opposite of
 *    the point. It writes the pair the ecosystem already reads and mirrors core
 *    COGS into it, so one number is true everywhere.
 *
 * Unlike everything else in this core, the hook names here are FIXED strings
 * rather than Core::id() output. That is deliberate: a slug-prefixed hook
 * cannot be listened to by a sibling plugin. See docs/ECOSYSTEM.md.
 *
 * @package Hakki\WooCore
 */

namespace ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem;

defined( 'ABSPATH' ) || exit;

final class Cost {

	/** Read by Stocktake, SalesDesk and Smart Categories — the common ground. */
	public const PRIMARY = '_wc_cog_cost';

	/** SalesDesk's second key; written alongside PRIMARY so its reader agrees. */
	public const MIRROR = '_cost';

	/**
	 * The value this class last mirrored into PRIMARY/MIRROR. Lets the unattended
	 * sync tell its own number from one another plugin owns, so it can clean up
	 * after itself without deleting a cost it never wrote.
	 */
	public const MIRRORED = '_erenlabs_cost_mirrored';

	/**
	 * Keys we READ so a store that already has costs sees them immediately.
	 * Never written: writing into another plugin's key makes us responsible for
	 * its semantics (ATUM syncs from its own table; Booster has variation rules).
	 */
	public const BRIDGES = array(
		'_stwc_cost',          // Stocktake's own cost field.
		'_cogs_total_value',   // WooCommerce core COGS storage.
		'_cogs_value',         // Legacy/alternate core COGS key.
		'_cost_price',         // Smart Categories' second tier.
		'_alg_wc_cog_cost',    // Cost of Goods for WooCommerce (WPFactory).
		'_purchase_price',     // ATUM Inventory Management.
		'_wcj_purchase_price', // Booster for WooCommerce.
	);

	/**
	 * Is WooCommerce core's Cost of Goods Sold feature live on this store?
	 *
	 * Both halves matter: the method check keeps us safe on older WooCommerce,
	 * the feature check respects the site owner's toggle.
	 */
	public static function wc_cogs_active(): bool {
		if ( ! method_exists( '\WC_Product', 'get_cogs_value' ) ) {
			return false;
		}
		if ( ! class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			return false;
		}
		return (bool) \Automattic\WooCommerce\Utilities\FeaturesUtil::feature_is_enabled( 'cost_of_goods_sold' );
	}

	/** Where a write lands first: 'wc_cogs' or 'meta'. */
	public static function source(): string {
		return self::wc_cogs_active() ? 'wc_cogs' : 'meta';
	}

	/** The read-only bridge keys, in priority order. Filterable per site. */
	public static function bridges(): array {
		return array_values( array_filter( (array) apply_filters( 'erenlabs_cost_sources', self::BRIDGES ) ) );
	}

	/** The keys every write mirrors into, so sibling plugins see the number. */
	public static function mirror_keys(): array {
		return array_values( array_filter( (array) apply_filters( 'erenlabs_cost_mirror_keys', array( self::PRIMARY, self::MIRROR ) ) ) );
	}

	/**
	 * Resolve a product's unit cost.
	 *
	 * Returns null when no source has one — which is NOT the same as 0.0.
	 * Caveat worth knowing: WooCommerce does not persist a zero COGS value, so a
	 * deliberate zero and "never entered" are indistinguishable at the storage
	 * layer; zero is treated as "not recorded" and the chain keeps looking,
	 * which is what makes a store migrating off ATUM see its costs at once.
	 *
	 * @param int|\WC_Product $product Product or variation.
	 */
	public static function get( $product ): ?float {
		$product = self::product( $product );
		if ( null === $product ) {
			return null;
		}

		$pre = apply_filters( 'erenlabs_product_cost_pre', null, $product );
		if ( null !== $pre ) {
			return self::normalize( $pre );
		}

		$cost = null;

		if ( self::wc_cogs_active() ) {
			$value = $product->get_cogs_value();
			if ( is_numeric( $value ) && (float) $value > 0 ) {
				$cost = (float) $value;
			}
		}

		if ( null === $cost ) {
			foreach ( array_merge( self::mirror_keys(), self::bridges() ) as $key ) {
				$cost = self::from_meta( $product, $key );
				if ( null !== $cost ) {
					break;
				}
			}
		}

		return self::normalize( apply_filters( 'erenlabs_product_cost', $cost, $product ) );
	}

	/**
	 * Write a product's unit cost everywhere the suite looks for it.
	 *
	 * Core COGS (when enabled) is the store of truth; the meta pair is a
	 * compatibility mirror for siblings that predate core COGS. The mirror is
	 * only honest if it is also refreshed when someone edits the cost in
	 * WooCommerce's own product editor — that is what sync_mirror() is for.
	 *
	 * @param int|\WC_Product $product Product or variation.
	 * @param float|null      $cost    Null clears the value.
	 * @param array           $context ['source' => plugin slug, 'reason' => …, 'ref' => id].
	 */
	public static function set( $product, ?float $cost, array $context = array() ): bool {
		$product = self::product( $product );
		if ( null === $product ) {
			return false;
		}

		$old = self::get( $product );
		$id  = $product->get_id();

		if ( self::wc_cogs_active() ) {
			$product->set_cogs_value( null === $cost ? 0.0 : (float) $cost );
			$product->save();
		}

		foreach ( self::mirror_keys() as $key ) {
			if ( null === $cost ) {
				delete_post_meta( $id, $key );
			} else {
				update_post_meta( $id, $key, wc_format_decimal( $cost ) );
			}
		}
		// Record what we put there. This path is an explicit instruction from a
		// user - clearing here is theirs to ask for - but sync_mirror() runs
		// unattended and needs to know which number is ours.
		if ( null === $cost ) {
			delete_post_meta( $id, self::MIRRORED );
		} else {
			update_post_meta( $id, self::MIRRORED, wc_format_decimal( $cost ) );
		}

		/**
		 * Fires after any suite plugin changes a product's cost.
		 *
		 * @param int        $id      Product or variation id.
		 * @param float|null $cost    New cost.
		 * @param float|null $old     Previously resolved cost.
		 * @param array      $context Who changed it and why.
		 */
		do_action( 'erenlabs_product_cost_updated', $id, $cost, $old, $context );

		return true;
	}

	/**
	 * Set the cost ON THE OBJECT without saving it.
	 *
	 * For use inside a save hook (`woocommerce_admin_process_product_object`),
	 * where WooCommerce will persist the product itself moments later. Calling
	 * set() there would trigger a nested save() mid-save. Meta goes through
	 * update_meta_data() for the same reason.
	 *
	 * NOTE: apply() deliberately fires NOTHING — at the moment it runs the value
	 * is not persisted yet, so a listener reading the product back would see the
	 * old figure. A caller that saves the product itself (a bulk writer, an
	 * importer) owes the suite an announce() once the save has landed; the
	 * ecosystem contract promises an event for EVERY successful write, and an
	 * importer is the largest cost writer there is.
	 *
	 * @param float|null $cost Null clears the value.
	 */
	public static function apply( \WC_Product $product, ?float $cost ): void {
		if ( self::wc_cogs_active() ) {
			$product->set_cogs_value( null === $cost ? 0.0 : (float) $cost );
		}

		foreach ( self::mirror_keys() as $key ) {
			if ( null === $cost ) {
				$product->delete_meta_data( $key );
			} else {
				$product->update_meta_data( $key, wc_format_decimal( $cost ) );
			}
		}
	}

	/**
	 * Announce a cost change the caller has ALREADY persisted.
	 *
	 * The apply()-then-save() pair is the right shape for bulk writers, but it
	 * skips the event that set() fires, so the rest of the suite never hears
	 * about the largest cost changes in the system. This is that event, split out
	 * so the pair can be completed in one line.
	 *
	 * @param float|null $cost    The value now stored.
	 * @param float|null $old     What it was before.
	 * @param array      $context Who changed it and why.
	 */
	public static function announce( \WC_Product $product, ?float $cost, ?float $old, array $context = array() ): void {
		if ( null === $cost && null === $old ) {
			return;
		}

		if ( null !== $cost && null !== $old && abs( $cost - $old ) < 0.0000001 ) {
			return;
		}

		/** This block is documented in Cost::set(). */
		do_action( 'erenlabs_product_cost_updated', $product->get_id(), $cost, $old, $context );
	}

	/**
	 * Keep the compatibility mirror in step with core COGS.
	 *
	 * Hook this to `woocommerce_update_product` / `woocommerce_update_product_variation`
	 * so a cost typed into WooCommerce's own editor still reaches SalesDesk's
	 * margin report and Stocktake's valuation. No-op when core COGS is off,
	 * because then the mirror IS the store of truth.
	 *
	 * @param int|\WC_Product $product
	 */
	public static function sync_mirror( $product ): void {
		if ( ! self::wc_cogs_active() ) {
			return;
		}

		$product = self::product( $product );
		if ( null === $product ) {
			return;
		}

		$value = $product->get_cogs_value();
		$id    = $product->get_id();

		if ( is_numeric( $value ) && (float) $value > 0 ) {
			$formatted = wc_format_decimal( $value );
			foreach ( self::mirror_keys() as $key ) {
				update_post_meta( $id, $key, $formatted );
			}
			update_post_meta( $id, self::MIRRORED, $formatted );
			return;
		}

		// Core holds no cost. That is NOT permission to delete the shared keys.
		// This runs on EVERY product save, unattended, and PRIMARY/MIRROR are the
		// ecosystem's common ground: a POS, a stock tool or a third-party cost
		// plugin may own the number sitting there and may never populate core COGS
		// at all - SalesDesk writes both keys and never calls set_cogs_value().
		// Deleting would wipe a cost nobody asked us to touch, and this class's own
		// contract already says that writing into another plugin's key makes us
		// responsible for its semantics; destroying one is further still.
		// So clear only what this class itself put there.
		$ours = (string) get_post_meta( $id, self::MIRRORED, true );
		if ( '' === $ours ) {
			return;
		}
		foreach ( self::mirror_keys() as $key ) {
			if ( (string) get_post_meta( $id, $key, true ) === $ours ) {
				delete_post_meta( $id, $key );
			}
		}
		delete_post_meta( $id, self::MIRRORED );
	}

	/**
	 * Read a meta key off a variation, falling back to its parent — the way
	 * every cost plugin in the wild stores variation costs.
	 */
	private static function from_meta( \WC_Product $product, string $key ): ?float {
		$raw = get_post_meta( $product->get_id(), $key, true );

		if ( ( '' === $raw || null === $raw ) && $product->is_type( 'variation' ) ) {
			$parent = $product->get_parent_id();
			if ( $parent ) {
				$raw = get_post_meta( $parent, $key, true );
			}
		}

		if ( '' === $raw || null === $raw || ! is_numeric( $raw ) ) {
			return null;
		}

		$value = (float) wc_format_decimal( $raw );

		return $value > 0 ? $value : null;
	}

	/** @param mixed $value */
	private static function normalize( $value ): ?float {
		if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
			return null;
		}
		return (float) $value;
	}

	/** @param int|\WC_Product $product */
	private static function product( $product ): ?\WC_Product {
		if ( $product instanceof \WC_Product ) {
			return $product;
		}
		if ( ! function_exists( 'wc_get_product' ) ) {
			return null;
		}
		$resolved = wc_get_product( $product );

		return $resolved instanceof \WC_Product ? $resolved : null;
	}
}
