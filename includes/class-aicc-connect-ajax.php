<?php
defined( 'ABSPATH' ) || exit;

/**
 * CP2A-8 -- admin-ajax surface for the Connect AICC flow: starting a
 * connect attempt (opens a new tab to the Control Plane) and polling for
 * its outcome. Both require manage_woocommerce (same capability the
 * settings page itself is gated behind) and a REST-style nonce, matching
 * this Plugin's existing wp_ajax_ conventions (see AICC_Reco's own
 * ajax_ask()).
 */
class AICC_Connect_Ajax {

	const NONCE_ACTION = 'aicc_connect_nonce';

	public static function init() {
		add_action( 'wp_ajax_aicc_connect_start', array( __CLASS__, 'ajax_start' ) );
		add_action( 'wp_ajax_aicc_connect_poll', array( __CLASS__, 'ajax_poll' ) );
		add_action( 'wp_ajax_aicc_connect_abandon', array( __CLASS__, 'ajax_abandon' ) );
	}

	public static function ajax_start() {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'copilt-recommendations-for-woocommerce' ) ) );
		}

		// WordPress.org profile: nothing starts until the merchant has acknowledged what AICC receives (the tick may arrive with this request).
		$ack_ticked = isset( $_POST['data_ack'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['data_ack'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the AJAX nonce was verified at the top of this method.
		if ( ! AICC_Settings::ack_for_request( $ack_ticked ) ) {
			wp_send_json_error( array( 'message' => AICC_Settings::data_ack_required_message() ) );
		}

		$result = AICC_License_Client::initiate_connect();
		if ( empty( $result['ok'] ) ) {
			wp_send_json_error( array( 'message' => $result['message'] ?? __( 'Could not start Connect Copilt.', 'copilt-recommendations-for-woocommerce' ) ) );
		}

		wp_send_json_success( array( 'connect_url' => $result['connect_url'], 'token' => $result['token'] ) );
	}

	public static function ajax_poll() {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'copilt-recommendations-for-woocommerce' ) ) );
		}

		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		if ( '' === $token ) {
			wp_send_json_error( array( 'message' => __( 'Missing connect token.', 'copilt-recommendations-for-woocommerce' ) ) );
		}

		$result = AICC_License_Client::poll_connect( $token );
		if ( empty( $result['ok'] ) ) {
			wp_send_json_error( array( 'status' => $result['status'] ?? 'error', 'message' => $result['message'] ?? __( 'Could not check connection status.', 'copilt-recommendations-for-woocommerce' ) ) );
		}

		wp_send_json_success( $result );
	}

	/**
	 * CP2A-19 (owner-observed defect): "Start over" on the Payment
	 * awaiting confirmation screen -- the merchant-initiated trigger for
	 * AICC_License_Client::abandon_connect(), which owns the actual safety
	 * decision and the Control-Plane-side order cancellation.
	 */
	public static function ajax_abandon() {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'copilt-recommendations-for-woocommerce' ) ) );
		}

		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		if ( '' === $token ) {
			wp_send_json_error( array( 'message' => __( 'Missing connect token.', 'copilt-recommendations-for-woocommerce' ) ) );
		}

		// Pre-purchase "Start over" asks the Control Plane to refuse (rather
		// than cancel) if a real order turns out to exist for the token.
		$unpurchased_only = ! empty( $_POST['unpurchased'] );
		$result           = AICC_License_Client::abandon_connect( $token, $unpurchased_only );
		if ( empty( $result['ok'] ) ) {
			wp_send_json_error( array(
				'code'    => $result['code'] ?? '',
				'message' => $result['message'] ?? __( 'Could not start over right now.', 'copilt-recommendations-for-woocommerce' ),
			) );
		}

		wp_send_json_success( $result );
	}
}
