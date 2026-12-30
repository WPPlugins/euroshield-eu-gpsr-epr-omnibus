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

	public function render_gpsr_hook() {
		global $product;
		if ( ! $product ) {
			return;
		}
		echo $this->render_gpsr_card( $product->get_id() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	public function shortcode_gpsr( $atts ) {
		global $product;
		$atts = shortcode_atts( array( 'product_id' => $product ? $product->get_id() : 0 ), $atts );
		return $this->render_gpsr_card( intval( $atts['product_id'] ) );
	}

	private function get_local_epr_registrations() {
		$raw = get_option( 'euroshield_wc_epr_registrations', '' );
		if ( empty( $raw ) ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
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
		$card = json_decode( $raw, true );
		if ( ! is_array( $card ) || ( empty( $card['euResponsiblePerson'] ) && empty( $card['manufacturer'] ) ) ) {
			return '';
		}

		$show_epr         = 'yes' === get_option( 'euroshield_wc_show_epr_storefront', 'yes' );
		$show_attribution = 'yes' === get_option( 'euroshield_wc_show_attribution', 'no' );
		$epr_regs         = array();
		if ( $show_epr ) {
			if ( ! empty( $card['eprRegistrations'] ) && is_array( $card['eprRegistrations'] ) ) {
				$epr_regs = $card['eprRegistrations'];
			} else {
				$epr_regs = $this->get_local_epr_registrations();
			}
		}

		$has_triman = false;
		foreach ( $epr_regs as $reg ) {
			if ( ! empty( $reg['showTriman'] ) || ( isset( $reg['countryCode'] ) && 'FR' === strtoupper( (string) $reg['countryCode'] ) ) ) {
				$has_triman = true;
				break;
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

		$doc_url     = ! empty( $card['docUrl'] ) ? (string) $card['docUrl'] : (string) get_option( 'euroshield_wc_default_doc_url', '' );
		$show_doc_qr = 'yes' === get_option( 'euroshield_wc_show_doc_qr', 'yes' );
		$api_base    = rtrim( trim( (string) get_option( 'euroshield_wc_api_url', EUROSHIELD_WC_DEFAULT_API ) ), '/' );

		$icon_labels = array(
			'ce'         => 'CE Conformity',
			'age_0_3'    => 'Not for 0-3 yrs',
			'warning'    => 'Safety Caution',
			'flammable'  => 'Flammable',
			'electrical' => 'WEEE Disposal',
			'chemical'   => 'Chemical Caution',
		);

		$heading_id = 'euroshield-gpsr-heading-' . intval( $product_id );

		ob_start();
		?>
		<section class="euroshield-gpsr-card" aria-labelledby="<?php echo esc_attr( $heading_id ); ?>" style="margin:16px 0;padding:14px 16px;border:1px solid #d1d5db;border-radius:8px;background:#ffffff;font-size:14px;line-height:1.55;color:#111827;">
			<details open>
				<summary id="<?php echo esc_attr( $heading_id ); ?>" style="cursor:pointer;font-weight:700;font-size:14px;color:#111827;">
					EU Product Safety &amp; Compliance (GPSR / EPR)
				</summary>
				<div style="margin-top:10px;">
					<?php
					if ( ! empty( $card['euResponsiblePerson'] ) ) :
						$rp = $card['euResponsiblePerson'];
						?>
						<p style="margin:6px 0;">
							<strong>EU Responsible Person:</strong> <?php echo esc_html( $rp['companyName'] ); ?>,
							<?php echo esc_html( $rp['address'] ); ?> —
							<a href="mailto:<?php echo esc_attr( $rp['email'] ); ?>" style="color:#1d4ed8;text-decoration:underline;"><?php echo esc_html( $rp['email'] ); ?></a>
						</p>
					<?php endif; ?>
					<?php
					if ( ! empty( $card['manufacturer'] ) ) :
						$mfg = $card['manufacturer'];
						?>
						<p style="margin:6px 0;">
							<strong>Manufacturer:</strong> <?php echo esc_html( $mfg['companyName'] ); ?>,
							<?php echo esc_html( $mfg['address'] ); ?> —
							<a href="mailto:<?php echo esc_attr( $mfg['email'] ); ?>" style="color:#1d4ed8;text-decoration:underline;"><?php echo esc_html( $mfg['email'] ); ?></a>
						</p>
					<?php endif; ?>
					<?php if ( ! empty( $safety_icons ) ) : ?>
						<div style="display:flex;flex-wrap:wrap;gap:8px;margin:8px 0;" aria-label="Safety Pictograms">
							<?php foreach ( $safety_icons as $icon_key ) : ?>
								<?php if ( isset( $icon_labels[ $icon_key ] ) ) : ?>
									<span style="display:inline-flex;align-items:center;padding:3px 8px;border:1px solid #d1d5db;border-radius:6px;background:#f9fafb;font-size:12px;font-weight:700;color:#111827;">
										&#9888; <?php echo esc_html( $icon_labels[ $icon_key ] ); ?>
									</span>
								<?php endif; ?>
							<?php endforeach; ?>
						</div>
					<?php endif; ?>
					<?php if ( ! empty( $card['warningText'] ) ) : ?>
						<div role="note" style="margin:8px 0;padding:10px 12px;background:#fef9c3;color:#713f12;border-left:4px solid #a16207;border-radius:4px;">
							<strong>Safety Warning:</strong> <?php echo esc_html( $card['warningText'] ); ?>
						</div>
					<?php endif; ?>
					<?php if ( ! empty( $doc_url ) ) : ?>
						<div style="display:flex;align-items:center;gap:12px;margin:10px 0;padding:10px 12px;border:1px solid #e5e7eb;border-radius:6px;background:#f9fafb;">
							<?php if ( $show_doc_qr ) : ?>
								<img
									src="<?php echo esc_url( $api_base . '/qr?url=' . rawurlencode( $doc_url ) ); ?>"
									alt="QR code linking to Declaration of Conformity PDF"
									width="72"
									height="72"
									loading="lazy"
									style="border:1px solid #d1d5db;border-radius:4px;background:#ffffff;flex-shrink:0;"
								/>
							<?php endif; ?>
							<div>
								<a href="<?php echo esc_url( $doc_url ); ?>" target="_blank" rel="noopener noreferrer" style="color:#1d4ed8;text-decoration:underline;font-weight:600;">Declaration of Conformity (PDF)</a>
								<?php if ( $show_doc_qr ) : ?>
									<div style="font-size:12px;color:#4b5563;margin-top:2px;">Scan QR for Declaration of Conformity (PDF)</div>
								<?php endif; ?>
							</div>
						</div>
					<?php endif; ?>
					<?php if ( ! empty( $epr_regs ) ) : ?>
						<div style="margin:10px 0 4px;padding:10px 12px;background:#f0fdf4;color:#14532d;border:1px solid #bbf7d0;border-radius:6px;font-size:13px;">
							<strong style="display:block;margin-bottom:4px;">EU EPR Packaging Registrations</strong>
							<ul style="margin:0;padding-left:18px;">
								<?php foreach ( $epr_regs as $reg ) : ?>
									<?php if ( ! empty( $reg['registrationNumber'] ) ) : ?>
										<li>
											<strong><?php echo esc_html( strtoupper( (string) ( $reg['countryCode'] ?? 'EU' ) ) ); ?> (<?php echo esc_html( strtoupper( (string) ( $reg['scheme'] ?? 'EPR' ) ) ); ?>):</strong>
											<?php echo esc_html( (string) $reg['registrationNumber'] ); ?>
										</li>
									<?php endif; ?>
								<?php endforeach; ?>
							</ul>
							<?php if ( $has_triman ) : ?>
								<p style="margin:6px 0 0;">&#9851; Packaging is recyclable — follow local Triman / Info-Tri sorting guidelines (France AGEC).</p>
							<?php endif; ?>
						</div>
					<?php endif; ?>
					<?php if ( $show_attribution && ! empty( $card['showWatermark'] ) ) : ?>
						<p style="margin:8px 0 0;font-size:12px;color:#4b5563;">
							Powered by <a href="https://euroshield.lexkits.com" target="_blank" rel="noopener noreferrer" style="color:#1d4ed8;text-decoration:underline;">EuroShield</a>
						</p>
					<?php endif; ?>
				</div>
			</details>
		</section>
		<?php
		return ob_get_clean();
	}

	public function filter_omnibus_price_html( $price_html, $product ) {
		if ( is_admin() || ! $product || ! $product->is_on_sale() ) {
			return $price_html;
		}
		$badge = $this->render_omnibus_badge( $product->get_id() );
		return $price_html . $badge;
	}

	public function shortcode_omnibus( $atts ) {
		global $product;
		$atts = shortcode_atts( array( 'product_id' => $product ? $product->get_id() : 0 ), $atts );
		return $this->render_omnibus_badge( intval( $atts['product_id'] ) );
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
		$omnibus = json_decode( $raw, true );
		if ( ! is_array( $omnibus ) || empty( $omnibus['isOnSale'] ) || ! isset( $omnibus['lowestPrice30d'] ) ) {
			return '';
		}
		$formatted = wc_price( floatval( $omnibus['lowestPrice30d'] ) );
		$badge     = '<div class="euroshield-omnibus-badge" role="note" style="font-size:13px;color:#374151;margin-top:4px;">Lowest price in last 30 days: ' . $formatted . '</div>';
		return wp_kses_post( $badge );
	}
}
