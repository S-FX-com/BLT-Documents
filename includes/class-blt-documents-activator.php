<?php
/**
 * Activation / deactivation lifecycle.
 *
 * @package Blt_Documents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs one-time setup, per site. Deactivation is deliberately
 * non-destructive — documents and version history are never removed here.
 *
 * WordPress fires the activation hook once, in whichever site the admin
 * happens to be on. On a multisite network that leaves every other site, and
 * every site created later, without settings, a site id, the Board Member role
 * or the administrator capabilities. So the setup is also checked on 'init'
 * (maybe_setup) against a marker stored in each site's own options.
 */
class BLT_Documents_Activator {

	/**
	 * Per-site option recording that the one-time setup ran on this site.
	 */
	const SETUP_OPTION = 'blt_documents_setup';

	/**
	 * Value stored in SETUP_OPTION.
	 */
	const SETUP_VERSION = '1';

	/**
	 * Install tables, seed settings, ensure a site id, and register roles.
	 *
	 * An explicit activation always grants the capabilities again: it is the
	 * documented way to repair a site whose roles were removed.
	 *
	 * @return void
	 */
	public static function activate() {
		BLT_Documents_Schema::install();
		BLT_Documents_Settings::seed_defaults();
		BLT_Documents_Settings::ensure_site_id();
		BLT_Documents_Roles::add();
		update_option( self::SETUP_OPTION, self::SETUP_VERSION );

		// The init hooks have not run for this plugin yet on this request.
		BLT_Documents_Links::register_rules();
		flush_rewrite_rules( false );
	}

	/**
	 * Run the one-time setup on a site that has not had it yet.
	 *
	 * Hooked on 'init'. Covers the sites the activation hook never reaches: the
	 * other sites of a network the plugin was network-activated on, sites added
	 * to that network afterwards, and installs that skip activation altogether.
	 *
	 * It runs once per site. After that the marker is the only thing looked at,
	 * so a capability or role an administrator removes later stays removed.
	 * Sites set up by an earlier release have no marker yet: their settings are
	 * left as they are (seeding never overwrites), and their roles are left
	 * alone too as long as any trace of them remains.
	 *
	 * @return void
	 */
	public static function maybe_setup() {
		if ( false !== get_option( self::SETUP_OPTION, false ) ) {
			return;
		}

		BLT_Documents_Settings::seed_defaults();
		BLT_Documents_Settings::ensure_site_id();

		if ( ! BLT_Documents_Roles::is_installed() ) {
			BLT_Documents_Roles::add();
		}

		update_option( self::SETUP_OPTION, self::SETUP_VERSION );
	}

	/**
	 * Deactivation cleanup. Intentionally minimal (data is preserved).
	 *
	 * @param bool $network_wide Whether the plugin is being deactivated for the
	 *                           whole network.
	 * @return void
	 */
	public static function deactivate( $network_wide = false ) {
		// Never delete documents, versions, or roles here; uninstall.php handles
		// opt-in teardown. The share-link rewrite rules do have to go, but they
		// are still registered on this request and a flush would write them
		// straight back. Clearing the cache makes WordPress rebuild it on the
		// next request, when this plugin is no longer loaded.
		if ( $network_wide && is_multisite() ) {
			foreach ( get_sites( self::all_sites_query() ) as $site_id ) {
				switch_to_blog( $site_id );
				delete_option( 'rewrite_rules' );
				restore_current_blog();
			}

			return;
		}

		delete_option( 'rewrite_rules' );
	}

	/**
	 * Query for the ids of every site in the network.
	 *
	 * @return array<string,mixed>
	 */
	private static function all_sites_query() {
		return array(
			'fields' => 'ids',
			'number' => 0,
		);
	}
}
