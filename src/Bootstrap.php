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
			);
	}
}
