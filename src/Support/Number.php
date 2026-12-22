<?php
/**
 * Reading a number a person typed.
 *
 * wc_format_decimal() is a FORMATTER, not a validator: it strips whatever is
 * not a digit, a dot or a minus, so "abc" becomes "" and then 0, "12abc"
 * becomes 12 and "-5" stays -5. Cast straight to float, a typo in a unit-cost
 * field silently became a cost of zero - written to the product, carried into
 * stock value and margins, with a "saved" notice on top (live check of 1.0.16).
 *
 * Every field that takes a quantity, a cost or a threshold from a person reads
 * it through here first, and keeps the value it had when this says no.
 *
 * @package ErenLabs\PurchaseDesk
 */

namespace ErenLabs\PurchaseDesk\Support;

defined( 'ABSPATH' ) || exit;

final class Number {

	/** No single quantity or amount is larger; what is, is a slip of the keyboard. */
	public const MAX = 999999999;

	/**
	 * A typed number of zero or more, in the shop's own decimal format.
	 *
	 * Accepts digits with decimal and thousands marks ("1.234,50" in a shop that
	 * writes decimals with a comma). Anything else - letters, a sign, an
	 * exponent, an empty field - is not a number here.
	 *
	 * For TEXT fields. A number input posts dot-decimals whatever the shop
	 * writes: read that with from_input() or quantity().
	 *
	 * @param string $raw What was typed. An empty field is the caller's case
	 *                    (it usually means "clear"), and returns null here.
	 * @return float|null Null when the text is not a number from zero to MAX.
	 */
	public static function non_negative( string $raw ): ?float {
		$value = self::read( $raw );

		return ( null !== $value && $value <= self::MAX ) ? $value : null;
	}

	/**
	 * What a number input posted: dot-decimal in every shop, so "1.500" is one
	 * and a half even where a dot groups thousands. Text that is not in that
	 * form did not come from a number input and is read as typed.
	 *
	 * @return float|null Null when the text is not a number from zero to MAX.
	 */
	public static function from_input( string $raw ): ?float {
		$raw = trim( $raw );

		if ( 1 !== preg_match( '/^(\d+\.?\d*|\.\d+)$/', $raw ) ) {
			return self::non_negative( $raw );
		}

		return (float) $raw <= self::MAX ? (float) $raw : null;
	}

	/**
	 * A stock quantity of zero or more, from a number input.
	 *
	 * wc_stock_amount() is intval() unless the shop filters it, so 2.5 received
	 * was booked as 2 without a word. Where stock is whole, a fraction is not a
	 * quantity.
	 *
	 * @return float|null Null when the text is not a quantity of this shop.
	 */
	public static function quantity( string $raw ): ?float {
		$value = self::from_input( $raw );

		if ( null === $value || ( self::whole_stock() && floor( $value ) !== $value ) ) {
			return null;
		}

		return (float) wc_stock_amount( $value );
	}

	/** Does this shop count stock in whole units? */
	public static function whole_stock(): bool {
		return 1.5 !== (float) wc_stock_amount( 1.5 );
	}

	/**
	 * The step of a quantity input. A fraction already stored (the shop counted
	 * in fractions once) must not lock the form it is shown in.
	 */
	public static function step( float $shown = 0.0 ): string {
		return ( self::whole_stock() && floor( $shown ) === $shown ) ? '1' : 'any';
	}

	/**
	 * Why a refused text was refused, as a notice key: 'number_large',
	 * 'qty_fraction', or $fallback when it is no number at all.
	 */
	public static function problem( string $raw, string $fallback ): string {
		$value = self::from_input( $raw ) ?? self::read( $raw );

		if ( null === $value ) {
			return $fallback;
		}

		return $value > self::MAX ? 'number_large' : 'qty_fraction';
	}

	/** The words for problem()'s two own keys; '' for any other. */
	public static function message( string $problem ): string {
		switch ( $problem ) {
			case 'number_large':
				return __( 'That number is too large. Enter 999,999,999 or less.', 'purchasedesk-for-woocommerce' );
			case 'qty_fraction':
				return __( 'This shop counts stock in whole units, so a quantity cannot have a fraction. Enter a whole number.', 'purchasedesk-for-woocommerce' );
		}

		return '';
	}

	/**
	 * Read a number the way a person writes it in this shop.
	 *
	 * - Both marks: the LAST is the decimal mark ("1.234,50", "1,234.50").
	 * - One mark, several times: grouping ("1.250.000").
	 * - One mark, once: the shop's decimal mark is a decimal. The other is
	 *   grouping in the one shape grouping has (one to three digits not starting
	 *   with 0, then exactly three), else it can only be a decimal: with a
	 *   decimal comma "1.000" is a thousand, and "3.75" three and three quarters.
	 *
	 * wc_format_decimal() dropped every mark it did not expect: "3,75" was 375 in
	 * a dot shop and "1.000" was 1 in a comma shop. readMoney() in admin.js reads
	 * the same way, and so does Quick Variable Products.
	 */
	private static function read( string $raw ): ?float {
		$raw = trim( $raw );
		$dec = wc_get_price_decimal_separator();

		if ( '.' !== $dec && ',' !== $dec ) {
			$raw = '' === $dec ? $raw : str_replace( $dec, '.', $raw );
			$dec = '.';
		}

		// Spaces and apostrophes can only group: 1 250,00 and 1'250.00.
		$raw = (string) preg_replace_callback(
			"/^[1-9]\d{0,2}(?:[\s\x{2019}']\d{3})+(?=[.,]|$)/u",
			static function ( array $m ): string {
				return (string) preg_replace( '/\D/', '', $m[0] );
			},
			$raw
		);

		if ( 1 !== preg_match( '/^[0-9.,]+$/', $raw ) ) {
			return null;
		}

		$grouped = static function ( string $text, string $mark ): bool {
			return 1 === preg_match( '/^[1-9]\d{0,2}(?:' . preg_quote( $mark, '/' ) . '\d{3})+$/', $text );
		};
		$comma   = strrpos( $raw, ',' );
		$dot     = strrpos( $raw, '.' );

		if ( false !== $comma && false !== $dot ) {
			$mark = $comma > $dot ? ',' : '.';
			$bits = explode( $mark, $raw );
			if ( 2 !== count( $bits ) || ! $grouped( $bits[0], ',' === $mark ? '.' : ',' ) ) {
				return null;
			}
			$raw = str_replace( array( '.', ',' ), '', $bits[0] ) . '.' . $bits[1];
		} elseif ( false !== $comma || false !== $dot ) {
			$mark = false !== $comma ? ',' : '.';
			$many = substr_count( $raw, $mark ) > 1;
			if ( ( $many || $mark !== $dec ) && $grouped( $raw, $mark ) ) {
				$raw = str_replace( $mark, '', $raw );
			} elseif ( $many ) {
				return null;
			} else {
				$raw = str_replace( $mark, '.', $raw );
			}
		}

		return 1 === preg_match( '/^(\d+\.?\d*|\.\d+)$/', $raw ) ? (float) $raw : null;
	}

	/**
	 * A typed whole number of zero or more: days, digits, rows per page.
	 *
	 * absint() is not a validator either: "-5" became 5 and "12abc" 12, both
	 * saved without a word (live check of 1.0.17).
	 *
	 * @return int|null Null when the text is not a whole number of zero or more.
	 */
	public static function whole( string $raw ): ?int {
		$raw = trim( $raw );

		if ( '' === $raw || ! ctype_digit( $raw ) || strlen( $raw ) > 9 ) {
			return null;
		}

		return (int) $raw;
	}
}
