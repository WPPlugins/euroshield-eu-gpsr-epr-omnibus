<?php
/**
 * EuroShield WooCommerce Lifecycle Hooks.
 *
 * @package EuroShield_WC
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EuroShield_WC_Hooks {
	/**
	 * Cloud API client instance.
	 *
	 * @var EuroShield_WC_Client
	 */
	private $client;

	public function __construct( $client ) {
		$this->client = $client;
		add_action( 'woocommerce_new_product', array( $this, 'on_product_update' ), 20, 1 );
		add_action( 'woocommerce_update_product', array( $this, 'on_product_update' ), 20, 1 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'on_order_completed' ), 20, 1 );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'on_order_cancelled' ), 20, 1 );
	}

	public function on_product_update( $product_id ) {
		if ( ! $this->client->is_connected() ) {
			return;
		}
		$product = wc_get_product( $product_id );
		if ( ! $product || 'publish' !== $product->get_status() ) {
			return;
		}
		$regular = $product->get_regular_price();
		$sale    = $product->get_sale_price();
		$current = $product->get_price();

		$res = $this->client->sync_products(
			array(
				array(
					'id'             => $product->get_id(),
					'title'          => $product->get_name(),
					'sku'            => $product->get_sku(),
					'price'          => $current,
					'compareAtPrice' => ( '' !== $sale && floatval( $regular ) > floatval( $sale ) ) ? $regular : null,
					'currencyCode'   => get_woocommerce_currency(),
				),
			)
		);

		if ( ! empty( $res['ok'] ) && ! empty( $res['results'][0] ) && empty( $res['results'][0]['skippedOverLimit'] ) ) {
			$row = $res['results'][0];
			update_post_meta( $product_id, '_euroshield_gpsr', wp_json_encode( $row['gpsrCard'] ) );
			update_post_meta( $product_id, '_euroshield_omnibus', wp_json_encode( $row['omnibus'] ) );
		}
	}

	public function on_order_completed( $order_id ) {
		if ( ! $this->client->is_connected() ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$items = array();
		foreach ( $order->get_items() as $item ) {
			$items[] = array(
				'productId' => $item->get_product_id(),
				'quantity'  => $item->get_quantity(),
			);
		}
		$this->client->send_order_event(
			array(
				'event'       => 'COMPLETED',
				'orderId'     => $order->get_id(),
				'orderName'   => '#' . $order->get_order_number(),
				'countryCode' => $order->get_shipping_country(),
				'occurredAt'  => $order->get_date_created() ? $order->get_date_created()->date( 'c' ) : gmdate( 'c' ),
				'lineItems'   => $items,
			)
		);
	}

	public function on_order_cancelled( $order_id ) {
		if ( ! $this->client->is_connected() ) {
			return;
		}
		$this->client->send_order_event(
			array(
				'event'   => 'CANCELLED',
				'orderId' => $order_id,
			)
		);
	}
}
