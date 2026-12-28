<?php
/**
 * Plugin Name:       Zoom Virtual Agent
 * Description:       Adds the Zoom Virtual Agent embed script supplied by your Zoom tenant to your site's front end.
 * Version:           1.0.0
 * Requires at least: 7.0
 * Requires PHP:      7.4
 * Author:            Zoom
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       zoom-virtual-agent
 * Domain Path:       /languages
 *
 * @package ZoomVirtualAgent
 */

defined( 'ABSPATH' ) || exit;

define( 'ZOOM_VIRTUAL_AGENT_VERSION', '1.0.0' );
define( 'ZOOM_VIRTUAL_AGENT_FILE', __FILE__ );

require_once __DIR__ . '/includes/class-zoom-virtual-agent-embed-validator.php';

if ( is_admin() ) {
	require_once __DIR__ . '/includes/class-zoom-virtual-agent-admin.php';
	Zoom_Virtual_Agent_Admin::register();
} else {
	require_once __DIR__ . '/includes/class-zoom-virtual-agent-frontend.php';
	Zoom_Virtual_Agent_Frontend::register();
}
