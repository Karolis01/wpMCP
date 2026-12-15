<?php
/**
 * Block markup parser that keeps byte offsets, so we can validate Divi 5
 * content and edit one block by splicing text. Nothing outside the edited
 * block is re-serialized, so Divi's attribute JSON stays exactly as it was.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

defined( 'ABSPATH' ) || exit;

class Kapp_MCP_Blocks {

	// Same token pattern WordPress core's block parser uses.
	const TOKEN = '/<!--\s+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)\s+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?(?P<void>\/)?-->/s';

	/**
	 * @return array{nodes: array, top: int[], errors: string[], warnings: string[]}
	 */
	public static function parse( $content ) {
		$content = (string) $content;
		$nodes   = array();
		$top     = array();
		$stack   = array();
		$errors  = array();
		$warn    = array();

		preg_match_all( self::TOKEN, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		// v0.2 S10: newline offsets once, then a binary search per lookup (was O(n) per token).
		$newlines = self::newline_offsets( $content );

		$token_starts = array();
		foreach ( $matches as $m ) {
			$full  = $m[0][0];
			$start = $m[0][1];
			$end   = $start + strlen( $full );
			$name  = self::group( $m, 'namespace' );
			$name  = ( '' === $name ? 'core/' : $name ) . self::group( $m, 'name' );
			$line  = self::line( $newlines, $start );

			$token_starts[ $start ] = true;
			$is_closer              = '/' === self::group( $m, 'closer' );
			$is_void                = '/' === self::group( $m, 'void' );

			if ( $is_closer && $is_void ) {
				$errors[] = "Line $line: \"$name\" closer cannot also be self-closing.";
				continue;
			}

			if ( ! $is_closer ) {
				$attrs_raw = self::group( $m, 'attrs' );
				$attrs     = array();
				if ( '' !== $attrs_raw ) {
					$attrs = json_decode( $attrs_raw, true );
					if ( JSON_ERROR_NONE !== json_last_error() ) {
						$errors[] = "Line $line: invalid JSON attributes on \"$name\" (" . json_last_error_msg() . ').';
						$attrs    = array();
					}
				}
				$parent = $stack ? $stack[ count( $stack ) - 1 ] : -1;
				$idx    = count( $nodes );
				$nodes[] = array(
					'name'        => $name,
					'attrs'       => is_array( $attrs ) ? $attrs : array(),
					'start'       => $start,
					'open_end'    => $end,
					'close_start' => $end,
					'end'         => $end,
					'void'        => $is_void,
					'closed'      => $is_void,
					'line'        => $line,
					'parent'      => $parent,
					'children'    => array(),
				);
				if ( $parent >= 0 ) {
					$nodes[ $parent ]['children'][] = $idx;
				} else {
					$top[] = $idx;
				}
				if ( ! $is_void ) {
					$stack[] = $idx;
				}
				continue;
			}

			// Closer.
			$pos = null;
			for ( $i = count( $stack ) - 1; $i >= 0; $i-- ) {
				if ( $nodes[ $stack[ $i ] ]['name'] === $name ) {
					$pos = $i;
					break;
				}
			}
			if ( null === $pos ) {
				$errors[] = "Line $line: closing \"$name\" has no matching opening comment.";
				continue;
			}
			while ( count( $stack ) - 1 > $pos ) {
				$unclosed = array_pop( $stack );
				$errors[] = 'Line ' . $nodes[ $unclosed ]['line'] . ': "' . $nodes[ $unclosed ]['name'] . "\" is not closed before \"$name\" closes on line $line.";
			}
			$open                          = array_pop( $stack );
			$nodes[ $open ]['close_start'] = $start;
			$nodes[ $open ]['end']         = $end;
			$nodes[ $open ]['closed']      = true;
		}

		foreach ( $stack as $unclosed ) {
			$errors[] = 'Line ' . $nodes[ $unclosed ]['line'] . ': "' . $nodes[ $unclosed ]['name'] . '" is never closed.';
		}

		// Block-looking comments the tokenizer could not read (typos, broken JSON braces...).
		preg_match_all( '/<!--\s*\/?wp:/', $content, $loose, PREG_OFFSET_CAPTURE );
		foreach ( $loose[0] as $l ) {
			if ( ! isset( $token_starts[ $l[1] ] ) ) {
				$errors[] = 'Line ' . self::line( $newlines, $l[1] ) . ': malformed block comment near "' . self::excerpt( substr( $content, $l[1], 80 ) ) . '".';
			}
		}

		$warn = self::divi_warnings( $content, $nodes, $top, $newlines );

		return array(
			'nodes'    => $nodes,
			'top'      => $top,
			'errors'   => $errors,
			'warnings' => $warn,
		);
	}

	/**
	 * Soft structure checks. Warnings only: Divi has more nesting options than we hard-code.
	 *
	 * @param string $content  Content.
	 * @param array  $nodes    Parsed nodes.
	 * @param int[]  $top      Top-level node indexes.
	 * @param int[]  $newlines Newline offsets from newline_offsets().
	 * @return string[]
	 */
	private static function divi_warnings( $content, $nodes, $top, array $newlines ) {
		$warn     = array();
		$has_divi = false;
		foreach ( $nodes as $n ) {
			if ( 0 === strpos( $n['name'], 'divi/' ) ) {
				$has_divi = true;
				break;
			}
		}
		if ( ! $has_divi ) {
			return $warn;
		}

		foreach ( $top as $i ) {
			if ( 'divi/placeholder' !== $nodes[ $i ]['name'] && 0 === strpos( $nodes[ $i ]['name'], 'divi/' ) ) {
				$warn[] = 'Line ' . $nodes[ $i ]['line'] . ': top-level "' . $nodes[ $i ]['name'] . '" is outside divi/placeholder (Divi 5 pages normally wrap everything in one divi/placeholder).';
				break;
			}
		}

		foreach ( $nodes as $n ) {
			$parent = $n['parent'] >= 0 ? $nodes[ $n['parent'] ]['name'] : '(top level)';
			if ( 'divi/row' === $n['name'] && ! in_array( $parent, array( 'divi/section', 'divi/column' ), true ) ) {
				$warn[] = 'Line ' . $n['line'] . ": divi/row inside $parent (expected divi/section).";
			}
			if ( 'divi/column' === $n['name'] && ! in_array( $parent, array( 'divi/row', 'divi/row-inner' ), true ) ) {
				$warn[] = 'Line ' . $n['line'] . ": divi/column inside $parent (expected divi/row).";
			}
		}

		// Stray text between top-level blocks gets shown as raw HTML.
		$cursor = 0;
		foreach ( $top as $i ) {
			$gap = substr( $content, $cursor, $nodes[ $i ]['start'] - $cursor );
			if ( '' !== trim( $gap ) ) {
				$warn[] = 'Line ' . self::line( $newlines, $cursor ) . ': text outside any block: "' . self::excerpt( $gap ) . '".';
			}
			$cursor = $nodes[ $i ]['end'];
		}
		if ( '' !== trim( (string) substr( $content, $cursor ) ) ) {
			$warn[] = 'Text after the last block: "' . self::excerpt( substr( $content, $cursor ) ) . '".';
		}

		return array_slice( $warn, 0, 30 );
	}

	/** Resolve "0.2.1" (top-level index, then child indexes) to a node index. */
	public static function resolve( $parsed, $path ) {
		$parts = '' === trim( (string) $path ) ? array() : explode( '.', trim( (string) $path ) );
		if ( ! $parts ) {
			return new WP_Error( 'invalid_input', 'Empty block path.', array( 'field' => 'path' ) );
		}
		$list = $parsed['top'];
		$idx  = null;
		foreach ( $parts as $p ) {
			if ( ! ctype_digit( $p ) || ! isset( $list[ (int) $p ] ) ) {
				return new WP_Error( 'not_found', "No block at path $path. Use divi_outline to get valid paths.", array( 'field' => 'path' ) );
			}
			$idx  = $list[ (int) $p ];
			$list = $parsed['nodes'][ $idx ]['children'];
		}
		return $idx;
	}

	/** Compact text outline: one line per block, "path name [label]". */
	public static function outline( $parsed, $max_depth = 20 ) {
		$lines = array();
		$walk  = function ( $list, $prefix, $depth ) use ( &$walk, &$lines, $parsed, $max_depth ) {
			foreach ( $list as $i => $idx ) {
				$n     = $parsed['nodes'][ $idx ];
				$path  = '' === $prefix ? (string) $i : $prefix . '.' . $i;
				$label = self::label( $n['attrs'] );
				$extra = $n['children'] && $depth >= $max_depth ? ' (+' . count( $n['children'] ) . ' children)' : '';
				$lines[] = str_repeat( '  ', $depth ) . $path . ' ' . $n['name'] . ( '' !== $label ? ' — ' . $label : '' ) . $extra;
				if ( $depth < $max_depth ) {
					$walk( $n['children'], $path, $depth + 1 );
				}
			}
		};
		$walk( $parsed['top'], '', 0 );
		return implode( "\n", $lines );
	}

	/** Best short human label for a block: admin label, else first text-like value. */
	public static function label( $attrs ) {
		$flat = array();
		self::flatten( $attrs, '', $flat );
		foreach ( $flat as $path => $value ) {
			if ( false !== stripos( $path, 'adminLabel' ) ) {
				return self::excerpt( $value, 50 );
			}
		}
		foreach ( $flat as $path => $value ) {
			if ( preg_match( '/innerContent|title|heading|text|label|button|name|src|url/i', $path ) && '' !== trim( wp_strip_all_tags( $value ) ) ) {
				return self::excerpt( $value, 50 );
			}
		}
		return '';
	}

	private static function flatten( $value, $prefix, &$out, $depth = 0 ) {
		if ( $depth > 12 || count( $out ) > 200 ) {
			return;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $v ) {
				self::flatten( $v, $prefix . '.' . $k, $out, $depth + 1 );
			}
		} elseif ( is_string( $value ) && '' !== $value ) {
			$out[ $prefix ] = $value;
		}
	}

	public static function excerpt( $text, $len = 60 ) {
		$text = trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( (string) $text ) ) ) );
		return mb_strlen( $text ) > $len ? mb_substr( $text, 0, $len - 1 ) . '…' : $text;
	}

	private static function group( $m, $key ) {
		return isset( $m[ $key ] ) && -1 !== $m[ $key ][1] ? $m[ $key ][0] : '';
	}

	/**
	 * Byte offsets of every newline, ascending.
	 *
	 * @param string $content Content.
	 * @return int[]
	 */
	private static function newline_offsets( $content ) {
		$out = array();
		$pos = strpos( $content, "\n" );
		while ( false !== $pos ) {
			$out[] = $pos;
			$pos   = strpos( $content, "\n", $pos + 1 );
		}
		return $out;
	}

	/**
	 * 1-based line number of a byte offset (number of newlines before it, plus one).
	 *
	 * @param int[] $newlines Newline offsets from newline_offsets().
	 * @param int   $offset   Byte offset.
	 * @return int
	 */
	private static function line( array $newlines, $offset ) {
		$lo = 0;
		$hi = count( $newlines );
		while ( $lo < $hi ) {
			$mid = ( $lo + $hi ) >> 1;
			if ( $newlines[ $mid ] < $offset ) {
				$lo = $mid + 1;
			} else {
				$hi = $mid;
			}
		}
		return $lo + 1;
	}
}
