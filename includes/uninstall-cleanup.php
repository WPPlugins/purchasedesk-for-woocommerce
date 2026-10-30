<?php
/**
 * The one idempotent uninstall routine, shared by BOTH builds.
 *
 * It lives here rather than in uninstall.php because the two channels remove a
 * plugin differently: wp.org runs the root `uninstall.php`, while Freemius
 * hard-rejects any upload containing that file (docs/FREEMIUS.md Trap 1) and
 * instead fires its own `after_uninstall` action. With the logic in only one of
 * those places, the other build leaves every table, option and supplier record
 * behind forever — which is exactly what the pro zip did until an audit caught
 * it.
 *
 * Runs standalone (the plugin is not bootstrapped), so it must NOT reference the
 * scoped core namespace: identifiers are derived from the literal slug prefix,
 * matching Core::id()/prefix() exactly.
 *
 * @package ErenLabs\PurchaseDesk
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'purchasedesk_sibling_install_exists' ) ) {
	/**
	 * Is another on-disk install of this plugin (the separately distributed free
	 * or pro build) present besides THIS one?
	 *
	 * Free and pro share the same tables, the same options and the same supplier
	 * posts. Without this check, removing ONE build wipes the other build's data
	 * out from under it — the merchant uninstalls the free copy they no longer
	 * need and loses every purchase order in the pro copy they paid for. So the
	 * teardown is skipped while a sibling is on disk, and the LAST copy standing
	 * does it.
	 *
	 * Paths are realpath-normalised so a symlinked sole install can never read as
	 * its own sibling. (Ledger row S-4; Stocktake learned this one first.)
	 *
	 * @return bool
	 */
	function purchasedesk_sibling_install_exists() {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			return false;
		}

		$purchasedesk_self = realpath( dirname( __DIR__ ) );

		if ( ! $purchasedesk_self ) {
			return false;
		}

		$purchasedesk_mains = glob( WP_PLUGIN_DIR . '/*/purchasedesk-for-woocommerce.php' );

		if ( ! is_array( $purchasedesk_mains ) ) {
			// glob() can return false on error; (array) false would yield
			// array( false ) and a CWD-dependent dirname( false ) comparison.
			return false;
		}

		foreach ( $purchasedesk_mains as $purchasedesk_main ) {
			$purchasedesk_dir = realpath( dirname( $purchasedesk_main ) );

			// The marker file proves it is really this plugin and not some other
			// directory that happens to hold a file of the same name.
			if (
				$purchasedesk_dir
				&& $purchasedesk_dir !== $purchasedesk_self
				&& file_exists( $purchasedesk_dir . '/includes/uninstall-cleanup.php' )
			) {
				return true;
			}
		}

		return false;
	}
}

if ( ! function_exists( 'purchasedesk_uninstall_cleanup' ) ) {
	/**
	 * Remove everything this plugin created. Safe to call twice.
	 */
	function purchasedesk_uninstall_cleanup() {
		// Free/Pro co-install: both builds share these tables, options and
		// supplier posts. While a SIBLING install is still on disk, removing THIS
		// copy must not destroy the other one's data.
		if ( function_exists( 'purchasedesk_sibling_install_exists' ) && purchasedesk_sibling_install_exists() ) {
			return;
		}

		$run = static function () {
			global $wpdb;
			$prefix = 'purchasedesk_for_woocommerce_';

			// Every option this plugin ever wrote is slug-prefixed (Core::id()).
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall-scope cleanup by prefix.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( $prefix ) . '%' ) );

			// Capabilities granted on activation (slug-scoped — matches Core::id()).
			foreach ( array_keys( (array) wp_roles()->roles ) as $role_key ) {
				$role = get_role( $role_key );
				if ( $role && $role->has_cap( $prefix . 'manage' ) ) {
					$role->remove_cap( $prefix . 'manage' );
				}
			}

			// Scheduled events: clear EVERY cron hook carrying our prefix.
			foreach ( (array) _get_cron_array() as $timestamp => $hooks ) {
				foreach ( (array) $hooks as $hook => $events ) {
					if ( 0 === strpos( (string) $hook, $prefix ) ) {
						wp_clear_scheduled_hook( $hook );
					}
				}
			}

			// Our tables. DROP accepts the %i identifier placeholder — the dbDelta
			// exception applies to CREATE only. Keep this list in step with
			// Data\Tables::all(); the smoke suite asserts they match.
			foreach ( array( 'pdwc_orders', 'pdwc_lines', 'pdwc_receipts', 'pdwc_adjustments' ) as $table ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall-scope teardown of our own tables.
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $table ) );
			}

			// Supplier records. 'any' EXCLUDES statuses flagged exclude_from_search
			// — which includes 'trash' — and Suppliers::delete() trashes rather
			// than force-deletes, so every supplier the merchant "deleted" would
			// survive uninstall as an orphan post. Enumerate every status instead.
			$suppliers = get_posts(
				array(
					'post_type'      => 'erenlabs_supplier',
					'post_status'    => array_keys( get_post_stati() ),
					'posts_per_page' => -1,
					'fields'         => 'ids',
				)
			);
			foreach ( $suppliers as $supplier_id ) {
				wp_delete_post( (int) $supplier_id, true );
			}

			// The product→supplier links are ours to clean (the suppliers they
			// point at are gone), as are our own planning fields.
			delete_post_meta_by_key( '_erenlabs_supplier_id' );
			delete_post_meta_by_key( '_erenlabs_supplier_sku' );
			delete_post_meta_by_key( '_pdwc_reorder_point' );
			delete_post_meta_by_key( '_pdwc_min_order_qty' );

			// NOT deleted, on purpose: product COST meta (`_wc_cog_cost`, `_cost`,
			// or WooCommerce's own Cost of Goods Sold value). That number is shared
			// store data — Stocktake values inventory with it and SalesDesk reports
			// margin with it. Removing this plugin must not wipe their figures.

			wp_cache_flush(); // The direct DELETE bypassed the options cache.
		};

		if ( is_multisite() ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( (int) $site_id );
				$run();
				restore_current_blog();
			}
			return;
		}

		$run();
	}
}
