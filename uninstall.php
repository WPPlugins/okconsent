<?php
/**
 * Removes everything the plugin stored.
 *
 * @package OKConsent
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'okconsent_settings' );

// Cached blocking rules (transients), also in a multisite network.
global $wpdb;

/**
 * Deletes the cached rules of the current site.
 *
 * @return void
 */
function okconsent_uninstall_site() {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Removing our own transients on uninstall.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_okconsent_rules_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_okconsent_rules_' ) . '%'
		)
	);
}

if ( is_multisite() ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Listing the blogs of the network on uninstall.
	$okconsent_sites = $wpdb->get_col( "SELECT blog_id FROM {$wpdb->blogs}" );
	foreach ( $okconsent_sites as $okconsent_site ) {
		switch_to_blog( (int) $okconsent_site );
		delete_option( 'okconsent_settings' );
		okconsent_uninstall_site();
		restore_current_blog();
	}
} else {
	okconsent_uninstall_site();
}
