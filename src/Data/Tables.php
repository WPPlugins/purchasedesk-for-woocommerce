<?php
/**
 * Custom tables. Purchase orders are transactional records, not content, so
 * they live in their own tables rather than wp_posts — suppliers stay a post
 * type precisely because sibling plugins need a stable, zero-API way to read a
 * supplier name (see docs/ECOSYSTEM.md).
 *
 * @package ErenLabs\PurchaseDesk
 */

namespace ErenLabs\PurchaseDesk\Data;

defined( 'ABSPATH' ) || exit;

final class Tables {

	/** Short identifier prefix. Four chars minimum — wp.org rejects three. */
	public const PREFIX = 'pdwc_';

	public static function orders(): string {
		global $wpdb;
		return $wpdb->prefix . self::PREFIX . 'orders';
	}

	public static function lines(): string {
		global $wpdb;
		return $wpdb->prefix . self::PREFIX . 'lines';
	}

	public static function receipts(): string {
		global $wpdb;
		return $wpdb->prefix . self::PREFIX . 'receipts';
	}

	public static function adjustments(): string {
		global $wpdb;
		return $wpdb->prefix . self::PREFIX . 'adjustments';
	}

	/** @return string[] */
	public static function all(): array {
		return array( self::orders(), self::lines(), self::receipts(), self::adjustments() );
	}

	/**
	 * Create or upgrade the schema. Idempotent — dbDelta diffs the definition,
	 * so this is safe to call on every version change.
	 *
	 * Table identifiers are interpolated here on purpose: dbDelta cannot parse
	 * the %i placeholder (Trac #63976). Every OTHER query in this plugin uses
	 * %i. The values are $wpdb->prefix + literals, never user input.
	 */
	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$orders          = self::orders();
		$lines           = self::lines();
		$receipts        = self::receipts();
		$adjustments     = self::adjustments();

		// Note the TWO spaces in "PRIMARY KEY  (id)" — dbDelta requires them.
		dbDelta(
			"CREATE TABLE {$orders} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				reference VARCHAR(64) NOT NULL DEFAULT '',
				supplier_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				status VARCHAR(20) NOT NULL DEFAULT 'draft',
				currency VARCHAR(3) NOT NULL DEFAULT '',
				order_date DATETIME NULL DEFAULT NULL,
				expected_date DATE NULL DEFAULT NULL,
				notes TEXT NULL,
				total DOUBLE NOT NULL DEFAULT 0,
				extra_cost DOUBLE NOT NULL DEFAULT 0,
				created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
				updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
				PRIMARY KEY  (id),
				KEY status (status),
				KEY supplier_id (supplier_id),
				KEY reference (reference)
			) {$charset_collate};"
		);

		dbDelta(
			"CREATE TABLE {$lines} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				order_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				product_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				variation_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				sku VARCHAR(100) NOT NULL DEFAULT '',
				supplier_sku VARCHAR(100) NULL DEFAULT NULL,
				name VARCHAR(255) NOT NULL DEFAULT '',
				qty_ordered DOUBLE NOT NULL DEFAULT 0,
				qty_received DOUBLE NOT NULL DEFAULT 0,
				unit_cost DOUBLE NOT NULL DEFAULT 0,
				line_total DOUBLE NOT NULL DEFAULT 0,
				sort_order INT NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY order_id (order_id),
				KEY target (product_id, variation_id)
			) {$charset_collate};"
		);

		dbDelta(
			"CREATE TABLE {$receipts} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				order_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				line_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				product_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				variation_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				qty DOUBLE NOT NULL DEFAULT 0,
				unit_cost DOUBLE NOT NULL DEFAULT 0,
				landed_unit DOUBLE NOT NULL DEFAULT 0,
				cost_before DOUBLE NULL DEFAULT NULL,
				cost_after DOUBLE NULL DEFAULT NULL,
				cost_written TINYINT(1) NOT NULL DEFAULT 0,
				stock_before DOUBLE NULL DEFAULT NULL,
				stock_after DOUBLE NULL DEFAULT NULL,
				unmanaged_status VARCHAR(20) NULL DEFAULT NULL,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				note VARCHAR(255) NOT NULL DEFAULT '',
				reverses_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
				PRIMARY KEY  (id),
				KEY order_id (order_id),
				KEY line_id (line_id),
				KEY reverses_id (reverses_id),
				KEY target (product_id, variation_id)
			) {$charset_collate};"
		);

		// Stock changes that are NOT a purchase receipt: damage, loss, customer
		// returns, corrections. Kept in its own table rather than bolted onto
		// receipts, because a receipt is bound to a purchase-order line and
		// these deliberately are not.
		dbDelta(
			"CREATE TABLE {$adjustments} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				product_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				variation_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				delta DOUBLE NOT NULL DEFAULT 0,
				reason VARCHAR(20) NOT NULL DEFAULT '',
				stock_before DOUBLE NULL DEFAULT NULL,
				stock_after DOUBLE NULL DEFAULT NULL,
				unit_cost DOUBLE NULL DEFAULT NULL,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				note VARCHAR(255) NOT NULL DEFAULT '',
				created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
				PRIMARY KEY  (id),
				KEY target (product_id, variation_id),
				KEY reason (reason),
				KEY created_at (created_at)
			) {$charset_collate};"
		);

		self::$landed = null;
	}

	/** @var bool|null Answer of has_landed(), once per request. */
	private static $landed = null;

	/**
	 * Did this database get the two landed cost columns (1.0.21)?
	 *
	 * A database user who may not ALTER keeps the old tables. Everything else goes
	 * on working there; a freight field that takes an amount and loses it must not
	 * be offered.
	 */
	public static function has_landed(): bool {
		global $wpdb;

		if ( null === self::$landed ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the schema itself is the question; the answer is kept for the request.
			self::$landed = $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', self::orders(), 'extra_cost' ) )
				&& $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', self::receipts(), 'landed_unit' ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		return self::$landed;
	}
}
