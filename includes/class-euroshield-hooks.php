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

	/**
	 * Per-request deduplication map for product syncs.
	 *
	 * @var array<int,bool>
	 */
	private static $synced_products = array();

	public function __construct( $client ) {
		$this->client = $client;
		add_action( 'woocommerce_new_product', array( $this, 'on_product_update' ), 20, 1 );
		add_action( 'woocommerce_update_product', array( $this, 'on_product_update' ), 20, 1 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'on_order_completed' ), 20, 1 );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'on_order_cancelled' ), 20, 1 );
		add_action( 'woocommerce_order_status_refunded', array( $this, 'on_order_cancelled' ), 20, 1 );
		add_action( 'woocommerce_order_refunded', array( $this, 'on_order_refunded' ), 20, 2 );
		add_action( 'euroshield_wc_async_sync_product', array( $this, 'process_product_sync' ), 10, 1 );
		add_action( 'euroshield_wc_async_order_event', array( $this, 'process_order_event' ), 10, 4 );
	}

	/**
	 * Extracts price and compare-at price for both simple and variable products.
	 *
	 * @param WC_Product $product WooCommerce product.
	 * @return array{price:string,compareAtPrice:string|null}
	 */
	public static function extract_product_prices( $product ) {
		if ( $product->is_type( 'variable' ) ) {
			$lowest_price = null;
			$compare_at   = null;
			foreach ( $product->get_children() as $variation_id ) {
				$variation = wc_get_product( $variation_id );
				if ( ! $variation instanceof WC_Product ) {
					continue;
				}
				$raw_current = (string) $variation->get_price();
				if ( '' === $raw_current || ! is_numeric( $raw_current ) ) {
					continue;
				}
				$current = wc_get_price_to_display( $variation );
				if ( $current <= 0 ) {
					continue;
				}
				if ( null === $lowest_price || $current < $lowest_price ) {
					$lowest_price = $current;
					$raw_regular  = (string) $variation->get_regular_price();
					$raw_sale     = (string) $variation->get_sale_price();
					$regular      = '' !== $raw_regular ? wc_get_price_to_display( $variation, array( 'price' => (float) $raw_regular ) ) : 0.0;
					$compare_at   = ( '' !== $raw_sale && $regular > $current ) ? (string) $regular : null;
				}
			}
			return array(
				'price'          => null !== $lowest_price ? (string) $lowest_price : '',
				'compareAtPrice' => $compare_at,
			);
		}

		$raw_current = (string) $product->get_price();
		if ( '' === $raw_current || ! is_numeric( $raw_current ) ) {
			return array(
				'price'          => '',
				'compareAtPrice' => null,
			);
		}
		$current = wc_get_price_to_display( $product );
		if ( $current <= 0 ) {
			return array(
				'price'          => '',
				'compareAtPrice' => null,
			);
		}
		$raw_regular = (string) $product->get_regular_price();
		$raw_sale    = (string) $product->get_sale_price();
		$regular     = '' !== $raw_regular ? wc_get_price_to_display( $product, array( 'price' => (float) $raw_regular ) ) : 0.0;
		return array(
			'price'          => (string) $current,
			'compareAtPrice' => ( '' !== $raw_sale && $regular > $current ) ? (string) $regular : null,
		);
	}

	/**
	 * Schedules or runs product sync on product create/update.
	 *
	 * @param int $product_id Product ID.
	 */
	public function on_product_update( $product_id ) {
		$product_id = absint( $product_id );
		if ( ! $product_id || ! $this->client->is_connected() || isset( self::$synced_products[ $product_id ] ) ) {
			return;
		}
		self::$synced_products[ $product_id ] = true;

		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'euroshield_wc_async_sync_product', array( 'product_id' => $product_id ), 'euroshield-wc', true );
			return;
		}

		$this->process_product_sync( $product_id );
	}

	/**
	 * Executes the cloud product sync and stores slashed JSON in post meta.
	 *
	 * @param int $product_id Product ID.
	 */
	public function process_product_sync( $product_id ) {
		$product_id = absint( $product_id );
		if ( ! $product_id || ! $this->client->is_connected() ) {
			return;
		}
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof WC_Product || 'publish' !== $product->get_status() ) {
			return;
		}

		$prices = self::extract_product_prices( $product );
		$res    = $this->client->sync_products(
			array(
				array(
					'id'             => $product->get_id(),
					'title'          => $product->get_name(),
					'sku'            => $product->get_sku(),
					'price'          => $prices['price'],
					'compareAtPrice' => $prices['compareAtPrice'],
					'currencyCode'   => get_woocommerce_currency(),
				),
			),
			5
		);

		if ( ! empty( $res['ok'] ) && ! empty( $res['results'][0] ) && is_array( $res['results'][0] ) && empty( $res['results'][0]['skippedOverLimit'] ) ) {
			$row     = $res['results'][0];
			$row_pid = absint( $row['productId'] ?? $product_id );
			if ( $row_pid !== $product_id || 'product' !== get_post_type( $product_id ) ) {
				return;
			}
			if ( isset( $row['gpsrCard'] ) ) {
				$gpsr_json = wp_json_encode( $row['gpsrCard'] );
				if ( false !== $gpsr_json ) {
					update_post_meta( $product_id, '_euroshield_gpsr', wp_slash( $gpsr_json ) );
				}
			}
			if ( isset( $row['omnibus'] ) ) {
				$omnibus_json = wp_json_encode( $row['omnibus'] );
				if ( false !== $omnibus_json ) {
					update_post_meta( $product_id, '_euroshield_omnibus', wp_slash( $omnibus_json ) );
				}
			}
		}
	}

	/**
	 * Enqueues or sends a COMPLETED order event.
	 *
	 * @param int $order_id Order ID.
	 */
	public function on_order_completed( $order_id ) {
		$order_id = absint( $order_id );
		if ( ! $order_id || ! $this->client->is_connected() ) {
			return;
		}
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action(
				'euroshield_wc_async_order_event',
				array(
					'order_id' => $order_id,
					'event'    => 'COMPLETED',
					'attempt'  => 0,
				),
				'euroshield-wc',
				true
			);
			return;
		}
		$this->process_order_event( $order_id, 'COMPLETED' );
	}

	/**
	 * Enqueues or sends a CANCELLED order event (for cancelled or refunded orders).
	 *
	 * @param int $order_id Order ID.
	 */
	public function on_order_cancelled( $order_id ) {
		$order_id = absint( $order_id );
		if ( ! $order_id || ! $this->client->is_connected() ) {
			return;
		}
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action(
				'euroshield_wc_async_order_event',
				array(
					'order_id' => $order_id,
					'event'    => 'CANCELLED',
					'attempt'  => 0,
				),
				'euroshield-wc',
				true
			);
			return;
		}
		$this->process_order_event( $order_id, 'CANCELLED' );
	}

	/**
	 * Enqueues or sends a REFUNDED event so packaging totals track partial refunds.
	 *
	 * @param int $order_id  Order ID.
	 * @param int $refund_id Refund ID.
	 */
	public function on_order_refunded( $order_id, $refund_id ) {
		$order_id  = absint( $order_id );
		$refund_id = absint( $refund_id );
		if ( ! $order_id || ! $this->client->is_connected() ) {
			return;
		}
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action(
				'euroshield_wc_async_order_event',
				array(
					'order_id'  => $order_id,
					'event'     => 'REFUNDED',
					'attempt'   => 0,
					'refund_id' => $refund_id,
				),
				'euroshield-wc',
				true
			);
			return;
		}
		$this->process_order_event( $order_id, 'REFUNDED', 0, $refund_id );
	}

	/**
	 * Returns the order line items after subtracting every refunded quantity.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return array<int,array{productId:int,quantity:int}>
	 */
	private function get_net_line_items( $order ) {
		$items = array();
		foreach ( $order->get_items() as $item ) {
			$quantity = (int) $item->get_quantity() + (int) $order->get_qty_refunded_for_item( $item->get_id() );
			if ( $quantity > 0 ) {
				$items[] = array(
					'productId' => $item->get_product_id(),
					'quantity'  => $quantity,
				);
			}
		}
		return $items;
	}

	/**
	 * Returns how many item units were refunded across all refunds.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return int
	 */
	private function get_refunded_quantity_total( $order ) {
		$total = 0;
		foreach ( $order->get_items() as $item ) {
			$total += abs( (int) $order->get_qty_refunded_for_item( $item->get_id() ) );
		}
		return $total;
	}

	/**
	 * Sends the order lifecycle event using HPOS-compatible order meta for deduplication.
	 *
	 * @param int    $order_id  Order ID.
	 * @param string $event     Event type ('COMPLETED', 'CANCELLED', or 'REFUNDED').
	 * @param int    $attempt   Retry attempt number.
	 * @param int    $refund_id Refund ID for REFUNDED events.
	 */
	public function process_order_event( $order_id, $event, $attempt = 0, $refund_id = 0 ) {
		$order_id = absint( $order_id );
		if ( ! $order_id || ! $this->client->is_connected() ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) {
			return;
		}

		$reported = (string) $order->get_meta( '_euroshield_order_reported', true );
		if ( 'COMPLETED' === $event ) {
			if ( in_array( $reported, array( 'completed', 'cancelled', 'voided', 'not_required' ), true ) ) {
				return;
			}
			$items   = $this->get_net_line_items( $order );
			$country = (string) $order->get_shipping_country();
			if ( '' === $country ) {
				$country = (string) $order->get_billing_country();
			}
			if ( empty( $items ) ) {
				$order->update_meta_data( '_euroshield_order_reported', 'not_required' );
				$order->save();
				return;
			}
			$res      = $this->client->send_order_event(
				array(
					'event'       => 'COMPLETED',
					'orderId'     => $order->get_id(),
					'orderName'   => '#' . $order->get_order_number(),
					'countryCode' => $country,
					'occurredAt'  => $order->get_date_created() ? $order->get_date_created()->date( 'c' ) : gmdate( 'c' ),
					'lineItems'   => $items,
				),
				5
			);
			$recorded = array_key_exists( 'recorded', $res ) ? (bool) $res['recorded'] : true;
			if ( ! empty( $res['ok'] ) && $recorded ) {
				$order->update_meta_data( '_euroshield_order_reported', 'completed' );
				$order->save();
				delete_transient( 'euroshield_wc_epr_summary' );
			} elseif ( ! empty( $res['ok'] ) && 'NON_EU_DESTINATION' === (string) ( $res['reason'] ?? '' ) ) {
				$order->update_meta_data( '_euroshield_order_reported', 'not_required' );
				$order->save();
			} elseif ( ! empty( $res['ok'] ) && 'ORDER_ALREADY_VOIDED' === (string) ( $res['reason'] ?? '' ) ) {
				$order->update_meta_data( '_euroshield_order_reported', 'voided' );
				$order->save();
			} else {
				$this->handle_order_event_failure( $order, $event, $res, $attempt );
			}
			return;
		}

		if ( 'REFUNDED' === $event ) {
			// Before completion there is nothing recorded yet; the COMPLETED event
			// below already subtracts refunded quantities from the line items.
			if ( 'completed' !== $reported ) {
				return;
			}
			// Amount-only refunds do not change packaging quantities.
			if ( 0 === $this->get_refunded_quantity_total( $order ) ) {
				return;
			}
			$items   = $this->get_net_line_items( $order );
			$country = (string) $order->get_shipping_country();
			if ( '' === $country ) {
				$country = (string) $order->get_billing_country();
			}

			if ( empty( $items ) ) {
				$res = $this->client->send_order_event(
					array(
						'event'   => 'CANCELLED',
						'orderId' => $order->get_id(),
					),
					5
				);
				if ( ! empty( $res['ok'] ) ) {
					$order->update_meta_data( '_euroshield_order_reported', 'cancelled' );
					$order->save();
					delete_transient( 'euroshield_wc_epr_summary' );
				} else {
					$this->handle_order_event_failure( $order, $event, $res, $attempt, $refund_id );
				}
				return;
			}

			$res      = $this->client->send_order_event(
				array(
					'event'       => 'COMPLETED',
					'orderId'     => $order->get_id(),
					'orderName'   => '#' . $order->get_order_number(),
					'countryCode' => $country,
					'occurredAt'  => $order->get_date_created() ? $order->get_date_created()->date( 'c' ) : gmdate( 'c' ),
					'lineItems'   => $items,
				),
				5
			);
			$recorded = array_key_exists( 'recorded', $res ) ? (bool) $res['recorded'] : true;
			if ( ! empty( $res['ok'] ) && $recorded ) {
				$order->update_meta_data( '_euroshield_order_reported', 'completed' );
				$order->save();
				delete_transient( 'euroshield_wc_epr_summary' );
			} elseif ( ! empty( $res['ok'] ) && 'NON_EU_DESTINATION' === (string) ( $res['reason'] ?? '' ) ) {
				$order->update_meta_data( '_euroshield_order_reported', 'not_required' );
				$order->save();
			} elseif ( ! empty( $res['ok'] ) && 'ORDER_ALREADY_VOIDED' === (string) ( $res['reason'] ?? '' ) ) {
				$order->update_meta_data( '_euroshield_order_reported', 'voided' );
				$order->save();
			} else {
				$this->handle_order_event_failure( $order, $event, $res, $attempt, $refund_id );
			}
			return;
		}

		if ( 'CANCELLED' === $event ) {
			if ( in_array( $reported, array( 'cancelled', 'voided' ), true ) ) {
				return;
			}
			$res = $this->client->send_order_event(
				array(
					'event'   => 'CANCELLED',
					'orderId' => $order->get_id(),
				),
				5
			);
			if ( ! empty( $res['ok'] ) ) {
				$order->update_meta_data( '_euroshield_order_reported', 'cancelled' );
				$order->save();
				delete_transient( 'euroshield_wc_epr_summary' );
			} else {
				$this->handle_order_event_failure( $order, $event, $res, $attempt );
			}
		}
	}

	/**
	 * Logs an order-event failure and schedules a bounded retry when Action Scheduler is available.
	 *
	 * @param WC_Order $order     Order object.
	 * @param string   $event     Event type.
	 * @param array    $res       Cloud response.
	 * @param int      $attempt   Attempt number.
	 * @param int      $refund_id Refund ID for REFUNDED events.
	 * @return void
	 */
	private function handle_order_event_failure( $order, $event, $res, $attempt, $refund_id = 0 ) {
		$attempt = absint( $attempt );
		$error   = (string) ( $res['error'] ?? $res['reason'] ?? __( 'Unknown error', 'euroshield-eu-gpsr-epr-omnibus' ) );
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error(
				sprintf(
					'EuroShield order event %1$s failed for order %2$d (attempt %3$d): %4$s',
					(string) $event,
					$order->get_id(),
					$attempt + 1,
					$error
				),
				array( 'source' => 'euroshield-wc' )
			);
		}
		$status    = (int) ( $res['status'] ?? 0 );
		$reason    = (string) ( $res['reason'] ?? '' );
		$permanent = in_array( $status, array( 400, 401, 402, 403, 404 ), true )
			|| in_array( $reason, array( 'ORDER_ALREADY_VOIDED', 'MISSING_ORDER_ID' ), true );
		if ( $attempt < 3 && ! $permanent && function_exists( 'as_schedule_single_action' ) ) {
			$retry_args = array(
				'order_id' => $order->get_id(),
				'event'    => (string) $event,
				'attempt'  => $attempt + 1,
			);
			if ( absint( $refund_id ) ) {
				$retry_args['refund_id'] = absint( $refund_id );
			}
			as_schedule_single_action(
				time() + ( 300 * ( $attempt + 1 ) ),
				'euroshield_wc_async_order_event',
				$retry_args,
				'euroshield-wc',
				true
			);
		}
	}
}
