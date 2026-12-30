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
	/**
	 * Normalizes an API base URL and rejects hosts outside the allowed list.
	 *
	 * Self-hosted deployments can whitelist a host with the EUROSHIELD_WC_API_HOST
	 * constant in wp-config.php or the euroshield_wc_allowed_api_hosts filter.
	 *
	 * @param string $raw Raw API base URL.
	 * @return string
	 */
	public static function normalize_api_base( $raw ) {
		$base = rtrim( trim( (string) $raw ), '/' );
		if ( '' === $base ) {
			return EUROSHIELD_WC_DEFAULT_API;
		}
		$scheme = strtolower( (string) wp_parse_url( $base, PHP_URL_SCHEME ) );
		$host   = strtolower( (string) wp_parse_url( $base, PHP_URL_HOST ) );
		if ( 'https' !== $scheme || '' === $host ) {
			return EUROSHIELD_WC_DEFAULT_API;
		}

		$allowed = array( strtolower( (string) wp_parse_url( EUROSHIELD_WC_DEFAULT_API, PHP_URL_HOST ) ) );
		if ( defined( 'EUROSHIELD_WC_API_HOST' ) && is_string( EUROSHIELD_WC_API_HOST ) && '' !== trim( EUROSHIELD_WC_API_HOST ) ) {
			$extra  = trim( EUROSHIELD_WC_API_HOST );
			$parsed = wp_parse_url( false === strpos( $extra, '://' ) ? 'https://' . $extra : $extra, PHP_URL_HOST );
			if ( is_string( $parsed ) && '' !== $parsed ) {
				$allowed[] = strtolower( $parsed );
			}
		}
		$allowed = apply_filters( 'euroshield_wc_allowed_api_hosts', $allowed );
		$allowed = array_map( 'strtolower', array_filter( array_map( 'strval', (array) $allowed ) ) );
		if ( ! in_array( $host, $allowed, true ) ) {
			return EUROSHIELD_WC_DEFAULT_API;
		}
		return $base;
	}

	/**
	 * Returns the validated HTTPS API base URL, falling back to the default endpoint.
	 *
	 * @return string
	 */
	public function get_api_base() {
		return self::normalize_api_base( get_option( 'euroshield_wc_api_url', EUROSHIELD_WC_DEFAULT_API ) );
	}

	/**
	 * Returns the stored EuroShield API key.
	 *
	 * @return string
	 */
	public function get_api_key() {
		return trim( (string) get_option( 'euroshield_wc_api_key', '' ) );
	}

	/**
	 * Whether an API key is currently stored.
	 *
	 * @return bool
	 */
	public function is_connected() {
		return '' !== $this->get_api_key();
	}

	/**
	 * Performs an HTTPS JSON request to EuroShield Cloud.
	 *
	 * @param string     $method   HTTP method.
	 * @param string     $endpoint Relative API path starting with '/'.
	 * @param mixed|null $payload  Optional JSON request body.
	 * @param int        $timeout  Request timeout in seconds.
	 * @return array
	 */
	public function request( $method, $endpoint, $payload = null, $timeout = 15 ) {
		$url    = $this->get_api_base() . $endpoint;
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		if ( 'https' !== strtolower( (string) $scheme ) ) {
			return array(
				'ok'    => false,
				'error' => __( 'EuroShield Cloud API URL must use HTTPS.', 'euroshield-eu-gpsr-epr-omnibus' ),
			);
		}

		$headers = array(
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json',
		);

		$api_key = $this->get_api_key();
		if ( '' !== $api_key ) {
			$headers['X-EuroShield-Key'] = $api_key;
		}

		$upper_method = strtoupper( (string) $method );
		$args         = array(
			'method'      => $upper_method,
			'timeout'     => max( 1, (int) $timeout ),
			'redirection' => 0,
			'sslverify'   => true,
			'headers'     => $headers,
		);

		if ( null !== $payload && in_array( $upper_method, array( 'POST', 'PUT', 'PATCH' ), true ) ) {
			$encoded = wp_json_encode( $payload );
			if ( false === $encoded ) {
				return array(
					'ok'    => false,
					'error' => __( 'Failed to encode request payload as JSON.', 'euroshield-eu-gpsr-epr-omnibus' ),
				);
			}
			$args['body'] = $encoded;
		}

		$response = wp_safe_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return array(
				'ok'    => false,
				'error' => $response->get_error_message(),
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = (string) wp_remote_retrieve_body( $response );
		$data   = json_decode( $body, true );

		if ( $status < 200 || $status >= 300 || ! is_array( $data ) ) {
			$err_msg = is_array( $data ) && ! empty( $data['error'] )
				? (string) $data['error']
				: sprintf(
					/* translators: %d: HTTP status code */
					__( 'Unexpected response from EuroShield Cloud (HTTP %d).', 'euroshield-eu-gpsr-epr-omnibus' ),
					$status
				);
			return array(
				'ok'     => false,
				'status' => $status,
				'error'  => $err_msg,
			);
		}

		return $data;
	}

	/**
	 * Connects or rotates credentials for this WooCommerce site.
	 *
	 * @param string $email Contact email address.
	 * @return array
	 */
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

	/**
	 * Fetches cloud configuration.
	 *
	 * @return array
	 */
	public function get_config() {
		return $this->request( 'GET', '/api/woo/config', null, 8 );
	}

	/**
	 * Saves cloud configuration.
	 *
	 * @param array $payload Configuration payload.
	 * @return array
	 */
	public function save_config( $payload ) {
		return $this->request( 'POST', '/api/woo/config', $payload, 12 );
	}

	/**
	 * Syncs products in chunks of 100 to respect the backend batch limit.
	 *
	 * @param array $products Product payloads.
	 * @param int   $timeout  Per-request timeout in seconds.
	 * @return array
	 */
	public function sync_products( $products, $timeout = 15 ) {
		$items = array_values( is_array( $products ) ? $products : array() );
		if ( empty( $items ) ) {
			return array(
				'ok'          => true,
				'syncedCount' => 0,
				'results'     => array(),
			);
		}

		$store_currency = function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '';
		foreach ( $items as $idx => $item ) {
			if ( is_array( $item ) && empty( $item['currencyCode'] ) && '' !== $store_currency ) {
				$items[ $idx ]['currencyCode'] = $store_currency;
			}
		}

		$total_synced = 0;
		$all_results  = array();
		$chunks       = array_chunk( $items, 100 );

		foreach ( $chunks as $chunk ) {
			$res = $this->request(
				'POST',
				'/api/woo/products/sync',
				array( 'products' => $chunk ),
				$timeout
			);
			if ( empty( $res['ok'] ) ) {
				return $res;
			}
			$total_synced += intval( $res['syncedCount'] ?? 0 );
			if ( ! empty( $res['results'] ) && is_array( $res['results'] ) ) {
				$all_results = array_merge( $all_results, $res['results'] );
			}
		}

		return array(
			'ok'          => true,
			'syncedCount' => $total_synced,
			'results'     => $all_results,
		);
	}

	/**
	 * Sends a WooCommerce order lifecycle event.
	 *
	 * @param array $payload Order event payload.
	 * @param int   $timeout Timeout in seconds.
	 * @return array
	 */
	public function send_order_event( $payload, $timeout = 5 ) {
		return $this->request( 'POST', '/api/woo/orders/event', $payload, $timeout );
	}

	/**
	 * Fetches JSON EPR packaging summary.
	 *
	 * @param string $from Optional start date (YYYY-MM-DD).
	 * @param string $to   Optional end date (YYYY-MM-DD).
	 * @return array
	 */
	public function get_epr_report( $from = '', $to = '' ) {
		$query = $this->build_report_query( $from, $to );
		$qs    = ! empty( $query ) ? '?' . http_build_query( $query ) : '';
		return $this->request( 'GET', '/api/woo/epr/report' . $qs, null, 8 );
	}

	/**
	 * Downloads the EPR CSV report from EuroShield Cloud.
	 *
	 * @param string $from Optional start date (YYYY-MM-DD).
	 * @param string $to   Optional end date (YYYY-MM-DD).
	 * @return array{ok:bool,csv?:string,error?:string,status?:int}
	 */
	public function get_epr_report_csv( $from = '', $to = '' ) {
		$query           = $this->build_report_query( $from, $to );
		$query['format'] = 'csv';
		$url             = $this->get_api_base() . '/api/woo/epr/report?' . http_build_query( $query );

		$headers = array( 'Accept' => 'text/csv, application/json' );
		$api_key = $this->get_api_key();
		if ( '' !== $api_key ) {
			$headers['X-EuroShield-Key'] = $api_key;
		}

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'     => 15,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => $headers,
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'ok'    => false,
				'error' => $response->get_error_message(),
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = (string) wp_remote_retrieve_body( $response );
		if ( $status < 200 || $status >= 300 ) {
			$decoded = json_decode( $body, true );
			return array(
				'ok'     => false,
				'status' => $status,
				'error'  => is_array( $decoded ) && ! empty( $decoded['error'] )
					? (string) $decoded['error']
					: sprintf(
						/* translators: %d: HTTP status code */
						__( 'Could not download EPR CSV (HTTP %d).', 'euroshield-eu-gpsr-epr-omnibus' ),
						$status
					),
			);
		}

		$content_type = wp_remote_retrieve_header( $response, 'content-type' );
		$content_type = is_array( $content_type ) ? implode( ',', $content_type ) : (string) $content_type;
		$media_type   = strtolower( trim( explode( ';', $content_type )[0] ) );
		if ( ! in_array( $media_type, array( 'text/csv', 'application/csv' ), true ) ) {
			return array(
				'ok'    => false,
				'error' => __( 'EuroShield Cloud returned an unexpected content type instead of a CSV report.', 'euroshield-eu-gpsr-epr-omnibus' ),
			);
		}
		if ( strlen( $body ) > 10 * 1024 * 1024 ) {
			return array(
				'ok'    => false,
				'error' => __( 'The EPR CSV report is too large to download safely.', 'euroshield-eu-gpsr-epr-omnibus' ),
			);
		}
		if ( preg_match( '/^\s*<(!doctype|html)/i', $body ) ) {
			return array(
				'ok'    => false,
				'error' => __( 'EuroShield Cloud returned an HTML page instead of a CSV report.', 'euroshield-eu-gpsr-epr-omnibus' ),
			);
		}

		return array(
			'ok'  => true,
			'csv' => $body,
		);
	}

	/**
	 * Normalizes optional date query parameters for EPR report endpoints.
	 *
	 * @param string $from Start date.
	 * @param string $to   End date.
	 * @return array
	 */
	private function build_report_query( $from = '', $to = '' ) {
		$query = array();
		$from  = trim( (string) $from );
		$to    = trim( (string) $to );
		if ( '' !== $from && preg_match( '/^\d{4}-\d{2}-\d{2}/', $from ) ) {
			$query['from'] = $from;
		}
		if ( '' !== $to && preg_match( '/^\d{4}-\d{2}-\d{2}/', $to ) ) {
			$query['to'] = $to;
		}
		return $query;
	}
}
