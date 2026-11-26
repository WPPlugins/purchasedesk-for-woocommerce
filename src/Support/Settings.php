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

	/** The settings a host may take off the screen; see hidden(). */
	private const HIDEABLE = array( 'default_status', 'list_per_page' );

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
		$defaults = self::own_defaults();

		/**
		 * Settings another plugin keeps on this screen: key => default.
		 *
		 * Only ADDS keys. A key this plugin already owns keeps its own default,
		 * so nothing outside can change how a store that never opened the
		 * screen behaves. The added key is stored, posted and read like any
		 * other; draw its row on purchasedesk_settings_rows and give it its
		 * shape on purchasedesk_settings_sanitize.
		 *
		 * @param array<string, mixed> $extra Empty by default.
		 */
		$extra = (array) apply_filters( 'purchasedesk_settings_defaults', array() );

		return $defaults + $extra;
	}

	/**
	 * This plugin's own settings: key => default.
	 *
	 * @return array<string, mixed>
	 */
	private static function own_defaults(): array {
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

	/**
	 * Settings the screen does not draw, by key.
	 *
	 * For a host that decides one of them itself (it opens every order as a
	 * draft, it pages the list on a screen of its own): a control that changes
	 * nothing is worse than no control. A hidden setting keeps the value it has.
	 *
	 * Only the keys in HIDEABLE can be hidden - the ones whose row the screen
	 * knows how to leave out. Any other key is ignored here, so that "hidden"
	 * never means "still drawn, and reset on save". To make another setting
	 * hideable, add it to the list together with the guard around its row
	 * (Admin\Screens::settings()).
	 *
	 * @return string[]
	 */
	public static function hidden(): array {
		/**
		 * Keys of the settings to leave off the settings screen.
		 *
		 * @param string[] $keys Empty by default.
		 */
		$asked = array_map( 'strval', (array) apply_filters( 'purchasedesk_settings_hidden', array() ) );

		return array_values( array_intersect( self::HIDEABLE, $asked ) );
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
	 * @return bool False when a posted number was refused and kept its old value.
	 */
	public function save( array $raw ): bool {
		$clean    = array();
		$before   = $this->all();
		$hidden   = self::hidden();
		$rejected = false;

		foreach ( self::defaults() as $key => $default ) {
			// Who may receive stock is the one setting that restricts the people
			// who can open this screen. Saved by anyone short of an administrator,
			// it kept nothing: a shop manager restricted to "Administrators only"
			// chose "Shop managers" here, saved, and received (live check of 1.0.16,
			// two runs). Only an administrator changes it, through any caller -
			// the screen, a host's screen, a script - and a save by anyone else
			// keeps what is stored, whether the field was posted or not.
			if ( 'receive_cap' === $key && ! self::may_set_receive_cap() ) {
				$clean[ $key ] = $before[ $key ] ?? $default;
				continue;
			}

			// Not on the screen, so not in the post: it keeps what it has. Falling
			// through to the default below would reset it on every save. A value
			// that IS posted (the host's own screen, a script) is validated and
			// saved like any other.
			if ( in_array( $key, $hidden, true ) && ! array_key_exists( $key, $raw ) ) {
				$clean[ $key ] = $before[ $key ] ?? $default;
				continue;
			}

			if ( ! array_key_exists( $key, $raw ) ) {
				$clean[ $key ] = $default;
				continue;
			}

			switch ( $key ) {
				case 'po_pad':
				case 'list_per_page':
					// absint() turned "-5" into 5 and "12abc" into 12, saved under
					// "Settings saved." Text that is not a whole number keeps the
					// stored value; a real number past the range is still brought
					// to its nearest end (the field's own min/max say the same).
					$range = 'po_pad' === $key ? array( 1, 10 ) : array( 5, 200 );
					$whole = Number::whole( (string) $raw[ $key ] );
					if ( null === $whole ) {
						$clean[ $key ] = $before[ $key ] ?? $default;
						$rejected      = true;
					} else {
						$clean[ $key ] = max( $range[0], min( $range[1], $whole ) );
					}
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

		/**
		 * The settings about to be stored, after this plugin's own validation.
		 *
		 * For the keys added on purchasedesk_settings_defaults: they arrive here
		 * as plain sanitized text and leave in whatever shape their owner gives
		 * them. Only those keys are taken back from the filter - this plugin's
		 * own settings keep the values validated above, and a key that is not in
		 * the defaults is never stored.
		 *
		 * @param array<string, mixed> $clean  Validated settings.
		 * @param array<string, mixed> $raw    The posted values.
		 * @param array<string, mixed> $before The settings before this save.
		 */
		$filtered = (array) apply_filters( 'purchasedesk_settings_sanitize', $clean, $raw, $before );
		$added    = array_diff_key( self::defaults(), self::own_defaults() );
		$clean    = array_intersect_key( $filtered, $added ) + $clean;

		$this->core->options()->set( self::KEY, $clean );
		self::$cache = null;

		/**
		 * Fires after the settings were saved.
		 *
		 * @param array<string, mixed> $before The settings before this save.
		 * @param array<string, mixed> $clean  The settings now.
		 */
		do_action( 'purchasedesk_settings_saved', $before, $clean );

		return ! $rejected;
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

	/**
	 * May the current user change who receives stock (receive_cap)?
	 *
	 * An administrator, by default: the setting narrows who can post stock
	 * changes, so the people it narrows must not be able to widen it again
	 * (save() keeps the stored value for anyone else, and the screen greys the
	 * choice). One answer for both, so the screen never offers what the save
	 * then drops.
	 *
	 * A host whose own role makes this decision - a store owner who runs the
	 * shop's settings without being a WordPress administrator - answers here.
	 */
	public static function may_set_receive_cap(): bool {
		/**
		 * Whether the current user may change who can receive stock.
		 *
		 * @param bool $may True for an administrator (manage_options).
		 */
		return (bool) apply_filters( 'purchasedesk_can_set_receive_cap', current_user_can( 'manage_options' ) );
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
