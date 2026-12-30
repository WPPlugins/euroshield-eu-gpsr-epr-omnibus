<?php
/**
 * Uninstall EuroShield WooCommerce Connector.
 *
 * @package EuroShield_WC
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'euroshield_wc_api_url' );
delete_option( 'euroshield_wc_api_key' );
delete_option( 'euroshield_wc_auto_render_gpsr' );
delete_option( 'euroshield_wc_auto_render_omnibus' );
delete_option( 'euroshield_wc_show_epr_storefront' );
delete_option( 'euroshield_wc_epr_registrations' );
delete_option( 'euroshield_wc_safety_icons' );
delete_option( 'euroshield_wc_default_doc_url' );
delete_option( 'euroshield_wc_show_doc_qr' );
delete_option( 'euroshield_wc_show_attribution' );
delete_transient( 'euroshield_wc_notice' );
