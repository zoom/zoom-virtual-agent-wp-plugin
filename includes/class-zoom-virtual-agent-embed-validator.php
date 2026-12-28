<?php
/**
 * Validates the Zoom Virtual Agent embed snippet.
 *
 * @package ZoomVirtualAgent
 */

defined( 'ABSPATH' ) || exit;

/**
 * Checks that a pasted snippet is exactly one empty module script element
 * loaded from zoom.us that uses only allowed attributes, and turns it into
 * a sanitized attribute array.
 *
 * The plugin stores and prints that array, never the pasted markup.
 */
final class Zoom_Virtual_Agent_Embed_Validator {

	/**
	 * Characters HTML treats as whitespace (space, tab, LF, FF, CR).
	 */
	const HTML_WHITESPACE = " \t\n\f\r";

	/**
	 * Attributes allowed by name. Any data-* attribute is also allowed.
	 */
	const ALLOWED_ATTRIBUTES = array( 'src', 'type', 'async', 'defer' );

	/**
	 * Attribute names a data-* attribute may use, matching wp_kses().
	 */
	const DATA_ATTRIBUTE_PATTERN = '/\Adata-[a-z0-9_-]+\z/';

	/**
	 * Allowed HTML for wp_kses(): the script element with src, type, async,
	 * defer, and data-* attributes.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_html() {
		return array(
			'script' => array_fill_keys( self::ALLOWED_ATTRIBUTES, true ) + array( 'data-*' => true ),
		);
	}

	/**
	 * Validates a snippet and returns its sanitized attributes.
	 *
	 * @param string $snippet Snippet text.
	 * @return array<string, string|true>|WP_Error Attributes ready for wp_get_script_tag(), or the first problem found.
	 */
	public static function parse( $snippet ) {
		$valid = self::validate( $snippet );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$processor = new WP_HTML_Tag_Processor( (string) $snippet );
		$processor->next_tag( 'script' );

		$attributes = array();
		foreach ( (array) $processor->get_attribute_names_with_prefix( '' ) as $name ) {
			$attributes[ $name ] = $processor->get_attribute( $name );
		}

		$clean = self::sanitize_attributes( $attributes );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}

		// Reject rather than store a value that sanitizing changed, such as an
		// API key that lost a percent-encoded sequence.
		foreach ( $clean as $name => $value ) {
			if ( 0 === strpos( $name, 'data-' ) && $value !== $attributes[ $name ] ) {
				return new WP_Error(
					'zoom_virtual_agent_attribute_value',
					sprintf(
						/* translators: %s: HTML attribute name, for example data-apikey. */
						__( 'The %s value contains characters that cannot be saved. Copy the snippet from Zoom again without changing it.', 'zoom-virtual-agent' ),
						$name
					)
				);
			}
		}

		return $clean;
	}

	/**
	 * Checks and sanitizes script attributes, whether parsed from a snippet
	 * or read back from the database.
	 *
	 * @param mixed $attributes Attribute names mapped to values.
	 * @return array<string, string|true>|WP_Error Sanitized attributes, or the first problem found.
	 */
	public static function sanitize_attributes( $attributes ) {
		if ( ! is_array( $attributes ) ) {
			return self::error_malformed();
		}

		$clean = array();
		foreach ( $attributes as $name => $value ) {
			$name = (string) $name;
			if ( ! self::is_allowed_attribute( $name ) ) {
				return self::error_attribute( $name );
			}

			if ( 'async' === $name || 'defer' === $name ) {
				$clean[ $name ] = true;
			} elseif ( true === $value && 0 === strpos( $name, 'data-' ) ) {
				$clean[ $name ] = true;
			} elseif ( ! is_string( $value ) ) {
				return self::error_malformed();
			} elseif ( 'src' === $name ) {
				$clean[ $name ] = esc_url_raw( $value );
			} elseif ( 'type' === $name ) {
				$clean[ $name ] = $value;
			} else {
				$clean[ $name ] = sanitize_text_field( $value );
			}
		}

		if ( ! isset( $clean['type'] ) || 'module' !== $clean['type'] ) {
			return self::error_type();
		}

		if ( ! isset( $clean['src'] ) || ! self::is_zoom_url( $clean['src'] ) ) {
			return self::error_src();
		}

		return $clean;
	}

	/**
	 * Whether the snippet is empty or contains only whitespace.
	 *
	 * @param string $snippet Snippet text.
	 * @return bool
	 */
	public static function is_blank( $snippet ) {
		return '' === trim( (string) $snippet, self::HTML_WHITESPACE );
	}

	/**
	 * Validates a snippet.
	 *
	 * @param string $snippet Snippet text.
	 * @return true|WP_Error True when valid, otherwise an error describing the first problem found.
	 */
	public static function validate( $snippet ) {
		$snippet = (string) $snippet;

		// A blank snippet here means wp_kses() removed everything pasted, so
		// there was no script element.
		if ( self::is_blank( $snippet ) ) {
			return self::error_single_element();
		}

		$structure = self::read_structure( $snippet );
		if ( is_wp_error( $structure ) ) {
			return $structure;
		}

		$opener = self::scan_opening_tag( $snippet );
		if ( null === $opener || $opener['self_closing'] ) {
			return self::error_malformed();
		}

		$raw_text = self::check_raw_text( $snippet, $opener['end'] );
		if ( is_wp_error( $raw_text ) ) {
			return $raw_text;
		}

		$attributes = self::check_attribute_names( $opener['names'], $structure['names'] );
		if ( is_wp_error( $attributes ) ) {
			return $attributes;
		}

		if ( 'module' !== $structure['type'] ) {
			return self::error_type();
		}

		if ( ! is_string( $structure['src'] ) || ! self::is_zoom_url( $structure['src'] ) ) {
			return self::error_src();
		}

		return true;
	}

	/**
	 * Walks every token with the core HTML API and confirms the input is one
	 * complete script element with only whitespace around and inside it.
	 *
	 * @param string $snippet Snippet text.
	 * @return array{names: string[], type: string|bool|null, src: string|bool|null}|WP_Error
	 */
	private static function read_structure( $snippet ) {
		$processor = new WP_HTML_Tag_Processor( $snippet );
		$scripts   = 0;
		$names     = array();
		$type      = null;
		$src       = null;

		while ( $processor->next_token() ) {
			$token_type = $processor->get_token_type();

			if ( '#text' === $token_type ) {
				if ( ! self::is_blank( $processor->get_modifiable_text() ) ) {
					return self::error_single_element();
				}
				continue;
			}

			if ( '#tag' === $token_type && 'SCRIPT' === $processor->get_tag() && ! $processor->is_tag_closer() ) {
				++$scripts;
				if ( $scripts > 1 ) {
					return self::error_single_element();
				}

				if ( ! self::is_blank( $processor->get_modifiable_text() ) ) {
					return new WP_Error( 'zoom_virtual_agent_inline_code', __( 'The script element must be empty. Inline JavaScript is not allowed.', 'zoom-virtual-agent' ) );
				}

				$names = (array) $processor->get_attribute_names_with_prefix( '' );
				$type  = $processor->get_attribute( 'type' );
				$src   = $processor->get_attribute( 'src' );
				continue;
			}

			return self::error_single_element();
		}

		if ( $processor->paused_at_incomplete_token() ) {
			return self::error_malformed();
		}

		if ( 1 !== $scripts ) {
			return self::error_single_element();
		}

		return array(
			'names' => $names,
			'type'  => $type,
			'src'   => $src,
		);
	}

	/**
	 * Confirms the raw bytes outside the opening tag are only whitespace and
	 * a plain closing tag.
	 *
	 * The HTML API reports decoded text and reads the script element and its
	 * closing tag as one token. Without this check a NUL byte, a character
	 * reference such as &#9;, or extra content inside the closing tag would
	 * be accepted.
	 *
	 * @param string $snippet    Snippet text, already confirmed to hold one script element.
	 * @param int    $opener_end Offset of the ">" that ends the opening tag.
	 * @return true|WP_Error
	 */
	private static function check_raw_text( $snippet, $opener_end ) {
		if ( strspn( $snippet, self::HTML_WHITESPACE ) !== strpos( $snippet, '<' ) ) {
			return self::error_single_element();
		}

		$rest = (string) substr( $snippet, $opener_end + 1 );
		if ( ! preg_match( '#\A[ \t\n\f\r]*</script[ \t\n\f\r]*>#i', $rest, $closer ) ) {
			return self::error_malformed();
		}

		if ( ! self::is_blank( substr( $rest, strlen( $closer[0] ) ) ) ) {
			return self::error_single_element();
		}

		return true;
	}

	/**
	 * Confirms each attribute appears once, every attribute is allowed, and
	 * src is present.
	 *
	 * The core HTML API keeps only the first of any duplicated attribute and
	 * does not expose duplicates, so the opening tag is also scanned with
	 * the HTML tokenizer's attribute rules. Any disagreement is rejected.
	 *
	 * @param string[] $lexed_names     Lowercased attribute names from scan_opening_tag(), in source order.
	 * @param string[] $processor_names Attribute names reported by the HTML API.
	 * @return true|WP_Error
	 */
	private static function check_attribute_names( array $lexed_names, array $processor_names ) {
		$seen = array();
		foreach ( $lexed_names as $name ) {
			if ( isset( $seen[ $name ] ) ) {
				return new WP_Error(
					'zoom_virtual_agent_duplicate_attribute',
					sprintf(
						/* translators: %s: HTML attribute name, for example src. */
						__( 'The %s attribute appears more than once.', 'zoom-virtual-agent' ),
						$name
					)
				);
			}
			$seen[ $name ] = true;
		}

		$lexer_names = array_keys( $seen );
		sort( $lexer_names );
		sort( $processor_names );
		if ( $lexer_names !== $processor_names ) {
			return self::error_malformed();
		}

		foreach ( $lexer_names as $name ) {
			if ( ! self::is_allowed_attribute( $name ) ) {
				return self::error_attribute( $name );
			}
		}

		if ( ! isset( $seen['src'] ) ) {
			return new WP_Error( 'zoom_virtual_agent_missing_src', __( 'The script element is missing the src attribute.', 'zoom-virtual-agent' ) );
		}

		return true;
	}

	/**
	 * Scans the script's opening tag following the HTML tokenizer's tag,
	 * attribute-name, and attribute-value states.
	 *
	 * Only called after the HTML API confirmed the input is whitespace plus
	 * one script element, so the first "<" starts that element's opening tag.
	 *
	 * @param string $html Snippet text.
	 * @return array{names: string[], self_closing: bool, end: int}|null Lowercased attribute names in source order and the offset of the closing ">", or null when the tag never ends.
	 */
	private static function scan_opening_tag( $html ) {
		$at = strpos( $html, '<' );
		if ( false === $at ) {
			return null;
		}

		$length     = strlen( $html );
		$whitespace = self::HTML_WHITESPACE;
		$names      = array();

		// Tag name.
		$at += 1 + strcspn( $html, $whitespace . '/>', $at + 1 );

		while ( $at < $length ) {
			// Before attribute name.
			$at += strspn( $html, $whitespace, $at );
			if ( $at >= $length ) {
				return null;
			}

			$char = $html[ $at ];
			if ( '>' === $char ) {
				return array(
					'names'        => $names,
					'self_closing' => false,
					'end'          => $at,
				);
			}
			if ( '/' === $char ) {
				// Self-closing start tag state.
				++$at;
				if ( $at < $length && '>' === $html[ $at ] ) {
					return array(
						'names'        => $names,
						'self_closing' => true,
						'end'          => $at,
					);
				}
				continue;
			}

			// Attribute name. A leading "=" belongs to the name.
			$name_length = 1 + strcspn( $html, $whitespace . '/>=', $at + 1 );
			$names[]     = strtolower( substr( $html, $at, $name_length ) );
			$at         += $name_length;

			// After attribute name.
			$at += strspn( $html, $whitespace, $at );
			if ( $at >= $length || '=' !== $html[ $at ] ) {
				continue;
			}

			// Before attribute value.
			++$at;
			$at += strspn( $html, $whitespace, $at );
			if ( $at >= $length ) {
				return null;
			}

			$quote = $html[ $at ];
			if ( '"' === $quote || "'" === $quote ) {
				$closing = strpos( $html, $quote, $at + 1 );
				if ( false === $closing ) {
					return null;
				}
				$at = $closing + 1;
			} elseif ( '>' !== $quote ) {
				$at += strcspn( $html, $whitespace . '>', $at );
			}
		}

		return null;
	}

	/**
	 * Whether a URL is https on zoom.us or one of its subdomains.
	 *
	 * The host may hold only letters, digits, hyphens, and dots, and must be
	 * followed by "/" or the end of the string. That rules out credentials,
	 * ports, and backslash or percent-encoding tricks, so PHP and the browser
	 * cannot disagree about the host.
	 *
	 * @param string $src Decoded src attribute value.
	 * @return bool
	 */
	private static function is_zoom_url( $src ) {
		return 1 === preg_match( '#\Ahttps://(?:[a-z0-9-]+\.)*zoom\.us(?:/[^ \t\n\f\r\\\\]*)?\z#i', $src );
	}

	/**
	 * Whether a lowercased attribute name is on the allowlist.
	 *
	 * @param string $name Attribute name.
	 * @return bool
	 */
	private static function is_allowed_attribute( $name ) {
		return in_array( $name, self::ALLOWED_ATTRIBUTES, true ) || 1 === preg_match( self::DATA_ATTRIBUTE_PATTERN, $name );
	}

	/**
	 * Error for an attribute that is not on the allowlist.
	 *
	 * @param string $name Attribute name.
	 * @return WP_Error
	 */
	private static function error_attribute( $name ) {
		return new WP_Error(
			'zoom_virtual_agent_attribute',
			sprintf(
				/* translators: %s: HTML attribute name found in the pasted script, for example onload. */
				__( 'The %s attribute is not allowed. The script element may only have src, type, async, defer, and data-* attributes.', 'zoom-virtual-agent' ),
				$name
			)
		);
	}

	/**
	 * Error for a missing or non-module type attribute.
	 *
	 * @return WP_Error
	 */
	private static function error_type() {
		return new WP_Error( 'zoom_virtual_agent_type', __( 'The script element must have type="module".', 'zoom-virtual-agent' ) );
	}

	/**
	 * Error for a src that is not an https:// URL on zoom.us.
	 *
	 * @return WP_Error
	 */
	private static function error_src() {
		return new WP_Error( 'zoom_virtual_agent_src', __( 'The script src must be an https:// URL on zoom.us.', 'zoom-virtual-agent' ) );
	}

	/**
	 * Error for an incomplete or malformed script element.
	 *
	 * @return WP_Error
	 */
	private static function error_malformed() {
		return new WP_Error( 'zoom_virtual_agent_malformed', __( 'The embed script is incomplete or malformed. Copy the complete snippet from Zoom, including the closing </script> tag.', 'zoom-virtual-agent' ) );
	}

	/**
	 * Error for anything other than exactly one script element surrounded by whitespace.
	 *
	 * @return WP_Error
	 */
	private static function error_single_element() {
		return new WP_Error( 'zoom_virtual_agent_structure', __( 'Paste exactly one Zoom script element. Remove any other text, comments, or HTML elements.', 'zoom-virtual-agent' ) );
	}
}
