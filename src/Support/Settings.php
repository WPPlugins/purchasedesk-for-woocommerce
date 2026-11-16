<?php
/**
 * Plugin settings.
 *
 * Every value is slug-scoped through Core::options(), so uninstall's
 * prefix-delete reaches all of them without a manual key list, and two factory
 * plugins can never collide.
 *
 * Defaults are chosen so a store that never opens this screen still gets the
 * behaviour it would have picked: costs update on receipt, receiving is open to
 * whoever can manage the shop, and the barcode keys are the ones the rest of
 * the WooCommerce ecosystem already writes.
 *
 * @package ErenLabs\PurchaseDesk
 */

namespace ErenLabs\PurchaseDesk\Support;

use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Core;

defined( 'ABSPATH' ) || exit;

final class Settings {

	public const KEY = 'settings';

	/** @var Core */
	private $core;

	/** @var array<string, mixed>|null */
	private static $cache = null;

	public function __construct( Core $core ) {
		$this->core = $core;
	}

	/**
	 * @return array<string, mixed>
	 *
	 * Every key here MUST be read somewhere. `barcode_key` and `low_stock_only`
	 * used to live in this list and were rendered as controls that no code
	 * consulted — an option that changes nothing is a lie the settings screen
	 * tells the shop owner, so they were removed rather than left as decoration.
	 */
	public static function defaults(): array {
		return array(
			'po_prefix'      => 'PO-',
			'po_pad'         => 5,
			'default_status' => 'draft',
			'update_cost'    => 'yes',
			'receive_cap'    => 'manage_woocommerce',
			'list_per_page'  => 25,
			// The buyer block on purchase orders; empty means the store name and
			// the WooCommerce store address (Data\Document::buyer_lines()).
			'po_buyer'       => '',
			'po_prices'      => 'yes',
		);
	}

	/** @return array<string, mixed> */
	public function all(): array {
		if ( null === self::$cache ) {
			$stored      = (array) $this->core->options()->get( self::KEY, array() );
			self::$cache = wp_parse_args( $stored, self::defaults() );
		}

		return self::$cache;
	}

	/** @return mixed */
	public function get( string $key ) {
		$all = $this->all();

		return $all[ $key ] ?? null;
	}

	public function is( string $key ): bool {
		return 'yes' === $this->get( $key );
	}

	/**
	 * Persist a posted settings payload. Unknown keys are dropped rather than
	 * stored — the option must never become a dumping ground for stray input.
	 *
	 * @param array $raw Already-unslashed request data.
	 */
	public function save( array $raw ): void {
		$clean = array();

		foreach ( self::defaults() as $key => $default ) {
			if ( ! array_key_exists( $key, $raw ) ) {
				$clean[ $key ] = $default;
				continue;
			}

			switch ( $key ) {
				case 'po_pad':
					$clean[ $key ] = max( 1, min( 10, absint( $raw[ $key ] ) ) );
					break;
				case 'list_per_page':
					$clean[ $key ] = max( 5, min( 200, absint( $raw[ $key ] ) ) );
					break;
				case 'update_cost':
				case 'po_prices':
					$clean[ $key ] = 'yes' === $raw[ $key ] ? 'yes' : 'no';
					break;
				case 'po_buyer':
					// Several lines (name, address, VAT or business ID): the text
					// sanitizer below would fold them into one.
					$clean[ $key ] = sanitize_textarea_field( (string) $raw[ $key ] );
					break;
				case 'default_status':
					$clean[ $key ] = in_array( $raw[ $key ], array( 'draft', 'ordered' ), true ) ? $raw[ $key ] : 'draft';
					break;
				case 'receive_cap':
					// Only offer caps that actually exist on this site, so a typo
					// cannot lock the owner out of their own receiving screen.
					$clean[ $key ] = array_key_exists( $raw[ $key ], self::receive_caps() ) ? $raw[ $key ] : 'manage_woocommerce';
					break;
				default:
					$clean[ $key ] = sanitize_text_field( (string) $raw[ $key ] );
			}
		}

		$this->core->options()->set( self::KEY, $clean );
		self::$cache = null;
	}

	/**
	 * May the current user post a stock change — a goods receipt or an
	 * adjustment?
	 *
	 * This is what makes the "Who can receive stock" setting real. It shipped
	 * as a dropdown that changed nothing: the screens and handlers all fell back
	 * to `manage_woocommerce`, so a shop owner who chose *Administrators only*
	 * was told they had restricted receiving when they had not.
	 *
	 * An administrator is never locked out, whatever the setting says —
	 * otherwise a mis-set option would strand the only person who can fix it.
	 */
	public function can_receive(): bool {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		$required = (string) $this->get( 'receive_cap' );

		// A site that saved a capability we no longer offer falls back rather than
		// testing a string nothing recognises.
		if ( ! array_key_exists( $required, self::receive_caps() ) ) {
			$required = 'manage_woocommerce';
		}

		return current_user_can( $required );
	}

	/** Capabilities a store may reasonably require for receiving. */
	/**
	 * Who may change stock.
	 *
	 * These are NARROWING choices, not granting ones: reaching any PurchaseDesk
	 * screen already requires the plugin's own capability, which activation grants
	 * to administrators. An `edit_products` option used to sit here promising
	 * "anyone who can edit products" — a user holding only that capability never
	 * sees the menu, cannot open a screen and is refused by every handler, so the
	 * setting could not do what it said. A setting that renders but changes
	 * nothing is a lie; the honest fix was to remove the choice.
	 */
	public static function receive_caps(): array {
		return array(
			'manage_woocommerce' => __( 'Shop managers and administrators', 'purchasedesk-for-woocommerce' ),
			'manage_options'     => __( 'Administrators only', 'purchasedesk-for-woocommerce' ),
		);
	}

	/** Build a purchase-order reference from the configured format. */
	public function reference_for( int $order_id ): string {
		return $this->get( 'po_prefix' ) . str_pad( (string) $order_id, (int) $this->get( 'po_pad' ), '0', STR_PAD_LEFT );
	}
}
