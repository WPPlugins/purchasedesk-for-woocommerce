<?php
/**
 * Plugin Name:       PurchaseDesk – Suppliers, Purchase Orders & Cost of Goods for WooCommerce
 * Plugin URI:        https://erenlabs.net/plugins/purchasedesk/
 * Description:       Buy stock the way you sell it. Raise purchase orders, keep supplier records, receive goods (fully or partially) and let WooCommerce stock and product cost update in one step. Pro adds weighted-average costing, reorder automation, purchase reports and a printable order.
 * Version:           1.0.22
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   11.4
 * Author:            Eren Labs
 * Author URI:        https://erenlabs.net
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       purchasedesk-for-woocommerce
 * Domain Path:       /languages
 *
 * The MARKETING title, restored after approval. wordpress.org derives the
 * directory SLUG from this header, so the submission ran with the short
 * "PurchaseDesk for WooCommerce" instead: the long title would have generated
 * purchasedesk-purchase-orders-suppliers-cost-for-woocommerce and burned the
 * verified-free purchasedesk-for-woocommerce. The slug is permanent; the
 * display name is not. Never shorten this back without checking the slug is
 * already assigned (ledger row P3-1 in docs/WPORG-REVIEW.md).
 *
 *
 * @package ErenLabs\PurchaseDesk
 */

defined( 'ABSPATH' ) || exit;

// defined() guards: the free and Pro builds are separate installable artifacts
// of the SAME plugin. Freemius leaves both installed while it switches a site
// over, and a merchant can install both by hand — WordPress then loads both main
// files in one process, at FILE LOAD, long before the plugins_loaded yield
// (Core::should_boot) can decide which one wins. Held by
// tools/assert-coactivation-safe.sh.
if ( ! defined( 'PURCHASEDESK_VERSION' ) ) {
	define( 'PURCHASEDESK_VERSION', '1.0.22' );
	define( 'PURCHASEDESK_FILE', __FILE__ );
	define( 'PURCHASEDESK_DIR', plugin_dir_path( __FILE__ ) );
	define( 'PURCHASEDESK_URL', plugin_dir_url( __FILE__ ) );
}

// Pro artifact marker: defined at FILE LOAD (before plugins_loaded) so a
// co-installed free build yields via Core::should_boot(). The value is this
// file's path so the pro plugin recognises itself and still boots. The free
// build ships without the premium folder, so it never defines the constant.
if ( file_exists( __DIR__ . '/src/Premium/Loader__premium_only.php' ) && ! defined( 'PURCHASEDESK_FOR_WOOCOMMERCE_PRO_ACTIVE' ) ) {
	define( 'PURCHASEDESK_FOR_WOOCOMMERCE_PRO_ACTIVE', __FILE__ );
}

// Composer autoload (built artifact ships its own; dev uses monorepo vendor).
$purchasedesk_autoload = __DIR__ . '/vendor/autoload.php';
if ( is_readable( $purchasedesk_autoload ) ) {
	require $purchasedesk_autoload;
} else {
	// A build without vendor/ would otherwise be a silent no-op — say so.
	add_action(
		'admin_notices',
		static function () {
			if ( current_user_can( 'manage_options' ) ) {
				printf(
					'<div class="notice notice-error"><p>%s</p></div>',
					esc_html__( 'PurchaseDesk for WooCommerce: vendor/autoload.php is missing — this is an incomplete build. Reinstall the plugin from a release zip (or run composer install in development).', 'purchasedesk-for-woocommerce' )
				);
			}
		}
	);
}

// Licensing/updates for the paid build. Dormant (a pure no-op) until the
// Freemius product exists and its id + public key are defined — see the file's
// header and docs/FREEMIUS.md.
//
// Not loaded when a host product bundles this code as a module and says so
// (Bootstrap::embedded()): licensing is then the host's, and the SDK folder
// need not even be present.
if ( ! ( defined( 'PURCHASEDESK_EMBEDDED' ) && PURCHASEDESK_EMBEDDED ) ) {
	require_once __DIR__ . '/includes/freemius-init.php';
}

// Uninstall cleanup. The wp.org build is removed through the root
// uninstall.php; the paid build must not ship that file (Freemius rejects any
// upload containing it), so it reaches the SAME routine through Freemius's
// own after_uninstall action. Without this, uninstalling the paid build left
// every table and option on the site.
require_once __DIR__ . '/includes/uninstall-cleanup.php';

if ( function_exists( 'purchasedesk_fs' ) ) {
	$purchasedesk_fs_instance = purchasedesk_fs();
	if ( $purchasedesk_fs_instance ) {
		$purchasedesk_fs_instance->add_action( 'after_uninstall', 'purchasedesk_uninstall_cleanup' );
	}
	unset( $purchasedesk_fs_instance );
}

// Translations. WordPress serves directory language packs just in time, but the
// catalogs bundled under /languages (see .keep-bundled-catalogs) need one explicit
// load: WP_LANG_DIR/plugins/ first so an official pack always wins, filed under the
// current locale key (WP 6.5+ stores translations per locale). load_plugin_textdomain()
// is deliberately not used (wp.org discourages it; ledger R1-3).
add_action(
	'init',
	static function () {
		$domain = 'purchasedesk-for-woocommerce';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- 'plugin_locale' is a core hook, re-applied here because the core loader is not called.
		$locale = apply_filters( 'plugin_locale', determine_locale(), $domain );
		if ( 'en_US' === $locale ) {
			return; // English is the source text; there is no catalog to load.
		}
		foreach ( array( WP_LANG_DIR . '/plugins/', PURCHASEDESK_DIR . 'languages/' ) as $dir ) {
			$mofile = $dir . $domain . '-' . $locale . '.mo';
			if ( file_exists( $mofile ) ) {
				load_textdomain( $domain, $mofile, determine_locale() );
				// No stop here: the next catalog is loaded BEHIND this one and answers
				// only for what this one lacks. A language pack from WordPress.org has
				// the free strings as they were when it was built; without the bundled
				// catalog behind it, every Pro string and every newer one stayed English.
			}
		}
	},
	0
);

// Boot. Only this plugin's own namespace is referenced here, so the scoper never has to
// touch the main file. All core references live under src/ (which Strauss rewrites).
if ( class_exists( '\\ErenLabs\\PurchaseDesk\\Bootstrap' ) ) {
	register_activation_hook( __FILE__, array( '\\ErenLabs\\PurchaseDesk\\Bootstrap', 'activate' ) );
	\ErenLabs\PurchaseDesk\Bootstrap::init( __FILE__ );
}
