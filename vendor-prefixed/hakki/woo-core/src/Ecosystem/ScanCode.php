<?php
/**
 * What a barcode scanner meant.
 *
 * Many USB scanners are configured to drop an EAN's check digit, or to send a
 * UPC-A with a 0 in front, so the number that arrives is not the one stored on
 * the product - and the label that scans at the supplier's desk finds nothing
 * in the shop. Every caller tries the code exactly as it arrived FIRST; only
 * when no product holds it are the scanner's usual changes tried, and a guess
 * counts only when exactly one product holds what the scanner may have meant.
 * Two candidates is no answer, never a pick: a wrong product on a stock count
 * or a purchase order is worse than "not found".
 *
 * Shared, so a count, a purchase order and a till read the same label alike.
 *
 * @package Hakki\WooCore
 */

namespace ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem;

defined( 'ABSPATH' ) || exit;

final class ScanCode {

	/**
	 * Where a barcode may be stored: WooCommerce's own GTIN field, the two meta
	 * keys barcode plugins agree on, and the SKU (plenty of shops print it).
	 */
	public const KEYS = array( '_global_unique_id', '_barcode', '_ean', '_sku' );

	/**
	 * The code without what a scanner sends around it: spaces, the line end, a
	 * tab, and the non-breaking space trim() leaves in place.
	 *
	 * @param mixed $code Raw scan.
	 */
	public static function clean( $code ): string {
		$code = (string) $code;
		$out  = preg_replace( '/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $code );

		// preg_replace() answers null on invalid UTF-8; fall back, never to ''.
		return null === $out ? trim( $code ) : $out;
	}

	/**
	 * The GS1 check digit for a code's data digits (EAN-13, EAN-8, UPC-A):
	 * weights 3 and 1, alternating from the right.
	 */
	public static function check_digit( string $digits ): int {
		$sum    = 0;
		$weight = 3;
		for ( $i = strlen( $digits ) - 1; $i >= 0; $i-- ) {
			$sum   += (int) $digits[ $i ] * $weight;
			$weight = 4 - $weight;
		}

		return ( 10 - $sum % 10 ) % 10;
	}

	/**
	 * The codes a scanner's usual changes stand for, without the code itself.
	 *
	 * - 14 digits with a 0 in front (GTIN-14): the EAN-13, and with a second 0
	 *   the UPC-A.
	 * - 13 digits with a 0 in front: the UPC-A it carries.
	 * - 12 digits: the EAN-13 without its check digit, or a UPC-A stored with a
	 *   0 in front.
	 * - 11 digits: a UPC-A without its check digit (as 12 digits, or as 13 with
	 *   a 0 in front).
	 * - 7 digits: an EAN-8 without its check digit.
	 *
	 * @param mixed $code Raw scan.
	 * @return string[]
	 */
	public static function forms( $code ): array {
		$code = self::clean( $code );
		if ( ! preg_match( '/^\d{7,14}$/D', $code ) ) {
			return array();
		}

		$forms = array();
		$len   = strlen( $code );

		if ( 14 === $len && '0' === $code[0] ) {
			$forms[] = substr( $code, 1 );
			if ( '0' === $code[1] ) {
				$forms[] = substr( $code, 2 );
			}
		}
		if ( 13 === $len && '0' === $code[0] ) {
			$forms[] = substr( $code, 1 );
		}
		if ( 12 === $len ) {
			$forms[] = $code . self::check_digit( $code );
			$forms[] = '0' . $code;
		}
		if ( 11 === $len ) {
			$upc     = $code . self::check_digit( $code );
			$forms[] = $upc;
			$forms[] = '0' . $upc;
		}
		if ( 7 === $len ) {
			$forms[] = $code . self::check_digit( $code );
		}

		return array_values( array_unique( array_diff( $forms, array( $code ) ) ) );
	}

	/**
	 * The one product a scanner's changed code stands for.
	 *
	 * Null when no product holds one of the codes it may have meant, when two
	 * do, or when a product holds the code exactly as it arrived - the caller's
	 * own exact lookup turned that product down (wrong status, not in this
	 * count), and offering a different product in its place would be a guess
	 * about a code that was read correctly.
	 *
	 * Products and variations of any status but trash; every caller keeps its
	 * own rules on what may be counted, bought or sold.
	 *
	 * @param mixed         $code Raw scan.
	 * @param string[]|null $keys Meta keys to search; defaults to keys().
	 * @return array{id:int,code:string}|null
	 */
	public static function match( $code, ?array $keys = null ): ?array {
		$code  = self::clean( $code );
		$forms = self::forms( $code );
		$keys  = self::keys( $keys );

		if ( ! $forms || ! $keys || self::holders( array( $code ), $keys, 1 ) ) {
			return null;
		}

		$rows = self::holders( $forms, $keys, 2 );
		if ( 1 !== count( $rows ) ) {
			return null;
		}

		return array(
			'id'   => (int) key( $rows ),
			'code' => (string) current( $rows ),
		);
	}

	/**
	 * The product id of match(), or 0.
	 *
	 * @param mixed         $code Raw scan.
	 * @param string[]|null $keys Meta keys to search; defaults to keys().
	 */
	public static function guess( $code, ?array $keys = null ): int {
		$hit = self::match( $code, $keys );

		return $hit ? $hit['id'] : 0;
	}

	/**
	 * The meta keys a lookup searches.
	 *
	 * @param string[]|null $keys A caller's own list, or null for the default.
	 * @return string[]
	 */
	public static function keys( ?array $keys = null ): array {
		if ( null === $keys ) {
			/**
			 * The meta keys a scanned code is searched in.
			 *
			 * A fixed hook name on purpose (see Cost): a slug-prefixed one could
			 * not be shared by the plugins that read the same label.
			 *
			 * @param string[] $keys Meta keys.
			 */
			$keys = (array) apply_filters( 'erenlabs_scan_code_keys', self::KEYS );
		}

		return array_values( array_unique( array_filter( array_map( 'strval', $keys ), 'strlen' ) ) );
	}

	/**
	 * Up to $limit products and variations holding one of these exact codes in
	 * one of these keys: id => the code it holds.
	 *
	 * @param string[] $codes Exact codes.
	 * @param string[] $keys  Meta keys.
	 * @param int      $limit Stop after this many products.
	 * @return array<int,string>
	 */
	private static function holders( array $codes, array $keys, int $limit ): array {
		global $wpdb;

		$codes = array_values( array_filter( array_map( 'strval', $codes ), 'strlen' ) );
		if ( ! $codes || ! $keys ) {
			return array();
		}

		$key_marks  = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
		$code_marks = implode( ', ', array_fill( 0, count( $codes ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- a scan must see the catalogue as it is now; the two interpolated fragments are lists of %s placeholders, one per value passed.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.post_id, MIN(pm.meta_value) AS code
				 FROM %i pm INNER JOIN %i p ON p.ID = pm.post_id
				 WHERE pm.meta_key IN ( {$key_marks} ) AND pm.meta_value IN ( {$code_marks} )
				   AND p.post_type IN ( 'product', 'product_variation' )
				   AND p.post_status IN ( 'publish', 'private', 'draft', 'pending', 'future' )
				 GROUP BY pm.post_id
				 LIMIT %d",
				array_merge( array( $wpdb->postmeta, $wpdb->posts ), $keys, $codes, array( $limit ) )
			),
			ARRAY_A
		);
		// phpcs:enable

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['post_id'] ] = (string) $row['code'];
		}

		return $out;
	}
}
