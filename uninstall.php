<?php
/**
 * Removes the plugin tables and options only when "Delete all data on uninstall" is on.
 * Files in quarantine are never deleted here: they may still be needed.
 *
 * @package NIBWOZ\MediaCleanup
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$nwzmc_settings = get_option( 'nwzmc_settings', array() );
if ( is_array( $nwzmc_settings ) && ! empty( $nwzmc_settings['uninstall_cleanup'] ) ) {
	global $wpdb;
	$nwzmc_quarantine = $wpdb->prefix . 'nwzmc_quarantine';
	// Files still held keep their table and folder name, so they can be found and restored by hand.
	$nwzmc_held = $nwzmc_quarantine === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $nwzmc_quarantine ) ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time check on uninstall.
		? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'held'", $nwzmc_quarantine ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time check on uninstall.
		: 0;
	foreach ( $nwzmc_held ? array( 'refs', 'files' ) : array( 'refs', 'files', 'quarantine' ) as $nwzmc_suffix ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'nwzmc_' . $nwzmc_suffix ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removes the plugin's own tables on uninstall, as the user chose.
	}
	foreach ( $nwzmc_held ? array( 'nwzmc_settings', 'nwzmc_job', 'nwzmc_schema', 'nwzmc_thumbs_job', 'nwzmc_thumbs_at', 'nwzmc_thumbs_analysis', 'nwzmc_thumbs_w0', 'nwzmc_thumbs_w1', 'nwzmc_thumbs_w2', 'nwzmc_thumbs_w3' ) : array( 'nwzmc_settings', 'nwzmc_job', 'nwzmc_schema', 'nwzmc_thumbs_job', 'nwzmc_thumbs_at', 'nwzmc_thumbs_analysis', 'nwzmc_thumbs_w0', 'nwzmc_thumbs_w1', 'nwzmc_thumbs_w2', 'nwzmc_thumbs_w3', 'nwzmc_quarantine_folder' ) as $nwzmc_option ) {
		delete_option( $nwzmc_option );
	}
	foreach ( array( '', '_t', '_t0', '_t1', '_t2', '_t3' ) as $nwzmc_lock ) {
		delete_transient( 'nwzmc_lock' . $nwzmc_lock );
	}
}
