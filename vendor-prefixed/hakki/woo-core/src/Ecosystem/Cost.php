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
	 * (A variation is the one place core does keep a zero - an explicit "this
	 * option costs nothing" override. It reads as "not recorded" here too, and
	 * the variation falls back to its product's cost: one rule, not two.)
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
			$value = self::native_unit_cost( $product );
			// A native zero counts only for a site that treats zero as a cost
			// (zero_is_known()), and only where the product itself carries a
			// figure: core returns 0 for "none" as well.
			if ( null !== $value && ( $value > 0 || ( 0.0 === $value && self::zero_is_known() && null !== $product->get_cogs_value() ) ) ) {
				$cost = $value;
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
	 * The cost this product ITSELF holds, in the places set() writes - or null.
	 *
	 * Not what it resolves to. get() also answers with the parent's cost for a
	 * variation that inherits, with a total for one that adds to its parent's,
	 * and with another plugin's key (a bridge). None of those is this product's
	 * to put back: written with set() it becomes the product's own figure, and
	 * from then on it no longer follows its parent or the other plugin. A caller
	 * that wants to restore a cost later (a goods receipt being undone) restores
	 * only what own() answered, and only when it equals what get() resolved.
	 *
	 * @param int|\WC_Product $product Product or variation.
	 */
	public static function own( $product ): ?float {
		$product = self::product( $product );
		if ( null === $product ) {
			return null;
		}

		if ( self::wc_cogs_active() ) {
			$value    = $product->get_cogs_value();
			$additive = method_exists( $product, 'get_cogs_value_is_additive' ) && $product->get_cogs_value_is_additive();
			// An additive figure is a difference, not a cost: set() would turn it
			// into a whole one.
			if ( $additive ) {
				return null;
			}
			if ( is_numeric( $value ) && ( (float) $value > 0 || self::zero_is_known() ) ) {
				return (float) $value;
			}
		}

		foreach ( self::mirror_keys() as $key ) {
			$raw = get_post_meta( $product->get_id(), $key, true );
			if ( '' === $raw || null === $raw || ! is_numeric( $raw ) ) {
				continue;
			}
			$value = (float) wc_format_decimal( $raw );
			if ( $value > 0 || ( 0.0 === $value && self::zero_is_known() ) ) {
				return $value;
			}
		}

		return null;
	}

	/**
	 * Does this product hold ANYTHING in the places set() writes: a core Cost of
	 * Goods figure of its own (also one that adds to its product's, also a
	 * variation's explicit zero) or one of the mirror keys?
	 *
	 * False means its cost, if it has one, comes entirely from somewhere else -
	 * its parent, another plugin's key - and clearing what a later set() wrote
	 * puts it back exactly there.
	 *
	 * @param int|\WC_Product $product Product or variation.
	 */
	public static function has_own( $product ): bool {
		$product = self::product( $product );
		if ( null === $product ) {
			return false;
		}

		if ( self::wc_cogs_active() ) {
			$value = $product->get_cogs_value();
			if ( is_numeric( $value ) && ( 0.0 !== (float) $value || $product->is_type( 'variation' ) ) ) {
				return true;
			}
			if ( method_exists( $product, 'get_cogs_value_is_additive' ) && $product->get_cogs_value_is_additive() ) {
				return true;
			}
		}

		foreach ( self::mirror_keys() as $key ) {
			$raw = get_post_meta( $product->get_id(), $key, true );
			if ( '' !== $raw && null !== $raw ) {
				return true;
			}
		}

		return false;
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
			self::write_native( $product, $cost );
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
			self::write_native( $product, $cost );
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

		// The mirror holds a UNIT COST, so it takes the total a variation resolves
		// to (see native_unit_cost()) - but only for a product that carries a
		// figure of its own. A variation that merely inherits has nothing to
		// mirror: from_meta() already falls back to its product's keys.
		$own   = $product->get_cogs_value();
		$value = ( is_numeric( $own ) && (float) $own > 0 ) ? self::native_unit_cost( $product ) : null;
		$id    = $product->get_id();

		if ( null !== $value && $value > 0 ) {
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
	 * The unit cost WooCommerce itself resolves for this product, or null.
	 *
	 * NOT get_cogs_value(): that is the figure typed on the product, and for a
	 * variation it is only half the answer. A variation left empty inherits its
	 * product's cost (the value is null), and one flagged additive holds a
	 * DIFFERENCE to add to it. Read raw, an inheriting variation looked uncosted
	 * and an additive one was valued at its surcharge alone - on the stock
	 * valuation, the margin report and every weighted average built on them.
	 * get_cogs_total_value() is the number core applies to orders.
	 */
	private static function native_unit_cost( \WC_Product $product ): ?float {
		$value = method_exists( $product, 'get_cogs_total_value' ) ? $product->get_cogs_total_value() : $product->get_cogs_value();

		return is_numeric( $value ) ? (float) $value : null;
	}

	/**
	 * Put a unit cost into core COGS on the object (the caller saves).
	 *
	 * Clearing passes NULL, never 0.0. Core turns a zero into null for a simple
	 * product, but a variation KEEPS it - as an explicit "this option costs
	 * nothing" that overrides its product's cost. Clearing a variation's cost
	 * here used to write exactly that, so WooCommerce's own reports booked the
	 * option at zero instead of letting it inherit.
	 *
	 * A cost written to a variation is the whole unit cost, so a variation
	 * flagged additive stops being additive: left on, core would add the
	 * product's cost on top of the figure the caller just asked for.
	 */
	private static function write_native( \WC_Product $product, ?float $cost ): void {
		if ( null !== $cost && method_exists( $product, 'get_cogs_value_is_additive' ) && $product->get_cogs_value_is_additive() ) {
			$product->set_cogs_value_is_additive( false );
		}

		if ( null !== $cost ) {
			$product->set_cogs_value( (float) $cost );
			return;
		}

		try {
			$product->set_cogs_value( null );
		} catch ( \TypeError $e ) {
			// While the feature was experimental (WooCommerce 9.5 - 9.x) the setter
			// took a plain float, and zero was the only way to say "none".
			$product->set_cogs_value( 0.0 );
		}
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

		if ( $value > 0 ) {
			return $value;
		}

		return ( 0.0 === $value && self::zero_is_known() ) ? 0.0 : null;
	}

	/**
	 * Does this site treat a cost of ZERO as a cost, rather than as "not
	 * recorded"?
	 *
	 * Off by default, and that default is the safe one: an order line stores 0
	 * when nobody typed a cost, core COGS returns 0 for "none", and importers
	 * write 0 into empty cells - read as a cost, each of those wipes a real
	 * figure or drags a weighted average down. A host that records costs only
	 * through its own screens, where a zero is always somebody's decision (free
	 * samples, opening stock given away), can say so here; a zero in the shared
	 * keys is then a known free cost and takes part in every average.
	 */
	public static function zero_is_known(): bool {
		/**
		 * Whether a stored cost of zero is a known, free cost on this site.
		 * A fixed hook name on purpose (see the class docblock).
		 *
		 * @param bool $known False by default.
		 */
		return (bool) apply_filters( 'erenlabs_zero_cost_is_known', false );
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
