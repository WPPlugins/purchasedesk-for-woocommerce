<?php
/**
 * Finding products — by name, SKU or barcode.
 *
 * The first version made the buyer type an exact product ID or SKU, which is
 * the one thing nobody can do from memory. This is the lookup behind both the
 * PO-line search box and the scan-to-receive field.
 *
 * @package ErenLabs\PurchaseDesk
 */

namespace ErenLabs\PurchaseDesk\Data;

use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem\Cost;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem\ScanCode;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem\Suite;

defined( 'ABSPATH' ) || exit;

final class Catalog {

	/**
	 * Barcode meta keys we READ, in priority order. Writing is a settings
	 * choice; reading is always all of them, because a store that adopted any
	 * barcode plugin should be able to scan on day one.
	 */
	public const BARCODE_KEYS = array( '_global_unique_id', '_barcode' );

	/**
	 * Search the catalogue for the PO-line picker.
	 *
	 * @param string $term  What the buyer typed.
	 * @param int    $limit Max rows.
	 * @return array<int, array{id:int,name:string,sku:string,barcode:string,stock:?float,cost:?float,supplier:string,type:string}>
	 */
	public static function search( string $term, int $limit = 20 ): array {
		$term = trim( $term );
		if ( mb_strlen( $term ) < 2 ) {
			return array();
		}

		$ids = array();

		// An exact code match is what a scanner produces, so it wins outright.
		$exact = self::by_code( $term );
		if ( $exact ) {
			$ids[] = $exact;
		}

		// wc_get_products' 's' searches name, SKU and excerpt via WooCommerce's
		// own product query, which already handles variations sensibly.
		//
		// Ask it for what row() will actually accept. A variable PARENT cannot be
		// bought, so row() returns null for one, and including them here spent the
		// limit on rows that were about to be thrown away. Measured on the test
		// shop: "Tee" with a limit of 5 fetched FIVE variable parents and returned
		// nothing at all, while the same term at a wider limit listed four buyable
		// products. resolve() runs exactly that five-row search, so typing "Tee"
		// and submitting answered "no product matched" while the picker sitting
		// beside it was showing them.
		//
		// Derived from the registered types rather than hard-coded, so a custom
		// product type from another plugin stays searchable.
		$buyable_types = array_values( array_diff( array_keys( wc_get_product_types() ), array( 'variable' ) ) );

		$found = wc_get_products(
			array(
				'status'  => array( 'publish', 'private' ),
				'limit'   => $limit,
				's'       => $term,
				'type'    => $buyable_types,
				'orderby' => 'title',
				'order'   => 'ASC',
				'return'  => 'ids',
			)
		);
		foreach ( (array) $found as $id ) {
			$ids[] = (int) $id;
		}

		// Variations are not returned by a plain product search, so look them up
		// by SKU separately — buying is usually done at variation level.
		foreach ( self::variation_ids_by_sku( $term, $limit ) as $id ) {
			$ids[] = $id;
		}

		// ...and by NAME. A shop that sells a tee in five colours types "tee" or
		// "tee blue"; the parent cannot be bought, so the box answered nothing.
		foreach ( self::variation_ids_by_name( $term, $limit ) as $id ) {
			$ids[] = $id;
		}

		$ids = array_values( array_unique( array_filter( $ids ) ) );

		if ( ! $ids ) {
			return array();
		}

		// One prime and one on-order query for the whole page, not per row. The
		// candidate set is bounded by the three queries above plus the exact match,
		// so this is at most 3 x $limit + 1 ids.
		_prime_post_caches( $ids, false, true );
		$on_order = Reorder::on_order();

		$out = array();

		foreach ( $ids as $id ) {
			$row = self::row( (int) $id, $on_order );

			// Cut to $limit on rows that SURVIVED, not on candidates. by_code()
			// can still hand us a parent by its SKU, and a post can disappear
			// between the query and here; slicing before this point turned both
			// into missing results rather than into the next result down.
			if ( ! $row ) {
				continue;
			}

			$out[] = $row;

			if ( count( $out ) >= $limit ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * Resolve what someone TYPED into a product, whether or not they picked a
	 * suggestion from the list.
	 *
	 * by_code() alone matches an exact SKU, barcode or id — so a buyer who types
	 * a product NAME and submits gets "no product matched" every single time,
	 * which is the most common way to use the box. Fall back to the same search
	 * the picker runs and accept it when exactly one product answers.
	 *
	 * @return array{id:int,reason:string} reason: matched | none | ambiguous
	 */
	public static function resolve( string $typed ): array {
		$typed = trim( $typed );

		if ( '' === $typed ) {
			return array(
				'id'     => 0,
				'reason' => 'none',
			);
		}

		$exact = self::by_code( $typed );
		if ( $exact ) {
			return array(
				'id'     => $exact,
				'reason' => 'matched',
			);
		}

		$hits = self::search( $typed, 5 );

		if ( ! $hits ) {
			return array(
				'id'     => 0,
				'reason' => 'none',
			);
		}

		// An exact name match wins even when several products share a prefix
		// ("Şort" vs "Şort Uzun") — otherwise the common case reads as ambiguous.
		foreach ( $hits as $hit ) {
			if ( 0 === strcasecmp( $hit['name'], $typed ) ) {
				return array(
					'id'     => (int) $hit['id'],
					'reason' => 'matched',
				);
			}
		}

		if ( 1 === count( $hits ) ) {
			return array(
				'id'     => (int) $hits[0]['id'],
				'reason' => 'matched',
			);
		}

		// Several candidates: guessing would silently order the wrong product.
		return array(
			'id'     => 0,
			'reason' => 'ambiguous',
		);
	}

	/**
	 * Resolve ONE product from a scanned or typed code: barcode, SKU, or a bare
	 * numeric id. Returns 0 when nothing matches unambiguously.
	 */
	/**
	 * Barcode META keys only — never a SKU, never a bare post id.
	 *
	 * by_code() below is the SCANNER's lookup and deliberately widens to a post
	 * id as a last resort, which is right at a receiving bench and wrong
	 * everywhere else. A CSV column of numeric codes run through by_code() would
	 * silently write costs onto whatever products happen to hold those post ids,
	 * so bulk callers use this instead.
	 */
	public static function by_barcode( string $code ): int {
		// clean(), not trim(), as by_code() does: an import row or a scanner can
		// leave a non-breaking space around the code.
		$code = ScanCode::clean( $code );
		if ( '' === $code ) {
			return 0;
		}

		foreach ( self::barcode_keys() as $key ) {
			if ( '_sku' === $key ) {
				continue;
			}
			$found = self::ids_by_meta( $key, $code, 1 );
			if ( $found ) {
				return (int) $found[0];
			}
		}

		return 0;
	}

	public static function by_code( string $code ): int {
		// clean(), not trim(): a scanner in keyboard mode can leave a non-breaking
		// space around the code, and trim() keeps it.
		$code = ScanCode::clean( $code );
		if ( '' === $code ) {
			return 0;
		}

		$by_barcode = self::by_barcode( $code );
		if ( $by_barcode ) {
			return $by_barcode;
		}

		$by_sku = wc_get_product_id_by_sku( $code );
		if ( $by_sku ) {
			return (int) $by_sku;
		}

		// The scanner changed the code - dropped an EAN's check digit, put a 0 in
		// front of a UPC - so the label that scans at the supplier's desk found
		// nothing here. The one product that holds what it meant, never one of
		// two; and BEFORE the bare-id fallback below, so a scanned barcode can
		// never land on whatever post happens to carry that number as its id.
		$guess = ScanCode::guess( $code, array_merge( self::barcode_keys(), array( '_sku' ) ) );
		if ( $guess ) {
			return $guess;
		}

		// A bare number is only a product id if it actually resolves to one —
		// otherwise a scanned numeric barcode would silently match a random post.
		if ( ctype_digit( $code ) ) {
			$product = wc_get_product( (int) $code );
			if ( $product instanceof \WC_Product ) {
				return $product->get_id();
			}
		}

		return 0;
	}

	/** Read-side barcode keys, filterable so a store can add its own. */
	public static function barcode_keys(): array {
		return array_values( array_filter( (array) apply_filters( 'purchasedesk_barcode_keys', self::BARCODE_KEYS ) ) );
	}

	/** The barcode currently stored on a product, from whichever key holds one. */
	public static function barcode_of( int $product_id ): string {
		foreach ( self::barcode_keys() as $key ) {
			$value = get_post_meta( $product_id, $key, true );
			if ( '' !== $value && null !== $value ) {
				return (string) $value;
			}
		}

		$product = wc_get_product( $product_id );

		return $product instanceof \WC_Product ? (string) $product->get_sku() : '';
	}

	/**
	 * One search-result row, shaped for the picker UI.
	 *
	 * @param array<int,float>|null $on_order Pre-computed outstanding quantities;
	 *                                        pass one map for a whole result set
	 *                                        rather than querying per row.
	 */
	public static function row( int $id, ?array $on_order = null ): ?array {
		$product = wc_get_product( $id );
		if ( ! $product instanceof \WC_Product ) {
			return null;
		}

		// A variable PARENT cannot be bought — its variations can.
		if ( $product->is_type( 'variable' ) ) {
			return null;
		}

		$supplier_id = Suite::supplier_of( $product );

		// "12 in stock" while 200 are already on a purchase order is how the same
		// thing gets bought twice. The number costs one grouped query for the
		// whole page, so there is no reason to withhold it.
		$incoming = null === $on_order ? Reorder::on_order() : $on_order;

		// A variation on its product's stock shares that pool, and the figure in
		// the stock column is the pool's: so is the one on its way.
		$pool = 'parent' === $product->get_manage_stock() ? $product->get_parent_id() : $product->get_id();

		return array(
			'id'       => $product->get_id(),
			'name'     => $product->get_name(),
			'sku'      => (string) $product->get_sku(),
			'barcode'  => self::barcode_of( $product->get_id() ),
			'stock'    => $product->managing_stock() ? (float) $product->get_stock_quantity() : null,
			'on_order' => (float) ( $incoming[ $pool ] ?? 0 ),
			'cost'     => Cost::get( $product ),
			'supplier' => Suite::supplier_name( $supplier_id ),
			'thumb'    => self::thumb( $product ),
			'type'     => $product->get_type(),
		);
	}

	/**
	 * A small product image for the picker.
	 *
	 * Recognition beats reading: a buyer scanning a dropdown of near-identical
	 * names picks the right one from the picture, and it is the cheapest thing
	 * in this whole plugin that makes it feel finished.
	 */
	private static function thumb( \WC_Product $product ): string {
		$image_id = (int) $product->get_image_id();

		// A variation with no image of its own shows its parent's.
		if ( ! $image_id && $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( $parent instanceof \WC_Product ) {
				$image_id = (int) $parent->get_image_id();
			}
		}

		return $image_id ? (string) wp_get_attachment_image_url( $image_id, 'thumbnail' ) : '';
	}

	/**
	 * Variations whose name or options contain every word typed.
	 *
	 * WooCommerce keeps the product's name in a variation's title and its options
	 * ("Color: Blue") in the excerpt, and a post search reads both.
	 *
	 * @return int[]
	 */
	private static function variation_ids_by_name( string $term, int $limit ): array {
		$ids = get_posts(
			array(
				'post_type'      => 'product_variation',
				'post_status'    => array( 'publish', 'private' ),
				's'              => $term,
				'posts_per_page' => $limit,
				'orderby'        => array(
					'title'      => 'ASC',
					'menu_order' => 'ASC',
					'ID'         => 'ASC',
				),
				'fields'         => 'ids',
			)
		);

		// Not the variations of a draft or trashed product: a simple product in
		// that state is not offered either.
		return array_values(
			array_filter(
				array_map( 'intval', $ids ),
				static function ( int $id ): bool {
					return in_array( get_post_status( (int) wp_get_post_parent_id( $id ) ), array( 'publish', 'private' ), true );
				}
			)
		);
	}

	/**
	 * @return int[]
	 */
	private static function ids_by_meta( string $key, string $value, int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- indexed meta lookup for a scan; a WP_Query meta_query here is slower and no safer.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT pm.post_id FROM %i pm INNER JOIN %i p ON p.ID = pm.post_id
				 WHERE pm.meta_key = %s AND pm.meta_value = %s
				   AND p.post_type IN (%s, %s) AND p.post_status IN (%s, %s)
				 LIMIT %d',
				$wpdb->postmeta,
				$wpdb->posts,
				$key,
				$value,
				'product',
				'product_variation',
				'publish',
				'private',
				$limit
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * @return int[]
	 */
	private static function variation_ids_by_sku( string $term, int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- variation SKUs are not covered by the product query above.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT pm.post_id FROM %i pm INNER JOIN %i p ON p.ID = pm.post_id
				 WHERE pm.meta_key = %s AND pm.meta_value LIKE %s
				   AND p.post_type = %s AND p.post_status IN (%s, %s)
				 LIMIT %d',
				$wpdb->postmeta,
				$wpdb->posts,
				'_sku',
				'%' . $wpdb->esc_like( $term ) . '%',
				'product_variation',
				'publish',
				'private',
				$limit
			)
		);

		return array_map( 'intval', (array) $ids );
	}
}
