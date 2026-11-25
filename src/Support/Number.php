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

	/**
	 * A typed number of zero or more, in the shop's own decimal format.
	 *
	 * Accepts digits with the shop's decimal and thousands separators
	 * ("1.234,50" in a shop that writes decimals with a comma). Anything else -
	 * letters, a sign, an exponent, an empty field - is not a number here.
	 *
	 * @param string $raw What was typed. An empty field is the caller's case
	 *                    (it usually means "clear"), and returns null here.
	 * @return float|null Null when the text is not a number of zero or more.
	 */
	public static function non_negative( string $raw ): ?float {
		$raw = trim( $raw );

		if ( '' === $raw || ! preg_match( '/^[0-9.,]+$/', $raw ) || ! preg_match( '/[0-9]/', $raw ) ) {
			return null;
		}

		$normalised = wc_format_decimal( $raw );

		if ( ! is_numeric( $normalised ) ) {
			return null;
		}

		$value = (float) $normalised;

		return ( $value >= 0 && is_finite( $value ) ) ? $value : null;
	}

	/**
	 * A typed stock quantity of zero or more, rounded the way WooCommerce
	 * stores stock (wc_stock_amount()).
	 *
	 * The quantity fields are number inputs with min="0", so a browser never
	 * sends "12abc" or "-5" - but a post that skips the browser did, and
	 * wc_stock_amount() turned "12abc" into 12 received units and kept "-5" as
	 * an ordered quantity (live check of 1.0.17).
	 *
	 * @return float|null Null when the text is not a quantity of zero or more.
	 */
	public static function quantity( string $raw ): ?float {
		$value = self::non_negative( $raw );

		return null === $value ? null : (float) wc_stock_amount( $value );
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
