<?php
/**
 * EuroShield WooCommerce Admin Settings, Article 19 Audit & EPR Registration Manager.
 *
 * @package EuroShield_WC
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EuroShield_WC_Admin {
	/**
	 * Cloud API client instance.
	 *
	 * @var EuroShield_WC_Client
	 */
	private $client;

	public function __construct( $client ) {
		$this->client = $client;
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'handle_actions' ) );
		add_action( 'euroshield_wc_async_sync_batch', array( $this, 'process_sync_batch' ), 10, 3 );
	}

	public function register_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'EuroShield EU Compliance', 'euroshield-eu-gpsr-epr-omnibus' ),
			__( 'EuroShield', 'euroshield-eu-gpsr-epr-omnibus' ),
			'manage_woocommerce',
			'euroshield-settings',
			array( $this, 'render_page' )
		);
	}

	public function handle_actions() {
		if ( ! is_admin() || ! isset( $_POST['euroshield_action'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		check_admin_referer( 'euroshield_wc_admin_action' );

		$action = sanitize_text_field( wp_unslash( $_POST['euroshield_action'] ) );

		if ( 'connect_free' === $action && ! current_user_can( 'manage_options' ) ) {
			$this->add_notice( 'error', __( 'Only a WordPress administrator can connect EuroShield Cloud.', 'euroshield-eu-gpsr-epr-omnibus' ) );
			$this->redirect_settings();
		}

		if ( 'connect_free' === $action ) {
			$settings = $this->persist_settings_from_post();
			if ( is_array( $settings ) && ! empty( $settings['error'] ) ) {
				$this->redirect_settings();
			}
			$res = $this->client->connect_store( get_option( 'admin_email' ) );
			if ( ! empty( $res['ok'] ) && ! empty( $res['apiKey'] ) ) {
				update_option( 'euroshield_wc_api_key', sanitize_text_field( (string) $res['apiKey'] ), false );
				delete_transient( 'euroshield_wc_epr_summary' );
				if ( is_array( $settings ) ) {
					$cloud_res = $this->push_cloud_config( $settings );
					if ( empty( $cloud_res['ok'] ) ) {
						$this->add_notice(
							'warning',
							sprintf(
								/* translators: %s: error message */
								__( 'Connected, but syncing the compliance profile to EuroShield Cloud failed: %s', 'euroshield-eu-gpsr-epr-omnibus' ),
								(string) ( $cloud_res['error'] ?? __( 'Unknown error', 'euroshield-eu-gpsr-epr-omnibus' ) )
							)
						);
					}
				}
				$this->add_notice( 'success', __( 'Connected to EuroShield Cloud! API key saved. Next, click "Sync All Products & Refresh Cache" to publish your compliance cards.', 'euroshield-eu-gpsr-epr-omnibus' ) );
			} else {
				$this->add_notice(
					'error',
					sprintf(
						/* translators: %s: error message */
						__( 'Connection failed: %s', 'euroshield-eu-gpsr-epr-omnibus' ),
						(string) ( $res['error'] ?? __( 'Unknown error', 'euroshield-eu-gpsr-epr-omnibus' ) )
					)
				);
			}
			$this->redirect_settings();
		}

		if ( 'save_settings' === $action ) {
			$settings = $this->persist_settings_from_post();
			if ( ! is_array( $settings ) || ! empty( $settings['error'] ) ) {
				$this->redirect_settings();
			}
			if ( $this->client->is_connected() ) {
				$cloud_res = $this->push_cloud_config( $settings );
				if ( empty( $cloud_res['ok'] ) ) {
					$this->add_notice(
						'error',
						sprintf(
							/* translators: %s: error message */
							__( 'Local settings saved, but syncing to EuroShield Cloud failed: %s', 'euroshield-eu-gpsr-epr-omnibus' ),
							(string) ( $cloud_res['error'] ?? __( 'Unknown error', 'euroshield-eu-gpsr-epr-omnibus' ) )
						)
					);
				} else {
					$this->add_notice( 'success', __( 'EuroShield settings saved and synced to EuroShield Cloud. Click "Sync All Products & Refresh Cache" to refresh storefront cards.', 'euroshield-eu-gpsr-epr-omnibus' ) );
				}
			} else {
				$this->add_notice( 'warning', __( 'Settings saved locally. Click "Get Free API Key" to connect and sync to EuroShield Cloud.', 'euroshield-eu-gpsr-epr-omnibus' ) );
			}
			$this->redirect_settings();
		}

		if ( 'sync_products' === $action || 'sync_missing_products' === $action ) {
			$settings = $this->persist_settings_from_post();
			if ( is_array( $settings ) && ! empty( $settings['error'] ) ) {
				$this->redirect_settings();
			}
			if ( is_array( $settings ) && $this->client->is_connected() ) {
				$cloud_res = $this->push_cloud_config( $settings );
				if ( empty( $cloud_res['ok'] ) ) {
					$this->add_notice(
						'error',
						sprintf(
							/* translators: %s: error message */
							__( 'Settings could not be synced to EuroShield Cloud, so the product sync was not started: %s', 'euroshield-eu-gpsr-epr-omnibus' ),
							(string) ( $cloud_res['error'] ?? __( 'Unknown error', 'euroshield-eu-gpsr-epr-omnibus' ) )
						)
					);
					$this->redirect_settings();
				}
			}
			if ( ! $this->client->is_connected() ) {
				$this->add_notice( 'error', __( 'Please connect to EuroShield Cloud first.', 'euroshield-eu-gpsr-epr-omnibus' ) );
				$this->redirect_settings();
			}
			$missing_only = ( 'sync_missing_products' === $action );
			$result       = $this->start_sync( $missing_only );
			delete_transient( 'euroshield_wc_epr_summary' );

			if ( ! empty( $result['error'] ) ) {
				$this->add_notice(
					'error',
					sprintf(
						/* translators: %s: error message */
						__( 'Product sync failed: %s', 'euroshield-eu-gpsr-epr-omnibus' ),
						(string) $result['error']
					)
				);
			} elseif ( ! empty( $result['background'] ) ) {
				$this->add_notice( 'success', __( 'Background sync started. Refresh this page in a minute to see progress; product cards update as each batch finishes.', 'euroshield-eu-gpsr-epr-omnibus' ) );
			} elseif ( ! empty( $result['partial'] ) ) {
				$this->add_notice(
					'warning',
					sprintf(
						/* translators: %d: synced product count */
						__( 'Synced %d product(s) in this batch. Click "Sync All Products & Refresh Cache" again to continue with the rest of the catalog.', 'euroshield-eu-gpsr-epr-omnibus' ),
						intval( $result['synced'] )
					)
				);
			} elseif ( $result['skipped'] > 0 ) {
				$this->add_notice(
					'warning',
					sprintf(
						/* translators: 1: synced count, 2: skipped count */
						__( 'Synced %1$d product(s). %2$d product(s) were skipped because of your current plan SKU limit.', 'euroshield-eu-gpsr-epr-omnibus' ),
						intval( $result['synced'] ),
						intval( $result['skipped'] )
					)
				);
			} else {
				$this->add_notice(
					'success',
					sprintf(
						/* translators: %d: synced product count */
						__( 'Synced %d WooCommerce product(s) to EuroShield Cloud.', 'euroshield-eu-gpsr-epr-omnibus' ),
						intval( $result['synced'] )
					)
				);
			}
			$this->redirect_settings();
		}

		if ( 'download_epr_csv' === $action ) {
			if ( ! $this->client->is_connected() ) {
				$this->add_notice( 'error', __( 'Please connect to EuroShield Cloud first.', 'euroshield-eu-gpsr-epr-omnibus' ) );
				$this->redirect_settings();
			}
			$csv_res = $this->client->get_epr_report_csv();
			if ( empty( $csv_res['ok'] ) || ! isset( $csv_res['csv'] ) ) {
				$this->add_notice(
					'error',
					(string) ( $csv_res['error'] ?? __( 'Could not download EPR CSV report.', 'euroshield-eu-gpsr-epr-omnibus' ) )
				);
				$this->redirect_settings();
			}
			nocache_headers();
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="euroshield-epr-report-' . gmdate( 'Y-m-d' ) . '.csv"' );
			header( 'Cache-Control: private, no-store' );
			header( 'X-Content-Type-Options: nosniff' );
			echo $this->sanitize_csv( (string) $csv_res['csv'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			exit;
		}
	}

	// Nonce and capability are verified by handle_actions() before these helpers run.
	// phpcs:disable WordPress.Security.NonceVerification.Missing

	/**
	 * Reads a scalar POST field without letting array input reach string sanitizers.
	 *
	 * @param string $key     POST key.
	 * @param string $default Default when missing or not a string.
	 * @return string
	 */
	private function post_string( $key, $default = '' ) {
		if ( ! isset( $_POST[ $key ] ) || ! is_string( $_POST[ $key ] ) ) {
			return $default;
		}
		return sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
	}

	/**
	 * Persists every settings field in the main form before the requested action runs.
	 *
	 * Returns null when the POST did not come from the full settings form (for example
	 * the compact "one-click fix" form), so partial forms never erase saved values.
	 *
	 * @return array{epr_regs:array,rp_data:array,mfg_data:array}|null
	 */
	private function persist_settings_from_post() {
		if ( ! isset( $_POST['euroshield_settings_form'] ) || '1' !== $_POST['euroshield_settings_form'] ) {
			return null;
		}

		if ( current_user_can( 'manage_options' ) ) {
			$raw_api = isset( $_POST['api_url'] ) && is_string( $_POST['api_url'] )
				? esc_url_raw( wp_unslash( $_POST['api_url'] ), array( 'https' ) )
				: '';
			$safe_api = EuroShield_WC_Client::normalize_api_base( $raw_api );
			if ( '' !== $raw_api && $safe_api !== rtrim( $raw_api, '/' ) ) {
				$this->add_notice( 'warning', __( 'The custom Cloud API host is not allowed. Use euroshield.lexkits.com, or whitelist a self-hosted host in wp-config.php.', 'euroshield-eu-gpsr-epr-omnibus' ) );
			}
			update_option( 'euroshield_wc_api_url', $safe_api );

			if ( isset( $_POST['api_key'] ) && is_string( $_POST['api_key'] ) ) {
				$new_api_key = sanitize_text_field( wp_unslash( $_POST['api_key'] ) );
				if ( '' !== $new_api_key ) {
					update_option( 'euroshield_wc_api_key', $new_api_key, false );
				}
			}
		}

		update_option( 'euroshield_wc_auto_render_gpsr', isset( $_POST['auto_render_gpsr'] ) ? 'yes' : 'no' );
		update_option( 'euroshield_wc_auto_render_omnibus', isset( $_POST['auto_render_omnibus'] ) ? 'yes' : 'no' );
		update_option( 'euroshield_wc_show_epr_storefront', isset( $_POST['show_epr_storefront'] ) ? 'yes' : 'no' );
		update_option( 'euroshield_wc_show_doc_qr', isset( $_POST['show_doc_qr'] ) ? 'yes' : 'no' );
		update_option( 'euroshield_wc_show_attribution', isset( $_POST['show_attribution'] ) ? 'yes' : 'no' );

		$doc_url = isset( $_POST['default_doc_url'] ) && is_string( $_POST['default_doc_url'] )
			? esc_url_raw( wp_unslash( $_POST['default_doc_url'] ), array( 'http', 'https' ) )
			: '';
		update_option( 'euroshield_wc_default_doc_url', $doc_url );

		$allowed_icons  = array( 'ce', 'age_0_3', 'warning', 'flammable', 'electrical', 'chemical' );
		$raw_icons      = isset( $_POST['safety_icons'] ) && is_array( $_POST['safety_icons'] )
			? array_map( 'sanitize_text_field', wp_unslash( $_POST['safety_icons'] ) )
			: array();
		$selected_icons = array_values( array_intersect( $raw_icons, $allowed_icons ) );
		update_option( 'euroshield_wc_safety_icons', wp_json_encode( $selected_icons ) );

		$epr_regs = array();
		$lucid_de = $this->post_string( 'epr_lucid_de' );
		$citeo_fr = $this->post_string( 'epr_citeo_fr' );
		$ecoembes = $this->post_string( 'epr_ecoembes_es' );

		if ( '' !== $lucid_de ) {
			$epr_regs[] = array(
				'countryCode'        => 'DE',
				'scheme'             => 'LUCID',
				'registrationNumber' => $lucid_de,
				'showTriman'         => false,
			);
		}
		if ( '' !== $citeo_fr ) {
			$epr_regs[] = array(
				'countryCode'        => 'FR',
				'scheme'             => 'CITEO_UIN',
				'registrationNumber' => $citeo_fr,
				'showTriman'         => isset( $_POST['epr_show_triman'] ),
			);
		}
		if ( '' !== $ecoembes ) {
			$epr_regs[] = array(
				'countryCode'        => 'ES',
				'scheme'             => 'ECOEMBES',
				'registrationNumber' => $ecoembes,
				'showTriman'         => false,
			);
		}
		update_option( 'euroshield_wc_epr_registrations', wp_json_encode( $epr_regs ) );

		$rp_data = array(
			'companyName'   => $this->post_string( 'rp_company' ),
			'streetAddress' => $this->post_string( 'rp_street' ),
			'postalCode'    => $this->post_string( 'rp_zip' ),
			'city'          => $this->post_string( 'rp_city' ),
			'countryCode'   => $this->sanitize_country( $this->post_string( 'rp_country' ) ),
			'email'         => isset( $_POST['rp_email'] ) && is_string( $_POST['rp_email'] ) ? sanitize_email( wp_unslash( $_POST['rp_email'] ) ) : '',
		);
		update_option( 'euroshield_wc_rp_data', wp_json_encode( $rp_data ) );

		$mfg_data = array(
			'companyName'   => $this->post_string( 'mfg_company' ),
			'streetAddress' => $this->post_string( 'mfg_street' ),
			'postalCode'    => $this->post_string( 'mfg_zip' ),
			'city'          => $this->post_string( 'mfg_city' ),
			'countryCode'   => $this->sanitize_country( $this->post_string( 'mfg_country' ) ),
			'email'         => isset( $_POST['mfg_email'] ) && is_string( $_POST['mfg_email'] ) ? sanitize_email( wp_unslash( $_POST['mfg_email'] ) ) : '',
		);
		update_option( 'euroshield_wc_mfg_data', wp_json_encode( $mfg_data ) );
		delete_transient( 'euroshield_wc_epr_summary' );

		$validation_error = '';
		if ( '' !== $rp_data['companyName'] && ! is_email( $rp_data['email'] ) ) {
			$validation_error = __( 'Add a valid email for the EU Responsible Person. EuroShield Cloud requires it before it can generate GPSR cards.', 'euroshield-eu-gpsr-epr-omnibus' );
		} elseif ( '' !== $mfg_data['companyName'] && ! is_email( $mfg_data['email'] ) ) {
			$validation_error = __( 'Add a valid email for the Manufacturer. EuroShield Cloud requires it before it can generate GPSR cards.', 'euroshield-eu-gpsr-epr-omnibus' );
		}
		if ( '' !== $validation_error ) {
			$this->add_notice( 'error', $validation_error );
		}

		return array(
			'epr_regs' => $epr_regs,
			'rp_data'  => $rp_data,
			'mfg_data' => $mfg_data,
			'error'    => $validation_error,
		);
	}

	// phpcs:enable WordPress.Security.NonceVerification.Missing

	/**
	 * Normalizes a two-letter ISO country code, falling back to Germany.
	 *
	 * @param string $country Raw country input.
	 * @return string
	 */
	private function sanitize_country( $country ) {
		$country = strtoupper( trim( (string) $country ) );
		return preg_match( '/^[A-Z]{2}$/', $country ) ? $country : 'DE';
	}

	/**
	 * Neutralizes spreadsheet formulas without changing the CSV structure.
	 *
	 * @param string $csv Raw CSV body.
	 * @return string
	 */
	private function sanitize_csv( $csv ) {
		return (string) preg_replace_callback(
			'/(^|,|")([=+\-@\t\r])/m',
			function ( $matches ) {
				return $matches[1] . "'" . $matches[2];
			},
			(string) $csv
		);
	}

	/**
	 * Pushes the locally saved compliance profile to EuroShield Cloud.
	 *
	 * @param array $settings Output of persist_settings_from_post().
	 * @return array
	 */
	private function push_cloud_config( $settings ) {
		if ( ! is_array( $settings ) || ! $this->client->is_connected() ) {
			return array( 'ok' => false );
		}
		$payload = array(
			'omnibusEnabled'      => 'yes' === get_option( 'euroshield_wc_auto_render_omnibus', 'yes' ),
			'showEprOnStorefront' => 'yes' === get_option( 'euroshield_wc_show_epr_storefront', 'yes' ),
			'eprRegistrations'    => $settings['epr_regs'],
		);
		if ( '' !== $settings['rp_data']['companyName'] && '' !== $settings['rp_data']['email'] ) {
			$payload['euResponsiblePerson'] = $settings['rp_data'];
		}
		if ( '' !== $settings['mfg_data']['companyName'] && '' !== $settings['mfg_data']['email'] ) {
			$payload['manufacturer'] = $settings['mfg_data'];
		}
		return $this->client->save_config( $payload );
	}

	/**
	 * Starts a background catalog sync, or runs two synchronous pages as a fallback.
	 *
	 * @param bool $missing_only Only sync products without a renderable cached card.
	 * @return array{background:bool,synced:int,skipped:int,error:string,partial:bool}
	 */
	private function start_sync( $missing_only ) {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			$run_id = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'euroshield-', true );
			update_option(
				'euroshield_wc_sync_state',
				array(
					'run_id'       => $run_id,
					'running'      => true,
					'missing_only' => (bool) $missing_only,
					'page'         => 1,
					'synced'       => 0,
					'skipped'      => 0,
					'error'        => '',
					'started'      => time(),
				),
				false
			);
			$action_id = as_enqueue_async_action(
				'euroshield_wc_async_sync_batch',
				array(
					'page'         => 1,
					'missing_only' => (bool) $missing_only,
					'run_id'       => $run_id,
				),
				'euroshield-wc'
			);
			if ( $action_id ) {
				return array(
					'background' => true,
					'synced'     => 0,
					'skipped'    => 0,
					'error'      => '',
					'partial'    => false,
				);
			}
			delete_option( 'euroshield_wc_sync_state' );
		}

		return $this->sync_all_products( $missing_only, 2 );
	}

	/**
	 * Executes one background catalog page and schedules the next page.
	 *
	 * @param int    $page         Page number.
	 * @param bool   $missing_only Only sync products without a renderable cached card.
	 * @param string $run_id       Sync run identifier.
	 * @return void
	 */
	public function process_sync_batch( $page, $missing_only, $run_id ) {
		$state = get_option( 'euroshield_wc_sync_state', array() );
		if ( ! is_array( $state ) || (string) ( $state['run_id'] ?? '' ) !== (string) $run_id || empty( $state['running'] ) ) {
			return;
		}

		$page   = max( 1, absint( $page ) );
		$result = $this->sync_product_page( $page, (bool) $missing_only );
		if ( ! $this->sync_run_is_current( $run_id ) ) {
			return;
		}
		$state = get_option( 'euroshield_wc_sync_state', $state );
		if ( ! is_array( $state ) ) {
			return;
		}
		if ( ! empty( $result['error'] ) ) {
			$state['running'] = false;
			$state['error']   = (string) $result['error'];
			update_option( 'euroshield_wc_sync_state', $state, false );
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error(
					sprintf( 'EuroShield background sync failed on page %1$d: %2$s', $page, (string) $result['error'] ),
					array( 'source' => 'euroshield-wc' )
				);
			}
			return;
		}

		$state['synced']  = intval( $state['synced'] ?? 0 ) + intval( $result['synced'] );
		$state['skipped'] = intval( $state['skipped'] ?? 0 ) + intval( $result['skipped'] );
		$state['page']    = $page + 1;
		if ( empty( $result['has_more'] ) ) {
			$state['running']  = false;
			$state['finished'] = time();
			update_option( 'euroshield_wc_sync_state', $state, false );
			return;
		}

		update_option( 'euroshield_wc_sync_state', $state, false );
		$scheduled = as_schedule_single_action(
			time() + 1,
			'euroshield_wc_async_sync_batch',
			array(
				'page'         => $page + 1,
				'missing_only' => (bool) $missing_only,
				'run_id'       => (string) $run_id,
			),
			'euroshield-wc',
			true
		);
		if ( ! $scheduled ) {
			$state['running'] = false;
			$state['error']   = __( 'Could not schedule the next sync batch. Please run the sync again.', 'euroshield-eu-gpsr-epr-omnibus' );
			update_option( 'euroshield_wc_sync_state', $state, false );
		}
	}

	/**
	 * Whether a background sync run is still the current, active run.
	 *
	 * @param string $run_id Run identifier.
	 * @return bool
	 */
	private function sync_run_is_current( $run_id ) {
		$state = get_option( 'euroshield_wc_sync_state', array() );
		return is_array( $state )
			&& (string) ( $state['run_id'] ?? '' ) === (string) $run_id
			&& ! empty( $state['running'] );
	}

	/**
	 * Syncs up to two catalog pages synchronously when Action Scheduler is unavailable.
	 *
	 * @param bool $missing_only Only sync products without a renderable cached card.
	 * @param int  $max_pages    Maximum pages to process.
	 * @return array
	 */
	private function sync_all_products( $missing_only = false, $max_pages = 2 ) {
		$synced   = 0;
		$skipped  = 0;
		$has_more = false;
		for ( $page = 1; $page <= $max_pages; $page++ ) {
			$result = $this->sync_product_page( $page, $missing_only );
			if ( ! empty( $result['error'] ) ) {
				return array(
					'background' => false,
					'synced'     => $synced,
					'skipped'    => $skipped,
					'error'      => (string) $result['error'],
					'partial'    => false,
				);
			}
			$synced  += intval( $result['synced'] );
			$skipped += intval( $result['skipped'] );
			$has_more = ! empty( $result['has_more'] );
			if ( ! $has_more ) {
				break;
			}
		}
		return array(
			'background' => false,
			'synced'     => $synced,
			'skipped'    => $skipped,
			'error'      => '',
			'partial'    => $has_more,
		);
	}

	/**
	 * Syncs one page of 50 published products and stores validated card meta.
	 *
	 * @param int  $page         Page number.
	 * @param bool $missing_only Only sync products without a renderable cached card.
	 * @return array{synced:int,skipped:int,has_more:bool,error:string}
	 */
	private function sync_product_page( $page, $missing_only ) {
		$products = wc_get_products(
			array(
				'limit'  => 50,
				'page'   => max( 1, absint( $page ) ),
				'status' => 'publish',
			)
		);
		if ( empty( $products ) ) {
			return array(
				'synced'   => 0,
				'skipped'  => 0,
				'has_more' => false,
				'error'    => '',
			);
		}

		$payload = array();
		$sent    = array();
		foreach ( $products as $product ) {
			$pid = absint( $product->get_id() );
			if ( $missing_only && $this->has_cached_card( $pid ) ) {
				continue;
			}
			$prices    = EuroShield_WC_Hooks::extract_product_prices( $product );
			$payload[] = array(
				'id'             => $pid,
				'title'          => $product->get_name(),
				'sku'            => $product->get_sku(),
				'price'          => $prices['price'],
				'compareAtPrice' => $prices['compareAtPrice'],
				'currencyCode'   => get_woocommerce_currency(),
			);
			$sent[ $pid ] = true;
		}

		$synced  = 0;
		$skipped = 0;
		if ( ! empty( $payload ) ) {
			$res = $this->client->sync_products( $payload );
			if ( empty( $res['ok'] ) ) {
				return array(
					'synced'   => 0,
					'skipped'  => 0,
					'has_more' => false,
					'error'    => (string) ( $res['error'] ?? __( 'Cloud sync failed.', 'euroshield-eu-gpsr-epr-omnibus' ) ),
				);
			}
			$synced = intval( $res['syncedCount'] ?? 0 );
			$rows   = ! empty( $res['results'] ) && is_array( $res['results'] ) ? $res['results'] : array();
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				if ( ! empty( $row['skippedOverLimit'] ) ) {
					++$skipped;
					continue;
				}
				$pid = absint( $row['productId'] ?? 0 );
				// Only accept product IDs this request actually sent to the cloud.
				if ( ! $pid || ! isset( $sent[ $pid ] ) || 'product' !== get_post_type( $pid ) ) {
					continue;
				}
				if ( isset( $row['gpsrCard'] ) ) {
					$gpsr_json = wp_json_encode( $row['gpsrCard'] );
					if ( false !== $gpsr_json ) {
						update_post_meta( $pid, '_euroshield_gpsr', wp_slash( $gpsr_json ) );
					}
				}
				if ( isset( $row['omnibus'] ) ) {
					$omnibus_json = wp_json_encode( $row['omnibus'] );
					if ( false !== $omnibus_json ) {
						update_post_meta( $pid, '_euroshield_omnibus', wp_slash( $omnibus_json ) );
					}
				}
			}
		}

		return array(
			'synced'   => $synced,
			'skipped'  => $skipped,
			'has_more' => count( $products ) >= 50,
			'error'    => '',
		);
	}

	/**
	 * Returns the cached GPSR card JSON, including the legacy EuroComply key.
	 *
	 * @param int $product_id Product ID.
	 * @return string
	 */
	private function get_cached_card_json( $product_id ) {
		$raw = get_post_meta( $product_id, '_euroshield_gpsr', true );
		if ( '' === $raw || false === $raw || null === $raw ) {
			$raw = get_post_meta( $product_id, '_eurocomply_gpsr', true );
		}
		return is_string( $raw ) ? $raw : '';
	}

	/**
	 * Whether a cached card exists and decodes to an array.
	 *
	 * @param int $product_id Product ID.
	 * @return bool
	 */
	private function has_cached_card( $product_id ) {
		$raw = $this->get_cached_card_json( $product_id );
		if ( '' === $raw ) {
			return false;
		}
		return is_array( json_decode( $raw, true ) );
	}

	/**
	 * Whether a cached card has the data the storefront needs to render it.
	 *
	 * @param int $product_id Product ID.
	 * @return bool
	 */
	private function has_renderable_card( $product_id ) {
		$raw = $this->get_cached_card_json( $product_id );
		if ( '' === $raw ) {
			return false;
		}
		$card = json_decode( $raw, true );
		if ( ! is_array( $card ) ) {
			return false;
		}
		$rp  = ! empty( $card['euResponsiblePerson'] ) && is_array( $card['euResponsiblePerson'] );
		$mfg = ! empty( $card['manufacturer'] ) && is_array( $card['manufacturer'] );
		return $rp || $mfg;
	}

	/**
	 * Redirects back to the settings page (Post-Redirect-Get).
	 */
	private function redirect_settings() {
		wp_safe_redirect( admin_url( 'admin.php?page=euroshield-settings' ) );
		exit;
	}

	/**
	 * Computes catalog readiness across all published products using pagination.
	 *
	 * @return array{total:int,synced:int,missing:int,needs_profile:int,score:int}
	 */
	private function get_readiness_stats() {
		$page       = 1;
		$total      = 0;
		$cached     = 0;
		$renderable = 0;

		while ( true ) {
			$product_ids = wc_get_products(
				array(
					'limit'  => 100,
					'page'   => $page,
					'status' => 'publish',
					'return' => 'ids',
				)
			);
			if ( empty( $product_ids ) ) {
				break;
			}
			update_meta_cache( 'post', $product_ids );
			foreach ( $product_ids as $pid ) {
				++$total;
				if ( $this->has_cached_card( $pid ) ) {
					++$cached;
					if ( $this->has_renderable_card( $pid ) ) {
						++$renderable;
					}
				}
			}
			if ( count( $product_ids ) < 100 ) {
				break;
			}
			++$page;
		}

		$missing       = max( 0, $total - $cached );
		$needs_profile = max( 0, $cached - $renderable );
		$score         = $total > 0 ? intval( round( ( $renderable / $total ) * 100 ) ) : 0;
		return array(
			'total'         => $total,
			'synced'        => $renderable,
			'missing'       => $missing,
			'needs_profile' => $needs_profile,
			'score'         => $score,
		);
	}

	private function get_saved_entity( $option_key ) {
		$defaults = array(
			'companyName'   => '',
			'streetAddress' => '',
			'postalCode'    => '',
			'city'          => '',
			'countryCode'   => 'DE',
			'email'         => '',
		);
		$raw      = (string) get_option( $option_key, '' );
		$decoded  = '' !== $raw ? json_decode( $raw, true ) : array();
		if ( ! is_array( $decoded ) ) {
			return $defaults;
		}
		return wp_parse_args( $decoded, $defaults );
	}

	private function get_saved_epr_map() {
		$map     = array(
			'DE'     => '',
			'FR'     => '',
			'ES'     => '',
			'triman' => true,
		);
		$raw     = (string) get_option( 'euroshield_wc_epr_registrations', '' );
		$decoded = '' !== $raw ? json_decode( $raw, true ) : array();
		if ( is_array( $decoded ) ) {
			foreach ( $decoded as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$cc = strtoupper( (string) ( $row['countryCode'] ?? '' ) );
				if ( isset( $map[ $cc ] ) && ! empty( $row['registrationNumber'] ) ) {
					$map[ $cc ] = (string) $row['registrationNumber'];
				}
				if ( 'FR' === $cc && isset( $row['showTriman'] ) ) {
					$map['triman'] = (bool) $row['showTriman'];
				}
			}
		}
		return $map;
	}

	private function get_notice_transient_key() {
		return 'euroshield_wc_notice_' . get_current_user_id();
	}

	private function add_notice( $type, $message ) {
		$key     = $this->get_notice_transient_key();
		$notices = get_transient( $key );
		if ( ! is_array( $notices ) || isset( $notices['type'] ) ) {
			$notices = array();
		}
		$notices[] = array(
			'type'    => $type,
			'message' => $message,
		);
		set_transient( $key, $notices, 60 );
	}

	private function get_cached_epr_summary() {
		if ( ! $this->client->is_connected() ) {
			return null;
		}
		$cached = get_transient( 'euroshield_wc_epr_summary' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$report = $this->client->get_epr_report();
		if ( is_array( $report ) && ! empty( $report['ok'] ) ) {
			set_transient( 'euroshield_wc_epr_summary', $report, 5 * MINUTE_IN_SECONDS );
		}
		return $report;
	}

	public function render_page() {
		$notice_key = $this->get_notice_transient_key();
		$notices    = get_transient( $notice_key );
		if ( is_array( $notices ) ) {
			delete_transient( $notice_key );
			if ( isset( $notices['type'] ) ) {
				$notices = array( $notices );
			}
		} else {
			$notices = array();
		}

		$api_url      = $this->client->get_api_base();
		$api_key      = $this->client->get_api_key();
		$api_key_hint           = '' !== $api_key ? '••••' . substr( $api_key, -4 ) : '';
		$can_manage_credentials = current_user_can( 'manage_options' );
		$sync_state             = get_option( 'euroshield_wc_sync_state', array() );
		$sync_stalled = is_array( $sync_state ) && ! empty( $sync_state['running'] ) && ! empty( $sync_state['started'] ) && ( time() - intval( $sync_state['started'] ) ) > 1800;
		$epr_data     = $this->get_cached_epr_summary();
		$readiness    = $this->get_readiness_stats();
		$epr_map      = $this->get_saved_epr_map();
		$rp_data      = $this->get_saved_entity( 'euroshield_wc_rp_data' );
		$mfg_data     = $this->get_saved_entity( 'euroshield_wc_mfg_data' );
		$saved_icons  = json_decode( (string) get_option( 'euroshield_wc_safety_icons', '[]' ), true );
		$saved_icons  = is_array( $saved_icons ) ? $saved_icons : array();
		$default_doc  = (string) get_option( 'euroshield_wc_default_doc_url', '' );
		$icon_choices = array(
			'ce'         => __( 'CE Conformity Mark', 'euroshield-eu-gpsr-epr-omnibus' ),
			'age_0_3'    => __( 'Not for Children Under 3 (0-3)', 'euroshield-eu-gpsr-epr-omnibus' ),
			'warning'    => __( 'General Safety Caution', 'euroshield-eu-gpsr-epr-omnibus' ),
			'flammable'  => __( 'Flammable', 'euroshield-eu-gpsr-epr-omnibus' ),
			'electrical' => __( 'WEEE / Electrical Disposal', 'euroshield-eu-gpsr-epr-omnibus' ),
			'chemical'   => __( 'Chemical Caution', 'euroshield-eu-gpsr-epr-omnibus' ),
		);
		?>
		<div class="wrap">
			<?php foreach ( $notices as $notice ) : ?>
				<div class="notice notice-<?php echo esc_attr( (string) ( $notice['type'] ?? 'info' ) ); ?> is-dismissible"><p><?php echo esc_html( (string) ( $notice['message'] ?? '' ) ); ?></p></div>
			<?php endforeach; ?>
			<h1><?php esc_html_e( 'EuroShield: EU GPSR, EPR & Omnibus', 'euroshield-eu-gpsr-epr-omnibus' ); ?></h1>
			<p>
				<?php esc_html_e( 'Lightweight connector powered by', 'euroshield-eu-gpsr-epr-omnibus' ); ?>
				<a href="https://euroshield.lexkits.com/pricing" target="_blank" rel="noreferrer">EuroShield Cloud</a>.
				<?php esc_html_e( 'WCAG 2.1 AA accessible storefront cards render from cached product meta with zero theme bloat.', 'euroshield-eu-gpsr-epr-omnibus' ); ?>
			</p>

			<div style="background:#fff;border:1px solid #ccd0d4;padding:16px 18px;max-width:860px;margin-bottom:20px;">
				<h2 style="margin-top:0;"><?php esc_html_e( 'Article 19 Catalog Readiness Audit', 'euroshield-eu-gpsr-epr-omnibus' ); ?></h2>
				<?php if ( 0 === $readiness['total'] ) : ?>
					<p><?php esc_html_e( 'No published products found yet. Publish a WooCommerce product to begin syncing GPSR compliance data.', 'euroshield-eu-gpsr-epr-omnibus' ); ?></p>
				<?php else : ?>
					<p>
						<?php esc_html_e( 'Readiness Score:', 'euroshield-eu-gpsr-epr-omnibus' ); ?> <strong><?php echo intval( $readiness['score'] ); ?>%</strong> &nbsp;|&nbsp;
						<?php esc_html_e( 'Visible GPSR Cards:', 'euroshield-eu-gpsr-epr-omnibus' ); ?> <strong><?php echo intval( $readiness['synced'] ); ?> / <?php echo intval( $readiness['total'] ); ?></strong> &nbsp;|&nbsp;
						<?php esc_html_e( 'Missing GPSR Cache:', 'euroshield-eu-gpsr-epr-omnibus' ); ?> <strong><?php echo intval( $readiness['missing'] ); ?></strong>
					</p>
					<?php if ( $readiness['needs_profile'] > 0 ) : ?>
						<p class="notice notice-warning" style="padding:8px 10px;margin:8px 0;">
							<?php
							printf(
								/* translators: %d: number of cached cards without a responsible person or manufacturer */
								esc_html__( '%d cached product(s) have no EU Responsible Person or Manufacturer yet. Complete section 2 and click "Sync All Products & Refresh Cache" to publish their cards.', 'euroshield-eu-gpsr-epr-omnibus' ),
								intval( $readiness['needs_profile'] )
							);
							?>
						</p>
					<?php endif; ?>
					<?php if ( $this->client->is_connected() && $readiness['missing'] > 0 && ( empty( $sync_state['running'] ) || $sync_stalled ) ) : ?>
						<form method="post" style="margin:0;">
							<?php wp_nonce_field( 'euroshield_wc_admin_action' ); ?>
							<button type="submit" name="euroshield_action" value="sync_missing_products" class="button button-primary">
								<?php
								printf(
									/* translators: %d: number of unsynced products */
									esc_html__( 'One-Click Fix & Sync Missing (%d)', 'euroshield-eu-gpsr-epr-omnibus' ),
									intval( $readiness['missing'] )
								);
								?>
							</button>
						</form>
					<?php endif; ?>
					<?php if ( is_array( $sync_state ) && ! empty( $sync_state['error'] ) ) : ?>
						<p class="notice notice-error" style="padding:8px 10px;margin:8px 0;">
							<?php
							printf(
								/* translators: %s: error message */
								esc_html__( 'Background sync stopped: %s', 'euroshield-eu-gpsr-epr-omnibus' ),
								esc_html( (string) $sync_state['error'] )
							);
							?>
						</p>
					<?php endif; ?>
					<?php if ( $sync_stalled ) : ?>
						<p class="notice notice-warning" style="padding:8px 10px;margin:8px 0;">
							<?php esc_html_e( 'The last background sync appears to have stalled. Start a new sync to continue.', 'euroshield-eu-gpsr-epr-omnibus' ); ?>
						</p>
					<?php elseif ( is_array( $sync_state ) && ! empty( $sync_state['running'] ) ) : ?>
						<p class="description">
							<?php
							printf(
								/* translators: 1: page number, 2: synced count, 3: skipped count */
								esc_html__( 'Background sync in progress (page %1$d): %2$d synced, %3$d skipped. Refresh this page to see progress.', 'euroshield-eu-gpsr-epr-omnibus' ),
								intval( $sync_state['page'] ?? 1 ),
								intval( $sync_state['synced'] ?? 0 ),
								intval( $sync_state['skipped'] ?? 0 )
							);
							?>
						</p>
					<?php elseif ( is_array( $sync_state ) && ! empty( $sync_state['finished'] ) && ( time() - intval( $sync_state['finished'] ) ) < 3600 ) : ?>
						<p class="description">
							<?php
							printf(
								/* translators: 1: synced count, 2: skipped count */
								esc_html__( 'Last background sync finished: %1$d synced, %2$d skipped.', 'euroshield-eu-gpsr-epr-omnibus' ),
								intval( $sync_state['synced'] ?? 0 ),
								intval( $sync_state['skipped'] ?? 0 )
							);
							?>
						</p>
						<?php if ( intval( $sync_state['skipped'] ?? 0 ) > 0 ) : ?>
							<p class="notice notice-warning" style="padding:8px 10px;margin:8px 0;">
								<?php
								printf(
									/* translators: %d: skipped product count */
									esc_html__( '%d product(s) were skipped because they exceed your current plan\'s synced-product limit.', 'euroshield-eu-gpsr-epr-omnibus' ),
									intval( $sync_state['skipped'] )
								);
								?>
								<a href="<?php echo esc_url( $api_url . '/pricing' ); ?>" target="_blank" rel="noreferrer"><?php esc_html_e( 'Compare plans', 'euroshield-eu-gpsr-epr-omnibus' ); ?></a>
							</p>
						<?php endif; ?>
					<?php endif; ?>
				<?php endif; ?>
			</div>

			<form method="post" style="background:#fff;border:1px solid #ccd0d4;padding:18px;max-width:860px;margin-bottom:20px;">
				<?php wp_nonce_field( 'euroshield_wc_admin_action' ); ?>
				<input type="hidden" name="euroshield_settings_form" value="1" />
				<button type="submit" name="euroshield_action" value="save_settings" tabindex="-1" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden;"></button>
				<h2><?php esc_html_e( '1. Cloud Connection', 'euroshield-eu-gpsr-epr-omnibus' ); ?></h2>
				<table class="form-table">
					<?php if ( $can_manage_credentials ) : ?>
					<tr>
						<th><?php esc_html_e( 'Cloud API URL', 'euroshield-eu-gpsr-epr-omnibus' ); ?></th>
						<td><input type="url" name="api_url" class="regular-text" value="<?php echo esc_attr( $api_url ); ?>" /></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'API Key', 'euroshield-eu-gpsr-epr-omnibus' ); ?></th>
						<td>
							<input type="password" name="api_key" class="regular-text" value="" placeholder="<?php echo esc_attr( '' !== $api_key ? $api_key_hint : 'es_woo_...' ); ?>" autocomplete="new-password" />
							<?php if ( '' === $api_key ) : ?>
								<button type="submit" name="euroshield_action" value="connect_free" class="button" style="margin-left:8px;"><?php esc_html_e( 'Get Free API Key', 'euroshield-eu-gpsr-epr-omnibus' ); ?></button>
							<?php endif; ?>
							<p class="description">
								<?php
								if ( '' !== $api_key ) {
									esc_html_e( 'A key is already saved. Leave this field blank to keep it, or paste a replacement key.', 'euroshield-eu-gpsr-epr-omnibus' );
								} else {
									esc_html_e( 'Click "Get Free API Key" to create a key, or paste an existing key and save.', 'euroshield-eu-gpsr-epr-omnibus' );
								}
								?>
							</p>
						</td>
					</tr>
					<?php else : ?>
						<tr>
							<th><?php esc_html_e( 'Cloud Connection', 'euroshield-eu-gpsr-epr-omnibus' ); ?></th>
							<td><p class="description"><?php esc_html_e( 'The Cloud API URL and API key are managed by a WordPress administrator.', 'euroshield-eu-gpsr-epr-omnibus' ); ?></p></td>
						</tr>
					<?php endif; ?>
					<tr>
						<th><?php esc_html_e( 'Storefront Display', 'euroshield-eu-gpsr-epr-omnibus' ); ?></th>
						<td>
							<label><input type="checkbox" name="auto_render_gpsr" <?php checked( get_option( 'euroshield_wc_auto_render_gpsr', 'yes' ), 'yes' ); ?> /> <?php esc_html_e( 'Auto-render WCAG 2.1 AA GPSR Safety Card on product pages (or use [euroshield_gpsr])', 'euroshield-eu-gpsr-epr-omnibus' ); ?></label><br />
							<label><input type="checkbox" name="auto_render_omnibus" <?php checked( get_option( 'euroshield_wc_auto_render_omnibus', 'yes' ), 'yes' ); ?> /> <?php esc_html_e( 'Auto-render Omnibus 30-day lowest price on sale products (or use [euroshield_omnibus])', 'euroshield-eu-gpsr-epr-omnibus' ); ?></label><br />
							<label><input type="checkbox" name="show_epr_storefront" <?php checked( get_option( 'euroshield_wc_show_epr_storefront', 'yes' ), 'yes' ); ?> /> <?php esc_html_e( 'Display EU EPR Registration IDs & France Triman notice inside the compliance card', 'euroshield-eu-gpsr-epr-omnibus' ); ?></label><br />
							<label><input type="checkbox" name="show_doc_qr" <?php checked( get_option( 'euroshield_wc_show_doc_qr', 'no' ), 'yes' ); ?> /> <?php esc_html_e( 'Display scannable QR code next to Declaration of Conformity (DoC) PDF links (loads the QR image from EuroShield Cloud)', 'euroshield-eu-gpsr-epr-omnibus' ); ?></label><br />
							<label><input type="checkbox" name="show_attribution" <?php checked( get_option( 'euroshield_wc_show_attribution', 'no' ), 'yes' ); ?> /> <?php esc_html_e( 'Show an optional "Powered by EuroShield" credit link on product compliance cards (off by default)', 'euroshield-eu-gpsr-epr-omnibus' ); ?></label>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Default DoC PDF URL', 'euroshield-eu-gpsr-epr-omnibus' ); ?></th>
						<td>
							<input type="url" name="default_doc_url" class="regular-text" value="<?php echo esc_attr( $default_doc ); ?>" placeholder="https://euroshield.lexkits.com/docs/..." />
							<p class="description"><?php esc_html_e( 'Optional fallback Declaration of Conformity PDF URL (displayed with a scannable QR code).', 'euroshield-eu-gpsr-epr-omnibus' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Safety Warning Icons', 'euroshield-eu-gpsr-epr-omnibus' ); ?></th>
						<td>
							<?php foreach ( $icon_choices as $icon_key => $icon_label ) : ?>
								<label style="display:inline-block;margin-right:14px;margin-bottom:6px;">
									<input type="checkbox" name="safety_icons[]" value="<?php echo esc_attr( $icon_key ); ?>" <?php checked( in_array( $icon_key, $saved_icons, true ), true ); ?> />
									<?php echo esc_html( $icon_label ); ?>
								</label>
							<?php endforeach; ?>
						</td>
					</tr>
				</table>
				<p class="description">
					<?php esc_html_e( 'EuroShield Cloud receives your site URL and admin email on connection, product metadata when products sync, and order line items on order events. See the', 'euroshield-eu-gpsr-epr-omnibus' ); ?>
					<a href="https://euroshield.lexkits.com/privacy" target="_blank" rel="noreferrer"><?php esc_html_e( 'Privacy Policy', 'euroshield-eu-gpsr-epr-omnibus' ); ?></a>
					<?php esc_html_e( 'and', 'euroshield-eu-gpsr-epr-omnibus' ); ?>
					<a href="https://euroshield.lexkits.com/terms" target="_blank" rel="noreferrer"><?php esc_html_e( 'Terms of Service', 'euroshield-eu-gpsr-epr-omnibus' ); ?></a>.
				</p>

				<h2><?php esc_html_e( '2. Default EU Responsible Person & Manufacturer (GPSR)', 'euroshield-eu-gpsr-epr-omnibus' ); ?></h2>
				<table class="form-table">
					<tr>
						<th><?php esc_html_e( 'EU Responsible Person', 'euroshield-eu-gpsr-epr-omnibus' ); ?></th>
						<td>
							<input type="text" name="rp_company" value="<?php echo esc_attr( $rp_data['companyName'] ); ?>" placeholder="<?php esc_attr_e( 'Company Name', 'euroshield-eu-gpsr-epr-omnibus' ); ?>" class="regular-text" /><br /><br />
							<input type="text" name="rp_street" value="<?php echo esc_attr( $rp_data['streetAddress'] ); ?>" placeholder="<?php esc_attr_e( 'Street Address', 'euroshield-eu-gpsr-epr-omnibus' ); ?>" class="regular-text" />
							<input type="text" name="rp_zip" value="<?php echo esc_attr( $rp_data['postalCode'] ); ?>" placeholder="<?php esc_attr_e( 'Postal Code', 'euroshield-eu-gpsr-epr-omnibus' ); ?>" style="width:120px;" />
							<input type="text" name="rp_city" value="<?php echo esc_attr( $rp_data['city'] ); ?>" placeholder="<?php esc_attr_e( 'City', 'euroshield-eu-gpsr-epr-omnibus' ); ?>" style="width:140px;" />
							<input type="text" name="rp_country" value="<?php echo esc_attr( $rp_data['countryCode'] ); ?>" placeholder="DE" style="width:60px;" /><br /><br />
							<input type="email" name="rp_email" value="<?php echo esc_attr( $rp_data['email'] ); ?>" placeholder="compliance@eu-rp.com" class="regular-text" />
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Manufacturer', 'euroshield-eu-gpsr-epr-omnibus' ); ?></th>
						<td>
							<input type="text" name="mfg_company" value="<?php echo esc_attr( $mfg_data['companyName'] ); ?>" placeholder="<?php esc_attr_e( 'Manufacturer Name', 'euroshield-eu-gpsr-epr-omnibus' ); ?>" class="regular-text" /><br /><br />
							<input type="text" name="mfg_street" value="<?php echo esc_attr( $mfg_data['streetAddress'] ); ?>" placeholder="<?php esc_attr_e( 'Street Address', 'euroshield-eu-gpsr-epr-omnibus' ); ?>" class="regular-text" />
							<input type="text" name="mfg_zip" value="<?php echo esc_attr( $mfg_data['postalCode'] ); ?>" placeholder="<?php esc_attr_e( 'Postal Code', 'euroshield-eu-gpsr-epr-omnibus' ); ?>" style="width:120px;" />
							<input type="text" name="mfg_city" value="<?php echo esc_attr( $mfg_data['city'] ); ?>" placeholder="<?php esc_attr_e( 'City', 'euroshield-eu-gpsr-epr-omnibus' ); ?>" style="width:140px;" />
							<input type="text" name="mfg_country" value="<?php echo esc_attr( $mfg_data['countryCode'] ); ?>" placeholder="DE" style="width:60px;" /><br /><br />
							<input type="email" name="mfg_email" value="<?php echo esc_attr( $mfg_data['email'] ); ?>" placeholder="safety@brand.com" class="regular-text" />
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( '3. EU EPR Registration Numbers & France Triman / UIN', 'euroshield-eu-gpsr-epr-omnibus' ); ?></h2>
				<table class="form-table">
					<tr>
						<th><?php esc_html_e( 'Germany LUCID (VerpackG)', 'euroshield-eu-gpsr-epr-omnibus' ); ?></th>
						<td><input type="text" name="epr_lucid_de" class="regular-text" value="<?php echo esc_attr( $epr_map['DE'] ); ?>" placeholder="DE1234567890123" /></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'France Citeo UIN (AGEC)', 'euroshield-eu-gpsr-epr-omnibus' ); ?></th>
						<td>
							<input type="text" name="epr_citeo_fr" class="regular-text" value="<?php echo esc_attr( $epr_map['FR'] ); ?>" placeholder="FR123456_01ABCD" /><br />
							<label style="margin-top:6px;display:inline-block;">
								<input type="checkbox" name="epr_show_triman" <?php checked( $epr_map['triman'], true ); ?> /> <?php esc_html_e( 'Include Triman / Info-Tri recycling notice on product compliance cards', 'euroshield-eu-gpsr-epr-omnibus' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Spain Ecoembes (RD 1055)', 'euroshield-eu-gpsr-epr-omnibus' ); ?></th>
						<td><input type="text" name="epr_ecoembes_es" class="regular-text" value="<?php echo esc_attr( $epr_map['ES'] ); ?>" placeholder="ENV/2026/000001234" /></td>
					</tr>
				</table>

				<p>
					<button type="submit" name="euroshield_action" value="save_settings" class="button button-primary"><?php esc_html_e( 'Save Settings', 'euroshield-eu-gpsr-epr-omnibus' ); ?></button>
					<?php if ( $this->client->is_connected() ) : ?>
						<button type="submit" name="euroshield_action" value="sync_products" class="button" style="margin-left:8px;" <?php disabled( is_array( $sync_state ) && ! empty( $sync_state['running'] ) && ! $sync_stalled ); ?>><?php esc_html_e( 'Sync All Products & Refresh Cache', 'euroshield-eu-gpsr-epr-omnibus' ); ?></button>
					<?php endif; ?>
				</p>
			</form>

			<?php if ( $this->client->is_connected() ) : ?>
				<div style="background:#fff;border:1px solid #ccd0d4;padding:18px;max-width:860px;">
					<h2><?php esc_html_e( '4. EU EPR Packaging Summary', 'euroshield-eu-gpsr-epr-omnibus' ); ?></h2>
					<?php if ( is_array( $epr_data ) && ! empty( $epr_data['ok'] ) ) : ?>
						<p>
							<?php esc_html_e( 'Tracked EU Orders:', 'euroshield-eu-gpsr-epr-omnibus' ); ?> <strong><?php echo intval( $epr_data['orderCount'] ?? 0 ); ?></strong> &nbsp;|&nbsp;
							<?php esc_html_e( 'Total Packaging Weight:', 'euroshield-eu-gpsr-epr-omnibus' ); ?> <strong><?php echo intval( $epr_data['totalWeightGrams'] ?? 0 ); ?> g</strong>
						</p>
						<form method="post" style="display:inline-block;margin-right:8px;">
							<?php wp_nonce_field( 'euroshield_wc_admin_action' ); ?>
							<button type="submit" name="euroshield_action" value="download_epr_csv" class="button button-primary">
								<?php esc_html_e( 'Download EPR CSV Report (Starter+)', 'euroshield-eu-gpsr-epr-omnibus' ); ?>
							</button>
						</form>
						<p class="description"><?php esc_html_e( 'CSV and PDF declarations are available on Starter, Growth, and Pro plans. The free plan still tracks orders and packaging weight in the summary above.', 'euroshield-eu-gpsr-epr-omnibus' ); ?></p>
					<?php else : ?>
						<p class="description">
							<?php
							printf(
								/* translators: %s: error message */
								esc_html__( 'Could not load EPR summary from EuroShield Cloud: %s', 'euroshield-eu-gpsr-epr-omnibus' ),
								esc_html( (string) ( $epr_data['error'] ?? __( 'Unknown error', 'euroshield-eu-gpsr-epr-omnibus' ) ) )
							);
							?>
						</p>
					<?php endif; ?>
					<a class="button" href="<?php echo esc_url( $api_url . '/pricing' ); ?>" target="_blank" rel="noreferrer">
						<?php esc_html_e( 'Upgrade for Full LUCID / Citeo / Ecoembes CSV & PDF Declarations', 'euroshield-eu-gpsr-epr-omnibus' ); ?>
					</a>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}
}
