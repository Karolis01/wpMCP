<?php
/**
 * Closed scope set v1 and its canonical parser.
 *
 * Pure functions, no WordPress calls, no storage. Unknown always means deny:
 * any unknown, malformed or non-canonical token invalidates the whole set.
 * Not wired to any request path in B1.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * @package Kapp_MCP
 */

defined( 'ABSPATH' ) || exit;

/** Closed scope set v1. */
class Kapp_MCP_Scopes {
	/** Scope set version stored in `scope_version`; anything else is invalid. */
	const VERSION = 1;
	/** Migration-only scope; exclusive (never combined with another scope). */
	const LEGACY = 'admin:legacy-full';
	/** Column width of `scopes` in bytes. */
	const MAX_BYTES = 255;

	/**
	 * The closed set v1, in canonical (byte-sorted) order.
	 *
	 * @return string[]
	 */
	public static function all() {
		return array( 'admin:legacy-full', 'read:content', 'read:divi', 'read:shop', 'read:site' );
	}

	/**
	 * Canonicalise submitted tokens: dedupe, byte-sort, reject unknown tokens,
	 * empty sets, non-string tokens and legacy-full combined with anything.
	 *
	 * @param mixed $tokens Submitted tokens (must be a non-empty array of strings).
	 * @return string|null Canonical comma-separated set, or null (invalid).
	 */
	public static function canonicalize( $tokens ) {
		if ( ! is_array( $tokens ) || ! $tokens ) {
			return null;
		}
		$set = array();
		foreach ( $tokens as $t ) {
			if ( ! is_string( $t ) || ! in_array( $t, self::all(), true ) ) {
				return null;
			}
			$set[ $t ] = true;
		}
		$set = array_keys( $set );
		sort( $set, SORT_STRING );
		if ( in_array( self::LEGACY, $set, true ) && count( $set ) > 1 ) {
			return null;
		}
		$out = implode( ',', $set );
		return strlen( $out ) <= self::MAX_BYTES ? $out : null;
	}

	/**
	 * Parse a stored scopes value. Accepts only the exact canonical form.
	 *
	 * @param mixed $stored Stored column value.
	 * @return string[]|null Token list, or null (row invalid).
	 */
	public static function parse( $stored ) {
		if ( ! is_string( $stored ) || '' === $stored || strlen( $stored ) > self::MAX_BYTES ) {
			return null;
		}
		$tokens = explode( ',', $stored );
		return self::canonicalize( $tokens ) === $stored ? $tokens : null;
	}

	/**
	 * Does moving from $old to $proposed add authority? legacy-full is a superset of
	 * every set; otherwise any token in $proposed that is not in $old widens. Unknown
	 * or non-canonical input on either side counts as widening (stricter path).
	 *
	 * @param mixed $old      Stored canonical scopes before the change.
	 * @param mixed $proposed Canonical scopes after the change.
	 * @return bool
	 */
	public static function widens( $old, $proposed ) {
		$old_s = self::parse( $old );
		$new_s = self::parse( $proposed );
		if ( null === $old_s || null === $new_s ) {
			return true;
		}
		return ! in_array( self::LEGACY, $old_s, true ) && (bool) array_diff( $new_s, $old_s );
	}
}
