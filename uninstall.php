<?php
/**
 * Removes Zoom Virtual Agent settings when the plugin is deleted.
 *
 * @package ZoomVirtualAgent
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( is_multisite() ) {
	$zoom_virtual_agent_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $zoom_virtual_agent_site_ids as $zoom_virtual_agent_site_id ) {
		switch_to_blog( $zoom_virtual_agent_site_id );
		delete_option( 'zoom_virtual_agent_enabled' );
		delete_option( 'zoom_virtual_agent_snippet' );
		restore_current_blog();
	}
} else {
	delete_option( 'zoom_virtual_agent_enabled' );
	delete_option( 'zoom_virtual_agent_snippet' );
}
