<?php
/**
 * Freemius bootstrap — dormant until the product exists in the dashboard.
 *
 * Freemius sells and serves ONLY the premium build; the free build ships to
 * wp.org from our own pipeline. Until a product id and public key exist, this
 * file is a deliberate no-op: the plugin is fully functional without it, the
 * free zip bundles no SDK, and readme.txt must therefore carry NO
 * "== External services ==" claim (a readme claim has to be true of the zip).
 *
 * TO ACTIVATE (see docs/FREEMIUS.md for the traps — read it first):
 *   1. Create the product in the Freemius dashboard; note its id + public key.
 *   2. Define both in the main plugin file, above the require of this file:
 *      (The PUBLIC key is safe in the repo. The SECRET key is NEVER committed —
 *      it is injected into the deployment zip locally, after CI.)
 *   3. Bundle the SDK at freemius/ and add the External-services section to
 *      readme.txt IN THE SAME COMMIT, or assert-free-clean check 10 fails.
 *
 * @package ErenLabs\PurchaseDesk
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'purchasedesk_fs' ) ) {

	/**
	 * The Freemius instance, or null while the integration is dormant.
	 *
	 * Callers must tolerate null — that is what keeps the plugin working before
	 * the product exists, and after a site disables the SDK.
	 *
	 * @return \Freemius|null
	 */
	function purchasedesk_fs() {
		global $purchasedesk_fs;

		if ( isset( $purchasedesk_fs ) ) {
			return $purchasedesk_fs;
		}

		$sdk = __DIR__ . '/../freemius/start.php';

		// The product id and PUBLIC key are not secrets — they ship in every copy of
		// the plugin and identify it to Freemius. The SECRET key is the one that
		// never enters this repo; it is injected into the pro zip locally, after CI.
		// Same shape as the sibling plugins that already sell.
		if ( ! is_readable( $sdk ) ) {
			$purchasedesk_fs = null;

			return null;
		}

		require_once $sdk;

		$purchasedesk_fs = fs_dynamic_init(
			array(
				'id'                             => '37806',
				'slug'                           => 'purchasedesk-for-woocommerce',
				'type'                           => 'plugin',
				'public_key'                     => 'pk_173175faa19dbb13ded23f3f20120',
				// Driven by the pro marker constant, which only the pro build
				// defines (see the main file's @premium-only block).
				'is_premium'                     => false,
				'premium_suffix'                 => 'Pro',
				'has_premium_version'            => true,
				'has_addons'                     => false,
				'has_paid_plans'                 => true,
				// We ship the free build to wp.org ourselves.
				'is_org_compliant'               => true,
				// Eren Labs Store Suite. One bundle licence activates every plugin in
				// it: the SDK loops the bundle's products and applies the same key to
				// each installed sibling (class-freemius.php activate_bundle_license).
				// The auto-activation flag is read off the plugin the key was pasted
				// INTO, which is why all six carry it, not just one.
				'bundle_id'                      => '38966',
				'bundle_public_key'              => 'pk_ff75e90c07b2d247fd5d5efe26e16',
				'bundle_license_auto_activation' => true,
				'menu'                           => array(
					'slug'       => 'purchasedesk-for-woocommerce',
					'first-path' => 'admin.php?page=purchasedesk-for-woocommerce',
					'account'    => true,
					'contact'    => true,
					'support'    => false,
				),
			)
		);

		// Menu policy: the SDK's pricing app is English-only, so we ship our own
		// localized Upgrade page and only borrow the SDK's checkout route; and
		// the direct-support Contact page is part of the paid offering — free
		// users get the community forum through Help & FAQ. The five sibling
		// plugins have gated 'contact' this way since they started selling;
		// this one shipped without the branch, so its free build offered a
		// paid-tier support channel the plugin does not staff.
		$purchasedesk_fs->add_filter(
			'is_submenu_visible',
			static function ( $visible, $id ) {
				if ( 'pricing' === $id ) {
					return false;
				}

				if ( 'contact' === $id ) {
					// Asked through our OWN filter, never the licensing SDK's
					// entitlement API. This file ships inside the free zip, and
					// assert-free-clean check 2 rejects every premium-detection
					// call it finds in there -- by name, and it greps raw bytes,
					// so a comment naming one fails the build exactly as the call
					// would. That is why this note spells none of them out.
					// The free build therefore has no answer to give and the page
					// is not offered; the premium loader, which the free zip does
					// not contain, is what supplies one.
					return (bool) apply_filters( 'purchasedesk_paid_support', false );
				}

				return $visible;
			},
			10,
			2
		);

		return $purchasedesk_fs;
	}

	purchasedesk_fs();

	// Where Help & FAQ's support button goes. Free is the wp.org forum (the
	// screen's own default); a licensed build swaps in the in-admin contact
	// form, so nothing under src/ has to know the SDK exists. Entitlement comes
	// through the same filter the Contact submenu asks, and for the same reason.
	add_filter(
		'purchasedesk_support_url',
		static function ( $url ) {
			if ( ! apply_filters( 'purchasedesk_paid_support', false ) ) {
				return $url;
			}

			$fs = purchasedesk_fs();

			return ( $fs && method_exists( $fs, 'contact_url' ) ) ? (string) $fs->contact_url() : $url;
		}
	);

	// Point the in-plugin Upgrade CTA at the real CHECKOUT once the SDK is live.
	//
	// Deliberately NOT $fs->get_upgrade_url(): in the SDK that is a one-line
	// wrapper for pricing_url(), i.e. the SDK's own pricing page — which THIS
	// file hides a few lines above, and which is hard-English anyway. The
	// checkout OVERLAY is what carries the buyer's opt-in context, and that
	// context is what auto-activates the licence after purchase; the hosted page
	// does not do that part. (docs/FREEMIUS.md — QVP's comment on the same line
	// reads "never to get_upgrade_url()".)
	//
	// The SDK also hardcodes manage_options on its pricing submenu, so a shop
	// manager following the link gets a 403. Anyone without that capability is
	// sent to the hosted checkout instead, which needs no admin page at all.
	add_filter(
		'purchasedesk_upgrade_url',
		static function ( $url ) {
			$fs = purchasedesk_fs();

			if ( ! $fs ) {
				return $url;
			}

			// Locale for the checkout chrome: the buyer should not switch
			// languages at the moment they are asked for a card.
			$purchasedesk_lang = substr( (string) get_user_locale(), 0, 2 );

			if ( ! current_user_can( 'manage_options' ) ) {
				return method_exists( $fs, 'checkout_url' )
					// The literal, not WP_FS__PERIOD_ANNUALLY: this branch must not depend
					// on an SDK-internal constant name being loaded, and on PHP 8.1 an
					// undefined constant is a fatal Error on the money path.
					? $fs->checkout_url( 'annual' )
					: $url;
			}

			return add_query_arg(
				array(
					'page'          => 'purchasedesk-for-woocommerce-pricing',
					'checkout'      => 'true',
					'plan_name'     => 'pro',
					'billing_cycle' => 'annual',
					'language'      => $purchasedesk_lang,
				),
				admin_url( 'admin.php' )
			);
		}
	);
}
