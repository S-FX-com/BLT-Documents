<?php
/**
 * Uninstall cleanup for BLT Documents.
 *
 * Data deletion is OPT-IN (Settings → Advanced). By default, documents,
 * version records, and settings are preserved so an accidental delete/reinstall
 * loses nothing. R2 objects are NEVER touched by the plugin.
 *
 * @package Blt_Documents
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Remove this plugin's data from the current site, if that site opted in.
 *
 * @return void
 */
function blt_documents_uninstall_site() {
	global $wpdb;

	$settings = get_option( 'blt_documents_settings', array() );

	if ( empty( $settings['delete_data_on_uninstall'] ) ) {
		return;
	}

	// Drop custom tables (versions -> files -> folders).
	foreach ( array( 'blt_documents_versions', 'blt_documents_files', 'blt_documents_folders' ) as $table ) {
		$full = $wpdb->prefix . $table;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$full}" );
	}

	// Delete options.
	delete_option( 'blt_documents_settings' );
	delete_option( 'blt_documents_db_version' );
	delete_option( 'blt_documents_setup' );
	delete_option( 'blt_documents_wpfd_map' );

	// Remove capabilities and the Board Member role.
	foreach ( array( 'administrator', 'blt_board_member' ) as $role_name ) {
		$role = get_role( $role_name );

		if ( $role ) {
			$role->remove_cap( 'blt_manage_documents' );
			$role->remove_cap( 'blt_view_document_history' );
		}
	}
	remove_role( 'blt_board_member' );

	// plugin-update-checker state.
	delete_site_option( 'external_updates-blt-documents' );
	wp_clear_scheduled_hook( 'puc_cron_check_updates-blt-documents' );
}

if ( ! is_multisite() ) {
	blt_documents_uninstall_site();
	return;
}

// Uninstall runs once for the whole network; every site decides for itself.
$blt_documents_sites = get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
);

foreach ( $blt_documents_sites as $blt_documents_site_id ) {
	switch_to_blog( $blt_documents_site_id );
	blt_documents_uninstall_site();
	restore_current_blog();
}
