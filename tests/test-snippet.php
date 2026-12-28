<?php
/**
 * End-to-end checks for saving and printing the Zoom snippet.
 *
 * Runs inside WordPress through WP-CLI, against the installed plugin:
 *
 *     npm test
 *     npm test -- '<script type="module" src="https://..." ...></script>'
 *
 * Each extra argument is a real snippet that must be accepted and printed.
 * It drives the real entry points: the settings form handler
 * (Zoom_Virtual_Agent_Admin::handle_submission) and the footer output
 * (Zoom_Virtual_Agent_Frontend::print_snippet). Not shipped in the ZIP.
 *
 * @package ZoomVirtualAgent
 */

// phpcs:disable WordPress.Security.NonceVerification, WordPress.WP.GlobalVariablesOverride, WordPress.PHP.DevelopmentFunctions

if ( ! defined( 'WP_CLI' ) ) {
	exit( 1 );
}

if ( ! class_exists( 'Zoom_Virtual_Agent_Frontend' ) ) {
	WP_CLI::error( 'Activate the zoom-virtual-agent plugin before running the tests.' );
}

require_once WP_PLUGIN_DIR . '/zoom-virtual-agent/includes/class-zoom-virtual-agent-admin.php';

/**
 * Thrown by the wp_redirect filter so a successful save returns to the test
 * instead of reaching exit.
 */
final class ZVA_Test_Redirect extends Exception {}

/**
 * Thrown by the wp_die handler so a refused submission returns to the test
 * instead of ending the run.
 */
final class ZVA_Test_Die extends Exception {}

$GLOBALS['zva_failures'] = 0;
$GLOBALS['zva_checks']   = 0;

/**
 * Records one assertion.
 *
 * @param bool   $condition Whether the check passed.
 * @param string $label     What was checked.
 * @param mixed  $detail    Value to show on failure.
 */
function zva_check( $condition, $label, $detail = null ) {
	++$GLOBALS['zva_checks'];
	if ( $condition ) {
		return;
	}
	++$GLOBALS['zva_failures'];
	WP_CLI::warning( 'FAIL: ' . $label . ( null === $detail ? '' : "\n" . var_export( $detail, true ) ) );
}

/**
 * Clears the per-request state the plugin keeps in static properties, so the
 * next call behaves like a fresh page load. Each eval-file run is one PHP
 * process, so this stands in for separate requests.
 */
function zva_new_request() {
	foreach ( array(
		'Zoom_Virtual_Agent_Frontend' => array( 'printed', false ),
		'Zoom_Virtual_Agent_Admin'    => array( 'rejected', null ),
	) as $class => list( $property, $initial ) ) {
		$reflection = new ReflectionProperty( $class, $property );
		$reflection->setAccessible( true );
		$reflection->setValue( null, $initial );
	}
}

/**
 * Submits the settings form as an administrator.
 *
 * @param string      $snippet Snippet exactly as pasted.
 * @param bool        $enabled Whether the Enable checkbox is checked.
 * @param string|null $nonce   Nonce to send, or null for a valid one.
 * @return array{saved: bool, errors: array} Whether the form saved, and the error notices it raised.
 */
function zva_submit( $snippet, $enabled = true, $nonce = null ) {
	global $wp_settings_errors;
	$wp_settings_errors = array();
	zva_new_request();

	$_POST = array(
		Zoom_Virtual_Agent_Admin::NONCE_NAME => null === $nonce ? wp_create_nonce( Zoom_Virtual_Agent_Admin::NONCE_ACTION ) : $nonce,
		'zoom_virtual_agent_snippet'         => wp_slash( $snippet ),
	);
	if ( $enabled ) {
		$_POST['zoom_virtual_agent_enabled'] = '1';
	}
	$_REQUEST = $_POST;

	$saved = false;
	try {
		Zoom_Virtual_Agent_Admin::handle_submission();
	} catch ( ZVA_Test_Redirect $redirect ) {
		$saved = true;
	} catch ( ZVA_Test_Die $die ) {
		$saved = false;
	}

	$errors = array_filter(
		get_settings_errors( Zoom_Virtual_Agent_Admin::PAGE_SLUG ),
		static function ( $notice ) {
			return 'error' === $notice['type'];
		}
	);

	$_POST    = array();
	$_REQUEST = array();

	return array(
		'saved'  => $saved,
		'errors' => array_values( $errors ),
	);
}

/**
 * Runs the footer output as a fresh front-end request would.
 *
 * @param int $runs How many times wp_footer fires during the request.
 * @return string Printed HTML.
 */
function zva_footer( $runs = 1 ) {
	zva_new_request();

	ob_start();
	for ( $run = 0; $run < $runs; $run++ ) {
		Zoom_Virtual_Agent_Frontend::print_snippet();
	}
	return (string) ob_get_clean();
}

/**
 * Loads the settings page and reads back the form values a browser would submit.
 *
 * @return array{snippet: string|null, enabled: bool} Textarea text and checkbox state.
 */
function zva_form() {
	zva_new_request();
	$GLOBALS['title'] = 'Zoom Virtual Agent';

	ob_start();
	Zoom_Virtual_Agent_Admin::render_page();
	$processor = new WP_HTML_Tag_Processor( (string) ob_get_clean() );
	unset( $GLOBALS['title'] );

	$form = array(
		'snippet' => null,
		'enabled' => false,
	);
	while ( $processor->next_tag() ) {
		$name = $processor->get_attribute( 'name' );
		if ( 'zoom_virtual_agent_snippet' === $name ) {
			$form['snippet'] = $processor->get_modifiable_text();
		} elseif ( 'zoom_virtual_agent_enabled' === $name ) {
			$form['enabled'] = null !== $processor->get_attribute( 'checked' );
		}
	}
	return $form;
}

/**
 * Reads printed footer HTML back with the HTML API.
 *
 * @param string $html Printed HTML.
 * @return array<string, string|true>|null Attributes of the one script tag, sorted by name, or null when the HTML is anything other than one empty script element.
 */
function zva_parse_printed( $html ) {
	if ( 1 !== preg_match( '#\A<script[^<]*></script>\n\z#', $html ) ) {
		return null;
	}
	$processor = new WP_HTML_Tag_Processor( $html );
	$processor->next_tag( 'script' );
	$attributes = array();
	foreach ( (array) $processor->get_attribute_names_with_prefix( '' ) as $name ) {
		$attributes[ $name ] = $processor->get_attribute( $name );
	}
	ksort( $attributes );
	return $attributes;
}

/**
 * Sorts an attribute array by name, since attribute order carries no meaning.
 *
 * @param mixed $attributes Attribute array, or any other stored value.
 * @return mixed
 */
function zva_sorted( $attributes ) {
	if ( is_array( $attributes ) ) {
		ksort( $attributes );
	}
	return $attributes;
}

/**
 * Whether the footer prints exactly one script tag with these attributes.
 *
 * @param array<string, string|true> $expected Expected attributes.
 * @return bool
 */
function zva_footer_is( array $expected ) {
	ksort( $expected );
	return $expected === zva_parse_printed( zva_footer() );
}

/**
 * Resets both options to a known saved state.
 *
 * @param mixed  $snippet Stored snippet option value.
 * @param string $enabled Stored enabled option value.
 */
function zva_store( $snippet, $enabled = '1' ) {
	update_option( 'zoom_virtual_agent_enabled', $enabled, true );
	update_option( 'zoom_virtual_agent_snippet', $snippet, true );
}

add_filter(
	'wp_redirect',
	static function () {
		throw new ZVA_Test_Redirect();
	},
	PHP_INT_MIN
);
add_filter(
	'wp_die_handler',
	static function () {
		return static function () {
			throw new ZVA_Test_Die();
		};
	},
	PHP_INT_MAX
);

$zva_admins = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
	)
);
wp_set_current_user( $zva_admins[0]->ID );
if ( ! Zoom_Virtual_Agent_Admin::current_user_can_configure() ) {
	WP_CLI::error( 'The first administrator cannot configure the plugin, so the tests cannot run.' );
}

// Put the site's own settings back however the run ends, including a fatal error.
$zva_original = array(
	'enabled' => get_option( 'zoom_virtual_agent_enabled' ),
	'snippet' => get_option( 'zoom_virtual_agent_snippet' ),
);
register_shutdown_function(
	static function () use ( $zva_original ) {
		zva_store( $zva_original['snippet'], $zva_original['enabled'] );
	}
);

$zva_src     = 'https://us01ccistatic.zoom.us/us01cci/web-sdk/zcc-sdk.js';
$zva_example = '<script type="module" src="' . $zva_src . '" data-apikey="YOUR_API_KEY" data-env="us01"></script>';
$zva_parsed  = array(
	'type'        => 'module',
	'src'         => $zva_src,
	'data-apikey' => 'YOUR_API_KEY',
	'data-env'    => 'us01',
);

// The README example saves and prints the same tag.
zva_store( '', '0' );
$zva_result = zva_submit( $zva_example );
zva_check( $zva_result['saved'] && ! $zva_result['errors'], 'README example is saved', $zva_result );
zva_check( zva_sorted( $zva_parsed ) === zva_sorted( get_option( 'zoom_virtual_agent_snippet' ) ), 'README example is stored as sanitized attributes', get_option( 'zoom_virtual_agent_snippet' ) );
zva_check( '1' === get_option( 'zoom_virtual_agent_enabled' ), 'integration is enabled after saving' );
zva_check( zva_footer_is( $zva_parsed ), 'footer prints the README example', zva_footer() );
zva_check( null !== zva_parse_printed( zva_footer( 2 ) ), 'footer prints the tag once when wp_footer fires twice', zva_footer( 2 ) );

// Lexical variations are accepted and print the same tag.
$zva_variants = array(
	'single quotes and case'  => "<SCRIPT TYPE='module' SRC='{$zva_src}' DATA-APIKEY='YOUR_API_KEY' DATA-ENV='us01'></SCRIPT>",
	'whitespace and newlines' => "\n  <script\n\ttype=\"module\"\n\tsrc=\"{$zva_src}\"\n\tdata-apikey=\"YOUR_API_KEY\"\n\tdata-env=\"us01\"\n></script >\n",
	'unquoted values'         => "<script type=module src={$zva_src} data-apikey=YOUR_API_KEY data-env=us01></script>",
);
foreach ( $zva_variants as $zva_label => $zva_variant ) {
	$zva_result = zva_submit( $zva_variant );
	zva_check( $zva_result['saved'], "variant accepted: {$zva_label}", $zva_result );
	zva_check( zva_footer_is( $zva_parsed ), "variant prints the same tag: {$zva_label}", zva_footer() );
}

// Other elements pasted around the script are removed, and only the script is saved.
$zva_pre_kses = $GLOBALS['wp_filter']['pre_kses']->callbacks;
$zva_result   = zva_submit( "<div id=\"zoom-cc\"></div>\n" . $zva_example . "\n<iframe src=\"https://evil.example/\"></iframe><img src=x onerror=alert(1)>" );
zva_check( $zva_result['saved'] && ! $zva_result['errors'] && zva_footer_is( $zva_parsed ), 'snippet with extra elements saves only the script', array( $zva_result, zva_footer() ) );
zva_check( $zva_pre_kses === $GLOBALS['wp_filter']['pre_kses']->callbacks, 'pre_kses filters are the same after saving', $GLOBALS['wp_filter']['pre_kses']->callbacks );

// Other pre_kses filters can rewrite the script before kses sees it. Jetpack's
// Shortcode Embeds module turns an unrecognized <script src> into a link, so
// this filter does the same. Saving ignores it and leaves it registered.
$zva_script_to_link = static function ( $content ) {
	return preg_replace( '#<script[^>]*\ssrc="([^"]+)"[^>]*>\s*</script>#i', '<a href="$1">$1</a>', $content );
};
add_filter( 'pre_kses', $zva_script_to_link, 100 );
$zva_pre_kses = $GLOBALS['wp_filter']['pre_kses']->callbacks;
$zva_result   = zva_submit( $zva_example );
zva_check( $zva_result['saved'] && zva_footer_is( $zva_parsed ), 'snippet saves when another pre_kses filter rewrites scripts', array( $zva_result, zva_footer() ) );
zva_check( $zva_pre_kses === $GLOBALS['wp_filter']['pre_kses']->callbacks, 'other pre_kses filters are restored after saving', $GLOBALS['wp_filter']['pre_kses']->callbacks );
remove_filter( 'pre_kses', $zva_script_to_link, 100 );

// async, defer, valueless data-*, and other data-* parameters are kept.
$zva_result = zva_submit( '<script async defer type="module" src="' . $zva_src . '" data-apikey="K" data-env="eu01" data-new_param="x" data-flag></script>' );
zva_check( $zva_result['saved'], 'async, defer, valueless data-*, and extra data-* are accepted', $zva_result );
zva_check(
	zva_footer_is(
		array(
			'async'          => true,
			'defer'          => true,
			'type'           => 'module',
			'src'            => $zva_src,
			'data-apikey'    => 'K',
			'data-env'       => 'eu01',
			'data-new_param' => 'x',
			'data-flag'      => true,
		)
	),
	'async, defer, valueless data-*, and extra data-* are printed',
	zva_footer()
);

// Attributes outside the allowlist are removed on save.
$zva_result = zva_submit( '<script type="module" src="' . $zva_src . '" onload="alert(1)" integrity="sha384-x" crossorigin="anonymous" id="z" data-env="us01"></script>' );
$zva_kept   = array(
	'type'     => 'module',
	'src'      => $zva_src,
	'data-env' => 'us01',
);
zva_check( $zva_result['saved'], 'snippet with disallowed attributes is saved without them', $zva_result );
zva_check( zva_sorted( $zva_kept ) === zva_sorted( get_option( 'zoom_virtual_agent_snippet' ) ), 'disallowed attributes are not stored', get_option( 'zoom_virtual_agent_snippet' ) );

// Realistic values round-trip unchanged, and quotes are escaped on output.
$zva_query  = 'https://us01ccistatic.zoom.us/us01cci/web-sdk/zcc-sdk.js?v=1&amp;x=2';
$zva_result = zva_submit( '<script type="module" src="' . $zva_query . '" data-apikey="aB+c/d-_e=" data-env="us&quot;01"></script>' );
$zva_kept   = array(
	'type'        => 'module',
	'src'         => 'https://us01ccistatic.zoom.us/us01cci/web-sdk/zcc-sdk.js?v=1&x=2',
	'data-apikey' => 'aB+c/d-_e=',
	'data-env'    => 'us"01',
);
zva_check( $zva_result['saved'], 'base64 key, query string, and quote are accepted', $zva_result );
zva_check( zva_sorted( $zva_kept ) === zva_sorted( get_option( 'zoom_virtual_agent_snippet' ) ), 'base64 key, query string, and quote are stored unchanged', get_option( 'zoom_virtual_agent_snippet' ) );
zva_check( zva_footer_is( $zva_kept ), 'base64 key, query string, and quote are printed unchanged', zva_footer() );

// Saving the settings page without editing it keeps the saved settings.
$zva_saved = array(
	'async'       => true,
	'type'        => 'module',
	'src'         => $zva_src . '?v=1&x=2',
	'data-apikey' => 'aB+c/d-_e=',
	'data-env'    => 'us"01',
);
zva_store( $zva_saved );
$zva_form   = zva_form();
$zva_result = zva_submit( (string) $zva_form['snippet'], $zva_form['enabled'] );
zva_check(
	$zva_result['saved'] && zva_sorted( $zva_saved ) === zva_sorted( get_option( 'zoom_virtual_agent_snippet' ) ) && '1' === get_option( 'zoom_virtual_agent_enabled' ),
	'saving the settings page without edits keeps the saved settings',
	array( $zva_form, $zva_result, get_option( 'zoom_virtual_agent_snippet' ) )
);

// A valid snippet saved while disabled is kept but not printed.
$zva_result = zva_submit( $zva_example, false );
zva_check( $zva_result['saved'] && '0' === get_option( 'zoom_virtual_agent_enabled' ), 'valid snippet saves while disabled', $zva_result );
zva_check( zva_sorted( $zva_parsed ) === zva_sorted( get_option( 'zoom_virtual_agent_snippet' ) ), 'snippet is kept while disabled', get_option( 'zoom_virtual_agent_snippet' ) );
zva_check( '' === zva_footer(), 'nothing printed when disabled with a valid snippet', zva_footer() );

// Rejected submissions keep the previous settings. Each case starts from them.
$zva_previous = array(
	'type' => 'module',
	'src'  => $zva_src,
);
$zva_rejected = array(
	'inline JavaScript'  => '<script type="module" src="' . $zva_src . '">alert(1)</script>',
	'other host'         => '<script type="module" src="https://zoom.us.example.com/sdk.js"></script>',
	'http URL'           => '<script type="module" src="http://us01ccistatic.zoom.us/sdk.js"></script>',
	'credentials in URL' => '<script type="module" src="https://user@us01ccistatic.zoom.us/sdk.js"></script>',
	'port in URL'        => '<script type="module" src="https://us01ccistatic.zoom.us:8443/sdk.js"></script>',
	'javascript: URL'    => '<script type="module" src="javascript:alert(1)"></script>',
	'missing type'       => '<script src="' . $zva_src . '"></script>',
	'classic type'       => '<script type="text/javascript" src="' . $zva_src . '"></script>',
	'missing src'        => '<script type="module"></script>',
	'two scripts'        => str_repeat( '<script type="module" src="' . $zva_src . '"></script>', 2 ),
	'unclosed'           => '<script type="module" src="' . $zva_src . '">',
	'trailing text'      => '<script type="module" src="' . $zva_src . '"></script> hello',
	'HTML comment'       => '<!-- x --><script type="module" src="' . $zva_src . '"></script>',
	'markup in a value'  => '<script type="module" src="' . $zva_src . '" data-env="&quot;&gt;&lt;img src=x onerror=alert(1)&gt;us01"></script>',
	'percent-encoded'    => '<script type="module" src="' . $zva_src . '" data-apikey="ab%2Fcd%3D%3D"></script>',
	'whitespace only'    => "  \n ",
	'empty but enabled'  => '',
);
foreach ( $zva_rejected as $zva_label => $zva_snippet ) {
	zva_store( $zva_previous );
	$zva_result = zva_submit( $zva_snippet );
	zva_check(
		! $zva_result['saved'] && 1 === count( $zva_result['errors'] ) && $zva_previous === get_option( 'zoom_virtual_agent_snippet' ),
		"rejected and previous snippet kept: {$zva_label}",
		array( $zva_result, get_option( 'zoom_virtual_agent_snippet' ) )
	);
}

// Anything other than a blank field is validated even while disabled, so a
// wrong paste is rejected instead of clearing the saved snippet.
$zva_no_script = esc_html( Zoom_Virtual_Agent_Embed_Validator::parse( '<p></p>' )->get_error_message() );
foreach ( array( '<div id="zoom-cc"></div>', '<iframe src="https://us01ccistatic.zoom.us/x"></iframe>', '<!---->', '0' ) as $zva_snippet ) {
	zva_store( $zva_previous );
	$zva_result = zva_submit( $zva_snippet, false );
	zva_check(
		! $zva_result['saved'] && 1 === count( $zva_result['errors'] ) && $zva_previous === get_option( 'zoom_virtual_agent_snippet' ) && '1' === get_option( 'zoom_virtual_agent_enabled' ),
		"rejected while disabled and previous settings kept: {$zva_snippet}",
		array( $zva_result, get_option( 'zoom_virtual_agent_snippet' ), get_option( 'zoom_virtual_agent_enabled' ) )
	);
	zva_check( isset( $zva_result['errors'][0] ) && 0 === strpos( $zva_result['errors'][0]['message'], $zva_no_script ), "non-script paste names the problem: {$zva_snippet}", $zva_result );
}

// Only a user who may configure the plugin, sending a valid nonce, can save.
$zva_without_unfiltered_html = static function ( $allcaps ) {
	$allcaps['unfiltered_html'] = false;
	return $allcaps;
};
zva_store( $zva_previous );
add_filter( 'user_has_cap', $zva_without_unfiltered_html );
$zva_result = zva_submit( $zva_example );
remove_filter( 'user_has_cap', $zva_without_unfiltered_html );
zva_check( ! $zva_result['saved'] && $zva_previous === get_option( 'zoom_virtual_agent_snippet' ), 'administrator without unfiltered_html cannot save', $zva_result );

zva_store( $zva_previous );
$zva_result = zva_submit( $zva_example, true, 'not-a-valid-nonce' );
zva_check( ! $zva_result['saved'] && $zva_previous === get_option( 'zoom_virtual_agent_snippet' ), 'submission with an invalid nonce is not saved', $zva_result );

// Only a blank field clears the saved snippet, and only while disabled.
zva_store( $zva_previous );
$zva_result = zva_submit( '', false );
zva_check( $zva_result['saved'] && '' === get_option( 'zoom_virtual_agent_snippet' ), 'empty field saved while disabled clears the snippet', array( $zva_result, get_option( 'zoom_virtual_agent_snippet' ) ) );

zva_store( $zva_previous );
$zva_result = zva_submit( "  \n ", false );
zva_check( $zva_result['saved'] && '' === get_option( 'zoom_virtual_agent_snippet' ), 'whitespace-only field saved while disabled clears the snippet', array( $zva_result, get_option( 'zoom_virtual_agent_snippet' ) ) );

// Values written outside the form (options table, WP-CLI, other code) are checked again before printing.
$zva_tampered = array(
	'legacy raw string'     => $zva_example,
	'other host'            => array(
		'type' => 'module',
		'src'  => 'https://evil.example/sdk.js',
	),
	'event handler key'     => array(
		'type'   => 'module',
		'src'    => $zva_src,
		'onload' => 'alert(1)',
	),
	'unknown attribute key' => array(
		'type'      => 'module',
		'src'       => $zva_src,
		'integrity' => 'sha384-x',
	),
	'classic type'          => array(
		'type' => 'text/javascript',
		'src'  => $zva_src,
	),
	'missing src'           => array( 'type' => 'module' ),
	'non-string value'      => array(
		'type'     => 'module',
		'src'      => $zva_src,
		'data-env' => array( 'us01' ),
	),
);
foreach ( $zva_tampered as $zva_label => $zva_value ) {
	zva_store( $zva_value );
	zva_check( '' === zva_footer(), "nothing printed for a tampered option: {$zva_label}", zva_footer() );
}

zva_store(
	array(
		'type'     => 'module',
		'src'      => $zva_src,
		'data-env' => '"><img src=x onerror=alert(1)>',
	)
);
zva_check(
	zva_footer_is(
		array(
			'type'     => 'module',
			'src'      => $zva_src,
			'data-env' => '">',
		)
	),
	'tampered data value is sanitized and escaped on output',
	zva_footer()
);

// Snippets passed on the command line, such as a real one from a Zoom tenant.
foreach ( isset( $args ) ? (array) $args : array() as $zva_index => $zva_snippet ) {
	$zva_result = zva_submit( $zva_snippet );
	zva_check( $zva_result['saved'], "command-line snippet #{$zva_index} is accepted", $zva_result );
	$zva_expected = zva_parse_printed( trim( $zva_snippet ) . "\n" );
	zva_check( null !== $zva_expected && zva_footer_is( $zva_expected ), "command-line snippet #{$zva_index} prints with the same attributes", zva_footer() );
}

if ( $GLOBALS['zva_failures'] ) {
	WP_CLI::error( "{$GLOBALS['zva_failures']} of {$GLOBALS['zva_checks']} checks failed." );
}
WP_CLI::success( "All {$GLOBALS['zva_checks']} checks passed." );
