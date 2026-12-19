<?php
/**
 * "Why is this read-only?" diagnostic for get_post and wc_get_product.
 *
 * KAPP refuses every write to an object whose stored record WordPress's save
 * filters (kses) would change, or whose stored page template the theme no longer
 * offers. This class tells the agent and the user, before a write is tried,
 * whether that is the case and which field and kind of markup causes it.
 *
 * Properties (each has a unit test):
 * - The verdict IS the write path's verdict: it comes from the same checks
 *   (Kapp_MCP_Tools::writable_record() for posts, Kapp_MCP_Woo::record_check()
 *   plus Kapp_MCP_Guard::stored_template_check() for products), never from a second
 *   definition. Only the explanation (kinds, offset, block) is computed here, from
 *   the same Kapp_MCP_Guard::filtered_value() and URL scans.
 * - Read-only: nothing is written, no option, transient, snapshot or audit row.
 * - Fail-safe: any Throwable gives writable:null, reason diagnostic_failed, and
 *   the read goes on. It never changes what a write is allowed to do.
 * - No content leakage: only closed-vocabulary kinds (known HTML/SVG element and
 *   attribute names, data-*, aria-*, on*, else "other"), an integer offset and a
 *   known/registered block name are returned, never text, attribute values or URLs.
 * - Bounded: above MAX_BYTES of stored text it answers too_large_to_diagnose.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * @package KappMCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Computes the write_readiness field.
 */
class Kapp_MCP_Diagnostics {

	/** Most stored bytes (all filtered fields together) the diagnostic will analyse. */
	const MAX_BYTES = 1000000;

	/** Most kinds listed per field. */
	const MAX_KINDS = 20;

	/** Tag and attribute names that may be echoed; anything else becomes "other". */
	const NAME_RE = '/^[a-z][a-z0-9-]{0,31}$/D';

	/** Block names that may be echoed (bounded length). */
	const BLOCK_RE = '/^[a-z0-9-]{1,50}\/[a-z0-9-]{1,50}$/D';

	/** Known names also available when the WordPress block registry is absent. */
	const KNOWN_BLOCKS = array( 'core/paragraph', 'core/heading', 'core/html', 'core/code', 'core/group', 'core/columns', 'core/column', 'core/image', 'core/button', 'core/buttons', 'divi/placeholder', 'divi/section', 'divi/row', 'divi/column', 'divi/text', 'divi/button', 'divi/code' );

	/**
	 * HTML, SVG and MathML element names that may be echoed. Any other name taken
	 * from stored markup becomes "other", so no content-derived token is returned.
	 */
	const KNOWN_TAGS = array( 'a', 'abbr', 'address', 'area', 'article', 'aside', 'audio', 'b', 'base', 'bdi', 'bdo', 'blockquote', 'body', 'br', 'button', 'canvas', 'caption', 'cite', 'code', 'col', 'colgroup', 'data', 'datalist', 'dd', 'del', 'details', 'dfn', 'dialog', 'div', 'dl', 'dt', 'em', 'embed', 'fieldset', 'figcaption', 'figure', 'footer', 'form', 'frame', 'frameset', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'head', 'header', 'hgroup', 'hr', 'html', 'i', 'iframe', 'img', 'input', 'ins', 'kbd', 'label', 'legend', 'li', 'link', 'main', 'map', 'mark', 'marquee', 'math', 'menu', 'meta', 'meter', 'nav', 'noscript', 'object', 'ol', 'optgroup', 'option', 'output', 'p', 'param', 'picture', 'pre', 'progress', 'q', 'rp', 'rt', 'ruby', 's', 'samp', 'script', 'search', 'section', 'select', 'slot', 'small', 'source', 'span', 'strong', 'style', 'sub', 'summary', 'sup', 'svg', 'table', 'tbody', 'td', 'template', 'textarea', 'tfoot', 'th', 'thead', 'time', 'title', 'tr', 'track', 'u', 'ul', 'var', 'video', 'wbr', 'applet', 'center', 'font', 'big', 'tt', 'strike', 'acronym', 'basefont', 'noframes', 'xmp', 'plaintext', 'listing', 'nobr', 'portal', 'animate', 'circle', 'defs', 'ellipse', 'foreignobject', 'g', 'image', 'line', 'lineargradient', 'path', 'polygon', 'polyline', 'radialgradient', 'rect', 'set', 'stop', 'symbol', 'text', 'use' );

	/**
	 * Attribute names that may be echoed. data-*, aria-* and unknown on* names are
	 * reported as those patterns; any other name becomes "other".
	 */
	const KNOWN_ATTRIBUTES = array( 'accept', 'accept-charset', 'accesskey', 'action', 'align', 'allow', 'allowfullscreen', 'alt', 'async', 'autocomplete', 'autofocus', 'autoplay', 'background', 'bgcolor', 'border', 'charset', 'checked', 'cite', 'class', 'cols', 'colspan', 'content', 'contenteditable', 'controls', 'coords', 'crossorigin', 'data', 'datetime', 'decoding', 'default', 'defer', 'dir', 'disabled', 'download', 'draggable', 'enctype', 'for', 'form', 'formaction', 'formmethod', 'formtarget', 'frameborder', 'headers', 'height', 'hidden', 'href', 'hreflang', 'http-equiv', 'id', 'integrity', 'is', 'itemprop', 'itemscope', 'itemtype', 'lang', 'list', 'loading', 'loop', 'max', 'maxlength', 'media', 'method', 'min', 'multiple', 'muted', 'name', 'nonce', 'novalidate', 'open', 'pattern', 'ping', 'placeholder', 'playsinline', 'popover', 'poster', 'preload', 'readonly', 'referrerpolicy', 'rel', 'required', 'reversed', 'role', 'rows', 'rowspan', 'sandbox', 'scope', 'scrolling', 'selected', 'shape', 'size', 'sizes', 'slot', 'span', 'spellcheck', 'src', 'srcdoc', 'srclang', 'srcset', 'start', 'step', 'style', 'tabindex', 'target', 'title', 'translate', 'type', 'usemap', 'value', 'width', 'wrap', 'xmlns', 'xlink', 'onabort', 'onafterprint', 'onanimationend', 'onanimationstart', 'onbeforeprint', 'onbeforeunload', 'onblur', 'oncanplay', 'onchange', 'onclick', 'oncontextmenu', 'oncopy', 'oncut', 'ondblclick', 'ondrag', 'ondrop', 'onerror', 'onfocus', 'onfocusin', 'onfocusout', 'onhashchange', 'oninput', 'oninvalid', 'onkeydown', 'onkeypress', 'onkeyup', 'onload', 'onmessage', 'onmousedown', 'onmouseenter', 'onmouseleave', 'onmousemove', 'onmouseout', 'onmouseover', 'onmouseup', 'onpaste', 'onpointerdown', 'onpointerenter', 'onpointerover', 'onpointerup', 'onpopstate', 'onreset', 'onresize', 'onscroll', 'onsearch', 'onselect', 'onstorage', 'onsubmit', 'ontoggle', 'ontouchstart', 'ontransitionend', 'onunload', 'onwheel' );

	/** Hint for stored markup the save filters would change. */
	const HINT_MARKUP = 'Stored markup that WordPress would filter on any save. Edit this object in the WordPress or Divi editor; Guarded MCP writes to it are refused.';

	/** Hint for a stored page template the theme no longer offers. */
	const HINT_TEMPLATE = 'The stored page template is not offered by the active theme, so WordPress would report an error on any save. Set a valid template first (update_post_meta on _wp_page_template, or the WordPress editor); Guarded MCP writes to this object are refused until then.';

	/**
	 * Write readiness of a post, page or layout.
	 *
	 * @param WP_Post $p Post.
	 * @return array
	 */
	public static function for_post( $p ) {
		try {
			$record = Kapp_MCP_Guard::stored_record( $p );
			if ( self::too_large( $record ) ) {
				return self::unknown( 'too_large_to_diagnose' );
			}
			return self::describe( Kapp_MCP_Tools::writable_record( $p ), $record, array() );
		} catch ( Throwable $e ) {
			return self::unknown( 'diagnostic_failed' );
		}
	}

	/**
	 * Write readiness of a WooCommerce product.
	 *
	 * @param WP_Post|null $post    Product post.
	 * @param WC_Product   $product Product.
	 * @return array
	 */
	public static function for_product( $post, $product ) {
		try {
			$current = Kapp_MCP_Woo::read_fields( $product );
			$record  = Kapp_MCP_Woo::stored_record( $post, $current );
			if ( self::too_large( $record ) ) {
				return self::unknown( 'too_large_to_diagnose' );
			}
			$verdict = Kapp_MCP_Woo::record_check( $post, $current, array() );
			if ( ! is_wp_error( $verdict ) ) {
				$verdict = Kapp_MCP_Guard::stored_template_check( $post ); // As wc_save_product does, in the same order.
			}
			return self::describe( $verdict, $record, array_flip( Kapp_MCP_Woo::TEXT_FIELDS ) );
		} catch ( Throwable $e ) {
			return self::unknown( 'diagnostic_failed' );
		}
	}

	/**
	 * The answer when no verdict could be given.
	 *
	 * @param string $reason diagnostic_failed or too_large_to_diagnose.
	 * @return array
	 */
	private static function unknown( $reason ) {
		return array(
			'writable' => null,
			'reason'   => $reason,
		);
	}

	/**
	 * Whether the filtered fields are too large to analyse.
	 *
	 * @param array $record Stored record.
	 * @return bool
	 */
	private static function too_large( array $record ) {
		$bytes = 0;
		foreach ( $record as $value ) {
			$bytes += strlen( (string) $value );
		}
		return $bytes > self::MAX_BYTES;
	}

	/**
	 * Turn the write path's verdict into the write_readiness field.
	 *
	 * @param true|WP_Error $verdict Result of the write path's own checks.
	 * @param array         $record  Stored record (post field => raw value).
	 * @param array         $names   Post field => tool-facing field name (default: Guard::field_name()).
	 * @return array
	 */
	private static function describe( $verdict, array $record, array $names ) {
		if ( ! is_wp_error( $verdict ) ) {
			return array( 'writable' => true );
		}
		$data   = (array) $verdict->get_error_data();
		$reason = (string) ( $data['reason'] ?? '' );
		if ( 'invalid_stored_template' === $reason ) {
			return array(
				'writable' => false,
				'reason'   => 'invalid_stored_template',
				'fields'   => array(),
				'hint'     => self::HINT_TEMPLATE,
			);
		}
		$fields = self::fields( $record, $names );
		if ( ! $fields ) {
			// The write path refuses but the explanation found nothing: still say which field it named.
			$name     = isset( $data['field'] ) && is_string( $data['field'] ) && 1 === preg_match( self::NAME_RE, $data['field'] ) ? $data['field'] : 'content';
			$fields[] = array(
				'field'               => $name,
				'kinds'               => array( 'other' ),
				'first_difference_at' => 0,
			);
		}
		return array(
			'writable' => false,
			'reason'   => 'unsafe_url_scheme' === $reason ? 'unsafe_url_scheme' : 'kses_would_alter_existing',
			'fields'   => $fields,
			'hint'     => self::HINT_MARKUP,
		);
	}

	/**
	 * The stored fields the write path would refuse, each with its kinds and place.
	 *
	 * @param array $record Stored record.
	 * @param array $names  Post field => tool-facing name.
	 * @return array[]
	 */
	private static function fields( array $record, array $names ) {
		$out = array();
		foreach ( Kapp_MCP_Guard::RECORD_FIELDS as $field ) {
			$value = isset( $record[ $field ] ) ? (string) $record[ $field ] : '';
			if ( '' === $value ) {
				continue;
			}
			$filtered = Kapp_MCP_Guard::filtered_value( $field, $value );
			$changed  = $filtered !== $value;
			$url_at   = Kapp_MCP_Guard::bad_url_at( $value );
			if ( ! $changed && null === $url_at ) {
				continue;
			}
			$kinds = array();
			$first = null;
			if ( $changed ) {
				$kinds = self::kinds( $value, $filtered );
				$first = self::first_difference( $value, $filtered );
			}
			if ( null !== $url_at ) {
				$kinds[] = 'unsafe_url_scheme';
				$first   = null === $first ? $url_at : min( $first, $url_at );
			}
			$entry = array(
				'field'               => $names[ $field ] ?? Kapp_MCP_Guard::field_name( $field ),
				'kinds'               => array_slice( array_values( array_unique( $kinds ) ), 0, self::MAX_KINDS ),
				'first_difference_at' => $first,
			);
			$block = self::block_at( $value, $first );
			if ( null !== $block ) {
				$entry['block'] = $block;
			}
			$out[] = $entry;
		}
		return $out;
	}

	/**
	 * Closed-vocabulary kinds of difference between a stored value and what the
	 * save filters would store. Every name is validated, never copied raw.
	 *
	 * @param string $raw      Stored value.
	 * @param string $filtered Filtered value.
	 * @return string[]
	 */
	private static function kinds( $raw, $filtered ) {
		$kinds = array();

		$raw_tags      = self::count_matches( '/<([A-Za-z][^\s\/>]*)/', $raw );
		$filtered_tags = self::count_matches( '/<([A-Za-z][^\s\/>]*)/', $filtered );
		$removed       = array();
		foreach ( $raw_tags as $name => $n ) {
			if ( $n > ( $filtered_tags[ $name ] ?? 0 ) ) {
				$removed[] = (string) $name;
				$kinds[]   = 'removed_tag:' . self::safe_tag( (string) $name );
			}
		}
		$raw_attrs      = self::attribute_counts( $raw, $removed );
		$filtered_attrs = self::attribute_counts( $filtered, $removed );
		foreach ( $raw_attrs as $name => $n ) {
			if ( $n > ( $filtered_attrs[ $name ] ?? 0 ) ) {
				$kinds[] = 'removed_attribute:' . self::safe_attribute( (string) $name );
			}
		}
		if ( substr_count( strtolower( $filtered ), 'noopener' ) > substr_count( strtolower( $raw ), 'noopener' ) ) {
			$kinds[] = 'added_rel_noopener';
		}
		if ( substr_count( $filtered, '&amp;' ) > substr_count( $raw, '&amp;' ) ) {
			$kinds[] = 'encoded_ampersand';
		}
		if ( substr_count( $filtered, '&lt;' ) + substr_count( $filtered, '&gt;' ) > substr_count( $raw, '&lt;' ) + substr_count( $raw, '&gt;' ) ) {
			$kinds[] = 'encoded_lt_gt';
		}
		return $kinds ? $kinds : array( 'other' );
	}

	/**
	 * Count lower-cased matches of capture group 1 of a pattern.
	 *
	 * @param string $pattern Pattern with one capture group.
	 * @param string $text    Text.
	 * @return int[] Name => count.
	 * @throws RuntimeException When the pattern fails (caught by the callers' fail-safe).
	 */
	private static function count_matches( $pattern, $text ) {
		if ( false === preg_match_all( $pattern, $text, $m ) ) {
			throw new RuntimeException( 'pattern failed' );
		}
		return array_count_values( array_map( 'strtolower', $m[1] ) );
	}

	/**
	 * Attribute name counts over the opening tags of a value, skipping tags that
	 * were removed as a whole (their attributes go with them).
	 *
	 * @param string   $text      Value.
	 * @param string[] $skip_tags Lower-cased tag names to skip.
	 * @return int[] Name => count.
	 * @throws RuntimeException When a pattern fails (caught by the callers' fail-safe).
	 */
	private static function attribute_counts( $text, array $skip_tags ) {
		if ( false === preg_match_all( '/<([A-Za-z][^\s\/>]*)\s([^<>]*)>/', $text, $m, PREG_SET_ORDER ) ) {
			throw new RuntimeException( 'pattern failed' );
		}
		$names = array();
		foreach ( $m as $tag ) {
			if ( in_array( strtolower( $tag[1] ), $skip_tags, true ) ) {
				continue;
			}
			$attrs = preg_replace( '/"[^"]*"|\'[^\']*\'/', '""', $tag[2] );
			if ( null === $attrs || false === preg_match_all( '/(?:^|\s)([^\s="\'\/<>]+)(?=\s|=|$)/', $attrs, $found ) ) {
				throw new RuntimeException( 'pattern failed' );
			}
			foreach ( $found[1] as $name ) {
				$names[] = strtolower( $name );
			}
		}
		return array_count_values( $names );
	}

	/**
	 * A tag name that is safe to return: a known element name, else "other".
	 *
	 * @param string $name Name.
	 * @return string
	 */
	private static function safe_tag( $name ) {
		$name = strtolower( $name );
		return in_array( $name, self::KNOWN_TAGS, true ) ? $name : 'other';
	}

	/**
	 * An attribute name that is safe to return: a known attribute, the patterns
	 * data-*, aria-* and on* (for event handlers not in the list), else "other".
	 *
	 * @param string $name Name.
	 * @return string
	 */
	private static function safe_attribute( $name ) {
		$name = strtolower( $name );
		if ( in_array( $name, self::KNOWN_ATTRIBUTES, true ) ) {
			return $name;
		}
		foreach ( array( 'data-', 'aria-' ) as $prefix ) {
			if ( 0 === strpos( $name, $prefix ) && 1 === preg_match( self::NAME_RE, $name ) ) {
				return $prefix . '*';
			}
		}
		return 1 === preg_match( '/^on[a-z0-9]+$/D', $name ) ? 'on*' : 'other';
	}

	/**
	 * Byte offset of the first difference between two strings.
	 *
	 * @param string $a First.
	 * @param string $b Second.
	 * @return int
	 */
	private static function first_difference( $a, $b ) {
		$n = min( strlen( $a ), strlen( $b ) );
		$i = 0;
		while ( $i < $n ) {
			$len = min( 4096, $n - $i );
			if ( substr( $a, $i, $len ) === substr( $b, $i, $len ) ) {
				$i += $len;
				continue;
			}
			for ( $j = $i; $j < $i + $len; $j++ ) {
				if ( $a[ $j ] !== $b[ $j ] ) {
					return $j;
				}
			}
		}
		return min( $i, strlen( $a ) );
	}

	/**
	 * Name of the innermost block containing a byte offset, when it is a valid name.
	 *
	 * @param string   $value  Stored value.
	 * @param int|null $offset Byte offset.
	 * @return string|null
	 */
	private static function block_at( $value, $offset ) {
		if ( null === $offset || false === strpos( $value, '<!--' ) ) {
			return null;
		}
		$parsed = Kapp_MCP_Blocks::parse( $value );
		$best   = null;
		foreach ( $parsed['nodes'] as $node ) {
			if ( $node['start'] <= $offset && $offset < $node['end'] && ( null === $best || $node['start'] >= $best['start'] ) ) {
				$best = $node;
			}
		}
		$name = null !== $best ? (string) $best['name'] : '';
		if ( 1 !== preg_match( self::BLOCK_RE, $name ) ) {
			return null;
		}
		$known = in_array( $name, self::KNOWN_BLOCKS, true );
		if ( ! $known && class_exists( 'WP_Block_Type_Registry' ) ) {
			// Registered names come from site code, rather than arbitrary stored text.
			$known = WP_Block_Type_Registry::get_instance()->is_registered( $name );
		}
		return $known ? $name : null;
	}
}
