<?php
/**
 * Purchase orders and their lines.
 *
 * The line's `qty_received` column is the anchor of the whole plugin: it is what
 * makes receiving idempotent. Every posting computes its delta against it, so a
 * double-clicked Receive button, a retried request or a re-opened order can
 * never add the same box of stock twice.
 *
 * @package ErenLabs\PurchaseDesk
 */

namespace ErenLabs\PurchaseDesk\Data;

use ErenLabs\PurchaseDesk\Bootstrap;
use ErenLabs\PurchaseDesk\Support\Settings;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- custom-table plugin: purchase
// orders live in their own tables, so every read/write here is a direct query.
// Each one is $wpdb->prepare()d with %i table identifiers, and these rows are
// transactional records that must never be served from a stale object cache.

final class Orders {

	/**
	 * Tolerance for the DOUBLE quantity columns. Shared by recalc() and
	 * remaining() on purpose: if the two disagreed, an order could read
	 * "Received" while its line still offered a receive box for a 1e-7 residue.
	 */
	public const EPSILON = 0.000001;

	public const STATUS_DRAFT     = 'draft';
	public const STATUS_ORDERED   = 'ordered';
	public const STATUS_PARTIAL   = 'partial';
	public const STATUS_RECEIVED  = 'received';
	public const STATUS_CANCELLED = 'cancelled';

	// Not a stored status: a FILTER value meaning "still owes us goods". Six call
	// sites already spell this out as ORDERED + PARTIAL in SQL; naming it keeps a
	// seventh from drifting, which is exactly what the dashboard tile did.
	public const STATUS_OPEN = 'open';

	/** Every status a purchase order can be set to, with its label. */
	public static function statuses(): array {
		return array(
			self::STATUS_DRAFT     => __( 'Draft', 'purchasedesk-for-woocommerce' ),
			self::STATUS_ORDERED   => __( 'Ordered', 'purchasedesk-for-woocommerce' ),
			self::STATUS_PARTIAL   => __( 'Partially received', 'purchasedesk-for-woocommerce' ),
			self::STATUS_RECEIVED  => __( 'Received', 'purchasedesk-for-woocommerce' ),
			self::STATUS_CANCELLED => __( 'Cancelled', 'purchasedesk-for-woocommerce' ),
		);
	}

	/**
	 * The statuses an OPEN order can be in: ordered, or part-received.
	 *
	 * The single definition every derived count and filter must go through.
	 * Kept out of statuses() on purpose -- that list is what a row may be SET to,
	 * and nothing is ever stored as 'open'.
	 */
	public static function open_statuses(): array {
		return array( self::STATUS_ORDERED, self::STATUS_PARTIAL );
	}

	/* --------------------------------------------------------------------- *
	 * Orders
	 * --------------------------------------------------------------------- */

	/**
	 * Create an order and stamp its human reference from the real insert id, so
	 * two people clicking "New order" at once cannot collide on a number.
	 */
	public static function create( array $data = array() ): int {
		global $wpdb;

		$now = current_time( 'mysql' );

		$row = array(
			'reference'     => '',
			'supplier_id'   => isset( $data['supplier_id'] ) ? absint( $data['supplier_id'] ) : 0,
			'status'        => self::sanitize_status( $data['status'] ?? self::STATUS_DRAFT ),
			'currency'      => substr( (string) ( $data['currency'] ?? get_woocommerce_currency() ), 0, 3 ),
			'order_date'    => empty( $data['order_date'] ) ? null : $data['order_date'],
			'expected_date' => empty( $data['expected_date'] ) ? null : $data['expected_date'],
			'notes'         => isset( $data['notes'] ) ? sanitize_textarea_field( $data['notes'] ) : '',
			'total'         => 0,
			'created_by'    => get_current_user_id(),
			'created_at'    => $now,
			'updated_at'    => $now,
		);

		$wpdb->insert( Tables::orders(), $row );
		$id = (int) $wpdb->insert_id;

		if ( $id ) {
			$reference = apply_filters(
				'purchasedesk_order_reference',
				self::default_reference( $id ),
				$id
			);
			$wpdb->update( Tables::orders(), array( 'reference' => $reference ), array( 'id' => $id ) );
		}

		return $id;
	}

	/**
	 * The reference a new order gets, built from the store's settings.
	 *
	 * Read through the core's option accessor rather than through Settings: this
	 * runs in a data class that must not depend on the admin bootstrap having
	 * happened (WP-CLI, cron, a REST caller), and Bootstrap::core() does not
	 * require it — the receiving path already relies on exactly that.
	 *
	 * NOT a hardcoded option name. The literal that used to sit here happened to
	 * be right, but every runtime identifier goes through Core::id(); that is the
	 * whole reason co-installed factory plugins cannot collide, and a literal
	 * that merely matches today drifts silently the day the derivation changes.
	 */
	private static function default_reference( int $id ): string {
		$settings = (array) Bootstrap::core()->options()->get( Settings::KEY, array() );
		$prefix   = isset( $settings['po_prefix'] ) ? (string) $settings['po_prefix'] : 'PO-';
		$pad      = isset( $settings['po_pad'] ) ? max( 1, min( 10, (int) $settings['po_pad'] ) ) : 5;

		return $prefix . str_pad( (string) $id, $pad, '0', STR_PAD_LEFT );
	}

	public static function get( int $id ): ?object {
		global $wpdb;

		if ( $id <= 0 ) {
			return null;
		}

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Tables::orders(), $id )
		);

		return $row ? $row : null;
	}

	/**
	 * @param array $args ['status' => string|string[], 'supplier_id' => int,
	 *                     'search' => string, 'limit' => int, 'offset' => int]
	 * @return object[]
	 */
	public static function query( array $args = array() ): array {
		global $wpdb;

		list( $where, $params ) = self::where_clause( $args );

		// Whitelist the sort: an ORDER BY cannot be a bound parameter, so it must
		// never come from the request unchecked.
		$columns = array(
			'id'       => 'id',
			'date'     => 'created_at',
			'total'    => 'total',
			'status'   => 'status',
			'expected' => 'expected_date',
		);
		$orderby = $columns[ $args['orderby'] ?? 'id' ] ?? 'id';
		$order   = ( isset( $args['order'] ) && 'ASC' === strtoupper( (string) $args['order'] ) ) ? 'ASC' : 'DESC';

		$limit    = isset( $args['limit'] ) ? max( 1, min( 500, (int) $args['limit'] ) ) : 50;
		$offset   = isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0;
		$params[] = $limit;
		$params[] = $offset;

		$sql = 'SELECT o.* FROM %i o WHERE ' . $where . " ORDER BY o.{$orderby} {$order}, o.id DESC LIMIT %d OFFSET %d";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is literals + placeholders; ORDER BY comes from the whitelist above, every value is bound.
		return (array) $wpdb->get_results( $wpdb->prepare( $sql, $params ) );
	}

	/**
	 * How many orders match — MUST honour the same filters as query(), or the
	 * pager built from it lies about how many pages there are.
	 */
	public static function count( array $args = array() ): int {
		global $wpdb;

		list( $where, $params ) = self::where_clause( $args );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- literals + placeholders only; every value is bound.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i o WHERE ' . $where, $params ) );
	}

	/**
	 * How many orders sit in each status, under the SAME filters as query().
	 *
	 * The status tabs need this rather than a whole-table count: their links
	 * carry the active search and supplier forward, so a count taken over
	 * everything describes a different set from the one the click produces. The
	 * pager learned this already — see count() — and the tabs had not.
	 *
	 * Any 'status' in $args is dropped: the point is to count every status under
	 * the OTHER filters.
	 *
	 * @param array $args Same shape as query().
	 * @return array<string,int> Status key => count, plus the derived 'open'.
	 */
	public static function count_by_status( array $args = array() ): array {
		global $wpdb;

		unset( $args['status'] );
		list( $where, $params ) = self::where_clause( $args );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- literals + placeholders only; every value is bound.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT o.status, COUNT(*) AS n FROM %i o WHERE ' . $where . ' GROUP BY o.status', $params ) );

		$counts = array_fill_keys( array_keys( self::statuses() ), 0 );
		foreach ( $rows as $row ) {
			$counts[ $row->status ] = (int) $row->n;
		}
		$counts[ self::STATUS_OPEN ] = 0;
		foreach ( self::open_statuses() as $open_status ) {
			$counts[ self::STATUS_OPEN ] += (int) ( $counts[ $open_status ] ?? 0 );
		}

		return $counts;
	}

	/**
	 * Build the shared WHERE clause for query() and count().
	 *
	 * Args are pushed in PLACEHOLDER TRAVERSAL order — the %i table first, then
	 * each value as its placeholder appears — because that is the order
	 * wpdb::prepare() consumes them, not the order the filters were written.
	 *
	 * Every column is qualified with the `o` alias both callers declare, so the
	 * outer table name is never concatenated into the SQL. Concatenating a fixed
	 * table name is safe and a reviewer's scanner flags it forever anyway
	 * (ledger row T3-3); an alias costs nothing and ends the argument.
	 *
	 * @return array{0:string,1:array}
	 */
	private static function where_clause( array $args ): array {
		global $wpdb;

		$where  = array( '1=1' );
		$params = array( Tables::orders() );

		if ( ! empty( $args['status'] ) ) {
			// 'open' has to be expanded BEFORE sanitize_status() sees it: that
			// method degrades anything it does not recognise to draft, so an
			// unexpanded 'open' would silently list the drafts instead.
			$requested = array();
			foreach ( (array) $args['status'] as $wanted ) {
				if ( self::STATUS_OPEN === sanitize_key( (string) $wanted ) ) {
					$requested = array_merge( $requested, self::open_statuses() );
					continue;
				}
				$requested[] = $wanted;
			}
			$statuses = array_values( array_unique( array_filter( array_map( array( self::class, 'sanitize_status' ), $requested ) ) ) );
			if ( $statuses ) {
				$where[] = 'o.status IN (' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
				$params  = array_merge( $params, $statuses );
			}
		}

		if ( ! empty( $args['supplier_id'] ) ) {
			$where[]  = 'o.supplier_id = %d';
			$params[] = absint( $args['supplier_id'] );
		}

		if ( ! empty( $args['search'] ) ) {
			$like = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';

			// Also search the PRODUCTS on the order. "Which PO had SKU ABC-12?"
			// is the question buyers actually ask, and matching only the
			// reference and the note answered it with nothing.
			//
			// Args follow PLACEHOLDER TRAVERSAL order: the %i inside the EXISTS
			// clause is consumed where it appears, not at the end.
			$where[]  = '( o.reference LIKE %s OR o.notes LIKE %s OR EXISTS ( SELECT 1 FROM %i l WHERE l.order_id = o.id AND ( l.sku LIKE %s OR l.name LIKE %s ) ) )';
			$params[] = $like;
			$params[] = $like;
			$params[] = Tables::lines();
			$params[] = $like;
			$params[] = $like;
		}

		return array( implode( ' AND ', $where ), $params );
	}

	public static function update( int $id, array $data ): bool {
		global $wpdb;

		$allowed = array( 'supplier_id', 'status', 'currency', 'order_date', 'expected_date', 'notes', 'total' );
		$row     = array();

		foreach ( $allowed as $key ) {
			if ( ! array_key_exists( $key, $data ) ) {
				continue;
			}
			switch ( $key ) {
				case 'supplier_id':
					$row[ $key ] = absint( $data[ $key ] );
					break;
				case 'status':
					$row[ $key ] = self::sanitize_status( $data[ $key ] );
					break;
				case 'notes':
					$row[ $key ] = sanitize_textarea_field( $data[ $key ] );
					break;
				case 'currency':
					$row[ $key ] = substr( sanitize_text_field( $data[ $key ] ), 0, 3 );
					break;
				case 'total':
					$row[ $key ] = (float) wc_format_decimal( $data[ $key ] );
					break;
				default:
					$row[ $key ] = empty( $data[ $key ] ) ? null : sanitize_text_field( $data[ $key ] );
			}
		}

		if ( ! $row ) {
			return false;
		}

		$row['updated_at'] = current_time( 'mysql' );

		return false !== $wpdb->update( Tables::orders(), $row, array( 'id' => $id ) );
	}

	/**
	 * Copy an order into a fresh draft.
	 *
	 * Buying is repetitive — the same supplier, the same twenty products, every
	 * week. Rebuilding that by hand is the single most tedious thing about every
	 * purchasing plugin, so the copy carries the supplier, the currency, the
	 * notes and every line at its ordered quantity and last cost.
	 *
	 * What it deliberately does NOT carry: received quantities, receipts, dates
	 * and status. A copy is something you are about to order, not something that
	 * has already arrived.
	 *
	 * The lines are inserted straight from the source ROWS rather than through
	 * add_line(). Two reasons, both of which bit: add_line() resolves the product
	 * afresh and returns 0 for one that has since been deleted, so a 20-line
	 * order silently became an 18-line one — but the lines table snapshots `sku`
	 * and `name` precisely so a deleted product does not rewrite purchasing
	 * history, and the screens render those snapshots. And add_line() recalcs per
	 * line, so copying N lines ran N+1 recalcs.
	 *
	 * @return int New order id, or 0.
	 */
	public static function duplicate( int $id ): int {
		global $wpdb;

		$source = self::get( $id );

		if ( ! $source ) {
			return 0;
		}

		$new_id = self::create(
			array(
				'supplier_id' => (int) $source->supplier_id,
				'status'      => self::STATUS_DRAFT,
				'currency'    => (string) $source->currency,
				'notes'       => (string) $source->notes,
			)
		);

		if ( ! $new_id ) {
			return 0;
		}

		foreach ( self::lines( $id ) as $line ) {
			$qty  = (float) $line->qty_ordered;
			$cost = (float) $line->unit_cost;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom-table row copy; never cached.
			$wpdb->insert(
				Tables::lines(),
				array(
					'order_id'     => $new_id,
					'product_id'   => (int) $line->product_id,
					'variation_id' => (int) $line->variation_id,
					'sku'          => (string) $line->sku,
					// The source line's code; a pre-snapshot line takes the product's
					// current one, so the copy carries a real snapshot from now on.
					'supplier_sku' => Document::supplier_sku( $line ),
					'name'         => (string) $line->name,
					'qty_ordered'  => $qty,
					'qty_received' => 0,
					'unit_cost'    => $cost,
					'line_total'   => $qty * $cost,
					'sort_order'   => (int) $line->sort_order,
				)
			);
		}

		self::recalc( $new_id );

		return $new_id;
	}

	/**
	 * The bulk actions the order list offers, and their labels. One source, so
	 * the screen cannot render a choice the handler will not accept.
	 */
	public static function bulk_actions(): array {
		return array(
			self::STATUS_ORDERED   => __( 'Mark as ordered', 'purchasedesk-for-woocommerce' ),
			self::STATUS_DRAFT     => __( 'Move back to draft', 'purchasedesk-for-woocommerce' ),
			self::STATUS_CANCELLED => __( 'Cancel', 'purchasedesk-for-woocommerce' ),
			'delete'               => __( 'Delete', 'purchasedesk-for-woocommerce' ),
		);
	}

	/**
	 * Apply one bulk action to one order.
	 *
	 * Returns what actually happened — 'done', 'skipped' or 'missing' — because a
	 * bulk run has to report a truthful count, and two of these actions can
	 * legitimately decline.
	 */
	/** Has anything physically arrived against this order? */
	public static function has_arrivals( int $id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom-table aggregate; never cached.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE order_id = %d AND qty_received > 0',
				Tables::lines(),
				$id
			)
		) > 0;
	}

	public static function apply_bulk( int $id, string $action ): string {
		$order = self::get( $id );

		if ( ! $order ) {
			return 'missing';
		}

		if ( ! array_key_exists( $action, self::bulk_actions() ) ) {
			return 'missing';
		}

		// Derived from the LINES, not from the status label. A cancelled order can
		// have arrivals against it, and a status word is not evidence of what
		// physically turned up.
		$arrived = self::has_arrivals( $id );

		switch ( $action ) {
			case self::STATUS_ORDERED:
			case self::STATUS_DRAFT:
				// Stock already came in against this one. recalc() derives the
				// status from the lines, so the change would be undone a
				// millisecond later — better to decline and say so than to report
				// a success that did not happen.
				if ( $arrived ) {
					return 'skipped';
				}

				self::update( $id, array( 'status' => $action ) );
				self::recalc( $id );

				return 'done';

			case self::STATUS_CANCELLED:
				// Cancelling is the STRONGER action, not the milder one: a
				// cancelled order refuses every future receipt, so a part-received
				// delivery could never be finished. Declining it in bulk is the
				// same rule as above; one order at a time, on its own screen, the
				// merchant still can.
				if ( $arrived ) {
					return 'skipped';
				}

				// Cancelling is the one status a merchant sets by hand, so
				// recalc() must not run after it and derive it away again.
				self::update( $id, array( 'status' => $action ) );

				return 'done';

			case 'delete':
				// The same rule as the three above, and for a stronger reason:
				// this is the only one of them that cannot be undone. $arrived is
				// already computed for them; the most destructive branch was the
				// one that never consulted it.
				//
				// The single-order screen states the blast radius before it
				// happens -- delete_impact() names the lines, the receipts, and
				// the units of stock that STAY in WooCommerce. The bulk bar has
				// no confirmation at all: one dropdown and one Apply. Measured on
				// the test shop, the same part-received order was DECLINED for
				// 'cancelled' and DELETED for 'delete', leaving 2 units of stock
				// with no order to explain them.
				//
				// The bulk notice already knows how to report this: its skipped
				// line reads "left alone because stock has already been received
				// against them", and it is written for every action including
				// this one. It simply could never fire.
				if ( $arrived ) {
					return 'skipped';
				}

				return self::delete( $id ) ? 'done' : 'missing';
		}

		return 'missing';
	}

	public static function delete( int $id ): bool {
		global $wpdb;

		if ( $id <= 0 ) {
			return false;
		}

		$wpdb->delete( Tables::lines(), array( 'order_id' => $id ) );

		// Receipts are NOT deleted. Each one records stock that is still sitting
		// in WooCommerce, so wiping them leaves the stock with no explanation —
		// a "the numbers don't match" ticket we would have caused ourselves.
		// They are detached instead: the movement history survives, it just no
		// longer points at an order that is gone.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom-table detach, deliberately not a delete.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET order_id = 0 WHERE order_id = %d',
				Tables::receipts(),
				$id
			)
		);

		return false !== $wpdb->delete( Tables::orders(), array( 'id' => $id ) );
	}

	/**
	 * What deleting this order would actually affect.
	 *
	 * A confirm dialog that does not state the blast radius is decoration. This
	 * feeds the real numbers into it: how many lines go, and how many units of
	 * stock were already added to WooCommerce by receipts against this order.
	 *
	 * @return array{lines:int,receipts:int,units:float}
	 */
	public static function delete_impact( int $id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom-table count for a confirmation message.
		$lines = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE order_id = %d', Tables::lines(), $id )
		);

		// Receipts that STAND: an undone receipt and the row that undid it are two
		// rows and no delivery (Insights::receipt_count() counts the same way). One
		// receipt of 3, undone, read "2 receipts already added 0 units ... that
		// stock stays" in the confirmation.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COALESCE( SUM( CASE WHEN r.qty > 0 AND NOT EXISTS ( SELECT 1 FROM %i u WHERE u.reverses_id = r.id ) THEN 1 ELSE 0 END ), 0 ) AS n, COALESCE( SUM( r.qty ), 0 ) AS units FROM %i r WHERE r.order_id = %d',
				Tables::receipts(),
				Tables::receipts(),
				$id
			)
		);

		return array(
			'lines'    => $lines,
			'receipts' => $row ? (int) $row->n : 0,
			'units'    => $row ? (float) $row->units : 0.0,
		);
	}

	public static function sanitize_status( $status ): string {
		$status = sanitize_key( (string) $status );

		// A forged or unknown status degrades to draft rather than erroring: a
		// value this list does not hold is never answered with a refusal.
		return array_key_exists( $status, self::statuses() ) ? $status : self::STATUS_DRAFT;
	}

	/* --------------------------------------------------------------------- *
	 * Lines
	 * --------------------------------------------------------------------- */

	/** @return object[] */
	public static function lines( int $order_id ): array {
		global $wpdb;

		if ( $order_id <= 0 ) {
			return array();
		}

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE order_id = %d ORDER BY sort_order ASC, id ASC',
				Tables::lines(),
				$order_id
			)
		);
	}

	public static function get_line( int $line_id ): ?object {
		global $wpdb;

		if ( $line_id <= 0 ) {
			return null;
		}

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Tables::lines(), $line_id )
		);

		return $row ? $row : null;
	}

	/**
	 * Add a product to an order. Name, SKU and supplier SKU are snapshotted so a
	 * renamed or deleted product does not rewrite purchasing history.
	 */
	public static function add_line( int $order_id, array $line ): int {
		global $wpdb;

		$product_id   = absint( $line['product_id'] ?? 0 );
		$variation_id = absint( $line['variation_id'] ?? 0 );
		$target       = $variation_id ? $variation_id : $product_id;

		if ( ! $target ) {
			return 0;
		}

		$product = wc_get_product( $target );
		if ( ! $product instanceof \WC_Product ) {
			return 0;
		}

		// A variable PARENT cannot be bought — its variations can. Catalog::search()
		// already refuses to offer one and Adjuster refuses to move stock on one, but
		// the line could still arrive from an import or a direct call, and receiving
		// it switched the parent's stock management ON and wrote a pool figure that
		// matched no shelf, leaving the per-variation numbers unreachable.
		if ( $product->is_type( 'variable' ) ) {
			return 0;
		}

		// A variation passed alone still records its parent, so reporting by
		// product works without a second lookup.
		if ( $product->is_type( 'variation' ) ) {
			$variation_id = $product->get_id();
			$product_id   = $product->get_parent_id();
		} else {
			$product_id   = $product->get_id();
			$variation_id = 0;
		}

		$qty  = isset( $line['qty_ordered'] ) ? (float) wc_stock_amount( $line['qty_ordered'] ) : 1.0;
		$cost = isset( $line['unit_cost'] ) ? (float) wc_format_decimal( $line['unit_cost'] ) : 0.0;

		$wpdb->insert(
			Tables::lines(),
			array(
				'order_id'     => $order_id,
				'product_id'   => $product_id,
				'variation_id' => $variation_id,
				'sku'          => (string) $product->get_sku(),
				'supplier_sku' => Document::supplier_sku_of( $variation_id, $product_id ),
				'name'         => (string) $product->get_name(),
				'qty_ordered'  => $qty,
				'qty_received' => 0,
				'unit_cost'    => $cost,
				'line_total'   => $qty * $cost,
				'sort_order'   => absint( $line['sort_order'] ?? 0 ),
			)
		);

		$id = (int) $wpdb->insert_id;
		self::recalc( $order_id );

		return $id;
	}

	public static function update_line( int $line_id, array $data ): bool {
		global $wpdb;

		$line = self::get_line( $line_id );
		if ( ! $line ) {
			return false;
		}

		$row = array();

		if ( array_key_exists( 'qty_ordered', $data ) ) {
			$row['qty_ordered'] = (float) wc_stock_amount( $data['qty_ordered'] );
		}
		if ( array_key_exists( 'unit_cost', $data ) ) {
			$row['unit_cost'] = (float) wc_format_decimal( $data['unit_cost'] );
		}
		if ( array_key_exists( 'qty_received', $data ) ) {
			$row['qty_received'] = (float) wc_stock_amount( $data['qty_received'] );
		}

		if ( ! $row ) {
			return false;
		}

		$qty               = $row['qty_ordered'] ?? (float) $line->qty_ordered;
		$cost              = $row['unit_cost'] ?? (float) $line->unit_cost;
		$row['line_total'] = $qty * $cost;

		$ok = false !== $wpdb->update( Tables::lines(), $row, array( 'id' => $line_id ) );
		self::recalc( (int) $line->order_id );

		return $ok;
	}

	public static function delete_line( int $line_id ): bool {
		global $wpdb;

		$line = self::get_line( $line_id );
		if ( ! $line ) {
			return false;
		}

		$ok = false !== $wpdb->delete( Tables::lines(), array( 'id' => $line_id ) );
		self::recalc( (int) $line->order_id );

		return $ok;
	}

	/* --------------------------------------------------------------------- *
	 * Derived state
	 * --------------------------------------------------------------------- */

	/**
	 * Recompute the order total and, unless the order was cancelled by hand,
	 * its status. Status is DERIVED from the lines rather than set by whoever
	 * clicked last — that is what keeps a partially received order honest.
	 */
	public static function recalc( int $order_id ): void {
		global $wpdb;

		$order = self::get( $order_id );
		if ( ! $order ) {
			return;
		}

		$lines = self::lines( $order_id );
		$total = 0.0;

		$has_lines    = ! empty( $lines );
		$all_received = $has_lines;
		$any_received = false;

		foreach ( $lines as $line ) {
			$total += (float) $line->line_total;

			$ordered  = (float) $line->qty_ordered;
			$received = (float) $line->qty_received;

			if ( $received > 0 ) {
				$any_received = true;
			}

			// A line ordering nothing can never be "received", and must not let an
			// order call itself complete: 0 >= 0 would otherwise mark the whole PO
			// Received while nothing ever arrived, and remaining() would then
			// render it permanently un-receivable.
			if ( $ordered <= 0 ) {
				$all_received = false;
				continue;
			}

			// Epsilon compare: these are DOUBLE columns and 0.1+0.2 is not 0.3.
			if ( $received + self::EPSILON < $ordered ) {
				$all_received = false;
			}
		}

		$status = $order->status;

		if ( self::STATUS_CANCELLED !== $status ) {
			if ( $all_received ) {
				$status = self::STATUS_RECEIVED;
			} elseif ( $any_received ) {
				$status = self::STATUS_PARTIAL;
			} elseif ( self::STATUS_PARTIAL === $status || self::STATUS_RECEIVED === $status ) {
				// Everything was un-received again (a line was removed or edited).
				$status = self::STATUS_ORDERED;
			}
		}

		$wpdb->update(
			Tables::orders(),
			array(
				'total'      => $total,
				'status'     => $status,
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'id' => $order_id )
		);
	}

	/** How much of a line is still outstanding. */
	public static function remaining( object $line ): float {
		$left = (float) $line->qty_ordered - (float) $line->qty_received;

		// Float residue below the tolerance recalc() uses is not "outstanding" —
		// otherwise a completed order keeps showing a receive box for 1e-7 units.
		return $left > self::EPSILON ? $left : 0.0;
	}
}
