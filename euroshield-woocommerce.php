<?php
/**
 * Plugin Name: EuroShield: EU GPSR, EPR & Omnibus
 * Plugin URI: https://euroshield.lexkits.com/support
 * Description: Lightweight connector linking WooCommerce to EuroShield Cloud for EU GPSR safety cards, EPR packaging reports & Triman IDs, and Omnibus 30-day lowest price displays.
 * Version: 1.1.2
 * Author: EuroShield
 * Author URI: https://euroshield.lexkits.com
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 7.0
 * WC tested up to: 11.4
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: euroshield-eu-gpsr-epr-omnibus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EUROSHIELD_WC_VERSION', '1.1.2' );
define( 'EUROSHIELD_WC_PATH', plugin_dir_path( __FILE__ ) );
define( 'EUROSHIELD_WC_DEFAULT_API', 'https://euroshield.lexkits.com' );

// Declare WooCommerce High-Performance Order Storage (HPOS) compatibility.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

require_once EUROSHIELD_WC_PATH . 'includes/class-euroshield-client.php';
require_once EUROSHIELD_WC_PATH . 'includes/class-euroshield-admin.php';
require_once EUROSHIELD_WC_PATH . 'includes/class-euroshield-storefront.php';
require_once EUROSHIELD_WC_PATH . 'includes/class-euroshield-hooks.php';

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				function () {
					if ( ! current_user_can( 'activate_plugins' ) ) {
						return;
					}
					echo '<div class="notice notice-warning"><p>' . wp_kses( __( '<strong>EuroShield</strong> requires WooCommerce to be installed and active.', 'euroshield-eu-gpsr-epr-omnibus' ), array( 'strong' => array() ) ) . '</p></div>';
				}
			);
			return;
		}

		$client = new EuroShield_WC_Client();
		new EuroShield_WC_Admin( $client );
		new EuroShield_WC_Storefront();
		new EuroShield_WC_Hooks( $client );
	}
);
