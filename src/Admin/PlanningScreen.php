<?php
/**
 * The planning grid.
 *
 * Reorder point, default order quantity, supplier, supplier SKU and cost used to
 * be editable only inside WooCommerce's product metabox, one product at a time.
 * On a real catalogue nobody ever fills those in, so the reorder list stays
 * empty and the plugin looks broken. Editing them in bulk is the most-praised
 * motion in every competing tool, and this screen is it.
 *
 * It lives in its own class rather than inside Screens because it is a whole
 * screen with its own filters, paging and bulk-fill semantics.
 *
 * @package ErenLabs\PurchaseDesk
 */

namespace ErenLabs\PurchaseDesk\Admin;

use ErenLabs\PurchaseDesk\Data\Planning;
use ErenLabs\PurchaseDesk\Data\Suppliers;
use ErenLabs\PurchaseDesk\Support\Number;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Core;

defined( 'ABSPATH' ) || exit;

final class PlanningScreen {

	private const PER_PAGE = 50;

	/** @var Core */
	private $core;

	public function __construct( Core $core ) {
		$this->core = $core;
	}

	public function render(): void {
		$suppliers = Suppliers::all();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list controls on a capability-gated screen.
		// unsupplied: the dashboard's set-up panel counts products with nobody to
		// buy them from, and a count with no way to reach its rows is a dead end.
		$search     = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$f_sup      = isset( $_GET['supplier'] ) ? absint( wp_unslash( $_GET['supplier'] ) ) : 0;
		$unplanned  = isset( $_GET['unplanned'] ) && '1' === sanitize_key( wp_unslash( $_GET['unplanned'] ) );
		$unsupplied = isset( $_GET['unsupplied'] ) && '1' === sanitize_key( wp_unslash( $_GET['unsupplied'] ) );
		$paged      = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$filters = array(
			'search'      => $search,
			'supplier_id' => $f_sup,
			'unplanned'   => $unplanned,
			'unsupplied'  => $unsupplied,
		);

		$total = Planning::count( $filters );
		$pages = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$paged = min( $paged, $pages );

		$rows = Planning::page(
			array_merge(
				$filters,
				array(
					'per_page' => self::PER_PAGE,
					'offset'   => ( $paged - 1 ) * self::PER_PAGE,
				)
			)
		);

		echo '<div class="wrap pdwc-wrap">';
		printf( '<h1 class="wp-heading-inline">%s</h1>', esc_html__( 'Planning', 'purchasedesk-for-woocommerce' ) );
		// This grid and the CSV importer write exactly the same five fields. A
		// merchant hand-typing 143 reorder points should be told that once, here,
		// rather than discovering the importer in the menu afterwards.
		printf(
			' <a href="%s" class="page-title-action">%s</a>',
			esc_url(
				add_query_arg(
					array(
						'page' => $this->core->slug(),
						'view' => 'import',
					),
					admin_url( 'admin.php' )
				)
			),
			esc_html__( 'Import from CSV', 'purchasedesk-for-woocommerce' )
		);

		( new Screens( $this->core ) )->render_notice( $this->notice_key() );

		// Says what the screen actually does: the bulk bar carries reorder point,
		// order quantity and supplier — there is no cost box in it. Cost and
		// supplier SKU are edited per row. The old wording promised cost in bulk.
		echo '<p class="description">' . esc_html__( 'Set reorder points, order quantities and suppliers for a whole page at once, and edit each product\'s cost and supplier SKU on its own row. This is the same data as the product screen.', 'purchasedesk-for-woocommerce' ) . '</p>';

		$this->unplanned_hint( $unplanned || $unsupplied );
		$this->filters( $filters, $suppliers );
		$this->pager( $total, $paged, $pages, $filters );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" autocomplete="off">';
		Screens::form_start();
		wp_nonce_field( $this->core->nonce_action( 'save_planning' ) );
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $this->core->id( 'save_planning' ) ) );

		$this->bulk_bar( $suppliers );
		$this->grid( $rows );

		if ( $rows ) {
			printf(
				'<p><button type="submit" class="button button-primary">%s</button> <span class="description">%s</span></p>',
				esc_html__( 'Save this page', 'purchasedesk-for-woocommerce' ),
				esc_html__( 'Only the rows shown here are saved.', 'purchasedesk-for-woocommerce' )
			);
		}

		Screens::form_end();
		echo '</form>';

		$this->pager( $total, $paged, $pages, $filters );
		echo '</div>';
	}

	/* --------------------------------------------------------------------- *
	 * Pieces
	 * --------------------------------------------------------------------- */

	/**
	 * The most useful thing this screen can say on day one: how much of the
	 * catalogue is still invisible to the reorder list, and a way to fix it.
	 */
	private function unplanned_hint( bool $already_filtered ): void {
		if ( $already_filtered ) {
			return;
		}

		$count = Planning::unplanned_count();
		if ( $count <= 0 ) {
			return;
		}

		/* translators: 1: number of products, 2: link to the unplanned filter. */
		$hint = _n(
			'%1$s stock-managed product has no reorder point yet, so it can never appear on the reorder list. %2$s',
			'%1$s stock-managed products have no reorder point yet, so they can never appear on the reorder list. %2$s',
			$count,
			'purchasedesk-for-woocommerce'
		);

		/**
		 * The sentence that says what a missing reorder point costs.
		 *
		 * For a host whose own buying list works differently (one that also
		 * lists a sold-out product with no point, say): the consequence stated
		 * here would be untrue there. Keep both placeholders.
		 *
		 * @param string $hint  Text with %1$s (count) and %2$s (links).
		 * @param int    $count Products without a reorder point.
		 */
		$hint = (string) apply_filters( 'purchasedesk_unplanned_hint', $hint, $count );

		echo '<div class="notice notice-info inline"><p>';
		printf(
			wp_kses( $hint, array( 'a' => array( 'href' => array() ) ) ),
			esc_html( number_format_i18n( $count ) ),
			'<a href="' . esc_url( $this->url( array( 'unplanned' => '1' ) ) ) . '">'
				. esc_html__( 'Show just those', 'purchasedesk-for-woocommerce' ) . '</a>'
				. ' — <a href="' . esc_url(
					add_query_arg(
						array(
							'page' => $this->core->slug(),
							'view' => 'import',
						),
						admin_url( 'admin.php' )
					)
				) . '">'
				. esc_html__( 'or import them from a spreadsheet', 'purchasedesk-for-woocommerce' ) . '</a>'
		);
		echo '</p></div>';
	}

	/**
	 * @param array $filters   The set the query above was built from.
	 * @param \WP_Post[] $suppliers
	 */
	private function filters( array $filters, array $suppliers ): void {
		$search     = (string) $filters['search'];
		$f_sup      = (int) $filters['supplier_id'];
		$unplanned  = ! empty( $filters['unplanned'] );
		$unsupplied = ! empty( $filters['unsupplied'] );

		echo '<form method="get" class="pdwc-filters">';
		printf( '<input type="hidden" name="page" value="%s" />', esc_attr( $this->core->slug() ) );
		echo '<input type="hidden" name="view" value="planning" />';

		// A GET form posts only its own fields: without these the Filter button
		// silently widens the view the merchant arrived on.
		if ( $unplanned ) {
			echo '<input type="hidden" name="unplanned" value="1" />';
		}

		if ( $unsupplied ) {
			echo '<input type="hidden" name="unsupplied" value="1" />';
		}

		printf(
			'<label class="screen-reader-text" for="pdwc-plan-s">%s</label><input type="search" id="pdwc-plan-s" name="s" value="%s" placeholder="%s" />',
			esc_html__( 'Search products', 'purchasedesk-for-woocommerce' ),
			esc_attr( $search ),
			esc_attr__( 'Product name or SKU', 'purchasedesk-for-woocommerce' )
		);

		printf(
			' <label class="screen-reader-text" for="pdwc-plan-sup">%s</label><select name="supplier" id="pdwc-plan-sup">',
			esc_html__( 'Supplier', 'purchasedesk-for-woocommerce' )
		);
		printf( '<option value="0">%s</option>', esc_html__( 'All suppliers', 'purchasedesk-for-woocommerce' ) );
		foreach ( $suppliers as $supplier ) {
			printf(
				'<option value="%d"%s>%s</option>',
				(int) $supplier->ID,
				selected( $f_sup, (int) $supplier->ID, false ),
				esc_html( $supplier->post_title )
			);
		}
		echo '</select> ';

		printf( '<button type="submit" class="button">%s</button>', esc_html__( 'Filter', 'purchasedesk-for-woocommerce' ) );

		if ( '' !== $search || $f_sup || $unplanned || $unsupplied ) {
			printf(
				' <a href="%s" class="button-link">%s</a>',
				esc_url( $this->url( array() ) ),
				esc_html__( 'Clear', 'purchasedesk-for-woocommerce' )
			);
		}

		echo '</form>';
	}

	/**
	 * Bulk fill — the whole reason this screen exists. Typing the same reorder
	 * point into fifty rows by hand is the work it is meant to remove.
	 *
	 * @param \WP_Post[] $suppliers
	 */
	private function bulk_bar( array $suppliers ): void {
		echo '<div class="pdwc-inline-form pdwc-bulk">';
		printf( '<strong>%s</strong> ', esc_html__( 'Apply to ticked rows:', 'purchasedesk-for-woocommerce' ) );

		printf(
			'<label for="pdwc-bulk-point">%s</label> <input type="number" id="pdwc-bulk-point" name="bulk_reorder_point" min="0" step="any" class="small-text" /> ',
			esc_html__( 'Reorder point', 'purchasedesk-for-woocommerce' )
		);
		printf(
			'<label for="pdwc-bulk-moq">%s</label> <input type="number" id="pdwc-bulk-moq" name="bulk_min_order_qty" min="0" step="%s" class="small-text" /> ',
			esc_html__( 'Order qty', 'purchasedesk-for-woocommerce' ),
			esc_attr( Number::step() )
		);

		printf(
			'<label for="pdwc-bulk-sup">%s</label> <select name="bulk_supplier_id" id="pdwc-bulk-sup">',
			esc_html__( 'Supplier', 'purchasedesk-for-woocommerce' )
		);
		printf( '<option value="">%s</option>', esc_html__( 'leave as is', 'purchasedesk-for-woocommerce' ) );
		foreach ( $suppliers as $supplier ) {
			printf( '<option value="%d">%s</option>', (int) $supplier->ID, esc_html( $supplier->post_title ) );
		}
		echo '</select>';

		echo '<p class="description">' . esc_html__( 'Leave a box empty to leave that field alone. A bulk value overrides the row values below.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '</div>';
	}

	private function grid( array $rows ): void {
		echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';
		printf(
			'<td class="check-column"><input type="checkbox" data-pdwc-check-all aria-label="%s" /></td>',
			esc_attr__( 'Select all rows on this page', 'purchasedesk-for-woocommerce' )
		);
		printf( '<th scope="col">%s</th>', esc_html__( 'Product', 'purchasedesk-for-woocommerce' ) );
		printf( '<th scope="col">%s</th>', esc_html__( 'In stock', 'purchasedesk-for-woocommerce' ) );
		printf( '<th scope="col">%s</th>', esc_html__( 'Reorder point', 'purchasedesk-for-woocommerce' ) );
		printf( '<th scope="col">%s</th>', esc_html__( 'Order qty', 'purchasedesk-for-woocommerce' ) );
		printf( '<th scope="col">%s</th>', esc_html__( 'Supplier', 'purchasedesk-for-woocommerce' ) );
		printf( '<th scope="col">%s</th>', esc_html__( 'Supplier SKU', 'purchasedesk-for-woocommerce' ) );
		printf( '<th scope="col">%s</th>', esc_html__( 'Cost', 'purchasedesk-for-woocommerce' ) );
		echo '</tr></thead><tbody>';

		if ( ! $rows ) {
			printf(
				'<tr><td colspan="8" class="pdwc-empty">%s</td></tr>',
				esc_html__( 'No stock-managed products match. Turn on Manage stock on a product and it appears here.', 'purchasedesk-for-woocommerce' )
			);
		}

		foreach ( $rows as $row ) {
			$id = (int) $row['id'];

			echo '<tr>';

			printf(
				'<th scope="row" class="check-column"><input type="checkbox" name="rows[]" value="%s" aria-label="%s" /></th>',
				esc_attr( (string) $id ),
				esc_attr(
					sprintf(
						/* translators: %s: product name. */
						__( 'Select %s', 'purchasedesk-for-woocommerce' ),
						$row['name']
					)
				)
			);

			$edit = get_edit_post_link( $row['is_variation'] ? (int) wp_get_post_parent_id( $id ) : $id );
			printf(
				'<td>%s%s</td>',
				$edit
					? '<a href="' . esc_url( $edit ) . '"><strong>' . esc_html( $row['name'] ) . '</strong></a>'
					: '<strong>' . esc_html( $row['name'] ) . '</strong>',
				$row['sku'] ? '<br /><code>' . esc_html( $row['sku'] ) . '</code>' : ''
			);

			printf( '<td>%s</td>', esc_html( (string) $row['stock'] ) );

			printf(
				'<td><input type="number" name="reorder_point[%1$s]" value="%2$s" placeholder="%4$s" min="0" step="any" class="small-text" aria-label="%3$s" /></td>',
				esc_attr( (string) $id ),
				esc_attr( $row['reorder_point'] ),
				esc_attr__( 'Reorder point', 'purchasedesk-for-woocommerce' ),
				esc_attr( $row['parent_point'] )
			);

			printf(
				'<td><input type="number" name="min_order_qty[%1$s]" value="%2$s" min="0" step="%4$s" class="small-text" aria-label="%3$s" /></td>',
				esc_attr( (string) $id ),
				esc_attr( $row['min_order_qty'] ),
				esc_attr__( 'Default order quantity', 'purchasedesk-for-woocommerce' ),
				esc_attr( Number::step( (float) $row['min_order_qty'] ) )
			);

			printf(
				'<td><select name="supplier_id[%s]" aria-label="%s">',
				esc_attr( (string) $id ),
				esc_attr__( 'Supplier', 'purchasedesk-for-woocommerce' )
			);
			foreach ( Suppliers::options( (int) $row['supplier_id'] ) as $value => $label ) {
				$value = ( '' === $value ) ? '0' : $value;
				printf(
					'<option value="%s"%s>%s</option>',
					esc_attr( $value ),
					selected( (string) $row['supplier_id'], $value, false ),
					esc_html( $label )
				);
			}
			echo '</select></td>';

			printf(
				'<td><input type="text" name="supplier_sku[%1$s]" value="%2$s" class="small-text" aria-label="%3$s" /></td>',
				esc_attr( (string) $id ),
				esc_attr( $row['supplier_sku'] ),
				esc_attr__( 'Supplier SKU', 'purchasedesk-for-woocommerce' )
			);

			printf(
				'<td><input type="text" name="cost[%1$s]" value="%2$s" class="small-text" aria-label="%3$s" /></td>',
				esc_attr( (string) $id ),
				esc_attr( null === $row['cost'] ? '' : wc_format_localized_price( (float) $row['cost'] ) ),
				esc_attr__( 'Cost per unit', 'purchasedesk-for-woocommerce' )
			);

			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	/** @param array $filters The set the query above was built from. */
	private function pager( int $total, int $paged, int $pages, array $filters ): void {
		echo '<div class="tablenav"><div class="tablenav-pages">';

		printf(
			'<span class="displaying-num">%s</span>',
			esc_html(
				sprintf(
					/* translators: %s: number of products. */
					_n( '%s product', '%s products', $total, 'purchasedesk-for-woocommerce' ),
					number_format_i18n( $total )
				)
			)
		);

		if ( $pages > 1 ) {
			$base = $this->url(
				array_filter(
					array(
						's'          => (string) $filters['search'],
						'supplier'   => (int) $filters['supplier_id'],
						'unplanned'  => empty( $filters['unplanned'] ) ? '' : '1',
						'unsupplied' => empty( $filters['unsupplied'] ) ? '' : '1',
					)
				)
			);

			echo ' <span class="pagination-links">';
			if ( $paged > 1 ) {
				printf( '<a class="prev-page button" href="%s">&lsaquo;</a> ', esc_url( add_query_arg( 'paged', $paged - 1, $base ) ) );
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
				printf( ' <a class="next-page button" href="%s">&rsaquo;</a>', esc_url( add_query_arg( 'paged', $paged + 1, $base ) ) );
			}
			echo '</span>';
		}

		echo '</div></div>';
	}

	private function notice_key(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice key on a capability-gated page.
		return isset( $_GET['pdwc_notice'] ) ? sanitize_key( wp_unslash( $_GET['pdwc_notice'] ) ) : '';
	}

	private function url( array $args ): string {
		return add_query_arg(
			array_merge(
				array(
					'page' => $this->core->slug(),
					'view' => 'planning',
				),
				$args
			),
			admin_url( 'admin.php' )
		);
	}
}
