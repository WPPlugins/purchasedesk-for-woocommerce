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
use ErenLabs\PurchaseDesk\Data\Document;
use ErenLabs\PurchaseDesk\Data\Insights;
use ErenLabs\PurchaseDesk\Data\Orders;
use ErenLabs\PurchaseDesk\Data\Reorder;
use ErenLabs\PurchaseDesk\Data\Suppliers;
use ErenLabs\PurchaseDesk\Data\Tables;
use ErenLabs\PurchaseDesk\Stock\Adjuster;
use ErenLabs\PurchaseDesk\Support\Number;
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

	/**
	 * Where a button of the order form posts: the action and its nonce travel in
	 * the address, so one form can carry them all.
	 */
	public static function order_action( Core $core, string $action ): string {
		return add_query_arg(
			array(
				'action'   => $core->id( $action ),
				'_wpnonce' => wp_create_nonce( $core->nonce_action( $action ) ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Open the fields of a form that acts once. Its boxes are named with the token
	 * returned (Actions::form_token()); form_end() goes last.
	 */
	public static function form_start(): string {
		$token = 'f' . bin2hex( random_bytes( 6 ) );
		printf( '<input type="hidden" name="pdwc_form" value="%s" />', esc_attr( $token ) );

		return $token;
	}

	/** The last field of a form: without it, the server got only a part (Actions::form_cut()). */
	public static function form_end(): void {
		echo '<input type="hidden" name="pdwc_end" value="1" />';
	}

	/**
	 * The order form as it is drawn, field by field ("status:1a2b3c4d,..."), so a
	 * save can tell what was changed on the page (Actions::form_changed()).
	 *
	 * @param object   $order The order.
	 * @param object[] $lines Its lines.
	 * @param string   $email The address the order would go to.
	 */
	private static function drawn( object $order, array $lines, string $email ): string {
		$extra = Orders::extra_cost( $order );
		$drawn = array(
			'supplier_id'   => (string) (int) $order->supplier_id,
			'status'        => (string) $order->status,
			'expected_date' => (string) $order->expected_date,
			'notes'         => (string) $order->notes,
			'extra'         => $extra > 0 ? wc_format_localized_price( $extra ) : '',
			'to'            => $email,
		);
		foreach ( $lines as $line ) {
			$drawn[ 'q' . (int) $line->id ] = (string) (float) $line->qty_ordered;
			$drawn[ 'c' . (int) $line->id ] = wc_format_localized_price( (float) $line->unit_cost );
		}

		$out = array();
		foreach ( $drawn as $key => $value ) {
			$out[] = $key . ':' . Actions::mark( $value );
		}

		return implode( ',', $out );
	}

	/** Where this order would be emailed: its supplier's address, or ''. */
	private static function supplier_email( object $order ): string {
		$fields = (int) $order->supplier_id ? Suppliers::fields( (int) $order->supplier_id ) : array();

		return (string) ( $fields['_pdwc_email'] ?? '' );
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

		// Typed on the last page and not saved or used (Actions::keep_order_form()).
		$form_key = ( new Actions( $this->core ) )->order_form_key( $id );
		$typed    = get_transient( $form_key );
		$typed    = is_array( $typed ) ? $typed : array();
		if ( $typed ) {
			delete_transient( $form_key );
		}

		// Nothing can arrive against a cancelled order, or be sent for it.
		$open = Orders::STATUS_CANCELLED !== $order->status;

		echo '<div class="wrap pdwc-wrap">';
		printf(
			'<h1 class="wp-heading-inline">%s</h1> <a href="%s" class="page-title-action">%s</a>',
			esc_html( $order->reference ),
			esc_url( $this->url( array( 'view' => 'orders' ) ) ),
			esc_html__( 'All orders', 'purchasedesk-for-woocommerce' )
		);

		// Enter in a field presses a form's FIRST button. That is this one, so
		// Enter saves and never receives, sends or removes. Out of sight and out
		// of the tab order: the visible "Save order" is the one to press.
		printf(
			'<button type="submit" form="pdwc-order-form" class="screen-reader-text" tabindex="-1" aria-hidden="true">%s</button>',
			esc_html__( 'Save order', 'purchasedesk-for-woocommerce' )
		);

		/**
		 * Extra actions for this order, printed after its title by whatever
		 * listens. With no listener there is no button and no gap left for one.
		 *
		 * @param int $order_id
		 */
		do_action( 'purchasedesk_order_actions', $id );

		$this->notice();
		if ( ! empty( $typed['stopped'] ) ) {
			printf(
				'<div class="notice notice-warning"><p>%s</p></div>',
				esc_html__( 'Nothing was sent, received, added or removed. What you typed is still on this page.', 'purchasedesk-for-woocommerce' )
			);
		}
		if ( ! empty( $typed['gone'] ) ) {
			printf(
				'<div class="notice notice-warning"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: product names, each with what was typed for it. */
						__( 'No longer on this order, so not saved or received: %s', 'purchasedesk-for-woocommerce' ),
						implode( '; ', (array) $typed['gone'] )
					)
				)
			);
		}

		// ONE form for the whole screen: each button posts all of it, and saves
		// what was typed before doing its own work. As separate forms, a button of
		// one threw away what was typed in the others (Actions::save_order_form()).
		printf( '<form method="post" action="%s" id="pdwc-order-form" data-pdwc-order-form autocomplete="off">', esc_url( self::order_action( $this->core, 'save_order' ) ) );
		printf( '<input type="hidden" name="id" value="%1$s" /><input type="hidden" name="order_id" value="%1$s" />', esc_attr( (string) $id ) );
		$token = self::form_start();
		// data-pdwc-saved on a field is what the order holds: the script leaves out
		// of the post what a long order has unchanged, and warns before typed text
		// is lost. The browser puts nothing back here (autocomplete): old text
		// beside a new snapshot would read as a change.
		printf( '<input type="hidden" name="drawn" value="%s" />', esc_attr( self::drawn( $order, $lines, self::supplier_email( $order ) ) ) );

		// --- header -------------------------------------------------------
		echo '<div class="pdwc-card">';

		echo '<table class="form-table"><tbody>';

		echo '<tr><th scope="row"><label for="pdwc-supplier">' . esc_html__( 'Supplier', 'purchasedesk-for-woocommerce' ) . '</label></th><td>';
		$supplier_id = (string) (int) $order->supplier_id;
		printf( '<select name="supplier_id" id="pdwc-supplier" data-pdwc-saved="%s">', esc_attr( $supplier_id ) );
		// options() keeps a trashed-but-selected supplier in the list; without it
		// the browser would select "— None —" and the next save would wipe the link.
		foreach ( Suppliers::options( (int) $order->supplier_id ) as $value => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( '' === $value ? '0' : $value ),
				selected( (string) ( $typed['supplier_id'] ?? $supplier_id ), '' === $value ? '0' : (string) $value, false ),
				esc_html( $label )
			);
		}
		echo '</select></td></tr>';

		echo '<tr><th scope="row"><label for="pdwc-status">' . esc_html__( 'Status', 'purchasedesk-for-woocommerce' ) . '</label></th><td>';
		printf( '<select name="status" id="pdwc-status" data-pdwc-saved="%s">', esc_attr( $order->status ) );
		foreach ( Orders::choices( (string) $order->status ) as $key => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $key ),
				selected( $typed['status'] ?? $order->status, $key, false ),
				esc_html( $label )
			);
		}
		echo '</select> <span class="description">' . esc_html__( 'Receiving updates this by itself. If the rest of an order is not coming, lower the ordered quantity to what arrived.', 'purchasedesk-for-woocommerce' ) . '</span></td></tr>';

		printf(
			'<tr><th scope="row"><label for="pdwc-expected">%s</label></th><td><input type="date" id="pdwc-expected" name="expected_date" value="%s" data-pdwc-saved="%s" /> <span class="description">%s</span></td></tr>',
			esc_html__( 'Expected', 'purchasedesk-for-woocommerce' ),
			esc_attr( (string) ( $typed['expected_date'] ?? $order->expected_date ) ),
			esc_attr( (string) $order->expected_date ),
			esc_html__( 'Left empty, it is filled in from the supplier\'s lead time when the order is placed.', 'purchasedesk-for-woocommerce' )
		);

		// Internal: sending appends "Emailed … to …" here, and neither the email
		// nor the printed order carries it. Say so where it is typed.
		printf(
			'<tr><th scope="row"><label for="pdwc-notes">%s</label></th><td><textarea id="pdwc-notes" name="notes" rows="2" class="large-text" data-pdwc-saved="%s">%s</textarea><p class="description">%s</p></td></tr>',
			esc_html__( 'Internal notes', 'purchasedesk-for-woocommerce' ),
			esc_attr( (string) $order->notes ),
			esc_textarea( (string) ( $typed['notes'] ?? $order->notes ) ),
			esc_html__( 'For you only: never sent to the supplier. Each time the order is emailed, a line is added here.', 'purchasedesk-for-woocommerce' )
		);

		echo '</tbody></table>';
		printf( '<button type="submit" class="button">%s</button>', esc_html__( 'Save order', 'purchasedesk-for-woocommerce' ) );
		echo '</div>';

		// --- add a product -------------------------------------------------
		echo '<div class="pdwc-inline-form" data-pdwc-add>';
		printf(
			'<input type="text" name="product[%1$s]" value="%2$s" data-pdwc-saved="" class="regular-text pdwc-product-search" autocomplete="off" placeholder="%3$s" />
			<input type="hidden" name="product_id[%1$s]" class="pdwc-product-id" value="%4$s" />
			<div class="pdwc-search-results" hidden></div>',
			esc_attr( $token ),
			esc_attr( (string) ( $typed['product'] ?? '' ) ),
			esc_attr__( 'Search by name, SKU or barcode…', 'purchasedesk-for-woocommerce' ),
			esc_attr( (string) ( $typed['product_id'] ?? '' ) )
		);
		printf(
			' <input type="number" name="add_qty[%s]" value="%s" data-pdwc-saved="1" min="%s" step="%s" class="small-text" aria-label="%s" />',
			esc_attr( $token ),
			esc_attr( (string) ( $typed['add_qty'] ?? '1' ) ),
			esc_attr( Number::whole_stock() ? '1' : '0' ),
			esc_attr( Number::step() ),
			esc_attr__( 'Quantity', 'purchasedesk-for-woocommerce' )
		);
		printf(
			' <button type="submit" formaction="%s" class="button">%s</button>',
			esc_url( self::order_action( $this->core, 'add_line' ) ),
			esc_html__( 'Add line', 'purchasedesk-for-woocommerce' )
		);
		echo '</div>';

		// --- lines + receiving ---------------------------------------------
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
		if ( $lines && $open ) {
			printf(
				'<p class="pdwc-scan"><label for="pdwc-scan">%s</label>
				<input type="text" id="pdwc-scan" data-pdwc-scan autocomplete="off" placeholder="%s" />
				<span data-pdwc-scan-note></span></p>',
				esc_html__( 'Scan a barcode to count it in:', 'purchasedesk-for-woocommerce' ),
				esc_attr__( 'Scan or type a code, then Enter', 'purchasedesk-for-woocommerce' )
			);

		}

		echo '<table class="wp-list-table widefat striped pdwc-stack"><thead><tr>';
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

		$pdwc_seen = array();

		$extra_cost = Orders::extra_cost( $order );
		$booked     = Orders::landed_enabled() ? Orders::landed_booked( (int) $order->id ) : array();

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
			$row_error    = $line_errors[ (int) $line->id ] ?? '';
			$supplier_sku = Document::supplier_sku( $line );

			// The supplier's code beside ours: it is what the supplier will read
			// on the order, so the buyer sees it before sending.
			printf(
				'<td class="pdwc-stack-head"><strong>%s</strong>%s%s%s</td>',
				esc_html( $line->name ),
				$line->sku ? '<br /><code>' . esc_html( $line->sku ) . '</code>' : '',
				'' !== $supplier_sku
					? ' <span class="pdwc-supplier-sku">' . esc_html(
						sprintf(
							/* translators: %s: the supplier's own product code. */
							__( 'Supplier: %s', 'purchasedesk-for-woocommerce' ),
							$supplier_sku
						)
					) . '</span>'
					: '',
				'' !== $row_error
					? '<br /><span class="pdwc-row-error">' . esc_html( $row_error ) . '</span>'
					: ''
			);
			printf(
				'<td data-colname="%s"><input type="number" name="qty[%d]" value="%s" data-pdwc-saved="%s" min="0" step="%s" class="small-text" aria-label="%s" /></td>',
				esc_attr__( 'Ordered', 'purchasedesk-for-woocommerce' ),
				(int) $line->id,
				esc_attr( (string) ( $typed['qty'][ (int) $line->id ] ?? (float) $line->qty_ordered ) ),
				esc_attr( (string) (float) $line->qty_ordered ),
				esc_attr( Number::step( (float) $line->qty_ordered ) ),
				esc_attr__( 'Quantity ordered', 'purchasedesk-for-woocommerce' )
			);
			printf( '<td data-colname="%s">%s</td>', esc_attr__( 'Received', 'purchasedesk-for-woocommerce' ), esc_html( (string) (float) $line->qty_received ) );
			printf(
				'<td data-colname="%s"><input type="text" name="cost[%d]" value="%s" data-pdwc-saved="%s" data-pdwc-cost="%s" class="small-text" aria-label="%s" />%s</td>',
				esc_attr__( 'Unit cost', 'purchasedesk-for-woocommerce' ),
				(int) $line->id,
				esc_attr( (string) ( $typed['cost'][ (int) $line->id ] ?? wc_format_localized_price( (float) $line->unit_cost ) ) ),
				esc_attr( wc_format_localized_price( (float) $line->unit_cost ) ),
				// The canonical value, dot-decimal. The visible one is localised,
				// and parseFloat( "12,50" ) is 12 — which silently ate every cent
				// from the running total in comma-decimal locales.
				esc_attr( (string) (float) $line->unit_cost ),
				esc_attr__( 'Unit cost', 'purchasedesk-for-woocommerce' ),
				// What receiving will book: this cost plus the line's share of the
				// order's freight and duty.
				$extra_cost > 0
					? '<br /><span class="pdwc-sub">' . wp_kses_post(
						sprintf(
							/* translators: %s: the unit cost with its share of freight and duty, as money. */
							__( 'Landed: %s', 'purchasedesk-for-woocommerce' ),
							wc_price( Orders::landed_unit( $line, $order, $lines, $booked ) )
						)
					) . '</span>'
					: ''
			);

			// What this page shows as already received, posted in ONE field below.
			// A receipt is refused when the line has moved since
			// (Receiver::receive_line_now()), and so is removing the line.
			$pdwc_seen[] = (int) $line->id . ':' . number_format( (float) $line->qty_received, 6, '.', '' );

			if ( $remaining > 0 && $open ) {
				printf(
					'<td data-colname="%s"><input type="number" name="receive[%s][%d]" value="%s" data-pdwc-saved="" min="0" max="%s" step="%s" class="small-text" placeholder="%s" aria-label="%s" /></td>',
					esc_attr__( 'Receive now', 'purchasedesk-for-woocommerce' ),
					esc_attr( $token ),
					(int) $line->id,
					esc_attr( (string) ( $typed['receive'][ (int) $line->id ] ?? '' ) ),
					esc_attr( (string) $remaining ),
					esc_attr( Number::step( $remaining ) ),
					esc_attr( (string) $remaining ),
					esc_attr__( 'Quantity arriving now', 'purchasedesk-for-woocommerce' )
				);
			} else {
				// Nothing ordered, or cancelled with goods missing, is not complete.
				$complete = $remaining <= 0 && (float) $line->qty_received > 0;
				printf(
					'<td data-colname="%s"><span class="%s">%s</span></td>',
					esc_attr__( 'Receive now', 'purchasedesk-for-woocommerce' ),
					$complete ? 'pdwc-complete' : 'pdwc-sub',
					$complete ? esc_html__( 'Complete', 'purchasedesk-for-woocommerce' ) : '—'
				);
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
				'<td><button type="submit" formaction="%4$s" formnovalidate name="line_id" value="%1$d" class="button-link delete"%2$s>%3$s</button></td>',
				(int) $line->id,
				'' !== $confirm ? ' data-pdwc-confirm="' . esc_attr( $confirm ) . '"' : '',
				esc_html__( 'Remove', 'purchasedesk-for-woocommerce' ),
				esc_url( self::order_action( $this->core, 'delete_line' ) )
			);
			echo '</tr>';
		}

		echo '</tbody></table>';

		// One field for the whole snapshot ("line:received,line:received"), not
		// one per line: every extra input per row brings a long order closer to
		// PHP's max_input_vars, past which the rest of the form is dropped
		// without a word. Dot-decimal whatever the server's locale.
		printf( '<input type="hidden" name="seen" value="%s" />', esc_attr( implode( ',', $pdwc_seen ) ) );

		if ( $lines ) {
			printf(
				'<p class="pdwc-order-total">%s <strong><span data-pdwc-order-total>%s</span></strong></p>',
				esc_html__( 'Order value:', 'purchasedesk-for-woocommerce' ),
				wp_kses_post( wc_price( (float) $order->total ) )
			);

			// In THIS form, beside the quantities: typed here and followed by
			// Receive, it is saved first and the receipt books it.
			if ( Orders::landed_enabled() ) {
				printf(
					'<p class="pdwc-extra-cost"><label for="pdwc-extra-cost">%s</label> <input type="text" id="pdwc-extra-cost" name="extra_cost" value="%s" data-pdwc-saved="%s" class="small-text" inputmode="decimal" data-pdwc-extra /> <span class="pdwc-landed-total"%s>%s <strong data-pdwc-landed-total>%s</strong></span></p><p class="description">%s</p>',
					esc_html__( 'Freight, duty and other costs:', 'purchasedesk-for-woocommerce' ),
					esc_attr( (string) ( $typed['extra_cost'] ?? ( $extra_cost > 0 ? wc_format_localized_price( $extra_cost ) : '' ) ) ),
					esc_attr( $extra_cost > 0 ? wc_format_localized_price( $extra_cost ) : '' ),
					$extra_cost > 0 ? '' : ' hidden',
					esc_html__( 'Landed value:', 'purchasedesk-for-woocommerce' ),
					wp_kses_post( wc_price( (float) $order->total + $extra_cost ) ),
					esc_html__( 'One amount for the whole order. It is shared over the lines by value and added to each unit cost as you receive, so the product carries its landed cost. Enter it before you receive: goods already received keep their cost. The supplier does not see it.', 'purchasedesk-for-woocommerce' )
				);

				// The bill came, or changed, after goods had been received. No receipt
				// to come will make up for it, and silence would read as done.
				$carried = array_sum( $booked );
				$is_done = array_sum( wp_list_pluck( $lines, 'qty_received' ) ) > 0 && ! array_filter( array_map( array( Orders::class, 'remaining' ), $lines ) );
				if ( $carried - $extra_cost >= 0.005 || ( $is_done && $extra_cost - $carried >= 0.005 ) ) {
					printf(
						'<p class="description pdwc-unbooked">%s</p>',
						wp_kses_post(
							sprintf(
								/* translators: 1: the part the received goods carry, 2: the amount entered. */
								esc_html__( 'The goods received carry %1$s of these costs, not %2$s. To correct that, undo the receipts and receive the goods again.', 'purchasedesk-for-woocommerce' ),
								wc_price( $carried ),
								wc_price( $extra_cost )
							)
						)
					);
				}
			}

			$lines_url = self::order_action( $this->core, 'order_lines' );
			echo '<p>';
			if ( $open ) {
				printf(
					'<button type="submit" formaction="%s" name="pdwc_do" value="receive" class="button button-primary">%s</button> <button type="button" class="button" data-pdwc-receive-all>%s</button> ',
					esc_url( $lines_url ),
					esc_html__( 'Receive entered quantities', 'purchasedesk-for-woocommerce' ),
					esc_html__( 'Fill with everything outstanding', 'purchasedesk-for-woocommerce' )
				);
			}
			printf(
				'<button type="submit" formaction="%s" name="pdwc_do" value="save" class="button">%s</button></p>',
				esc_url( $lines_url ),
				esc_html__( 'Save quantities & costs', 'purchasedesk-for-woocommerce' )
			);
			echo '<p class="description">' . esc_html__( 'Receiving adds stock in WooCommerce and records what the units cost. Receiving the same delivery twice cannot double-count.', 'purchasedesk-for-woocommerce' ) . '</p>';
		}

		if ( $lines && $open ) {
			$this->send_panel( $order, $typed );
		}

		// Buying repeats. Rebuilding last week's order by hand, line by line, is
		// the most tedious thing a merchant does in a purchasing plugin — so the
		// copy button sits next to the order it copies.
		if ( $lines ) {
			echo '<div class="pdwc-inline-form">';
			printf(
				'<button type="submit" formaction="%s" class="button">%s</button> <span class="pdwc-sub">%s</span>',
				esc_url( self::order_action( $this->core, 'duplicate_order' ) ),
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
			echo '</div>';
		}

		self::form_end();
		echo '</form>';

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
	 * @param object $order The order.
	 * @param array  $typed What was typed here before and not sent.
	 */
	private function send_panel( object $order, array $typed ): void {
		echo '<div class="pdwc-card">';
		printf( '<h2>%s</h2>', esc_html__( 'Send to supplier', 'purchasedesk-for-woocommerce' ) );

		// Not type="email": the browser would hold up every button of the form over
		// a half-typed address. Only "Email this order" needs one, and it checks.

		printf(
			'<p><label for="pdwc-mail-to">%s</label><br /><input type="text" inputmode="email" id="pdwc-mail-to" name="to" value="%s" data-pdwc-saved="%s" class="regular-text" placeholder="%s" /></p>',
			esc_html__( 'Send to', 'purchasedesk-for-woocommerce' ),
			esc_attr( (string) ( $typed['to'] ?? self::supplier_email( $order ) ) ),
			esc_attr( self::supplier_email( $order ) ),
			esc_attr__( 'supplier@example.com', 'purchasedesk-for-woocommerce' )
		);

		printf(
			'<p><label for="pdwc-mail-msg">%s</label><br /><textarea id="pdwc-mail-msg" name="message" rows="3" class="large-text" data-pdwc-saved="" placeholder="%s">%s</textarea></p>',
			esc_html__( 'Note to the supplier (optional)', 'purchasedesk-for-woocommerce' ),
			esc_attr__( 'Anything they should know about this order.', 'purchasedesk-for-woocommerce' ),
			esc_textarea( (string) ( $typed['message'] ?? '' ) )
		);

		printf(
			'<button type="submit" formaction="%s" class="button">%s</button>',
			esc_url( self::order_action( $this->core, 'send_order' ) ),
			esc_html__( 'Email this order', 'purchasedesk-for-woocommerce' )
		);

		if ( Orders::STATUS_DRAFT === $order->status ) {
			echo ' <span class="description">' . esc_html__( 'Sending also marks this order as Ordered.', 'purchasedesk-for-woocommerce' ) . '</span>';
		}

		echo '</div>';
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
		echo '<table class="wp-list-table widefat striped pdwc-stack"><thead><tr>';
		printf( '<th>%s</th>', esc_html__( 'When', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Product', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Quantity', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Unit cost', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Stock', 'purchasedesk-for-woocommerce' ) );
		printf( '<th scope="col">%s</th>', esc_html__( 'By', 'purchasedesk-for-woocommerce' ) );
		printf( '<th scope="col">%s</th>', esc_html__( 'Undo', 'purchasedesk-for-woocommerce' ) );
		echo '</tr></thead><tbody>';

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
			printf( '<td data-colname="%s">%s</td>', esc_attr__( 'When', 'purchasedesk-for-woocommerce' ), esc_html( mysql2date( get_option( 'date_format' ) . ' H:i', $row->created_at ) ) );
			printf( '<td data-colname="%s">%s</td>', esc_attr__( 'Product', 'purchasedesk-for-woocommerce' ), esc_html( $product instanceof \WC_Product ? $product->get_name() : '#' . $target ) );
			printf(
				'<td data-colname="%s" class="%s">%s%s</td>',
				esc_attr__( 'Quantity', 'purchasedesk-for-woocommerce' ),
				esc_attr( $qty < 0 ? 'pdwc-neg' : 'pdwc-pos' ),
				esc_html( $qty > 0 ? '+' : '' ),
				esc_html( (string) $qty )
			);
			printf( '<td data-colname="%s">%s</td>', esc_attr__( 'Unit cost', 'purchasedesk-for-woocommerce' ), wp_kses_post( wc_price( (float) $row->unit_cost ) ) );
			printf(
				'<td data-colname="%s">%s → %s</td>',
				esc_attr__( 'Stock', 'purchasedesk-for-woocommerce' ),
				esc_html( (string) (float) $row->stock_before ),
				esc_html( (string) (float) $row->stock_after )
			);
			printf( '<td data-colname="%s">%s</td>', esc_attr__( 'By', 'purchasedesk-for-woocommerce' ), esc_html( $user ? $user->display_name : '—' ) );

			// Two kinds of row carry no Undo button, for different reasons. A
			// reversal is itself a row and has nothing to undo — the note on it
			// points back at what it corrected. A receipt that has ALREADY been
			// undone would simply be refused by the server, and offering a button
			// that cannot work sends the shopkeeper hunting for a fault that is
			// not there.
			printf( '<td data-colname="%s">', esc_attr__( 'Undo', 'purchasedesk-for-woocommerce' ) );
			$was_undone = isset( $undone[ (int) $row->id ] );
			// The same two answers the handler gives (Actions::reverse_receipt()),
			// so the history never offers an undo the server would refuse.
			$may_undo = $qty > 0 && ! $was_undone && Actions::can_reverse( $this->core, (int) $row->id, $order_id );
			$undo_url = $may_undo ? Actions::undo_url( $order_id, (int) $row->id ) : '';
			if ( $may_undo && '' !== $undo_url ) {
				// Undone on another screen, which says what it will do itself.
				printf( '<a class="button-link delete" href="%s">%s</a>', esc_url( $undo_url ), esc_html__( 'Reverse', 'purchasedesk-for-woocommerce' ) );
			} elseif ( $may_undo ) {
				printf(
					'<button type="submit" form="pdwc-order-form" formaction="%1$s" id="pdwc-reverse-%2$d" name="receipt_id" value="%2$d" class="button-link delete" data-pdwc-confirm="%3$s">%4$s</button>',
					esc_url( self::order_action( $this->core, 'reverse_receipt' ) ),
					(int) $row->id,
					esc_attr__( 'Undo this receipt? Stock and the order line go back, and a reversal row is added to the history. The product cost goes back too when nothing has changed since this delivery; otherwise it is left as it is.', 'purchasedesk-for-woocommerce' ),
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
		// On the list, not only inside the supplier: half of all orders are
		// chased by phone or a messaging app, and the number was two clicks away.
		printf( '<th>%s</th>', esc_html__( 'Phone', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Email', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Lead time', 'purchasedesk-for-woocommerce' ) );
		echo '</tr></thead><tbody>';

		if ( ! $suppliers ) {
			printf(
				'<tr><td colspan="5" class="pdwc-empty">%s</td></tr>',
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
			printf( '<td>%s</td>', esc_html( (string) ( $fields['_pdwc_phone'] ?? '' ) ) );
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

		// A form sent back for want of a name comes back filled in.
		$kept = get_transient( $this->core->id( 'supplier_form_' ) . get_current_user_id() );
		if ( is_array( $kept ) && isset( $kept[ $id ] ) ) {
			$fields = array_merge( $fields, (array) $kept[ $id ] );
			delete_transient( $this->core->id( 'supplier_form_' ) . get_current_user_id() );
		}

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

		foreach ( array(
			'_pdwc_contact' => __( 'Contact person', 'purchasedesk-for-woocommerce' ),
			'_pdwc_email'   => __( 'Email', 'purchasedesk-for-woocommerce' ),
			'_pdwc_phone'   => __( 'Phone', 'purchasedesk-for-woocommerce' ),
		) as $key => $label ) {
			$this->supplier_input( $key, $label, $fields );
		}
		$this->supplier_textarea( '_pdwc_address', __( 'Address', 'purchasedesk-for-woocommerce' ), '', $fields );
		$this->supplier_input( '_pdwc_lead_days', __( 'Lead time (days)', 'purchasedesk-for-woocommerce' ), $fields );

		echo '</tbody></table>';

		// The private note and the printed one used to sit one under the other
		// and look alike: one mis-aimed paste puts a negotiated discount on the
		// supplier's copy. Each now lives in a section that says who reads it.
		printf(
			'<h2 class="pdwc-section-title">%s</h2><p class="pdwc-section-intro">%s</p>',
			esc_html__( 'On purchase orders to this supplier', 'purchasedesk-for-woocommerce' ),
			esc_html__( 'The supplier sees these on every purchase order you send them.', 'purchasedesk-for-woocommerce' )
		);
		echo '<table class="form-table"><tbody>';

		$this->supplier_input( '_pdwc_account', __( 'Your customer number', 'purchasedesk-for-woocommerce' ), $fields, __( 'The number this supplier gave your shop.', 'purchasedesk-for-woocommerce' ) );
		$this->supplier_textarea(
			'_pdwc_po_note',
			__( 'Instructions', 'purchasedesk-for-woocommerce' ),
			__( 'Delivery instructions, payment terms, references they ask for.', 'purchasedesk-for-woocommerce' ),
			$fields
		);

		// Costs entered for your own records need not reach the supplier.
		$po_prices = Suppliers::sanitize_po_prices( $fields['_pdwc_po_prices'] ?? '' );
		printf(
			'<tr><th scope="row"><label for="_pdwc_po_prices">%s</label></th><td><select id="_pdwc_po_prices" name="_pdwc_po_prices">',
			esc_html__( 'Prices', 'purchasedesk-for-woocommerce' )
		);
		foreach ( array(
			''    => __( 'Use the store setting', 'purchasedesk-for-woocommerce' ),
			'yes' => __( 'Show prices to this supplier', 'purchasedesk-for-woocommerce' ),
			'no'  => __( 'Hide prices from this supplier', 'purchasedesk-for-woocommerce' ),
		) as $value => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $po_prices, $value, false ), esc_html( $label ) );
		}
		printf(
			'</select><p class="description">%s</p></td></tr>',
			esc_html__( 'Hidden prices leave out the cost columns and the total, even when the lines have costs. An order without costs never shows prices.', 'purchasedesk-for-woocommerce' )
		);

		echo '</tbody></table>';

		printf(
			'<h2 class="pdwc-section-title">%s</h2><p class="pdwc-section-intro">%s</p>',
			esc_html__( 'Private', 'purchasedesk-for-woocommerce' ),
			esc_html__( 'Only you see this. It never appears on a purchase order.', 'purchasedesk-for-woocommerce' )
		);
		echo '<table class="form-table"><tbody>';
		$this->supplier_textarea( '_pdwc_notes', __( 'Notes', 'purchasedesk-for-woocommerce' ), '', $fields );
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

	/**
	 * One text input row of the supplier form.
	 *
	 * @param array<string,mixed> $fields
	 */
	private function supplier_input( string $key, string $label, array $fields, string $description = '' ): void {
		$type = '_pdwc_email' === $key ? 'email' : ( '_pdwc_lead_days' === $key ? 'number' : 'text' );
		printf(
			'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><input type="%3$s" id="%1$s" name="%1$s" value="%4$s" class="regular-text" />',
			esc_attr( $key ),
			esc_html( $label ),
			esc_attr( $type ),
			esc_attr( (string) ( $fields[ $key ] ?? '' ) )
		);
		if ( '' !== $description ) {
			printf( '<p class="description">%s</p>', esc_html( $description ) );
		}
		echo '</td></tr>';
	}

	/**
	 * One textarea row of the supplier form.
	 *
	 * @param array<string,mixed> $fields
	 */
	private function supplier_textarea( string $key, string $label, string $description, array $fields ): void {
		printf(
			'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><textarea id="%1$s" name="%1$s" rows="3" class="pdwc-textarea">%3$s</textarea>',
			esc_attr( $key ),
			esc_html( $label ),
			esc_textarea( (string) ( $fields[ $key ] ?? '' ) )
		);
		if ( '' !== $description ) {
			printf( '<p class="description">%s</p>', esc_html( $description ) );
		}
		echo '</td></tr>';
	}

	/* --------------------------------------------------------------------- *
	 * Reorder list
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

		// The columns this screen draws itself.
		$columns = 7;

		/**
		 * Fires above the reorder table.
		 *
		 * @param array $due The reorder rows the table is about to draw.
		 */
		do_action( 'purchasedesk_reorder_toolbar', $due );

		echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';
		/**
		 * Fires at the start of the reorder table's header row, before the first
		 * column: the place for a header cell that lines up with whatever
		 * purchasedesk_reorder_row adds to each row.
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

			printf( '<tr><td colspan="%d" class="pdwc-empty">%s</td></tr>', (int) $columns, esc_html( $empty ) );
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
					'<tr class="pdwc-group"><td colspan="%d"><strong>%s</strong></td></tr>',
					(int) $columns,
					esc_html( $supplier_label )
				);
			}

			echo '<tr>';
			/**
			 * Fires at the start of each reorder row, before the first cell.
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
			$pdwc_draft = isset( $row['on_draft'] ) ? (float) $row['on_draft'] : 0.0;
			printf(
				'<td>%s%s</td>',
				$row['on_order'] > 0
					? esc_html( (string) $row['on_order'] )
					: '<span class="pdwc-sub">—</span>',
				$pdwc_draft > 0
					? '<br /><span class="pdwc-sub">' . esc_html(
						sprintf(
							/* translators: %s: a quantity. */
							__( '%s on a draft order', 'purchasedesk-for-woocommerce' ),
							(string) wc_stock_amount( $pdwc_draft )
						)
					) . '</span>'
					: ''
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
			// A draft that holds part of it: say what is still to order
			// (Reorder::uncovered()). 50 printed over a draft holding 1 left the
			// buyer to work out the 49 - and it is the 49 that get ordered.
			$pdwc_rest = Reorder::uncovered( $row );
			$pdwc_left = ( $pdwc_draft > 0 && $pdwc_rest > 0 && $pdwc_rest < (float) $row['suggested_qty'] )
				? '<br /><span class="pdwc-sub">' . esc_html(
					sprintf(
						/* translators: %s: a quantity. Shown under the suggested quantity when a draft order already holds part of it. */
						__( '%s still to order', 'purchasedesk-for-woocommerce' ),
						(string) wc_stock_amount( $pdwc_rest )
					)
				) . '</span>'
				: '';
			printf(
				'<td><strong>%s</strong><br /><span class="pdwc-sub">%s</span>%s',
				esc_html( (string) $row['suggested_qty'] ),
				esc_html( $pdwc_why ),
				wp_kses(
					$pdwc_left,
					array(
						'br'   => array(),
						'span' => array( 'class' => true ),
					)
				)
			);
			if ( $pdwc_rest > 0 && $row['orderable'] ) {
				printf(
					'<br /><button type="submit" form="pdwc-order-%d" class="button button-small">%s</button>',
					(int) $row['product_id'],
					esc_html__( 'Add to order', 'purchasedesk-for-woocommerce' )
				);
			}
			echo '</td>';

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

		echo '</tbody></table>';

		// The snooze and order forms of each row, outside the table: a button reaches
		// its own through the form="" attribute, and each form carries all its
		// own inputs.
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

			if ( $row['orderable'] && Reorder::uncovered( $row ) > 0 ) {
				printf(
					'<form method="post" action="%s" id="pdwc-order-%d" class="pdwc-hidden-form">',
					esc_url( admin_url( 'admin-post.php' ) ),
					(int) $row['product_id']
				);
				wp_nonce_field( $this->core->nonce_action( 'reorder_add' ) );
				printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $this->core->id( 'reorder_add' ) ) );
				printf( '<input type="hidden" name="product_id" value="%s" />', esc_attr( (string) (int) $row['product_id'] ) );
				echo '</form>';
			}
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
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pdwc-card" autocomplete="off">';
		$token = self::form_start();
		wp_nonce_field( $this->core->nonce_action( 'adjust_stock' ) );
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $this->core->id( 'adjust_stock' ) ) );

		echo '<table class="form-table"><tbody>';

		printf(
			'<tr><th scope="row"><label for="pdwc-adj-product">%1$s</label></th><td>
				<input type="text" id="pdwc-adj-product" name="product[%2$s]" class="regular-text pdwc-product-search" autocomplete="off" placeholder="%3$s" />
				<input type="hidden" name="product_id[%2$s]" class="pdwc-product-id" value="" />
				<div class="pdwc-search-results" hidden></div>
			</td></tr>',
			esc_html__( 'Product', 'purchasedesk-for-woocommerce' ),
			esc_attr( $token ),
			esc_attr__( 'Search by name, SKU or barcode…', 'purchasedesk-for-woocommerce' )
		);

		echo '<tr><th scope="row"><label for="pdwc-adj-reason">' . esc_html__( 'Reason', 'purchasedesk-for-woocommerce' ) . '</label></th><td>';
		echo '<select name="reason" id="pdwc-adj-reason">';
		foreach ( $reasons as $key => $label ) {
			// The direction box follows a reason that has a direction of its own.
			printf( '<option value="%s" data-direction="%s">%s</option>', esc_attr( $key ), esc_attr( (string) Adjuster::direction( $key ) ), esc_html( $label ) );
		}
		echo '</select></td></tr>';

		echo '<tr><th scope="row"><label for="pdwc-adj-dir">' . esc_html__( 'Direction', 'purchasedesk-for-woocommerce' ) . '</label></th><td>';
		echo '<select name="direction" id="pdwc-adj-dir">';
		printf( '<option value="">%s</option>', esc_html__( 'Choose…', 'purchasedesk-for-woocommerce' ) );
		printf( '<option value="out">%s</option>', esc_html__( 'Remove from stock', 'purchasedesk-for-woocommerce' ) );
		printf( '<option value="in">%s</option>', esc_html__( 'Add to stock', 'purchasedesk-for-woocommerce' ) );
		echo '</select></td></tr>';

		printf(
			'<tr><th scope="row"><label for="pdwc-adj-qty">%s</label></th><td><input type="number" id="pdwc-adj-qty" name="qty[%s]" value="1" min="0" step="%s" class="small-text" required /></td></tr>',
			esc_html__( 'Quantity', 'purchasedesk-for-woocommerce' ),
			esc_attr( $token ),
			esc_attr( Number::step() )
		);

		printf(
			'<tr><th scope="row"><label for="pdwc-adj-note">%s</label></th><td><input type="text" id="pdwc-adj-note" name="note" class="regular-text" placeholder="%s" /></td></tr>',
			esc_html__( 'Note', 'purchasedesk-for-woocommerce' ),
			esc_attr__( 'Optional — what happened', 'purchasedesk-for-woocommerce' )
		);

		echo '</tbody></table>';
		printf( '<button type="submit" class="button button-primary">%s</button>', esc_html__( 'Record adjustment', 'purchasedesk-for-woocommerce' ) );
		self::form_end();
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
		// Settings a host decides for itself are left off the screen, and keep
		// the value they have (Settings::hidden()).
		$hidden = Settings::hidden();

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

		if ( ! in_array( 'default_status', $hidden, true ) ) {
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
		}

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

		/**
		 * Rows of another plugin's settings, inside the settings table.
		 *
		 * Print complete, escaped <tr> elements for the keys added on
		 * purchasedesk_settings_defaults. A checkbox needs the hidden OFF value
		 * first, for the reason given above.
		 *
		 * @param array<string, mixed> $values The settings as stored.
		 */
		do_action( 'purchasedesk_settings_rows', $values );

		echo '<tr><th scope="row"><label for="pdwc-receive-cap">' . esc_html__( 'Who can receive stock', 'purchasedesk-for-woocommerce' ) . '</label></th><td>';
		// Only an administrator may change it (Settings::save() enforces that,
		// and a host may name its own role: Settings::may_set_receive_cap());
		// anyone else sees the choice, greyed, and why.
		$pdwc_cap_locked = ! Settings::may_set_receive_cap();
		echo $pdwc_cap_locked ? '<select name="receive_cap" id="pdwc-receive-cap" disabled="disabled">' : '<select name="receive_cap" id="pdwc-receive-cap">';
		foreach ( Settings::receive_caps() as $key => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $values['receive_cap'], $key, false ), esc_html( $label ) );
		}
		echo '</select>';
		if ( $pdwc_cap_locked ) {
			echo '<p class="description">' . esc_html__( 'Only an administrator can change this.', 'purchasedesk-for-woocommerce' ) . '</p>';
		}
		echo '</td></tr>';

		if ( ! in_array( 'list_per_page', $hidden, true ) ) {
			printf(
				'<tr><th scope="row"><label for="pdwc-per-page">%s</label></th><td><input type="number" id="pdwc-per-page" name="list_per_page" value="%s" min="5" max="200" class="small-text" /></td></tr>',
				esc_html__( 'Orders per page', 'purchasedesk-for-woocommerce' ),
				esc_attr( (string) $values['list_per_page'] )
			);
		}

		echo '</tbody></table>';

		// What the supplier reads: its own section, so the two settings that
		// shape the document are not lost among the workflow ones above.
		printf(
			'<h2 class="pdwc-section-title">%s</h2><p class="pdwc-section-intro">%s</p>',
			esc_html__( 'The purchase order your supplier receives', 'purchasedesk-for-woocommerce' ),
			esc_html__( 'Used on every purchase order you send. Per-supplier details (your customer number, standing instructions) are on each supplier.', 'purchasedesk-for-woocommerce' )
		);
		echo '<table class="form-table"><tbody>';

		printf(
			'<tr><th scope="row"><label for="pdwc-po-buyer">%s</label></th><td><textarea id="pdwc-po-buyer" name="po_buyer" rows="5" class="pdwc-textarea" placeholder="%s">%s</textarea>
			<p class="description">%s</p></td></tr>',
			esc_html__( 'Your company details', 'purchasedesk-for-woocommerce' ),
			esc_attr__( "Company name\nStreet address\nPostcode and city, country\nVAT or business ID", 'purchasedesk-for-woocommerce' ),
			esc_textarea( (string) $values['po_buyer'] ),
			esc_html__( 'Shown as the buyer, one line each. Left empty, the store name and the store address from WooCommerce settings are used.', 'purchasedesk-for-woocommerce' )
		);

		// Hidden-first for the same reason as update_cost above.
		printf(
			'<tr><th scope="row">%s</th><td><input type="hidden" name="po_prices" value="no" /><label><input type="checkbox" name="po_prices" value="yes"%s /> %s</label>
			<p class="description">%s</p></td></tr>',
			esc_html__( 'Prices', 'purchasedesk-for-woocommerce' ),
			checked( $values['po_prices'], 'yes', false ),
			esc_html__( 'Show unit costs and totals to the supplier', 'purchasedesk-for-woocommerce' ),
			esc_html__( 'Turn this off to keep your costs to yourself even when they are entered. Each supplier can override it on its own screen. An order whose lines have no cost never shows prices.', 'purchasedesk-for-woocommerce' )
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
		echo '<div class="pdwc-up-hero-copy">';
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
		echo '<div class="pdwc-up-hero-art" aria-hidden="true">';
		echo '<div class="pdwc-up-win">';
		echo '<div class="pdwc-up-win-bar"><i></i><i></i><i></i>';
		echo '<span>' . esc_html__( 'Purchasing dashboard', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<div class="pdwc-up-win-chips">';
		echo '<span class="pdwc-up-win-tag">' . esc_html__( 'Last 30 days', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '<span class="pdwc-up-win-tag">' . esc_html__( '4 suppliers', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '<span class="pdwc-up-win-tag is-hot">' . esc_html__( '2 orders open', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<table class="pdwc-up-win-tbl">';
		echo '<tbody>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Stock value at cost', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>142,380</td>';
		echo '<td class="is-ok">+3.1%</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Spend', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>38,940</td>';
		echo '<td class="is-ok">−12%</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Still on order', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>18,940</td>';
		echo '<td class="is-dim">' . esc_html__( '2 suppliers', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Weighted-average cost', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>4.85</td>';
		echo '<td class="is-hot">' . esc_html__( 'updated on receipt', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '</tr>';
		echo '</tbody>';
		echo '</table>';
		echo '</div>';
		echo '<p class="pdwc-up-win-cap">' . esc_html__( 'The numbers you would otherwise rebuild in a spreadsheet', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '</div>';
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
			array( __( 'Do I have to re-enter my suppliers and orders?', 'purchasedesk-for-woocommerce' ), __( 'No. Pro unlocks on top of the plugin you are already using: the same suppliers, the same purchase orders, the same history.', 'purchasedesk-for-woocommerce' ) ),
			array( __( 'What happens to weighted-average cost if the licence lapses?', 'purchasedesk-for-woocommerce' ), __( 'The cost already written to your products stays written — it lives in WooCommerce, not in the plugin. New receipts simply stop recalculating it until the licence is active again.', 'purchasedesk-for-woocommerce' ) ),
			array( __( 'Can I try the reporting before I buy?', 'purchasedesk-for-woocommerce' ), __( 'The free build already shows you the reorder list and your full receipt history, which is the data the Pro reports summarise. If it does not do what this page says, tell us within 14 days and you get a full refund.', 'purchasedesk-for-woocommerce' ) ),
			array( __( 'Does anything leave my server?', 'purchasedesk-for-woocommerce' ), __( 'No. Suppliers, orders, costs and receipts stay in your own database. The single exception is the licence check itself.', 'purchasedesk-for-woocommerce' ) ),
			array( __( 'Is my data locked in?', 'purchasedesk-for-woocommerce' ), __( 'No. Everything lives in your own WooCommerce database, and product cost is written where the whole ecosystem reads it. Cancel any time and your purchasing history stays put.', 'purchasedesk-for-woocommerce' ) ),
			array( __( 'Do you offer a refund?', 'purchasedesk-for-woocommerce' ), __( 'Yes — a 14-day money-back guarantee, no questions asked.', 'purchasedesk-for-woocommerce' ) ),
			array( __( 'Does Pro replace the free plugin?', 'purchasedesk-for-woocommerce' ), __( 'Pro is the same plugin with the paid features unlocked. You keep everything you already set up.', 'purchasedesk-for-woocommerce' ) ),
		);

		echo '<h2 class="pdwc-up-upsteps-h">' . esc_html__( 'Upgrading takes a minute', 'purchasedesk-for-woocommerce' ) . '</h2>';
		echo '<ol class="pdwc-up-upsteps">';
		echo '<li>';
		echo '<h3>' . esc_html__( 'Pick your licence', 'purchasedesk-for-woocommerce' ) . '</h3>';
		echo '<p>' . esc_html__( 'One, five or twenty sites — every plan carries every Pro feature.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '</li>';
		echo '<li>';
		echo '<h3>' . esc_html__( 'Activate in WordPress', 'purchasedesk-for-woocommerce' ) . '</h3>';
		echo '<p>' . esc_html__( 'Enter the key. Nothing is re-installed and no data moves: the plugin you already use unlocks.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '</li>';
		echo '<li>';
		echo '<h3>' . esc_html__( 'The Pro screens appear', 'purchasedesk-for-woocommerce' ) . '</h3>';
		echo '<p>' . esc_html__( 'Weighted-average costing, the purchasing dashboard, the reports and the inbound table join the same menu.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '</li>';
		echo '</ol>';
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
		echo '<div class="pdwc-up-suite-seam" aria-hidden="true"></div>';
		echo '<section class="pdwc-up-suite">';
		echo '<div class="pdwc-up-suite-hero">';
		echo '<div class="pdwc-up-suite-hero-copy">';
		echo '<p class="pdwc-up-suite-eyebrow"><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>' . esc_html__( 'Eren Labs Store Suite', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '<h2>' . esc_html__( 'Six plugins. One licence key.', 'purchasedesk-for-woocommerce' ) . '</h2>';
		echo '<p class="pdwc-up-suite-lede">' . esc_html__( 'The back office of a real shop is not one job. Counting, purchasing, the till, variations, categories and quotes are six of them, and every Eren Labs plugin does exactly one. The Suite is all six for less than half the price of four.', 'purchasedesk-for-woocommerce' ) . '</p>';
		/* translators: 1: yearly price of the Store Suite, 2: what the six plugins cost bought separately. */
		echo '<p class="pdwc-up-suite-price">' . sprintf( esc_html__( '%1$s a year, all six, one site. Bought separately: %2$s.', 'purchasedesk-for-woocommerce' ), esc_html( '$299' ), esc_html( '$444' ) ) . '</p>';
		echo '<p class="pdwc-up-suite-cta">';
		echo '<a class="pdwc-up-suite-btn" href="' . esc_url( $suite_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get the Store Suite', 'purchasedesk-for-woocommerce' ) . '</a>';
		echo '</p>';
		echo '<p class="pdwc-up-suite-note">' . esc_html__( '14-day refund. Cancel any time.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '</div>';
		echo '<div class="pdwc-up-suite-hero-art" aria-hidden="true">';
		echo '<div class="pdwc-up-suite-key"><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M15 7a4 4 0 1 0-3.9 5H13v2h2v2h2v-2h2l2-2-4-4Z"/><circle cx="15" cy="7" r="1"/></svg><span>SUITE-KEY</span></div>';
		echo '<div class="pdwc-up-suite-fan">';
		echo '<span class="pdwc-up-suite-chip"><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg>Stocktake</span>';
		echo '<span class="pdwc-up-suite-chip is-mine"><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg>PurchaseDesk</span>';
		echo '<span class="pdwc-up-suite-chip"><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg>Retail POS</span>';
		echo '<span class="pdwc-up-suite-chip"><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg>Quick Variable Products</span>';
		echo '<span class="pdwc-up-suite-chip"><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg>Smart Categories</span>';
		echo '<span class="pdwc-up-suite-chip"><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg>PriceVeil</span>';
		echo '</div>';
		echo '</div>';
		echo '</div>';
		echo '<h3 class="pdwc-up-suite-h">' . esc_html__( 'What you get', 'purchasedesk-for-woocommerce' ) . '</h3>';
		echo '<p class="pdwc-up-suite-sub">' . esc_html__( 'Six separate plugins. Install the ones you need, when you need them — the licence already covers all of them.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '<ul class="pdwc-up-suite-grid">';
		echo '<li class="pdwc-up-suite-item">';
		echo '<div class="pdwc-up-suite-visual">';
		echo '<figure class="pdwc-up-suite-shot">';
		echo '<div class="pdwc-up-suite-win">';
		echo '<div class="pdwc-up-suite-win-bar"><i></i><i></i><i></i>';
		echo '<span>' . esc_html__( 'Stocktake — Session #48', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<div class="pdwc-up-suite-win-chips">';
		echo '<span class="pdwc-up-suite-tag">' . esc_html__( 'Zone A', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '<span class="pdwc-up-suite-tag">' . esc_html__( '3 counters', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '<span class="pdwc-up-suite-tag is-hot">' . esc_html__( 'Blind count', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<table class="pdwc-up-suite-win-tbl">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Product', 'purchasedesk-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'System', 'purchasedesk-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Counted', 'purchasedesk-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Diff', 'purchasedesk-for-woocommerce' ) . '</th>';
		echo '</tr></thead>';
		echo '<tbody>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Linen Shirt — M', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>51</td>';
		echo '<td>48</td>';
		echo '<td class="is-bad">−3</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Linen Shirt — L', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>22</td>';
		echo '<td>22</td>';
		echo '<td class="is-dim">0</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Cotton Tee — S', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>14</td>';
		echo '<td>17</td>';
		echo '<td class="is-ok">+3</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Wool Scarf', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>8</td>';
		echo '<td>8</td>';
		echo '<td class="is-dim">0</td>';
		echo '</tr>';
		echo '</tbody>';
		echo '</table>';
		echo '</div>';
		echo '<figcaption>' . esc_html__( 'Nothing touches live stock until you apply — and the apply writes a restore point first.', 'purchasedesk-for-woocommerce' ) . '</figcaption>';
		echo '</figure>';
		echo '</div>';
		echo '<div class="pdwc-up-suite-body">';
		echo '<div class="pdwc-up-suite-head">';
		echo '<strong>Stocktake</strong>';
		/* translators: %s: what this plugin costs on its own, per year. */
		echo '<span class="pdwc-up-suite-own">' . sprintf( esc_html__( '%s on its own', 'purchasedesk-for-woocommerce' ), esc_html( '$79' ) ) . '</span>';
		echo '</div>';
		echo '<p class="pdwc-up-suite-role">' . esc_html__( 'Count your shelves and reconcile what you find against what WooCommerce thinks.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '<p class="pdwc-up-suite-story">' . esc_html__( 'Every shop’s stock number drifts. The question is never whether it is wrong — it is by how much, on which shelf, and whether the correction can be undone when somebody counts the same box twice.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '<ul class="pdwc-up-suite-does">';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Stock Pulse: total units and value, what is selling, what is about to run out, and what has sat still for months', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Scan a product at the shelf, see the live per-variant breakdown, and fix a wrong quantity on the spot — audit-logged', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Count box by box across several passes, or book a delivery straight into stock with receiving mode', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Every apply keeps a restore point: browse the whole history and roll back to any of them, not just the last one', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Let staff count without admin access, see who counted what, and require approval before anything touches live stock', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '</ul>';
		echo '<p class="pdwc-up-suite-for">';
		echo '<b>' . esc_html__( 'Best for', 'purchasedesk-for-woocommerce' ) . '</b> ' . esc_html__( 'Shops whose stock number has stopped matching the shelf.', 'purchasedesk-for-woocommerce' ) . '';
		echo '</p>';
		echo '<p class="pdwc-up-suite-morerow">';
		echo '<a class="pdwc-up-suite-more" href="' . esc_url( 'https://erenlabs.net/plugins/stocktake/' ) . '" target="_blank" rel="noopener">' . esc_html__( 'See the full page', 'purchasedesk-for-woocommerce' ) . '</a>';
		echo '</p>';
		echo '</div>';
		echo '</li>';
		echo '<li class="pdwc-up-suite-item is-mine">';
		echo '<div class="pdwc-up-suite-visual">';
		echo '<figure class="pdwc-up-suite-shot">';
		echo '<div class="pdwc-up-suite-win">';
		echo '<div class="pdwc-up-suite-win-bar"><i></i><i></i><i></i>';
		echo '<span>' . esc_html__( 'Purchase order PO-1042 — Anadolu Tekstil', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<div class="pdwc-up-suite-win-chips">';
		echo '<span class="pdwc-up-suite-tag is-hot">' . esc_html__( 'Partially received', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '<span class="pdwc-up-suite-tag">' . esc_html__( 'Due 12 Sep', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '<span class="pdwc-up-suite-tag">' . esc_html__( '4 lines', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<table class="pdwc-up-suite-win-tbl">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Item', 'purchasedesk-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Ordered', 'purchasedesk-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Received', 'purchasedesk-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Unit cost', 'purchasedesk-for-woocommerce' ) . '</th>';
		echo '</tr></thead>';
		echo '<tbody>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Linen Shirt — M', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>60</td>';
		echo '<td>40</td>';
		echo '<td>4.85</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Linen Shirt — L', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>40</td>';
		echo '<td>40</td>';
		echo '<td class="is-ok">4.85</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Cotton Tee — S', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>20</td>';
		echo '<td>0</td>';
		echo '<td class="is-bad">3.10</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Wool Scarf', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>30</td>';
		echo '<td>30</td>';
		echo '<td class="is-ok">7.20</td>';
		echo '</tr>';
		echo '</tbody>';
		echo '</table>';
		echo '</div>';
		echo '<figcaption>' . esc_html__( 'Each receipt re-blends the weighted-average cost, so margin is measured against what you really paid.', 'purchasedesk-for-woocommerce' ) . '</figcaption>';
		echo '</figure>';
		echo '</div>';
		echo '<div class="pdwc-up-suite-body">';
		echo '<div class="pdwc-up-suite-head">';
		echo '<strong>PurchaseDesk</strong>';
		echo '<span class="pdwc-up-suite-have">' . esc_html__( 'You have this', 'purchasedesk-for-woocommerce' ) . '</span>';
		/* translators: %s: what this plugin costs on its own, per year. */
		echo '<span class="pdwc-up-suite-own">' . sprintf( esc_html__( '%s on its own', 'purchasedesk-for-woocommerce' ), esc_html( '$79' ) ) . '</span>';
		echo '</div>';
		echo '<p class="pdwc-up-suite-role">' . esc_html__( 'Order from suppliers, receive the goods, and know what each item really cost.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '<p class="pdwc-up-suite-story">' . esc_html__( 'A margin report is only as honest as the cost behind it. Purchase orders, part deliveries and freight all move that number, and a spreadsheet loses track of it by the second delivery.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '<ul class="pdwc-up-suite-does">';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Weighted-average cost that blends what you already hold with what just arrived — the number an honest margin needs', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Turn the reorder list into draft purchase orders in one click, grouped by supplier', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'See what is still outstanding per product across every open order, so you never re-buy something already on a truck', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Stock value at cost, spend by supplier and the value still on order — numbers you would otherwise rebuild by hand', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Receive a delivery with your phone camera: no scanner, no app, and no frame ever leaves the device', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '</ul>';
		echo '<p class="pdwc-up-suite-for">';
		echo '<b>' . esc_html__( 'Best for', 'purchasedesk-for-woocommerce' ) . '</b> ' . esc_html__( 'Shops that buy to resell and need a cost they can defend.', 'purchasedesk-for-woocommerce' ) . '';
		echo '</p>';
		echo '<p class="pdwc-up-suite-morerow">';
		echo '<a class="pdwc-up-suite-more" href="' . esc_url( 'https://erenlabs.net/plugins/purchasedesk/' ) . '" target="_blank" rel="noopener">' . esc_html__( 'See the full page', 'purchasedesk-for-woocommerce' ) . '</a>';
		echo '</p>';
		echo '</div>';
		echo '</li>';
		echo '<li class="pdwc-up-suite-item">';
		echo '<div class="pdwc-up-suite-visual">';
		echo '<figure class="pdwc-up-suite-shot">';
		echo '<div class="pdwc-up-suite-win">';
		echo '<div class="pdwc-up-suite-win-bar"><i></i><i></i><i></i>';
		echo '<span>' . esc_html__( 'Till — Register 1', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<div class="pdwc-up-suite-win-chips">';
		echo '<span class="pdwc-up-suite-tag">' . esc_html__( 'Walk-in', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '<span class="pdwc-up-suite-tag is-hot">' . esc_html__( 'Counter price', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '<span class="pdwc-up-suite-tag">' . esc_html__( 'Scanning', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<table class="pdwc-up-suite-win-tbl">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Item', 'purchasedesk-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Qty', 'purchasedesk-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Line', 'purchasedesk-for-woocommerce' ) . '</th>';
		echo '</tr></thead>';
		echo '<tbody>';
		echo '<tr>';
		echo '<td colspan="3" class="is-scan"><span class="pdwc-up-suite-beam"></span><em>8690001234567</em></td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Linen Shirt — M', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>1</td>';
		echo '<td>39.99</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Cotton Tee — S', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>2</td>';
		echo '<td>39.98</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Cash 50.00 + Card 29.97', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td></td>';
		echo '<td class="is-ok">79.97</td>';
		echo '</tr>';
		echo '</tbody>';
		echo '</table>';
		echo '</div>';
		echo '<figcaption>' . esc_html__( 'One sale, two tenders, each recorded separately — and it lands as an ordinary WooCommerce order.', 'purchasedesk-for-woocommerce' ) . '</figcaption>';
		echo '</figure>';
		echo '</div>';
		echo '<div class="pdwc-up-suite-body">';
		echo '<div class="pdwc-up-suite-head">';
		echo '<strong>Retail POS</strong>';
		/* translators: %s: what this plugin costs on its own, per year. */
		echo '<span class="pdwc-up-suite-own">' . sprintf( esc_html__( '%s on its own', 'purchasedesk-for-woocommerce' ), esc_html( '$99' ) ) . '</span>';
		echo '</div>';
		echo '<p class="pdwc-up-suite-role">' . esc_html__( 'Sell at the counter on the same products, stock and orders as your shop.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '<p class="pdwc-up-suite-story">' . esc_html__( 'A cloud till bills every month, per register, forever — and keeps your sales somewhere else. This one runs inside your own WordPress, and every sale is an ordinary WooCommerce order.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '<ul class="pdwc-up-suite-does">';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Settle one sale with several tenders, each recorded separately instead of forced into a single box', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Cash register with opening float, cash-ins and expenses; close the day against a counted total', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Exchange and return at the counter without doing the arithmetic by hand', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'A counter price separate from your website price, plus a library of ready-made discount campaigns', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'A partial payment books the remainder to the customer’s account, with the balance, aging and reminders carried for you', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '</ul>';
		echo '<p class="pdwc-up-suite-for">';
		echo '<b>' . esc_html__( 'Best for', 'purchasedesk-for-woocommerce' ) . '</b> ' . esc_html__( 'A physical counter that should not need a second system.', 'purchasedesk-for-woocommerce' ) . '';
		echo '</p>';
		echo '<p class="pdwc-up-suite-morerow">';
		echo '<a class="pdwc-up-suite-more" href="' . esc_url( 'https://erenlabs.net/plugins/retail-pos/' ) . '" target="_blank" rel="noopener">' . esc_html__( 'See the full page', 'purchasedesk-for-woocommerce' ) . '</a>';
		echo '</p>';
		echo '</div>';
		echo '</li>';
		echo '<li class="pdwc-up-suite-item">';
		echo '<div class="pdwc-up-suite-visual">';
		echo '<figure class="pdwc-up-suite-shot">';
		echo '<div class="pdwc-up-suite-win">';
		echo '<div class="pdwc-up-suite-win-bar"><i></i><i></i><i></i>';
		echo '<span>' . esc_html__( 'Catalog Bulk Editor', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<div class="pdwc-up-suite-win-chips">';
		echo '<span class="pdwc-up-suite-tag">' . esc_html__( 'Dresses', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '<span class="pdwc-up-suite-tag">' . esc_html__( 'On sale', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '<span class="pdwc-up-suite-tag is-hot">' . esc_html__( 'Margin < 30%', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<table class="pdwc-up-suite-win-tbl">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Variation', 'purchasedesk-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Now', 'purchasedesk-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'New', 'purchasedesk-for-woocommerce' ) . '</th>';
		echo '</tr></thead>';
		echo '<tbody>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Red / S', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>29.90</td>';
		echo '<td class="is-ok">39.99</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Red / M', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>29.90</td>';
		echo '<td class="is-ok">39.99</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Blue / S', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>34.90</td>';
		echo '<td class="is-ok">44.99</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Blue / M — edited by Ayşe', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>34.90</td>';
		echo '<td class="is-dim">' . esc_html__( 'skipped', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '</tr>';
		echo '</tbody>';
		echo '</table>';
		echo '</div>';
		echo '<figcaption>' . esc_html__( '32 of 214 variations match. A row a teammate changed after your run is skipped, never clobbered.', 'purchasedesk-for-woocommerce' ) . '</figcaption>';
		echo '</figure>';
		echo '</div>';
		echo '<div class="pdwc-up-suite-body">';
		echo '<div class="pdwc-up-suite-head">';
		echo '<strong>Quick Variable Products</strong>';
		/* translators: %s: what this plugin costs on its own, per year. */
		echo '<span class="pdwc-up-suite-own">' . sprintf( esc_html__( '%s on its own', 'purchasedesk-for-woocommerce' ), esc_html( '$59' ) ) . '</span>';
		echo '</div>';
		echo '<p class="pdwc-up-suite-role">' . esc_html__( 'Build and bulk-edit variations without touching them one at a time.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '<p class="pdwc-up-suite-story">' . esc_html__( 'Changing four hundred variation prices by hand is a day of work and one wrong click from a disaster. The dangerous part is not making the edit — it is not being able to take it back.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '<ul class="pdwc-up-suite-does">';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Change price, cost, stock, tax, taxonomy and text across everything matching your filters, with an exact preview first', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Before a single value is saved, the run snapshots every field it is about to touch', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Undo restores a field only if its current value still matches what the run wrote — verified with a hash', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'If a teammate edited a row after your run, undo skips exactly that row: nothing newer is ever lost', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Price straight from cost and a target margin with charm endings, then save the recipe and re-run it', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '</ul>';
		echo '<p class="pdwc-up-suite-for">';
		echo '<b>' . esc_html__( 'Best for', 'purchasedesk-for-woocommerce' ) . '</b> ' . esc_html__( 'Catalogues where one product means twenty rows.', 'purchasedesk-for-woocommerce' ) . '';
		echo '</p>';
		echo '<p class="pdwc-up-suite-morerow">';
		echo '<a class="pdwc-up-suite-more" href="' . esc_url( 'https://erenlabs.net/plugins/quick-variable-products/' ) . '" target="_blank" rel="noopener">' . esc_html__( 'See the full page', 'purchasedesk-for-woocommerce' ) . '</a>';
		echo '</p>';
		echo '</div>';
		echo '</li>';
		echo '<li class="pdwc-up-suite-item">';
		echo '<div class="pdwc-up-suite-visual">';
		echo '<figure class="pdwc-up-suite-shot">';
		echo '<div class="pdwc-up-suite-win">';
		echo '<div class="pdwc-up-suite-win-bar"><i></i><i></i><i></i>';
		echo '<span>' . esc_html__( 'Rule → generated pages', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<div class="pdwc-up-suite-win-chips">';
		echo '<span class="pdwc-up-suite-tag">' . esc_html__( 'Colour is Red', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '<span class="pdwc-up-suite-tag is-dim">' . esc_html__( 'AND', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '<span class="pdwc-up-suite-tag">' . esc_html__( 'Type is Dress', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<table class="pdwc-up-suite-win-tbl">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Generated page', 'purchasedesk-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Products', 'purchasedesk-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Status', 'purchasedesk-for-woocommerce' ) . '</th>';
		echo '</tr></thead>';
		echo '<tbody>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Red Dresses', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>48</td>';
		echo '<td class="is-ok">' . esc_html__( 'indexable', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Red Midi Dresses', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>17</td>';
		echo '<td class="is-ok">' . esc_html__( 'indexable', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Red Summer Dresses', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>9</td>';
		echo '<td class="is-ok">' . esc_html__( 'indexable', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Red XL Dresses', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>0</td>';
		echo '<td class="is-dim">' . esc_html__( 'skipped', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '</tr>';
		echo '</tbody>';
		echo '</table>';
		echo '</div>';
		echo '<figcaption>' . esc_html__( 'A page for every combination worth ranking. Empty ones are skipped, so no thin page ever ships.', 'purchasedesk-for-woocommerce' ) . '</figcaption>';
		echo '</figure>';
		echo '</div>';
		echo '<div class="pdwc-up-suite-body">';
		echo '<div class="pdwc-up-suite-head">';
		echo '<strong>Smart Categories</strong>';
		/* translators: %s: what this plugin costs on its own, per year. */
		echo '<span class="pdwc-up-suite-own">' . sprintf( esc_html__( '%s on its own', 'purchasedesk-for-woocommerce' ), esc_html( '$59' ) ) . '</span>';
		echo '</div>';
		echo '<p class="pdwc-up-suite-role">' . esc_html__( 'Turn one category into hundreds of self-updating landing pages.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '<p class="pdwc-up-suite-story">' . esc_html__( 'Shoppers do not search “dresses”. They search “red xl dress” and “beige summer dress”. Those long-tail queries convert — and building a page for each of them by hand is impossible.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '<ul class="pdwc-up-suite-does">';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'A real category page for every attribute combination worth ranking', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Products flow in on their own: add a new colour and its page appears, filled and indexable', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Combinations with no products are skipped, so you never ship a thin page', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'The template composer shows a live example and the exact page count before you commit', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'A category you made yourself is never adopted or overwritten, and removing the generator leaves the pages as normal categories you own', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '</ul>';
		echo '<p class="pdwc-up-suite-for">';
		echo '<b>' . esc_html__( 'Best for', 'purchasedesk-for-woocommerce' ) . '</b> ' . esc_html__( 'Catalogues with attributes people actually search by.', 'purchasedesk-for-woocommerce' ) . '';
		echo '</p>';
		echo '<p class="pdwc-up-suite-morerow">';
		echo '<a class="pdwc-up-suite-more" href="' . esc_url( 'https://erenlabs.net/plugins/smart-categories/' ) . '" target="_blank" rel="noopener">' . esc_html__( 'See the full page', 'purchasedesk-for-woocommerce' ) . '</a>';
		echo '</p>';
		echo '</div>';
		echo '</li>';
		echo '<li class="pdwc-up-suite-item">';
		echo '<div class="pdwc-up-suite-visual">';
		echo '<figure class="pdwc-up-suite-shot">';
		echo '<div class="pdwc-up-suite-win">';
		echo '<div class="pdwc-up-suite-win-bar"><i></i><i></i><i></i>';
		echo '<span>' . esc_html__( 'Product page — who sees what', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<div class="pdwc-up-suite-win-chips">';
		echo '<span class="pdwc-up-suite-tag is-hot">' . esc_html__( 'Hidden for guests', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '<span class="pdwc-up-suite-tag">' . esc_html__( '3 groups', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '<span class="pdwc-up-suite-tag">' . esc_html__( 'Quotes on', 'purchasedesk-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<table class="pdwc-up-suite-win-tbl">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Audience', 'purchasedesk-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Sees', 'purchasedesk-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Action', 'purchasedesk-for-woocommerce' ) . '</th>';
		echo '</tr></thead>';
		echo '<tbody>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Guest', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>' . esc_html__( '•••••', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td class="is-hot">' . esc_html__( 'Request a quote', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Retail customer', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>49.90</td>';
		echo '<td class="is-dim">' . esc_html__( 'Add to cart', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Market group', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>39.92</td>';
		echo '<td class="is-ok">' . esc_html__( 'Add to cart', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Wholesale group', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '<td>34.93</td>';
		echo '<td class="is-ok">' . esc_html__( 'Add to cart', 'purchasedesk-for-woocommerce' ) . '</td>';
		echo '</tr>';
		echo '</tbody>';
		echo '</table>';
		echo '</div>';
		echo '<figcaption>' . esc_html__( 'One catalogue, four audiences — consistent on the storefront, the Store API, REST and GraphQL.', 'purchasedesk-for-woocommerce' ) . '</figcaption>';
		echo '</figure>';
		echo '</div>';
		echo '<div class="pdwc-up-suite-body">';
		echo '<div class="pdwc-up-suite-head">';
		echo '<strong>PriceVeil</strong>';
		/* translators: %s: what this plugin costs on its own, per year. */
		echo '<span class="pdwc-up-suite-own">' . sprintf( esc_html__( '%s on its own', 'purchasedesk-for-woocommerce' ), esc_html( '$69' ) ) . '</span>';
		echo '</div>';
		echo '<p class="pdwc-up-suite-role">' . esc_html__( 'Hide prices from the public and take quote requests instead.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '<p class="pdwc-up-suite-story">' . esc_html__( 'Some catalogues should not show one price to everyone — trade pricing, project work, anything negotiated. The difficulty is doing it without breaking the shop for the customers who should see a price.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '<ul class="pdwc-up-suite-does">';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Customer groups with their own pricing, consistent across storefront, Store API, REST and GraphQL', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Set line prices in WooCommerce’s own editor, pick an expiry and send — the customer accepts from a secure link and it becomes a payable order', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Hide only chosen categories or products, or everything except them, and whitelist the roles that always see prices', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Customers collect several products into one request instead of sending a form per product', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Quotes expire on the date you set, with a reminder 48 hours before, so no deal dies of silence', 'purchasedesk-for-woocommerce' ) . '</span></li>';
		echo '</ul>';
		echo '<p class="pdwc-up-suite-for">';
		echo '<b>' . esc_html__( 'Best for', 'purchasedesk-for-woocommerce' ) . '</b> ' . esc_html__( 'Trade, B2B, and anything priced per deal.', 'purchasedesk-for-woocommerce' ) . '';
		echo '</p>';
		echo '<p class="pdwc-up-suite-morerow">';
		echo '<a class="pdwc-up-suite-more" href="' . esc_url( 'https://erenlabs.net/plugins/priceveil/' ) . '" target="_blank" rel="noopener">' . esc_html__( 'See the full page', 'purchasedesk-for-woocommerce' ) . '</a>';
		echo '</p>';
		echo '</div>';
		echo '</li>';
		echo '</ul>';
		echo '<h3 class="pdwc-up-suite-h">' . esc_html__( 'How they fit together', 'purchasedesk-for-woocommerce' ) . '</h3>';
		echo '<div class="pdwc-up-suite-together">';
		echo '<div class="pdwc-up-suite-tog">';
		echo '<h4><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M9 2v6"/><path d="M15 2v6"/><path d="M6 8h12v3a6 6 0 0 1-12 0Z"/><path d="M12 17v5"/></svg>' . esc_html__( 'They run on your own shop data', 'purchasedesk-for-woocommerce' ) . '</h4>';
		echo '<p>' . esc_html__( 'Every one of them reads and writes WooCommerce’s own products, orders and stock. Nothing is copied into a second system, and nothing stops working if you switch one off.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '</div>';
		echo '<div class="pdwc-up-suite-tog">';
		echo '<h4><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M9 2v6"/><path d="M15 2v6"/><path d="M6 8h12v3a6 6 0 0 1-12 0Z"/><path d="M12 17v5"/></svg>' . esc_html__( 'Install only what you need', 'purchasedesk-for-woocommerce' ) . '</h4>';
		echo '<p>' . esc_html__( 'They are six separate plugins, not one big one. Activate the rest the day you need them — the licence already covers them.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '</div>';
		echo '<div class="pdwc-up-suite-tog">';
		echo '<h4><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M9 2v6"/><path d="M15 2v6"/><path d="M6 8h12v3a6 6 0 0 1-12 0Z"/><path d="M12 17v5"/></svg>' . esc_html__( 'One key does all of it', 'purchasedesk-for-woocommerce' ) . '</h4>';
		echo '<p>' . esc_html__( 'Enter the key once. Every Suite plugin already installed activates itself from it, and so does the next one you install.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '</div>';
		echo '</div>';
		echo '<h3 class="pdwc-up-suite-h">' . esc_html__( 'The arithmetic', 'purchasedesk-for-woocommerce' ) . '</h3>';
		echo '<div class="pdwc-up-suite-money">';
		echo '<div class="pdwc-up-suite-money-col">';
		echo '<table class="pdwc-up-suite-maths">';
		echo '<tbody>';
		echo '<tr><th scope="row">Stocktake</th>';
		echo '<td>' . esc_html( '$79' ) . '</td></tr>';
		echo '<tr class="is-mine"><th scope="row">PurchaseDesk</th>';
		echo '<td>' . esc_html( '$79' ) . '</td></tr>';
		echo '<tr><th scope="row">Retail POS</th>';
		echo '<td>' . esc_html( '$99' ) . '</td></tr>';
		echo '<tr><th scope="row">Quick Variable Products</th>';
		echo '<td>' . esc_html( '$59' ) . '</td></tr>';
		echo '<tr><th scope="row">Smart Categories</th>';
		echo '<td>' . esc_html( '$59' ) . '</td></tr>';
		echo '<tr><th scope="row">PriceVeil</th>';
		echo '<td>' . esc_html( '$69' ) . '</td></tr>';
		echo '</tbody>';
		echo '<tfoot>';
		echo '<tr class="pdwc-up-suite-sum"><th scope="row">' . esc_html__( 'Bought separately', 'purchasedesk-for-woocommerce' ) . '</th>';
		echo '<td>' . esc_html( '$444' ) . '</td></tr>';
		echo '<tr class="pdwc-up-suite-total"><th scope="row">' . esc_html__( 'Store Suite', 'purchasedesk-for-woocommerce' ) . '</th>';
		echo '<td>' . esc_html( '$299' ) . '</td></tr>';
		echo '<tr class="pdwc-up-suite-save"><th scope="row">' . esc_html__( 'You keep', 'purchasedesk-for-woocommerce' ) . '</th>';
		echo '<td>' . esc_html( '$145' ) . '</td></tr>';
		echo '</tfoot>';
		echo '</table>';
		echo '<p class="pdwc-up-suite-fine">' . esc_html__( 'Single-site prices. The 5-site and 20-site tiers of each plugin work the same way — ask and we will quote the Suite at your tier.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '</div>';
		echo '<div class="pdwc-up-suite-buy">';
		echo '<h4>' . esc_html__( 'Store Suite', 'purchasedesk-for-woocommerce' ) . '</h4>';
		echo '<p class="pdwc-up-suite-buy-price"><span>' . esc_html( '$299' ) . '</span>';
		echo '<em>' . esc_html__( 'per year, one site', 'purchasedesk-for-woocommerce' ) . '</em></p>';
		echo '<ul class="pdwc-up-suite-buy-list">';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg>' . esc_html__( 'All six plugins, every Pro feature', 'purchasedesk-for-woocommerce' ) . '</li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg>' . esc_html__( 'One licence key activates them all', 'purchasedesk-for-woocommerce' ) . '</li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg>' . esc_html__( 'Products added to the Suite later included', 'purchasedesk-for-woocommerce' ) . '</li>';
		echo '<li><svg class="pdwc-up-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg>' . esc_html__( 'Automatic updates and priority support', 'purchasedesk-for-woocommerce' ) . '</li>';
		echo '</ul>';
		echo '<p class="pdwc-up-suite-cta">';
		echo '<a class="pdwc-up-suite-btn" href="' . esc_url( $suite_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get the Store Suite', 'purchasedesk-for-woocommerce' ) . '</a>';
		echo '</p>';
		echo '<p class="pdwc-up-suite-buy-note">' . esc_html__( '14-day money-back guarantee. Cancel renewal any time.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '</div>';
		echo '</div>';
		echo '<h3 class="pdwc-up-suite-h">' . esc_html__( 'How it works', 'purchasedesk-for-woocommerce' ) . '</h3>';
		echo '<ol class="pdwc-up-suite-how">';
		echo '<li>';
		echo '<h4>' . esc_html__( 'Buy once', 'purchasedesk-for-woocommerce' ) . '</h4>';
		echo '<p>' . esc_html__( 'One checkout for the whole Suite, not six.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '</li>';
		echo '<li>';
		echo '<h4>' . esc_html__( 'One key arrives', 'purchasedesk-for-woocommerce' ) . '</h4>';
		echo '<p>' . esc_html__( 'The same licence key covers every product in the bundle.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '</li>';
		echo '<li>';
		echo '<h4>' . esc_html__( 'Each plugin activates itself', 'purchasedesk-for-woocommerce' ) . '</h4>';
		echo '<p>' . esc_html__( 'Paste it into any Suite plugin. The others pick it up on their own.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '</li>';
		echo '</ol>';
		echo '<h3 class="pdwc-up-suite-h">' . esc_html__( 'Questions about the Suite', 'purchasedesk-for-woocommerce' ) . '</h3>';
		echo '<div class="pdwc-up-suite-faq">';
		echo '<details>';
		echo '<summary>' . esc_html__( 'Do I have to install all six?', 'purchasedesk-for-woocommerce' ) . '</summary>';
		echo '<p>' . esc_html__( 'No. Install what you need today; the licence already covers the rest, so adding one later costs nothing and needs no new key.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '</details>';
		echo '<details>';
		echo '<summary>' . esc_html__( 'I already bought one of them. What now?', 'purchasedesk-for-woocommerce' ) . '</summary>';
		echo '<p>' . esc_html__( 'Write to us before you buy the Suite and we will sort out what you already paid — the bundle checkout on its own cannot see your existing licence.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '</details>';
		echo '<details>';
		echo '<summary>' . esc_html__( 'How many sites does one Suite key cover?', 'purchasedesk-for-woocommerce' ) . '</summary>';
		/* translators: %s: yearly price of the Store Suite. */
		echo '<p>' . sprintf( esc_html__( 'The %s tier is one site, the same as each plugin’s single-site tier. Larger tiers exist; ask and we will quote them.', 'purchasedesk-for-woocommerce' ), esc_html( '$299' ) ) . '</p>';
		echo '</details>';
		echo '<details>';
		echo '<summary>' . esc_html__( 'What happens when the licence expires?', 'purchasedesk-for-woocommerce' ) . '</summary>';
		echo '<p>' . esc_html__( 'Nothing is deleted and nothing is taken away from your data. The Pro features lock and the free plugins keep running, exactly as they do today.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '</details>';
		echo '<details>';
		echo '<summary>' . esc_html__( 'Will products added to the Suite later be included?', 'purchasedesk-for-woocommerce' ) . '</summary>';
		echo '<p>' . esc_html__( 'Yes. The bundle is sold as a membership, so a plugin added to it after you buy becomes available to you at no extra cost.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '</details>';
		echo '</div>';
		echo '<div class="pdwc-up-suite-band">';
		echo '<h3>' . esc_html__( 'One shop, one back office, one key', 'purchasedesk-for-woocommerce' ) . '</h3>';
		/* translators: %s: yearly price of the Store Suite. */
		echo '<p>' . sprintf( esc_html__( 'Six plugins that already know your WooCommerce data, for %s a year.', 'purchasedesk-for-woocommerce' ), esc_html( '$299' ) ) . '</p>';
		echo '<p class="pdwc-up-suite-cta">';
		echo '<a class="pdwc-up-suite-btn" href="' . esc_url( $suite_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get the Store Suite', 'purchasedesk-for-woocommerce' ) . '</a>';
		echo '</p>';
		echo '</div>';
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
			'supplier_saved_lead'    => array( 'warning', __( 'Supplier saved, but the lead time was not a whole number of days, so it kept its previous value.', 'purchasedesk-for-woocommerce' ) ),
			'supplier_saved_twin'    => array( 'warning', __( 'Supplier saved. Another supplier has the same name: check that you are not keeping one company twice.', 'purchasedesk-for-woocommerce' ) ),
			'supplier_deleted'       => array( 'success', __( 'Supplier moved to trash.', 'purchasedesk-for-woocommerce' ) ),
			'order_created'          => array( 'success', __( 'Purchase order created.', 'purchasedesk-for-woocommerce' ) ),
			'order_saved'            => array( 'success', __( 'Purchase order saved.', 'purchasedesk-for-woocommerce' ) ),
			'order_deleted'          => array( 'success', __( 'Purchase order deleted.', 'purchasedesk-for-woocommerce' ) ),
			'order_duplicated'       => array( 'success', __( 'Copied. This is the new draft — the original is untouched.', 'purchasedesk-for-woocommerce' ) ),
			'reorder_covered'        => array( 'warning', __( 'Nothing was added: that product is already on order, on a draft, or back in stock.', 'purchasedesk-for-woocommerce' ) ),
			'line_added'             => array( 'success', __( 'Product added to the order.', 'purchasedesk-for-woocommerce' ) ),
			'lines_saved'            => array( 'success', __( 'Order lines saved.', 'purchasedesk-for-woocommerce' ) ),
			'line_deleted'           => array( 'success', __( 'Line removed.', 'purchasedesk-for-woocommerce' ) ),
			'received'               => array( 'success', __( 'Stock received and costs recorded.', 'purchasedesk-for-woocommerce' ) ),
			'received_with_errors'   => array( 'warning', __( 'Some lines were received; others could not be. Check the receipt history below.', 'purchasedesk-for-woocommerce' ) ),
			// Every line refused: "some lines were received" above it was untrue.
			'received_none'          => array( 'error', __( 'Nothing was received. The reason for each line is below.', 'purchasedesk-for-woocommerce' ) ),
			// A unit cost that is not a number of zero or more. The line keeps the
			// cost it had and nothing is received; Receiver says the same words.
			'cost_invalid'           => array( 'error', __( 'Enter a unit cost of zero or more.', 'purchasedesk-for-woocommerce' ) ),
			'extra_invalid'          => array( 'error', __( 'Enter the freight, duty and other costs as a number of zero or more. Nothing was received.', 'purchasedesk-for-woocommerce' ) ),
			'nothing_to_receive'     => array( 'warning', __( 'Enter a quantity against at least one line first.', 'purchasedesk-for-woocommerce' ) ),
			// "12abc" or "-5" in a quantity box: nothing is received, adjusted or
			// drafted from it, and the line keeps the quantity it had.
			'qty_invalid'            => array( 'error', __( 'Enter a quantity of zero or more.', 'purchasedesk-for-woocommerce' ) ),
			'qty_fraction'           => array( 'error', Number::message( 'qty_fraction' ) ),
			'number_large'           => array( 'error', Number::message( 'number_large' ) ),
			'receive_too_many'       => array( 'error', __( 'That is more than is still outstanding, so nothing was received. If more arrived, raise the ordered quantity first.', 'purchasedesk-for-woocommerce' ) ),
			'form_used'              => array( 'warning', __( 'This page had already been used once, so nothing was done a second time. Below is how things stand now.', 'purchasedesk-for-woocommerce' ) ),
			'form_cut'               => array(
				'error',
				sprintf(
					/* translators: %s: a number, the server's limit. */
					__( 'This page has more fields than your server accepts at once (max_input_vars is %s), so nothing was saved or done. Text typed near the end of the page may be missing. Work on a shorter list, or ask your host to raise the limit.', 'purchasedesk-for-woocommerce' ),
					(string) ini_get( 'max_input_vars' )
				),
			),
			'line_gone'              => array( 'error', __( 'A line you filled in has been removed from this order since you opened the page.', 'purchasedesk-for-woocommerce' ) ),
			'line_received'          => array( 'error', __( 'The line was not removed: goods have been received on it since you opened the page.', 'purchasedesk-for-woocommerce' ) ),
			'mail_bad_address'       => array( 'error', __( 'That is not a complete email address, so nothing was sent.', 'purchasedesk-for-woocommerce' ) ),
			'adjust_choose'          => array( 'error', __( 'Choose whether this adds to stock or takes it out. Nothing was changed.', 'purchasedesk-for-woocommerce' ) ),
			'line_pending'           => array( 'warning', __( 'The product in the search box is not on this order yet. Press "Add line", or empty the box, and try again.', 'purchasedesk-for-woocommerce' ) ),
			'product_not_found'      => array( 'error', __( 'No product matched that name, SKU or barcode.', 'purchasedesk-for-woocommerce' ) ),
			'product_ambiguous'      => array( 'warning', __( 'Several products match that text. Pick one from the suggestions, or type its SKU or barcode.', 'purchasedesk-for-woocommerce' ) ),
			'adjusted'               => array( 'success', __( 'Stock adjustment recorded.', 'purchasedesk-for-woocommerce' ) ),
			'adjust_negative'        => array( 'error', __( 'That would take stock below zero. Check the quantity, or record a correction instead.', 'purchasedesk-for-woocommerce' ) ),
			'adjust_zero'            => array( 'error', __( 'Enter how many units to add or remove.', 'purchasedesk-for-woocommerce' ) ),
			'adjust_direction'       => array( 'error', __( 'That reason moves stock the other way: a customer return adds to stock; damaged, lost and returned to supplier take it out. Nothing was changed.', 'purchasedesk-for-woocommerce' ) ),
			'pick_variation'         => array( 'error', __( 'Pick a specific variation — a variable product does not hold stock itself.', 'purchasedesk-for-woocommerce' ) ),
			'busy'                   => array( 'warning', __( 'Another stock change for that product was still being written. Nothing was lost — try again.', 'purchasedesk-for-woocommerce' ) ),
			'settings_saved'         => array( 'success', __( 'Settings saved.', 'purchasedesk-for-woocommerce' ) ),
			'settings_saved_number'  => array( 'warning', __( 'Settings saved, but a number was not a whole number, so it kept its previous value.', 'purchasedesk-for-woocommerce' ) ),
			'cannot_receive'         => array( 'error', __( 'Your account is not allowed to change stock. An administrator sets this under PurchaseDesk → Settings.', 'purchasedesk-for-woocommerce' ) ),
			'mail_sent'              => array( 'success', __( 'The purchase order was emailed to the supplier.', 'purchasedesk-for-woocommerce' ) ),
			'mail_no_address'        => array( 'error', __( 'No email address to send to. Add one on the supplier, or type an address above.', 'purchasedesk-for-woocommerce' ) ),
			'mail_no_lines'          => array( 'error', __( 'Add at least one product before sending this order.', 'purchasedesk-for-woocommerce' ) ),
			'mail_cancelled'         => array( 'error', __( 'This purchase order was cancelled, so it was not sent. To send it, set its status back to Draft or Ordered first.', 'purchasedesk-for-woocommerce' ) ),
			'mail_failed'            => array( 'error', __( 'WordPress could not send the email. Check your site\'s email settings — an SMTP plugin usually fixes this.', 'purchasedesk-for-woocommerce' ) ),
			// Two outcomes, said apart: an undo that also put the cost back, and
			// one that could not (see Receiver::cost_to_restore()).
			'receipt_reversed'       => array( 'success', __( 'The receipt was reversed. Stock and the order line are back where they were. The product cost was left as it is: it can only be put back when nothing has changed since the delivery. Check it if this delivery moved it.', 'purchasedesk-for-woocommerce' ) ),
			'receipt_reversed_cost'  => array( 'success', __( 'The receipt was reversed. Stock, the order line and the product cost are back where they were.', 'purchasedesk-for-woocommerce' ) ),
			'no_receipt'             => array( 'error', __( 'That receipt no longer exists.', 'purchasedesk-for-woocommerce' ) ),
			'already_reversed'       => array( 'warning', __( 'That row is itself a reversal, so there is nothing to undo.', 'purchasedesk-for-woocommerce' ) ),
			// A DIFFERENT case, and it used to borrow the message above: the row
			// clicked is a real receipt that has already been undone. Telling the
			// shopkeeper it "is itself a reversal" is simply untrue, and sends
			// them looking for a reversal row that is not the one they clicked.
			'receipt_already_undone' => array( 'warning', __( 'That receipt has already been reversed — its stock went back at the time. The reversal is the row above it in the history.', 'purchasedesk-for-woocommerce' ) ),
			'no_receipt_line'        => array( 'error', __( 'The order line for that receipt was removed, so the receipt can no longer be reversed. The stock it added is still in WooCommerce — correct it with a stock adjustment.', 'purchasedesk-for-woocommerce' ) ),
			'receipt_no_product'     => array( 'error', __( 'The product on that receipt no longer exists.', 'purchasedesk-for-woocommerce' ) ),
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

		// A typed value that was not a number of zero or more kept what it had
		// (Actions::save_planning()); say so above whatever else was saved.
		$rejected_key = $this->core->id( 'planning_rejected_' ) . get_current_user_id();
		$rejected     = (bool) get_transient( $rejected_key );
		if ( $rejected ) {
			delete_transient( $rejected_key );
			$problem_key = $this->core->id( 'planning_problem_' ) . get_current_user_id();
			$why         = Number::message( (string) get_transient( $problem_key ) );
			delete_transient( $problem_key );
			printf(
				'<div class="notice notice-error is-dismissible"><p>%s</p></div>',
				esc_html( trim( __( 'A cost or quantity was not a number of zero or more, so it kept its previous value.', 'purchasedesk-for-woocommerce' ) . ' ' . $why ) )
			);
		}

		if ( false === $touched ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html__( 'Planning saved.', 'purchasedesk-for-woocommerce' )
			);

			return;
		}

		$touched = (int) $touched;

		// Nothing changed BECAUSE a value was refused: the error above says why,
		// and "tick the rows first" would send the merchant the wrong way.
		if ( $touched < 1 && $rejected ) {
			return;
		}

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
