<?php
/**
 * The CSV import screen: upload, look, then commit.
 *
 * Two steps on purpose. Step one parses and matches and shows the merchant what
 * WOULD change; nothing is written. Step two writes exactly that. The parsed
 * file rides a per-user transient between the two, so re-checking a different
 * column mapping never asks for the file again.
 *
 * @package ErenLabs\PurchaseDesk
 */

namespace ErenLabs\PurchaseDesk\Admin;

use ErenLabs\PurchaseDesk\Data\Export;
use ErenLabs\PurchaseDesk\Data\Import;
use ErenLabs\PurchaseDesk\Data\Suppliers;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Core;

defined( 'ABSPATH' ) || exit;

final class ImportScreen {

	/** @var Core */
	private $core;

	public function __construct( Core $core ) {
		$this->core = $core;
	}

	/** Where a parsed-but-not-yet-committed file lives, per user. */
	public function stash_key(): string {
		return $this->core->id( 'import_' ) . get_current_user_id();
	}

	public function render(): void {
		$screens = new Screens( $this->core );

		echo '<div class="wrap pdwc-wrap">';
		printf( '<h1>%s</h1>', esc_html__( 'Import and export', 'purchasedesk-for-woocommerce' ) );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen routing on a capability-gated page.
		$notice = isset( $_GET['pdwc_notice'] ) ? sanitize_key( wp_unslash( $_GET['pdwc_notice'] ) ) : '';
		$screens->render_notice( $notice );

		$stash = get_transient( $this->stash_key() );

		if ( is_array( $stash ) && ! empty( $stash['rows'] ) && ! empty( $stash['committing'] ) ) {
			$this->progress( $stash );
		} elseif ( is_array( $stash ) && ! empty( $stash['rows'] ) ) {
			$this->preview( $stash );
		} else {
			$this->upload_form();
		}

		echo '</div>';
	}

	/* --------------------------------------------------------------------- *
	 * Step 1 — the file
	 * --------------------------------------------------------------------- */

	private function upload_form(): void {
		echo '<p class="pdwc-sub">';
		esc_html_e(
			'Bring cost, supplier and reorder settings in from a spreadsheet. Nothing is written until you have seen exactly what will change.',
			'purchasedesk-for-woocommerce'
		);
		echo '</p>';

		echo '<div class="pdwc-card">';

		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( $this->core->nonce_action( 'import_upload' ) );
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $this->core->id( 'import_upload' ) ) );

		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row"><label for="pdwc-import-file">'
			. esc_html__( 'CSV file', 'purchasedesk-for-woocommerce' ) . '</label></th><td>';
		echo '<input type="file" name="file" id="pdwc-import-file" accept=".csv,text/csv,text/plain" required />';
		echo '<p class="description">';
		printf(
			/* translators: %s: maximum number of rows. */
			esc_html__( 'Up to %s rows. The first line must be a header row; column names are matched automatically and you can correct them on the next screen.', 'purchasedesk-for-woocommerce' ),
			esc_html( number_format_i18n( Import::MAX_ROWS ) )
		);
		echo '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Suppliers', 'purchasedesk-for-woocommerce' ) . '</th><td>';
		echo '<label><input type="checkbox" name="create_suppliers" value="1" /> '
			. esc_html__( 'Create suppliers named in the file that do not exist yet', 'purchasedesk-for-woocommerce' )
			. '</label>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="pdwc-import-format">'
			. esc_html__( 'Numbers', 'purchasedesk-for-woocommerce' ) . '</label></th><td>';
		$this->format_select( 'auto' );
		echo '<p class="description">'
			. esc_html__( 'Leave this on automatic unless a value comes out wrong in the preview — "1.234" alone cannot be told from "1234" without knowing the convention.', 'purchasedesk-for-woocommerce' )
			. '</p>';
		echo '</td></tr>';

		echo '</tbody></table>';

		printf(
			'<p><button type="submit" class="button button-primary">%s</button></p>',
			esc_html__( 'Check the file', 'purchasedesk-for-woocommerce' )
		);
		echo '</form>';

		echo '</div>';

		// A worked example beats a column list — most support threads on every
		// competing importer are "what should my headers be".
		echo '<div class="pdwc-card">';
		printf( '<h2>%s</h2>', esc_html__( 'What the file looks like', 'purchasedesk-for-woocommerce' ) );
		echo '<p class="pdwc-sub">'
			. esc_html__( 'Only the SKU column is required. Leave out any column you do not want to change; an empty cell is left alone, never cleared.', 'purchasedesk-for-woocommerce' )
			. '</p>';

		echo '<table class="wp-list-table widefat striped"><thead><tr>';
		foreach ( array( 'sku', 'cost', 'supplier', 'supplier_sku', 'reorder_point', 'min_order_qty' ) as $column ) {
			printf( '<th>%s</th>', esc_html( $column ) );
		}
		echo '</tr></thead><tbody><tr>';
		foreach ( array( 'BLU-001', '12.50', 'Acme Supplies', 'ACM-77', '8', '24' ) as $value ) {
			printf( '<td>%s</td>', esc_html( $value ) );
		}
		echo '</tr></tbody></table>';
		echo '</div>';

		$this->export_card();
	}

	/**
	 * Your records, back out again.
	 *
	 * Deliberately in the FREE tier and deliberately on this page: a merchant who
	 * can put data in but must pay to get it out has been taken hostage, and this
	 * plugin's whole claim is that its numbers live where anything can read them.
	 */
	private function export_card(): void {
		echo '<div class="pdwc-card">';
		printf( '<h2>%s</h2>', esc_html__( 'Export your records', 'purchasedesk-for-woocommerce' ) );
		echo '<p class="pdwc-sub">'
			. esc_html__( 'Your purchase orders, what arrived and every stock movement, as CSV. These are your records — take them whenever you want, to a spreadsheet, an accountant, or another system.', 'purchasedesk-for-woocommerce' )
			. '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( $this->core->nonce_action( 'export_records' ) );
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $this->core->id( 'export_records' ) ) );

		printf(
			'<label class="screen-reader-text" for="pdwc-export-set">%s</label>',
			esc_html__( 'What to export', 'purchasedesk-for-woocommerce' )
		);
		echo '<select name="set" id="pdwc-export-set">';
		foreach ( Export::sets() as $key => $label ) {
			printf( '<option value="%s">%s</option>', esc_attr( $key ), esc_html( $label ) );
		}
		echo '</select> ';

		printf(
			'<button type="submit" class="button">%s</button>',
			esc_html__( 'Download CSV', 'purchasedesk-for-woocommerce' )
		);
		echo '</form>';
		echo '</div>';
	}

	/* --------------------------------------------------------------------- *
	 * Step 2 — the dry run
	 * --------------------------------------------------------------------- */

	private function preview( array $stash ): void {
		$header  = (array) ( $stash['header'] ?? array() );
		$rows    = (array) ( $stash['rows'] ?? array() );
		$map     = Import::sanitize_map( (array) ( $stash['map'] ?? array() ), count( $header ) );
		$create  = ! empty( $stash['create_suppliers'] );
		$format  = Import::sanitize_format( $stash['format'] ?? 'auto' );
		$plan    = Import::analyse( $rows, $map, $create, $format );
		$counts  = $plan['counts'];
		$fields  = Import::fields();
		$sample  = array_slice( $plan['rows'], 0, Import::PREVIEW_ROWS );
		$total   = count( $plan['rows'] );
		$ready   = (int) $counts['update'];
		$blocked = -1 === $map['match'];

		// A preview of a file you cannot identify is not a preview. Say which file
		// this is and when it arrived — an hour-long stash outlives the memory of
		// having uploaded it.
		if ( ! empty( $stash['name'] ) ) {
			echo '<p class="pdwc-sub">';
			printf(
				/* translators: 1: file name, 2: human-readable time difference, e.g. "12 minutes". */
				esc_html__( 'Checking %1$s, uploaded %2$s ago.', 'purchasedesk-for-woocommerce' ),
				'<strong>' . esc_html( (string) $stash['name'] ) . '</strong>',
				esc_html( human_time_diff( (int) ( $stash['at'] ?? time() ) ) )
			);
			echo '</p>';
		}

		if ( ! empty( $stash['truncated'] ) ) {
			echo '<div class="notice notice-warning inline"><p>';
			printf(
				/* translators: %s: maximum number of rows. */
				esc_html__( 'The file is longer than %s rows. Only the first rows were read — split the file and import it in parts.', 'purchasedesk-for-woocommerce' ),
				esc_html( number_format_i18n( Import::MAX_ROWS ) )
			);
			echo '</p></div>';
		}

		// --- what would happen -------------------------------------------
		echo '<div class="pdwc-tiles">';
		$this->tile( __( 'Rows read', 'purchasedesk-for-woocommerce' ), number_format_i18n( $total ), '' );
		$this->tile( __( 'Will update', 'purchasedesk-for-woocommerce' ), number_format_i18n( $ready ), 'good' );
		$this->tile( __( 'Nothing to change', 'purchasedesk-for-woocommerce' ), number_format_i18n( (int) $counts['skip'] ), '' );
		$this->tile( __( 'Cannot import', 'purchasedesk-for-woocommerce' ), number_format_i18n( (int) $counts['error'] ), $counts['error'] ? 'bad' : '' );
		if ( $create && $counts['new_sups'] ) {
			$this->tile( __( 'New suppliers', 'purchasedesk-for-woocommerce' ), number_format_i18n( (int) $counts['new_sups'] ), 'warn' );
		}
		echo '</div>';

		// --- column mapping ------------------------------------------------
		echo '<div class="pdwc-card">';
		printf( '<h2>%s</h2>', esc_html__( 'Columns', 'purchasedesk-for-woocommerce' ) );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( $this->core->nonce_action( 'import_step' ) );
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $this->core->id( 'import_step' ) ) );

		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( $fields as $field => $label ) {
			printf(
				'<tr><th scope="row"><label for="pdwc-map-%1$s">%2$s%3$s</label></th><td>',
				esc_attr( $field ),
				esc_html( $label ),
				'match' === $field ? ' <span class="pdwc-req">*</span>' : ''
			);

			printf( '<select name="map[%s]" id="pdwc-map-%s">', esc_attr( $field ), esc_attr( $field ) );
			printf( '<option value="-1">%s</option>', esc_html__( '— not in this file —', 'purchasedesk-for-woocommerce' ) );
			foreach ( $header as $i => $column_label ) {
				printf(
					'<option value="%1$d"%2$s>%3$s</option>',
					(int) $i,
					selected( $map[ $field ], (int) $i, false ),
					esc_html( '' !== $column_label ? $column_label : sprintf( /* translators: %d: column number. */ __( 'Column %d', 'purchasedesk-for-woocommerce' ), $i + 1 ) )
				);
			}
			echo '</select></td></tr>';
		}

		echo '<tr><th scope="row">' . esc_html__( 'Suppliers', 'purchasedesk-for-woocommerce' ) . '</th><td>';
		printf(
			'<label><input type="checkbox" name="create_suppliers" value="1"%s /> %s</label>',
			checked( $create, true, false ),
			esc_html__( 'Create suppliers named in the file that do not exist yet', 'purchasedesk-for-woocommerce' )
		);
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="pdwc-import-format">'
			. esc_html__( 'Numbers', 'purchasedesk-for-woocommerce' ) . '</label></th><td>';
		$this->format_select( $format );
		echo '</td></tr>';

		echo '</tbody></table>';

		echo '<p>';
		printf(
			'<button type="submit" class="button" name="pdwc_import" value="recheck">%s</button> ',
			esc_html__( 'Re-check with these columns', 'purchasedesk-for-woocommerce' )
		);
		// Same form, second named submit: the selects above travel with EITHER
		// button, so what the merchant sees is always what gets written.
		printf(
			'<button type="submit" class="button button-primary" name="pdwc_import" value="commit"%1$s>%2$s</button>',
			$blocked ? ' disabled' : '',
			esc_html(
				sprintf(
					/* translators: %s: number of products. */
					_n( 'Import %s product', 'Import %s products', $ready, 'purchasedesk-for-woocommerce' ),
					number_format_i18n( $ready )
				)
			)
		);
		echo '</p>';
		echo '</form>';
		echo '</div>';

		if ( $blocked ) {
			echo '<div class="notice notice-error inline"><p>'
				. esc_html__( 'Point the "SKU or barcode" row at a column before importing — that is how each line finds its product.', 'purchasedesk-for-woocommerce' )
				. '</p></div>';
		}

		// --- the rows ------------------------------------------------------
		echo '<div class="pdwc-card">';
		printf(
			'<h2>%s</h2>',
			esc_html(
				sprintf(
					/* translators: 1: number of rows shown, 2: total rows. */
					__( 'Preview — first %1$s of %2$s rows', 'purchasedesk-for-woocommerce' ),
					number_format_i18n( count( $sample ) ),
					number_format_i18n( $total )
				)
			)
		);

		echo '<table class="wp-list-table widefat striped"><thead><tr>';
		printf( '<th>%s</th>', esc_html__( 'Line', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Product', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Will be written', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Result', 'purchasedesk-for-woocommerce' ) );
		echo '</tr></thead><tbody>';

		foreach ( $sample as $row ) {
			echo '<tr>';
			printf( '<td>%s</td>', esc_html( number_format_i18n( (int) $row['line'] ) ) );

			printf(
				'<td><strong>%s</strong><br /><span class="pdwc-sub">%s</span></td>',
				esc_html( '' !== $row['product'] ? $row['product'] : '—' ),
				esc_html( $row['code'] )
			);

			printf( '<td>%s</td>', wp_kses_post( $this->changes( $row ) ) );

			if ( 'error' === $row['action'] ) {
				printf(
					'<td class="pdwc-neg">%s</td>',
					esc_html( implode( ' ', $row['errors'] ) )
				);
			} elseif ( 'skip' === $row['action'] ) {
				printf( '<td class="pdwc-sub">%s</td>', esc_html__( 'Nothing to change', 'purchasedesk-for-woocommerce' ) );
			} else {
				printf( '<td class="pdwc-pos">%s</td>', esc_html__( 'Ready', 'purchasedesk-for-woocommerce' ) );
			}

			echo '</tr>';
		}

		echo '</tbody></table>';

		if ( $total > count( $sample ) && $counts['error'] > 0 ) {
			echo '<p class="pdwc-sub">'
				. esc_html__( 'Rows further down the file may also have problems; the counts above cover every row, not just the ones shown.', 'purchasedesk-for-woocommerce' )
				. '</p>';
		}

		echo '</div>';

		// --- discard ------------------------------------------------------
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pdwc-inline-form pdwc-inline">';
		wp_nonce_field( $this->core->nonce_action( 'import_cancel' ) );
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $this->core->id( 'import_cancel' ) ) );
		printf(
			'<button type="submit" class="button-link">%s</button>',
			esc_html__( 'Discard this file and upload a different one', 'purchasedesk-for-woocommerce' )
		);
		echo '</form>';
	}

	/**
	 * Mid-import: how far it has got, and a form that carries on.
	 *
	 * The continuation is a real form with a real button, auto-submitted by
	 * admin.js when JavaScript is available. Without JS the merchant clicks it —
	 * slower, but it finishes, which a spinner-only design would not.
	 */
	private function progress( array $stash ): void {
		$total  = count( (array) $stash['rows'] );
		$offset = min( $total, (int) ( $stash['offset'] ?? 0 ) );
		$counts = (array) ( $stash['counts'] ?? array() );
		$pct    = $total > 0 ? (int) floor( ( $offset / $total ) * 100 ) : 100;

		echo '<div class="pdwc-card">';
		printf( '<h2>%s</h2>', esc_html__( 'Importing…', 'purchasedesk-for-woocommerce' ) );

		echo '<p>';
		printf(
			/* translators: 1: rows done, 2: total rows. */
			esc_html__( '%1$s of %2$s rows.', 'purchasedesk-for-woocommerce' ),
			esc_html( number_format_i18n( $offset ) ),
			esc_html( number_format_i18n( $total ) )
		);
		echo ' ';
		printf(
			/* translators: %s: number of products. */
			esc_html( _n( '%s product updated so far.', '%s products updated so far.', (int) ( $counts['updated'] ?? 0 ), 'purchasedesk-for-woocommerce' ) ),
			esc_html( number_format_i18n( (int) ( $counts['updated'] ?? 0 ) ) )
		);
		echo '</p>';

		printf(
			'<div class="pdwc-progress"><span class="pdwc-progress-fill" style="width:%d%%"></span></div>',
			(int) $pct
		);

		echo '<p class="pdwc-sub">'
			. esc_html__( 'Leave this page open. Nothing is lost if you close it — reopening Import carries on from here.', 'purchasedesk-for-woocommerce' )
			. '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-pdwc-autosubmit>';
		wp_nonce_field( $this->core->nonce_action( 'import_step' ) );
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $this->core->id( 'import_step' ) ) );
		echo '<input type="hidden" name="pdwc_import" value="commit" />';
		printf(
			'<button type="submit" class="button button-primary">%s</button>',
			esc_html__( 'Continue', 'purchasedesk-for-woocommerce' )
		);
		echo '</form>';

		echo '</div>';
	}

	/** How the file writes its numbers — the one thing a parser cannot always infer. */
	private function format_select( string $selected ): void {
		echo '<select name="number_format" id="pdwc-import-format">';
		foreach ( Import::formats() as $key => $label ) {
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $key ),
				selected( $selected, $key, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
	}

	/** The per-row "here is what lands on the product" cell. */
	private function changes( array $row ): string {
		$values = (array) $row['values'];
		if ( ! $values ) {
			return '<span class="pdwc-sub">—</span>';
		}

		$parts = array();

		if ( array_key_exists( 'cost', $values ) ) {
			/* translators: %s: formatted money amount. */
			$parts[] = sprintf( esc_html__( 'cost %s', 'purchasedesk-for-woocommerce' ), wp_kses_post( wc_price( (float) $values['cost'] ) ) );
		}

		if ( isset( $values['supplier_id'] ) ) {
			/* translators: %s: supplier name. */
			$parts[] = sprintf( esc_html__( 'supplier %s', 'purchasedesk-for-woocommerce' ), esc_html( Suppliers::name( (int) $values['supplier_id'] ) ) );
		}

		if ( isset( $values['supplier_new'] ) ) {
			$parts[] = sprintf(
				/* translators: %s: supplier name. */
				esc_html__( 'supplier %s (new)', 'purchasedesk-for-woocommerce' ),
				esc_html( $values['supplier_new'] )
			);
		}

		if ( isset( $values['supplier_sku'] ) ) {
			/* translators: %s: supplier SKU. */
			$parts[] = sprintf( esc_html__( 'supplier SKU %s', 'purchasedesk-for-woocommerce' ), esc_html( $values['supplier_sku'] ) );
		}

		if ( array_key_exists( 'reorder_point', $values ) ) {
			/* translators: %s: quantity. */
			$parts[] = sprintf( esc_html__( 'reorder at %s', 'purchasedesk-for-woocommerce' ), esc_html( wc_format_localized_decimal( $values['reorder_point'] ) ) );
		}

		if ( array_key_exists( 'min_order_qty', $values ) ) {
			/* translators: %s: quantity. */
			$parts[] = sprintf( esc_html__( 'order %s at a time', 'purchasedesk-for-woocommerce' ), esc_html( wc_format_localized_decimal( $values['min_order_qty'] ) ) );
		}

		return implode( ', ', $parts );
	}

	/** One KPI tile, same markup the dashboard uses. */
	private function tile( string $label, string $value, string $tone ): void {
		printf(
			'<div class="pdwc-tile%1$s"><span class="pdwc-tile-label">%2$s</span><span class="pdwc-tile-value">%3$s</span></div>',
			$tone ? ' pdwc-tile--' . esc_attr( $tone ) : '',
			esc_html( $label ),
			esc_html( $value )
		);
	}
}
