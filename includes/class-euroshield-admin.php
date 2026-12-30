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
	}

	public function register_menu() {
		add_submenu_page(
			'woocommerce',
			'EuroShield EU Compliance',
			'EuroShield',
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

		if ( 'connect_free' === $action ) {
			$api_url = isset( $_POST['api_url'] ) ? esc_url_raw( wp_unslash( $_POST['api_url'] ) ) : EUROSHIELD_WC_DEFAULT_API;
			update_option( 'euroshield_wc_api_url', $api_url );
			$res = $this->client->connect_store( get_option( 'admin_email' ) );
			if ( ! empty( $res['ok'] ) && ! empty( $res['apiKey'] ) ) {
				update_option( 'euroshield_wc_api_key', sanitize_text_field( $res['apiKey'] ) );
				$this->add_notice( 'success', 'Connected to EuroShield Cloud! Free plan API key saved.' );
			} else {
				$this->add_notice( 'error', 'Connection failed: ' . ( $res['error'] ?? 'Unknown error' ) );
			}
		}

		if ( 'save_settings' === $action ) {
			update_option( 'euroshield_wc_api_url', esc_url_raw( wp_unslash( $_POST['api_url'] ?? EUROSHIELD_WC_DEFAULT_API ) ) );
			update_option( 'euroshield_wc_api_key', sanitize_text_field( wp_unslash( $_POST['api_key'] ?? '' ) ) );
			update_option( 'euroshield_wc_auto_render_gpsr', isset( $_POST['auto_render_gpsr'] ) ? 'yes' : 'no' );
			update_option( 'euroshield_wc_auto_render_omnibus', isset( $_POST['auto_render_omnibus'] ) ? 'yes' : 'no' );
			update_option( 'euroshield_wc_show_epr_storefront', isset( $_POST['show_epr_storefront'] ) ? 'yes' : 'no' );
			update_option( 'euroshield_wc_show_doc_qr', isset( $_POST['show_doc_qr'] ) ? 'yes' : 'no' );
			update_option( 'euroshield_wc_show_attribution', isset( $_POST['show_attribution'] ) ? 'yes' : 'no' );
			update_option( 'euroshield_wc_default_doc_url', esc_url_raw( wp_unslash( $_POST['default_doc_url'] ?? '' ) ) );

			$allowed_icons  = array( 'ce', 'age_0_3', 'warning', 'flammable', 'electrical', 'chemical' );
			$raw_icons      = isset( $_POST['safety_icons'] ) && is_array( $_POST['safety_icons'] )
				? array_map( 'sanitize_text_field', wp_unslash( $_POST['safety_icons'] ) )
				: array();
			$selected_icons = array_values( array_intersect( $raw_icons, $allowed_icons ) );
			update_option( 'euroshield_wc_safety_icons', wp_json_encode( $selected_icons ) );

			$epr_regs    = array();
			$lucid_de    = sanitize_text_field( wp_unslash( $_POST['epr_lucid_de'] ?? '' ) );
			$citeo_fr    = sanitize_text_field( wp_unslash( $_POST['epr_citeo_fr'] ?? '' ) );
			$ecoembes_es = sanitize_text_field( wp_unslash( $_POST['epr_ecoembes_es'] ?? '' ) );
			$show_triman = isset( $_POST['epr_show_triman'] );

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
					'showTriman'         => $show_triman,
				);
			}
			if ( '' !== $ecoembes_es ) {
				$epr_regs[] = array(
					'countryCode'        => 'ES',
					'scheme'             => 'ECOEMBES',
					'registrationNumber' => $ecoembes_es,
					'showTriman'         => false,
				);
			}
			update_option( 'euroshield_wc_epr_registrations', wp_json_encode( $epr_regs ) );

			if ( $this->client->is_connected() ) {
				$payload = array(
					'omnibusEnabled'      => isset( $_POST['auto_render_omnibus'] ),
					'showEprOnStorefront' => isset( $_POST['show_epr_storefront'] ),
					'eprRegistrations'    => $epr_regs,
				);
				if ( ! empty( $_POST['rp_company'] ) && ! empty( $_POST['rp_email'] ) ) {
					$payload['euResponsiblePerson'] = array(
						'companyName'   => sanitize_text_field( wp_unslash( $_POST['rp_company'] ) ),
						'streetAddress' => sanitize_text_field( wp_unslash( $_POST['rp_street'] ?? '' ) ),
						'postalCode'    => sanitize_text_field( wp_unslash( $_POST['rp_zip'] ?? '' ) ),
						'city'          => sanitize_text_field( wp_unslash( $_POST['rp_city'] ?? '' ) ),
						'countryCode'   => strtoupper( sanitize_text_field( wp_unslash( $_POST['rp_country'] ?? 'DE' ) ) ),
						'email'         => sanitize_email( wp_unslash( $_POST['rp_email'] ) ),
					);
				}
				if ( ! empty( $_POST['mfg_company'] ) && ! empty( $_POST['mfg_email'] ) ) {
					$payload['manufacturer'] = array(
						'companyName'   => sanitize_text_field( wp_unslash( $_POST['mfg_company'] ) ),
						'streetAddress' => sanitize_text_field( wp_unslash( $_POST['mfg_street'] ?? '' ) ),
						'postalCode'    => sanitize_text_field( wp_unslash( $_POST['mfg_zip'] ?? '' ) ),
						'city'          => sanitize_text_field( wp_unslash( $_POST['mfg_city'] ?? '' ) ),
						'countryCode'   => strtoupper( sanitize_text_field( wp_unslash( $_POST['mfg_country'] ?? 'DE' ) ) ),
						'email'         => sanitize_email( wp_unslash( $_POST['mfg_email'] ) ),
					);
				}
				$this->client->save_config( $payload );
			}
			$this->add_notice( 'success', 'EuroShield settings saved.' );
		}

		if ( 'sync_products' === $action && $this->client->is_connected() ) {
			$synced = $this->sync_all_products( false );
			$this->add_notice( 'success', 'Synced ' . intval( $synced ) . ' WooCommerce product(s) to EuroShield Cloud.' );
		}

		if ( 'sync_missing_products' === $action && $this->client->is_connected() ) {
			$synced = $this->sync_all_products( true );
			$this->add_notice( 'success', 'Fixed & synced ' . intval( $synced ) . ' previously unsynced product(s) to EuroShield Cloud.' );
		}
	}

	private function sync_all_products( $missing_only = false ) {
		$products = wc_get_products(
			array(
				'limit'  => 50,
				'status' => 'publish',
			)
		);
		if ( empty( $products ) ) {
			return 0;
		}
		$payload = array();
		foreach ( $products as $product ) {
			if ( $missing_only ) {
				$cached = get_post_meta( $product->get_id(), '_euroshield_gpsr', true );
				if ( ! empty( $cached ) ) {
					continue;
				}
			}
			$regular   = $product->get_regular_price();
			$sale      = $product->get_sale_price();
			$current   = $product->get_price();
			$payload[] = array(
				'id'             => $product->get_id(),
				'title'          => $product->get_name(),
				'sku'            => $product->get_sku(),
				'price'          => $current,
				'compareAtPrice' => ( '' !== $sale && floatval( $regular ) > floatval( $sale ) ) ? $regular : null,
				'currencyCode'   => get_woocommerce_currency(),
			);
		}
		if ( empty( $payload ) ) {
			return 0;
		}
		$res = $this->client->sync_products( $payload );
		if ( empty( $res['ok'] ) || empty( $res['results'] ) ) {
			return 0;
		}
		foreach ( $res['results'] as $row ) {
			if ( ! empty( $row['skippedOverLimit'] ) ) {
				continue;
			}
			$pid = intval( $row['productId'] );
			update_post_meta( $pid, '_euroshield_gpsr', wp_json_encode( $row['gpsrCard'] ) );
			update_post_meta( $pid, '_euroshield_omnibus', wp_json_encode( $row['omnibus'] ) );
		}
		return intval( $res['syncedCount'] ?? 0 );
	}

	private function get_readiness_stats() {
		$products = wc_get_products(
			array(
				'limit'  => 50,
				'status' => 'publish',
				'return' => 'ids',
			)
		);
		$total    = count( $products );
		$synced   = 0;
		foreach ( $products as $pid ) {
			if ( ! empty( get_post_meta( $pid, '_euroshield_gpsr', true ) ) ) {
				++$synced;
			}
		}
		$missing = max( 0, $total - $synced );
		$score   = $total > 0 ? intval( round( ( $synced / $total ) * 100 ) ) : 100;
		return array(
			'total'   => $total,
			'synced'  => $synced,
			'missing' => $missing,
			'score'   => $score,
		);
	}

	private function get_saved_epr_map() {
		$map     = array(
			'DE'     => '',
			'FR'     => '',
			'ES'     => '',
			'triman' => true,
		);
		$raw     = get_option( 'euroshield_wc_epr_registrations', '' );
		$decoded = $raw ? json_decode( $raw, true ) : array();
		if ( is_array( $decoded ) ) {
			foreach ( $decoded as $row ) {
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

	private function add_notice( $type, $message ) {
		set_transient(
			'euroshield_wc_notice',
			array(
				'type'    => $type,
				'message' => $message,
			),
			30
		);
	}

	public function render_page() {
		$notice = get_transient( 'euroshield_wc_notice' );
		if ( $notice ) {
			delete_transient( 'euroshield_wc_notice' );
			echo '<div class="notice notice-' . esc_attr( $notice['type'] ) . ' is-dismissible"><p>' . esc_html( $notice['message'] ) . '</p></div>';
		}

		$api_url      = $this->client->get_api_base();
		$api_key      = $this->client->get_api_key();
		$epr_data     = $this->client->is_connected() ? $this->client->get_epr_report() : null;
		$readiness    = $this->get_readiness_stats();
		$epr_map      = $this->get_saved_epr_map();
		$saved_icons  = json_decode( (string) get_option( 'euroshield_wc_safety_icons', '[]' ), true );
		$saved_icons  = is_array( $saved_icons ) ? $saved_icons : array();
		$default_doc  = (string) get_option( 'euroshield_wc_default_doc_url', '' );
		$icon_choices = array(
			'ce'         => 'CE Conformity Mark',
			'age_0_3'    => 'Not for Children Under 3 (0-3)',
			'warning'    => 'General Safety Caution',
			'flammable'  => 'Flammable',
			'electrical' => 'WEEE / Electrical Disposal',
			'chemical'   => 'Chemical Caution',
		);
		?>
		<div class="wrap">
			<h1>EuroShield: EU GPSR, EPR &amp; Omnibus</h1>
			<p>Lightweight connector powered by <a href="https://euroshield.lexkits.com/pricing" target="_blank" rel="noreferrer">EuroShield Cloud</a>. WCAG 2.1 AA accessible storefront cards render from cached product meta with zero theme bloat.</p>

			<div style="background:#fff;border:1px solid #ccd0d4;padding:16px 18px;max-width:860px;margin-bottom:20px;">
				<h2 style="margin-top:0;">Article 19 Catalog Readiness Audit</h2>
				<p>
					Readiness Score: <strong><?php echo intval( $readiness['score'] ); ?>%</strong> &nbsp;|&nbsp;
					Synced Products: <strong><?php echo intval( $readiness['synced'] ); ?> / <?php echo intval( $readiness['total'] ); ?></strong> &nbsp;|&nbsp;
					Missing GPSR Cache: <strong><?php echo intval( $readiness['missing'] ); ?></strong>
				</p>
				<?php if ( $this->client->is_connected() && $readiness['missing'] > 0 ) : ?>
					<form method="post" style="margin:0;">
						<?php wp_nonce_field( 'euroshield_wc_admin_action' ); ?>
						<button type="submit" name="euroshield_action" value="sync_missing_products" class="button button-primary">
							One-Click Fix &amp; Sync Missing (<?php echo intval( $readiness['missing'] ); ?>)
						</button>
					</form>
				<?php endif; ?>
			</div>

			<form method="post" style="background:#fff;border:1px solid #ccd0d4;padding:18px;max-width:860px;margin-bottom:20px;">
				<?php wp_nonce_field( 'euroshield_wc_admin_action' ); ?>
				<h2>1. Cloud Connection</h2>
				<table class="form-table">
					<tr>
						<th>Cloud API URL</th>
						<td><input type="url" name="api_url" class="regular-text" value="<?php echo esc_attr( $api_url ); ?>" /></td>
					</tr>
					<tr>
						<th>API Key</th>
						<td>
							<input type="text" name="api_key" class="regular-text" value="<?php echo esc_attr( $api_key ); ?>" placeholder="es_woo_..." />
							<button type="submit" name="euroshield_action" value="connect_free" class="button" style="margin-left:8px;">Get Free API Key</button>
						</td>
					</tr>
					<tr>
						<th>Storefront Display</th>
						<td>
							<label><input type="checkbox" name="auto_render_gpsr" <?php checked( get_option( 'euroshield_wc_auto_render_gpsr', 'yes' ), 'yes' ); ?> /> Auto-render WCAG 2.1 AA GPSR Safety Card on product pages (or use <code>[euroshield_gpsr]</code>)</label><br />
							<label><input type="checkbox" name="auto_render_omnibus" <?php checked( get_option( 'euroshield_wc_auto_render_omnibus', 'yes' ), 'yes' ); ?> /> Auto-render Omnibus 30-day lowest price on sale products (or use <code>[euroshield_omnibus]</code>)</label><br />
							<label><input type="checkbox" name="show_epr_storefront" <?php checked( get_option( 'euroshield_wc_show_epr_storefront', 'yes' ), 'yes' ); ?> /> Display EU EPR Registration IDs &amp; France Triman notice inside the compliance card</label><br />
							<label><input type="checkbox" name="show_doc_qr" <?php checked( get_option( 'euroshield_wc_show_doc_qr', 'yes' ), 'yes' ); ?> /> Display scannable QR code next to Declaration of Conformity (DoC) PDF links</label><br />
							<label><input type="checkbox" name="show_attribution" <?php checked( get_option( 'euroshield_wc_show_attribution', 'no' ), 'yes' ); ?> /> Show an optional "Powered by EuroShield" credit link on product compliance cards (off by default)</label>
						</td>
					</tr>
					<tr>
						<th>Default DoC PDF URL</th>
						<td>
							<input type="url" name="default_doc_url" class="regular-text" value="<?php echo esc_attr( $default_doc ); ?>" placeholder="https://euroshield.lexkits.com/docs/..." />
							<p class="description">Optional fallback Declaration of Conformity PDF URL (displayed with a scannable QR code).</p>
						</td>
					</tr>
					<tr>
						<th>Safety Warning Icons</th>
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
					Connecting sends your site URL, admin email, product metadata, and order line items to EuroShield Cloud so compliance data can be generated. See the
					<a href="https://euroshield.lexkits.com/privacy" target="_blank" rel="noreferrer">Privacy Policy</a> and
					<a href="https://euroshield.lexkits.com/terms" target="_blank" rel="noreferrer">Terms of Service</a>.
				</p>

				<h2>2. Default EU Responsible Person &amp; Manufacturer (GPSR)</h2>
				<table class="form-table">
					<tr>
						<th>EU Responsible Person</th>
						<td>
							<input type="text" name="rp_company" placeholder="Company Name" class="regular-text" /><br /><br />
							<input type="text" name="rp_street" placeholder="Street Address" class="regular-text" />
							<input type="text" name="rp_zip" placeholder="Postal Code" style="width:120px;" />
							<input type="text" name="rp_city" placeholder="City" style="width:140px;" />
							<input type="text" name="rp_country" placeholder="DE" value="DE" style="width:60px;" /><br /><br />
							<input type="email" name="rp_email" placeholder="compliance@eu-rp.com" class="regular-text" />
						</td>
					</tr>
					<tr>
						<th>Manufacturer</th>
						<td>
							<input type="text" name="mfg_company" placeholder="Manufacturer Name" class="regular-text" /><br /><br />
							<input type="text" name="mfg_street" placeholder="Street Address" class="regular-text" />
							<input type="text" name="mfg_zip" placeholder="Postal Code" style="width:120px;" />
							<input type="text" name="mfg_city" placeholder="City" style="width:140px;" />
							<input type="text" name="mfg_country" placeholder="DE" value="DE" style="width:60px;" /><br /><br />
							<input type="email" name="mfg_email" placeholder="safety@brand.com" class="regular-text" />
						</td>
					</tr>
				</table>

				<h2>3. EU EPR Registration Numbers &amp; France Triman / UIN</h2>
				<table class="form-table">
					<tr>
						<th>Germany LUCID (VerpackG)</th>
						<td><input type="text" name="epr_lucid_de" class="regular-text" value="<?php echo esc_attr( $epr_map['DE'] ); ?>" placeholder="DE1234567890123" /></td>
					</tr>
					<tr>
						<th>France Citeo UIN (AGEC)</th>
						<td>
							<input type="text" name="epr_citeo_fr" class="regular-text" value="<?php echo esc_attr( $epr_map['FR'] ); ?>" placeholder="FR123456_01ABCD" /><br />
							<label style="margin-top:6px;display:inline-block;">
								<input type="checkbox" name="epr_show_triman" <?php checked( $epr_map['triman'], true ); ?> /> Include Triman / Info-Tri recycling notice on product compliance cards
							</label>
						</td>
					</tr>
					<tr>
						<th>Spain Ecoembes (RD 1055)</th>
						<td><input type="text" name="epr_ecoembes_es" class="regular-text" value="<?php echo esc_attr( $epr_map['ES'] ); ?>" placeholder="ENV/2026/000001234" /></td>
					</tr>
				</table>

				<p>
					<button type="submit" name="euroshield_action" value="save_settings" class="button button-primary">Save Settings</button>
					<?php if ( $this->client->is_connected() ) : ?>
						<button type="submit" name="euroshield_action" value="sync_products" class="button" style="margin-left:8px;">Sync All Products &amp; Refresh Cache</button>
					<?php endif; ?>
				</p>
			</form>

			<?php if ( is_array( $epr_data ) && ! empty( $epr_data['ok'] ) ) : ?>
				<div style="background:#fff;border:1px solid #ccd0d4;padding:18px;max-width:860px;">
					<h2>4. EU EPR Packaging Summary</h2>
					<p>
						Tracked EU Orders: <strong><?php echo intval( $epr_data['orderCount'] ); ?></strong> &nbsp;|&nbsp;
						Total Packaging Weight: <strong><?php echo intval( $epr_data['totalWeightGrams'] ); ?> g</strong>
					</p>
					<p><a class="button" href="<?php echo esc_url( $api_url . '/pricing' ); ?>" target="_blank" rel="noreferrer">Upgrade for Full LUCID / Citeo / Ecoembes CSV &amp; PDF Declarations</a></p>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}
}
