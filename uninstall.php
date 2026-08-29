<?php
/**
 * wp.org uninstall entry point.
 *
 * Thin on purpose: the actual routine lives in includes/uninstall-cleanup.php so
 * the pro build — which must NOT ship this file, because Freemius rejects any
 * upload containing it (docs/FREEMIUS.md Trap 1) — can reach the same code
 * through Freemius's `after_uninstall` action.
 *
 * @package ErenLabs\PurchaseDesk
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/uninstall-cleanup.php';

purchasedesk_uninstall_cleanup();
