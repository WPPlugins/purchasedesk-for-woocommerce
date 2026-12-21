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
	 * How many rows one query pulls before the next page.
	 *
	 * The whole point of the loop below: get_results() materialises its ENTIRE
	 * result set as a PHP array, so a single unbounded query held the whole
	 * table in memory at once. Measured on the receipts export shape, the widest
	 * set here: ~734 bytes per row, so a ledger past roughly 57k rows exceeds
	 * WP_MEMORY_LIMIT (40M) on its own -- and a busy store's movement ledger is
	 * exactly the table this file names as its largest.
	 */
	public const CHUNK = 1000;

	/**
	 * Stream one record set as CSV and exit.
	 *
	 * Streamed rather than built in memory: the receipts ledger of a busy store
	 * is the largest table here and there is no reason to hold it twice. That
	 * claim was only half true -- the WRITING streamed, but the READING pulled
	 * every row in one get_results() first, which is where the memory went. Read
	 * a page at a time instead, and push each page out rather than letting the
	 * output buffer accumulate the file the array used to.
	 *
	 * Every query in query() carries a deterministic ORDER BY on a primary key,
	 * so paging it returns each row exactly once.
	 */
	public static function stream( string $set ): void {
		global $wpdb;

		$set = self::sanitize_set( $set );

		list( $headers, $sql, $args ) = self::query( $set );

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

		// The escape character is switched OFF ('') on every write. PHP's default
		// is a backslash, and with it a quote that follows a backslash is not
		// doubled: a supplier called  Acme \"North\"  closes its cell early, and
		// whatever follows lands in the next column of the merchant's spreadsheet
		// - past the formula guard in safe().
		fputcsv( $out, $headers, ',', '"', '' );

		$offset = 0;

		do {
			// The call runs over several lines and phpcs:ignore covers only the
			// ONE after it, so the acknowledgement never reached the errors it
			// was written for. The query is literals + placeholders only: every
			// table is a bound %i and the page is two bound %d. prepare() takes
			// its replacements as an ARRAY here, which the placeholder counter
			// reads as a single argument.
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					$sql . ' LIMIT %d OFFSET %d',
					array_merge( $args, array( self::CHUNK, $offset ) )
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

			foreach ( $rows as $row ) {
				fputcsv( $out, array_map( array( __CLASS__, 'safe' ), array_values( $row ) ), ',', '"', '' );
			}

			// Hand the page to the client. Without this the rows simply move from
			// the result array into PHP's output buffer and the memory is still
			// held -- the fix would read as done while changing nothing.
			if ( ob_get_level() > 0 ) {
				ob_flush();
			}
			flush();

			$offset += self::CHUNK;
			// Hoisted: phpcs forbids count() in a loop condition. A short page
			// still ends the walk, exactly as before.
			$pdwc_page = count( $rows );
		} while ( self::CHUNK === $pdwc_page );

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
				// Not named where the database never got it: the query would fail and
				// the file come out empty.
				$landed = Tables::has_landed();

				return array(
					array_merge( array( 'reference', 'supplier', 'status', 'currency', 'order_date', 'expected_date', 'total', 'created_at', 'notes' ), $landed ? array( 'extra_cost' ) : array() ),
					'SELECT o.reference, p.post_title, o.status, o.currency, o.order_date, o.expected_date, o.total, o.created_at, o.notes' . ( $landed ? ', o.extra_cost' : '' ) . '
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
	 *
	 * A NUMBER is not a formula, and is left as it is: every reversal in the
	 * receipts ledger and every loss in the adjustments is a negative quantity,
	 * and with the quote in front a spreadsheet read each of them as text - its
	 * SUM skipped them, so the file added up to the gross while every screen
	 * showed the net.
	 */
	private static function safe( $value ): string {
		$value = (string) ( null === $value ? '' : $value );

		if ( is_numeric( $value ) ) {
			return $value;
		}

		$leaders = array( '=', '+', '-', '@', chr( 9 ), chr( 13 ) );

		return ( '' !== $value && in_array( $value[0], $leaders, true ) ) ? "'" . $value : $value;
	}
}
