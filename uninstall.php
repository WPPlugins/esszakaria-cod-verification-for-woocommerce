<?php
/**
 * Uninstall Esszakaria COD Verification and Cart Recovery for WooCommerce.
 *
 * Removes plugin settings and the abandoned carts table.
 * Order meta is kept as part of order history.
 *
 * @package COD_WhatsApp_Confirm
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'codwc_settings' );

global $wpdb;
$table = $wpdb->prefix . 'codwc_abandoned_carts';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing plugin's own table on uninstall.
$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is internal.
