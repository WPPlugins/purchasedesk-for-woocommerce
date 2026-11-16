<?php
/**
 * Suppliers.
 *
 * A post type rather than a custom table, deliberately: docs/ECOSYSTEM.md
 * promises sibling plugins they can resolve a supplier name with nothing but
 * `get_post()`. That guarantee is worth more than the tidiness of a fourth table.
 *
 * The post type name and the product-link meta are ECOSYSTEM identifiers (fixed
 * `erenlabs_*` strings, shared). Supplier detail fields are ours alone and stay
 * plugin-prefixed.
 *
 * @package ErenLabs\PurchaseDesk
 */

namespace ErenLabs\PurchaseDesk\Data;

use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem\Suite;

defined( 'ABSPATH' ) || exit;

final class Suppliers {

	public const POST_TYPE = Suite::SUPPLIER_POST_TYPE;

	/** Our own detail fields. Four-char prefix — wp.org rejects three. */
	public const FIELDS = array(
		'_pdwc_email'     => 'sanitize_email',
		'_pdwc_phone'     => 'sanitize_text_field',
		'_pdwc_contact'   => 'sanitize_text_field',
		'_pdwc_address'   => 'sanitize_textarea_field',
		'_pdwc_lead_days' => 'absint',
		'_pdwc_notes'     => 'sanitize_textarea_field',
		// Printed on the purchase order; Notes above never is (Data\Document).
		'_pdwc_account'   => 'sanitize_text_field',
		'_pdwc_po_note'   => 'sanitize_textarea_field',
		// '' follows the store setting; 'yes' / 'no' override it for this supplier.
		'_pdwc_po_prices' => __CLASS__ . '::sanitize_po_prices',
	);

	/**
	 * Prices on this supplier's orders: '' (the store setting), 'yes' or 'no'.
	 * Anything else is the store setting, never a guess.
	 *
	 * @param mixed $value
	 */
	public static function sanitize_po_prices( $value ): string {
		$value = sanitize_key( (string) $value );

		return in_array( $value, array( 'yes', 'no' ), true ) ? $value : '';
	}

	/**
	 * Registered with show_ui false: the plugin renders its own screens, and a
	 * second "Suppliers" menu appearing under Posts would be a confusing
	 * duplicate. Registration itself stays unconditional so sibling plugins can
	 * rely on post_type_exists().
	 */
	public static function register(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'          => array(
					'name'          => __( 'Suppliers', 'purchasedesk-for-woocommerce' ),
					'singular_name' => __( 'Supplier', 'purchasedesk-for-woocommerce' ),
				),
				'public'          => false,
				'show_ui'         => false,
				'show_in_menu'    => false,
				'show_in_rest'    => false,
				'hierarchical'    => false,
				'supports'        => array( 'title' ),
				'capability_type' => 'post',
				'map_meta_cap'    => true,
			)
		);
	}

	public static function create( string $name, array $fields = array() ): int {
		$name = sanitize_text_field( $name );
		if ( '' === $name ) {
			return 0;
		}

		$id = wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_title'  => $name,
				'post_status' => 'publish',
			),
			true
		);

		if ( is_wp_error( $id ) || ! $id ) {
			return 0;
		}

		self::save_fields( (int) $id, $fields );

		return (int) $id;
	}

	public static function update( int $id, string $name, array $fields = array() ): bool {
		if ( ! self::exists( $id ) ) {
			return false;
		}

		$name = sanitize_text_field( $name );
		if ( '' !== $name ) {
			wp_update_post(
				array(
					'ID'         => $id,
					'post_title' => $name,
				)
			);
		}

		self::save_fields( $id, $fields );

		return true;
	}

	public static function delete( int $id ): bool {
		if ( ! self::exists( $id ) ) {
			return false;
		}

		// Trashed, not force-deleted: purchase orders reference this row and a
		// supplier deleted by a mis-click should be recoverable.
		return (bool) wp_trash_post( $id );
	}

	/** A supplier that is present and not in the trash. */
	public static function exists( int $id ): bool {
		if ( $id <= 0 ) {
			return false;
		}
		$post = get_post( $id );

		return $post && self::POST_TYPE === $post->post_type && 'trash' !== $post->post_status;
	}

	/**
	 * Present at all, including trashed.
	 *
	 * Dropdowns need this: an order pointing at a trashed supplier must still
	 * find a matching <option>, or the browser silently selects the first one
	 * ("— None —") and the next save wipes the link.
	 */
	public static function exists_any( int $id ): bool {
		if ( $id <= 0 ) {
			return false;
		}
		$post = get_post( $id );

		return (bool) $post && self::POST_TYPE === $post->post_type;
	}

	/** @return \WP_Post[] */
	public static function all( array $args = array() ): array {
		return get_posts(
			array_merge(
				array(
					'post_type'      => self::POST_TYPE,
					'post_status'    => 'publish',
					// phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- a deliberate ceiling, not an unbounded query: a shop with more suppliers than this pages through the list screen instead.
					'posts_per_page' => 200,
					'orderby'        => 'title',
					'order'          => 'ASC',
				),
				$args
			)
		);
	}

	/**
	 * How many products point at this supplier.
	 *
	 * Used to state the blast radius before a supplier is removed — a count is
	 * the difference between an informed decision and a confirm dialog.
	 */
	public static function product_count( int $id ): int {
		global $wpdb;

		if ( $id <= 0 ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one COUNT for a confirmation string.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE meta_key = %s AND meta_value = %s',
				$wpdb->postmeta,
				Suite::SUPPLIER_META,
				(string) $id
			)
		);
	}

	public static function name( int $id ): string {
		return Suite::supplier_name( $id );
	}

	/**
	 * Options for a supplier <select>, always including the one currently
	 * selected even when it has been trashed — otherwise the browser falls back
	 * to the first option and the next save silently unlinks the supplier.
	 *
	 * @return array<string, string> value => label
	 */
	public static function options( int $selected = 0 ): array {
		$options = array( '' => __( '— None —', 'purchasedesk-for-woocommerce' ) );

		// Import::supplier_index() states the rule beside its own call: "Suppliers::all()
		// defaults to 200 for screen listings. Inheriting that here would silently make
		// supplier 201 unmatchable." This list is not a screen listing -- it IS the
		// <select> on the product panel, the purchase-order screen and the planning
		// screen, so a shop past 200 suppliers simply could not assign the ones above
		// the cap. Worse, the trash-safety branch below then misread a LIVE supplier as
		// trashed, because it is missing from $options for a different reason.
		foreach ( self::all( array( 'posts_per_page' => -1 ) ) as $supplier ) {
			$options[ (string) $supplier->ID ] = $supplier->post_title;
		}

		if ( $selected > 0 && ! isset( $options[ (string) $selected ] ) && self::exists_any( $selected ) ) {
			$options[ (string) $selected ] = sprintf(
				/* translators: %s: supplier name. */
				__( '%s (in trash)', 'purchasedesk-for-woocommerce' ),
				get_the_title( $selected )
			);
		}

		return $options;
	}

	/** @return array<string, mixed> */
	public static function fields( int $id ): array {
		$out = array();
		foreach ( array_keys( self::FIELDS ) as $key ) {
			$out[ $key ] = get_post_meta( $id, $key, true );
		}

		return $out;
	}

	private static function save_fields( int $id, array $fields ): void {
		foreach ( self::FIELDS as $key => $sanitizer ) {
			if ( ! array_key_exists( $key, $fields ) ) {
				continue;
			}
			$value = call_user_func( $sanitizer, $fields[ $key ] );
			if ( '' === $value || null === $value ) {
				delete_post_meta( $id, $key );
			} else {
				update_post_meta( $id, $key, $value );
			}
		}
	}

	/* --------------------------------------------------------------------- *
	 * Product link (ecosystem contract)
	 * --------------------------------------------------------------------- */

	public static function link_product( int $product_id, int $supplier_id, string $supplier_sku = '' ): void {
		if ( $supplier_id > 0 ) {
			update_post_meta( $product_id, Suite::SUPPLIER_META, $supplier_id );
		} else {
			delete_post_meta( $product_id, Suite::SUPPLIER_META );
		}

		if ( '' !== $supplier_sku ) {
			update_post_meta( $product_id, Suite::SUPPLIER_SKU_META, sanitize_text_field( $supplier_sku ) );
		} else {
			delete_post_meta( $product_id, Suite::SUPPLIER_SKU_META );
		}
	}

	public static function for_product( int $product_id ): int {
		return Suite::supplier_of( $product_id );
	}

	/**
	 * The supplier SKU recorded against a product.
	 *
	 * The planning grid has to know whether a posted SKU differs from the stored
	 * one before it writes, and the meta key belongs beside the writer rather
	 * than being spelled out again at the call site.
	 *
	 * @param int $product_id Product.
	 * @return string Empty string when none is set.
	 */
	public static function sku_for_product( int $product_id ): string {
		return (string) get_post_meta( $product_id, Suite::SUPPLIER_SKU_META, true );
	}

	/**
	 * SalesDesk POS wrote a free-text supplier NAME to `_sdpw_supplier` and never
	 * read it back. Offer it as a match hint when a store adopts PurchaseDesk, so
	 * those typed names can become real supplier records instead of being lost.
	 */
	public static function legacy_name_hint( int $product_id ): string {
		return (string) get_post_meta( $product_id, '_sdpw_supplier', true );
	}
}
