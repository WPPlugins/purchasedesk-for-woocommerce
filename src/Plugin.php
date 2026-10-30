<?php
/**
 * The product: wiring only. Screens live in Admin\, data in Data\, the stock
 * write in Stock\Receiver.
 *
 * @package ErenLabs\PurchaseDesk
 */

namespace ErenLabs\PurchaseDesk;

use ErenLabs\PurchaseDesk\Admin\Actions;
use ErenLabs\PurchaseDesk\Admin\Dashboard;
use ErenLabs\PurchaseDesk\Admin\HelpPage;
use ErenLabs\PurchaseDesk\Admin\ImportScreen;
use ErenLabs\PurchaseDesk\Admin\PlanningScreen;
use ErenLabs\PurchaseDesk\Admin\Screens;
use ErenLabs\PurchaseDesk\Admin\Review;
use ErenLabs\PurchaseDesk\Data\Suppliers;
use ErenLabs\PurchaseDesk\Product\Fields;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Core;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem\Cost;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem\Suite;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	/** @var Core */
	private $core;

	public function __construct( Core $core ) {
		$this->core = $core;
	}

	public function run(): void {
		// Self-heal: a plugin uploaded by FTP never fires the activation hook, so
		// the schema would otherwise be missing with no way to notice.
		Bootstrap::migrations( $this->core )->run();

		add_action( 'init', array( Suppliers::class, 'register' ) );

		Suite::register_module(
			$this->core->slug(),
			array(
				'name'     => 'PurchaseDesk',
				'version'  => $this->core->version(),
				'provides' => array( 'purchasing', 'suppliers', 'cost' ),
			)
		);

		// Keep the shared cost mirror honest when the merchant edits a cost in
		// WooCommerce's own product editor rather than here. Without this the
		// mirror rots and sibling plugins report against a stale number.
		add_action( 'woocommerce_update_product', array( Cost::class, 'sync_mirror' ), 20 );
		add_action( 'woocommerce_update_product_variation', array( Cost::class, 'sync_mirror' ), 20 );

		( new Fields( $this->core ) )->register();
		( new Actions( $this->core ) )->register();

		// The review ask lives behind its own behavioural gate; wiring it here
		// keeps it out of the front end entirely.
		if ( is_admin() ) {
			new Review( $this->core );
		}

		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'menu_icon' ) );

		// Premium entry point — loaded by FILE PATH, never by class_exists on a
		// namespace: the whole premium folder is physically absent from the
		// free build, and a path check degrades gracefully.
		if ( is_readable( __DIR__ . '/Premium/Loader__premium_only.php' ) ) {
			require __DIR__ . '/Premium/Loader__premium_only.php';
		}
	}

	/** The capability every screen and handler is gated on. */
	public function cap(): string {
		$own = $this->core->id( 'manage' );

		// Activation grants the custom cap; a manual FTP install never ran it, so
		// fall back rather than locking the shop owner out of their own data.
		if ( current_user_can( $own ) ) {
			return $own;
		}

		return current_user_can( 'manage_woocommerce' ) ? 'manage_woocommerce' : 'manage_options';
	}

	public function menu(): void {
		$slug = $this->core->slug();

		add_menu_page(
			__( 'PurchaseDesk', 'purchasedesk-for-woocommerce' ),
			__( 'PurchaseDesk', 'purchasedesk-for-woocommerce' ),
			$this->cap(),
			$slug,
			array( $this, 'render' ),
			'none', // Painted by assets/menu.css — see menu_icon().
			56
		);

		add_submenu_page(
			$slug,
			__( 'Dashboard', 'purchasedesk-for-woocommerce' ),
			__( 'Dashboard', 'purchasedesk-for-woocommerce' ),
			$this->cap(),
			$slug,
			array( $this, 'render' )
		);

		add_submenu_page(
			$slug,
			__( 'Purchase orders', 'purchasedesk-for-woocommerce' ),
			__( 'Purchase orders', 'purchasedesk-for-woocommerce' ),
			$this->cap(),
			'admin.php?page=' . $slug . '&view=orders',
			''
		);

		add_submenu_page(
			$slug,
			__( 'Suppliers', 'purchasedesk-for-woocommerce' ),
			__( 'Suppliers', 'purchasedesk-for-woocommerce' ),
			$this->cap(),
			'admin.php?page=' . $slug . '&view=suppliers',
			''
		);

		add_submenu_page(
			$slug,
			__( 'Planning', 'purchasedesk-for-woocommerce' ),
			__( 'Planning', 'purchasedesk-for-woocommerce' ),
			$this->cap(),
			'admin.php?page=' . $slug . '&view=planning',
			''
		);

		add_submenu_page(
			$slug,
			__( 'Reorder', 'purchasedesk-for-woocommerce' ),
			__( 'Reorder', 'purchasedesk-for-woocommerce' ),
			$this->cap(),
			'admin.php?page=' . $slug . '&view=reorder',
			''
		);

		add_submenu_page(
			$slug,
			__( 'Stock adjustments', 'purchasedesk-for-woocommerce' ),
			__( 'Adjustments', 'purchasedesk-for-woocommerce' ),
			$this->cap(),
			'admin.php?page=' . $slug . '&view=adjustments',
			''
		);

		add_submenu_page(
			$slug,
			__( 'Import and export', 'purchasedesk-for-woocommerce' ),
			__( 'Import / Export', 'purchasedesk-for-woocommerce' ),
			$this->cap(),
			'admin.php?page=' . $slug . '&view=import',
			''
		);

		add_submenu_page(
			$slug,
			__( 'Settings', 'purchasedesk-for-woocommerce' ),
			__( 'Settings', 'purchasedesk-for-woocommerce' ),
			$this->cap(),
			'admin.php?page=' . $slug . '&view=settings',
			''
		);

		// Ships in BOTH builds: it deflects support for both, and the free build
		// is the one whose support arrives on a public forum.
		add_submenu_page(
			$slug,
			__( 'Help & FAQ', 'purchasedesk-for-woocommerce' ),
			__( 'Help & FAQ', 'purchasedesk-for-woocommerce' ),
			$this->cap(),
			'admin.php?page=' . $slug . '&view=help',
			''
		);

		// Pro modules (Reports, …) add their own submenus here via this action —
		// so the free build carries no entry for a screen it does not ship.
		do_action( 'purchasedesk_admin_menu', $slug, $this->cap() );

		// The one Pro pointer the free build is allowed: the Upgrade page. Hidden
		// once a licence is active (the pro build's Core::can returns true).
		if ( ! $this->core->can( 'pro' ) ) {
			add_submenu_page(
				$slug,
				__( 'Upgrade', 'purchasedesk-for-woocommerce' ),
				__( 'Upgrade', 'purchasedesk-for-woocommerce' ),
				$this->cap(),
				'admin.php?page=' . $slug . '&view=upgrade',
				''
			);
		}
	}

	/**
	 * The branded menu icon, on every admin screen — the menu itself is
	 * everywhere. It is a real enqueued stylesheet, never markup printed from
	 * `admin_head` (wp.org rejects that), and the SVG inside it is URL-encoded
	 * rather than base64 because core's svg-painter repaints base64 icons into
	 * a flat square.
	 */
	public function menu_icon(): void {
		$this->core->assets()->style( 'menu', 'assets/menu.css' );
	}

	public function assets( string $hook ): void {
		if ( 'toplevel_page_' . $this->core->slug() !== $hook ) {
			return;
		}

		$assets = $this->core->assets();
		$assets->style( 'admin', 'assets/admin.css' );
		$handle = $assets->script( 'admin', 'assets/admin.js', array( 'wp-a11y' ) );

		wp_localize_script(
			$handle,
			'purchasedeskAdmin',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'action'      => $this->core->id( 'search_products' ),
				'nonce'       => wp_create_nonce( $this->core->nonce_action( 'search' ) ),
				// The store's own money formatting. Without these the running
				// total parsed "12,50" as 12 and printed a bare number, so the
				// figure on screen disagreed with the one in the database in
				// every comma-decimal locale.
				'decimalSep'  => wc_get_price_decimal_separator(),
				'thousandSep' => wc_get_price_thousand_separator(),
				'decimals'    => wc_get_price_decimals(),
				'currency'    => get_woocommerce_currency_symbol(),
				'priceFormat' => get_woocommerce_price_format(),
				// Saving runs quantities through wc_stock_amount(): intval()
				// unless the store filters it (some filter it to round() or to
				// floatval for fractional stock). Probe the live rule so the
				// running total rounds exactly the way the save will.
				'qtyMode'     => self::stock_amount_mode(),
				'i18n'        => array(
					'confirmDelete'     => __( 'Remove this?', 'purchasedesk-for-woocommerce' ),
					'searching'         => __( 'Searching…', 'purchasedesk-for-woocommerce' ),
					'noResults'         => __( 'No product matched.', 'purchasedesk-for-woocommerce' ),
					'inStock'           => __( 'in stock', 'purchasedesk-for-woocommerce' ),
					'noStock'           => __( 'stock not tracked', 'purchasedesk-for-woocommerce' ),
					'onOrder'           => __( 'already on order', 'purchasedesk-for-woocommerce' ),
					'scanNone'          => __( 'That code is not on this order.', 'purchasedesk-for-woocommerce' ),
					'scanAdded'         => __( 'Scanned', 'purchasedesk-for-woocommerce' ),
					'resultsFound'      => __( 'products found', 'purchasedesk-for-woocommerce' ),
					'allSelected'       => __( 'All rows on this page selected.', 'purchasedesk-for-woocommerce' ),
					'allCleared'        => __( 'Selection cleared.', 'purchasedesk-for-woocommerce' ),
					'bulkNothing'       => __( 'Tick at least one purchase order and pick a bulk action first.', 'purchasedesk-for-woocommerce' ),
					/* translators: %s: number of purchase orders. */
					'confirmBulkDelete' => __( 'Delete %s purchase orders? Receipts already recorded against them are kept.', 'purchasedesk-for-woocommerce' ),
				),
			)
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen routing on a capability-gated page.
		if ( isset( $_GET['view'] ) && 'upgrade' === sanitize_key( wp_unslash( $_GET['view'] ) ) ) {
			$assets->style( 'upgrade', 'assets/upgrade.css' );
		}
	}

	/**
	 * How wc_stock_amount() turns a fractional quantity into the stored one on
	 * THIS store: 'float' (kept), 'round', 'ceil' or 'trunc' (core's intval).
	 * Two probes tell them apart: 1.5 and 1.4.
	 */
	private static function stock_amount_mode(): string {
		$half  = (float) wc_stock_amount( 1.5 );
		$under = (float) wc_stock_amount( 1.4 );
		if ( 1.5 === $half ) {
			return 'float';
		}
		if ( 2.0 === $under ) {
			return 'ceil';
		}
		return 2.0 === $half ? 'round' : 'trunc';
	}

	/**
	 * One callback, query-string routing. Reading `view` needs sanitizing but no
	 * nonce: the whole page is capability-gated and nothing here changes state.
	 */
	public function render(): void {
		if ( ! current_user_can( $this->cap() ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen routing on a capability-gated page.
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'dashboard';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen routing on a capability-gated page.
		$id = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;

		$screens = new Screens( $this->core );

		switch ( $view ) {
			case 'dashboard':
				( new Dashboard( $this->core ) )->render();
				break;
			case 'orders':
				$screens->orders();
				break;
			case 'suppliers':
				$screens->suppliers();
				break;
			case 'supplier':
				$screens->supplier( $id );
				break;
			case 'order':
				$screens->order( $id );
				break;
			case 'planning':
				( new PlanningScreen( $this->core ) )->render();
				break;
			case 'reorder':
				$screens->reorder();
				break;
			case 'adjustments':
				$screens->adjustments();
				break;
			case 'import':
				( new ImportScreen( $this->core ) )->render();
				break;
			case 'settings':
				$screens->settings();
				break;
			case 'help':
				( new HelpPage( $this->core ) )->render();
				break;
			case 'upgrade':
				$screens->upgrade();
				break;
			default:
				// Give a Pro module a chance to own an unknown view (its own screen);
				// this is a neutral extension point, not a lock. Falls back to the
				// order list when nothing claims it.
				if ( ! apply_filters( 'purchasedesk_render_view', false, $view, $id, $this->core ) ) {
					$screens->orders();
				}
		}
	}
}
