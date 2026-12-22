<?php
/**
 * What a purchase order tells the SUPPLIER, in one place.
 *
 * The emailed order (free) and the printed order (Pro) are two renderers of the
 * same document. They used to decide its content separately, and both left out
 * what a supplier needs to act on it: who is buying (business details, VAT or
 * business ID), the customer number the supplier gave the shop, the supplier's
 * own product code, and the supplier's standing instructions. A Pro customer's
 * supplier sent the orders back for exactly that (support ticket, 15 Nov 2026).
 * Each renderer now asks this class, so the two cannot drift apart again.
 *
 * @package ErenLabs\PurchaseDesk
 */

namespace ErenLabs\PurchaseDesk\Data;

use ErenLabs\PurchaseDesk\Bootstrap;
use ErenLabs\PurchaseDesk\Support\Settings;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem\Suite;

defined( 'ABSPATH' ) || exit;

final class Document {

	/**
	 * The buyer block, one line per entry.
	 *
	 * The shop's own text when it wrote one (company name, address, VAT or
	 * business ID: the format varies by country, so it is free text rather than
	 * fields). Otherwise the store name and the store address WooCommerce already
	 * holds, which is what the supplier needed and the document never showed.
	 *
	 * @return string[]
	 */
	public static function buyer_lines(): array {
		$own = trim( (string) self::settings()->get( 'po_buyer' ) );

		if ( '' !== $own ) {
			return array_values( array_filter( array_map( 'trim', preg_split( '/\R/', $own ) ), 'strlen' ) );
		}

		$lines = array( (string) get_bloginfo( 'name' ) );

		if ( function_exists( 'WC' ) && WC()->countries ) {
			$countries = WC()->countries;
			$address   = $countries->get_formatted_address(
				array(
					'address_1' => $countries->get_base_address(),
					'address_2' => $countries->get_base_address_2(),
					'city'      => $countries->get_base_city(),
					'state'     => $countries->get_base_state(),
					'postcode'  => $countries->get_base_postcode(),
					'country'   => $countries->get_base_country(),
				),
				"\n"
			);

			foreach ( preg_split( '/\R/', wp_strip_all_tags( (string) $address ) ) as $line ) {
				$line = trim( $line );
				if ( '' !== $line ) {
					$lines[] = $line;
				}
			}
		}

		$lines[] = (string) wp_parse_url( home_url(), PHP_URL_HOST );

		return array_values( array_filter( $lines, 'strlen' ) );
	}

	/**
	 * Who the order is from, in one line: the first line of the buyer block.
	 * The email subject used the WordPress site title, which is often not the
	 * company name the document itself shows.
	 */
	public static function buyer_name(): string {
		$lines = self::buyer_lines();

		return (string) ( $lines[0] ?? get_bloginfo( 'name' ) );
	}

	/** A table cell's text: an empty code reads as a dash, not as a gap. */
	public static function cell( string $value ): string {
		return '' !== trim( $value ) ? $value : '—';
	}

	/** The customer number this supplier gave the shop, or ''. */
	public static function customer_number( int $supplier_id ): string {
		return $supplier_id > 0 ? trim( (string) get_post_meta( $supplier_id, '_pdwc_account', true ) ) : '';
	}

	/**
	 * The supplier's standing note for every order, or ''.
	 *
	 * Its own field on purpose. The supplier's Notes field is where a buyer
	 * writes things the supplier must never read, so it stays off the document.
	 */
	public static function supplier_note( int $supplier_id ): string {
		return $supplier_id > 0 ? trim( (string) get_post_meta( $supplier_id, '_pdwc_po_note', true ) ) : '';
	}

	/**
	 * The supplier's code for a line.
	 *
	 * Snapshotted on the line when it is added, empty included: a product that
	 * had no supplier code when the order was raised keeps showing none, so a
	 * code added later does not rewrite an order already sent. Only a line
	 * written before the column existed (NULL) falls back to the product's
	 * current supplier SKU.
	 */
	public static function supplier_sku( object $line ): string {
		if ( isset( $line->supplier_sku ) ) {
			return trim( (string) $line->supplier_sku );
		}

		return self::supplier_sku_of( (int) $line->variation_id, (int) $line->product_id );
	}

	/**
	 * The supplier SKU recorded on a product.
	 *
	 * A variation without one of its own uses its parent's, the way WooCommerce
	 * gives a variation its parent's SKU.
	 */
	public static function supplier_sku_of( int $variation_id, int $product_id ): string {
		foreach ( array( $variation_id, $product_id ) as $id ) {
			if ( $id > 0 ) {
				$sku = trim( (string) get_post_meta( $id, Suite::SUPPLIER_SKU_META, true ) );
				if ( '' !== $sku ) {
					return $sku;
				}
			}
		}

		return '';
	}

	/**
	 * Whether any line carries a supplier SKU, so the column is worth a place.
	 *
	 * @param object[] $lines
	 */
	public static function has_supplier_skus( array $lines ): bool {
		foreach ( $lines as $line ) {
			if ( '' !== self::supplier_sku( $line ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the document shows prices.
	 *
	 * The supplier's own choice first, then the store setting: a shop can keep
	 * its costs to itself even when they are entered, for every supplier or just
	 * for one. And off when no line has a cost at all: cost is optional, and a
	 * column of zeroes reads to a supplier as an offer to buy for nothing.
	 *
	 * @param object[] $lines
	 */
	public static function show_prices( array $lines, int $supplier_id = 0 ): bool {
		$choice = $supplier_id > 0 ? Suppliers::sanitize_po_prices( get_post_meta( $supplier_id, '_pdwc_po_prices', true ) ) : '';
		$wanted = '' !== $choice ? 'yes' === $choice : self::settings()->is( 'po_prices' );

		if ( ! $wanted ) {
			return false;
		}

		foreach ( $lines as $line ) {
			if ( (float) $line->unit_cost > 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A line's unit cost or total, as money. A dash while no cost is known: the
	 * supplier read "$0.00" as an order to deliver for nothing.
	 *
	 * @param object $line  The order line.
	 * @param string $field 'unit_cost' or 'line_total'.
	 */
	public static function money( object $line, string $field ): string {
		return (float) $line->unit_cost > 0 ? wc_price( (float) $line->$field ) : self::cell( '' );
	}

	/**
	 * What the figure under the prices is: the order's total only when every
	 * line has a price.
	 *
	 * @param object[] $lines
	 */
	public static function total_label( array $lines ): string {
		foreach ( $lines as $line ) {
			if ( (float) $line->unit_cost <= 0 && (float) $line->qty_ordered > 0 ) {
				return __( 'Total of the lines with a price', 'purchasedesk-for-woocommerce' );
			}
		}

		return __( 'Order total', 'purchasedesk-for-woocommerce' );
	}

	private static function settings(): Settings {
		return new Settings( Bootstrap::core() );
	}
}
