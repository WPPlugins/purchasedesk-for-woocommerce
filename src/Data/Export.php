<?php
/**
 * Your own records, back out again — free, and deliberately so.
 *
 * The plugin ships a full CSV importer in the free tier. Holding the EXPORT
 * behind a licence would mean a merchant can put data in but must pay to get it
 * out, which is the opposite of the promise the whole product rests on: cost
 * lives on keys anything can read, and there is nothing to migrate. Operational
 * records — the orders you raised, what arrived, every stock movement — are the
 * merchant's, and handing them back is the strongest possible proof of that
 * claim.
 *
 * What stays paid is the ANALYSIS: the spend report exists only because Pro
 * computed it, and Reports::export() is the thing that sells. Records versus
 * analysis is the line, not import versus export.
 *
 * @package ErenLabs\PurchaseDesk
 */

namespace ErenLabs\PurchaseDesk\Data;

defined( 'ABSPATH' ) || exit;

final class Export {

	/** The record sets a merchant may take away. */
	public static function sets(): array {
		return array(
			'orders'      => __( 'Purchase orders', 'purchasedesk-for-woocommerce' ),
			'lines'       => __( 'Order lines', 'purchasedesk-for-woocommerce' ),
			'receipts'    => __( 'Goods received (the movement ledger)', 'purchasedesk-for-woocommerce' ),
			'adjustments' => __( 'Stock adjustments', 'purchasedesk-for-woocommerce' ),
		);
	}

	/** Narrow whatever the form sent to a set this class knows. */
	public static function sanitize_set( $raw ): string {
		$raw = is_string( $raw ) ? $raw : '';

		return isset( self::sets()[ $raw ] ) ? $raw : 'orders';
	}

	/**
	 * Stream one record set as CSV and exit.
	 *
	 * Streamed rather than built in memory: the receipts ledger of a busy store
	 * is the largest table here and there is no reason to hold it twice.
	 */
	public static function stream( string $set ): void {
		global $wpdb;

		$set = self::sanitize_set( $set );

		list( $headers, $sql, $args ) = self::query( $set );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- literals + placeholders only; every table is a bound %i.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=purchasedesk-' . $set . '-' . gmdate( 'Y-m-d' ) . '.csv' );

		// A CSV download streams to the output buffer; WP_Filesystem is for files
		// on disk and cannot express this.
		// phpcs:disable WordPress.WP.AlternativeFunctions -- writing to the response, not the filesystem.
		$out = fopen( 'php://output', 'w' );

		if ( ! $out ) {
			exit;
		}

		fputcsv( $out, $headers );

		foreach ( $rows as $row ) {
			fputcsv( $out, array_map( array( __CLASS__, 'safe' ), array_values( $row ) ) );
		}

		fclose( $out );
		// phpcs:enable WordPress.WP.AlternativeFunctions

		exit;
	}

	/**
	 * The SELECT behind each set, with its header row.
	 *
	 * Supplier names are resolved in SQL against the posts table so the file is
	 * readable on its own — an export full of numeric ids is a record only a
	 * developer can use.
	 *
	 * @return array{0:string[],1:string,2:array}
	 */
	private static function query( string $set ): array {
		global $wpdb;

		switch ( $set ) {
			case 'lines':
				return array(
					array( 'order_reference', 'sku', 'product', 'qty_ordered', 'qty_received', 'unit_cost', 'line_total' ),
					'SELECT o.reference, l.sku, l.name, l.qty_ordered, l.qty_received, l.unit_cost, l.line_total
					 FROM %i l LEFT JOIN %i o ON o.id = l.order_id
					 ORDER BY l.order_id ASC, l.sort_order ASC, l.id ASC',
					array( Tables::lines(), Tables::orders() ),
				);

			case 'receipts':
				return array(
					array( 'date', 'order_reference', 'sku', 'product', 'qty', 'unit_cost', 'stock_before', 'stock_after', 'reverses_receipt', 'note' ),
					'SELECT r.created_at, o.reference, l.sku, l.name, r.qty, r.unit_cost, r.stock_before, r.stock_after, r.reverses_id, r.note
					 FROM %i r
					 LEFT JOIN %i o ON o.id = r.order_id
					 LEFT JOIN %i l ON l.id = r.line_id
					 ORDER BY r.id ASC',
					array( Tables::receipts(), Tables::orders(), Tables::lines() ),
				);

			case 'adjustments':
				// The column is `delta`, not `qty` — it is SIGNED, because an
				// adjustment can go either way. Selecting `a.qty` here shipped a
				// broken export: the query errored, the stream still wrote its
				// header, and the merchant got a file with nothing in it. The
				// smoke suite now EXECUTES every set for this reason.
				return array(
					array( 'date', 'product_id', 'variation_id', 'qty_change', 'reason', 'stock_before', 'stock_after', 'note' ),
					'SELECT a.created_at, a.product_id, a.variation_id, a.delta, a.reason, a.stock_before, a.stock_after, a.note
					 FROM %i a ORDER BY a.id ASC',
					array( Tables::adjustments() ),
				);

			case 'orders':
			default:
				return array(
					array( 'reference', 'supplier', 'status', 'currency', 'order_date', 'expected_date', 'total', 'created_at', 'notes' ),
					'SELECT o.reference, p.post_title, o.status, o.currency, o.order_date, o.expected_date, o.total, o.created_at, o.notes
					 FROM %i o LEFT JOIN %i p ON p.ID = o.supplier_id
					 ORDER BY o.id ASC',
					array( Tables::orders(), $wpdb->posts ),
				);
		}
	}

	/**
	 * Neutralise a spreadsheet formula in a text cell.
	 *
	 * Supplier names and notes are not ours — the importer creates suppliers
	 * straight from a file, and a price list emailed by a third party is how
	 * those files arrive. A cell beginning `=`, `+`, `-` or `@` is EXECUTED when
	 * the export is opened, on the merchant's own machine. A leading apostrophe
	 * is the standard defusal: spreadsheets read the cell as text and do not
	 * show the quote.
	 */
	private static function safe( $value ): string {
		$value = (string) ( null === $value ? '' : $value );

		$leaders = array( '=', '+', '-', '@', chr( 9 ), chr( 13 ) );

		return ( '' !== $value && in_array( $value[0], $leaders, true ) ) ? "'" . $value : $value;
	}
}
