<?php
/**
 * Front-end output for Zoom Virtual Agent.
 *
 * @package ZoomVirtualAgent
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prints a script tag built from the saved Zoom snippet attributes before
 * the closing body tag.
 */
final class Zoom_Virtual_Agent_Frontend {

	/**
	 * Whether the snippet was already printed during this request.
	 *
	 * @var bool
	 */
	private static $printed = false;

	/**
	 * Hooks the output into wp_footer.
	 */
	public static function register() {
		add_action( 'wp_footer', array( __CLASS__, 'print_snippet' ) );
	}

	/**
	 * Prints the snippet once per page when enabled and still valid.
	 */
	public static function print_snippet() {
		if ( self::$printed || is_admin() || is_login() ) {
			return;
		}

		if ( '1' !== get_option( 'zoom_virtual_agent_enabled' ) ) {
			return;
		}

		$attributes = Zoom_Virtual_Agent_Embed_Validator::sanitize_attributes( get_option( 'zoom_virtual_agent_snippet', '' ) );

		if ( is_wp_error( $attributes ) ) {
			return;
		}

		self::$printed = true;

		wp_print_script_tag( $attributes );
	}
}
