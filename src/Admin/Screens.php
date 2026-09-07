<?php
/**
 * Admin screens. Hand-rendered rather than WP_List_Table — the same choice the
 * rest of the suite made, and these tables are editable in place.
 *
 * Everything echoed here is escaped at the echo, and no markup is printed for
 * scripts or styles — those are enqueued (wp.org check 7 fails a zip that
 * prints them inline).
 *
 * @package ErenLabs\PurchaseDesk
 */

namespace ErenLabs\PurchaseDesk\Admin;

use ErenLabs\PurchaseDesk\Data\Catalog;
use ErenLabs\PurchaseDesk\Data\Insights;
use ErenLabs\PurchaseDesk\Data\Orders;
use ErenLabs\PurchaseDesk\Data\Reorder;
use ErenLabs\PurchaseDesk\Data\Suppliers;
use ErenLabs\PurchaseDesk\Data\Tables;
use ErenLabs\PurchaseDesk\Stock\Adjuster;
use ErenLabs\PurchaseDesk\Support\Settings;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Core;

defined( 'ABSPATH' ) || exit;

final class Screens {

	/** @var Core */
	private $core;

	public function __construct( Core $core ) {
		$this->core = $core;
	}

	/* --------------------------------------------------------------------- *
	 * Orders
	 * --------------------------------------------------------------------- */

	public function orders(): void {
		$statuses  = Orders::statuses();
		$suppliers = Suppliers::all();
		$settings  = new Settings( $this->core );

		// Read-only list controls: sanitized, no nonce (the page is cap-gated and
		// nothing here changes state).
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list filters on a capability-gated screen.
		$search   = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$f_status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$f_sup    = isset( $_GET['supplier'] ) ? absint( wp_unslash( $_GET['supplier'] ) ) : 0;
		$orderby  = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'id';
		$order    = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc';
		$paged    = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$per_page = (int) $settings->get( 'list_per_page' );

		$filters = array(
			'search'      => $search,
			'supplier_id' => $f_sup,
			'orderby'     => $orderby,
			'order'       => $order,
		);
		// 'open' is a filter value, not a stored status, so it is not in
		// $statuses -- without this the guard dropped it and the list came back
		// UNFILTERED. It stays a STRING here on purpose: $filters['status'] also
		// builds the paging and sorting links, and an array there would lose the
		// filter on the second page. Orders::query() expands it.
		if ( '' !== $f_status && ( array_key_exists( $f_status, $statuses ) || Orders::STATUS_OPEN === $f_status ) ) {
			$filters['status'] = $f_status;
		}

		$total  = Orders::count( $filters );
		$pages  = max( 1, (int) ceil( $total / $per_page ) );
		$paged  = min( $paged, $pages );
		$orders = Orders::query(
			array_merge(
				$filters,
				array(
					'limit'  => $per_page,
					'offset' => ( $paged - 1 ) * $per_page,
				)
			)
		);

		echo '<div class="wrap pdwc-wrap">';
		printf( '<h1 class="wp-heading-inline">%s</h1>', esc_html__( 'Purchase orders', 'purchasedesk-for-woocommerce' ) );
		$this->notice();

		// New order — a PO starts as an empty draft for a supplier.
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pdwc-inline-form">';
		wp_nonce_field( $this->core->nonce_action( 'create_order' ) );
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $this->core->id( 'create_order' ) ) );
		echo '<label class="screen-reader-text" for="pdwc-new-supplier">' . esc_html__( 'Supplier', 'purchasedesk-for-woocommerce' ) . '</label>';
		echo '<select name="supplier_id" id="pdwc-new-supplier">';
		printf( '<option value="0">%s</option>', esc_html__( '— Supplier —', 'purchasedesk-for-woocommerce' ) );
		foreach ( $suppliers as $supplier ) {
			printf( '<option value="%d">%s</option>', (int) $supplier->ID, esc_html( $supplier->post_title ) );
		}
		echo '</select> ';
		printf(
			'<button type="submit" class="button button-primary">%s</button>',
			esc_html__( 'New purchase order', 'purchasedesk-for-woocommerce' )
		);
		echo '</form>';

		if ( ! $suppliers ) {
			echo '<div class="notice notice-info inline"><p>';
			printf(
				/* translators: %s: link to the suppliers screen. */
				esc_html__( 'Add a supplier first — %s.', 'purchasedesk-for-woocommerce' ),
				'<a href="' . esc_url( $this->url( array( 'view' => 'suppliers' ) ) ) . '">' . esc_html__( 'Suppliers', 'purchasedesk-for-woocommerce' ) . '</a>'
			);
			echo '</p></div>';
		}

		// --- status views ------------------------------------------------
		// A buyer's day is "what still needs ordering" then "what is arriving",
		// so the two states that matter get one click, with the count visible
		// before the click rather than after it.
		// Counted under the SAME filters the links carry. A whole-table count here
		// described a different set from the one clicking a tab produces: with a
		// supplier filtered, the list showed three orders while the tabs said
		// All (8). Insights::order_counts() is still right for the dashboard,
		// which really does mean the whole shop.
		$counts = Orders::count_by_status( $filters );
		$views  = array( '' => __( 'All', 'purchasedesk-for-woocommerce' ) ) + $statuses;

		echo '<ul class="subsubsub">';
		$last = array_key_last( $views );
		foreach ( $views as $key => $label ) {
			$n = '' === $key ? array_sum( array_intersect_key( $counts, $statuses ) ) : (int) ( $counts[ $key ] ?? 0 );

			$args = array_filter(
				array(
					'status'   => $key,
					's'        => $search,
					'supplier' => $f_sup ? $f_sup : '',
				)
			);

			printf(
				'<li><a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>%5$s</li>',
				esc_url( $this->url( $args ) ),
				$f_status === $key ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				esc_html( number_format_i18n( $n ) ),
				$key === $last ? '' : ' |'
			);
		}
		echo '</ul>';

		// --- filter bar (GET, so a filtered view is linkable and bookmarkable) --
		echo '<form method="get" class="pdwc-filters">';
		printf( '<input type="hidden" name="page" value="%s" />', esc_attr( $this->core->slug() ) );
		// A GET form posts ONLY its own fields: without this the filter button
		// throws the merchant back to the dashboard.
		printf( '<input type="hidden" name="view" value="%s" />', esc_attr( $this->current_view() ) );

		printf(
			'<label class="screen-reader-text" for="pdwc-s">%s</label><input type="search" id="pdwc-s" name="s" value="%s" placeholder="%s" />',
			esc_html__( 'Search purchase orders', 'purchasedesk-for-woocommerce' ),
			esc_attr( $search ),
			esc_attr__( 'Reference or note…', 'purchasedesk-for-woocommerce' )
		);

		echo ' <label class="screen-reader-text" for="pdwc-f-status">' . esc_html__( 'Status', 'purchasedesk-for-woocommerce' ) . '</label>';
		echo '<select name="status" id="pdwc-f-status">';
		printf( '<option value="">%s</option>', esc_html__( 'All statuses', 'purchasedesk-for-woocommerce' ) );
		// The dashboard's "Open orders" tile links here with status=open. Without
		// a matching option the select would read "All statuses" over a list that
		// is filtered, and pressing Filter would silently widen it.
		printf(
			'<option value="%s"%s>%s</option>',
			esc_attr( Orders::STATUS_OPEN ),
			selected( $f_status, Orders::STATUS_OPEN, false ),
			esc_html__( 'Open (ordered or part-received)', 'purchasedesk-for-woocommerce' )
		);
		foreach ( $statuses as $key => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $f_status, $key, false ), esc_html( $label ) );
		}
		echo '</select> ';

		echo '<label class="screen-reader-text" for="pdwc-f-sup">' . esc_html__( 'Supplier', 'purchasedesk-for-woocommerce' ) . '</label>';
		echo '<select name="supplier" id="pdwc-f-sup">';
		printf( '<option value="0">%s</option>', esc_html__( 'All suppliers', 'purchasedesk-for-woocommerce' ) );
		foreach ( $suppliers as $supplier ) {
			printf( '<option value="%d"%s>%s</option>', (int) $supplier->ID, selected( $f_sup, (int) $supplier->ID, false ), esc_html( $supplier->post_title ) );
		}
		echo '</select> ';

		printf( '<button type="submit" class="button">%s</button>', esc_html__( 'Filter', 'purchasedesk-for-woocommerce' ) );

		if ( '' !== $search || '' !== $f_status || $f_sup ) {
			printf(
				' <a href="%s" class="button-link">%s</a>',
				esc_url( $this->url( array() ) ),
				esc_html__( 'Clear', 'purchasedesk-for-woocommerce' )
			);
		}
		echo '</form>';

		$this->pager( $total, $paged, $pages, $filters );

		// --- bulk actions -------------------------------------------------
		// Ten POs marked "ordered" one screen at a time is ten page loads; this
		// is the single most-asked-for thing on every competing plugin.
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-pdwc-bulk>';
		wp_nonce_field( $this->core->nonce_action( 'bulk_orders' ) );
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $this->core->id( 'bulk_orders' ) ) );

		if ( $orders ) {
			echo '<div class="tablenav top"><div class="alignleft actions bulkactions">';
			printf(
				'<label class="screen-reader-text" for="pdwc-bulk">%s</label>',
				esc_html__( 'Bulk action', 'purchasedesk-for-woocommerce' )
			);
			echo '<select name="bulk_action" id="pdwc-bulk">';
			printf( '<option value="">%s</option>', esc_html__( 'Bulk actions', 'purchasedesk-for-woocommerce' ) );
			foreach ( Orders::bulk_actions() as $key => $label ) {
				printf( '<option value="%s">%s</option>', esc_attr( $key ), esc_html( $label ) );
			}
			echo '</select> ';
			printf( '<button type="submit" class="button">%s</button>', esc_html__( 'Apply', 'purchasedesk-for-woocommerce' ) );
			echo '</div></div>';
		}

		echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';
		printf(
			'<td class="manage-column column-cb check-column"><input type="checkbox" data-pdwc-check-all="orders[]" aria-label="%s" /></td>',
			esc_attr__( 'Select all purchase orders on this page', 'purchasedesk-for-woocommerce' )
		);
		$this->sortable_th( __( 'Reference', 'purchasedesk-for-woocommerce' ), 'id', $orderby, $order, $filters );
		printf( '<th>%s</th>', esc_html__( 'Supplier', 'purchasedesk-for-woocommerce' ) );
		$this->sortable_th( __( 'Status', 'purchasedesk-for-woocommerce' ), 'status', $orderby, $order, $filters );
		$this->sortable_th( __( 'Total', 'purchasedesk-for-woocommerce' ), 'total', $orderby, $order, $filters );
		$this->sortable_th( __( 'Created', 'purchasedesk-for-woocommerce' ), 'date', $orderby, $order, $filters );
		echo '</tr></thead><tbody>';

		if ( ! $orders ) {
			// An empty screen should say what to do next, not just that it is
			// empty — a dead end is the moment a new user decides the plugin
			// does not work.
			$empty = ( '' !== $search || '' !== $f_status || $f_sup )
				? esc_html__( 'No purchase orders match those filters.', 'purchasedesk-for-woocommerce' )
				: sprintf(
					/* translators: %s: link to the suppliers screen. */
					esc_html__( 'No purchase orders yet. Pick a supplier above and create your first one — or %s.', 'purchasedesk-for-woocommerce' ),
					'<a href="' . esc_url( $this->url( array( 'view' => 'suppliers' ) ) ) . '">'
						. esc_html__( 'add a supplier first', 'purchasedesk-for-woocommerce' ) . '</a>'
				);

			printf(
				'<tr><td colspan="6" class="pdwc-empty">%s</td></tr>',
				wp_kses( $empty, array( 'a' => array( 'href' => array() ) ) )
			);
		}

		foreach ( $orders as $order ) {
			$label = $statuses[ $order->status ] ?? $order->status;

			echo '<tr>';
			printf(
				'<th scope="row" class="check-column"><input type="checkbox" name="orders[]" value="%1$d" aria-label="%2$s" /></th>',
				(int) $order->id,
				/* translators: %s: purchase order reference. */
				esc_attr( sprintf( __( 'Select %s', 'purchasedesk-for-woocommerce' ), $order->reference ) )
			);
			printf(
				'<td><a href="%1$s"><strong>%2$s</strong></a>'
				. '<div class="row-actions"><span><button type="submit" form="pdwc-dup-%3$d" class="button-link">%4$s</button></span></div></td>',
				esc_url(
					$this->url(
						array(
							'view' => 'order',
							'id'   => (int) $order->id,
						)
					)
				),
				esc_html( $order->reference ),
				(int) $order->id,
				// "Copy last week's order" starts by FINDING last week's order, so
				// the action belongs in the list; inside the order it is one page
				// load too late.
				esc_html__( 'Duplicate', 'purchasedesk-for-woocommerce' )
			);
			$supplier_name = Suppliers::name( (int) $order->supplier_id );
			printf( '<td>%s</td>', esc_html( '' !== $supplier_name ? $supplier_name : '—' ) );
			printf(
				'<td><span class="pdwc-status pdwc-status--%s">%s</span></td>',
				esc_attr( $order->status ),
				esc_html( $label )
			);
			printf( '<td>%s</td>', wp_kses_post( wc_price( (float) $order->total ) ) );
			printf( '<td>%s</td>', esc_html( mysql2date( get_option( 'date_format' ), $order->created_at ) ) );
			echo '</tr>';
		}

		echo '</tbody></table>';
		echo '</form>';

		// One form per row, rendered AFTER the bulk form closes so its fields can
		// never ride along with a bulk action. Same shape as the line-delete forms
		// on the order screen.
		foreach ( $orders as $order ) {
			printf(
				'<form method="post" action="%1$s" id="pdwc-dup-%2$d" class="pdwc-hidden-form">',
				esc_url( admin_url( 'admin-post.php' ) ),
				(int) $order->id
			);
			wp_nonce_field( $this->core->nonce_action( 'duplicate_order' ) );
			printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $this->core->id( 'duplicate_order' ) ) );
			printf( '<input type="hidden" name="order_id" value="%s" />', esc_attr( (string) (int) $order->id ) );
			echo '</form>';
		}

		$this->pager( $total, $paged, $pages, $filters );
		echo '</div>';
	}

	public function order( int $id ): void {
		$order = Orders::get( $id );

		if ( ! $order ) {
			// Reachable from a bookmark, a stale dashboard row, or a second tab
			// where the order was just deleted. Every other screen offers a next
			// step; a dead end here reads as a broken plugin.
			echo '<div class="wrap pdwc-wrap">';
			printf(
				'<h1 class="wp-heading-inline">%s</h1> <a href="%s" class="page-title-action">%s</a>',
				esc_html__( 'Purchase order', 'purchasedesk-for-woocommerce' ),
				esc_url( $this->url( array( 'view' => 'orders' ) ) ),
				esc_html__( 'All orders', 'purchasedesk-for-woocommerce' )
			);
			echo '<div class="notice notice-error"><p>' . esc_html__( 'That purchase order no longer exists. It may have been deleted in another tab.', 'purchasedesk-for-woocommerce' ) . '</p></div>';
			echo '</div>';
			return;
		}

		$lines    = Orders::lines( $id );
		$statuses = Orders::statuses();

		// A receiving attempt that partly failed leaves a report behind; show it
		// against the actual rows rather than as a vague sentence.
		$report_key = ( new Actions( $this->core ) )->receive_report_key( $id );
		$report     = get_transient( $report_key );
		$report     = is_array( $report ) ? $report : array();
		if ( $report ) {
			delete_transient( $report_key );
		}
		$line_errors = isset( $report['errors'] ) && is_array( $report['errors'] ) ? $report['errors'] : array();

		echo '<div class="wrap pdwc-wrap">';
		printf(
			'<h1 class="wp-heading-inline">%s</h1> <a href="%s" class="page-title-action">%s</a>',
			esc_html( $order->reference ),
			esc_url( $this->url( array( 'view' => 'orders' ) ) ),
			esc_html__( 'All orders', 'purchasedesk-for-woocommerce' )
		);

		/**
		 * Extra actions for this order (Pro adds Print here). Nothing hooks it in
		 * the free build, so no button and no code path that renders one.
		 *
		 * @param int $order_id
		 */
		do_action( 'purchasedesk_order_actions', $id );

		$this->notice();

		// --- header -------------------------------------------------------
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pdwc-card">';
		wp_nonce_field( $this->core->nonce_action( 'save_order' ) );
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $this->core->id( 'save_order' ) ) );
		printf( '<input type="hidden" name="id" value="%s" />', esc_attr( (string) $id ) );

		echo '<table class="form-table"><tbody>';

		echo '<tr><th scope="row"><label for="pdwc-supplier">' . esc_html__( 'Supplier', 'purchasedesk-for-woocommerce' ) . '</label></th><td>';
		echo '<select name="supplier_id" id="pdwc-supplier">';
		// options() keeps a trashed-but-selected supplier in the list; without it
		// the browser would select "— None —" and the next save would wipe the link.
		foreach ( Suppliers::options( (int) $order->supplier_id ) as $value => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( '' === $value ? '0' : $value ),
				selected( (string) (int) $order->supplier_id, '' === $value ? '0' : $value, false ),
				esc_html( $label )
			);
		}
		echo '</select></td></tr>';

		echo '<tr><th scope="row"><label for="pdwc-status">' . esc_html__( 'Status', 'purchasedesk-for-woocommerce' ) . '</label></th><td>';
		echo '<select name="status" id="pdwc-status">';
		foreach ( $statuses as $key => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $key ),
				selected( $order->status, $key, false ),
				esc_html( $label )
			);
		}
		echo '</select> <span class="description">' . esc_html__( 'Receiving updates this automatically.', 'purchasedesk-for-woocommerce' ) . '</span></td></tr>';

		printf(
			'<tr><th scope="row"><label for="pdwc-expected">%s</label></th><td><input type="date" id="pdwc-expected" name="expected_date" value="%s" /></td></tr>',
			esc_html__( 'Expected', 'purchasedesk-for-woocommerce' ),
			esc_attr( (string) $order->expected_date )
		);

		printf(
			'<tr><th scope="row"><label for="pdwc-notes">%s</label></th><td><textarea id="pdwc-notes" name="notes" rows="2" class="large-text">%s</textarea></td></tr>',
			esc_html__( 'Notes', 'purchasedesk-for-woocommerce' ),
			esc_textarea( (string) $order->notes )
		);

		echo '</tbody></table>';
		printf( '<button type="submit" class="button">%s</button>', esc_html__( 'Save order', 'purchasedesk-for-woocommerce' ) );
		echo '</form>';

		// --- add a product -------------------------------------------------
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pdwc-inline-form">';
		wp_nonce_field( $this->core->nonce_action( 'add_line' ) );
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $this->core->id( 'add_line' ) ) );
		printf( '<input type="hidden" name="order_id" value="%s" />', esc_attr( (string) $id ) );
		printf(
			'<input type="text" name="product" class="regular-text pdwc-product-search" autocomplete="off" placeholder="%s" />
			<input type="hidden" name="product_id" class="pdwc-product-id" value="" />
			<div class="pdwc-search-results" hidden></div>',
			esc_attr__( 'Search by name, SKU or barcode…', 'purchasedesk-for-woocommerce' )
		);
		printf(
			' <input type="number" name="qty" value="1" min="1" step="any" class="small-text" aria-label="%s" />',
			esc_attr__( 'Quantity', 'purchasedesk-for-woocommerce' )
		);
		printf( ' <button type="submit" class="button">%s</button>', esc_html__( 'Add line', 'purchasedesk-for-woocommerce' ) );
		echo '</form>';

		// --- lines + receiving ---------------------------------------------
		// ONE form for both buttons. An earlier version put the qty/cost inputs in
		// this form and pointed the Save button at a sibling form with
		// form="…": the HTML5 form attribute re-parents the BUTTON only, not the
		// inputs, so Save posted an empty payload and still reported success.
		// Saving and receiving now share a payload, which also means a unit cost
		// corrected on the delivery note is the one the receipt records.
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( $this->core->nonce_action( 'order_lines' ) );
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $this->core->id( 'order_lines' ) ) );
		printf( '<input type="hidden" name="order_id" value="%s" />', esc_attr( (string) $id ) );

		if ( $line_errors ) {
			printf(
				'<div class="notice notice-warning inline"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: lines received, 2: lines attempted. */
						__( '%1$s of %2$s lines were received. The ones that failed are marked below.', 'purchasedesk-for-woocommerce' ),
						number_format_i18n( (int) ( $report['received'] ?? 0 ) ),
						number_format_i18n( (int) ( $report['asked'] ?? 0 ) )
					)
				)
			);
		}

		// Scan to receive. A scanner is a keyboard that types fast and hits Enter,
		// so this needs no device support — just a field that is listening.
		if ( $lines ) {
			printf(
				'<p class="pdwc-scan"><label for="pdwc-scan">%s</label>
				<input type="text" id="pdwc-scan" data-pdwc-scan autocomplete="off" placeholder="%s" />
				<span data-pdwc-scan-note></span></p>',
				esc_html__( 'Scan a barcode to count it in:', 'purchasedesk-for-woocommerce' ),
				esc_attr__( 'Scan or type a code, then Enter', 'purchasedesk-for-woocommerce' )
			);

		}

		echo '<table class="wp-list-table widefat striped"><thead><tr>';
		printf( '<th>%s</th>', esc_html__( 'Product', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Ordered', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Received', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Unit cost', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Receive now', 'purchasedesk-for-woocommerce' ) );
		echo '<th></th></tr></thead><tbody>';

		if ( ! $lines ) {
			printf(
				'<tr><td colspan="6" class="pdwc-empty">%s</td></tr>',
				esc_html__( 'No products on this order yet. Search for one above by name, SKU or barcode.', 'purchasedesk-for-woocommerce' )
			);
		}

		foreach ( $lines as $line ) {
			$remaining = Orders::remaining( $line );

			// Every code this line answers to, so the scanner can match without a
			// round-trip. SKU and barcode are already known server-side.
			$target = $line->variation_id ? (int) $line->variation_id : (int) $line->product_id;
			$codes  = array_filter( array( (string) $line->sku, Catalog::barcode_of( $target ) ) );

			printf(
				'<tr data-pdwc-line="%s" data-pdwc-codes="%s">',
				esc_attr( (string) (int) $line->id ),
				esc_attr( implode( '|', array_unique( $codes ) ) )
			);
			$row_error = $line_errors[ (int) $line->id ] ?? '';

			printf(
				'<td><strong>%s</strong>%s%s</td>',
				esc_html( $line->name ),
				$line->sku ? '<br /><code>' . esc_html( $line->sku ) . '</code>' : '',
				'' !== $row_error
					? '<br /><span class="pdwc-row-error">' . esc_html( $row_error ) . '</span>'
					: ''
			);
			printf(
				'<td><input type="number" name="qty[%d]" value="%s" min="0" step="any" class="small-text" aria-label="%s" /></td>',
				(int) $line->id,
				esc_attr( (string) (float) $line->qty_ordered ),
				esc_attr__( 'Quantity ordered', 'purchasedesk-for-woocommerce' )
			);
			printf( '<td>%s</td>', esc_html( (string) (float) $line->qty_received ) );
			printf(
				'<td><input type="text" name="cost[%d]" value="%s" data-pdwc-cost="%s" class="small-text" aria-label="%s" /></td>',
				(int) $line->id,
				esc_attr( wc_format_localized_price( (float) $line->unit_cost ) ),
				// The canonical value, dot-decimal. The visible one is localised,
				// and parseFloat( "12,50" ) is 12 — which silently ate every cent
				// from the running total in comma-decimal locales.
				esc_attr( (string) (float) $line->unit_cost ),
				esc_attr__( 'Unit cost', 'purchasedesk-for-woocommerce' )
			);

			if ( $remaining > 0 ) {
				printf(
					'<td><input type="number" name="receive[%d]" value="" min="0" max="%s" step="any" class="small-text" placeholder="%s" aria-label="%s" /></td>',
					(int) $line->id,
					esc_attr( (string) $remaining ),
					esc_attr( (string) $remaining ),
					esc_attr__( 'Quantity arriving now', 'purchasedesk-for-woocommerce' )
				);
			} else {
				printf( '<td><span class="pdwc-complete">%s</span></td>', esc_html__( 'Complete', 'purchasedesk-for-woocommerce' ) );
			}

			// A line with arrivals against it is not a typo to be tidied away: its
			// receipts stay in the history pointing at a line that is gone, and
			// they can then never be reversed. Say so before the click, not after.
			$received = (float) $line->qty_received;
			$confirm  = $received > 0
				? sprintf(
					/* translators: 1: product name, 2: units already received. */
					__( 'Remove %1$s? %2$s units have already been received against this line. That stock STAYS in WooCommerce, and the receipts can no longer be reversed once the line is gone.', 'purchasedesk-for-woocommerce' ),
					$line->name,
					number_format_i18n( $received )
				)
				: '';

			printf(
				'<td><button type="submit" form="pdwc-delete-line-%1$d" class="button-link delete"%2$s>%3$s</button></td>',
				(int) $line->id,
				'' !== $confirm ? ' data-pdwc-confirm="' . esc_attr( $confirm ) . '"' : '',
				esc_html__( 'Remove', 'purchasedesk-for-woocommerce' )
			);
			echo '</tr>';
		}

		echo '</tbody></table>';

		if ( $lines ) {
			printf(
				'<p class="pdwc-order-total">%s <strong><span data-pdwc-order-total>%s</span></strong></p>',
				esc_html__( 'Order value:', 'purchasedesk-for-woocommerce' ),
				wp_kses_post( wc_price( (float) $order->total ) )
			);
			printf(
				'<p><button type="submit" name="pdwc_do" value="receive" class="button button-primary">%s</button> <button type="button" class="button" data-pdwc-receive-all>%s</button> <button type="submit" name="pdwc_do" value="save" class="button">%s</button></p>',
				esc_html__( 'Receive entered quantities', 'purchasedesk-for-woocommerce' ),
				esc_html__( 'Fill with everything outstanding', 'purchasedesk-for-woocommerce' ),
				esc_html__( 'Save quantities & costs', 'purchasedesk-for-woocommerce' )
			);
			echo '<p class="description">' . esc_html__( 'Receiving adds stock in WooCommerce and records what the units cost. Receiving the same delivery twice cannot double-count.', 'purchasedesk-for-woocommerce' ) . '</p>';
		}

		echo '</form>';

		// Sibling forms for the per-line delete buttons. These DO work through the
		// form="" attribute because they carry their own inputs — the button is the
		// only thing that needs re-parenting.
		foreach ( $lines as $line ) {
			printf(
				'<form method="post" action="%s" id="pdwc-delete-line-%d" class="pdwc-hidden-form">',
				esc_url( admin_url( 'admin-post.php' ) ),
				(int) $line->id
			);
			wp_nonce_field( $this->core->nonce_action( 'delete_line' ) );
			printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $this->core->id( 'delete_line' ) ) );
			printf( '<input type="hidden" name="order_id" value="%s" />', esc_attr( (string) $id ) );
			printf( '<input type="hidden" name="line_id" value="%s" />', esc_attr( (string) (int) $line->id ) );
			echo '</form>';
		}

		$this->send_panel( $order, $lines );

		// Buying repeats. Rebuilding last week's order by hand, line by line, is
		// the most tedious thing a merchant does in a purchasing plugin — so the
		// copy button sits next to the order it copies.
		if ( $lines ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pdwc-inline-form">';
			wp_nonce_field( $this->core->nonce_action( 'duplicate_order' ) );
			printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $this->core->id( 'duplicate_order' ) ) );
			printf( '<input type="hidden" name="order_id" value="%s" />', esc_attr( (string) $id ) );
			printf(
				'<button type="submit" class="button">%s</button> <span class="pdwc-sub">%s</span>',
				esc_html__( 'Duplicate this order', 'purchasedesk-for-woocommerce' ),
				esc_html(
					sprintf(
						/* translators: %s: number of lines. */
						_n(
							'Creates a new draft with the same supplier and the same %s line, at its last cost.',
							'Creates a new draft with the same supplier and the same %s lines, at their last costs.',
							count( $lines ),
							'purchasedesk-for-woocommerce'
						),
						number_format_i18n( count( $lines ) )
					)
				)
			);
			echo '</form>';
		}

		$this->receipts( $id );

		// Deleting a whole order. The handler has always existed; without a
		// button, a merchant who created a PO by mistake could only cancel it,
		// which leaves it in every list forever.
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pdwc-danger">';
		wp_nonce_field( $this->core->nonce_action( 'delete_order' ) );
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $this->core->id( 'delete_order' ) ) );
		printf( '<input type="hidden" name="id" value="%s" />', esc_attr( (string) $id ) );
		// State the blast radius. A confirm that just says "are you sure" is
		// decoration; the merchant needs to know that receipts against this order
		// moved real stock which is NOT coming back out.
		$impact  = Orders::delete_impact( $id );
		$confirm = $impact['receipts'] > 0
			? sprintf(
				/* translators: 1: order reference, 2: number of lines, 3: number of receipts, 4: units of stock. */
				__( 'Delete %1$s? Its %2$s lines go. %3$s receipts already added %4$s units to WooCommerce stock — that stock STAYS, and the receipt history is kept but detached. This cannot be undone.', 'purchasedesk-for-woocommerce' ),
				$order->reference,
				number_format_i18n( $impact['lines'] ),
				number_format_i18n( $impact['receipts'] ),
				number_format_i18n( $impact['units'] )
			)
			: sprintf(
				/* translators: 1: order reference, 2: number of lines. */
				__( 'Delete %1$s and its %2$s lines? Nothing has been received against it. This cannot be undone.', 'purchasedesk-for-woocommerce' ),
				$order->reference,
				number_format_i18n( $impact['lines'] )
			);

		printf(
			'<button type="submit" class="button-link delete" data-pdwc-confirm="%s">%s</button>',
			esc_attr( $confirm ),
			esc_html(
				sprintf(
					/* translators: %s: order reference — the verb names its object. */
					__( 'Delete %s permanently', 'purchasedesk-for-woocommerce' ),
					$order->reference
				)
			)
		);
		echo '</form>';

		echo '</div>';
	}

	/**
	 * Send this order to the supplier.
	 *
	 * The recipient is pre-filled from the supplier record but stays editable —
	 * suppliers have an orders inbox that differs from the contact address more
	 * often than not, and forcing an edit of the supplier record first would be
	 * a detour on the one screen where speed matters.
	 *
	 * @param object   $order
	 * @param object[] $lines
	 */
	private function send_panel( object $order, array $lines ): void {
		if ( ! $lines ) {
			return;
		}

		$supplier_id = (int) $order->supplier_id;
		$fields      = $supplier_id ? Suppliers::fields( $supplier_id ) : array();
		$email       = (string) ( $fields['_pdwc_email'] ?? '' );

		echo '<div class="pdwc-card">';
		printf( '<h2>%s</h2>', esc_html__( 'Send to supplier', 'purchasedesk-for-woocommerce' ) );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( $this->core->nonce_action( 'send_order' ) );
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $this->core->id( 'send_order' ) ) );
		printf( '<input type="hidden" name="id" value="%s" />', esc_attr( (string) (int) $order->id ) );

		printf(
			'<p><label for="pdwc-mail-to">%s</label><br /><input type="email" id="pdwc-mail-to" name="to" value="%s" class="regular-text" placeholder="%s" /></p>',
			esc_html__( 'Send to', 'purchasedesk-for-woocommerce' ),
			esc_attr( $email ),
			esc_attr__( 'supplier@example.com', 'purchasedesk-for-woocommerce' )
		);

		printf(
			'<p><label for="pdwc-mail-msg">%s</label><br /><textarea id="pdwc-mail-msg" name="message" rows="3" class="large-text" placeholder="%s"></textarea></p>',
			esc_html__( 'Note to the supplier (optional)', 'purchasedesk-for-woocommerce' ),
			esc_attr__( 'Anything they should know about this order.', 'purchasedesk-for-woocommerce' )
		);

		printf( '<button type="submit" class="button">%s</button>', esc_html__( 'Email this order', 'purchasedesk-for-woocommerce' ) );

		if ( Orders::STATUS_DRAFT === $order->status ) {
			echo ' <span class="description">' . esc_html__( 'Sending also marks this order as Ordered.', 'purchasedesk-for-woocommerce' ) . '</span>';
		}

		echo '</form></div>';
	}

	/** The audit trail. Gating this would be user-hostile, so it ships in free. */
	private function receipts( int $order_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom-table audit read; must not be cached.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE order_id = %d ORDER BY id DESC LIMIT 200',
				Tables::receipts(),
				$order_id
			)
		);

		if ( ! $rows ) {
			return;
		}

		printf( '<h2>%s</h2>', esc_html__( 'Receipt history', 'purchasedesk-for-woocommerce' ) );
		echo '<table class="wp-list-table widefat striped"><thead><tr>';
		printf( '<th>%s</th>', esc_html__( 'When', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Product', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Quantity', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Unit cost', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Stock', 'purchasedesk-for-woocommerce' ) );
		printf( '<th scope="col">%s</th>', esc_html__( 'By', 'purchasedesk-for-woocommerce' ) );
		printf( '<th scope="col">%s</th>', esc_html__( 'Undo', 'purchasedesk-for-woocommerce' ) );
		echo '</tr></thead><tbody>';

		$reversible = array();

		// Which receipts have already been undone. A reversal always carries a
		// higher id than the row it corrects, and this list is ordered id DESC, so
		// whenever the original is inside the window its reversal is inside it too
		// — the set can be built from the rows already in hand, with no second
		// query.
		$undone = array();
		foreach ( $rows as $row ) {
			if ( (int) $row->reverses_id > 0 ) {
				$undone[ (int) $row->reverses_id ] = true;
			}
		}

		foreach ( $rows as $row ) {
			$target  = $row->variation_id ? (int) $row->variation_id : (int) $row->product_id;
			$product = wc_get_product( $target );
			$user    = get_userdata( (int) $row->user_id );
			$qty     = (float) $row->qty;

			echo '<tr>';
			printf( '<td>%s</td>', esc_html( mysql2date( get_option( 'date_format' ) . ' H:i', $row->created_at ) ) );
			printf( '<td>%s</td>', esc_html( $product instanceof \WC_Product ? $product->get_name() : '#' . $target ) );
			printf(
				'<td class="%s">%s%s</td>',
				esc_attr( $qty < 0 ? 'pdwc-neg' : 'pdwc-pos' ),
				esc_html( $qty > 0 ? '+' : '' ),
				esc_html( (string) $qty )
			);
			printf( '<td>%s</td>', wp_kses_post( wc_price( (float) $row->unit_cost ) ) );
			printf(
				'<td>%s → %s</td>',
				esc_html( (string) (float) $row->stock_before ),
				esc_html( (string) (float) $row->stock_after )
			);
			printf( '<td>%s</td>', esc_html( $user ? $user->display_name : '—' ) );

			// Two kinds of row carry no Undo button, for different reasons. A
			// reversal is itself a row and has nothing to undo — the note on it
			// points back at what it corrected. A receipt that has ALREADY been
			// undone would simply be refused by the server, and offering a button
			// that cannot work sends the shopkeeper hunting for a fault that is
			// not there.
			echo '<td>';
			$was_undone = isset( $undone[ (int) $row->id ] );
			if ( $qty > 0 && ! $was_undone ) {
				$reversible[] = (int) $row->id;
				printf(
					'<button type="submit" form="pdwc-reverse-%d" class="button-link delete" data-pdwc-confirm="%s">%s</button>',
					(int) $row->id,
					esc_attr__( 'Undo this receipt? Stock and the order line go back, and a reversal row is added to the history. The cost on the product is NOT recalculated.', 'purchasedesk-for-woocommerce' ),
					esc_html__( 'Reverse', 'purchasedesk-for-woocommerce' )
				);
			} elseif ( $was_undone ) {
				printf( '<span class="pdwc-sub">%s</span>', esc_html__( 'Already reversed', 'purchasedesk-for-woocommerce' ) );
			} else {
				printf( '<span class="pdwc-sub">%s</span>', esc_html( (string) $row->note ) );
			}
			echo '</td>';

			echo '</tr>';
		}

		echo '</tbody></table>';

		// Sibling forms — a form cannot nest inside the receiving form above.
		foreach ( $reversible as $receipt_id ) {
			printf(
				'<form method="post" action="%s" id="pdwc-reverse-%s" class="pdwc-hidden-form">',
				esc_url( admin_url( 'admin-post.php' ) ),
				esc_attr( (string) $receipt_id )
			);
			wp_nonce_field( $this->core->nonce_action( 'reverse_receipt' ) );
			printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $this->core->id( 'reverse_receipt' ) ) );
			printf( '<input type="hidden" name="receipt_id" value="%s" />', esc_attr( (string) $receipt_id ) );
			printf( '<input type="hidden" name="order_id" value="%s" />', esc_attr( (string) $order_id ) );
			echo '</form>';
		}
	}

	/* --------------------------------------------------------------------- *
	 * Suppliers
	 * --------------------------------------------------------------------- */

	public function suppliers(): void {
		$suppliers = Suppliers::all();

		echo '<div class="wrap pdwc-wrap">';
		printf(
			'<h1 class="wp-heading-inline">%s</h1> <a href="%s" class="page-title-action">%s</a>',
			esc_html__( 'Suppliers', 'purchasedesk-for-woocommerce' ),
			esc_url(
				$this->url(
					array(
						'view' => 'supplier',
						'id'   => 0,
					)
				)
			),
			esc_html__( 'Add supplier', 'purchasedesk-for-woocommerce' )
		);
		$this->notice();

		echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';
		printf( '<th>%s</th>', esc_html__( 'Name', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Contact', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Email', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Lead time', 'purchasedesk-for-woocommerce' ) );
		echo '</tr></thead><tbody>';

		if ( ! $suppliers ) {
			printf(
				'<tr><td colspan="4" class="pdwc-empty">%s</td></tr>',
				wp_kses(
					sprintf(
						/* translators: %s: link that opens the new-supplier form. */
						esc_html__( 'No suppliers yet. %s to start buying — a supplier is who a purchase order is addressed to.', 'purchasedesk-for-woocommerce' ),
						'<a href="' . esc_url(
							$this->url(
								array(
									'view' => 'supplier',
									'id'   => 0,
								)
							)
						) . '">'
							. esc_html__( 'Add your first supplier', 'purchasedesk-for-woocommerce' ) . '</a>'
					),
					array( 'a' => array( 'href' => array() ) )
				)
			);
		}

		foreach ( $suppliers as $supplier ) {
			$fields = Suppliers::fields( $supplier->ID );
			$days   = (int) ( $fields['_pdwc_lead_days'] ?? 0 );

			echo '<tr>';
			printf(
				'<td><a href="%s"><strong>%s</strong></a></td>',
				esc_url(
					$this->url(
						array(
							'view' => 'supplier',
							'id'   => (int) $supplier->ID,
						)
					)
				),
				esc_html( $supplier->post_title )
			);
			printf( '<td>%s</td>', esc_html( (string) ( $fields['_pdwc_contact'] ?? '' ) ) );
			printf( '<td>%s</td>', esc_html( (string) ( $fields['_pdwc_email'] ?? '' ) ) );
			printf(
				'<td>%s</td>',
				$days ? esc_html( sprintf( /* translators: %d: number of days. */ _n( '%d day', '%d days', $days, 'purchasedesk-for-woocommerce' ), $days ) ) : '—'
			);
			echo '</tr>';
		}

		echo '</tbody></table></div>';
	}

	public function supplier( int $id ): void {
		$editing = Suppliers::exists( $id );
		$name    = $editing ? get_the_title( $id ) : '';
		$fields  = $editing ? Suppliers::fields( $id ) : array();

		echo '<div class="wrap pdwc-wrap">';
		printf(
			'<h1>%s</h1>',
			esc_html( $editing ? __( 'Edit supplier', 'purchasedesk-for-woocommerce' ) : __( 'Add supplier', 'purchasedesk-for-woocommerce' ) )
		);
		$this->notice();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( $this->core->nonce_action( 'save_supplier' ) );
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $this->core->id( 'save_supplier' ) ) );
		printf( '<input type="hidden" name="id" value="%s" />', esc_attr( (string) ( $editing ? $id : 0 ) ) );

		echo '<table class="form-table"><tbody>';

		printf(
			'<tr><th scope="row"><label for="pdwc-name">%s</label></th><td><input type="text" id="pdwc-name" name="name" value="%s" class="regular-text" required /></td></tr>',
			esc_html__( 'Name', 'purchasedesk-for-woocommerce' ),
			esc_attr( $name )
		);

		$text_fields = array(
			'_pdwc_contact'   => __( 'Contact person', 'purchasedesk-for-woocommerce' ),
			'_pdwc_email'     => __( 'Email', 'purchasedesk-for-woocommerce' ),
			'_pdwc_phone'     => __( 'Phone', 'purchasedesk-for-woocommerce' ),
			'_pdwc_lead_days' => __( 'Lead time (days)', 'purchasedesk-for-woocommerce' ),
		);

		foreach ( $text_fields as $key => $label ) {
			$type = '_pdwc_email' === $key ? 'email' : ( '_pdwc_lead_days' === $key ? 'number' : 'text' );
			printf(
				'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><input type="%3$s" id="%1$s" name="%1$s" value="%4$s" class="regular-text" /></td></tr>',
				esc_attr( $key ),
				esc_html( $label ),
				esc_attr( $type ),
				esc_attr( (string) ( $fields[ $key ] ?? '' ) )
			);
		}

		foreach ( array(
			'_pdwc_address' => __( 'Address', 'purchasedesk-for-woocommerce' ),
			'_pdwc_notes'   => __( 'Notes', 'purchasedesk-for-woocommerce' ),
		) as $key => $label ) {
			printf(
				'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><textarea id="%1$s" name="%1$s" rows="3" class="large-text">%3$s</textarea></td></tr>',
				esc_attr( $key ),
				esc_html( $label ),
				esc_textarea( (string) ( $fields[ $key ] ?? '' ) )
			);
		}

		echo '</tbody></table>';
		printf( '<button type="submit" class="button button-primary">%s</button> ', esc_html__( 'Save supplier', 'purchasedesk-for-woocommerce' ) );
		printf(
			'<a href="%s" class="button">%s</a>',
			esc_url( $this->url( array( 'view' => 'suppliers' ) ) ),
			esc_html__( 'Back', 'purchasedesk-for-woocommerce' )
		);
		echo '</form>';

		if ( $editing ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pdwc-danger">';
			wp_nonce_field( $this->core->nonce_action( 'delete_supplier' ) );
			printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $this->core->id( 'delete_supplier' ) ) );
			printf( '<input type="hidden" name="id" value="%s" />', esc_attr( (string) $id ) );
			// "Move to trash" is technically true — but this post type has no admin
			// list screen, so there is no UI anywhere that can restore it. Name
			// what still points at the supplier, and say the word that matches
			// what actually happens.
			$linked_orders   = Orders::count( array( 'supplier_id' => $id ) );
			$linked_products = Suppliers::product_count( $id );

			printf(
				'<button type="submit" class="button-link delete" data-pdwc-confirm="%s">%s</button>',
				esc_attr(
					sprintf(
						/* translators: 1: supplier name, 2: number of purchase orders, 3: number of products. */
						__( 'Remove %1$s? %2$s purchase orders and %3$s products stay linked to it and will show it as missing. There is no supplier trash screen, so this cannot be undone from the admin.', 'purchasedesk-for-woocommerce' ),
						$name,
						number_format_i18n( $linked_orders ),
						number_format_i18n( $linked_products )
					)
				),
				esc_html__( 'Remove this supplier', 'purchasedesk-for-woocommerce' )
			);
			echo '</form>';
		}

		echo '</div>';
	}

	/* --------------------------------------------------------------------- *
	 * Reorder (free: the list; Pro: turning it into orders)
	 * --------------------------------------------------------------------- */

	public function reorder(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view toggle on a capability-gated page.
		$show_snoozed = isset( $_GET['snoozed'] ) && '1' === sanitize_key( wp_unslash( $_GET['snoozed'] ) );

		$due          = Reorder::due( $show_snoozed );
		$snoozed_left = count( Reorder::snoozed() );

		echo '<div class="wrap pdwc-wrap">';
		printf( '<h1 class="wp-heading-inline">%s</h1>', esc_html__( 'Reorder list', 'purchasedesk-for-woocommerce' ) );
		$this->notice();

		echo '<p class="description">' . esc_html__( 'Products that have reached the reorder point you set on the product, minus anything already on its way. Set a reorder point under a product\'s Inventory tab.', 'purchasedesk-for-woocommerce' ) . '</p>';

		if ( $snoozed_left > 0 ) {
			echo '<p>';
			if ( $show_snoozed ) {
				printf(
					'<a href="%s" class="button">%s</a>',
					esc_url( $this->url( array( 'view' => 'reorder' ) ) ),
					esc_html__( 'Hide snoozed products', 'purchasedesk-for-woocommerce' )
				);
			} else {
				printf(
					'<a href="%s" class="button">%s</a>',
					esc_url(
						$this->url(
							array(
								'view'    => 'reorder',
								'snoozed' => '1',
							)
						)
					),
					esc_html(
						sprintf(
							/* translators: %s: number of snoozed products. */
							_n( 'Show %s snoozed product', 'Show %s snoozed products', $snoozed_left, 'purchasedesk-for-woocommerce' ),
							number_format_i18n( $snoozed_left )
						)
					)
				);
			}
			echo '</p>';
		}

		// Pro injects a "Create draft purchase orders" bulk action here. In the
		// free build no module hooks this, so the toolbar is simply absent — not a
		// disabled or locked control.
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';

		/**
		 * Fires at the top of the reorder table so a Pro module can add a bulk
		 * action toolbar (e.g. "generate purchase orders").
		 *
		 * @param array $due The reorder rows.
		 */
		do_action( 'purchasedesk_reorder_toolbar', $due );

		echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';
		/**
		 * Fires in the reorder table header so a Pro module can add a leading
		 * checkbox column that lines up with its per-row checkbox.
		 */
		do_action( 'purchasedesk_reorder_head' );
		printf( '<th>%s</th>', esc_html__( 'Product', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Supplier', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'In stock', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'On order', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Reorder point', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Suggested', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Snooze', 'purchasedesk-for-woocommerce' ) );
		echo '</tr></thead><tbody>';

		if ( ! $due ) {
			// Two very different empty states wear the same face here, and telling
			// them apart is the difference between "all good" and "you have not
			// set this up yet". A store with no reorder points anywhere will see
			// an empty list forever and conclude the feature is broken.
			$any_points = Reorder::has_any_points();

			$empty = $any_points
				? esc_html__( 'Nothing needs reordering right now — anything low is already on its way.', 'purchasedesk-for-woocommerce' )
				: esc_html__( 'No reorder points set yet. Open a product, go to the Inventory tab, and set "Reorder point" — products at or below it appear here.', 'purchasedesk-for-woocommerce' );

			printf( '<tr><td colspan="8" class="pdwc-empty">%s</td></tr>', esc_html( $empty ) );
		}

		// Group by supplier. A buyer works one supplier at a time — a flat list
		// forces them to do that grouping in their head on every visit.
		$current_supplier = null;

		foreach ( $due as $row ) {
			$supplier_label = '' !== $row['supplier']
				? $row['supplier']
				: __( 'No supplier set', 'purchasedesk-for-woocommerce' );

			if ( $supplier_label !== $current_supplier ) {
				$current_supplier = $supplier_label;
				printf(
					'<tr class="pdwc-group"><td colspan="8"><strong>%s</strong></td></tr>',
					esc_html( $supplier_label )
				);
			}

			echo '<tr>';
			/**
			 * Fires at the start of each reorder row so a Pro module can add a
			 * selection checkbox for its bulk action.
			 *
			 * @param array $row The reorder row.
			 */
			do_action( 'purchasedesk_reorder_row', $row );
			printf(
				'<td><a href="%s"><strong>%s</strong></a>%s</td>',
				esc_url( (string) get_edit_post_link( $row['product_id'] ) ),
				esc_html( $row['name'] ),
				$row['sku'] ? '<br /><code>' . esc_html( $row['sku'] ) . '</code>' : ''
			);
			printf( '<td>%s</td>', esc_html( '' !== $row['supplier'] ? $row['supplier'] : '—' ) );
			printf( '<td>%s</td>', esc_html( (string) $row['stock'] ) );
			printf(
				'<td>%s</td>',
				$row['on_order'] > 0
					? esc_html( (string) $row['on_order'] )
					: '<span class="pdwc-sub">—</span>'
			);
			printf( '<td>%s</td>', esc_html( (string) $row['reorder_point'] ) );
			// The caption sits directly under the suggested quantity and reads as
			// its derivation, so it has to describe the branch that produced it.
			// It used to print the shortfall sum for every row -- and a product
			// with a default order quantity is ordered by that quantity, not by
			// the shortfall. Point 5, stock 1, nothing incoming, default 12 showed
			// a bold 12 over a line that adds up to 4.
			$pdwc_short = (float) $row['reorder_point'] - ( (float) $row['stock'] + (float) $row['on_order'] );
			$pdwc_moq   = isset( $row['min_order_qty'] ) ? (float) $row['min_order_qty'] : 0.0;
			$pdwc_why   = $pdwc_moq > 0
				? sprintf(
					/* translators: 1: how many units short, 2: the default order quantity. */
					__( 'short %1$s − default order quantity %2$s', 'purchasedesk-for-woocommerce' ),
					(string) wc_stock_amount( max( 0, $pdwc_short ) ),
					(string) wc_stock_amount( $pdwc_moq )
				)
				: sprintf(
					/* translators: 1: reorder point, 2: stock, 3: quantity already on order. */
					__( 'point %1$s − stock %2$s − on order %3$s', 'purchasedesk-for-woocommerce' ),
					(string) $row['reorder_point'],
					(string) $row['stock'],
					(string) $row['on_order']
				);
			printf(
				'<td><strong>%s</strong><br /><span class="pdwc-sub">%s</span></td>',
				esc_html( (string) $row['suggested_qty'] ),
				esc_html( $pdwc_why )
			);

			echo '<td>';
			if ( $row['snoozed_until'] > 0 ) {
				printf(
					'<span class="pdwc-sub">%s</span> <button type="submit" form="pdwc-unsnooze-%d" class="button-link">%s</button>',
					esc_html(
						sprintf(
							/* translators: %s: human-readable time until the row returns. */
							__( 'hidden for %s', 'purchasedesk-for-woocommerce' ),
							human_time_diff( time(), $row['snoozed_until'] )
						)
					),
					(int) $row['product_id'],
					esc_html__( 'Show now', 'purchasedesk-for-woocommerce' )
				);
			} else {
				printf(
					'<button type="submit" form="pdwc-snooze-%d" class="button-link">%s</button>',
					(int) $row['product_id'],
					esc_html__( 'Snooze 14 days', 'purchasedesk-for-woocommerce' )
				);
			}
			echo '</td>';

			echo '</tr>';
		}

		echo '</tbody></table></form>';

		// Sibling forms, one per row: a form cannot nest inside the bulk-action
		// form above, and the button's own form="" attribute works here because
		// each of these carries all its own inputs.
		foreach ( $due as $row ) {
			$snoozing = 0 === $row['snoozed_until'];
			printf(
				'<form method="post" action="%s" id="pdwc-%s-%d" class="pdwc-hidden-form">',
				esc_url( admin_url( 'admin-post.php' ) ),
				$snoozing ? 'snooze' : 'unsnooze',
				(int) $row['product_id']
			);
			wp_nonce_field( $this->core->nonce_action( 'snooze' ) );
			printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $this->core->id( 'snooze' ) ) );
			printf( '<input type="hidden" name="product_id" value="%s" />', esc_attr( (string) (int) $row['product_id'] ) );
			printf( '<input type="hidden" name="mode" value="%s" />', esc_attr( $snoozing ? 'on' : 'off' ) );
			echo '</form>';
		}

		echo '</div>';
	}

	/* --------------------------------------------------------------------- *
	 * Stock adjustments — damage, loss, returns
	 * --------------------------------------------------------------------- */

	public function adjustments(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only paging on a capability-gated page.
		$adj_paged = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		$adj_per   = 25;
		$adj_total = Adjuster::history_count();
		$adj_pages = max( 1, (int) ceil( $adj_total / $adj_per ) );
		$adj_paged = min( $adj_paged, $adj_pages );

		$history = Adjuster::history( $adj_per, 0, ( $adj_paged - 1 ) * $adj_per );
		$reasons = Adjuster::reasons();

		echo '<div class="wrap pdwc-wrap">';
		printf( '<h1 class="wp-heading-inline">%s</h1>', esc_html__( 'Stock adjustments', 'purchasedesk-for-woocommerce' ) );
		$this->notice();
		echo '<p class="description">' . esc_html__( 'Record stock that was damaged, lost, returned or miscounted. The change is written to WooCommerce and kept here with a reason, so the movement is never a mystery later.', 'purchasedesk-for-woocommerce' ) . '</p>';

		// --- the form ------------------------------------------------------
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pdwc-card">';
		wp_nonce_field( $this->core->nonce_action( 'adjust_stock' ) );
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $this->core->id( 'adjust_stock' ) ) );

		echo '<table class="form-table"><tbody>';

		printf(
			'<tr><th scope="row"><label for="pdwc-adj-product">%s</label></th><td>
				<input type="text" id="pdwc-adj-product" name="product" class="regular-text pdwc-product-search" autocomplete="off" placeholder="%s" />
				<input type="hidden" name="product_id" class="pdwc-product-id" value="" />
				<div class="pdwc-search-results" hidden></div>
			</td></tr>',
			esc_html__( 'Product', 'purchasedesk-for-woocommerce' ),
			esc_attr__( 'Search by name, SKU or barcode…', 'purchasedesk-for-woocommerce' )
		);

		echo '<tr><th scope="row"><label for="pdwc-adj-dir">' . esc_html__( 'Direction', 'purchasedesk-for-woocommerce' ) . '</label></th><td>';
		echo '<select name="direction" id="pdwc-adj-dir">';
		printf( '<option value="out">%s</option>', esc_html__( 'Remove from stock', 'purchasedesk-for-woocommerce' ) );
		printf( '<option value="in">%s</option>', esc_html__( 'Add to stock', 'purchasedesk-for-woocommerce' ) );
		echo '</select></td></tr>';

		printf(
			'<tr><th scope="row"><label for="pdwc-adj-qty">%s</label></th><td><input type="number" id="pdwc-adj-qty" name="qty" value="1" min="0" step="any" class="small-text" required /></td></tr>',
			esc_html__( 'Quantity', 'purchasedesk-for-woocommerce' )
		);

		echo '<tr><th scope="row"><label for="pdwc-adj-reason">' . esc_html__( 'Reason', 'purchasedesk-for-woocommerce' ) . '</label></th><td>';
		echo '<select name="reason" id="pdwc-adj-reason">';
		foreach ( $reasons as $key => $label ) {
			printf( '<option value="%s">%s</option>', esc_attr( $key ), esc_html( $label ) );
		}
		echo '</select></td></tr>';

		printf(
			'<tr><th scope="row"><label for="pdwc-adj-note">%s</label></th><td><input type="text" id="pdwc-adj-note" name="note" class="regular-text" placeholder="%s" /></td></tr>',
			esc_html__( 'Note', 'purchasedesk-for-woocommerce' ),
			esc_attr__( 'Optional — what happened', 'purchasedesk-for-woocommerce' )
		);

		echo '</tbody></table>';
		printf( '<button type="submit" class="button button-primary">%s</button>', esc_html__( 'Record adjustment', 'purchasedesk-for-woocommerce' ) );
		echo '</form>';

		// --- history -------------------------------------------------------
		printf( '<h2>%s</h2>', esc_html__( 'History', 'purchasedesk-for-woocommerce' ) );

		// Say how many there are and page through them. This list used to stop
		// at 100 with no indication, so a busy store quietly lost its audit
		// trail — a "the numbers don't match" failure wearing a different face.
		$this->pager(
			$adj_total,
			$adj_paged,
			$adj_pages,
			array(
				'search'      => '',
				'supplier_id' => 0,
				'orderby'     => '',
				'order'       => '',
				'view'        => 'adjustments',
			)
		);
		echo '<table class="wp-list-table widefat striped"><thead><tr>';
		printf( '<th>%s</th>', esc_html__( 'When', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Product', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Change', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Reason', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Stock', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'By', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Note', 'purchasedesk-for-woocommerce' ) );
		echo '</tr></thead><tbody>';

		if ( ! $history ) {
			printf(
				'<tr><td colspan="7" class="pdwc-empty">%s</td></tr>',
				esc_html__( 'No adjustments recorded yet. Use the form above when stock is damaged, lost, returned or miscounted — every change is kept here with its reason.', 'purchasedesk-for-woocommerce' )
			);
		}

		foreach ( $history as $row ) {
			$target  = $row->variation_id ? (int) $row->variation_id : (int) $row->product_id;
			$product = wc_get_product( $target );
			$user    = get_userdata( (int) $row->user_id );
			$delta   = (float) $row->delta;

			echo '<tr>';
			printf( '<td>%s</td>', esc_html( mysql2date( get_option( 'date_format' ) . ' H:i', $row->created_at ) ) );
			printf( '<td>%s</td>', esc_html( $product instanceof \WC_Product ? $product->get_name() : '#' . $target ) );
			printf(
				'<td class="%s">%s%s</td>',
				esc_attr( $delta < 0 ? 'pdwc-neg' : 'pdwc-pos' ),
				esc_html( $delta > 0 ? '+' : '' ),
				esc_html( (string) $delta )
			);
			printf( '<td>%s</td>', esc_html( $reasons[ $row->reason ] ?? $row->reason ) );
			printf(
				'<td>%s → %s</td>',
				esc_html( (string) (float) $row->stock_before ),
				esc_html( (string) (float) $row->stock_after )
			);
			printf( '<td>%s</td>', esc_html( $user ? $user->display_name : '—' ) );
			printf( '<td>%s</td>', esc_html( (string) $row->note ) );
			echo '</tr>';
		}

		echo '</tbody></table></div>';
	}

	/* --------------------------------------------------------------------- *
	 * Settings
	 * --------------------------------------------------------------------- */

	public function settings(): void {
		$settings = new Settings( $this->core );
		$values   = $settings->all();

		echo '<div class="wrap pdwc-wrap">';
		printf( '<h1>%s</h1>', esc_html__( 'PurchaseDesk settings', 'purchasedesk-for-woocommerce' ) );
		$this->notice();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( $this->core->nonce_action( 'save_settings' ) );
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $this->core->id( 'save_settings' ) ) );

		echo '<table class="form-table"><tbody>';

		printf(
			'<tr><th scope="row"><label for="pdwc-po-prefix">%s</label></th><td>
				<input type="text" id="pdwc-po-prefix" name="po_prefix" value="%s" class="small-text" />
				<input type="number" name="po_pad" value="%s" min="1" max="10" class="small-text" />
				<p class="description">%s</p></td></tr>',
			esc_html__( 'Purchase order numbers', 'purchasedesk-for-woocommerce' ),
			esc_attr( (string) $values['po_prefix'] ),
			esc_attr( (string) $values['po_pad'] ),
			esc_html(
				sprintf(
					/* translators: %s: an example reference. */
					__( 'Prefix and how many digits. Existing orders keep their number. Example: %s', 'purchasedesk-for-woocommerce' ),
					$values['po_prefix'] . str_pad( '42', (int) $values['po_pad'], '0', STR_PAD_LEFT )
				)
			)
		);

		echo '<tr><th scope="row"><label for="pdwc-default-status">' . esc_html__( 'New orders start as', 'purchasedesk-for-woocommerce' ) . '</label></th><td>';
		echo '<select name="default_status" id="pdwc-default-status">';
		foreach ( array( 'draft', 'ordered' ) as $key ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $key ),
				selected( $values['default_status'], $key, false ),
				esc_html( Orders::statuses()[ $key ] )
			);
		}
		echo '</select></td></tr>';

		// The hidden field carries the OFF value. An unchecked box sends nothing,
		// and the save path only copies keys that arrived, so the setting fell
		// back to its default and re-saved itself as 'yes' — the merchant could
		// never turn it off, while the description invites them to do exactly
		// that when another system owns their cost figures. Ordered hidden-first
		// so a checked box overwrites it.
		printf(
			'<tr><th scope="row">%s</th><td><input type="hidden" name="update_cost" value="no" /><label><input type="checkbox" name="update_cost" value="yes"%s /> %s</label>
			<p class="description">%s</p></td></tr>',
			esc_html__( 'Product cost', 'purchasedesk-for-woocommerce' ),
			checked( $values['update_cost'], 'yes', false ),
			esc_html__( 'Update the product cost when goods are received', 'purchasedesk-for-woocommerce' ),
			esc_html__( 'Turn this off if another system owns your cost figures.', 'purchasedesk-for-woocommerce' )
		);

		echo '<tr><th scope="row"><label for="pdwc-receive-cap">' . esc_html__( 'Who can receive stock', 'purchasedesk-for-woocommerce' ) . '</label></th><td>';
		echo '<select name="receive_cap" id="pdwc-receive-cap">';
		foreach ( Settings::receive_caps() as $key => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $values['receive_cap'], $key, false ), esc_html( $label ) );
		}
		echo '</select></td></tr>';

		printf(
			'<tr><th scope="row"><label for="pdwc-per-page">%s</label></th><td><input type="number" id="pdwc-per-page" name="list_per_page" value="%s" min="5" max="200" class="small-text" /></td></tr>',
			esc_html__( 'Orders per page', 'purchasedesk-for-woocommerce' ),
			esc_attr( (string) $values['list_per_page'] )
		);

		echo '</tbody></table>';
		printf( '<button type="submit" class="button button-primary">%s</button>', esc_html__( 'Save settings', 'purchasedesk-for-woocommerce' ) );
		echo '</form></div>';
	}

	/* --------------------------------------------------------------------- *
	 * Upgrade — the ONE Pro pointer the free build may carry (Guideline 5)
	 * --------------------------------------------------------------------- */

	public function upgrade(): void {
		$checkout = $this->upgrade_url();
		// Store Suite bundle checkout. Hardcoded rather than read off the SDK:
		// this screen ships in the FREE build, where the bundle ids live in the
		// init config but no licence context does. Filterable so the landing page
		// can be swapped without a release.
		$suite_url = (string) apply_filters( 'purchasedesk_suite_url', 'https://checkout.freemius.com/bundle/38966/plan/64757/' );

		echo '<div class="wrap pdwc-wrap pdwc-upgrade">';

		// Hero.
		echo '<div class="pdwc-up-hero">';
		printf( '<h1>%s</h1>', esc_html__( 'PurchaseDesk Pro', 'purchasedesk-for-woocommerce' ) );
		printf(
			'<p class="pdwc-up-sub">%s</p>',
			esc_html__( 'Everything in the free plugin, plus the automation that turns purchasing from a chore into a system.', 'purchasedesk-for-woocommerce' )
		);
		printf(
			'<a href="%s" class="pdwc-up-cta">%s</a>',
			esc_url( $checkout ),
			esc_html__( 'Upgrade to Pro', 'purchasedesk-for-woocommerce' )
		);
		echo '</div>';

		// Feature cards.
		$features = array(
			array( __( 'Weighted-average costing', 'purchasedesk-for-woocommerce' ), __( 'Blend the cost of what you already hold with what just arrived — the number every honest margin report needs.', 'purchasedesk-for-woocommerce' ) ),
			array( __( 'Reorder automation', 'purchasedesk-for-woocommerce' ), __( 'Turn the reorder list into draft purchase orders in one click, grouped by supplier.', 'purchasedesk-for-woocommerce' ) ),
			array( __( 'Purchase reports', 'purchasedesk-for-woocommerce' ), __( 'Stock value at cost, spend by supplier, and the value still on order — the numbers you would otherwise rebuild in a spreadsheet.', 'purchasedesk-for-woocommerce' ) ),
			array( __( 'A printable purchase order', 'purchasedesk-for-woocommerce' ), __( 'A clean document to send your supplier. Print it, or save it as a PDF straight from your browser.', 'purchasedesk-for-woocommerce' ) ),
			array( __( 'On its way', 'purchasedesk-for-woocommerce' ), __( 'See what is still outstanding per product across every open order, so you never re-buy something already on a truck.', 'purchasedesk-for-woocommerce' ) ),
			array( __( 'CSV export', 'purchasedesk-for-woocommerce' ), __( 'Hand the spend report for the period on screen to your accountant as a clean CSV.', 'purchasedesk-for-woocommerce' ) ),
			array( __( 'Scan with your phone camera', 'purchasedesk-for-woocommerce' ), __( 'Receive a delivery with the phone in your pocket — no scanner, no app, and no frame ever leaves the device. Needs a browser that provides the Barcode Detection API: Chrome or Edge on Android, and Chrome on macOS. Windows, Linux and iOS browsers do not offer it today — there a USB or Bluetooth scanner works instead, and that is free.', 'purchasedesk-for-woocommerce' ) ),
			array( __( 'Purchasing dashboard', 'purchasedesk-for-woocommerce' ), __( 'Stock value at cost, what you spent against the period before, what is still on order, and a receipts trend.', 'purchasedesk-for-woocommerce' ) ),
			array( __( 'Support from the developer', 'purchasedesk-for-woocommerce' ), __( 'Email support answered on weekdays by the person who wrote the plugin — not a queue.', 'purchasedesk-for-woocommerce' ) ),
		);

		echo '<div class="pdwc-up-grid">';
		foreach ( $features as $feature ) {
			echo '<div class="pdwc-up-card">';
			printf( '<h3>%s</h3>', esc_html( $feature[0] ) );
			printf( '<p>%s</p>', esc_html( $feature[1] ) );
			echo '</div>';
		}
		echo '</div>';

		// Free vs Pro — mirrors the readme feature list honestly.
		$rows = array(
			array( __( 'Suppliers & purchase orders', 'purchasedesk-for-woocommerce' ), true, true ),
			array( __( 'Product search by name, SKU or barcode', 'purchasedesk-for-woocommerce' ), true, true ),
			array( __( 'Goods receipt (full & partial)', 'purchasedesk-for-woocommerce' ), true, true ),
			array( __( 'Scan to receive (barcode scanner)', 'purchasedesk-for-woocommerce' ), true, true ),
			array( __( 'Scan to receive with a phone camera (Android, and Chrome on macOS)', 'purchasedesk-for-woocommerce' ), false, true ),
			array( __( 'Stock adjustments (damage, loss, returns)', 'purchasedesk-for-woocommerce' ), true, true ),
			array( __( 'Last-cost update on receipt', 'purchasedesk-for-woocommerce' ), true, true ),
			array( __( 'Reorder list', 'purchasedesk-for-woocommerce' ), true, true ),
			array( __( 'Planning grid (bulk reorder points & suppliers)', 'purchasedesk-for-woocommerce' ), true, true ),
			array( __( 'CSV import with a dry run', 'purchasedesk-for-woocommerce' ), true, true ),
			array( __( 'Export your orders, receipts and movements', 'purchasedesk-for-woocommerce' ), true, true ),
			array( __( 'Bulk actions & duplicate an order', 'purchasedesk-for-woocommerce' ), true, true ),
			array( __( 'Reverse a receipt', 'purchasedesk-for-woocommerce' ), true, true ),
			array( __( 'Email the order to your supplier', 'purchasedesk-for-woocommerce' ), true, true ),
			array( __( 'Weighted-average costing', 'purchasedesk-for-woocommerce' ), false, true ),
			array( __( 'One-click reorder → purchase orders', 'purchasedesk-for-woocommerce' ), false, true ),
			array( __( 'Purchasing dashboard (stock value, spend, trend)', 'purchasedesk-for-woocommerce' ), false, true ),
			array( __( 'Purchase reports', 'purchasedesk-for-woocommerce' ), false, true ),
			array( __( 'Printable purchase order', 'purchasedesk-for-woocommerce' ), false, true ),
			array( __( 'Spend report CSV export', 'purchasedesk-for-woocommerce' ), false, true ),
			array( __( 'Support direct from the developer', 'purchasedesk-for-woocommerce' ), false, true ),
		);

		echo '<table class="pdwc-up-table"><thead><tr>';
		printf( '<th>%s</th>', esc_html__( 'Feature', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Free', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Pro', 'purchasedesk-for-woocommerce' ) );
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr>';
			printf( '<td>%s</td>', esc_html( $row[0] ) );
			printf( '<td>%s</td>', $row[1] ? '<span class="pdwc-up-yes">✓</span>' : '<span class="pdwc-up-no">—</span>' );
			printf( '<td>%s</td>', $row[2] ? '<span class="pdwc-up-yes">✓</span>' : '<span class="pdwc-up-no">—</span>' );
			echo '</tr>';
		}
		echo '</tbody></table>';

		$this->pricing_block();

		// FAQ.
		$faqs = array(
			array( __( 'Is my data locked in?', 'purchasedesk-for-woocommerce' ), __( 'No. Everything lives in your own WooCommerce database, and product cost is written where the whole ecosystem reads it. Cancel any time and your purchasing history stays put.', 'purchasedesk-for-woocommerce' ) ),
			array( __( 'Do you offer a refund?', 'purchasedesk-for-woocommerce' ), __( 'Yes — a 14-day money-back guarantee, no questions asked.', 'purchasedesk-for-woocommerce' ) ),
			array( __( 'Does Pro replace the free plugin?', 'purchasedesk-for-woocommerce' ), __( 'Pro is the same plugin with the paid features unlocked. You keep everything you already set up.', 'purchasedesk-for-woocommerce' ) ),
		);

		echo '<div class="pdwc-up-faq">';
		printf( '<h2>%s</h2>', esc_html__( 'Questions', 'purchasedesk-for-woocommerce' ) );
		foreach ( $faqs as $faq ) {
			printf( '<h4>%s</h4>', esc_html( $faq[0] ) );
			printf( '<p>%s</p>', esc_html( $faq[1] ) );
		}
		echo '</div>';

		// Closing CTA.
		echo '<div class="pdwc-up-close">';
		printf(
			'<a href="%s" class="pdwc-up-cta">%s</a>',
			esc_url( $checkout ),
			esc_html__( 'Upgrade to PurchaseDesk Pro', 'purchasedesk-for-woocommerce' )
		);
		echo '</div>';
		// --- Eren Labs Store Suite: the single cross-sell this screen carries. ---
		echo '<section class="pdwc-up-suite">';
		echo '<h2>' . esc_html__( 'Eren Labs Store Suite', 'purchasedesk-for-woocommerce' ) . '</h2>';
		echo '<p class="pdwc-up-suite-sub">' . esc_html__( 'One licence, the whole back office. Every Eren Labs plugin — counting, purchasing, the till, variations, categories and quotes — activated by a single key.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '<ul class="pdwc-up-suite-grid">';
		echo '<li class="pdwc-up-suite-item">';
		echo '<strong>Stocktake</strong>';
		echo '<span>' . esc_html__( 'Stock counts that reconcile, with a full audit trail.', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '</li>';
		echo '<li class="pdwc-up-suite-item is-mine">';
		echo '<strong>PurchaseDesk</strong>';
		echo '<span class="pdwc-up-suite-have">' . esc_html__( 'You have this', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '<span>' . esc_html__( 'Purchase orders, supplier prices and goods receipts.', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '</li>';
		echo '<li class="pdwc-up-suite-item">';
		echo '<strong>Retail POS</strong>';
		echo '<span>' . esc_html__( 'Sell at the counter, on the same stock and orders.', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '</li>';
		echo '<li class="pdwc-up-suite-item">';
		echo '<strong>Quick Variable Products</strong>';
		echo '<span>' . esc_html__( 'Build and bulk-edit variations in seconds.', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '</li>';
		echo '<li class="pdwc-up-suite-item">';
		echo '<strong>Smart Categories</strong>';
		echo '<span>' . esc_html__( 'Categories that assign themselves by your rules.', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '</li>';
		echo '<li class="pdwc-up-suite-item">';
		echo '<strong>PriceVeil</strong>';
		echo '<span>' . esc_html__( 'Hide prices and take quote requests instead.', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '</li>';
		echo '</ul>';
		echo '<p class="pdwc-up-suite-price">' . esc_html__( '$299 a year for all six, instead of $444 bought separately.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '<p class="pdwc-up-suite-cta"><a class="pdwc-up-cta" href="' . esc_url( $suite_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get the Store Suite', 'purchasedesk-for-woocommerce' ) . '</a></p>';
		echo '</section>';

		echo '</div>';
	}

	/**
	 * The checkout URL. Filterable so the Freemius checkout route (with the
	 * buyer's language forwarded) can replace the marketing page once the SDK is
	 * wired — see docs/FREEMIUS.md.
	 */
	/**
	 * The three licence tiers, mirroring the Freemius dashboard.
	 *
	 * Prices live here rather than being read from the SDK because the SDK's
	 * pricing app is English-only and this screen exists precisely to be
	 * localized. That means these numbers and the dashboard must be kept in
	 * step by hand — which is why they sit in ONE array with the pricing ids
	 * beside them rather than being scattered through the markup.
	 *
	 * The ids are the REAL Freemius pricing rows on plan 62861 of product 37806,
	 * read back from pricing.json rather than trusted from the dashboard UI —
	 * see FREEMIUS.md Trap 2. A tier whose id is 0 falls back to the plain
	 * upgrade URL instead of deep-linking into a checkout that would 404, which
	 * is what kept this page honest before the product existed.
	 *
	 * Filterable so the ids can be filled in without shipping a release.
	 *
	 * @return array<int, array{label:string,sites:int,price:int,pricing_id:int,popular:bool}>
	 */
	private function tiers(): array {
		return (array) apply_filters(
			'purchasedesk_pricing_tiers',
			array(
				array(
					'label'      => __( 'Single site', 'purchasedesk-for-woocommerce' ),
					'sites'      => 1,
					'price'      => 79,
					'pricing_id' => 84108,
					'popular'    => false,
				),
				array(
					/* translators: %d: number of sites the licence covers. */
					'label'      => sprintf( __( '%d sites', 'purchasedesk-for-woocommerce' ), 5 ),
					'sites'      => 5,
					'price'      => 199,
					'pricing_id' => 84110,
					// The middle tier is where a merchant with a second store and
					// a small agency both land, and marking it does the anchoring
					// the price ladder is shaped for.
					'popular'    => true,
				),
				array(
					/* translators: %d: number of sites the licence covers. */
					'label'      => sprintf( __( '%d sites', 'purchasedesk-for-woocommerce' ), 20 ),
					'sites'      => 20,
					'price'      => 399,
					'pricing_id' => 84111,
					'popular'    => false,
				),
			)
		);
	}

	/**
	 * The annual pricing block — the one part of the Freemius blueprint this
	 * screen was missing.
	 *
	 * Every card carries the SAME feature list on purpose: the tiers differ only
	 * by how many sites they cover, and a card that implies otherwise would be
	 * selling a plan that does not exist.
	 */
	private function pricing_block(): void {
		$tiers    = $this->tiers();
		$features = $this->pro_bullets();

		printf(
			'<h2 class="pdwc-up-sec" id="pdwc-up-pricing">%s</h2>',
			esc_html__( 'Simple annual pricing', 'purchasedesk-for-woocommerce' )
		);

		echo '<div class="pdwc-up-tiers">';

		foreach ( $tiers as $tier ) {
			printf(
				'<div class="pdwc-up-tier%s">',
				! empty( $tier['popular'] ) ? ' pdwc-up-tier--pop' : ''
			);

			if ( ! empty( $tier['popular'] ) ) {
				printf(
					'<div class="pdwc-up-badge">%s</div>',
					esc_html__( 'Most popular', 'purchasedesk-for-woocommerce' )
				);
			}

			printf( '<h3>%s</h3>', esc_html( (string) $tier['label'] ) );

			printf(
				'<div class="pdwc-up-price"><span class="pdwc-up-cur">$</span>%1$s<span class="pdwc-up-per">/ %2$s</span></div>',
				esc_html( number_format_i18n( (int) $tier['price'] ) ),
				esc_html__( 'year', 'purchasedesk-for-woocommerce' )
			);

			// The per-site figure is the whole argument for the bigger tiers, and
			// making the reader divide it themselves is leaving the sale on the
			// table.
			$sites = max( 1, (int) $tier['sites'] );
			if ( $sites > 1 ) {
				printf(
					'<div class="pdwc-up-cycle">%s</div>',
					esc_html(
						sprintf(
							/* translators: %s: formatted price per site, e.g. $49.80. */
							__( '$%s per site, billed annually', 'purchasedesk-for-woocommerce' ),
							number_format_i18n( (int) $tier['price'] / $sites, 2 )
						)
					)
				);
			} else {
				printf(
					'<div class="pdwc-up-cycle">%s</div>',
					esc_html__( 'Billed annually', 'purchasedesk-for-woocommerce' )
				);
			}

			echo '<ul class="pdwc-up-feat">';
			foreach ( $features as $bullet ) {
				printf( '<li>%s</li>', esc_html( $bullet ) );
			}
			echo '</ul>';

			printf(
				'<a class="pdwc-up-cta" href="%1$s">%2$s</a>',
				esc_url( $this->checkout_url( (int) $tier['pricing_id'] ) ),
				esc_html__( 'Upgrade now', 'purchasedesk-for-woocommerce' )
			);

			printf(
				'<div class="pdwc-up-secure">%s</div>',
				esc_html__( 'Secure checkout — cards & PayPal', 'purchasedesk-for-woocommerce' )
			);

			echo '</div>';
		}

		echo '</div>';

		printf(
			'<div class="pdwc-up-guarantee"><strong>%1$s</strong><p>%2$s</p></div>',
			esc_html__( '14-day money-back guarantee', 'purchasedesk-for-woocommerce' ),
			esc_html__( 'If Pro does not do what this page says it does and we cannot put it right, we refund you in full.', 'purchasedesk-for-woocommerce' )
		);
	}

	/** The Pro bullets, short enough to read down a pricing card. */
	private function pro_bullets(): array {
		return array(
			__( 'Weighted-average costing', 'purchasedesk-for-woocommerce' ),
			__( 'Reorder list to draft orders in one click', 'purchasedesk-for-woocommerce' ),
			__( 'Purchasing dashboard and purchase reports', 'purchasedesk-for-woocommerce' ),
			__( 'On its way — outstanding per product', 'purchasedesk-for-woocommerce' ),
			__( 'Printable purchase order', 'purchasedesk-for-woocommerce' ),
			__( 'Spend report CSV export', 'purchasedesk-for-woocommerce' ),
			__( 'Camera scan-to-receive', 'purchasedesk-for-woocommerce' ),
			__( 'Support direct from the developer', 'purchasedesk-for-woocommerce' ),
		);
	}

	/**
	 * The checkout link for one tier.
	 *
	 * Deep-links into the SDK's checkout ROUTE rather than its pricing page, so
	 * the overlay opens carrying the buyer's opt-in context — that context is
	 * what auto-activates the licence after purchase. Without a pricing id (the
	 * Freemius plan does not exist yet) it degrades to the plain upgrade URL
	 * rather than building a link that cannot work.
	 */
	private function checkout_url( int $pricing_id ): string {
		$base = $this->upgrade_url();

		if ( $pricing_id <= 0 || ! function_exists( 'purchasedesk_fs' ) ) {
			return $base;
		}

		// Locales the Freemius checkout does not ship yet fall back to 'auto',
		// which is geo/browser detection plus its own selector — better than
		// forcing English on a Turkish buyer at the moment they reach for a card.
		$lang = substr( (string) get_user_locale(), 0, 2 );
		if ( ! in_array( $lang, array( 'en', 'es', 'de', 'fr', 'it' ), true ) ) {
			$lang = 'auto';
		}

		return add_query_arg(
			array(
				'page'          => $this->core->slug() . '-pricing',
				'checkout'      => 'true',
				'plan_id'       => '62861',
				'plan_name'     => 'pro',
				'billing_cycle' => 'annual',
				'currency'      => 'usd',
				'language'      => $lang,
				'pricing_id'    => $pricing_id,
			),
			admin_url( 'admin.php' )
		);
	}

	private function upgrade_url(): string {
		return (string) apply_filters(
			'purchasedesk_upgrade_url',
			// The per-plugin landing page is live -- measured, 200 with no redirect
			// -- and it is what wp.org has listed as this plugin's homepage since
			// 1.0.4. The comment that used to sit here said the page did not exist
			// yet and sent the merchant to the studio homepage, a hop away from the
			// page they asked for. A CTA that 404s is a documented wp.org rejection
			// cause (ledger row Q1-2, it pended Quick Variable Products), which is
			// why this is measured rather than assumed. The Freemius init still
			// replaces it with the real checkout the moment the SDK is present.
			'https://erenlabs.net/plugins/purchasedesk/'
		);
	}

	/* --------------------------------------------------------------------- *
	 * Plumbing
	 * --------------------------------------------------------------------- */

	/**
	 * Pagination bar. Shows the total even on one page — "37 purchase orders" is
	 * information; silently truncating a list is not.
	 */
	private function pager( int $total, int $paged, int $pages, array $filters ): void {
		echo '<div class="tablenav"><div class="tablenav-pages">';

		$noun = isset( $filters['view'] ) && 'adjustments' === $filters['view']
			? sprintf(
				/* translators: %s: number of stock adjustments. */
				_n( '%s adjustment', '%s adjustments', $total, 'purchasedesk-for-woocommerce' ),
				number_format_i18n( $total )
			)
			: sprintf(
				/* translators: %s: number of purchase orders. */
				_n( '%s purchase order', '%s purchase orders', $total, 'purchasedesk-for-woocommerce' ),
				number_format_i18n( $total )
			);

		printf( '<span class="displaying-num">%s</span>', esc_html( $noun ) );

		if ( $pages > 1 ) {
			$base = $this->url(
				array_filter(
					array(
						'view'     => $filters['view'] ?? '',
						's'        => $filters['search'] ?? '',
						'status'   => $filters['status'] ?? '',
						'supplier' => $filters['supplier_id'] ?? 0,
						'orderby'  => $filters['orderby'] ?? '',
						'order'    => $filters['order'] ?? '',
					)
				)
			);

			echo ' <span class="pagination-links">';
			if ( $paged > 1 ) {
				printf(
					'<a class="prev-page button" href="%s">&lsaquo;</a> ',
					esc_url( add_query_arg( 'paged', $paged - 1, $base ) )
				);
			}
			printf(
				'<span class="paging-input">%s</span>',
				esc_html(
					sprintf(
						/* translators: 1: current page, 2: total pages. */
						__( '%1$s of %2$s', 'purchasedesk-for-woocommerce' ),
						number_format_i18n( $paged ),
						number_format_i18n( $pages )
					)
				)
			);
			if ( $paged < $pages ) {
				printf(
					' <a class="next-page button" href="%s">&rsaquo;</a>',
					esc_url( add_query_arg( 'paged', $paged + 1, $base ) )
				);
			}
			echo '</span>';
		}

		echo '</div></div>';
	}

	/** A column header that toggles the sort direction. */
	private function sortable_th( string $label, string $key, string $current, string $order, array $filters ): void {
		$next = ( $current === $key && 'asc' === strtolower( $order ) ) ? 'desc' : 'asc';
		$url  = $this->url(
			array_filter(
				array(
					's'        => $filters['search'] ?? '',
					'status'   => $filters['status'] ?? '',
					'supplier' => $filters['supplier_id'] ?? 0,
					'orderby'  => $key,
					'order'    => $next,
				)
			)
		);

		printf(
			'<th class="%s"><a href="%s"><span>%s</span><span class="sorting-indicator"></span></a></th>',
			esc_attr( $current === $key ? 'sorted ' . strtolower( $order ) : 'sortable desc' ),
			esc_url( $url ),
			esc_html( $label )
		);
	}

	/**
	 * A link within the plugin.
	 *
	 * Every screen shares one page slug and is selected by `view`, so a link that
	 * omits `view` lands on the DASHBOARD. That is almost never what the caller
	 * meant: sort headers, pagers, status tabs and "Clear" all want to stay on the
	 * screen the merchant is looking at. So `view` defaults to the CURRENT view
	 * and a caller that genuinely wants to travel elsewhere passes its own.
	 */
	private function url( array $args ): string {
		if ( ! array_key_exists( 'view', $args ) ) {
			$view = $this->current_view();

			if ( '' !== $view && 'dashboard' !== $view ) {
				$args['view'] = $view;
			}
		}

		return add_query_arg(
			array_merge( array( 'page' => $this->core->slug() ), $args ),
			admin_url( 'admin.php' )
		);
	}

	/** The view being rendered. Read-only routing on a capability-gated page. */
	private function current_view(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen routing on a capability-gated page.
		return isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
	}

	/** Notices are looked up from a KEY, so nothing from the URL is ever echoed. */
	private function notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice key on a capability-gated page.
		$key = isset( $_GET['pdwc_notice'] ) ? sanitize_key( wp_unslash( $_GET['pdwc_notice'] ) ) : '';
		if ( '' === $key ) {
			return;
		}

		$this->render_notice( $key );
	}

	/**
	 * Render one notice by KEY. Public so the dashboard — which an action can
	 * redirect to — shows the same messages without duplicating the table.
	 */
	public function render_notice( string $key ): void {
		if ( '' === $key ) {
			return;
		}

		$messages = array(
			'supplier_saved'         => array( 'success', __( 'Supplier saved.', 'purchasedesk-for-woocommerce' ) ),
			'supplier_deleted'       => array( 'success', __( 'Supplier moved to trash.', 'purchasedesk-for-woocommerce' ) ),
			'order_created'          => array( 'success', __( 'Purchase order created.', 'purchasedesk-for-woocommerce' ) ),
			'order_saved'            => array( 'success', __( 'Purchase order saved.', 'purchasedesk-for-woocommerce' ) ),
			'order_deleted'          => array( 'success', __( 'Purchase order deleted.', 'purchasedesk-for-woocommerce' ) ),
			'order_duplicated'       => array( 'success', __( 'Copied. This is the new draft — the original is untouched.', 'purchasedesk-for-woocommerce' ) ),
			'line_added'             => array( 'success', __( 'Product added to the order.', 'purchasedesk-for-woocommerce' ) ),
			'lines_saved'            => array( 'success', __( 'Order lines saved.', 'purchasedesk-for-woocommerce' ) ),
			'line_deleted'           => array( 'success', __( 'Line removed.', 'purchasedesk-for-woocommerce' ) ),
			'received'               => array( 'success', __( 'Stock received and costs recorded.', 'purchasedesk-for-woocommerce' ) ),
			'received_with_errors'   => array( 'warning', __( 'Some lines were received; others could not be. Check the receipt history below.', 'purchasedesk-for-woocommerce' ) ),
			'nothing_to_receive'     => array( 'warning', __( 'Enter a quantity against at least one line first.', 'purchasedesk-for-woocommerce' ) ),
			'product_not_found'      => array( 'error', __( 'No product matched that name, SKU or barcode.', 'purchasedesk-for-woocommerce' ) ),
			'product_ambiguous'      => array( 'warning', __( 'Several products match that text. Pick one from the suggestions, or type its SKU or barcode.', 'purchasedesk-for-woocommerce' ) ),
			'adjusted'               => array( 'success', __( 'Stock adjustment recorded.', 'purchasedesk-for-woocommerce' ) ),
			'adjust_negative'        => array( 'error', __( 'That would take stock below zero. Check the quantity, or record a correction instead.', 'purchasedesk-for-woocommerce' ) ),
			'pick_variation'         => array( 'error', __( 'Pick a specific variation — a variable product does not hold stock itself.', 'purchasedesk-for-woocommerce' ) ),
			'busy'                   => array( 'warning', __( 'Another stock change for that product was still being written. Nothing was lost — try again.', 'purchasedesk-for-woocommerce' ) ),
			'settings_saved'         => array( 'success', __( 'Settings saved.', 'purchasedesk-for-woocommerce' ) ),
			'cannot_receive'         => array( 'error', __( 'Your account is not allowed to change stock. An administrator sets this under PurchaseDesk → Settings.', 'purchasedesk-for-woocommerce' ) ),
			'mail_sent'              => array( 'success', __( 'The purchase order was emailed to the supplier.', 'purchasedesk-for-woocommerce' ) ),
			'mail_no_address'        => array( 'error', __( 'No email address to send to. Add one on the supplier, or type an address above.', 'purchasedesk-for-woocommerce' ) ),
			'mail_no_lines'          => array( 'error', __( 'Add at least one product before sending this order.', 'purchasedesk-for-woocommerce' ) ),
			'mail_failed'            => array( 'error', __( 'WordPress could not send the email. Check your site\'s email settings — an SMTP plugin usually fixes this.', 'purchasedesk-for-woocommerce' ) ),
			'receipt_reversed'       => array( 'success', __( 'The receipt was reversed. Stock and the order line are back where they were — the product cost is not, because unwinding it honestly would mean replaying every later receipt. Set it by hand if this delivery moved it.', 'purchasedesk-for-woocommerce' ) ),
			'no_receipt'             => array( 'error', __( 'That receipt no longer exists.', 'purchasedesk-for-woocommerce' ) ),
			'already_reversed'       => array( 'warning', __( 'That row is itself a reversal, so there is nothing to undo.', 'purchasedesk-for-woocommerce' ) ),
			// A DIFFERENT case, and it used to borrow the message above: the row
			// clicked is a real receipt that has already been undone. Telling the
			// shopkeeper it "is itself a reversal" is simply untrue, and sends
			// them looking for a reversal row that is not the one they clicked.
			'receipt_already_undone' => array( 'warning', __( 'That receipt has already been reversed — its stock went back at the time. The reversal is the row above it in the history.', 'purchasedesk-for-woocommerce' ) ),
			'no_receipt_line'        => array( 'error', __( 'The order line for that receipt was removed, so the receipt can no longer be reversed. The stock it added is still in WooCommerce — correct it with a stock adjustment.', 'purchasedesk-for-woocommerce' ) ),
			'no_receipt_order'       => array( 'error', __( 'The purchase order for that receipt no longer exists.', 'purchasedesk-for-woocommerce' ) ),
			'planning_saved'         => array( 'success', __( 'Planning saved.', 'purchasedesk-for-woocommerce' ) ),
			'snoozed'                => array( 'success', __( 'Hidden from the reorder list for 14 days.', 'purchasedesk-for-woocommerce' ) ),
			'unsnoozed'              => array( 'success', __( 'Back on the reorder list.', 'purchasedesk-for-woocommerce' ) ),
			'name_required'          => array( 'error', __( 'A supplier needs a name.', 'purchasedesk-for-woocommerce' ) ),
			'bulk_nothing'           => array( 'warning', __( 'Tick at least one purchase order and pick a bulk action first.', 'purchasedesk-for-woocommerce' ) ),
			'import_no_file'         => array( 'error', __( 'Choose a CSV file first.', 'purchasedesk-for-woocommerce' ) ),
			'import_too_big'         => array( 'error', __( 'That file is too large to preview in one go. Split it and import it in parts.', 'purchasedesk-for-woocommerce' ) ),
			'import_not_csv'         => array( 'error', __( 'That does not look like a CSV file. Export your spreadsheet as CSV and try again.', 'purchasedesk-for-woocommerce' ) ),
			'import_unreadable'      => array( 'error', __( 'Nothing could be read from that file. It needs a header row and at least one data row.', 'purchasedesk-for-woocommerce' ) ),
			'import_expired'         => array( 'warning', __( 'That file is no longer waiting to be imported. Upload it again.', 'purchasedesk-for-woocommerce' ) ),
			'import_no_match_column' => array( 'error', __( 'Point the "SKU or barcode" row at a column first — that is how each line finds its product.', 'purchasedesk-for-woocommerce' ) ),
			// 'import_ready' is emitted twice (Actions.php:282 and :329) and had no
			// entry here, so the redirect after an upload -- and after every re-check
			// of the column mapping -- rendered no notice at all. The preview table
			// still appeared, so nothing was blocked; the confirmation the flow was
			// written to give was simply dropped.
			'import_ready'           => array( 'info', __( 'File read — check the columns below, then start the import.', 'purchasedesk-for-woocommerce' ) ),
			'import_running'         => array( 'info', __( 'Importing — this page carries on by itself.', 'purchasedesk-for-woocommerce' ) ),
			'import_discarded'       => array( 'success', __( 'The file was discarded. Nothing was changed.', 'purchasedesk-for-woocommerce' ) ),
			'error'                  => array( 'error', __( 'That did not work. Please try again.', 'purchasedesk-for-woocommerce' ) ),
		);

		// The bulk notice carries a COUNT and the action it applied, neither of
		// which fits the static table above.
		if ( 'bulk_done' === $key ) {
			$this->bulk_notice();
			return;
		}

		if ( 'import_done' === $key ) {
			$this->import_notice();
			return;
		}

		if ( 'planning_saved' === $key ) {
			$this->planning_notice();
			return;
		}

		if ( ! isset( $messages[ $key ] ) ) {
			return;
		}

		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			esc_attr( $messages[ $key ][0] ),
			esc_html( $messages[ $key ][1] )
		);
	}

	/**
	 * What the planning grid actually saved.
	 *
	 * save_planning() carefully counts the rows it changed and stashed the number
	 * — and nothing read it, so fifty products and zero products both reported
	 * "Planning saved." A save that changed nothing usually means the merchant
	 * filled a bulk box without ticking any rows, which is worth saying.
	 */
	private function planning_notice(): void {
		$key     = $this->core->id( 'planning_saved_' ) . get_current_user_id();
		$touched = get_transient( $key );

		delete_transient( $key );

		if ( false === $touched ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html__( 'Planning saved.', 'purchasedesk-for-woocommerce' )
			);

			return;
		}

		$touched = (int) $touched;

		if ( $touched < 1 ) {
			printf(
				'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
				esc_html__( 'Nothing changed. To apply a bulk value, tick the rows you want it applied to first.', 'purchasedesk-for-woocommerce' )
			);

			return;
		}

		printf(
			'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: number of products. */
					_n( '%s product updated.', '%s products updated.', $touched, 'purchasedesk-for-woocommerce' ),
					number_format_i18n( $touched )
				)
			)
		);
	}

	/** What the import actually did, in numbers rather than "Done". */
	private function import_notice(): void {
		$key    = $this->core->id( 'import_result_' ) . get_current_user_id();
		$counts = get_transient( $key );

		delete_transient( $key );

		if ( ! is_array( $counts ) ) {
			return;
		}

		$updated   = (int) ( $counts['updated'] ?? 0 );
		$failed    = (int) ( $counts['failed'] ?? 0 );
		$skipped   = (int) ( $counts['skipped'] ?? 0 );
		$suppliers = (int) ( $counts['suppliers'] ?? 0 );

		$parts = array(
			sprintf(
				/* translators: %s: number of products. */
				_n( '%s product updated.', '%s products updated.', $updated, 'purchasedesk-for-woocommerce' ),
				number_format_i18n( $updated )
			),
		);

		if ( $suppliers > 0 ) {
			$parts[] = sprintf(
				/* translators: %s: number of suppliers. */
				_n( '%s supplier created.', '%s suppliers created.', $suppliers, 'purchasedesk-for-woocommerce' ),
				number_format_i18n( $suppliers )
			);
		}

		if ( $skipped > 0 ) {
			$parts[] = sprintf(
				/* translators: %s: number of rows. */
				_n( '%s row had nothing to change.', '%s rows had nothing to change.', $skipped, 'purchasedesk-for-woocommerce' ),
				number_format_i18n( $skipped )
			);
		}

		if ( $failed > 0 ) {
			$parts[] = sprintf(
				/* translators: %s: number of rows. */
				_n( '%s row could not be imported.', '%s rows could not be imported.', $failed, 'purchasedesk-for-woocommerce' ),
				number_format_i18n( $failed )
			);
		}

		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			esc_attr( $failed > 0 ? 'warning' : 'success' ),
			esc_html( implode( ' ', $parts ) )
		);
	}

	/** "12 purchase orders marked as ordered." — the count is the whole point. */
	private function bulk_notice(): void {
		$key     = $this->core->id( 'bulk_orders_' ) . get_current_user_id();
		$stash   = get_transient( $key );
		$action  = is_array( $stash ) ? (string) ( $stash['action'] ?? '' ) : '';
		$n       = is_array( $stash ) ? (int) ( $stash['n'] ?? 0 ) : 0;
		$skipped = is_array( $stash ) ? (int) ( $stash['skipped'] ?? 0 ) : 0;

		delete_transient( $key );

		switch ( $action ) {
			case 'delete':
				/* translators: %s: number of purchase orders. */
				$text = _n( '%s purchase order deleted.', '%s purchase orders deleted.', $n, 'purchasedesk-for-woocommerce' );
				break;
			case 'ordered':
				/* translators: %s: number of purchase orders. */
				$text = _n( '%s purchase order marked as ordered.', '%s purchase orders marked as ordered.', $n, 'purchasedesk-for-woocommerce' );
				break;
			case 'draft':
				/* translators: %s: number of purchase orders. */
				$text = _n( '%s purchase order moved back to draft.', '%s purchase orders moved back to draft.', $n, 'purchasedesk-for-woocommerce' );
				break;
			case 'cancelled':
				/* translators: %s: number of purchase orders. */
				$text = _n( '%s purchase order cancelled.', '%s purchase orders cancelled.', $n, 'purchasedesk-for-woocommerce' );
				break;
			default:
				/* translators: %s: number of purchase orders. */
				$text = _n( '%s purchase order updated.', '%s purchase orders updated.', $n, 'purchasedesk-for-woocommerce' );
		}

		$message = sprintf( $text, number_format_i18n( $n ) );

		// Say what did NOT change and why. A silent skip is how a merchant ends
		// up trusting a status the plugin never actually set.
		if ( $skipped > 0 ) {
			$message .= ' ' . sprintf(
				/* translators: %s: number of purchase orders. */
				_n(
					'%s was left alone because stock has already been received against it.',
					'%s were left alone because stock has already been received against them.',
					$skipped,
					'purchasedesk-for-woocommerce'
				),
				number_format_i18n( $skipped )
			);
		}

		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			esc_attr( $skipped > 0 ? 'warning' : 'success' ),
			esc_html( $message )
		);
	}
}
