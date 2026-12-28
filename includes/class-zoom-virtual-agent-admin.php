<?php
/**
 * Settings page for Zoom Virtual Agent.
 *
 * @package ZoomVirtualAgent
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers Settings → Zoom Virtual Agent, saves its configuration, and adds
 * the Settings link on the Plugins screen.
 */
final class Zoom_Virtual_Agent_Admin {

	const PAGE_SLUG    = 'zoom-virtual-agent';
	const NONCE_ACTION = 'zoom_virtual_agent_save';
	const NONCE_NAME   = 'zoom_virtual_agent_nonce';

	/**
	 * Matches the start of an HTML tag, closing tag, or comment.
	 */
	const TAG_START_PATTERN = '#<[a-zA-Z/!?]#';

	/**
	 * Values from a rejected submission, shown again so the admin can correct them.
	 *
	 * @var array{enabled: bool, snippet: string, error: string}|null
	 */
	private static $rejected = null;

	/**
	 * Hooks the settings page into WordPress.
	 */
	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( ZOOM_VIRTUAL_AGENT_FILE ), array( __CLASS__, 'add_action_link' ) );
	}

	/**
	 * Whether the current user may configure the integration.
	 *
	 * Both capabilities are required. WordPress already withholds
	 * unfiltered_html from site administrators on Multisite and when
	 * DISALLOW_UNFILTERED_HTML is set.
	 *
	 * @return bool
	 */
	public static function current_user_can_configure() {
		return current_user_can( 'manage_options' ) && current_user_can( 'unfiltered_html' );
	}

	/**
	 * Adds Settings → Zoom Virtual Agent for users who may configure it.
	 */
	public static function add_page() {
		if ( ! self::current_user_can_configure() ) {
			return;
		}

		$hook_suffix = add_options_page(
			__( 'Zoom Virtual Agent', 'zoom-virtual-agent' ),
			__( 'Zoom Virtual Agent', 'zoom-virtual-agent' ),
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);

		if ( $hook_suffix ) {
			add_action( 'load-' . $hook_suffix, array( __CLASS__, 'handle_submission' ) );
		}
	}

	/**
	 * Adds a Settings link to the plugin's row on the Plugins screen.
	 *
	 * @param string[] $links Existing action links.
	 * @return string[]
	 */
	public static function add_action_link( $links ) {
		if ( ! self::current_user_can_configure() ) {
			return $links;
		}

		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( self::page_url() ),
			esc_html__( 'Settings', 'zoom-virtual-agent' )
		);

		array_unshift( $links, $settings_link );

		return $links;
	}

	/**
	 * Validates and saves a submitted form.
	 */
	public static function handle_submission() {
		if ( ! isset( $_POST[ self::NONCE_NAME ] ) ) {
			return;
		}

		if ( ! self::current_user_can_configure() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage these settings.', 'zoom-virtual-agent' ), 403 );
		}

		check_admin_referer( self::NONCE_ACTION, self::NONCE_NAME );

		$enabled = ! empty( $_POST['zoom_virtual_agent_enabled'] );

		// wp_kses() drops every element other than the script, so a paste of
		// other markup comes back blank. Counting tag starts in what kses
		// receives tells that apart from a blank field. kses calls itself again
		// for comment content, so keep the largest count, which is the whole paste.
		$tags_pasted = 0;
		$count_tags  = static function ( $content ) use ( &$tags_pasted ) {
			$tags_pasted = max( $tags_pasted, (int) preg_match_all( self::TAG_START_PATTERN, (string) $content ) );
			return $content;
		};

		// Other pre_kses filters are written for post content and can rewrite
		// the script before kses sees it: Jetpack's Shortcode Embeds module
		// turns an unrecognized <script src> into a link. Run kses with only
		// the counter, then put the other filters back.
		$submitted     = isset( $_POST['zoom_virtual_agent_snippet'] ) && is_string( $_POST['zoom_virtual_agent_snippet'] );
		$other_filters = self::detach_filters( 'pre_kses' );
		add_filter( 'pre_kses', $count_tags );
		try {
			$snippet = $submitted
				? wp_kses( wp_unslash( $_POST['zoom_virtual_agent_snippet'] ), Zoom_Virtual_Agent_Embed_Validator::allowed_html() )
				: '';
		} finally {
			remove_filter( 'pre_kses', $count_tags );
			self::attach_filters( 'pre_kses', $other_filters );
		}

		// Only a blank field clears the snippet. Anything else is validated,
		// including markup that kses strips entirely, so a wrong paste is
		// rejected instead of clearing the saved snippet.
		$pasted = $submitted && ( $tags_pasted > 0 || ! Zoom_Virtual_Agent_Embed_Validator::is_blank( $snippet ) );

		if ( $pasted ) {
			$attributes = Zoom_Virtual_Agent_Embed_Validator::parse( $snippet );
		} elseif ( $enabled ) {
			$attributes = new WP_Error( 'zoom_virtual_agent_enable_empty', __( 'Paste your Zoom embed script before enabling Zoom Virtual Agent.', 'zoom-virtual-agent' ) );
		} else {
			$attributes = '';
		}

		if ( is_wp_error( $attributes ) ) {
			$error          = $attributes->get_error_message();
			self::$rejected = array(
				'enabled' => $enabled,
				'snippet' => $snippet,
				'error'   => $error,
			);

			$state = '1' === get_option( 'zoom_virtual_agent_enabled' )
				? __( 'Nothing was saved. Zoom Virtual Agent is still enabled with the previously saved script.', 'zoom-virtual-agent' )
				: __( 'Nothing was saved. Zoom Virtual Agent is still disabled.', 'zoom-virtual-agent' );

			// settings_errors() prints messages without escaping, so escape here.
			add_settings_error( self::PAGE_SLUG, 'zoom_virtual_agent_invalid', esc_html( $error . ' ' . $state ), 'error' );
			return;
		}

		update_option( 'zoom_virtual_agent_enabled', $enabled ? '1' : '0', true );
		update_option( 'zoom_virtual_agent_snippet', $attributes, true );

		add_settings_error( self::PAGE_SLUG, 'settings_updated', esc_html__( 'Settings saved.', 'zoom-virtual-agent' ), 'success' );
		set_transient( 'settings_errors', get_settings_errors(), 30 );

		wp_safe_redirect( add_query_arg( 'settings-updated', 'true', self::page_url() ) );
		exit;
	}

	/**
	 * Renders the settings page.
	 */
	public static function render_page() {
		if ( ! self::current_user_can_configure() ) {
			return;
		}

		if ( null !== self::$rejected ) {
			$enabled = self::$rejected['enabled'];
			$snippet = self::$rejected['snippet'];
			$error   = self::$rejected['error'];
		} else {
			$enabled    = '1' === get_option( 'zoom_virtual_agent_enabled' );
			$attributes = Zoom_Virtual_Agent_Embed_Validator::sanitize_attributes( get_option( 'zoom_virtual_agent_snippet', '' ) );
			$snippet    = is_wp_error( $attributes ) ? '' : trim( wp_get_script_tag( $attributes ) );
			$error      = '';
		}

		$described_by = 'zoom-virtual-agent-snippet-description';
		if ( '' !== $error ) {
			$described_by = 'zoom-virtual-agent-snippet-error ' . $described_by;
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

			<p><?php esc_html_e( 'Copy the complete embed script from your Zoom tenant and paste it below, including the opening and closing script tags.', 'zoom-virtual-agent' ); ?></p>
			<p><?php esc_html_e( 'This code runs on every front-end page of your website. Only paste code that comes from Zoom.', 'zoom-virtual-agent' ); ?></p>

			<form method="post" action="<?php echo esc_url( self::page_url() ); ?>" novalidate="novalidate">
				<?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Status', 'zoom-virtual-agent' ); ?></th>
						<td>
							<label for="zoom-virtual-agent-enabled">
								<input type="checkbox" id="zoom-virtual-agent-enabled" name="zoom_virtual_agent_enabled" value="1" <?php checked( $enabled ); ?> />
								<?php esc_html_e( 'Enable Zoom Virtual Agent', 'zoom-virtual-agent' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="zoom-virtual-agent-snippet"><?php esc_html_e( 'Zoom embed script', 'zoom-virtual-agent' ); ?></label>
						</th>
						<td>
							<textarea
								id="zoom-virtual-agent-snippet"
								name="zoom_virtual_agent_snippet"
								class="large-text code"
								rows="6"
								cols="50"
								dir="ltr"
								spellcheck="false"
								autocomplete="off"
								aria-describedby="<?php echo esc_attr( $described_by ); ?>"
								<?php echo '' !== $error ? 'aria-invalid="true"' : ''; ?>
							><?php echo esc_textarea( $snippet ); ?></textarea>
							<?php if ( '' !== $error ) : ?>
								<p id="zoom-virtual-agent-snippet-error" class="description">
									<strong>
										<?php
										printf(
											/* translators: %s: validation error message. */
											esc_html__( 'Error: %s', 'zoom-virtual-agent' ),
											esc_html( $error )
										);
										?>
									</strong>
								</p>
							<?php endif; ?>
							<p id="zoom-virtual-agent-snippet-description" class="description">
								<?php esc_html_e( 'The script is checked for the expected structure and an approved Zoom source before it is saved. This check does not verify your Zoom credentials or whether a campaign is active. Zoom controls where and when the chat appears, its appearance, and its language.', 'zoom-virtual-agent' ); ?>
							</p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Removes every callback from a hook and returns them for attach_filters().
	 *
	 * @param string $hook_name Hook name.
	 * @return array<int, array<string, array{function: callable, accepted_args: int}>> Callbacks by priority.
	 */
	private static function detach_filters( $hook_name ) {
		global $wp_filter;

		$callbacks = isset( $wp_filter[ $hook_name ] ) ? $wp_filter[ $hook_name ]->callbacks : array();
		remove_all_filters( $hook_name );

		return $callbacks;
	}

	/**
	 * Adds back callbacks returned by detach_filters(), keeping their order.
	 *
	 * @param string $hook_name Hook name.
	 * @param array  $callbacks Callbacks by priority.
	 */
	private static function attach_filters( $hook_name, $callbacks ) {
		foreach ( $callbacks as $priority => $at_priority ) {
			foreach ( $at_priority as $callback ) {
				add_filter( $hook_name, $callback['function'], $priority, $callback['accepted_args'] );
			}
		}
	}

	/**
	 * URL of the settings page.
	 *
	 * @return string
	 */
	private static function page_url() {
		return admin_url( 'options-general.php?page=' . self::PAGE_SLUG );
	}
}
