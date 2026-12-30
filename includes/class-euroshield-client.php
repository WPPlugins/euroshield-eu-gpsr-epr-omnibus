<?php
/**
 * EuroShield Cloud API Client for WooCommerce.
 *
 * @package EuroShield_WC
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EuroShield_WC_Client {
	public function get_api_base() {
		$base = get_option( 'euroshield_wc_api_url', EUROSHIELD_WC_DEFAULT_API );
		return rtrim( trim( $base ), '/' );
	}

	public function get_api_key() {
		return trim( (string) get_option( 'euroshield_wc_api_key', '' ) );
	}

	public function is_connected() {
		return ! empty( $this->get_api_key() );
	}

	public function request( $method, $endpoint, $payload = null ) {
		$url     = $this->get_api_base() . $endpoint;
		$headers = array(
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json',
		);

		$api_key = $this->get_api_key();
		if ( ! empty( $api_key ) ) {
			$headers['X-EuroShield-Key'] = $api_key;
		}

		$args = array(
			'method'  => strtoupper( $method ),
			'timeout' => 15,
			'headers' => $headers,
		);

		if ( null !== $payload && in_array( strtoupper( $method ), array( 'POST', 'PUT', 'PATCH' ), true ) ) {
			$args['body'] = wp_json_encode( $payload );
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return array(
				'ok'    => false,
				'error' => $response->get_error_message(),
			);
		}

		$status = wp_remote_retrieve_response_code( $response );
		$body   = wp_remote_retrieve_body( $response );
		$data   = json_decode( $body, true );

		if ( $status >= 400 || ! is_array( $data ) ) {
			return array(
				'ok'     => false,
				'status' => $status,
				'error'  => is_array( $data ) && ! empty( $data['error'] ) ? $data['error'] : 'HTTP ' . $status,
			);
		}

		return $data;
	}

	public function connect_store( $email = '' ) {
		return $this->request(
			'POST',
			'/api/woo/connect',
			array(
				'siteUrl'      => home_url(),
				'contactEmail' => $email ? $email : get_option( 'admin_email' ),
			)
		);
	}

	public function get_config() {
		return $this->request( 'GET', '/api/woo/config' );
	}

	public function save_config( $payload ) {
		return $this->request( 'POST', '/api/woo/config', $payload );
	}

	public function sync_products( $products ) {
		return $this->request(
			'POST',
			'/api/woo/products/sync',
			array(
				'products' => $products,
			)
		);
	}

	public function send_order_event( $payload ) {
		return $this->request( 'POST', '/api/woo/orders/event', $payload );
	}

	public function get_epr_report( $from = '', $to = '' ) {
		$query = array();
		if ( ! empty( $from ) ) {
			$query['from'] = $from;
		}
		if ( ! empty( $to ) ) {
			$query['to'] = $to;
		}
		$qs = ! empty( $query ) ? '?' . http_build_query( $query ) : '';
		return $this->request( 'GET', '/api/woo/epr/report' . $qs );
	}
}
