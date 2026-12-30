<?php
/**
 * EuroShield Storefront Renderer (WCAG 2.1 AA / EU EAA Ready).
 *
 * @package EuroShield_WC
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EuroShield_WC_Storefront {
	public function __construct() {
		add_shortcode( 'euroshield_gpsr', array( $this, 'shortcode_gpsr' ) );
		add_shortcode( 'euroshield_omnibus', array( $this, 'shortcode_omnibus' ) );

		if ( 'yes' === get_option( 'euroshield_wc_auto_render_gpsr', 'yes' ) ) {
			add_action( 'woocommerce_single_product_summary', array( $this, 'render_gpsr_hook' ), 45 );
		}
		if ( 'yes' === get_option( 'euroshield_wc_auto_render_omnibus', 'yes' ) ) {
			add_filter( 'woocommerce_get_price_html', array( $this, 'filter_omnibus_price_html' ), 20, 2 );
		}
	}

	/**
	 * Allowed HTML tags and attributes for wp_kses() output of GPSR cards.
	 *
	 * @return array
	 */
	private function get_allowed_card_html() {
		return array(
			'section' => array(
				'class'           => true,
				'aria-labelledby' => true,
				'style'           => true,
			),
			'details' => array(
				'open' => true,
			),
			'summary' => array(
				'id'    => true,
				'style' => true,
			),
			'div'     => array(
				'role'       => true,
				'aria-label' => true,
				'style'      => true,
			),
			'p'       => array(
				'style' => true,
			),
			'strong'  => array(
				'style' => true,
			),
			'span'    => array(
				'style' => true,
			),
			'ul'      => array(
				'style' => true,
			),
			'li'      => array(),
			'a'       => array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
				'style'  => true,
			),
			'img'     => array(
				'src'     => true,
				'alt'     => true,
				'width'   => true,
				'height'  => true,
				'loading' => true,
				'style'   => true,
			),
		);
	}

	public function render_gpsr_hook() {
		global $product;
		if ( ! $product instanceof WC_Product ) {
			return;
		}
		echo wp_kses( $this->render_gpsr_card( $product->get_id() ), $this->get_allowed_card_html() );
	}

	public function shortcode_gpsr( $atts ) {
		global $product;
		$default_id = $product instanceof WC_Product ? $product->get_id() : 0;
		$atts       = shortcode_atts( array( 'product_id' => $default_id ), $atts );
		return wp_kses( $this->render_gpsr_card( absint( $atts['product_id'] ) ), $this->get_allowed_card_html() );
	}

	private function get_local_epr_registrations() {
		$raw = get_option( 'euroshield_wc_epr_registrations', '' );
		if ( empty( $raw ) ) {
			return array();
		}
		$decoded = json_decode( (string) $raw, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	private function render_gpsr_card( $product_id ) {
		if ( ! $product_id ) {
			return '';
		}
		$raw = get_post_meta( $product_id, '_euroshield_gpsr', true );
		if ( empty( $raw ) ) {
			$raw = get_post_meta( $product_id, '_eurocomply_gpsr', true );
		}
		if ( empty( $raw ) ) {
			return '';
		}
		$card = json_decode( (string) $raw, true );
		if ( ! is_array( $card ) ) {
			return '';
		}

		$rp  = ! empty( $card['euResponsiblePerson'] ) && is_array( $card['euResponsiblePerson'] ) ? $card['euResponsiblePerson'] : null;
		$mfg = ! empty( $card['manufacturer'] ) && is_array( $card['manufacturer'] ) ? $card['manufacturer'] : null;
		if ( ! $rp && ! $mfg ) {
			return '';
		}

		$show_epr         = 'yes' === get_option( 'euroshield_wc_show_epr_storefront', 'yes' );
		$show_attribution = 'yes' === get_option( 'euroshield_wc_show_attribution', 'no' );
		$raw_epr_regs     = array();
		if ( $show_epr ) {
			if ( ! empty( $card['eprRegistrations'] ) && is_array( $card['eprRegistrations'] ) ) {
				$raw_epr_regs = $card['eprRegistrations'];
			} else {
				$raw_epr_regs = $this->get_local_epr_registrations();
			}
		}

		$epr_regs   = array();
		$has_triman = false;
		foreach ( $raw_epr_regs as $reg ) {
			if ( ! is_array( $reg ) || empty( $reg['registrationNumber'] ) ) {
				continue;
			}
			$epr_regs[] = $reg;
			if ( array_key_exists( 'showTriman', $reg ) ? ! empty( $reg['showTriman'] ) : ( isset( $reg['countryCode'] ) && 'FR' === strtoupper( (string) $reg['countryCode'] ) ) ) {
				$has_triman = true;
			}
		}

		$safety_icons = array();
		if ( ! empty( $card['safetyIcons'] ) && is_array( $card['safetyIcons'] ) ) {
			$safety_icons = $card['safetyIcons'];
		} else {
			$local_icons = json_decode( (string) get_option( 'euroshield_wc_safety_icons', '[]' ), true );
			if ( is_array( $local_icons ) ) {
				$safety_icons = $local_icons;
			}
		}

		$raw_doc_url  = ! empty( $card['docUrl'] ) ? (string) $card['docUrl'] : (string) get_option( 'euroshield_wc_default_doc_url', '' );
		$safe_doc_url = '' !== trim( $raw_doc_url ) ? esc_url( $raw_doc_url, array( 'http', 'https' ) ) : '';
		$show_doc_qr  = 'yes' === get_option( 'euroshield_wc_show_doc_qr', 'no' ) && '' !== trim( (string) get_option( 'euroshield_wc_api_key', '' ) );
		$api_base = EuroShield_WC_Client::normalize_api_base( get_option( 'euroshield_wc_api_url', EUROSHIELD_WC_DEFAULT_API ) );

		$icon_labels = array(
			'ce'         => __( 'CE Conformity', 'euroshield-eu-gpsr-epr-omnibus' ),
			'age_0_3'    => __( 'Not for 0-3 yrs', 'euroshield-eu-gpsr-epr-omnibus' ),
			'warning'    => __( 'Safety Caution', 'euroshield-eu-gpsr-epr-omnibus' ),
			'flammable'  => __( 'Flammable', 'euroshield-eu-gpsr-epr-omnibus' ),
			'electrical' => __( 'WEEE Disposal', 'euroshield-eu-gpsr-epr-omnibus' ),
			'chemical'   => __( 'Chemical Caution', 'euroshield-eu-gpsr-epr-omnibus' ),
		);

		$heading_id = 'euroshield-gpsr-heading-' . absint( $product_id );

		ob_start();
		?>
		<section class="euroshield-gpsr-card" aria-labelledby="<?php echo esc_attr( $heading_id ); ?>" style="margin:16px 0;padding:14px 16px;border:1px solid #d1d5db;border-radius:8px;background:#ffffff;font-size:14px;line-height:1.55;color:#111827;">
			<details open>
				<summary id="<?php echo esc_attr( $heading_id ); ?>" style="cursor:pointer;font-weight:700;font-size:14px;color:#111827;">
					<?php esc_html_e( 'EU Product Safety & Compliance (GPSR / EPR)', 'euroshield-eu-gpsr-epr-omnibus' ); ?>
				</summary>
				<div style="margin-top:10px;">
					<?php
					if ( $rp ) :
						$rp_email = sanitize_email( (string) ( $rp['email'] ?? '' ) );
						?>
						<p style="margin:6px 0;">
							<strong><?php esc_html_e( 'EU Responsible Person:', 'euroshield-eu-gpsr-epr-omnibus' ); ?></strong>
							<?php echo esc_html( (string) ( $rp['companyName'] ?? '' ) ); ?>,
							<?php echo esc_html( (string) ( $rp['address'] ?? '' ) ); ?>
							<?php if ( '' !== $rp_email ) : ?>
								&mdash; <a href="<?php echo esc_url( 'mailto:' . $rp_email ); ?>" style="color:#1d4ed8;text-decoration:underline;"><?php echo esc_html( $rp_email ); ?></a>
							<?php endif; ?>
						</p>
					<?php endif; ?>
					<?php
					if ( $mfg ) :
						$mfg_email = sanitize_email( (string) ( $mfg['email'] ?? '' ) );
						?>
						<p style="margin:6px 0;">
							<strong><?php esc_html_e( 'Manufacturer:', 'euroshield-eu-gpsr-epr-omnibus' ); ?></strong>
							<?php echo esc_html( (string) ( $mfg['companyName'] ?? '' ) ); ?>,
							<?php echo esc_html( (string) ( $mfg['address'] ?? '' ) ); ?>
							<?php if ( '' !== $mfg_email ) : ?>
								&mdash; <a href="<?php echo esc_url( 'mailto:' . $mfg_email ); ?>" style="color:#1d4ed8;text-decoration:underline;"><?php echo esc_html( $mfg_email ); ?></a>
							<?php endif; ?>
						</p>
					<?php endif; ?>
					<?php if ( ! empty( $safety_icons ) ) : ?>
						<div role="group" style="display:flex;flex-wrap:wrap;gap:8px;margin:8px 0;" aria-label="<?php esc_attr_e( 'Safety Pictograms', 'euroshield-eu-gpsr-epr-omnibus' ); ?>">
							<?php foreach ( $safety_icons as $icon_key ) : ?>
								<?php if ( is_string( $icon_key ) && isset( $icon_labels[ $icon_key ] ) ) : ?>
									<span style="display:inline-flex;align-items:center;padding:3px 8px;border:1px solid #d1d5db;border-radius:6px;background:#f9fafb;font-size:12px;font-weight:700;color:#111827;">
										&#9888; <?php echo esc_html( $icon_labels[ $icon_key ] ); ?>
									</span>
								<?php endif; ?>
							<?php endforeach; ?>
						</div>
					<?php endif; ?>
					<?php if ( ! empty( $card['warningText'] ) && is_string( $card['warningText'] ) ) : ?>
						<div role="note" style="margin:8px 0;padding:10px 12px;background:#fef9c3;color:#713f12;border-left:4px solid #a16207;border-radius:4px;">
							<strong><?php esc_html_e( 'Safety Warning:', 'euroshield-eu-gpsr-epr-omnibus' ); ?></strong> <?php echo esc_html( $card['warningText'] ); ?>
						</div>
					<?php endif; ?>
					<?php if ( '' !== $safe_doc_url ) : ?>
						<div style="display:flex;align-items:center;gap:12px;margin:10px 0;padding:10px 12px;border:1px solid #e5e7eb;border-radius:6px;background:#f9fafb;">
							<?php if ( $show_doc_qr ) : ?>
								<img
									src="<?php echo esc_url( $api_base . '/qr?url=' . rawurlencode( $raw_doc_url ) ); ?>"
									alt="<?php esc_attr_e( 'QR code linking to Declaration of Conformity PDF', 'euroshield-eu-gpsr-epr-omnibus' ); ?>"
									width="72"
									height="72"
									loading="lazy"
									style="border:1px solid #d1d5db;border-radius:4px;background:#ffffff;flex-shrink:0;"
								/>
							<?php endif; ?>
							<div>
								<a href="<?php echo esc_url( $raw_doc_url, array( 'http', 'https' ) ); ?>" target="_blank" rel="noopener noreferrer" style="color:#1d4ed8;text-decoration:underline;font-weight:600;">
									<?php esc_html_e( 'Declaration of Conformity (PDF)', 'euroshield-eu-gpsr-epr-omnibus' ); ?>
								</a>
								<?php if ( $show_doc_qr ) : ?>
									<div style="font-size:12px;color:#4b5563;margin-top:2px;"><?php esc_html_e( 'Scan QR for Declaration of Conformity (PDF)', 'euroshield-eu-gpsr-epr-omnibus' ); ?></div>
								<?php endif; ?>
							</div>
						</div>
					<?php endif; ?>
					<?php if ( ! empty( $epr_regs ) ) : ?>
						<div style="margin:10px 0 4px;padding:10px 12px;background:#f0fdf4;color:#14532d;border:1px solid #bbf7d0;border-radius:6px;font-size:13px;">
							<strong style="display:block;margin-bottom:4px;"><?php esc_html_e( 'EU EPR Packaging Registrations', 'euroshield-eu-gpsr-epr-omnibus' ); ?></strong>
							<ul style="margin:0;padding-left:18px;">
								<?php foreach ( $epr_regs as $reg ) : ?>
									<li>
										<strong><?php echo esc_html( strtoupper( (string) ( $reg['countryCode'] ?? 'EU' ) ) ); ?> (<?php echo esc_html( strtoupper( (string) ( $reg['scheme'] ?? 'EPR' ) ) ); ?>):</strong>
										<?php echo esc_html( (string) $reg['registrationNumber'] ); ?>
									</li>
								<?php endforeach; ?>
							</ul>
							<?php if ( $has_triman ) : ?>
								<p style="margin:6px 0 0;">&#9851; <?php esc_html_e( 'Packaging is recyclable — follow local Triman / Info-Tri sorting guidelines (France AGEC).', 'euroshield-eu-gpsr-epr-omnibus' ); ?></p>
							<?php endif; ?>
						</div>
					<?php endif; ?>
					<?php if ( $show_attribution && ! empty( $card['showWatermark'] ) ) : ?>
						<p style="margin:8px 0 0;font-size:12px;color:#4b5563;">
							<?php esc_html_e( 'Powered by', 'euroshield-eu-gpsr-epr-omnibus' ); ?>
							<a href="https://euroshield.lexkits.com" target="_blank" rel="noopener noreferrer" style="color:#1d4ed8;text-decoration:underline;">EuroShield</a>
						</p>
					<?php endif; ?>
				</div>
			</details>
		</section>
		<?php
		return ob_get_clean();
	}

	public function filter_omnibus_price_html( $price_html, $product ) {
		if ( is_admin() || ! $product instanceof WC_Product || ! $product->is_on_sale() ) {
			return $price_html;
		}
		$badge = $this->render_omnibus_badge( $product->get_id() );
		return $price_html . $badge;
	}

	public function shortcode_omnibus( $atts ) {
		global $product;
		$default_id = $product instanceof WC_Product ? $product->get_id() : 0;
		$atts       = shortcode_atts( array( 'product_id' => $default_id ), $atts );
		$target_id  = absint( $atts['product_id'] );
		if ( ! $target_id ) {
			return '';
		}
		$target_product = wc_get_product( $target_id );
		if ( ! $target_product instanceof WC_Product || ! $target_product->is_on_sale() ) {
			return '';
		}
		return $this->render_omnibus_badge( $target_id );
	}

	private function render_omnibus_badge( $product_id ) {
		if ( ! $product_id ) {
			return '';
		}
		$raw = get_post_meta( $product_id, '_euroshield_omnibus', true );
		if ( empty( $raw ) ) {
			$raw = get_post_meta( $product_id, '_eurocomply_omnibus', true );
		}
		if ( empty( $raw ) ) {
			return '';
		}
		$omnibus = json_decode( (string) $raw, true );
		if ( ! is_array( $omnibus ) || empty( $omnibus['isOnSale'] ) || ! isset( $omnibus['lowestPrice30d'] ) || ! is_numeric( $omnibus['lowestPrice30d'] ) ) {
			return '';
		}
		$formatted = wc_price( floatval( $omnibus['lowestPrice30d'] ) );
		$label     = esc_html__( 'Lowest price in last 30 days:', 'euroshield-eu-gpsr-epr-omnibus' );
		$badge     = '<span class="euroshield-omnibus-badge" role="note" style="display:block;font-size:13px;color:#374151;margin-top:4px;">' . $label . ' ' . $formatted . '</span>';
		return wp_kses_post( $badge );
	}
}
