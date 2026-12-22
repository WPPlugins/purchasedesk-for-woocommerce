<?php
/**
 * Sending a purchase order to the supplier.
 *
 * A purchase order you cannot send is a document, not a workflow — every
 * competitor in this space ships this, and without it the merchant retypes the
 * order into their mail client.
 *
 * Uses the site's own `wp_mail`, so nothing leaves for a third-party service
 * and the plugin needs no `== External services ==` disclosure.
 *
 * @package ErenLabs\PurchaseDesk
 */

namespace ErenLabs\PurchaseDesk\Mail;

use ErenLabs\PurchaseDesk\Data\Document;
use ErenLabs\PurchaseDesk\Data\Orders;
use ErenLabs\PurchaseDesk\Data\Suppliers;

defined( 'ABSPATH' ) || exit;

final class OrderMail {

	/** Order meta-ish option key prefix is avoided: the log lives on the order row. */
	public const SENT_NOTE = '[sent]';

	/**
	 * Send one purchase order.
	 *
	 * @param int    $order_id
	 * @param string $to       Override recipient; empty uses the supplier's email.
	 * @param string $message  Optional note from the buyer, shown above the table.
	 * @return true|\WP_Error
	 */
	public static function send( int $order_id, string $to = '', string $message = '' ) {
		$order = Orders::get( $order_id );

		if ( ! $order ) {
			return new \WP_Error( 'pdwc_no_order', __( 'That purchase order no longer exists.', 'purchasedesk-for-woocommerce' ) );
		}

		if ( Orders::STATUS_CANCELLED === $order->status ) {
			return new \WP_Error( 'pdwc_cancelled', __( 'This purchase order was cancelled, so it was not sent. To send it, set its status back to Draft or Ordered first.', 'purchasedesk-for-woocommerce' ) );
		}

		$lines = Orders::lines( $order_id );

		if ( ! $lines ) {
			return new \WP_Error( 'pdwc_no_lines', __( 'Add at least one product before sending this order.', 'purchasedesk-for-woocommerce' ) );
		}

		$supplier_id = (int) $order->supplier_id;

		if ( '' === $to ) {
			$fields = $supplier_id ? Suppliers::fields( $supplier_id ) : array();
			$to     = (string) ( $fields['_pdwc_email'] ?? '' );
		}

		$to = sanitize_email( $to );

		if ( ! is_email( $to ) ) {
			return new \WP_Error(
				'pdwc_no_email',
				__( 'This supplier has no email address. Add one on the supplier, or type an address to send to.', 'purchasedesk-for-woocommerce' )
			);
		}

		// The SUPPLIER reads this, not the buyer who pressed Send. The only send
		// path is an admin action, and in wp-admin determine_locale() returns the
		// ACTING USER's language -- so the same purchase order went out in two
		// languages depending on who sent it. Measured on the test shop: with the
		// buyer browsing wp-admin in Turkish, PO-00001's requested delivery read
		// "Subat 12, 2026" where the shop renders "February 12, 2026". The plugin
		// ships no translations yet, but mysql2date() is locale-aware on its own,
		// so this bit without one.
		//
		// Same rule as RPSW_Order::in_site_locale() and PriceVeil's quote mail:
		// the document represents the shop, not the person who pressed the button.
		// Switched HERE rather than at the top of the method so the WP_Errors
		// above -- which the buyer reads on screen -- stay in the buyer's language.
		$pdwc_switched = function_exists( 'wc_switch_to_site_locale' );
		if ( $pdwc_switched ) {
			wc_switch_to_site_locale();
		}

		try {
			$subject = sprintf(
				/* translators: 1: purchase order reference, 2: store name. */
				__( 'Purchase order %1$s from %2$s', 'purchasedesk-for-woocommerce' ),
				$order->reference,
				Document::buyer_name()
			);

			$sent = wp_mail(
				$to,
				apply_filters( 'purchasedesk_order_email_subject', $subject, $order ),
				self::body( $order, $lines, $message ),
				array( 'Content-Type: text/html; charset=UTF-8' )
			);
		} finally {
			if ( $pdwc_switched && function_exists( 'wc_restore_locale' ) ) {
				wc_restore_locale();
			}
		}

		if ( ! $sent ) {
			// wp_mail returning false means the site's mail transport refused it;
			// say so plainly rather than claiming success.
			return new \WP_Error(
				'pdwc_mail_failed',
				__( 'WordPress could not send the email. Check your site\'s email settings — an SMTP plugin usually fixes this.', 'purchasedesk-for-woocommerce' )
			);
		}

		self::log_sent( $order, $to );

		/**
		 * Fires after a purchase order has been emailed.
		 *
		 * @param int    $order_id
		 * @param string $to
		 */
		do_action( 'purchasedesk_order_emailed', $order_id, $to );

		return true;
	}

	/**
	 * Record that it went, and where. Appended to the order's own notes so the
	 * history travels with the order rather than living in a separate table
	 * nobody thinks to look in.
	 */
	private static function log_sent( object $order, string $to ): void {
		$stamp = sprintf(
			/* translators: 1: date and time, 2: email address. */
			__( 'Emailed %1$s to %2$s', 'purchasedesk-for-woocommerce' ),
			date_i18n( get_option( 'date_format' ) . ' H:i' ),
			$to
		);

		$notes = trim( (string) $order->notes );
		$notes = '' === $notes ? $stamp : $notes . "\n" . $stamp;

		Orders::update( (int) $order->id, array( 'notes' => $notes ) );
	}

	/**
	 * The email body.
	 *
	 * Deliberately plain HTML with inline styles: purchasing email lands in
	 * Outlook and webmail clients that strip stylesheets, and a supplier needs
	 * to read the quantities, not admire the layout.
	 *
	 * @param object   $order
	 * @param object[] $lines
	 */
	private static function body( object $order, array $lines, string $message ): string {
		$supplier_id = (int) $order->supplier_id;
		$supplier    = Suppliers::name( $supplier_id );
		$customer_no = Document::customer_number( $supplier_id );
		$po_note     = Document::supplier_note( $supplier_id );
		$codes       = Document::has_supplier_skus( $lines );
		$prices      = Document::show_prices( $lines, $supplier_id );

		$out  = '<div style="font-family:-apple-system,Segoe UI,Helvetica,Arial,sans-serif;font-size:14px;color:#1d2327;">';
		$out .= '<h2 style="margin:0 0 4px;">' . esc_html(
			sprintf(
				/* translators: %s: purchase order reference. */
				__( 'Purchase order %s', 'purchasedesk-for-woocommerce' ),
				$order->reference
			)
		) . '</h2>';

		$buyer = Document::buyer_lines();
		$out  .= '<p style="margin:0 0 16px;color:#50575e;line-height:1.5;"><strong style="color:#1d2327;">' . esc_html( (string) array_shift( $buyer ) ) . '</strong>'
			. ( $buyer ? '<br />' . implode( '<br />', array_map( 'esc_html', $buyer ) ) : '' ) . '</p>';

		if ( '' !== $supplier ) {
			$out .= '<p style="margin:0 0 4px;"><strong>' . esc_html__( 'To:', 'purchasedesk-for-woocommerce' ) . '</strong> ' . esc_html( $supplier ) . '</p>';
		}

		if ( '' !== $customer_no ) {
			$out .= '<p style="margin:0 0 4px;"><strong>' . esc_html__( 'Customer number:', 'purchasedesk-for-woocommerce' ) . '</strong> ' . esc_html( $customer_no ) . '</p>';
		}

		if ( $order->expected_date ) {
			$out .= '<p style="margin:0 0 16px;"><strong>' . esc_html__( 'Requested delivery:', 'purchasedesk-for-woocommerce' ) . '</strong> '
				. esc_html( mysql2date( get_option( 'date_format' ), $order->expected_date ) ) . '</p>';
		}

		if ( '' !== $po_note ) {
			$out .= '<div style="margin:0 0 16px;padding:10px 14px;background:#f6f7f7;border-left:3px solid #1d2327;">'
				. '<div style="font-size:11px;font-weight:700;letter-spacing:0.06em;text-transform:uppercase;color:#646970;margin:0 0 4px;">' . esc_html__( 'Instructions', 'purchasedesk-for-woocommerce' ) . '</div>'
				. '<div style="white-space:pre-wrap;">' . esc_html( $po_note ) . '</div></div>';
		}

		if ( '' !== trim( $message ) ) {
			$out .= '<p style="margin:0 0 16px;white-space:pre-wrap;">' . esc_html( $message ) . '</p>';
		}

		$out .= '<table cellpadding="6" cellspacing="0" border="0" style="width:100%;border-collapse:collapse;">';
		$out .= '<tr style="border-bottom:2px solid #1d2327;text-align:left;">';
		$out .= '<th style="text-align:left;">' . esc_html__( 'Product', 'purchasedesk-for-woocommerce' ) . '</th>';
		if ( $codes ) {
			$out .= '<th style="text-align:left;">' . esc_html__( 'Supplier SKU', 'purchasedesk-for-woocommerce' ) . '</th>';
		}
		$out .= '<th style="text-align:left;">' . esc_html( $codes ? __( 'Our SKU', 'purchasedesk-for-woocommerce' ) : __( 'SKU', 'purchasedesk-for-woocommerce' ) ) . '</th>';
		$out .= '<th style="text-align:right;">' . esc_html__( 'Quantity', 'purchasedesk-for-woocommerce' ) . '</th>';
		if ( $prices ) {
			$out .= '<th style="text-align:right;">' . esc_html__( 'Unit cost', 'purchasedesk-for-woocommerce' ) . '</th>';
			$out .= '<th style="text-align:right;">' . esc_html__( 'Total', 'purchasedesk-for-woocommerce' ) . '</th>';
		}
		$out .= '</tr>';

		foreach ( $lines as $line ) {
			$out .= '<tr style="border-bottom:1px solid #dcdcde;">';
			$out .= '<td>' . esc_html( $line->name ) . '</td>';
			if ( $codes ) {
				$out .= '<td style="white-space:nowrap;">' . esc_html( Document::cell( Document::supplier_sku( $line ) ) ) . '</td>';
			}
			$out .= '<td style="white-space:nowrap;">' . esc_html( Document::cell( (string) $line->sku ) ) . '</td>';
			$out .= '<td style="text-align:right;">' . esc_html( (string) (float) $line->qty_ordered ) . '</td>';
			if ( $prices ) {
				$out .= '<td style="text-align:right;">' . wp_strip_all_tags( Document::money( $line, 'unit_cost' ) ) . '</td>';
				$out .= '<td style="text-align:right;">' . wp_strip_all_tags( Document::money( $line, 'line_total' ) ) . '</td>';
			}
			$out .= '</tr>';
		}

		if ( $prices ) {
			$out .= '<tr><td colspan="' . esc_attr( (string) ( $codes ? 5 : 4 ) ) . '" style="text-align:right;font-weight:700;padding-top:10px;">'
				. esc_html( Document::total_label( $lines ) ) . '</td>';
			$out .= '<td style="text-align:right;font-weight:700;padding-top:10px;">'
				. wp_strip_all_tags( wc_price( (float) $order->total ) ) . '</td></tr>';
		}

		$out .= '</table>';
		$out .= '</div>';

		return apply_filters( 'purchasedesk_order_email_body', $out, $order, $lines );
	}
}
