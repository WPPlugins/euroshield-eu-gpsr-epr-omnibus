<?php
/**
 * Uninstall EuroShield WooCommerce Connector.
 *
 * @package EuroShield_WC
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Removes all EuroShield options, transients, and cached post meta for the current site.
 */
function euroshield_wc_uninstall_site() {
	$options = array(
		'euroshield_wc_api_url',
		'euroshield_wc_api_key',
		'euroshield_wc_auto_render_gpsr',
		'euroshield_wc_auto_render_omnibus',
		'euroshield_wc_show_epr_storefront',
		'euroshield_wc_epr_registrations',
		'euroshield_wc_safety_icons',
		'euroshield_wc_default_doc_url',
		'euroshield_wc_show_doc_qr',
		'euroshield_wc_show_attribution',
		'euroshield_wc_rp_data',
		'euroshield_wc_mfg_data',
		'euroshield_wc_sync_state',
	);
	foreach ( $options as $option_name ) {
		delete_option( $option_name );
	}

	delete_transient( 'euroshield_wc_notice' );
	delete_transient( 'euroshield_wc_epr_summary' );
	foreach ( get_users( array( 'fields' => 'ID' ) ) as $user_id ) {
		delete_transient( 'euroshield_wc_notice_' . absint( $user_id ) );
	}

	delete_post_meta_by_key( '_euroshield_gpsr' );
	delete_post_meta_by_key( '_euroshield_omnibus' );
	delete_post_meta_by_key( '_eurocomply_gpsr' );
	delete_post_meta_by_key( '_eurocomply_omnibus' );
	delete_post_meta_by_key( '_euroshield_order_reported' );

	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		// Empty hook + group cancels every pending action in the plugin's group, regardless of args.
		as_unschedule_all_actions( '', array(), 'euroshield-wc' );
	}
}

if ( is_multisite() ) {
	$euroshield_wc_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $euroshield_wc_sites as $euroshield_wc_site_id ) {
		switch_to_blog( (int) $euroshield_wc_site_id );
		euroshield_wc_uninstall_site();
		restore_current_blog();
	}
} else {
	euroshield_wc_uninstall_site();
}
