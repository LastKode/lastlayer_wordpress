<?php
/**
 * Plugin Uninstall Cleanup.
 *
 * Removes plugin options and temporary transients when uninstalled from WordPress.
 *
 * @package LastLayer_AI
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'lastlayer_ai_settings' );
delete_transient( 'lastlayer_ai_connect_state' );
delete_post_meta_by_key( '_lastlayer_ai_exclude' );
