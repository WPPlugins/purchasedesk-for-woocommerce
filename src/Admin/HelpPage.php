<?php
/**
 * Help & FAQ — the answers that would otherwise arrive as support mail.
 *
 * Ships in BOTH builds, because it deflects support for both. Every answer
 * states what the build it ships in does, completely, and stops there: the
 * Upgrade page is the one place that says what the paid tier adds. So the two
 * paid SECTIONS live inside a premium region, and so does the wording of the
 * three answers that go on to name the paid tier (emailing an order, variable
 * products, what cost a receipt writes) - see sections(). The free artifact
 * carries no locked screen, no greyed control and no sentence about a feature
 * it cannot serve.
 *
 * Native <details> accordions, no JavaScript and no images: the screen has to
 * work on the day something else on the site is broken, which is the day
 * somebody actually opens it.
 *
 * @package ErenLabs\PurchaseDesk
 */

namespace ErenLabs\PurchaseDesk\Admin;

use ErenLabs\PurchaseDesk\Data\Suppliers;
use ErenLabs\PurchaseDesk\Data\Tables;
use ErenLabs\PurchaseDesk\Support\Settings;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Core;

defined( 'ABSPATH' ) || exit;

final class HelpPage {

	/** The community forum. Free support lives here, and so does the plugin. */
	private const FORUM = 'https://wordpress.org/support/plugin/purchasedesk-for-woocommerce/';

	/** @var Core */
	private $core;

	public function __construct( Core $core ) {
		$this->core = $core;
	}

	/**
	 * Where "I need help" goes.
	 *
	 * Free is the wp.org forum. The paid build swaps in the in-admin contact
	 * form through this filter (includes/freemius-init.php), the same way the
	 * Upgrade page gets its checkout route — so nothing under src/ has to know
	 * the licensing SDK exists.
	 */
	private function support_url(): string {
		return (string) apply_filters( 'purchasedesk_support_url', self::FORUM );
	}

	public function render(): void {
		echo '<div class="wrap pdwc-wrap pdwc-help">';

		printf( '<h1 class="wp-heading-inline">%s</h1>', esc_html__( 'Help & FAQ', 'purchasedesk-for-woocommerce' ) );
		printf(
			' <a href="%s" class="page-title-action">%s</a>',
			esc_url( $this->url( array() ) ),
			esc_html__( 'Back to the dashboard', 'purchasedesk-for-woocommerce' )
		);

		printf(
			'<p class="pdwc-help-intro">%s</p>',
			esc_html__( 'Everything support gets asked, answered once. Nothing here is a summary of somewhere else — if an answer sends you to a screen, it names the screen.', 'purchasedesk-for-woocommerce' )
		);

		echo '<div class="pdwc-help-cols">';

		echo '<div class="pdwc-help-main">';
		foreach ( $this->sections() as $title => $items ) {
			printf(
				'<h2 class="pdwc-help-section">%s <span class="pdwc-help-count">%s</span></h2>',
				esc_html( $title ),
				esc_html( number_format_i18n( count( $items ) ) )
			);

			foreach ( $items as $qa ) {
				echo '<details class="pdwc-faq">';
				printf( '<summary>%s</summary>', esc_html( $qa[0] ) );
				echo '<div class="pdwc-faq-answer">';
				foreach ( (array) $qa[1] as $paragraph ) {
					printf( '<p>%s</p>', esc_html( $paragraph ) );
				}
				echo '</div></details>';
			}
		}
		echo '</div>';

		echo '<div class="pdwc-help-side">';
		$this->still_stuck();
		$this->quick_links();
		$this->snapshot();
		echo '</div>';

		echo '</div>';
		echo '</div>';
	}

	/* --------------------------------------------------------------------- *
	 * Side column
	 * --------------------------------------------------------------------- */

	private function still_stuck(): void {
		echo '<div class="pdwc-panel pdwc-help-card">';
		printf( '<h2>%s</h2>', esc_html__( 'Still stuck?', 'purchasedesk-for-woocommerce' ) );
		printf(
			'<p class="pdwc-sub">%s</p>',
			esc_html__( 'Say which screen you were on, what you expected and what happened instead, and paste the snapshot below. That usually halves the back-and-forth.', 'purchasedesk-for-woocommerce' )
		);

		printf(
			'<p><a class="button button-primary" href="%s" target="_blank" rel="noopener">%s</a></p>',
			esc_url( $this->support_url() ),
			esc_html__( 'Open the support forum', 'purchasedesk-for-woocommerce' )
		);
		printf(
			'<p class="pdwc-sub">%s</p>',
			esc_html__( 'Free support is on the WordPress.org forum, and we read it.', 'purchasedesk-for-woocommerce' )
		);
		echo '</div>';
	}

	private function quick_links(): void {
		$links = array(
			'orders'      => __( 'Purchase orders', 'purchasedesk-for-woocommerce' ),
			'suppliers'   => __( 'Suppliers', 'purchasedesk-for-woocommerce' ),
			'planning'    => __( 'Planning', 'purchasedesk-for-woocommerce' ),
			'reorder'     => __( 'Reorder', 'purchasedesk-for-woocommerce' ),
			'adjustments' => __( 'Stock adjustments', 'purchasedesk-for-woocommerce' ),
			'import'      => __( 'Import and export', 'purchasedesk-for-woocommerce' ),
			'settings'    => __( 'Settings', 'purchasedesk-for-woocommerce' ),
		);

		echo '<div class="pdwc-panel pdwc-help-card">';
		printf( '<h2>%s</h2>', esc_html__( 'Every screen', 'purchasedesk-for-woocommerce' ) );
		echo '<ul class="pdwc-help-links">';
		foreach ( $links as $view => $label ) {
			printf(
				'<li><a href="%s">%s</a></li>',
				esc_url( $this->url( array( 'view' => $view ) ) ),
				esc_html( $label )
			);
		}
		echo '</ul></div>';
	}

	/**
	 * One copy-paste block with what a support thread always has to ask for.
	 *
	 * Deliberately contains no site URL, no e-mail address and no customer or
	 * supplier data — versions, switch positions and row counts only, so it can
	 * be pasted into a public forum without a second thought.
	 */
	private function snapshot(): void {
		global $wpdb;

		$settings = ( new Settings( $this->core ) )->all();
		$theme    = wp_get_theme();

		$hpos = 'no';
		if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$hpos = 'yes';
		}

		$counts = array();
		foreach ( array(
			'orders'      => Tables::orders(),
			'lines'       => Tables::lines(),
			'receipts'    => Tables::receipts(),
			'adjustments' => Tables::adjustments(),
		) as $label => $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- support snapshot: a cached row count is the wrong number to paste into a support thread.
			$counts[] = $label . '=' . (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
		}
		// wp_count_posts(), not Suppliers::all(): this is a number for a support
		// thread, and hydrating every supplier post to count them is the kind of
		// query that makes a help screen slower than the problem it explains.
		$supplier_counts = (array) wp_count_posts( Suppliers::POST_TYPE );
		$counts[]        = 'suppliers=' . (int) ( $supplier_counts['publish'] ?? 0 );

		$lines   = array();
		$lines[] = 'PurchaseDesk ' . $this->core->version() . ' (' . ( $this->core->can( 'pro' ) ? 'Pro' : 'Free' ) . ')';
		$lines[] = 'WordPress ' . get_bloginfo( 'version' ) . ( is_multisite() ? ' (multisite)' : '' )
			. ' | WooCommerce ' . ( defined( 'WC_VERSION' ) ? WC_VERSION : '-' )
			. ' | PHP ' . PHP_VERSION;
		$lines[] = 'Theme: ' . $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' )
			. ' | Locale: ' . get_locale() . ' | HPOS: ' . $hpos;
		$lines[] = 'Settings: update_cost=' . ( $settings['update_cost'] ?? '-' )
			. ' default_status=' . ( $settings['default_status'] ?? '-' )
			. ' receive_cap=' . ( $settings['receive_cap'] ?? '-' );
		$lines[] = 'Data: ' . implode( ' ', $counts );

		echo '<div class="pdwc-panel pdwc-help-card">';
		printf( '<h2>%s</h2>', esc_html__( 'Support snapshot', 'purchasedesk-for-woocommerce' ) );
		printf(
			'<p class="pdwc-sub">%s</p>',
			esc_html__( 'Paste this into your support post. Versions, switch positions and row counts only — no site address, no customer or supplier details.', 'purchasedesk-for-woocommerce' )
		);
		printf(
			'<textarea class="pdwc-help-snapshot" rows="6" readonly>%s</textarea>',
			esc_textarea( implode( "\n", $lines ) )
		);
		echo '</div>';
	}

	/* --------------------------------------------------------------------- *
	 * The answers
	 * --------------------------------------------------------------------- */

	/**
	 * Section title => list of [ question, answer|answer[] ].
	 *
	 * Answers are plain text, escaped on output, and complete enough that the
	 * reader never needs a second source. An answer that ends in "see the
	 * documentation" is a support ticket with extra steps.
	 *
	 * @return array<string, array<int, array{0:string,1:string|string[]}>>
	 */
	private function sections(): array {
		$sections = array();

		// Three answers are worded per build. Each states what this build does
		// and stops; the paid build's wording, inside the region, goes on to say
		// what its tier adds.
		$send_answer     = __( 'Yes. The order — products, quantities and prices — is emailed from your own site, in the shop\'s language rather than yours.', 'purchasedesk-for-woocommerce' );
		$variable_answer = __( 'Yes — add the specific variation, not the parent, because a variable product holds no stock of its own. The picker only ever offers variations; a parent is not in the list at all. If you type a parent\'s own SKU the line is refused and the screen says to pick a variation. Receipts and adjustments record both the parent and the variation.', 'purchasedesk-for-woocommerce' );
		$cost_question   = __( 'What cost does a receipt write?', 'purchasedesk-for-woocommerce' );
		$cost_answer     = __( 'The price on the receipt — the last cost you paid.', 'purchasedesk-for-woocommerce' );

		$sections[ __( 'Getting started', 'purchasedesk-for-woocommerce' ) ] = array(
			array(
				__( 'What is the shortest path to a useful setup?', 'purchasedesk-for-woocommerce' ),
				__( 'Three steps, in this order: add a supplier under PurchaseDesk → Suppliers; give your products a cost, a supplier and a reorder point on the Planning grid (or import them from a spreadsheet); then raise your first purchase order. The dashboard shows those three steps until the first one is done.', 'purchasedesk-for-woocommerce' ),
			),
			array(
				__( 'Do I need to change anything in WooCommerce first?', 'purchasedesk-for-woocommerce' ),
				__( 'No. If a product is not stock-managed yet, receiving a delivery into it — or adjusting it — switches WooCommerce\'s stock management on for that product and starts counting from zero, so you can buy first and tidy the catalogue afterwards. The one thing that is refused is a variable parent, which holds no stock of its own: receive its variations instead.', 'purchasedesk-for-woocommerce' ),
			),
			array(
				__( 'What does the dashboard actually measure?', 'purchasedesk-for-woocommerce' ),
				__( 'Open orders and the units still owed on them, what is expected in the next seven days, what is already past its date, what has fallen to its reorder point, drafts nobody has sent, which supplier the open orders are sitting with, and the last stock movements. All of it is read live from your own tables at the moment you open the screen.', 'purchasedesk-for-woocommerce' ),
			),
			array(
				__( 'Does this change how WooCommerce stores stock?', 'purchasedesk-for-woocommerce' ),
				__( 'No. Stock is written through WooCommerce\'s own product API, exactly the way the product screen does it, so anything that listens for stock changes keeps working.', 'purchasedesk-for-woocommerce' ),
			),
		);

		$sections[ __( 'Purchase orders', 'purchasedesk-for-woocommerce' ) ] = array(
			array(
				__( 'What do the five statuses mean?', 'purchasedesk-for-woocommerce' ),
				__( 'Draft is raised but not sent, and counts as nothing: its lines are not "on order" anywhere. Ordered is placed and waiting. Partially received means some of it has arrived. Received means every line is complete. Cancelled is abandoned, and is never counted again.', 'purchasedesk-for-woocommerce' ),
			),
			array(
				__( 'Why does a draft not count as stock on the way?', 'purchasedesk-for-woocommerce' ),
				__( 'Because nobody has sent it. If drafts counted, the reorder list would stop asking for products that were never actually ordered — which is exactly how a shelf runs empty while the system says stock is coming. Move the order to Ordered when you send it, and it starts counting immediately.', 'purchasedesk-for-woocommerce' ),
			),
			array(
				__( 'Can I change the purchase-order numbering?', 'purchasedesk-for-woocommerce' ),
				__( 'Yes — PurchaseDesk → Settings sets the prefix and how many digits the number is padded to. The number itself comes from the database row, so two people pressing New order at the same moment can never collide on one.', 'purchasedesk-for-woocommerce' ),
			),
			array(
				__( 'Can I send the order to my supplier?', 'purchasedesk-for-woocommerce' ),
				$send_answer,
			),
			array(
				__( 'Does it work with variable products?', 'purchasedesk-for-woocommerce' ),
				$variable_answer,
			),
			array(
				__( 'What happens if I delete a purchase order?', 'purchasedesk-for-woocommerce' ),
				__( 'Its lines go with it. Goods receipts already recorded against it do NOT: each one describes stock that is still on your shelf, so deleting them would leave WooCommerce with a number nobody can explain. They are detached instead — the movement stays in the history, it just no longer points at an order that is gone. The confirmation tells you how many before you press it.', 'purchasedesk-for-woocommerce' ),
			),
		);

		$sections[ __( 'Receiving goods', 'purchasedesk-for-woocommerce' ) ] = array(
			array(
				__( 'Can I receive part of an order?', 'purchasedesk-for-woocommerce' ),
				__( 'Yes. Receive line by line, in any quantity; the order sits at Partially received until every line is complete. Receiving the same delivery twice cannot double-count, because each line records how much has already been posted.', 'purchasedesk-for-woocommerce' ),
			),
			array(
				__( 'I received the wrong quantity. Can I undo it?', 'purchasedesk-for-woocommerce' ),
				__( 'Yes. Reverse the receipt and both the stock level and the order go back to where they were. The reversal is written into the history as its own line rather than quietly editing the original, so the audit trail still shows what happened — including what the reversal does not undo, which the screen states before you confirm.', 'purchasedesk-for-woocommerce' ),
			),
			array(
				__( 'Is this what we call goods inwards?', 'purchasedesk-for-woocommerce' ),
				__( 'Yes. Goods inwards, goods receipt, a goods received note (GRN), booking in a delivery — the same job under different names. You raise an order, and when the boxes turn up you receive against it. Stock goes up, the cost is updated where the rest of your store can read it, and the receipt is logged with who booked it in, when, and at what price.', 'purchasedesk-for-woocommerce' ),
			),
			array(
				__( 'What is a stock adjustment, and when should I use one instead?', 'purchasedesk-for-woocommerce' ),
				__( 'A receipt is stock arriving against a purchase order. An adjustment is every other reason a number moves: damaged, lost or stolen, a customer return going back on the shelf, goods returned to the supplier, a recount, or a plain correction. Both are logged, and both show up in the dashboard\'s movement feed.', 'purchasedesk-for-woocommerce' ),
			),
			array(
				__( 'Who is allowed to receive stock?', 'purchasedesk-for-woocommerce' ),
				__( 'Shop managers and administrators by default; Settings can narrow it to administrators only. An administrator is never locked out whatever the setting says, so a mis-set option cannot strand the one person who can fix it.', 'purchasedesk-for-woocommerce' ),
			),
		);

		$sections[ __( 'Cost of goods', 'purchasedesk-for-woocommerce' ) ] = array(
			array(
				__( 'Where is the product cost stored?', 'purchasedesk-for-woocommerce' ),
				__( 'If WooCommerce\'s own Cost of Goods Sold feature is enabled (WooCommerce → Settings → Advanced → Features), that is the value PurchaseDesk writes. It also mirrors the cost to the meta keys established cost-of-goods plugins read, so reports elsewhere in your store agree with it.', 'purchasedesk-for-woocommerce' ),
			),
			array(
				__( 'I already track cost with another plugin. Do I have to migrate?', 'purchasedesk-for-woocommerce' ),
				__( 'No. PurchaseDesk reads the cost keys the WooCommerce ecosystem already uses, and prefers WooCommerce core\'s value when that feature is switched on. Existing costs show up on day one; there is nothing to import.', 'purchasedesk-for-woocommerce' ),
			),
			array(
				__( 'How do I add shipping and customs to the product cost (landed cost)?', 'purchasedesk-for-woocommerce' ),
				__( 'Type the total under the order lines, in "Freight, duty and other costs", before you receive. PurchaseDesk shares it over the lines by their value and adds each share to the unit cost: on an order worth 200 with 20 of freight, a product bought at 10 is booked at 11. The receipt history shows the landed figure, and your next order still starts from the price the supplier charges. Goods already received keep the cost they were booked at.', 'purchasedesk-for-woocommerce' ),
			),
			array(
				__( 'Can I stop receiving from changing the cost?', 'purchasedesk-for-woocommerce' ),
				__( 'Yes — Settings → Product cost → "Update the product cost when goods are received". Turn it off and receiving moves stock only; the cost stays whatever you typed. The receipt still records the price you paid, so the history is complete either way.', 'purchasedesk-for-woocommerce' ),
			),
			array(
				$cost_question,
				$cost_answer,
			),
		);

		$sections[ __( 'Reordering and planning', 'purchasedesk-for-woocommerce' ) ] = array(
			array(
				__( 'Why is my reorder list empty?', 'purchasedesk-for-woocommerce' ),
				__( 'Almost always because no reorder point has been set: a product without one can never appear on it. The dashboard says how many products are in that position and links straight to the filtered grid. The list also skips anything already covered by an open purchase order, and anything you have snoozed.', 'purchasedesk-for-woocommerce' ),
			),
			array(
				__( 'What is the Planning grid for?', 'purchasedesk-for-woocommerce' ),
				__( 'Setting reorder point, default order quantity and supplier for a whole page of products at once, plus cost and supplier SKU per row. The same five fields live on each product\'s own screen — this is the version that does not cost you one page load per product.', 'purchasedesk-for-woocommerce' ),
			),
			array(
				__( 'What does snoozing a product do?', 'purchasedesk-for-woocommerce' ),
				__( 'Hides it from the reorder list for a fortnight without touching its reorder point — for the case where you know why it is low and do not want to be told again every morning. Snoozed rows are still one toggle away.', 'purchasedesk-for-woocommerce' ),
			),
			array(
				__( 'Does the reorder list cover my whole catalogue?', 'purchasedesk-for-woocommerce' ),
				__( 'It scans up to two thousand reorder-pointed products, which is a deliberate ceiling so the screen stays fast on a large catalogue. A bigger shop can raise it with the purchasedesk_reorder_scan_cap filter.', 'purchasedesk-for-woocommerce' ),
			),
		);

		$sections[ __( 'Import, export and your data', 'purchasedesk-for-woocommerce' ) ] = array(
			array(
				__( 'Can I bring suppliers, costs and reorder points in from a spreadsheet?', 'purchasedesk-for-woocommerce' ),
				__( 'Yes. The CSV import covers cost, supplier, supplier SKU, reorder point and default order quantity, matched on SKU or barcode, and it runs a dry run first: you see row by row exactly what will change, with the numbers already read the way they will be written, before anything is saved.', 'purchasedesk-for-woocommerce' ),
			),
			array(
				__( 'My column headings are not in English. Will it still match them?', 'purchasedesk-for-woocommerce' ),
				__( 'It recognises the usual variants — cost price, purchase price, unit cost, COGS; vendor or manufacturer for supplier; reorder level, min stock, restock level. Anything it cannot place is shown on the dry run so you can map it yourself rather than discovering it afterwards.', 'purchasedesk-for-woocommerce' ),
			),
			array(
				__( 'What can I take back out?', 'purchasedesk-for-woocommerce' ),
				__( 'Purchase orders, their lines, every goods receipt and every stock adjustment, as CSV, in the free build, at any time. Nothing here is a paid export.', 'purchasedesk-for-woocommerce' ),
			),
			array(
				__( 'What happens to my data if I delete the plugin?', 'purchasedesk-for-woocommerce' ),
				array(
					__( 'Deleting PurchaseDesk removes what it created: its tables, its settings, its supplier records and the reorder-point and supplier links it wrote onto products. Export first if you want to keep the history.', 'purchasedesk-for-woocommerce' ),
					__( 'Product COST is deliberately left alone. It lives in WooCommerce\'s own field and in the shared meta keys the rest of the ecosystem reads, so it is not ours to delete on the way out. If you have both the free and the paid build on disk, removing one leaves the other\'s data untouched.', 'purchasedesk-for-woocommerce' ),
				),
			),
			array(
				__( 'Does anything leave my server?', 'purchasedesk-for-woocommerce' ),
				array(
					__( 'Your data does not. Suppliers, orders, costs and receipts stay in your own database, and no screen in this plugin sends any of it anywhere.', 'purchasedesk-for-woocommerce' ),
					// NOT inside an @premium-only region, and that is the point.
					// This plugin does not declare .freemius-pro-only, so the SDK
					// ships in BOTH builds and the free build initialises it. A
					// disclosure that only the paid build carried would leave the
					// free build answering "does anything leave my server?" with a
					// flat no while its own readme.txt discloses the opposite under
					// "External services" — which is the build that goes to
					// wordpress.org, and the one whose users were told nothing.
					__( 'One thing does, in both the free and the paid build: the plugin ships the SDK of Freemius, our licensing provider. In the paid build it checks the licence and delivers the updates; in the free build updates come from WordPress.org as usual, and the SDK is what accepts a licence key and draws the upgrade screens. If you accepted the opt-in on first activation it also receives basic site information — site address, WordPress and PHP versions, the plugin version and the administrator e-mail; if you skipped it, nothing is transmitted. No supplier, order, cost or receipt data is ever included, you can opt out at any time, and readme.txt says the same under "External services".', 'purchasedesk-for-woocommerce' ),
				),
			),
		);

		$sections[ __( 'When something looks wrong', 'purchasedesk-for-woocommerce' ) ] = array(
			array(
				__( 'A product will not appear in the order picker.', 'purchasedesk-for-woocommerce' ),
				__( 'One thing is left out on purpose: a variable parent, because it holds no stock — search for the variation instead. Anything else missing is a search miss. The picker matches on name, SKU and barcode and answers "No product matched." without saying why, so try the SKU if the name is not finding it. A product with stock management switched off IS offered: it is listed as "stock not tracked" until the first receipt, which switches counting on.', 'purchasedesk-for-woocommerce' ),
			),
			array(
				__( 'The dashboard number disagrees with the list it opens.', 'purchasedesk-for-woocommerce' ),
				__( 'It should not. A tile is a link only where the order list can show exactly the set it counted; the ones it cannot — units on the way, what is arriving inside seven days, late deliveries — are deliberately not links, and the panel underneath lists those rows instead. Two figures are cached for sixty seconds, the reorder count and the set-up gap counts, so a change you just made can take a minute to show; everything else is read live. If a figure is still wrong after a reload, that is worth a support post.', 'purchasedesk-for-woocommerce' ),
			),
			array(
				__( 'Stock moved but I cannot see who did it.', 'purchasedesk-for-woocommerce' ),
				__( 'Every receipt and every adjustment records the user, the time, the quantity and the stock level before and after. Goods receipts, with who booked them in, sit on the purchase order\'s own screen; adjustments, with who made them, are under PurchaseDesk → Stock adjustments; the dashboard shows the last dozen of both together. A product\'s own panel carries the shorter view — its last ten deliveries and what each one did to the cost. All of it exports as CSV.', 'purchasedesk-for-woocommerce' ),
			),
			array(
				__( 'Is it compatible with HPOS and current WooCommerce?', 'purchasedesk-for-woocommerce' ),
				__( 'Yes. The plugin declares High-Performance Order Storage compatibility, and its own data lives in its own tables rather than in WooCommerce\'s order storage, so neither setting changes anything here. The snapshot in this sidebar tells you which mode your site is on.', 'purchasedesk-for-woocommerce' ),
			),
			array(
				__( 'Does my shop manager need to be an administrator?', 'purchasedesk-for-woocommerce' ),
				__( 'No. PurchaseDesk grants its own capability on activation and falls back to the standard WooCommerce one, so any shop manager can work with orders and receipts. A site installed by copying files rather than through the installer never runs that grant — the fallback is what keeps it working anyway.', 'purchasedesk-for-woocommerce' ),
			),
		);

		return $sections;
	}

	private function url( array $args ): string {
		return add_query_arg(
			array_merge( array( 'page' => $this->core->slug() ), $args ),
			admin_url( 'admin.php' )
		);
	}
}
