<?php
/**
 * The dashboard — the plugin's landing screen.
 *
 * Free renders the operational picture: what is open, what is late, what needs
 * reordering, and what has happened lately. Pro hooks in the money widgets
 * (stock value, spend, trend) through `purchasedesk_dashboard_*`, so the free
 * build carries no placeholder, no greyed tile and no pointer at a locked
 * feature — the difference is a smaller dashboard, not a fenced one.
 *
 * @package ErenLabs\PurchaseDesk
 */

namespace ErenLabs\PurchaseDesk\Admin;

use ErenLabs\PurchaseDesk\Data\Insights;
use ErenLabs\PurchaseDesk\Data\Orders;
use ErenLabs\PurchaseDesk\Data\Reorder;
use ErenLabs\PurchaseDesk\Data\Suppliers;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Core;

defined( 'ABSPATH' ) || exit;

final class Dashboard {

	/** @var Core */
	private $core;

	public function __construct( Core $core ) {
		$this->core = $core;
	}

	public function render(): void {
		$counts = Insights::order_counts();
		$late   = Insights::overdue();

		// The tile needs a number, the panel needs six rows. Building the whole
		// reorder list for that hydrated every reorder-pointed product in the
		// catalogue on the first screen a merchant ever opens.
		$due_count = Reorder::due_count();
		$due       = $due_count > 0 ? array_slice( Reorder::due(), 0, 6 ) : array();

		// Nothing bought, nobody to buy from: this install has never been used.
		$has_points = Reorder::has_any_points();
		$fresh      = ! Suppliers::all( array( 'posts_per_page' => 1 ) )
			&& 0 === array_sum( array_map( 'intval', $counts ) );

		echo '<div class="wrap pdwc-wrap pdwc-dash">';

		printf( '<h1 class="wp-heading-inline">%s</h1>', esc_html__( 'PurchaseDesk', 'purchasedesk-for-woocommerce' ) );
		$this->quick_actions();
		$this->notice_slot();

		if ( $fresh ) {
			$this->first_run();

			echo '</div>';

			return;
		}

		/**
		 * Money KPIs, prepended by Pro. Nothing hooks this in the free build.
		 */
		do_action( 'purchasedesk_dashboard_kpis' );

		// --- operational tiles (free) ---------------------------------------
		echo '<div class="pdwc-tiles">';

		$this->tile(
			__( 'Open orders', 'purchasedesk-for-woocommerce' ),
			(string) number_format_i18n( $counts['open'] ),
			__( 'ordered or part-received', 'purchasedesk-for-woocommerce' ),
			$this->url(
				array(
					'view'   => 'orders',
					// The number above is ordered + part-received and the line
					// under it says so; linking to STATUS_ORDERED alone sent the
					// merchant to a shorter list, dropping exactly the orders
					// that are half-delivered and need chasing. Measured: the
					// tile said 2, the list it opened showed 1.
					'status' => Orders::STATUS_OPEN,
				)
			),
			'neutral'
		);

		$this->tile(
			__( 'Units on the way', 'purchasedesk-for-woocommerce' ),
			(string) number_format_i18n( Insights::outstanding_units() ),
			__( 'still outstanding', 'purchasedesk-for-woocommerce' ),
			'',
			'neutral'
		);

		$this->tile(
			__( 'Needs reordering', 'purchasedesk-for-woocommerce' ),
			(string) number_format_i18n( $due_count ),
			$has_points
				? __( 'at or below their point', 'purchasedesk-for-woocommerce' )
				: __( 'no reorder points set yet', 'purchasedesk-for-woocommerce' ),
			$this->url( array( 'view' => $has_points ? 'reorder' : 'planning' ) ),
			// Zero is only good news if there are reorder points to be under. With
			// none set, zero means "not measuring", which is not the same thing.
			$due_count > 0 ? 'warn' : ( $has_points ? 'good' : 'neutral' )
		);

		$this->tile(
			__( 'Late deliveries', 'purchasedesk-for-woocommerce' ),
			(string) number_format_i18n( count( $late ) ),
			__( 'past their expected date', 'purchasedesk-for-woocommerce' ),
			'',
			count( $late ) > 0 ? 'bad' : 'good'
		);

		echo '</div>';

		/**
		 * Charts and supplier analytics, added by Pro.
		 */
		do_action( 'purchasedesk_dashboard_charts' );

		// --- two columns: what needs attention, and what just happened -------
		echo '<div class="pdwc-cols">';

		echo '<div class="pdwc-col">';
		$this->late_panel( $late );
		$this->reorder_panel( $due );
		echo '</div>';

		echo '<div class="pdwc-col">';
		$this->activity_panel();
		echo '</div>';

		echo '</div>';

		/**
		 * Anything else a Pro module wants at the foot of the dashboard.
		 */
		do_action( 'purchasedesk_dashboard_footer' );

		echo '</div>';
	}

	/* --------------------------------------------------------------------- *
	 * Pieces
	 * --------------------------------------------------------------------- */

	/**
	 * The three steps a brand-new install actually needs.
	 *
	 * This screen is the menu's default, so it is the first thing a shop owner
	 * ever sees — and on a fresh install it used to render four tiles reading 0,
	 * two of them painted GREEN, and three panels saying nothing had happened.
	 * A green all-clear for a plugin that has never been used is not reassurance,
	 * it is a dead end: nothing on the page even mentioned suppliers, which is
	 * step one.
	 */
	private function first_run(): void {
		echo '<div class="pdwc-panel pdwc-firstrun">';
		printf( '<h2>%s</h2>', esc_html__( 'Three steps to get going', 'purchasedesk-for-woocommerce' ) );

		echo '<ol class="pdwc-steps">';

		printf(
			'<li><a href="%1$s"><strong>%2$s</strong></a><br /><span class="pdwc-sub">%3$s</span></li>',
			esc_url( $this->url( array( 'view' => 'suppliers' ) ) ),
			esc_html__( 'Add your first supplier', 'purchasedesk-for-woocommerce' ),
			esc_html__( 'Who you buy from. A purchase order belongs to one.', 'purchasedesk-for-woocommerce' )
		);

		printf(
			'<li><strong>%1$s</strong><br /><span class="pdwc-sub">%2$s</span><br />%3$s &nbsp;·&nbsp; %4$s</li>',
			esc_html__( 'Tell PurchaseDesk what to watch', 'purchasedesk-for-woocommerce' ),
			esc_html__( 'Reorder points and costs, so the reorder list can tell you what to buy.', 'purchasedesk-for-woocommerce' ),
			'<a href="' . esc_url( $this->url( array( 'view' => 'planning' ) ) ) . '">'
				. esc_html__( 'Fill them in on the planning grid', 'purchasedesk-for-woocommerce' ) . '</a>',
			'<a href="' . esc_url( $this->url( array( 'view' => 'import' ) ) ) . '">'
				. esc_html__( 'or import them from a spreadsheet', 'purchasedesk-for-woocommerce' ) . '</a>'
		);

		printf(
			'<li><a href="%1$s"><strong>%2$s</strong></a><br /><span class="pdwc-sub">%3$s</span></li>',
			esc_url( $this->url( array( 'view' => 'orders' ) ) ),
			esc_html__( 'Raise your first purchase order', 'purchasedesk-for-woocommerce' ),
			esc_html__( 'Then receive it when the box arrives — stock and cost update in that one step.', 'purchasedesk-for-woocommerce' )
		);

		echo '</ol>';
		echo '</div>';
	}

	private function quick_actions(): void {
		printf(
			' <a href="%s" class="page-title-action">%s</a>',
			esc_url( $this->url( array( 'view' => 'orders' ) ) ),
			esc_html__( 'Purchase orders', 'purchasedesk-for-woocommerce' )
		);
		printf(
			' <a href="%s" class="page-title-action">%s</a>',
			esc_url( $this->url( array( 'view' => 'suppliers' ) ) ),
			esc_html__( 'Suppliers', 'purchasedesk-for-woocommerce' )
		);
		printf(
			' <a href="%s" class="page-title-action">%s</a>',
			esc_url( $this->url( array( 'view' => 'adjustments' ) ) ),
			esc_html__( 'Adjust stock', 'purchasedesk-for-woocommerce' )
		);
	}

	/**
	 * The dashboard is a read-only screen, but an action elsewhere can redirect
	 * here, so it must still be able to show the notice.
	 */
	private function notice_slot(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice key on a capability-gated page.
		$key = isset( $_GET['pdwc_notice'] ) ? sanitize_key( wp_unslash( $_GET['pdwc_notice'] ) ) : '';
		if ( '' === $key ) {
			return;
		}

		( new Screens( $this->core ) )->render_notice( $key );
	}

	/**
	 * @param string $label
	 * @param string $value
	 * @param string $hint
	 * @param string $href  Empty for a non-clickable tile.
	 * @param string $tone  neutral | good | warn | bad
	 */
	private function tile( string $label, string $value, string $hint, string $href, string $tone ): void {
		$inner = sprintf(
			'<span class="pdwc-tile-label">%s</span><span class="pdwc-tile-value">%s</span><span class="pdwc-tile-hint">%s</span>',
			esc_html( $label ),
			esc_html( $value ),
			esc_html( $hint )
		);

		if ( '' !== $href ) {
			printf(
				'<a class="pdwc-tile pdwc-tile--%s" href="%s">%s</a>',
				esc_attr( $tone ),
				esc_url( $href ),
				wp_kses( $inner, self::tile_allowed() )
			);
			return;
		}

		printf(
			'<div class="pdwc-tile pdwc-tile--%s">%s</div>',
			esc_attr( $tone ),
			wp_kses( $inner, self::tile_allowed() )
		);
	}

	/** The only markup a tile body may contain. */
	private static function tile_allowed(): array {
		return array(
			'span' => array( 'class' => array() ),
		);
	}

	private function late_panel( array $late ): void {
		echo '<div class="pdwc-panel">';
		printf( '<h2>%s</h2>', esc_html__( 'Late deliveries', 'purchasedesk-for-woocommerce' ) );

		if ( ! $late ) {
			printf( '<p class="pdwc-empty">%s</p>', esc_html__( 'Nothing is overdue. ', 'purchasedesk-for-woocommerce' ) );
			echo '</div>';
			return;
		}

		echo '<table class="pdwc-mini"><tbody>';
		foreach ( $late as $order ) {
			$days = (int) floor( ( time() - strtotime( $order->expected_date . ' 00:00:00' ) ) / DAY_IN_SECONDS );

			echo '<tr>';
			printf(
				'<td><a href="%s">%s</a><br /><span class="pdwc-sub">%s</span></td>',
				esc_url(
					$this->url(
						array(
							'view' => 'order',
							'id'   => (int) $order->id,
						)
					)
				),
				esc_html( $order->reference ),
				esc_html( Suppliers::name( (int) $order->supplier_id ) )
			);
			printf(
				'<td class="pdwc-right"><span class="pdwc-badge pdwc-badge--bad">%s</span></td>',
				esc_html(
					sprintf(
						/* translators: %s: number of days. */
						_n( '%s day late', '%s days late', max( 1, $days ), 'purchasedesk-for-woocommerce' ),
						number_format_i18n( max( 1, $days ) )
					)
				)
			);
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}

	private function reorder_panel( array $due ): void {
		echo '<div class="pdwc-panel">';
		printf(
			'<h2>%s <a class="pdwc-panel-link" href="%s">%s</a></h2>',
			esc_html__( 'Running low', 'purchasedesk-for-woocommerce' ),
			esc_url( $this->url( array( 'view' => 'reorder' ) ) ),
			esc_html__( 'See all', 'purchasedesk-for-woocommerce' )
		);

		if ( ! $due ) {
			printf( '<p class="pdwc-empty">%s</p>', esc_html__( 'Nothing has reached its reorder point.', 'purchasedesk-for-woocommerce' ) );
			echo '</div>';
			return;
		}

		echo '<table class="pdwc-mini"><tbody>';
		foreach ( array_slice( $due, 0, 6 ) as $row ) {
			echo '<tr>';
			printf(
				'<td>%s<br /><span class="pdwc-sub">%s</span></td>',
				esc_html( $row['name'] ),
				esc_html( '' !== $row['supplier'] ? $row['supplier'] : __( 'No supplier set', 'purchasedesk-for-woocommerce' ) )
			);
			printf(
				'<td class="pdwc-right"><strong>%s</strong><br /><span class="pdwc-sub">%s</span></td>',
				esc_html( (string) $row['stock'] ),
				esc_html(
					sprintf(
						/* translators: %s: the reorder point. */
						__( 'point %s', 'purchasedesk-for-woocommerce' ),
						(string) $row['reorder_point']
					)
				)
			);
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}

	private function activity_panel(): void {
		$feed = Insights::activity( 12 );

		echo '<div class="pdwc-panel">';
		printf( '<h2>%s</h2>', esc_html__( 'Recent stock movements', 'purchasedesk-for-woocommerce' ) );

		if ( ! $feed ) {
			printf( '<p class="pdwc-empty">%s</p>', esc_html__( 'Nothing has moved yet.', 'purchasedesk-for-woocommerce' ) );
			echo '</div>';
			return;
		}

		echo '<ul class="pdwc-feed">';
		foreach ( $feed as $item ) {
			$positive = $item['qty'] >= 0;

			echo '<li>';
			printf(
				'<span class="pdwc-feed-qty %s">%s%s</span>',
				esc_attr( $positive ? 'pdwc-pos' : 'pdwc-neg' ),
				esc_html( $positive ? '+' : '' ),
				esc_html( (string) $item['qty'] )
			);
			printf(
				'<span class="pdwc-feed-body"><strong>%s</strong><br /><span class="pdwc-sub">%s · %s · %s</span></span>',
				esc_html( $item['product'] ),
				esc_html( $item['label'] ),
				esc_html( $item['user'] ),
				esc_html( human_time_diff( strtotime( $item['when'] ), time() + ( (int) get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) ) )
			);
			echo '</li>';
		}
		echo '</ul></div>';
	}

	private function url( array $args ): string {
		return add_query_arg(
			array_merge( array( 'page' => $this->core->slug() ), $args ),
			admin_url( 'admin.php' )
		);
	}
}
