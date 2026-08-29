<?php
/**
 * One request gate for AJAX/REST-style handlers: nonce + capability + consistent
 * JSON error. Deliberately NOT a REST/AJAX framework — a single helper that the
 * scoping pipeline must prove still works after prefixing.
 *
 * @package Hakki\WooCore
 */

namespace ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Security;

use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Core;

defined( 'ABSPATH' ) || exit;

final class Request {

	/** @var Core */
	private $core;

	public function __construct( Core $core ) {
		$this->core = $core;
	}

	/**
	 * Verify a nonce + capability for the current request. On failure, send a
	 * consistent JSON error and stop. Returns true when the caller may proceed.
	 *
	 * @param string $capability Required capability.
	 * @param string $action     Nonce action suffix (slug-scoped internally).
	 * @param string $nonce_field POST/GET field holding the nonce.
	 */
	public function verify( string $capability, string $action = 'action', string $nonce_field = '_wpnonce' ): bool {
		$nonce = isset( $_REQUEST[ $nonce_field ] )
			? sanitize_text_field( wp_unslash( $_REQUEST[ $nonce_field ] ) )
			: '';

		if ( ! wp_verify_nonce( $nonce, $this->core->nonce_action( $action ) ) ) {
			$this->fail( 'invalid_nonce', __( 'Security check failed.', 'purchasedesk-for-woocommerce' ), 403 );
			return false;
		}
		if ( ! current_user_can( $capability ) ) {
			$this->fail( 'forbidden', __( 'You are not allowed to do this.', 'purchasedesk-for-woocommerce' ), 403 );
			return false;
		}
		return true;
	}

	/*
	 * There is deliberately no generic request-sanitizing helper on this class.
	 *
	 * Request data is cleaned with a CORE WordPress function on the line that
	 * reads it, so that both a reader and a static analyser can see the
	 * sanitization at the point of the read:
	 *
	 *   $n   = isset( $_POST['qty'] ) ? absint( wp_unslash( $_POST['qty'] ) ) : 0;
	 *   $ids = isset( $_POST['ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['ids'] ) ) : array();
	 *   $s   = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
	 *
	 * Read the keys you own, one per line, rather than a whole request body at
	 * once, and derive that key list from wherever the form is defined so a new
	 * field cannot be added to a screen and silently never save. Core's
	 * sanitizers return '' for an array, so an unexpected `field[]` degrades to
	 * a default instead of raising a warning.
	 */

	/**
	 * Create a slug-scoped nonce for output in a form/JS.
	 */
	public function create_nonce( string $action = 'action' ): string {
		return wp_create_nonce( $this->core->nonce_action( $action ) );
	}

	/**
	 * Consistent JSON error envelope.
	 */
	public function fail( string $code, string $message, int $status = 400 ): void {
		wp_send_json_error(
			array(
				'code'    => $code,
				'message' => $message,
			),
			$status
		);
	}

	/**
	 * Consistent JSON success envelope.
	 *
	 * @param mixed $data
	 */
	public function ok( $data = null ): void {
		wp_send_json_success( $data );
	}
}
