<?php
/**
 * Every state change in the plugin. One place, one shape: verify the nonce,
 * verify the capability, do the work, redirect with a notice code.
 *
 * Notice codes are passed as keys rather than messages so nothing user-supplied
 * ever reaches the redirect URL.
 *
 * @package ErenLabs\PurchaseDesk
 */

namespace ErenLabs\PurchaseDesk\Admin;

use ErenLabs\PurchaseDesk\Data\Catalog;
use ErenLabs\PurchaseDesk\Data\Export;
use ErenLabs\PurchaseDesk\Data\Import;
use ErenLabs\PurchaseDesk\Data\Insights;
use ErenLabs\PurchaseDesk\Data\Orders;
use ErenLabs\PurchaseDesk\Data\Reorder;
use ErenLabs\PurchaseDesk\Data\Suppliers;
use ErenLabs\PurchaseDesk\Mail\OrderMail;
use ErenLabs\PurchaseDesk\Product\Fields;
use ErenLabs\PurchaseDesk\Stock\Adjuster;
use ErenLabs\PurchaseDesk\Stock\Receiver;
use ErenLabs\PurchaseDesk\Support\Number;
use ErenLabs\PurchaseDesk\Support\Settings;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Core;

defined( 'ABSPATH' ) || exit;

final class Actions {

	/** Refuse an upload larger than a 5000-row purchasing CSV could plausibly be. */
	private const IMPORT_MAX_BYTES = 5242880;

	/** @var Core */
	private $core;

	public function __construct( Core $core ) {
		$this->core = $core;
	}

	public function register(): void {
		$map = array(
			'save_supplier'   => 'save_supplier',
			'delete_supplier' => 'delete_supplier',
			'create_order'    => 'create_order',
			'save_order'      => 'save_order',
			'delete_order'    => 'delete_order',
			'duplicate_order' => 'duplicate_order',
			'add_line'        => 'add_line',
			'order_lines'     => 'order_lines',
			'delete_line'     => 'delete_line',
			'adjust_stock'    => 'adjust_stock',
			'save_settings'   => 'save_settings',
			'snooze'          => 'snooze',
			'reorder_add'     => 'reorder_add',
			'send_order'      => 'send_order',
			'reverse_receipt' => 'reverse_receipt',
			'save_planning'   => 'save_planning',
			'bulk_orders'     => 'bulk_orders',
			'import_upload'   => 'import_upload',
			'import_step'     => 'import_step',
			'import_cancel'   => 'import_cancel',
			'export_records'  => 'export_records',
		);

		foreach ( $map as $action => $method ) {
			add_action( 'admin_post_' . $this->core->id( $action ), array( $this, $method ) );
		}

		// Product picker. Logged-in only — there is deliberately no
		// wp_ajax_nopriv_ counterpart.
		add_action( 'wp_ajax_' . $this->core->id( 'search_products' ), array( $this, 'search_products' ) );
	}

	/* --------------------------------------------------------------------- *
	 * Product search (AJAX)
	 * --------------------------------------------------------------------- */

	public function search_products(): void {
		check_ajax_referer( $this->core->nonce_action( 'search' ), 'nonce' );

		if ( ! $this->can_manage() ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'purchasedesk-for-woocommerce' ) ), 403 );
		}

		$term = isset( $_GET['term'] ) ? sanitize_text_field( wp_unslash( $_GET['term'] ) ) : '';

		wp_send_json_success( array( 'results' => Catalog::search( $term, 20 ) ) );
	}

	/* --------------------------------------------------------------------- *
	 * Stock adjustments
	 * --------------------------------------------------------------------- */

	public function adjust_stock(): void {
		check_admin_referer( $this->core->nonce_action( 'adjust_stock' ) );
		$this->require_cap();

		// An adjustment moves real stock, so it answers to the same setting as
		// receiving does.
		if ( ! ( new Settings( $this->core ) )->can_receive() ) {
			$this->back( array( 'view' => 'adjustments' ), 'cannot_receive' );
		}

		if ( $this->form_used() ) {
			$this->back( array( 'view' => 'adjustments' ), 'form_used' );
		}

		$product_id = absint( self::drawn_text( 'product_id' ) );
		$typed      = self::drawn_text( 'product' );
		$typed_qty  = self::drawn_text( 'qty' );
		$qty        = isset( $_POST['qty'] ) ? Number::quantity( $typed_qty ) : 0.0;
		$reason     = isset( $_POST['reason'] ) ? sanitize_key( wp_unslash( $_POST['reason'] ) ) : 'correction';
		// The screen locks the direction (and then does not post it) for a reason
		// that has one of its own. One posted against it is refused by adjust().
		$direction = isset( $_POST['direction'] ) ? sanitize_key( wp_unslash( $_POST['direction'] ) ) : '';
		$direction = '' !== $direction ? $direction : Adjuster::direction( Adjuster::sanitize_reason( $reason ) );
		$note      = isset( $_POST['note'] ) ? sanitize_text_field( wp_unslash( $_POST['note'] ) ) : '';

		// Same rule as the order screen: resolve what was typed rather than
		// refusing anyone who did not click a suggestion.
		if ( ! $product_id && '' !== $typed ) {
			$resolved   = Catalog::resolve( $typed );
			$product_id = $resolved['id'];

			if ( ! $product_id ) {
				$this->back(
					array( 'view' => 'adjustments' ),
					'ambiguous' === $resolved['reason'] ? 'product_ambiguous' : 'product_not_found'
				);
			}
		}

		if ( ! $product_id ) {
			$this->back( array( 'view' => 'adjustments' ), 'product_not_found' );
		}

		// "12abc" or "-5" is not an amount of stock: nothing moves, and the
		// screen says why (the direction box, not the sign, says in or out).
		if ( null === $qty ) {
			$this->back( array( 'view' => 'adjustments' ), Number::problem( $typed_qty, 'qty_invalid' ) );
		}

		// "Found" and "Manual correction" go either way. The box used to stand on
		// "Remove", and found stock was taken out.
		if ( ! in_array( $direction, array( 'in', 'out' ), true ) ) {
			$this->back( array( 'view' => 'adjustments' ), 'adjust_choose' );
		}

		if ( ! $this->claim_form() ) {
			$this->back( array( 'view' => 'adjustments' ), 'form_used' );
		}

		$delta  = 'in' === $direction ? abs( $qty ) : -abs( $qty );
		$result = Adjuster::adjust( $product_id, $delta, $reason, $note );

		if ( is_wp_error( $result ) ) {
			$this->back( array( 'view' => 'adjustments' ), $this->notice_for( $result->get_error_code() ) );
		}

		$this->back( array( 'view' => 'adjustments' ), 'adjusted' );
	}

	/* --------------------------------------------------------------------- *
	 * Bulk actions on the order list
	 * --------------------------------------------------------------------- */

	public function bulk_orders(): void {
		check_admin_referer( $this->core->nonce_action( 'bulk_orders' ) );
		$this->require_cap();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$ids    = isset( $_POST['orders'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['orders'] ) ) : array();
		$action = isset( $_POST['bulk_action'] ) ? sanitize_key( wp_unslash( $_POST['bulk_action'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$ids = array_values( array_filter( $ids ) );

		if ( ! $ids || '' === $action ) {
			$this->back( array( 'view' => 'orders' ), 'bulk_nothing' );
		}

		$done    = 0;
		$skipped = 0;

		foreach ( $ids as $id ) {
			switch ( Orders::apply_bulk( $id, $action ) ) {
				case 'done':
					++$done;
					break;
				case 'skipped':
					++$skipped;
					break;
			}
		}

		// Report WHAT happened and to HOW MANY. "Done" with no number leaves the
		// merchant checking the list by hand to find out what actually changed.
		// It rides a transient rather than the URL so nothing user-supplied is
		// ever echoed back out of a query string.
		set_transient(
			$this->core->id( 'bulk_orders_' ) . get_current_user_id(),
			array(
				'action'  => $action,
				'n'       => $done,
				'skipped' => $skipped,
			),
			MINUTE_IN_SECONDS
		);

		$this->back( array( 'view' => 'orders' ), ( $done || $skipped ) ? 'bulk_done' : 'bulk_nothing' );
	}

	public function duplicate_order(): void {
		check_admin_referer( $this->core->nonce_action( 'duplicate_order' ) );
		$this->require_cap();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		$id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;

		$this->refuse_used_form( $id );

		// From the order screen: the copy is made of what the screen shows.
		$this->save_order_form( $id, true );
		$this->refuse_used_form( $id, true );

		$copy = Orders::duplicate( $id );

		if ( ! $copy ) {
			$this->back( array( 'view' => 'orders' ), 'error' );
		}

		$this->keep_order_form( $id );

		// Land on the copy, not the original — the merchant duplicated it in
		// order to edit it.
		$this->back(
			array(
				'view' => 'order',
				'id'   => $copy,
			),
			'order_duplicated'
		);
	}

	/* --------------------------------------------------------------------- *
	 * CSV import
	 *
	 * Three POSTs, one nonce each: upload (parse + stash, write nothing),
	 * remap (re-check the same stash under a different column mapping) and
	 * commit (apply exactly what the preview showed). Nothing the merchant has
	 * not seen ever reaches a product.
	 * --------------------------------------------------------------------- */

	public function import_upload(): void {
		check_admin_referer( $this->core->nonce_action( 'import_upload' ) );
		$this->require_cap();

		// $_FILES is populated by PHP, not by the request body, but each field is
		// still narrowed to what it is allowed to be. is_uploaded_file() below is
		// the guard that actually matters: it is what stops an arbitrary server
		// path being handed to the parser.
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified at the top of this handler.
		// tmp_name is sanitized but deliberately NOT unslashed: WordPress slashes
		// $_GET/$_POST/$_COOKIE/$_SERVER and never $_FILES, so wp_unslash() here
		// would only strip the backslashes out of a Windows temp path and the file
		// would never be found.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- see above; is_uploaded_file() below is the guard that matters.
		$tmp  = isset( $_FILES['file']['tmp_name'] ) ? sanitize_text_field( $_FILES['file']['tmp_name'] ) : '';
		$name = isset( $_FILES['file']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['file']['name'] ) ) : '';
		$size = isset( $_FILES['file']['size'] ) ? (int) $_FILES['file']['size'] : 0;
		$err  = isset( $_FILES['file']['error'] ) ? (int) $_FILES['file']['error'] : UPLOAD_ERR_NO_FILE;
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( UPLOAD_ERR_OK !== $err || '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			$this->back( array( 'view' => 'import' ), UPLOAD_ERR_INI_SIZE === $err ? 'import_too_big' : 'import_no_file' );
		}

		// An upload bigger than the row cap could ever need is refused before it
		// is parsed rather than after it has exhausted memory.
		if ( $size > self::IMPORT_MAX_BYTES ) {
			$this->back( array( 'view' => 'import' ), 'import_too_big' );
		}

		// Extension AND sniffed type, because a .csv that is really a zip is the
		// classic way an upload field becomes an exploit.
		$check = wp_check_filetype_and_ext( $tmp, $name, array( 'csv' => 'text/csv' ) );
		$ext   = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );

		if ( 'csv' !== $ext && 'txt' !== $ext && 'csv' !== $check['ext'] ) {
			$this->back( array( 'view' => 'import' ), 'import_not_csv' );
		}

		$parsed = Import::parse_file( $tmp );

		if ( '' !== $parsed['error'] || ! $parsed['rows'] ) {
			$this->back( array( 'view' => 'import' ), 'import_unreadable' );
		}

		$stashed = $this->stash_import(
			array(
				'name'             => $name,
				'at'               => time(),
				'header'           => $parsed['header'],
				'rows'             => $parsed['rows'],
				'truncated'        => $parsed['truncated'],
				'map'              => Import::guess_map( $parsed['header'] ),
				// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified at the top of this handler.
				'create_suppliers' => ! empty( $_POST['create_suppliers'] ),
				'format'           => Import::sanitize_format( isset( $_POST['number_format'] ) ? sanitize_key( wp_unslash( $_POST['number_format'] ) ) : '' ),
				// phpcs:enable WordPress.Security.NonceVerification.Missing
			)
		);

		$this->back( array( 'view' => 'import' ), $stashed ? 'import_ready' : 'import_too_big' );
	}

	/**
	 * The preview step: re-check under a different mapping, or commit.
	 *
	 * ONE handler because the screen is ONE form. Splitting it meant the column
	 * and number-format selects lived in the "re-check" form while the Import
	 * button lived in another, so changing a select and pressing Import silently
	 * imported under the OLD mapping — the merchant approved one preview and got
	 * a different write. Same lesson as the order screen: one form, named submits.
	 *
	 * The commit runs a bounded SLICE per request and redirects back to continue.
	 * Five thousand product saves do not fit in one admin-post request on shared
	 * hosting, and a half-finished import that reports nothing is the worst
	 * possible outcome for a file that changes prices.
	 */
	public function import_step(): void {
		check_admin_referer( $this->core->nonce_action( 'import_step' ) );
		$this->require_cap();

		$stash = get_transient( $this->import_key() );

		if ( ! is_array( $stash ) || empty( $stash['rows'] ) ) {
			$this->back( array( 'view' => 'import' ), 'import_expired' );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$raw_map = isset( $_POST['map'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['map'] ) ) : array();
		$format  = isset( $_POST['number_format'] ) ? sanitize_key( wp_unslash( $_POST['number_format'] ) ) : '';
		$step    = isset( $_POST['pdwc_import'] ) ? sanitize_key( wp_unslash( $_POST['pdwc_import'] ) ) : 'recheck';
		$posted  = isset( $_POST['map'] ) || isset( $_POST['number_format'] );
		$create  = ! empty( $_POST['create_suppliers'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		// The continuation form carries no mapping controls, so it must not wipe
		// the mapping the merchant approved.
		if ( $posted ) {
			$stash['map']              = Import::sanitize_map( array_map( 'intval', $raw_map ), count( (array) $stash['header'] ) );
			$stash['create_suppliers'] = $create;
			$stash['format']           = Import::sanitize_format( $format );
		}

		if ( 'commit' !== $step ) {
			unset( $stash['committing'], $stash['offset'], $stash['counts'] );
			$this->stash_import( $stash );

			$this->back( array( 'view' => 'import' ), 'import_ready' );
		}

		// A file cannot be imported without the column that identifies each row.
		if ( -1 === $stash['map']['match'] ) {
			$this->stash_import( $stash );

			$this->back( array( 'view' => 'import' ), 'import_no_match_column' );
		}

		$counts = Import::commit(
			(array) $stash['rows'],
			$stash['map'],
			! empty( $stash['create_suppliers'] ),
			(string) $stash['format'],
			(int) ( $stash['offset'] ?? 0 ),
			(array) ( $stash['counts'] ?? array() )
		);

		if ( empty( $counts['done'] ) ) {
			$stash['committing'] = true;
			$stash['offset']     = (int) $counts['offset'];
			$stash['counts']     = $counts;

			$this->stash_import( $stash );

			$this->back( array( 'view' => 'import' ), 'import_running' );
		}

		delete_transient( $this->import_key() );

		// The result rides a transient, like the bulk notice, so the numbers can
		// be reported without putting anything from the file in a URL.
		set_transient( $this->core->id( 'import_result_' ) . get_current_user_id(), $counts, MINUTE_IN_SECONDS );

		$this->back( array( 'view' => 'import' ), 'import_done' );
	}

	public function import_cancel(): void {
		check_admin_referer( $this->core->nonce_action( 'import_cancel' ) );
		$this->require_cap();

		delete_transient( $this->import_key() );

		$this->back( array( 'view' => 'import' ), 'import_discarded' );
	}

	/**
	 * Hand the merchant their own records back, as CSV.
	 *
	 * Free on purpose — see the class docblock on Data\Export. This streams and
	 * exits, so it must not be reachable without the same capability every other
	 * handler demands.
	 */
	public function export_records(): void {
		check_admin_referer( $this->core->nonce_action( 'export_records' ) );
		$this->require_cap();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		$set = isset( $_POST['set'] ) ? sanitize_key( wp_unslash( $_POST['set'] ) ) : '';

		Export::stream( Export::sanitize_set( $set ) );
	}

	/** Where a parsed-but-uncommitted file waits, per user. */
	private function import_key(): string {
		return $this->core->id( 'import_' ) . get_current_user_id();
	}

	/**
	 * Park a parsed file for the preview step. An hour is longer than anyone
	 * stares at it.
	 *
	 * The write is read back before it is trusted: a persistent object cache
	 * (memcached caps items at 1 MB by default) can accept a large transient and
	 * keep nothing, which would otherwise surface as "that file is no longer
	 * waiting" with no explanation on the very files most worth importing.
	 */
	private function stash_import( array $stash ): bool {
		set_transient( $this->import_key(), $stash, HOUR_IN_SECONDS );

		$back = get_transient( $this->import_key() );

		return is_array( $back ) && count( (array) ( $back['rows'] ?? array() ) ) === count( (array) ( $stash['rows'] ?? array() ) );
	}

	/* --------------------------------------------------------------------- *
	 * Planning grid
	 * --------------------------------------------------------------------- */

	public function save_planning(): void {
		check_admin_referer( $this->core->nonce_action( 'save_planning' ) );
		$this->require_cap();

		if ( self::form_cut() ) {
			$this->back( array( 'view' => 'planning' ), 'form_cut' );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$ticked = isset( $_POST['rows'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['rows'] ) ) : array();
		$ticked = array_filter( $ticked );

		$bulk_point = isset( $_POST['bulk_reorder_point'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['bulk_reorder_point'] ) ) ) : '';
		$bulk_moq   = isset( $_POST['bulk_min_order_qty'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['bulk_min_order_qty'] ) ) ) : '';
		$bulk_sup   = isset( $_POST['bulk_supplier_id'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['bulk_supplier_id'] ) ) ) : '';

		$points    = isset( $_POST['reorder_point'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['reorder_point'] ) ) : array();
		$moqs      = isset( $_POST['min_order_qty'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['min_order_qty'] ) ) : array();
		$suppliers = isset( $_POST['supplier_id'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['supplier_id'] ) ) : array();
		$skus      = isset( $_POST['supplier_sku'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['supplier_sku'] ) ) : array();
		$costs     = isset( $_POST['cost'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['cost'] ) ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		// Only ids that were actually rendered on this page may be written. The
		// row inputs define that set — a posted id from anywhere else is ignored.
		$page_ids = array_map( 'absint', array_keys( $points ) );
		$page_ids = array_values( array_filter( $page_ids ) );

		$touched = 0;
		// Values that were not a number of zero or more: each keeps what it had,
		// and the notice says so instead of reporting a plain "saved".
		$rejected = 0;
		$problem  = '';

		foreach ( $page_ids as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}

			$is_ticked = in_array( $id, $ticked, true );
			$changed   = false;

			// Bulk values win, but only for ticked rows and only where a bulk box
			// was actually filled in — an empty box means "leave this alone".
			$point = ( $is_ticked && '' !== $bulk_point ) ? $bulk_point : ( isset( $points[ $id ] ) ? sanitize_text_field( (string) $points[ $id ] ) : null );
			$moq   = ( $is_ticked && '' !== $bulk_moq ) ? $bulk_moq : ( isset( $moqs[ $id ] ) ? sanitize_text_field( (string) $moqs[ $id ] ) : null );

			$changed = $this->write_number_meta( $id, Fields::META_REORDER, $point, $rejected, $problem ) || $changed;
			$changed = $this->write_number_meta( $id, Fields::META_MIN_ORDER, $moq, $rejected, $problem ) || $changed;

			$supplier = ( $is_ticked && '' !== $bulk_sup )
				? absint( $bulk_sup )
				: ( isset( $suppliers[ $id ] ) ? absint( $suppliers[ $id ] ) : null );

			if ( null !== $supplier ) {
				if ( $supplier && ! Suppliers::exists_any( $supplier ) ) {
					$supplier = 0;
				}
				$sku = isset( $skus[ $id ] ) ? sanitize_text_field( (string) $skus[ $id ] ) : '';

				// Only write when it actually differs -- the same rule the cost
				// branch below follows, and for the same reason. This used to set
				// $changed unconditionally, and since PlanningScreen renders the
				// supplier <select> on EVERY row, every row posted a value and
				// every row counted as changed. So "N products updated" was the
				// page's row count on every save ("44 products updated." after a
				// save that touched nothing, measured on the test shop), and the
				// warning planning_notice() carries for the commonest mistake --
				// a bulk box filled with no rows ticked -- could never fire,
				// because $touched < 1 was unreachable on a non-empty page.
				//
				// It also stopped link_product() rewriting two meta rows per
				// product per save: fifty no-op writes is exactly what the cost
				// branch says it is avoiding.
				if ( Suppliers::for_product( $id ) !== $supplier || Suppliers::sku_for_product( $id ) !== $sku ) {
					Suppliers::link_product( $id, $supplier, $sku );
					$changed = true;
				}
			}

			if ( isset( $costs[ $id ] ) ) {
				$raw  = trim( sanitize_text_field( (string) $costs[ $id ] ) );
				$next = ( '' === $raw ) ? null : Number::non_negative( $raw );
				$now  = \ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem\Cost::get( $product );
				// Typed, but not a cost: the product keeps the cost it has. Read
				// as "cleared" it would delete it; cast, it would become zero.
				$bad = ( '' !== $raw && null === $next );
				if ( $bad ) {
					++$rejected;
					$problem = Number::problem( $raw, $problem );
				}

				// Only write when it actually differs: every Cost::set fires the
				// ecosystem hook, and fifty no-op writes per save would be noise
				// other plugins have to filter out.
				if ( ! $bad && ( ( null === $next ) !== ( null === $now ) || ( null !== $next && abs( $next - (float) $now ) > 0.0001 ) ) ) {
					\ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem\Cost::set(
						$product,
						$next,
						array(
							'source' => $this->core->slug(),
							'reason' => 'planning_grid',
							'ref'    => $id,
						)
					);
					$changed = true;
				}
			}

			if ( $changed ) {
				++$touched;
			}
		}

		set_transient( $this->core->id( 'planning_saved_' ) . get_current_user_id(), $touched, MINUTE_IN_SECONDS );
		if ( $rejected > 0 ) {
			set_transient( $this->core->id( 'planning_rejected_' ) . get_current_user_id(), $rejected, MINUTE_IN_SECONDS );
			set_transient( $this->core->id( 'planning_problem_' ) . get_current_user_id(), $problem, MINUTE_IN_SECONDS );
		}

		// Both dashboard caches are derived from exactly the fields this screen
		// writes. The importer already flushed the reorder count after the same
		// write; the grid never did, so a merchant who set fifty reorder points
		// here went back to a dashboard still counting them as unset.
		if ( $touched > 0 ) {
			Reorder::flush_count();
			Insights::flush_gaps();
		}

		$this->back( array( 'view' => 'planning' ), 'planning_saved' );
	}

	/**
	 * Write a numeric meta value, or delete it when the field was cleared.
	 *
	 * @param string|null $value    Null means the field was not posted at all.
	 * @param int         $rejected Counts a value that is not a number of zero
	 *                              or more; the meta then keeps what it had.
	 * @param string      $problem  Why, as Number::problem() has it.
	 * @return bool Whether anything changed.
	 */
	private function write_number_meta( int $id, string $key, ?string $value, int &$rejected, string &$problem ): bool {
		if ( null === $value ) {
			return false;
		}

		$current = (string) get_post_meta( $id, $key, true );
		$value   = trim( $value );

		if ( '' === $value ) {
			if ( '' === $current ) {
				return false;
			}
			delete_post_meta( $id, $key );
			return true;
		}

		$next = Number::from_input( $value );

		if ( null !== $next && '' !== $current && abs( (float) $current - $next ) < 0.0001 ) {
			return false;
		}

		// An order quantity becomes a line's quantity, so it is one of the shop's
		// own; a reorder point is only compared with the stock.
		if ( Fields::META_MIN_ORDER === $key ) {
			$next = Number::quantity( $value );
		}

		if ( null === $next ) {
			++$rejected;
			$problem = Number::problem( $value, $problem );
			return false;
		}

		update_post_meta( $id, $key, $next );
		return true;
	}

	/* --------------------------------------------------------------------- *
	 * Undoing a receipt
	 * --------------------------------------------------------------------- */

	public function reverse_receipt(): void {
		check_admin_referer( $this->core->nonce_action( 'reverse_receipt' ) );
		$this->require_cap();

		$receipt_id = isset( $_POST['receipt_id'] ) ? absint( wp_unslash( $_POST['receipt_id'] ) ) : 0;
		$order_id   = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;

		// The order is the RECEIPT's, not whatever was posted next to it: the
		// permission filter below may decide per order, and a request naming
		// another order must not borrow that order's answer.
		$owner = Receiver::order_of( $receipt_id );
		if ( $owner > 0 ) {
			$order_id = $owner;
		}

		// Undoing moves real stock, so it answers to the same setting receiving does.
		if ( ! self::can_reverse( $this->core, $receipt_id, $order_id ) ) {
			/**
			 * Fires when an undo request is refused, before the user is sent back
			 * to the list with a notice.
			 *
			 * The history offers no undo to someone who may not undo, so a request
			 * that gets here was typed, replayed or left over from before a
			 * setting changed. A host that answers such a request its own way (a
			 * 403, an entry in its audit log) does so here; when the callback
			 * returns, the notice follows as usual.
			 *
			 * @param int $receipt_id The receipt.
			 * @param int $order_id   Its purchase order (the receipt's own).
			 */
			do_action( 'purchasedesk_reverse_receipt_refused', $receipt_id, $order_id );

			$this->back( array( 'view' => 'orders' ), 'cannot_receive' );
		}

		// The history sits under the order form: what was typed there is saved first.
		$this->save_order_form( isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0 );

		// A host that reverses on a screen of its own (see undo_url()) gets every
		// request - a stale form or a bookmark included - sent there, so its
		// screen cannot be walked around.
		$url = self::undo_url( $order_id, $receipt_id );
		if ( '' !== $url ) {
			wp_safe_redirect( $url );
			exit;
		}

		$result = Receiver::reverse_receipt( $receipt_id );

		if ( is_wp_error( $result ) ) {
			$notice = 'pdwc_no_product' === $result->get_error_code() ? 'receipt_no_product' : $this->notice_for( $result->get_error_code() );
		} else {
			$notice = empty( $result['cost_restored'] ) ? 'receipt_reversed' : 'receipt_reversed_cost';
		}

		$this->back_to_order( $order_id, $notice );
	}

	/**
	 * May the current user undo this receipt?
	 *
	 * One answer for the button and for the request it sends, so a screen can
	 * never offer what the handler refuses.
	 */
	public static function can_reverse( Core $core, int $receipt_id, int $order_id ): bool {
		/**
		 * Whether the current user may undo a receipt.
		 *
		 * @param bool $allowed    The "who can receive stock" setting's answer.
		 * @param int  $receipt_id The receipt.
		 * @param int  $order_id   Its purchase order.
		 */
		return (bool) apply_filters( 'purchasedesk_can_reverse_receipt', ( new Settings( $core ) )->can_receive(), $receipt_id, $order_id );
	}

	/**
	 * Where a receipt is undone, when that is not this plugin's own button.
	 *
	 * Empty by default. A host with its own reversal screen returns that
	 * screen's URL; the history then links to it instead of posting the undo.
	 */
	public static function undo_url( int $order_id, int $receipt_id ): string {
		/**
		 * The URL of a screen that undoes this receipt, or '' to undo it here.
		 *
		 * @param string $url        Empty by default.
		 * @param int    $order_id   The purchase order.
		 * @param int    $receipt_id The receipt.
		 */
		return (string) apply_filters( 'purchasedesk_receipt_undo_url', '', $order_id, $receipt_id );
	}

	/* --------------------------------------------------------------------- *
	 * Sending the order
	 * --------------------------------------------------------------------- */

	public function send_order(): void {
		check_admin_referer( $this->core->nonce_action( 'send_order' ) );
		$this->require_cap();

		$order_id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		$typed_to = isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : '';
		$message  = isset( $_POST['message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['message'] ) ) : '';

		$this->refuse_used_form( $order_id );

		// The supplier gets what the screen shows, not what was saved before it.
		$this->save_order_form( $order_id, true );

		// An address nobody touched is the supplier's own - of the supplier just
		// saved, who may be another than the one the box was filled in for.
		// One that was typed over is used as typed, or refused: emptied or
		// mistyped, it does not turn into the supplier's own.
		$to = '';
		if ( $this->form_changed( 'to', $typed_to ) && ( '' !== $typed_to || isset( $_POST['drawn'] ) ) ) {
			$to = sanitize_email( $typed_to );
			if ( ! is_email( $to ) ) {
				$this->back_to_order( $order_id, '' === $typed_to ? 'mail_no_address' : 'mail_bad_address' );
			}
		}

		$this->refuse_used_form( $order_id, true );

		$result = OrderMail::send( $order_id, $to, $message );

		if ( is_wp_error( $result ) ) {
			$codes = array(
				'pdwc_no_email'    => 'mail_no_address',
				'pdwc_no_lines'    => 'mail_no_lines',
				'pdwc_mail_failed' => 'mail_failed',
				'pdwc_cancelled'   => 'mail_cancelled',
			);

			$this->back_to_order( $order_id, $codes[ $result->get_error_code() ] ?? 'error' );
		}

		// Sending is the moment a draft becomes a real commitment, so move it on
		// rather than making the buyer remember a second step.
		$order = Orders::get( $order_id );
		if ( $order && Orders::STATUS_DRAFT === $order->status ) {
			Orders::update( $order_id, array( 'status' => Orders::STATUS_ORDERED ) );
		}

		$this->back_to_order( $order_id, 'mail_sent', array( 'to', 'message' ) );
	}

	/* --------------------------------------------------------------------- *
	 * Reorder snooze
	 * --------------------------------------------------------------------- */

	public function snooze(): void {
		check_admin_referer( $this->core->nonce_action( 'snooze' ) );
		$this->require_cap();

		$product_id = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;
		$mode       = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'on';

		if ( $product_id ) {
			if ( 'off' === $mode ) {
				Reorder::unsnooze( $product_id );
			} else {
				Reorder::snooze( $product_id, 14 );
			}
		}

		$this->back(
			array( 'view' => 'reorder' ),
			'off' === $mode ? 'unsnoozed' : 'snoozed'
		);
	}

	/**
	 * One row of the reorder list onto its supplier's draft order.
	 *
	 * The newest draft of that supplier takes it, or a new one is started. The
	 * quantity is worked out again here: the page may have been open for an hour,
	 * and the row may have been ordered since.
	 */
	public function reorder_add(): void {
		check_admin_referer( $this->core->nonce_action( 'reorder_add' ) );
		$this->require_cap();

		$product_id = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;

		// One at a time: two presses together both found nothing on a draft yet, and
		// drafted the shortage twice.
		if ( ! Receiver::acquire( 0, 20 ) ) {
			$this->back( array( 'view' => 'reorder' ), 'error' );
		}

		try {
			list( $args, $notice ) = $this->reorder_add_now( $product_id );
		} finally {
			Receiver::release( 0 );
		}

		$this->back( $args, $notice );
	}

	/**
	 * reorder_add(), under its lock. Returns instead of redirecting: back() ends
	 * the request, and the lock would stay behind.
	 *
	 * @return array{0: array, 1: string} Where to go, and what to say there.
	 */
	private function reorder_add_now( int $product_id ): array {
		$row = null;
		foreach ( Reorder::due( true ) as $candidate ) {
			if ( $candidate['product_id'] === $product_id ) {
				$row = $candidate;
				break;
			}
		}

		$qty = $row ? Reorder::uncovered( $row ) : 0.0;
		if ( $qty <= 0 ) {
			return array( array( 'view' => 'reorder' ), 'reorder_covered' );
		}

		// A variable product that holds the stock for all its options: which option
		// to buy is the buyer's choice, and a line for the product is refused.
		$product = wc_get_product( $product_id );
		if ( $product instanceof \WC_Product && $product->is_type( 'variable' ) ) {
			return array( array( 'view' => 'reorder' ), 'pick_variation' );
		}

		$order_id = Orders::newest_draft( $row['supplier_id'] );
		if ( ! $order_id ) {
			$order_id = Orders::create( array( 'supplier_id' => $row['supplier_id'] ) );
		}

		$cost    = $product instanceof \WC_Product ? Orders::supplier_price( $product ) : null;
		$line_id = $order_id ? Orders::add_line(
			$order_id,
			array(
				'product_id'  => $product_id,
				'qty_ordered' => $qty,
				'unit_cost'   => null === $cost ? 0 : $cost,
			)
		) : 0;

		if ( ! $line_id ) {
			return array( array( 'view' => 'reorder' ), 'error' );
		}

		return array(
			array(
				'view' => 'order',
				'id'   => $order_id,
			),
			'line_added',
		);
	}

	/* --------------------------------------------------------------------- *
	 * Settings
	 * --------------------------------------------------------------------- */

	public function save_settings(): void {
		check_admin_referer( $this->core->nonce_action( 'save_settings' ) );
		$this->require_cap();

		// Read only the keys the settings screen owns, one at a time, each cleaned
		// at the read site with a core sanitizer. The payload is flat — six scalars
		// — so there is nothing here a recursive helper would earn, and a helper
		// the WPCS scanner cannot see through reads as unsanitized no matter how
		// carefully it is written. The key list is DERIVED from the defaults so a
		// seventh setting cannot be added to the screen and silently never save.
		// sanitize_text_field() returns '' for an array, so posting `po_pad[]`
		// yields a value save() then narrows to the default rather than a warning.
		$raw = array();
		foreach ( array_keys( Settings::defaults() ) as $key ) {
			if ( isset( $_POST[ $key ] ) ) {
				// The buyer block is several lines; sanitize_text_field() would
				// join them into one before save() could keep them apart.
				$raw[ $key ] = 'po_buyer' === $key
					? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) )
					: sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
			}
		}

		// Every value is still validated there: ranges clamped, choices checked
		// against the list that produced them, capabilities against the ones this
		// site actually offers.
		$all_kept = ( new Settings( $this->core ) )->save( $raw );

		$this->back( array( 'view' => 'settings' ), $all_kept ? 'settings_saved' : 'settings_saved_number' );
	}

	/**
	 * Where the per-line receiving report is parked between the POST and the
	 * redirect. Per user AND per order: two people receiving different orders at
	 * the same moment must not read each other's failures.
	 */
	public function receive_report_key( int $order_id ): string {
		return $this->core->id( 'receive_report_' ) . get_current_user_id() . '_' . $order_id;
	}

	/** Map an engine error code onto a notice key the screens know. */
	private function notice_for( string $code ): string {
		$known = array(
			'pdwc_negative'         => 'adjust_negative',
			'pdwc_busy'             => 'busy',
			'pdwc_variable'         => 'pick_variation',
			'pdwc_no_product'       => 'product_not_found',
			'pdwc_bad_qty'          => 'adjust_zero',
			'pdwc_direction'        => 'adjust_direction',
			'pdwc_not_recorded'     => 'error',
			'pdwc_no_receipt'       => 'no_receipt',
			'pdwc_already_reversed' => 'already_reversed',
			'pdwc_receipt_undone'   => 'receipt_already_undone',
			// Receiver writes a precise, translated message for these; without a
			// mapping it was thrown away and replaced with "That did not work."
			'pdwc_no_line'          => 'no_receipt_line',
			'pdwc_no_order'         => 'no_receipt_order',
		);

		return $known[ $code ] ?? 'error';
	}

	/* --------------------------------------------------------------------- *
	 * Suppliers
	 * --------------------------------------------------------------------- */

	public function save_supplier(): void {
		check_admin_referer( $this->core->nonce_action( 'save_supplier' ) );
		$this->require_cap();

		$id     = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		$name   = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$fields = array();

		foreach ( array_keys( Suppliers::FIELDS ) as $key ) {
			if ( isset( $_POST[ $key ] ) ) {
				// Suppliers::save_fields runs the per-field sanitizer; unslash here.
				$fields[ $key ] = sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) );
			}
		}

		if ( '' === $name ) {
			// Everything else typed is put back in the form.
			set_transient( $this->core->id( 'supplier_form_' ) . get_current_user_id(), array( $id => $fields ), HOUR_IN_SECONDS );
			$this->back(
				array(
					'view' => 'supplier',
					'id'   => $id,
				),
				'name_required'
			);
		}

		// absint() turned "-5" into 5 days and "12abc" into 12, saved without a
		// word. An empty box still clears the lead time; anything that is not a
		// whole number keeps the one the supplier had.
		$notice = 'supplier_saved';
		if ( isset( $fields['_pdwc_lead_days'] ) && '' !== trim( $fields['_pdwc_lead_days'] )
			&& null === Number::whole( $fields['_pdwc_lead_days'] ) ) {
			unset( $fields['_pdwc_lead_days'] );
			$notice = 'supplier_saved_lead';
		}

		if ( $id ) {
			Suppliers::update( $id, $name, $fields );
		} else {
			$id = Suppliers::create( $name, $fields );
		}

		if ( 'supplier_saved' === $notice && count( Suppliers::all( array( 'title' => $name ) ) ) > 1 ) {
			$notice = 'supplier_saved_twin';
		}

		$this->back(
			array(
				'view' => 'supplier',
				'id'   => $id,
			),
			$notice
		);
	}

	public function delete_supplier(): void {
		check_admin_referer( $this->core->nonce_action( 'delete_supplier' ) );
		$this->require_cap();

		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		Suppliers::delete( $id );

		$this->back( array( 'view' => 'suppliers' ), 'supplier_deleted' );
	}

	/* --------------------------------------------------------------------- *
	 * Orders
	 * --------------------------------------------------------------------- */

	public function create_order(): void {
		check_admin_referer( $this->core->nonce_action( 'create_order' ) );
		$this->require_cap();

		$supplier = isset( $_POST['supplier_id'] ) ? absint( wp_unslash( $_POST['supplier_id'] ) ) : 0;

		// Honour "New orders start as". The setting rendered a draft/ordered
		// choice and nothing read it, so picking Ordered produced a draft
		// forever — the same class of lie as the receive_cap and update_cost
		// checkboxes that were wired earlier.
		$id = Orders::create(
			array(
				'supplier_id' => $supplier,
				'status'      => (string) ( new Settings( $this->core ) )->get( 'default_status' ),
			)
		);

		$this->back(
			array(
				'view' => 'order',
				'id'   => $id,
			),
			$id ? 'order_created' : 'error'
		);
	}

	public function save_order(): void {
		check_admin_referer( $this->core->nonce_action( 'save_order' ) );
		$this->require_cap();

		$id   = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		$next = isset( $_GET['next'] ) ? sanitize_key( wp_unslash( $_GET['next'] ) ) : '';

		$this->save_order_form( $id, '' !== $next );

		// Status is otherwise derived from the lines; recalc keeps the two honest.
		Orders::recalc( $id );

		// A button that opens another view of this order, once it is saved.
		if ( '' !== $next ) {
			$this->back(
				array(
					'view' => $next,
					'id'   => $id,
				),
				'order_saved'
			);
		}

		$this->back_to_order( $id, 'order_saved' );
	}

	public function delete_order(): void {
		check_admin_referer( $this->core->nonce_action( 'delete_order' ) );
		$this->require_cap();

		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		Orders::delete( $id );

		$this->back( array( 'view' => 'orders' ), 'order_deleted' );
	}

	/* --------------------------------------------------------------------- *
	 * Lines
	 * --------------------------------------------------------------------- */

	public function add_line(): void {
		check_admin_referer( $this->core->nonce_action( 'add_line' ) );
		$this->require_cap();

		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		$this->refuse_used_form( $order_id );

		$search = self::drawn_text( 'product' );
		// 'qty' is the lines' own field on the order screen; alone, it is this one.
		$typed = isset( $_POST['add_qty'] )
			? self::drawn_text( 'add_qty' )
			: ( isset( $_POST['qty'] ) ? sanitize_text_field( wp_unslash( $_POST['qty'] ) ) : '1' );
		$qty   = Number::quantity( $typed );

		$this->save_order_form( $order_id );

		if ( null === $qty ) {
			$this->back_to_order( $order_id, Number::problem( $typed, 'qty_invalid' ) );
		}

		// The picker fills the hidden id. When it did not — JavaScript off, or the
		// buyer simply typed a name and hit Add — resolve the text instead of
		// refusing, which is what made this fail on every ordinary use.
		$product_id = absint( self::drawn_text( 'product_id' ) );

		if ( ! $product_id ) {
			$resolved   = Catalog::resolve( $search );
			$product_id = $resolved['id'];

			if ( ! $product_id ) {
				$this->back_to_order( $order_id, 'ambiguous' === $resolved['reason'] ? 'product_ambiguous' : 'product_not_found' );
			}
		}

		$product = wc_get_product( $product_id );

		// A variable PARENT holds no stock of its own, so Orders::add_line()
		// refuses it and returns 0. The picker cannot offer one -- Catalog::row()
		// drops it -- but Catalog::resolve() still reaches one when the parent's
		// OWN sku is an exact hit, which is what a buyer types when the parent is
		// the thing printed on the shelf label.
		if ( $product instanceof \WC_Product && $product->is_type( 'variable' ) ) {
			$this->back_to_order( $order_id, 'pick_variation' );
		}

		$cost = Orders::supplier_price( $product );

		$this->refuse_used_form( $order_id, true );

		$line_id = Orders::add_line(
			$order_id,
			array(
				'product_id'  => $product_id,
				'qty_ordered' => $qty > 0 ? $qty : 1,
				// Pre-fill from what the store already knows; the buyer can
				// correct it, and the correction is what the receipt records.
				'unit_cost'   => null === $cost ? 0 : $cost,
			)
		);

		// Orders::add_line() returns 0 for every refusal it makes. This handler
		// used to throw that away and redirect with the green "Product added to
		// the order." notice regardless, so a refused line was reported as a
		// success and the buyer went looking for a row that was never written.
		if ( ! $line_id ) {
			$this->back_to_order( $order_id, 'product_not_found' );
		}

		$this->back_to_order( $order_id, 'line_added', array( 'product', 'product_id', 'add_qty' ) );
	}

	/**
	 * The order-lines form: one payload, two buttons.
	 *
	 * Quantities and costs are ALWAYS saved first, then — if the buyer pressed
	 * Receive — the entered quantities are received. That ordering is the point:
	 * a unit cost corrected against the delivery note is saved before the receipt
	 * reads it, so the audit row and the product cost record what was actually
	 * paid rather than what was originally ordered.
	 */
	public function order_lines(): void {
		check_admin_referer( $this->core->nonce_action( 'order_lines' ) );
		$this->require_cap();

		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		$do       = isset( $_POST['pdwc_do'] ) ? sanitize_key( wp_unslash( $_POST['pdwc_do'] ) ) : 'save';

		if ( 'receive' === $do ) {
			$this->refuse_used_form( $order_id );
		}

		$this->save_order_form( $order_id );

		if ( 'receive' !== $do ) {
			$this->back_to_order( $order_id, 'lines_saved' );
		}

		$owned = array_column( Orders::lines( $order_id ), null, 'id' );

		$posted     = self::receive_boxes();
		$quantities = array();

		foreach ( $posted as $line_id => $value ) {
			$line_id = absint( $line_id );
			if ( ! $line_id || ! isset( $owned[ $line_id ] ) || '' === trim( $value ) ) {
				continue;
			}

			$amount = Number::quantity( $value );
			// "12abc" used to receive 12 units into real stock. One unreadable
			// quantity stops the whole receipt: half a delivery booked from a
			// typo is harder to untangle than a form sent back.
			if ( null === $amount ) {
				$this->back_to_order( $order_id, Number::problem( $value, 'qty_invalid' ) );
			}

			if ( $amount > 0 ) {
				$quantities[ $line_id ] = $amount;
			}
		}

		if ( ! $quantities ) {
			$this->back_to_order( $order_id, 'nothing_to_receive' );
		}

		// The "Who can receive stock" setting is enforced HERE, not merely
		// displayed. Editing an order is a different privilege from moving real
		// stock, which is the distinction the setting exists to express.
		if ( ! ( new Settings( $this->core ) )->can_receive() ) {
			$this->back_to_order( $order_id, 'cannot_receive' );
		}

		// What each line showed as already received when the page was drawn. A
		// second post of the same form (a double click, the Back button, a
		// colleague with the same order open) is then refused line by line instead
		// of booking the same boxes again.
		$seen = array();
		foreach ( self::pairs( isset( $_POST['seen'] ) ? sanitize_text_field( wp_unslash( $_POST['seen'] ) ) : '' ) as $line_id => $value ) {
			if ( isset( $quantities[ $line_id ] ) ) {
				$seen[ $line_id ] = $value;
			}
		}

		// More than is outstanding used to be cut down to it under a plain
		// "received". (A line that moved since the page was drawn is refused by
		// the receiver, which says that instead.)
		foreach ( $quantities as $line_id => $amount ) {
			$line = $owned[ $line_id ];
			if ( $amount > Orders::remaining( $line ) + 0.000001 && Orders::remaining( $line ) > 0
				&& ( ! isset( $seen[ $line_id ] ) || abs( $seen[ $line_id ] - (float) $line->qty_received ) < 0.000001 ) ) {
				$this->back_to_order( $order_id, 'receive_too_many' );
			}
		}

		$this->refuse_used_form( $order_id, true );

		$result = Receiver::receive_order( $order_id, $quantities, $seen );

		// The status follows the lines as they are NOW. The save step above
		// recalculated it before the receipt; when the receipt is then refused
		// (the same form posted twice) nothing recalculates after the request
		// that did receive, and the order could keep the earlier status.
		Orders::recalc( $order_id );

		// Which lines failed, and why. Throwing this away left the merchant with
		// "some lines were received, others could not be" and no way to find out
		// which — a vague toast on a partial write is how a store stops trusting
		// the numbers. Held briefly, keyed per user AND order so two people
		// receiving different orders never see each other's message.
		if ( $result['errors'] ) {
			set_transient(
				$this->receive_report_key( $order_id ),
				array(
					'errors'   => $result['errors'],
					'received' => count( $result['received'] ),
					'asked'    => count( $quantities ),
				),
				5 * MINUTE_IN_SECONDS
			);
		}

		// Three outcomes, three notices: all received, some, or none. "Some lines
		// were received" over a post where every line was refused (the same form
		// sent twice) told the merchant stock had moved when none had.
		if ( ! $result['errors'] ) {
			$notice = 'received';
		} elseif ( count( $result['received'] ) > 0 ) {
			$notice = 'received_with_errors';
		} else {
			$notice = 'received_none';
		}

		$this->back_to_order( $order_id, $notice, array( 'receive' ) );
	}

	/**
	 * Read a snapshot a form posted as ONE field: "id:number,id:number".
	 *
	 * What a page showed when it was drawn (received per line, on a draft per
	 * product) travels this way instead of as one input per row, so a long list
	 * stays clear of max_input_vars. Anything that is not an id and a plain
	 * dot-decimal number is left out; a row that is left out is simply not
	 * checked against what the page showed.
	 *
	 * @param string $posted The field, already sanitized as text.
	 * @return array<int, float>
	 */
	public static function pairs( string $posted ): array {
		$out = array();

		foreach ( explode( ',', $posted ) as $pair ) {
			if ( 1 === preg_match( '/^(\d+):(\d+(?:\.\d+)?)$/', trim( $pair ), $m ) ) {
				$out[ (int) $m[1] ] = (float) $m[2];
			}
		}

		return $out;
	}

	public function delete_line(): void {
		check_admin_referer( $this->core->nonce_action( 'delete_line' ) );
		$this->require_cap();

		$line_id  = isset( $_POST['line_id'] ) ? absint( wp_unslash( $_POST['line_id'] ) ) : 0;
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;

		$this->save_order_form( $order_id, false, $line_id );

		// The page warns before a line with arrivals is removed; one that was
		// drawn before they came could not.
		$line = Orders::get_line( $line_id );
		$seen = self::pairs( isset( $_POST['seen'] ) ? sanitize_text_field( wp_unslash( $_POST['seen'] ) ) : '' );
		if ( $line && isset( $seen[ $line_id ] ) && (float) $line->qty_received > $seen[ $line_id ] + 0.000001 ) {
			$this->back_to_order( $order_id, 'line_received' );
		}

		Orders::delete_line( $line_id );

		$this->back_to_order( $order_id, 'line_deleted' );
	}

	/* --------------------------------------------------------------------- *
	 * The order screen
	 *
	 * ONE form with many buttons. Each of them posts the whole screen, so each
	 * saves what was typed before it does its own work: "Add line" threw away a
	 * quantity typed beside it, and "Email this order" sent the supplier the
	 * quantity from before.
	 * --------------------------------------------------------------------- */

	/**
	 * The one-time name of the page that posted, or '' for a form without one.
	 *
	 * Browsers put typed text back into a page reached with Back, by field name -
	 * beside what the server drew just now. "3" in a receive box then stood next to
	 * a snapshot that already counted those three, and they were booked twice. The
	 * boxes a button uses up carry this name in theirs, so nothing is put back.
	 */
	public static function form_token(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- every caller verified its own nonce first.
		return isset( $_POST['pdwc_form'] ) ? sanitize_key( wp_unslash( $_POST['pdwc_form'] ) ) : '';
	}

	/** Did PHP drop the end of the form? It keeps max_input_vars fields and says nothing. */
	public static function form_cut(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- every caller verified its own nonce first.
		return '' !== self::form_token() && ! isset( $_POST['pdwc_end'] );
	}

	/** A text posted under the page's one-time name, or under its plain one. */
	private static function drawn_text( string $field ): string {
		$form = self::form_token();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- every caller verified its own nonce first.
		if ( '' !== $form ) {
			return isset( $_POST[ $field ][ $form ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ][ $form ] ) ) : '';
		}

		return isset( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * The "Receive now" boxes, as posted.
	 *
	 * @return array<int|string, string> line_id => text.
	 */
	private static function receive_boxes(): array {
		$form = self::form_token();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- every caller verified its own nonce first.
		if ( '' !== $form ) {
			return isset( $_POST['receive'][ $form ] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['receive'][ $form ] ) ) : array();
		}

		return isset( $_POST['receive'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['receive'] ) ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/** Has this drawn page received, sent, added, copied or adjusted already? */
	private function form_used(): bool {
		$form = self::form_token();

		return '' !== $form && false !== get_transient( $this->core->id( 'form_' ) . $form );
	}

	/**
	 * Use the drawn page up. One of two presses gets it: what a page did once, the
	 * same page (a double click, a copy the browser kept) does not do again.
	 */
	private function claim_form(): bool {
		$form = self::form_token();
		if ( '' === $form ) {
			return true;
		}

		if ( ! Receiver::acquire( 0, 20 ) ) {
			return false;
		}

		try {
			if ( $this->form_used() ) {
				return false;
			}
			set_transient( $this->core->id( 'form_' ) . $form, 1, DAY_IN_SECONDS );
		} finally {
			Receiver::release( 0 );
		}

		return true;
	}

	/**
	 * Send a used page of an order back. What it holds has been done, so none of it
	 * is offered again.
	 *
	 * @param int  $order_id The order.
	 * @param bool $claim    Use the page up now: the next line of the caller acts.
	 */
	private function refuse_used_form( int $order_id, bool $claim = false ): void {
		if ( $claim ? $this->claim_form() : ! $this->form_used() ) {
			return;
		}

		$this->back(
			array(
				'view' => 'order',
				'id'   => $order_id,
			),
			'form_used'
		);
	}

	/** A field as the screen drew it, short enough to post beside every other. */
	public static function mark( string $value ): string {
		return substr( md5( trim( str_replace( "\r\n", "\n", $value ) ) ), 0, 8 );
	}

	/** Where typed text that is not saved waits for the screen to be drawn again. */
	public function order_form_key( int $order_id ): string {
		return $this->core->id( 'order_form_' ) . get_current_user_id() . '_' . $order_id;
	}

	/**
	 * Was this field changed on the page that posted it?
	 *
	 * Only what was changed is written. A page left open while a colleague worked
	 * on the same order would otherwise put every old value back. A post without
	 * the marks (a host's own form) changes what it posts.
	 */
	private function form_changed( string $key, string $value ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- every caller verified its own nonce first.
		$drawn = isset( $_POST['drawn'] ) ? sanitize_text_field( wp_unslash( $_POST['drawn'] ) ) : '';

		return '' === $drawn || false === strpos( ',' . $drawn . ',', ',' . $key . ':' . self::mark( $value ) . ',' );
	}

	/**
	 * Save what the order screen posted, before what its button asked for. When
	 * something cannot be saved this does not return: the button then does
	 * nothing, and the screen says why with the typed text still in it.
	 *
	 * @param int  $order_id The order.
	 * @param bool $complete The button hands the order over (sends, copies or
	 *                       prints it): a product still in the search box stops it.
	 * @param int  $leaving  A line about to be removed; what it holds is not read.
	 */
	private function save_order_form( int $order_id, bool $complete = false, int $leaving = 0 ): void {
		$order = Orders::get( $order_id );
		if ( ! $order ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- every caller verified its own nonce first.
		$header = array();
		if ( isset( $_POST['supplier_id'] ) ) {
			$header['supplier_id'] = (string) absint( wp_unslash( $_POST['supplier_id'] ) );
		}
		if ( isset( $_POST['status'] ) ) {
			$header['status'] = sanitize_key( wp_unslash( $_POST['status'] ) );
		}
		if ( isset( $_POST['expected_date'] ) ) {
			$header['expected_date'] = sanitize_text_field( wp_unslash( $_POST['expected_date'] ) );
		}
		if ( isset( $_POST['notes'] ) ) {
			$header['notes'] = sanitize_textarea_field( wp_unslash( $_POST['notes'] ) );
		}

		$header = array_filter(
			$header,
			function ( string $value, string $key ): bool {
				return $this->form_changed( $key, $value );
			},
			ARRAY_FILTER_USE_BOTH
		);

		// A form that arrived without its end is not acted on at all; the part that
		// did arrive goes back into the boxes.
		$cut    = self::form_cut();
		$failed = false;
		// What could not be used, to be shown again as it was typed.
		$refused = $cut ? $header : array();
		$problem = $cut ? array( 'form_cut' ) : array();

		if ( $header && ! $cut ) {
			// The dates follow from the status and the supplier together.
			$header += array(
				'supplier_id'   => $order->supplier_id,
				'status'        => $order->status,
				'expected_date' => (string) $order->expected_date,
			);
			$failed  = ! Orders::update( $order_id, $header );
			Orders::recalc( $order_id );
		}

		$qty   = isset( $_POST['qty'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['qty'] ) ) : array();
		$cost  = isset( $_POST['cost'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['cost'] ) ) : array();
		$lines = array_column( Orders::lines( $order_id ), null, 'id' );

		// Typed on a line somebody else removed since: it used to be passed over in
		// silence, under "Order lines saved."
		$gone  = array();
		$names = Orders::gone_lines( $order_id );
		foreach ( array(
			array( __( 'Ordered', 'purchasedesk-for-woocommerce' ), $this->changed_on( 'q', $qty ) ),
			array( __( 'Unit cost', 'purchasedesk-for-woocommerce' ), $this->changed_on( 'c', $cost ) ),
			array( __( 'Receive now', 'purchasedesk-for-woocommerce' ), array_filter( self::receive_boxes(), 'strlen' ) ),
		) as list( $label, $texts ) ) {
			foreach ( array_diff_key( $texts, $lines, array( $leaving => true ) ) as $id => $text ) {
				if ( isset( $_POST['drawn'] ) ) {
					$gone[ $id ][] = $label . ': ' . $text;
				}
			}
		}
		foreach ( $gone as $id => $texts ) {
			$refused['gone'][] = ( $names[ $id ] ?? '#' . $id ) . ' (' . implode( ', ', $texts ) . ')';
			$problem[]         = 'line_gone';
		}

		// Only lines of THIS order: a posted id from elsewhere is not looked at.
		foreach ( $lines as $line ) {
			$id     = (int) $line->id;
			$fields = array();
			if ( $id === $leaving ) {
				continue;
			}

			if ( $cut ) {
				foreach ( array(
					'qty'  => $this->changed_on( 'q', $qty ),
					'cost' => $this->changed_on( 'c', $cost ),
				) as $field => $texts ) {
					if ( isset( $texts[ $id ] ) ) {
						$refused[ $field ][ $id ] = $texts[ $id ];
					}
				}
				continue;
			}

			// "-5" used to be saved as an ordered quantity and "12abc" as 12: the
			// line keeps the quantity it had.
			if ( isset( $qty[ $id ] ) && $this->form_changed( 'q' . $id, $qty[ $id ] ) ) {
				$fields['qty_ordered'] = Number::quantity( $qty[ $id ] );
				if ( null === $fields['qty_ordered'] ) {
					$refused['qty'][ $id ] = $qty[ $id ];
					$problem[]             = Number::problem( $qty[ $id ], 'qty_invalid' );
				}
			}

			// An empty cost keeps the one recorded. "abc" or "-5" used to be saved
			// as a cost of 0, received at, and written to the product.
			if ( isset( $cost[ $id ] ) && '' !== trim( $cost[ $id ] ) && $this->form_changed( 'c' . $id, $cost[ $id ] ) ) {
				$fields['unit_cost'] = Number::non_negative( $cost[ $id ] );
				if ( null === $fields['unit_cost'] ) {
					$refused['cost'][ $id ] = $cost[ $id ];
					$problem[]              = Number::problem( $cost[ $id ], 'cost_invalid' );
				}
			}

			$fields = array_filter( $fields, 'is_float' );
			if ( $fields && ! Orders::update_line( $id, $fields ) ) {
				$failed = true;
			}
		}

		// Freight, duty and other costs: saved before a receipt reads them. An
		// empty field means "none".
		if ( isset( $_POST['extra_cost'] ) && Orders::landed_enabled() ) {
			$typed = trim( sanitize_text_field( wp_unslash( $_POST['extra_cost'] ) ) );
			$extra = '' === $typed ? 0.0 : Number::non_negative( $typed );

			if ( ! $this->form_changed( 'extra', $typed ) ) {
				$extra = (float) $order->extra_cost;
			}

			if ( $cut ) {
				$refused['extra_cost'] = $typed;
			} elseif ( null === $extra ) {
				$refused['extra_cost'] = $typed;
				$problem[]             = Number::problem( $typed, 'extra_invalid' );
			} elseif ( abs( $extra - (float) ( $order->extra_cost ?? 0 ) ) > 0.000001 && ! Orders::update( $order_id, array( 'extra_cost' => $extra ) ) ) {
				$failed = true;
			}
		}

		if ( $complete && isset( $_POST['drawn'] ) && '' !== trim( self::drawn_text( 'product' ) ) ) {
			$problem[] = 'line_pending';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( $failed || $problem ) {
			$this->keep_order_form( $order_id, array(), $refused + array( 'stopped' => true ) );
			$this->back(
				array(
					'view' => 'order',
					'id'   => $order_id,
				),
				$failed ? 'error' : $problem[0]
			);
		}
	}

	/**
	 * The texts of one line column that were changed on the page.
	 *
	 * @param string                    $column 'q' or 'c', as in the marks.
	 * @param array<int|string, string> $texts  line_id => text.
	 * @return array<int|string, string>
	 */
	private function changed_on( string $column, array $texts ): array {
		return array_filter(
			$texts,
			function ( string $text, $id ) use ( $column ): bool {
				return '' !== trim( $text ) && $this->form_changed( $column . $id, $text );
			},
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * Hold the typed text that has not been used yet - a product being added,
	 * boxes being counted in, a message to the supplier - for the next time the
	 * order is drawn.
	 *
	 * @param int      $order_id The order.
	 * @param string[] $done     Fields the button has used.
	 * @param array    $keep     Refused text to show again.
	 */
	private function keep_order_form( int $order_id, array $done = array(), array $keep = array() ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- every caller verified its own nonce first.
		if ( ! isset( $_POST['drawn'] ) ) {
			return;
		}

		$typed = array(
			'product'    => self::drawn_text( 'product' ),
			'product_id' => (string) absint( self::drawn_text( 'product_id' ) ),
			'add_qty'    => self::drawn_text( 'add_qty' ),
			'to'         => isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : '',
			'message'    => isset( $_POST['message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['message'] ) ) : '',
			'receive'    => array_filter( self::receive_boxes(), 'strlen' ),
		);
		// An emptied address is an answer too: it comes back empty.
		if ( isset( $_POST['to'] ) && ! in_array( 'to', $done, true ) && $this->form_changed( 'to', $typed['to'] ) ) {
			$keep['to'] = $typed['to'];
		}
		unset( $typed['to'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$keep += array_filter( array_diff_key( $typed, array_flip( $done ) ) );

		if ( $keep ) {
			set_transient( $this->order_form_key( $order_id ), $keep, HOUR_IN_SECONDS );
		} else {
			delete_transient( $this->order_form_key( $order_id ) );
		}
	}

	/**
	 * Back to the order, with what was typed and not used still in the form.
	 *
	 * @param int      $order_id The order.
	 * @param string   $notice   Notice key.
	 * @param string[] $done     Fields the button has used.
	 */
	private function back_to_order( int $order_id, string $notice, array $done = array() ): void {
		$this->keep_order_form( $order_id, $done );
		$this->back(
			array(
				'view' => 'order',
				'id'   => $order_id,
			),
			$notice
		);
	}

	/* --------------------------------------------------------------------- *
	 * Plumbing
	 * --------------------------------------------------------------------- */

	/**
	 * The capability half of the guard. The nonce half is called inline in every
	 * handler on purpose: WPCS (and the wp.org scanner) only see a nonce check in
	 * the same function scope, and an unreadable scan costs a review round.
	 */
	private function require_cap(): void {
		if ( ! $this->can_manage() ) {
			wp_die(
				esc_html__( 'You do not have permission to manage purchasing.', 'purchasedesk-for-woocommerce' ),
				'',
				array( 'response' => 403 )
			);
		}
	}

	/** The same test, as a boolean, for the AJAX path (which must not wp_die). */
	private function can_manage(): bool {
		return current_user_can( $this->core->id( 'manage' ) )
			|| current_user_can( 'manage_woocommerce' )
			|| current_user_can( 'manage_options' );
	}

	/**
	 * @param array  $args   Query args for the plugin page.
	 * @param string $notice Notice KEY (never a message).
	 */
	private function back( array $args, string $notice ): void {
		$url = add_query_arg(
			array_merge(
				array( 'page' => $this->core->slug() ),
				$args,
				array( 'pdwc_notice' => sanitize_key( $notice ) )
			),
			admin_url( 'admin.php' )
		);

		wp_safe_redirect( $url );
		exit;
	}
}
