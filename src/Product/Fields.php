<?php
/**
 * The cost and supplier fields on the product screen.
 *
 * This is the ecosystem contract made visible: the merchant types a number into
 * ONE field, and Stocktake's valuation, SalesDesk's margin report and
 * WooCommerce's own Cost of Goods Sold all read that same number. Nothing here
 * writes a private key — see docs/ECOSYSTEM.md and Hakki\WooCore\Ecosystem\Cost.
 *
 * @package ErenLabs\PurchaseDesk
 */

namespace ErenLabs\PurchaseDesk\Product;

use ErenLabs\PurchaseDesk\Data\Insights;
use ErenLabs\PurchaseDesk\Data\Suppliers;
use ErenLabs\PurchaseDesk\Support\Number;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Core;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem\Cost;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem\Suite;

defined( 'ABSPATH' ) || exit;

final class Fields {

	/** Form field names. Four-char prefix — wp.org rejects three. */
	private const F_COST         = 'pdwc_cost';
	private const F_SUPPLIER     = 'pdwc_supplier_id';
	private const F_SUPPLIER_SKU = 'pdwc_supplier_sku';
	private const F_REORDER      = 'pdwc_reorder_point';
	private const F_MIN_ORDER    = 'pdwc_min_order_qty';

	/**
	 * Variation-row field names, posted as name[loop]. They must NOT reuse the
	 * product-level names: once the Variations tab has loaded, both sets sit in
	 * the same post form, and PHP lets a later `pdwc_cost[0]` replace the scalar
	 * `pdwc_cost` with an array. sanitize_text_field() turns that array into '',
	 * so saving a variable product silently cleared the parent's cost, supplier
	 * SKU, reorder point and default order quantity.
	 */
	private const V_COST         = 'pdwc_var_cost';
	private const V_SUPPLIER_SKU = 'pdwc_var_supplier_sku';
	private const V_REORDER      = 'pdwc_var_reorder_point';
	private const V_MIN_ORDER    = 'pdwc_var_min_order_qty';

	/**
	 * What a cost box was DRAWN with, when the figure in it is not the
	 * product's own (see drawn_borrowed() and shows_borrowed()).
	 */
	private const F_COST_DRAWN = 'pdwc_cost_drawn';
	private const V_COST_DRAWN = 'pdwc_var_cost_drawn';

	/** Product meta for the reorder planning fields (read by Data\Reorder). */
	public const META_REORDER   = '_pdwc_reorder_point';
	public const META_MIN_ORDER = '_pdwc_min_order_qty';

	/** @var Core */
	private $core;

	/**
	 * Cost changes waiting for WooCommerce to persist the product.
	 *
	 * save_product() runs inside the product's own save, so it uses Cost::apply()
	 * -- which deliberately fires nothing, because at that moment the value is
	 * not stored yet and a listener reading the product back would see the old
	 * figure. The event still has to happen: the suite contract promises one for
	 * every successful write, and the variation screen already sends one. So the
	 * figures are parked here and announced once the save has landed.
	 *
	 * @var array<int, array{cost: float|null, old: float|null}>
	 */
	private $pending_cost = array();

	/** @var bool One "kept its previous value" message per save is enough. */
	private $rejected_shown = false;

	public function __construct( Core $core ) {
		$this->core = $core;
	}

	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );

		// Claim the cost input. owns_cost_field() compares against this filter, and
		// its default is our own slug - so without actually ANSWERING it, the
		// protocol never happens: every sibling asks, every sibling gets its own
		// slug back, and every sibling renders. The contract in docs/ECOSYSTEM.md
		// puts the input here ("purchasing is where cost comes from"), so say so
		// out loud, early enough that a sibling asking later hears it.
		add_filter( 'erenlabs_cost_field_owner', array( $this, 'claim_cost_field' ), 5 );

		add_action( 'woocommerce_product_options_inventory_product_data', array( $this, 'product_fields' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save_product' ) );

		// After Cost::sync_mirror (priority 20 in Plugin.php), so the shared keys
		// are already in step with core COGS by the time the suite is told.
		add_action( 'woocommerce_update_product', array( $this, 'announce_cost' ), 99 );

		add_action( 'woocommerce_variation_options_inventory', array( $this, 'variation_fields' ), 10, 3 );
		add_action( 'woocommerce_save_product_variation', array( $this, 'save_variation' ), 10, 2 );

		// WooCommerce's own Cost of goods field, when the core feature is on.
		// Core reads it with (float) wc_format_decimal(): "12abc" was stored as
		// 12, "abc" cleared the cost and "-5" was kept (live check of 1.0.17).
		// This plugin receives at that cost and reports on it, so a typo there
		// is ours to catch: the stored cost stays and the screen says why.
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'guard_core_cost' ), 1 );
		add_action( 'woocommerce_admin_process_variation_object', array( $this, 'guard_core_variation_cost' ), 1, 2 );
	}

	/**
	 * Keep the stored core cost when the product screen posted one that is not
	 * a number of zero or more. An empty box still clears it, as core intends.
	 */
	public function guard_core_cost( \WC_Product $product ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- inside woocommerce_admin_process_product_object; core already checked the nonce.
		$raw = isset( $_POST['_cogs_value'] ) ? sanitize_text_field( wp_unslash( $_POST['_cogs_value'] ) ) : null;

		$this->keep_core_cost( $product, $raw );
	}

	/**
	 * The same guard for one variation row of the variations panel.
	 *
	 * @param \WC_Product $variation The variation being saved.
	 * @param int         $i         Its row in the posted arrays.
	 */
	public function guard_core_variation_cost( $variation, $i ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- inside woocommerce_admin_process_variation_object; core already checked the nonce.
		$i   = absint( $i );
		$raw = isset( $_POST['variable_cost_value'] ) && is_array( $_POST['variable_cost_value'] ) && isset( $_POST['variable_cost_value'][ $i ] )
			? sanitize_text_field( wp_unslash( $_POST['variable_cost_value'][ $i ] ) )
			: null;
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( $variation instanceof \WC_Product ) {
			$this->keep_core_cost( $variation, $raw );
		}
	}

	/**
	 * Put the stored core cost back when the posted one does not read as a
	 * number of zero or more, and say so once.
	 */
	private function keep_core_cost( \WC_Product $product, ?string $raw ): void {
		if ( null === $raw || '' === trim( $raw ) || ! method_exists( $product, 'set_cogs_value' ) ) {
			return;
		}

		$typed = Number::non_negative( $raw );
		if ( null !== $typed ) {
			// Core drops a mark it does not expect: "3,75" in a shop that writes
			// 3.75 was stored as 375. One reading of a typed cost, in every box.
			if ( abs( $typed - (float) wc_format_decimal( $raw ) ) > 0.000001 ) {
				$product->set_cogs_value( $typed );
			}
			return;
		}

		// get_data() is the value as loaded, before this save changed it.
		$stored = $product->get_data()['cogs_value'] ?? null;
		$product->set_cogs_value( null === $stored ? null : (float) $stored );
		$this->reject_number( $raw );
	}

	/**
	 * Our fields render inside WooCommerce's product metabox, which is not one
	 * of our own screens — so the plugin stylesheet has to be loaded here too,
	 * or the cost-history panel arrives unstyled.
	 */
	public function assets( string $hook ): void {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'product' !== $screen->post_type ) {
			return;
		}

		$this->core->assets()->style( 'admin', 'assets/admin.css' );
	}

	/**
	 * Only one plugin in the suite should render a cost input, or the merchant
	 * sees two boxes that write the same value. PurchaseDesk owns purchasing, so
	 * it claims the field; a sibling defers by returning another slug.
	 */
	/**
	 * Answer the ownership filter with our slug. A sibling that wants the input
	 * instead can outrank this at a later priority.
	 *
	 * @param string $slug Current claimant.
	 * @return string
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- filter callback: erenlabs_cost_field_owner passes the current owner and this one claims regardless.
	public function claim_cost_field( $slug ): string {
		return $this->core->slug();
	}

	private function owns_cost_field(): bool {
		return $this->core->slug() === apply_filters( 'erenlabs_cost_field_owner', $this->core->slug() );
	}

	/**
	 * Does this screen draw AND read the cost input at all?
	 *
	 * The owner filter arbitrates between siblings, but WooCommerce core is not
	 * a sibling and never asks. Once its Cost of Goods Sold feature is on, core
	 * draws its own "Cost of goods" box on the General tab (and one per
	 * variation row), and docs/ECOSYSTEM.md makes it the store of truth. Ours
	 * beside it was two boxes for one number -- and worse than clutter: the
	 * save hooks run AFTER core has already taken its box, so whatever ours
	 * posted won. A browser posts '' for an untouched field, and that wiped a
	 * cost the merchant had just typed next door (measured on the live stack:
	 * core 7 + ours '' -> null; core 7 + ours 5 -> 5). So while core COGS is on
	 * the input is neither drawn nor read; the shared mirror still follows core
	 * through Cost::sync_mirror (Plugin.php). Render and save share this one
	 * answer on purpose: a box that is drawn but not read, or read but not
	 * drawn, is exactly how the deletion happened.
	 */
	private function handles_cost_input(): bool {
		return ! Cost::wc_cogs_active() && $this->owns_cost_field();
	}

	/** The one label the cost input and its stand-in share. */
	private function cost_label(): string {
		return sprintf(
			/* translators: %s: currency symbol. */
			__( 'Cost per unit (%s)', 'purchasedesk-for-woocommerce' ),
			get_woocommerce_currency_symbol()
		);
	}

	public function product_fields(): void {
		global $post;

		$product = $post ? wc_get_product( $post->ID ) : null;
		if ( ! $product instanceof \WC_Product ) {
			return;
		}

		echo '<div class="options_group">';

		if ( $this->handles_cost_input() ) {
			$cost = Cost::get( $product );

			woocommerce_wp_text_input(
				array(
					'id'          => self::F_COST,
					'value'       => null === $cost ? '' : wc_format_localized_price( $cost ),
					'label'       => $this->cost_label(),
					'data_type'   => 'price',
					'desc_tip'    => true,
					'description' => $this->cost_description(),
				)
			);
			$this->drawn_borrowed( $product, $cost, self::F_COST_DRAWN );
		} elseif ( $this->owns_cost_field() ) {
			// Core COGS has the box now, on another tab. A merchant who came here
			// for it (this is where it used to be) gets told where it went rather
			// than an unexplained gap. Same words the box itself carried.
			printf(
				'<p class="form-field"><label>%s</label><span class="description">%s</span></p>',
				esc_html( $this->cost_label() ),
				esc_html( $this->cost_description() )
			);
		}

		$linked_supplier = Suppliers::for_product( $product->get_id() );

		woocommerce_wp_select(
			array(
				'id'          => self::F_SUPPLIER,
				'value'       => (string) $linked_supplier,
				'label'       => __( 'Supplier', 'purchasedesk-for-woocommerce' ),
				// Includes a trashed-but-linked supplier, so saving the product
				// does not silently drop the link.
				'options'     => Suppliers::options( $linked_supplier ),
				'desc_tip'    => true,
				'description' => __( 'Who you buy this product from. The reorder list groups products by supplier.', 'purchasedesk-for-woocommerce' ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'          => self::F_SUPPLIER_SKU,
				'value'       => (string) get_post_meta( $product->get_id(), Suite::SUPPLIER_SKU_META, true ),
				'label'       => __( "Supplier's SKU", 'purchasedesk-for-woocommerce' ),
				'desc_tip'    => true,
				'description' => __( 'The code your supplier uses for this product, if it differs from yours.', 'purchasedesk-for-woocommerce' ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'                => self::F_REORDER,
				'value'             => $this->meta_number( $product->get_id(), self::META_REORDER ),
				'label'             => __( 'Reorder point', 'purchasedesk-for-woocommerce' ),
				'type'              => 'number',
				'custom_attributes' => array(
					'step' => 'any',
					'min'  => '0',
				),
				'desc_tip'          => true,
				'description'       => __( 'When stock reaches this level, the product appears on the reorder list.', 'purchasedesk-for-woocommerce' ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'                => self::F_MIN_ORDER,
				'value'             => $this->meta_number( $product->get_id(), self::META_MIN_ORDER ),
				'label'             => __( 'Default order quantity', 'purchasedesk-for-woocommerce' ),
				'type'              => 'number',
				'custom_attributes' => array(
					'step' => Number::step( (float) $this->meta_number( $product->get_id(), self::META_MIN_ORDER ) ),
					'min'  => '0',
				),
				'desc_tip'          => true,
				'description'       => __( 'How many you usually buy at once. The reorder list suggests this quantity when the product is low.', 'purchasedesk-for-woocommerce' ),
			)
		);

		echo '</div>';

		$this->cost_history( $product->get_id() );
	}

	/**
	 * What every delivery of this product cost: one row per receipt, with what
	 * was paid and what the product's cost became.
	 */
	private function cost_history( int $product_id ): void {
		$rows = Insights::cost_history( $product_id, 10 );

		if ( ! $rows ) {
			return;
		}

		echo '<div class="options_group pdwc-cost-history">';
		printf( '<h4>%s</h4>', esc_html__( 'Cost history', 'purchasedesk-for-woocommerce' ) );

		echo '<table class="pdwc-cost-table"><thead><tr>';
		printf( '<th>%s</th>', esc_html__( 'When', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Order', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Qty', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Paid', 'purchasedesk-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Cost became', 'purchasedesk-for-woocommerce' ) );
		echo '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			echo '<tr>';
			printf( '<td>%s</td>', esc_html( mysql2date( get_option( 'date_format' ), $row->created_at ) ) );
			printf( '<td>%s</td>', esc_html( (string) ( $row->reference ?? '—' ) ) );

			// A negative row is a reversal. Left as a bare "-8" it reads like a
			// data error; named, it is the audit trail doing its job.
			$reversal = (float) $row->qty < 0;

			printf(
				'<td>%s%s</td>',
				esc_html( (string) (float) $row->qty ),
				$reversal
					? '<br /><span class="pdwc-sub">' . esc_html__( 'reversal', 'purchasedesk-for-woocommerce' ) . '</span>'
					: ''
			);
			printf( '<td>%s</td>', wp_kses_post( wc_price( (float) $row->unit_cost ) ) );

			if ( $reversal && ! empty( $row->cost_written ) ) {
				// This reversal put the cost back (Receiver::cost_to_restore()): say
				// what to, and that it was the reversal that did it.
				printf(
					'<td>%s<br /><span class="pdwc-sub">%s</span></td>',
					null === $row->cost_after
						? esc_html__( 'none, as before the delivery', 'purchasedesk-for-woocommerce' )
						: wp_kses_post( wc_price( (float) $row->cost_after ) ),
					esc_html__( 'put back by the reversal', 'purchasedesk-for-woocommerce' )
				);
			} elseif ( $reversal ) {
				printf(
					'<td><span class="pdwc-sub">%s</span></td>',
					esc_html__( 'unchanged — this reversal returned the stock, not the cost', 'purchasedesk-for-woocommerce' )
				);
			} elseif ( null === $row->cost_after ) {
				printf( '<td><span class="pdwc-sub">%s</span></td>', esc_html__( 'not recorded', 'purchasedesk-for-woocommerce' ) );
			} else {
				echo '<td>';
				echo wp_kses_post( wc_price( (float) $row->cost_after ) );
				echo '</td>';
			}

			echo '</tr>';
		}

		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Recorded automatically each time goods are received.', 'purchasedesk-for-woocommerce' ) . '</p>';
		echo '</div>';
	}

	/** A numeric meta value as a display string, or '' when unset. */
	private function meta_number( int $product_id, string $key ): string {
		$raw = get_post_meta( $product_id, $key, true );

		return ( '' === $raw || null === $raw ) ? '' : (string) (float) $raw;
	}

	/** Say WHERE the number goes — merchants ask, and the honest answer is short. */
	private function cost_description(): string {
		if ( Cost::wc_cogs_active() ) {
			return __( "Saved to WooCommerce's built-in Cost of Goods Sold, and mirrored where other cost plugins read it.", 'purchasedesk-for-woocommerce' );
		}

		return __( 'Saved where WooCommerce cost-of-goods plugins read it, so reports across your store agree.', 'purchasedesk-for-woocommerce' );
	}

	/**
	 * Is the posted cost only the figure the box was DRAWN with for a product
	 * that has no cost of its own?
	 *
	 * The box shows Cost::get(), which for such a product answers with its
	 * parent's cost or with another plugin's. Saved back, that figure became the
	 * product's own: a variation stopped following its parent the first time the
	 * product was saved with the Variations tab open (parent 5.00 raised to 6.00,
	 * every loaded variation pinned at 5.00), and a cost read from another
	 * plugin's key stopped following that plugin. The receipt has had this rule
	 * since 1.0.16 (Receiver, restore mode 2); the editor is the other writer.
	 *
	 * A figure the merchant CHANGED is theirs and is saved as before.
	 *
	 * Compared with what the box was DRAWN with, which the form posts beside it
	 * (drawn_borrowed()) - not with what the product shows at save time.
	 * WooCommerce saves the product before its variations in the same request:
	 * with the parent raised from 5 to 6 in that very save, the variation
	 * already showed 6, the 5 it posted looked like a figure somebody had typed,
	 * and it was pinned after all.
	 *
	 * @param \WC_Product $product The product being saved.
	 * @param string      $posted  The box as posted.
	 * @param string|null $drawn   The borrowed figure it was drawn with, as
	 *                             posted; null when the form carried none (the
	 *                             product had a cost of its own, or the page was
	 *                             drawn by an older version).
	 */
	private function shows_borrowed( \WC_Product $product, string $posted, ?string $drawn ): bool {
		if ( '' === $posted ) {
			return false;
		}

		$typed = Number::non_negative( $posted );

		if ( null !== $drawn ) {
			return '' !== $drawn && ( $drawn === $posted || ( null !== $typed && abs( $typed - (float) Number::non_negative( $drawn ) ) < 0.000001 ) );
		}

		// A page drawn before the form carried the figure: the product as it
		// stands now is all there is to compare with.
		$shown = Cost::get( $product );
		if ( null === $shown || ! self::is_borrowed( $product, $shown ) ) {
			return false;
		}

		return wc_format_localized_price( $shown ) === $posted || ( null !== $typed && abs( $typed - $shown ) < 0.000001 );
	}

	/**
	 * Is the cost a product shows somebody else's figure - its parent's, or
	 * another plugin's - rather than one it holds itself?
	 *
	 * By what it holds (Cost::own()), not by whether it holds ANYTHING
	 * (has_own()): a zero left in the shared keys by an import is "something",
	 * and get() looks past it to the parent or to the other plugin's key. Such
	 * a box showed a borrowed 7.50, was treated as the product's own, and an
	 * untouched save wrote the 7.50 over the zero - from then on the product no
	 * longer followed the plugin the figure came from.
	 *
	 * @param \WC_Product $product The product.
	 * @param float       $shown   What Cost::get() answers for it.
	 */
	private static function is_borrowed( \WC_Product $product, float $shown ): bool {
		$own = Cost::own( $product );

		return null === $own || abs( $own - $shown ) > 0.000001;
	}

	/**
	 * Post, beside a cost box, the figure it was drawn with - when that figure
	 * is not the product's own.
	 *
	 * @param \WC_Product $product The product the box belongs to.
	 * @param float|null  $cost    What the box shows.
	 * @param string      $name    The field name.
	 */
	private function drawn_borrowed( \WC_Product $product, ?float $cost, string $name ): void {
		if ( null === $cost || ! self::is_borrowed( $product, $cost ) ) {
			return;
		}

		printf( '<input type="hidden" name="%s" value="%s" />', esc_attr( $name ), esc_attr( wc_format_localized_price( $cost ) ) );
	}

	public function save_product( \WC_Product $product ): void {
		if ( ! current_user_can( 'edit_product', $product->get_id() ) ) {
			return;
		}

		// WooCommerce verified the product-save nonce before this hook runs.
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- inside woocommerce_admin_process_product_object; core already checked the nonce.
		$drawn = isset( $_POST[ self::F_COST_DRAWN ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::F_COST_DRAWN ] ) ) : null;
		if ( $this->handles_cost_input() && isset( $_POST[ self::F_COST ] ) && ! $this->shows_borrowed( $product, sanitize_text_field( wp_unslash( $_POST[ self::F_COST ] ) ), $drawn ) ) {
			$raw  = trim( sanitize_text_field( wp_unslash( $_POST[ self::F_COST ] ) ) );
			$cost = '' === $raw ? null : Number::non_negative( $raw );
			$old  = Cost::get( $product );

			// Typed, but not a cost ("abc", "-5"): the product keeps the cost it
			// has and the screen says why, instead of storing the 0 a cast made.
			if ( '' !== $raw && null === $cost ) {
				$this->reject_number( $raw );
			} else {
				// apply(), not set(): we are inside the product's own save.
				Cost::apply( $product, $cost );

				// Measured before this line existed: changing the cost on the
				// PRODUCT screen fired erenlabs_product_cost_updated zero times,
				// while the same change on a VARIATION fired it once --
				// Cost::set() announces, Cost::apply() states in its own docblock
				// that it deliberately does not. Stocktake's valuation and
				// SalesDesk's margin report therefore never heard about a cost
				// typed into the one field this whole class exists to own.
				$this->pending_cost[ $product->get_id() ] = array(
					'cost' => $cost,
					'old'  => $old,
				);
			}
		}

		if ( isset( $_POST[ self::F_SUPPLIER ] ) || isset( $_POST[ self::F_SUPPLIER_SKU ] ) ) {
			$supplier = isset( $_POST[ self::F_SUPPLIER ] ) ? absint( wp_unslash( $_POST[ self::F_SUPPLIER ] ) ) : 0;
			$sku      = isset( $_POST[ self::F_SUPPLIER_SKU ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::F_SUPPLIER_SKU ] ) ) : '';

			// A supplier that no longer exists at all must not linger as a
			// dangling id — but a TRASHED one is kept: the merchant may restore
			// it, and silently dropping the link on an unrelated product save is
			// data loss they never asked for.
			if ( $supplier && ! Suppliers::exists_any( $supplier ) ) {
				$supplier = 0;
			}

			if ( $supplier ) {
				$product->update_meta_data( Suite::SUPPLIER_META, $supplier );
			} else {
				$product->delete_meta_data( Suite::SUPPLIER_META );
			}

			if ( '' !== $sku ) {
				$product->update_meta_data( Suite::SUPPLIER_SKU_META, $sku );
			} else {
				$product->delete_meta_data( Suite::SUPPLIER_SKU_META );
			}
		}

		foreach ( array(
			self::F_REORDER   => self::META_REORDER,
			self::F_MIN_ORDER => self::META_MIN_ORDER,
		) as $field => $meta ) {
			if ( ! isset( $_POST[ $field ] ) ) {
				continue;
			}
			$raw = trim( sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) );
			if ( '' === $raw ) {
				$product->delete_meta_data( $meta );
				continue;
			}

			$number = self::typed_number( $meta, $raw, (string) $product->get_meta( $meta ) );
			if ( null === $number ) {
				$this->reject_number( $raw );
			} else {
				$product->update_meta_data( $meta, $number );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * A number field held something that is not a number of zero or more. The
	 * value it had is kept; WooCommerce shows this above the product after the
	 * save (and after a variations save), so the merchant knows the field did
	 * not take.
	 */
	private function reject_number( string $raw ): void {
		if ( $this->rejected_shown || ! class_exists( '\WC_Admin_Meta_Boxes' ) ) {
			return;
		}

		$this->rejected_shown = true;
		$why                  = Number::message( Number::problem( $raw, '' ) );
		\WC_Admin_Meta_Boxes::add_error( '' !== $why ? $why : __( 'A cost or quantity was not a number of zero or more, so it kept its previous value.', 'purchasedesk-for-woocommerce' ) );
	}

	/**
	 * A reorder point or a default order quantity as posted by its number input.
	 *
	 * An order quantity becomes a line's quantity, so it is one the shop can
	 * hold; a reorder point is only compared with the stock. A figure that was
	 * there already is not an error of this save.
	 */
	private static function typed_number( string $meta, string $raw, string $current ): ?float {
		$number = Number::from_input( $raw );

		if ( self::META_MIN_ORDER === $meta && ( '' === $current || (float) $current !== $number ) ) {
			return Number::quantity( $raw );
		}

		return $number;
	}

	/**
	 * Tell the suite about a cost the product screen changed, once it is stored.
	 *
	 * Cost::announce() is a no-op when nothing actually moved, so an ordinary
	 * product save that did not touch the cost stays silent.
	 *
	 * @param int|\WC_Product $product_id
	 */
	public function announce_cost( $product_id ): void {
		$id = (int) ( $product_id instanceof \WC_Product ? $product_id->get_id() : $product_id );

		if ( ! isset( $this->pending_cost[ $id ] ) ) {
			return;
		}

		$pending = $this->pending_cost[ $id ];
		unset( $this->pending_cost[ $id ] );

		$product = wc_get_product( $id );
		if ( ! $product instanceof \WC_Product ) {
			return;
		}

		Cost::announce(
			$product,
			$pending['cost'],
			$pending['old'],
			array(
				'source' => $this->core->slug(),
				'reason' => 'product_edit',
				'ref'    => $id,
			)
		);
	}

	/**
	 * @param int    $loop
	 * @param array  $variation_data
	 * @param object $variation
	 */
	public function variation_fields( $loop, $variation_data, $variation ): void {
		$product = wc_get_product( $variation->ID );
		if ( ! $product instanceof \WC_Product ) {
			return;
		}

		$id = $product->get_id();

		// No stand-in note here: core's own cost box sits a few rows up in this
		// same variation panel, so there is nothing to point at.
		if ( $this->handles_cost_input() ) {
			$cost = Cost::get( $product );

			woocommerce_wp_text_input(
				array(
					'id'            => self::V_COST . '[' . $loop . ']',
					'name'          => self::V_COST . '[' . $loop . ']',
					'value'         => null === $cost ? '' : wc_format_localized_price( $cost ),
					'label'         => $this->cost_label(),
					'data_type'     => 'price',
					'wrapper_class' => 'form-row form-row-first',
				)
			);
			$this->drawn_borrowed( $product, $cost, self::V_COST_DRAWN . '[' . $loop . ']' );
		}

		// Every variation has its own SKU, so it needs its own SUPPLIER SKU —
		// this was the single most-requested missing field across the competing
		// plugins. The reorder engine already reads a per-variation reorder
		// point with a parent fallback; until now the UI never let anyone set
		// one, which made the feature half-built rather than absent.
		woocommerce_wp_text_input(
			array(
				'id'            => self::V_SUPPLIER_SKU . '[' . $loop . ']',
				'name'          => self::V_SUPPLIER_SKU . '[' . $loop . ']',
				'value'         => (string) get_post_meta( $id, Suite::SUPPLIER_SKU_META, true ),
				'label'         => __( "Supplier's SKU", 'purchasedesk-for-woocommerce' ),
				'wrapper_class' => 'form-row form-row-last',
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'                => self::V_REORDER . '[' . $loop . ']',
				'name'              => self::V_REORDER . '[' . $loop . ']',
				'value'             => $this->meta_number( $id, self::META_REORDER ),
				'label'             => __( 'Reorder point', 'purchasedesk-for-woocommerce' ),
				'type'              => 'number',
				'custom_attributes' => array(
					'step' => 'any',
					'min'  => '0',
				),
				'description'       => __( 'Leave empty to inherit the parent product value.', 'purchasedesk-for-woocommerce' ),
				'wrapper_class'     => 'form-row form-row-first',
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'                => self::V_MIN_ORDER . '[' . $loop . ']',
				'name'              => self::V_MIN_ORDER . '[' . $loop . ']',
				'value'             => $this->meta_number( $id, self::META_MIN_ORDER ),
				'label'             => __( 'Default order quantity', 'purchasedesk-for-woocommerce' ),
				'type'              => 'number',
				'custom_attributes' => array(
					'step' => Number::step( (float) $this->meta_number( $id, self::META_MIN_ORDER ) ),
					'min'  => '0',
				),
				'wrapper_class'     => 'form-row form-row-last',
			)
		);
	}

	/**
	 * @param int $variation_id
	 * @param int $i
	 */
	public function save_variation( $variation_id, $i ): void {
		if ( ! current_user_can( 'edit_product', $variation_id ) ) {
			return;
		}

		$product = wc_get_product( $variation_id );
		if ( ! $product instanceof \WC_Product ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- inside woocommerce_save_product_variation; core already checked the nonce.
		$drawn = isset( $_POST[ self::V_COST_DRAWN ][ $i ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::V_COST_DRAWN ][ $i ] ) ) : null;
		if ( $this->handles_cost_input() && isset( $_POST[ self::V_COST ][ $i ] ) && ! $this->shows_borrowed( $product, sanitize_text_field( wp_unslash( $_POST[ self::V_COST ][ $i ] ) ), $drawn ) ) {
			$posted = trim( sanitize_text_field( wp_unslash( $_POST[ self::V_COST ][ $i ] ) ) );
			$cost   = '' === $posted ? null : Number::non_negative( $posted );

			if ( '' !== $posted && null === $cost ) {
				$this->reject_number( $posted );
			} else {
				Cost::set(
					$product,
					$cost,
					array(
						'source' => $this->core->slug(),
						'reason' => 'product_edit',
						'ref'    => $variation_id,
					)
				);
			}
		}

		if ( isset( $_POST[ self::V_SUPPLIER_SKU ][ $i ] ) ) {
			$sku = sanitize_text_field( wp_unslash( $_POST[ self::V_SUPPLIER_SKU ][ $i ] ) );

			if ( '' === $sku ) {
				delete_post_meta( $variation_id, Suite::SUPPLIER_SKU_META );
			} else {
				update_post_meta( $variation_id, Suite::SUPPLIER_SKU_META, $sku );
			}
		}

		foreach ( array(
			self::V_REORDER   => self::META_REORDER,
			self::V_MIN_ORDER => self::META_MIN_ORDER,
		) as $field => $meta ) {
			if ( ! isset( $_POST[ $field ][ $i ] ) ) {
				continue;
			}

			$raw = sanitize_text_field( wp_unslash( $_POST[ $field ][ $i ] ) );

			// Empty means "inherit the parent", which the reorder engine already
			// implements as a fallback — so clear rather than store a zero.
			if ( '' === trim( $raw ) ) {
				delete_post_meta( $variation_id, $meta );
				continue;
			}

			$number = self::typed_number( $meta, $raw, (string) get_post_meta( $variation_id, $meta, true ) );
			if ( null === $number ) {
				$this->reject_number( $raw );
			} else {
				update_post_meta( $variation_id, $meta, $number );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}
}
