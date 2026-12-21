<?php
/**
 * The dashboard — the plugin's landing screen.
 *
 * It renders the whole operational picture: what is open, what is arriving,
 * what is late, what is sitting unsent, who we are waiting on, what needs
 * reordering, what has moved, and what the catalogue still has not been told.
 * Anything more arrives through the `purchasedesk_dashboard_*` actions, which
 * print nothing by themselves: no placeholder and no empty tile stands in for
 * a listener that is not there.
 *
 * Cost discipline: every figure here is a bounded aggregate over our own four
 * tables, or a catalogue count cached for a minute. Panels whose subject does
 * not exist (no drafts, no open orders, no gaps) do not run their query at all,
 * so a fuller screen on a busy shop is not a slower screen on a quiet one.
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

	/** How far ahead the arrivals tile and panel look, in days. */
	private const HORIZON = 7;

	/** @var Core */
	private $core;

	public function __construct( Core $core ) {
		$this->core = $core;
	}

	public function render(): void {
		$counts = Insights::order_counts();
		$late   = Insights::overdue();
		$late_n = count( $late ) < 20 ? count( $late ) : Insights::overdue_count();

		// The tile needs a number, the panel needs six rows. Building the whole
		// reorder list for that hydrates every reorder-pointed product in the
		// catalogue on the first screen a merchant ever opens, so the count is
		// cached and the walk is skipped entirely when it says zero.
		//
		// When it does NOT say zero, the list is taken ONCE and the count comes
		// off it. Asking due_count() and then due() ran the same walk twice in one
		// render on every cache miss -- doubling the cost of exactly the miss the
		// transient exists to make cheap, because due_count() computes its cached
		// value as count( due() ).
		$due_count = Reorder::due_count();
		$due       = array();

		if ( $due_count > 0 ) {
			$rows      = Reorder::due();
			$due_count = count( $rows );
			$due       = array_slice( $rows, 0, 6 );
		}

		// Nothing bought, nobody to buy from: this install has never been used.
		$has_points = Reorder::has_any_points();
		$fresh      = ! Suppliers::all( array( 'posts_per_page' => 1 ) )
			&& 0 === array_sum( array_map( 'intval', $counts ) );

		echo '<div class="wrap pdwc-wrap pdwc-dash">';

		printf( '<h1 class="wp-heading-inline">%s</h1>', esc_html__( 'PurchaseDesk', 'purchasedesk-for-woocommerce' ) );
		$this->quick_actions();
		$this->notice_slot();

		if ( $fresh ) {
			$this->first_run( array() );

			echo '</div>';

			return;
		}

		// The guide used to vanish with its first step done. It stays above the
		// tiles until goods have been booked in once, each finished step ticked.
		if ( ! Insights::anything_received() ) {
			$this->first_run(
				array(
					'supplier' => (bool) Suppliers::all( array( 'posts_per_page' => 1 ) ),
					'watch'    => $has_points,
				)
			);
		}

		/**
		 * Fires above the operational tiles, for a row of figures of a
		 * listener's own.
		 */
		do_action( 'purchasedesk_dashboard_kpis' );

		$open     = (int) ( $counts[ Orders::STATUS_OPEN ] ?? 0 );
		$drafts   = (int) ( $counts[ Orders::STATUS_DRAFT ] ?? 0 );
		$arriving = $this->arrivals( $open );

		// --- operational tiles ----------------------------------------------
		echo '<div class="pdwc-tiles">';

		$this->tile(
			__( 'Open orders', 'purchasedesk-for-woocommerce' ),
			(string) number_format_i18n( $open ),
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
			__( 'Arriving this week', 'purchasedesk-for-woocommerce' ),
			(string) number_format_i18n( $arriving['count'] ),
			$arriving['hint'],
			// Not a link. The orders list cannot be filtered by date, so a click
			// from a seven-day figure would open every open order — the mismatch
			// the "Open orders" tile above already had to be fixed for. The panel
			// below lists exactly these orders, each row linked to its own.
			'',
			$arriving['tone']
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
			(string) number_format_i18n( $late_n ),
			__( 'past their expected date', 'purchasedesk-for-woocommerce' ),
			'',
			$late_n > 0 ? 'bad' : 'good'
		);

		echo '</div>';

		$this->pipeline( $counts );

		/**
		 * Fires between the order pipeline and the two columns of panels.
		 */
		do_action( 'purchasedesk_dashboard_charts' );

		// --- two columns: what needs chasing, and what is happening ----------
		echo '<div class="pdwc-cols">';

		echo '<div class="pdwc-col">';
		$this->late_panel( $late, $late_n );
		$this->arrivals_panel( $arriving['rows'] );
		$this->reorder_panel( $due );
		echo '</div>';

		echo '<div class="pdwc-col">';
		$this->drafts_panel( $drafts );
		$this->suppliers_panel( $open );
		$this->activity_panel();
		echo '</div>';

		echo '</div>';

		$this->gaps_panel();

		/**
		 * Fires at the foot of the dashboard, after the last panel.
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
	 *
	 * @param array<string,bool> $done Steps already taken; the third ends the guide.
	 */
	private function first_run( array $done ): void {
		$tick = static function ( string $step ) use ( $done ): string {
			return empty( $done[ $step ] ) ? '' : '<span class="pdwc-done">✓ ' . esc_html__( 'Done', 'purchasedesk-for-woocommerce' ) . '</span> ';
		};

		echo '<div class="pdwc-panel pdwc-firstrun">';
		printf( '<h2>%s</h2>', esc_html__( 'Three steps to get going', 'purchasedesk-for-woocommerce' ) );

		echo '<ol class="pdwc-steps">';

		printf(
			'<li>%4$s<a href="%1$s"><strong>%2$s</strong></a><br /><span class="pdwc-sub">%3$s</span></li>',
			esc_url( $this->url( array( 'view' => 'suppliers' ) ) ),
			esc_html__( 'Add your first supplier', 'purchasedesk-for-woocommerce' ),
			esc_html__( 'Who you buy from. A purchase order belongs to one.', 'purchasedesk-for-woocommerce' ),
			wp_kses( $tick( 'supplier' ), array( 'span' => array( 'class' => true ) ) )
		);

		printf(
			'<li>%5$s<strong>%1$s</strong><br /><span class="pdwc-sub">%2$s</span><br />%3$s &nbsp;·&nbsp; %4$s</li>',
			esc_html__( 'Tell PurchaseDesk what to watch', 'purchasedesk-for-woocommerce' ),
			esc_html__( 'Reorder points and costs, so the reorder list can tell you what to buy.', 'purchasedesk-for-woocommerce' ),
			'<a href="' . esc_url( $this->url( array( 'view' => 'planning' ) ) ) . '">'
				. esc_html__( 'Fill them in on the planning grid', 'purchasedesk-for-woocommerce' ) . '</a>',
			'<a href="' . esc_url( $this->url( array( 'view' => 'import' ) ) ) . '">'
				. esc_html__( 'or import them from a spreadsheet', 'purchasedesk-for-woocommerce' ) . '</a>',
			wp_kses( $tick( 'watch' ), array( 'span' => array( 'class' => true ) ) )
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
	 * The arrivals figure, its rows, and an honest reading of a zero.
	 *
	 * "0 arriving this week" means one thing on a shop whose orders all carry
	 * dates and the opposite on a shop where nobody fills the date in. The
	 * second reading costs one extra count, and only when the first is zero.
	 *
	 * @return array{count:int,rows:object[],hint:string,tone:string}
	 */
	private function arrivals( int $open ): array {
		$count = Insights::arriving_count( self::HORIZON );

		if ( $count > 0 ) {
			return array(
				'count' => $count,
				'rows'  => Insights::arriving( self::HORIZON, 8 ),
				'hint'  => __( 'expected within seven days', 'purchasedesk-for-woocommerce' ),
				'tone'  => 'neutral',
			);
		}

		$hint = __( 'nothing on order', 'purchasedesk-for-woocommerce' );
		$tone = 'neutral';

		if ( $open > 0 ) {
			$dated = Insights::dated_open_count();
			$hint  = $dated > 0
				? __( 'nothing due this week', 'purchasedesk-for-woocommerce' )
				: __( 'no expected dates filled in', 'purchasedesk-for-woocommerce' );
			$tone  = $dated > 0 ? 'good' : 'warn';
		}

		return array(
			'count' => 0,
			'rows'  => array(),
			'hint'  => $hint,
			'tone'  => $tone,
		);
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

	/**
	 * The live pipeline: draft → ordered → part-received, to scale.
	 *
	 * Deliberately NOT every status. Received and cancelled accumulate forever,
	 * so a bar including them is a bar where the three states a buyer can still
	 * act on are a sliver — the shape stops carrying information at about day
	 * thirty. They get a plain line underneath instead, which is what they are:
	 * history, one click away.
	 *
	 * @param array<string,int> $counts
	 */
	private function pipeline( array $counts ): void {
		$statuses = Orders::statuses();
		$live     = array( Orders::STATUS_DRAFT, Orders::STATUS_ORDERED, Orders::STATUS_PARTIAL );

		$total = 0;
		foreach ( $live as $status ) {
			$total += (int) ( $counts[ $status ] ?? 0 );
		}

		echo '<div class="pdwc-panel pdwc-pipe">';
		printf( '<h2>%s</h2>', esc_html__( 'Purchase order pipeline', 'purchasedesk-for-woocommerce' ) );

		if ( $total < 1 ) {
			printf( '<p class="pdwc-empty">%s</p>', esc_html__( 'No purchase order is open or in draft.', 'purchasedesk-for-woocommerce' ) );
			$this->pipeline_history( $counts );
			echo '</div>';

			return;
		}

		echo '<div class="pdwc-pipe-bar">';
		foreach ( $live as $status ) {
			$n = (int) ( $counts[ $status ] ?? 0 );
			if ( $n < 1 ) {
				continue;
			}

			printf(
				'<span class="pdwc-pipe-seg pdwc-pipe-seg--%1$s" style="flex-grow:%2$d" aria-hidden="true"></span>',
				esc_attr( $status ),
				(int) $n
			);
		}
		echo '</div>';

		echo '<ul class="pdwc-pipe-legend">';
		foreach ( $live as $status ) {
			$n = (int) ( $counts[ $status ] ?? 0 );

			printf(
				'<li><a href="%1$s"><span class="pdwc-dot pdwc-dot--%2$s" aria-hidden="true"></span>%3$s <strong>%4$s</strong></a></li>',
				esc_url(
					$this->url(
						array(
							'view'   => 'orders',
							'status' => $status,
						)
					)
				),
				esc_attr( $status ),
				esc_html( $statuses[ $status ] ?? $status ),
				esc_html( number_format_i18n( $n ) )
			);
		}
		echo '</ul>';

		$this->pipeline_history( $counts );
		echo '</div>';
	}

	/**
	 * Finished and abandoned orders, as a sentence rather than a bar segment.
	 *
	 * Each count is its own literal — "%1$s %2$s" with the status name fed in
	 * would be one msgid a translator cannot see the shape of, and word order
	 * is not English's to decide.
	 *
	 * @param array<string,int> $counts
	 */
	private function pipeline_history( array $counts ): void {
		$done      = (int) ( $counts[ Orders::STATUS_RECEIVED ] ?? 0 );
		$cancelled = (int) ( $counts[ Orders::STATUS_CANCELLED ] ?? 0 );

		if ( $done < 1 && $cancelled < 1 ) {
			return;
		}

		$parts = array();

		if ( $done > 0 ) {
			$parts[] = $this->history_link(
				Orders::STATUS_RECEIVED,
				sprintf(
					/* translators: %s: number of purchase orders. */
					_n( '%s received', '%s received', $done, 'purchasedesk-for-woocommerce' ),
					number_format_i18n( $done )
				)
			);
		}

		if ( $cancelled > 0 ) {
			$parts[] = $this->history_link(
				Orders::STATUS_CANCELLED,
				sprintf(
					/* translators: %s: number of purchase orders. */
					_n( '%s cancelled', '%s cancelled', $cancelled, 'purchasedesk-for-woocommerce' ),
					number_format_i18n( $cancelled )
				)
			);
		}

		printf(
			'<p class="pdwc-pipe-foot">%s</p>',
			wp_kses( implode( ' &nbsp;·&nbsp; ', $parts ), array( 'a' => array( 'href' => array() ) ) )
		);
	}

	/** One already-translated count, linked to the list it describes. */
	private function history_link( string $status, string $text ): string {
		return sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url(
				$this->url(
					array(
						'view'   => 'orders',
						'status' => $status,
					)
				)
			),
			esc_html( $text )
		);
	}

	private function late_panel( array $late, int $total ): void {
		echo '<div class="pdwc-panel">';
		printf( '<h2>%s</h2>', esc_html__( 'Late deliveries', 'purchasedesk-for-woocommerce' ) );

		if ( ! $late ) {
			printf( '<p class="pdwc-empty">%s</p>', esc_html__( 'Nothing is overdue. ', 'purchasedesk-for-woocommerce' ) );
			echo '</div>';
			return;
		}

		echo '<table class="pdwc-mini"><tbody>';
		foreach ( $late as $order ) {
			$days = $this->days_late( (string) $order->expected_date );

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
				esc_html( $this->supplier_label( (int) $order->supplier_id ) )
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
		echo '</tbody></table>';

		if ( $total > count( $late ) ) {
			printf(
				'<p class="pdwc-sub">%s</p>',
				esc_html(
					sprintf(
						/* translators: 1: number of orders shown, 2: number of late orders in all. */
						__( 'The %1$s longest overdue of %2$s.', 'purchasedesk-for-woocommerce' ),
						number_format_i18n( count( $late ) ),
						number_format_i18n( $total )
					)
				)
			);
		}

		echo '</div>';
	}

	/**
	 * What lands in the next seven days.
	 *
	 * The panel a buyer opens the screen for. Every field on it was already in
	 * the orders table; nothing read the expected date FORWARDS, so the only
	 * thing the dashboard could say about a delivery was that it was already
	 * too late to do anything about it.
	 *
	 * @param object[] $rows
	 */
	private function arrivals_panel( array $rows ): void {
		echo '<div class="pdwc-panel">';
		printf(
			'<h2>%s <a class="pdwc-panel-link" href="%s">%s</a></h2>',
			esc_html__( 'Arriving next seven days', 'purchasedesk-for-woocommerce' ),
			esc_url(
				$this->url(
					array(
						'view'   => 'orders',
						'status' => Orders::STATUS_OPEN,
					)
				)
			),
			// Says where it actually goes. "See all" over a seven-day panel
			// promises the rest of the WEEK and delivers the rest of the OPEN
			// list, which are different sets on any shop with a backlog.
			esc_html__( 'All open orders', 'purchasedesk-for-woocommerce' )
		);

		if ( ! $rows ) {
			printf( '<p class="pdwc-empty">%s</p>', esc_html__( 'Nothing is expected in the next seven days.', 'purchasedesk-for-woocommerce' ) );
			echo '</div>';
			return;
		}

		echo '<table class="pdwc-mini"><tbody>';
		foreach ( $rows as $order ) {
			echo '<tr>';
			printf( '<td class="pdwc-when">%s</td>', esc_html( $this->when( (string) $order->expected_date ) ) );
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
				esc_html( $this->supplier_label( (int) $order->supplier_id ) )
			);
			printf(
				'<td class="pdwc-right"><strong>%s</strong><br /><span class="pdwc-sub">%s</span></td>',
				esc_html( number_format_i18n( (float) $order->outstanding ) ),
				esc_html__( 'units due', 'purchasedesk-for-woocommerce' )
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

	/**
	 * Purchase orders raised and never sent.
	 *
	 * The quietest way this plugin fails a shop: the work looks done, the goods
	 * never come, and because a draft is not "on order" the reorder list keeps
	 * asking for the same products. Rendered only when drafts exist — a shop
	 * that sends every order it raises should not carry an empty panel about it.
	 */
	private function drafts_panel( int $drafts ): void {
		if ( $drafts < 1 ) {
			return;
		}

		echo '<div class="pdwc-panel">';
		printf(
			'<h2>%s <a class="pdwc-panel-link" href="%s">%s</a></h2>',
			esc_html__( 'Not sent yet', 'purchasedesk-for-woocommerce' ),
			esc_url(
				$this->url(
					array(
						'view'   => 'orders',
						'status' => Orders::STATUS_DRAFT,
					)
				)
			),
			esc_html__( 'See all', 'purchasedesk-for-woocommerce' )
		);

		printf(
			'<p class="pdwc-sub pdwc-panel-note">%s</p>',
			esc_html(
				sprintf(
					/* translators: %s: number of draft purchase orders. */
					_n(
						'%s draft purchase order. A draft is not on order, so nothing on it counts as coming.',
						'%s draft purchase orders. A draft is not on order, so nothing on them counts as coming.',
						$drafts,
						'purchasedesk-for-woocommerce'
					),
					number_format_i18n( $drafts )
				)
			)
		);

		echo '<table class="pdwc-mini"><tbody>';
		foreach ( Insights::drafts( 6 ) as $order ) {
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
				esc_html( $this->supplier_label( (int) $order->supplier_id ) )
			);
			printf(
				'<td class="pdwc-right"><strong>%s</strong><br /><span class="pdwc-sub">%s</span></td>',
				esc_html(
					sprintf(
						/* translators: %s: number of lines on the purchase order. */
						_n( '%s line', '%s lines', (int) $order->line_count, 'purchasedesk-for-woocommerce' ),
						number_format_i18n( (int) $order->line_count )
					)
				),
				esc_html(
					sprintf(
						/* translators: %s: a human time difference, e.g. "4 days". */
						__( 'edited %s ago', 'purchasedesk-for-woocommerce' ),
						$this->since( (string) $order->updated_at )
					)
				)
			);
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}

	/**
	 * Who we are waiting on, by weight rather than alphabetically.
	 *
	 * Counts and quantities only. The same question asked in money is the Pro
	 * supplier report; asked in units it is simply how a buyer plans a week, and
	 * there is no reason for the free build to withhold it.
	 */
	private function suppliers_panel( int $open ): void {
		if ( $open < 1 ) {
			return;
		}

		$rows = Insights::supplier_load( 6 );
		if ( ! $rows ) {
			return;
		}

		echo '<div class="pdwc-panel">';
		printf( '<h2>%s</h2>', esc_html__( 'Who you are waiting on', 'purchasedesk-for-woocommerce' ) );

		echo '<table class="pdwc-mini"><tbody>';
		foreach ( $rows as $row ) {
			$meta = array();

			if ( $row['late'] > 0 ) {
				$meta[] = sprintf(
					/* translators: %s: number of purchase orders. */
					_n( '%s late', '%s late', $row['late'], 'purchasedesk-for-woocommerce' ),
					number_format_i18n( $row['late'] )
				);
			}

			if ( '' !== $row['next_date'] ) {
				$meta[] = sprintf(
					/* translators: %s: a date, e.g. "Fri 12 Sep". */
					__( 'next %s', 'purchasedesk-for-woocommerce' ),
					$this->when( $row['next_date'] )
				);
			}

			echo '<tr>';

			// supplier_id 0 is a real bucket -- an order can be raised with the
			// "— Supplier —" placeholder left alone -- but it is NOT a filter the
			// order list accepts: Orders::query() gates the supplier clause on
			// ! empty(), so supplier=0 is dropped and the link would open EVERY
			// open order under a row that counted two. That is the same
			// tile-says-2-list-shows-1 mismatch the Open orders tile above was
			// fixed for, so this row states its figures and offers no link.
			$row_label = esc_html( $this->supplier_label( $row['supplier_id'] ) );

			if ( $row['supplier_id'] > 0 ) {
				$row_label = sprintf(
					'<a href="%s">%s</a>',
					esc_url(
						$this->url(
							array(
								'view'     => 'orders',
								'status'   => Orders::STATUS_OPEN,
								'supplier' => $row['supplier_id'],
							)
						)
					),
					$row_label
				);
			}

			printf(
				'<td>%s<br /><span class="pdwc-sub">%s</span></td>',
				wp_kses( $row_label, array( 'a' => array( 'href' => array() ) ) ),
				esc_html( implode( ' · ', $meta ) )
			);
			printf(
				'<td class="pdwc-right"><strong>%s</strong><br /><span class="pdwc-sub">%s</span></td>',
				esc_html( number_format_i18n( $row['outstanding'] ) ),
				esc_html(
					sprintf(
						/* translators: %s: number of open purchase orders. */
						_n( 'in %s order', 'in %s orders', $row['orders'], 'purchasedesk-for-woocommerce' ),
						number_format_i18n( $row['orders'] )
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

		// One line of context the feed cannot give by itself: twelve rows look
		// the same on a shop receiving daily and one that stopped in March.
		$receipts = Insights::receipt_count( 30 );
		printf(
			'<p class="pdwc-sub pdwc-panel-note">%s</p>',
			esc_html(
				sprintf(
					/* translators: %s: number of goods receipts. */
					_n( '%s goods receipt in the last 30 days.', '%s goods receipts in the last 30 days.', $receipts, 'purchasedesk-for-woocommerce' ),
					number_format_i18n( $receipts )
				)
			)
		);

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
				esc_html( $this->since( $item['when'] ) )
			);
			echo '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * What the catalogue has not been told yet.
	 *
	 * The reorder list can only see a product that has a reorder point, and a
	 * purchase order can only be raised for a product that has a supplier. Both
	 * gaps are invisible until somebody wonders why the reorder list is short —
	 * so they are stated here, each beside the filtered grid that closes it a
	 * page at a time.
	 */
	private function gaps_panel(): void {
		$gaps = Insights::setup_gaps();

		if ( $gaps['no_point'] < 1 && $gaps['no_supplier'] < 1 ) {
			return;
		}

		echo '<div class="pdwc-panel pdwc-gaps">';
		printf( '<h2>%s</h2>', esc_html__( 'Set-up gaps', 'purchasedesk-for-woocommerce' ) );

		echo '<ul>';

		if ( $gaps['no_point'] > 0 ) {
			$this->gap_row(
				sprintf(
					/* translators: 1: number of products, 2: total stock-managed products. */
					__( '%1$s of %2$s stock-managed products have no reorder point, so they can never reach the reorder list.', 'purchasedesk-for-woocommerce' ),
					number_format_i18n( $gaps['no_point'] ),
					number_format_i18n( $gaps['total'] )
				),
				array(
					'view'      => 'planning',
					'unplanned' => '1',
				)
			);
		}

		if ( $gaps['no_supplier'] > 0 ) {
			$this->gap_row(
				sprintf(
					/* translators: 1: number of products, 2: total stock-managed products. */
					__( '%1$s of %2$s have no supplier, so no purchase order can be raised for them.', 'purchasedesk-for-woocommerce' ),
					number_format_i18n( $gaps['no_supplier'] ),
					number_format_i18n( $gaps['total'] )
				),
				array(
					'view'       => 'planning',
					'unsupplied' => '1',
				)
			);
		}

		echo '</ul>';

		printf(
			'<p class="pdwc-sub">%s</p>',
			wp_kses(
				sprintf(
					/* translators: %s: link to the import screen. */
					__( 'A spreadsheet fills both in at once — %s.', 'purchasedesk-for-woocommerce' ),
					'<a href="' . esc_url( $this->url( array( 'view' => 'import' ) ) ) . '">'
						. esc_html__( 'Import / Export', 'purchasedesk-for-woocommerce' ) . '</a>'
				),
				array( 'a' => array( 'href' => array() ) )
			)
		);

		echo '</div>';
	}

	/** @param array<string,string> $args The filtered planning view that closes it. */
	private function gap_row( string $text, array $args ): void {
		printf(
			'<li>%1$s <a href="%2$s">%3$s</a></li>',
			esc_html( $text ),
			esc_url( $this->url( $args ) ),
			esc_html__( 'Show just those', 'purchasedesk-for-woocommerce' )
		);
	}

	/* --------------------------------------------------------------------- *
	 * Formatting
	 * --------------------------------------------------------------------- */

	/** A supplier never set, or deleted since, still needs a name on the row. */
	private function supplier_label( int $supplier_id ): string {
		$name = Suppliers::name( $supplier_id );

		return '' !== $name ? $name : __( 'No supplier set', 'purchasedesk-for-woocommerce' );
	}

	/**
	 * A near date, said the way a person would: today, tomorrow, or short form.
	 *
	 * @param string $date A Y-m-d date on the site's clock.
	 */
	private function when( string $date ): string {
		if ( '' === $date ) {
			return '';
		}

		$days = (int) floor(
			( (int) strtotime( $date ) - (int) strtotime( current_time( 'Y-m-d' ) ) ) / DAY_IN_SECONDS
		);

		if ( 0 === $days ) {
			return __( 'Today', 'purchasedesk-for-woocommerce' );
		}

		if ( 1 === $days ) {
			return __( 'Tomorrow', 'purchasedesk-for-woocommerce' );
		}

		// date_i18n localises the day and month NAMES, which is what a reader
		// actually needs here; the order stays fixed because this cell is five
		// characters wide and the site's own date_format is routinely
		// "September 12, 2026". Not run through _x() as a translatable format:
		// nothing in this factory uses _x, and tools/make-pot.php reads its
		// domain from the wrong argument, so the string would silently never
		// reach the catalogue.
		return date_i18n( 'D j M', (int) strtotime( $date ) );
	}

	/**
	 * How long ago, from a datetime written on the site's clock.
	 *
	 * created_at and updated_at are written by current_time( 'mysql' ) — local,
	 * not UTC — so the comparison has to shift now by the same offset. Two
	 * panels were about to do this inline; a second copy is how the two drift.
	 */
	private function since( string $mysql_local ): string {
		// (float), not (int): gmt_offset is stored as a numeric STRING and half
		// and quarter-hour zones are real ones -- India is "5.5", Nepal "5.75",
		// Chatham "12.75". Casting to int threw the fraction away and handed
		// human_time_diff() a "now" that was up to 45 minutes wrong, in the
		// direction that makes a movement look older than it is.
		return human_time_diff(
			(int) strtotime( $mysql_local ),
			time() + (int) round( (float) get_option( 'gmt_offset' ) * HOUR_IN_SECONDS )
		);
	}

	/**
	 * How many whole days past its expected date an order is.
	 *
	 * Both sides on the SITE's clock. expected_date is a DATE written and
	 * compared with current_time() (Insights::overdue), so measuring it against
	 * time() -- a true UTC epoch -- put the answer a day out for a shop far
	 * enough from Greenwich, in the hours either side of midnight where the
	 * badge is read most.
	 */
	private function days_late( string $expected ): int {
		if ( '' === $expected ) {
			return 1;
		}

		return (int) floor(
			( (int) strtotime( current_time( 'Y-m-d' ) ) - (int) strtotime( $expected ) ) / DAY_IN_SECONDS
		);
	}

	private function url( array $args ): string {
		return add_query_arg(
			array_merge( array( 'page' => $this->core->slug() ), $args ),
			admin_url( 'admin.php' )
		);
	}
}
