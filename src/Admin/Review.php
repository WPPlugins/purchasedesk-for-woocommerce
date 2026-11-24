<?php
/**
 * Review engine: asks for a WordPress.org review only when the plugin has
 * demonstrably worked for this shop — deliveries actually booked into stock
 * through it, over enough days of use. Shown on the dashboard only, fully
 * dismissible (guideline 11 friendly).
 *
 * The test is always BEHAVIOUR, never a question. We do not ask "are you happy?"
 * and route the unhappy answer away from the review page: that is review gating,
 * it is what gets a listing pulled, and it is not what this does. Anyone can
 * review at any time; this only decides who is worth interrupting.
 *
 * @package ErenLabs\PurchaseDesk
 */

namespace ErenLabs\PurchaseDesk\Admin;

use ErenLabs\PurchaseDesk\Bootstrap;
use ErenLabs\PurchaseDesk\Data\Tables;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Core;

defined( 'ABSPATH' ) || exit;

final class Review {

	/** @var Core */
	private $core;

	public function __construct( Core $core ) {
		$this->core = $core;

		// Bundled in a host product there is no plugin of this name on the
		// store's Plugins screen to review: the ask is the host's to make, on
		// its own listing, if it makes one at all.
		if ( Bootstrap::embedded() ) {
			return;
		}

		add_action( 'admin_notices', array( $this, 'maybe_render' ) );
		add_action( 'admin_init', array( $this, 'handle_action' ) );
	}

	/**
	 * The capability the ask is gated on.
	 *
	 * Same three-tier fallback as every screen: activation grants the custom cap,
	 * but a manual FTP install never ran it, and locking the shop owner out of a
	 * notice is as wrong as locking them out of a screen.
	 */
	private function cap(): string {
		$own = $this->core->id( 'manage' );

		if ( current_user_can( $own ) ) {
			return $own;
		}

		return current_user_can( 'manage_woocommerce' ) ? 'manage_woocommerce' : 'manage_options';
	}

	/** Option holding { status, snooze_until }. */
	private function option(): string {
		return $this->core->id( 'review' );
	}

	/** Option holding the moment this shop started using the plugin. */
	public function stamp_option(): string {
		return $this->core->id( 'activated_at' );
	}

	/**
	 * Current notice state.
	 *
	 * @return array{status:string,snooze_until:int}
	 */
	private function state(): array {
		$state = get_option( $this->option(), array() );

		return array(
			'status'       => isset( $state['status'] ) ? (string) $state['status'] : 'pending',
			'snooze_until' => isset( $state['snooze_until'] ) ? (int) $state['snooze_until'] : 0,
		);
	}

	/**
	 * How many deliveries this shop has booked into stock through the plugin.
	 *
	 * Reversals are excluded on both sides: a reversal row is not a delivery, and
	 * a receipt that was later reversed did not end up putting anything on the
	 * shelf. Counting either would be counting a correction as an achievement.
	 */
	public function receipts(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- count over our own table.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i r LEFT JOIN %i x ON x.reverses_id = r.id WHERE r.reverses_id = 0 AND x.id IS NULL',
				Tables::receipts(),
				Tables::receipts()
			)
		);
	}

	/**
	 * When this shop started using the plugin.
	 *
	 * New installs are stamped on activation. An install that predates this
	 * engine has no stamp, and starting its clock today would punish the shops
	 * that have used the plugin longest — so the first purchase order they ever
	 * raised is used instead, and only a shop with no history starts from now.
	 */
	public function started_at(): int {
		$stamp = (int) get_option( $this->stamp_option(), 0 );
		if ( $stamp > 0 ) {
			return $stamp;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off backfill.
		$first = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN( created_at ) FROM %i', Tables::orders() ) );

		// A zero date is what an empty table answers with; it must not become 1970.
		$stamp = ( $first && '0000-00-00 00:00:00' !== $first ) ? (int) strtotime( (string) $first . ' UTC' ) : time();
		if ( $stamp <= 0 ) {
			$stamp = time();
		}

		update_option( $this->stamp_option(), $stamp, false );

		return $stamp;
	}

	/** Whether the ask should be shown right now. */
	public function should_show(): bool {
		$state = $this->state();
		if ( 'pending' !== $state['status'] ) {
			return false;
		}
		if ( $state['snooze_until'] > time() ) {
			return false;
		}

		$started = $this->started_at();
		/**
		 * Filter the minimum days of use before asking for a review.
		 *
		 * @param int $days Default 7.
		 */
		$min_days = (int) apply_filters( $this->core->id( 'review_min_days' ), 7 );
		if ( ! $started || ( time() - $started ) < $min_days * DAY_IN_SECONDS ) {
			return false;
		}

		/**
		 * Filter how many booked-in deliveries count as "it worked for me".
		 *
		 * Five, not fifty: a purchasing desk sees deliveries, not transactions.
		 * Five orders raised, sent and received is a shop that has run its whole
		 * buying cycle through the plugin more than once.
		 *
		 * @param int $receipts Default 5.
		 */
		return $this->receipts() >= (int) apply_filters( $this->core->id( 'review_min_receipts' ), 5 );
	}

	/**
	 * Render the ask — on the dashboard only.
	 *
	 * Every screen in this plugin shares one page slug and differs by `view`, and
	 * the working views are working surfaces: somebody on `orders` may be counting
	 * a delivery in, `import` is a wizard mid-flight. The dashboard is the one
	 * screen a merchant arrives at rather than works in.
	 */
	public function maybe_render(): void {
		// The menu slug, not the screen id: the screen id is built from the
		// TRANSLATED menu title, so it changes with the site language.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only screen check.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'dashboard';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( $this->core->slug() !== $page || 'dashboard' !== $view ) {
			return;
		}
		if ( ! current_user_can( $this->cap() ) || ! $this->should_show() ) {
			return;
		}

		$receipts = $this->receipts();
		$url      = static function ( $action ) {
			return wp_nonce_url( add_query_arg( 'purchasedesk_review', $action ), 'purchasedesk_review' );
		};
		// Deliberately NOT using the .notice class: several hosts and plugins hide
		// all .notice elements globally; a self-styled banner survives them.
		?>
		<div class="pd-review-notice" style="display:flex;flex-wrap:wrap;align-items:center;gap:14px;padding:12px 16px;margin:12px 20px 8px 2px;background:#fff;border:1px solid #dcdcde;border-left:4px solid #2271b1;border-radius:4px;box-shadow:0 1px 2px rgba(0,0,0,.05);">
			<span style="font-size:26px;line-height:1;">📦</span>
			<div style="flex:1;">
				<p style="margin:0 0 2px;font-weight:600;">
					<?php
					printf(
						/* translators: %d: number of deliveries booked into stock */
						esc_html__( 'You have booked %d deliveries into stock with PurchaseDesk.', 'purchasedesk-for-woocommerce' ),
						(int) $receipts
					);
					?>
				</p>
				<p style="margin:0;color:#50575e;">
					<?php esc_html_e( 'If it has earned its place in your buying routine, a quick review on WordPress.org would help us a lot. Thank you!', 'purchasedesk-for-woocommerce' ); ?>
				</p>
			</div>
			<a class="button button-primary" target="_blank" rel="noopener" href="<?php echo esc_url( $url( 'done' ) ); ?>" onclick="window.open('https://wordpress.org/support/plugin/purchasedesk-for-woocommerce/reviews/#new-post','_blank');">
				<?php esc_html_e( '⭐ Leave a review', 'purchasedesk-for-woocommerce' ); ?>
			</a>
			<a class="button" href="<?php echo esc_url( $url( 'later' ) ); ?>"><?php esc_html_e( 'Maybe later', 'purchasedesk-for-woocommerce' ); ?></a>
			<a href="<?php echo esc_url( $url( 'never' ) ); ?>" style="color:#757575;text-decoration:none;"><?php esc_html_e( 'Don&#8217;t ask again', 'purchasedesk-for-woocommerce' ); ?></a>
		</div>
		<?php
	}

	/** Persist the user's choice (done / later / never) and clean the URL. */
	public function handle_action(): void {
		if ( ! isset( $_GET['purchasedesk_review'] ) || ! current_user_can( $this->cap() ) ) {
			return;
		}
		check_admin_referer( 'purchasedesk_review' );

		$action = sanitize_key( wp_unslash( $_GET['purchasedesk_review'] ) );
		$state  = $this->state();

		if ( 'done' === $action || 'never' === $action ) {
			$state['status'] = ( 'done' === $action ) ? 'done' : 'never';
		} elseif ( 'later' === $action ) {
			/**
			 * Filter the snooze duration in days for "maybe later".
			 *
			 * @param int $days Default 14.
			 */
			$state['snooze_until'] = time() + (int) apply_filters( $this->core->id( 'review_snooze_days' ), 14 ) * DAY_IN_SECONDS;
		} else {
			return;
		}

		update_option( $this->option(), $state, false );
		wp_safe_redirect( remove_query_arg( array( 'purchasedesk_review', '_wpnonce' ) ) );
		exit;
	}
}
