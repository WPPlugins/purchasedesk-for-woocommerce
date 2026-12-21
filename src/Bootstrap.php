<?php
/**
 * Plugin bootstrap. The ONLY place that wires the shared core to this plugin.
 * Core references here are rewritten to the prefixed namespace by Strauss at build.
 *
 * @package ErenLabs\PurchaseDesk
 */

namespace ErenLabs\PurchaseDesk;

use ErenLabs\PurchaseDesk\Data\Tables;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Core;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Migration\Runner;

defined( 'ABSPATH' ) || exit;

final class Bootstrap {

	private const SLUG = 'purchasedesk-for-woocommerce';

	/** @var Core|null */
	private static $core = null;

	/**
	 * Build (or fetch) the shared core for this plugin.
	 */
	public static function core(): Core {
		if ( null === self::$core ) {
			self::$core = Core::boot(
				array(
					'slug'         => self::SLUG,
					'file'         => defined( 'PURCHASEDESK_FILE' ) ? PURCHASEDESK_FILE : __FILE__,
					'version'      => defined( 'PURCHASEDESK_VERSION' ) ? PURCHASEDESK_VERSION : '0.0.0',
					'group'        => 'b2c',
					'requires_woo' => true,
					'min_woo'      => '8.0',
				)
			);
		}
		return self::$core;
	}

	/**
	 * Is PurchaseDesk running as a module inside another product, rather than
	 * as a plugin of its own?
	 *
	 * A host that bundles this code and loads it itself defines
	 * PURCHASEDESK_EMBEDDED before including the main file. The module then
	 * leaves to the host everything that belongs to a product, not to the
	 * purchasing engine: licensing (the SDK is not loaded, and the licence
	 * question is the host's to answer on the `can` filter), the Upgrade and
	 * Help screens, and the links to this plugin's own product pages. The
	 * engine itself runs exactly as it does standalone, and the host shapes it
	 * through the documented filters (docs/EMBEDDING.md) - never by editing it.
	 */
	public static function embedded(): bool {
		return defined( 'PURCHASEDESK_EMBEDDED' ) && PURCHASEDESK_EMBEDDED;
	}

	/**
	 * Does this install show the Help & FAQ screen?
	 *
	 * Always as a plugin of its own. As a module only when the host asks for
	 * it: a host has its own help and support, but may want the purchasing
	 * answers too.
	 */
	public static function has_help(): bool {
		if ( ! self::embedded() ) {
			return true;
		}

		/**
		 * Whether the Help & FAQ screen exists while PurchaseDesk runs as a
		 * module.
		 *
		 * @param bool $show Hidden by default.
		 */
		return (bool) apply_filters( 'purchasedesk_embedded_help', false );
	}

	/**
	 * Entry point called from the main plugin file.
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- the main plugin file's entry contract passes __FILE__; dropping it would break that call.
	public static function init( string $file ): void {
		$core = self::core();

		// Free self-guard: if the pro counterpart is active, do not bootstrap at all.
		if ( ! $core->should_boot() ) {
			return;
		}

		// Boot the product only when WooCommerce is present and recent enough.
		$core->guard()->boot_when_ready(
			static function ( Core $core ) {
				( new Plugin( $core ) )->run();
			}
		);
	}

	/**
	 * Activation: grant capabilities + run migrations. HPOS-safe, idempotent.
	 */
	public static function activate(): void {
		$core = self::core();
		$core->caps()->grant( array( $core->id( 'manage' ) ) );
		// When this shop started using the plugin. The review engine measures days
		// of use against it, and an install that predates the stamp backfills it
		// from its first purchase order rather than starting the clock again.
		// add_option, not update_option: re-activating must not restart the clock.
		add_option( $core->id( 'activated_at' ), time(), '', false );
		self::migrations( $core )->run();
	}

	/**
	 * Migration registry. Add one step per schema change; steps run in version
	 * order, exactly once, under an atomic lock.
	 */
	public static function migrations( Core $core ): Runner {
		return $core->migrations()
			->add(
				'0.1.0',
				static function () {
					// dbDelta diffs the definition, so this is safe to re-run.
					Tables::install();

					return true;
				}
			)
			->add(
				'0.2.0',
				static function () {
					// Adds the adjustments table. Same call: dbDelta creates what
					// is missing and leaves the rest alone.
					Tables::install();

					return true;
				}
			)
			->add(
				'0.3.0',
				static function () {
					// Adds receipts.cost_after (and an index on the product) so a
					// product's cost history can show what each delivery did to
					// the figure. dbDelta adds the column in place.
					Tables::install();

					return true;
				}
			)
			->add(
				'0.4.0',
				static function () {
					// Adds receipts.reverses_id. Without it nothing recorded WHICH
					// receipt a reversal undid, so the same receipt could be
					// reversed twice and take the stock out twice.
					Tables::install();

					return true;
				}
			)
			->add(
				'0.5.0',
				static function () {
					// Adds lines.supplier_sku. The order printed the shop's own
					// SKU, and the supplier could not tell which of their
					// products was meant. NULL on every existing line, meaning
					// "from before the snapshot"; '' means "had no code then".
					Tables::install();

					return true;
				}
			)
			->add(
				'0.6.0',
				static function () {
					// Adds receipts.cost_before and receipts.cost_written. Undoing
					// a receipt put the stock back and left the product's cost at
					// whatever that delivery had made it; with what the cost WAS,
					// and whether this receipt is what changed it, an undo can
					// put it back when nothing has built on it since. Every
					// existing row keeps cost_written = 0, "not known to have set
					// the cost", and is undone exactly as before.
					Tables::install();

					return true;
				}
			)
			->add(
				'0.7.0',
				static function () {
					// Adds receipts.unmanaged_status: the stock status of a product
					// that did not keep stock until the receipt switched it on.
					// Undoing such a receipt left the product keeping stock at
					// zero, out of stock and off sale; with the status it had, the
					// undo hands it back as it was. NULL on every other row.
					Tables::install();

					return true;
				}
			)
			->add(
				'0.8.0',
				static function () {
					// Adds orders.extra_cost: freight, duty and handling for the
					// whole order, shared over its lines when goods are received
					// (landed cost), and receipts.landed_unit: how much of it each
					// receipt booked. 0 on every existing row, which books exactly
					// what it booked before.
					Tables::install();

					return true;
				}
			);
	}
}
