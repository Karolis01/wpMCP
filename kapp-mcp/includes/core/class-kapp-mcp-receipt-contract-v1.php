<?php
/**
 * Stateless receipt contract, explicitly loaded without plugin registration.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * @package Kapp_MCP
 */

/** Validates supplied facts and calculates finite JSON budgets without authority. */
final class Kapp_MCP_Receipt_Contract_V1 {
	private const CAP = 16777216;

	/**
	 * Return a fixed safe input error.
	 *
	 * @return WP_Error
	 */
	private static function error() {
		return new WP_Error( 'invalid_input', 'Invalid receipt contract value.' );
	}

	/**
	 * Refuse an invalid contract condition.
	 *
	 * @param bool $condition Required condition.
	 *
	 * @throws InvalidArgumentException If the condition is false.
	 * @return void
	 */
	private static function need( $condition ) {
		if ( ! $condition ) {
			throw new InvalidArgumentException( 'Invalid receipt contract value.' );
		}
	}

	/**
	 * Check bounded sequential PHP list shape.
	 *
	 * @param mixed $value     Candidate list.
	 *
	 * @return bool
	 */
	private static function is_list( $value ) {
		return is_array( $value ) && count( $value ) <= 4096 && ( array() === $value || array_keys( $value ) === range( 0, count( $value ) - 1 ) );
	}

	/**
	 * Bound traversal before encoding; array cycles stop at the depth limit.
	 *
	 * @param mixed            $value     Candidate graph.
	 * @param int              $depth     Current depth.
	 * @param int              $nodes     Visited node count, updated by reference.
	 * @param int              $bytes     String byte count, updated by reference.
	 * @param SplObjectStorage $active    Objects on the active path.
	 * @param bool             $schema    Whether schema associative arrays are allowed.
	 *
	 * @return void
	 */
	private static function walk( $value, $depth, &$nodes, &$bytes, $active, $schema = false ) {
		self::need( $depth <= 32 && ++$nodes <= 4096 );
		if ( is_string( $value ) ) {
			$bytes += strlen( $value );
			self::need( $bytes <= self::CAP && 1 === preg_match( '//u', $value ) );
		} elseif ( is_object( $value ) || is_array( $value ) ) {
			if ( is_object( $value ) ) {
				self::need( 'stdClass' === get_class( $value ) && ! $active->contains( $value ) );
				$active->attach( $value );
				$items = get_object_vars( $value );
			} else {
				self::need( $schema || self::is_list( $value ) );
				$items = $value;
			}
			self::need( count( $items ) <= 4096 );
			foreach ( $items as $key => $child ) {
				if ( is_object( $value ) || ! self::is_list( $value ) ) {
					self::need( is_string( $key ) && ! is_numeric( $key ) );
					self::walk( $key, $depth + 1, $nodes, $bytes, $active, $schema );
				}
				self::walk( $child, $depth + 1, $nodes, $bytes, $active, $schema );
			}
			if ( is_object( $value ) ) {
				$active->detach( $value );
			}
		} else {
			self::need( null === $value || is_bool( $value ) || is_int( $value ) );
		}
	}

	/**
	 * Validate graph shape and traversal bounds.
	 *
	 * @param mixed $value     Candidate graph.
	 * @param bool  $schema    Allow schema associative arrays.
	 *
	 * @return void
	 */
	private static function checked_graph( $value, $schema = false ) {
		$nodes = 0;
		$bytes = 0;
		self::walk( $value, 0, $nodes, $bytes, new SplObjectStorage(), $schema );
	}

	/**
	 * Encode checked data with strict native semantics.
	 *
	 * @param mixed $value     Checked JSON value.
	 *
	 * @return string
	 */
	private static function json( $value ) {
		// Native strict encoding is required: wp_json_encode depends on WP and may retry/sanitize invalid data.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Dependency-free strict encoding; no repair or substitution.
		return json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR, 64 );
	}

	/**
	 * Return immutable JSON bytes without caller references.
	 *
	 * @param mixed $value     Candidate JSON value.
	 *
	 * @return array|WP_Error
	 */
	public static function encode_strict( $value ) {
		try {
			self::checked_graph( $value );
			$json = self::json( $value );
			self::need( strlen( $json ) <= self::CAP );
			return array(
				'json'  => $json,
				'bytes' => strlen( $json ),
			);
		} catch ( Throwable $e ) {
			return self::error();
		}
	}

	/**
	 * Check exact required and optional schema keys.
	 *
	 * @param array $value     Candidate mapping.
	 * @param array $required  Required keys.
	 * @param array $optional  Optional keys.
	 *
	 * @return void
	 */
	private static function keys( $value, $required, $optional = array() ) {
		self::need( is_array( $value ) );
		self::need( ! array_diff( $required, array_keys( $value ) ) && ! array_diff( array_keys( $value ), array_merge( $required, $optional ) ) );
	}

	/**
	 * Add bounded nonnegative byte counts.
	 *
	 * @param int $a         First count.
	 * @param int $b         Second count.
	 *
	 * @return int
	 */
	private static function add( $a, $b ) {
		self::need( is_int( $a ) && is_int( $b ) && $a >= 0 && $b >= 0 && $b <= self::CAP - $a );
		return $a + $b;
	}

	/**
	 * Multiply bounded nonnegative byte counts.
	 *
	 * @param int $a         First count.
	 * @param int $b         Second count.
	 *
	 * @return int
	 */
	private static function multiply( $a, $b ) {
		self::need( $a >= 0 && $b >= 0 && ( 0 === $a || $b <= intdiv( self::CAP, $a ) ) );
		return $a * $b;
	}

	/**
	 * Calculate a finite schema maximum with checked arithmetic.
	 *
	 * @param array $s         Schema descriptor.
	 * @param int   $depth     Current schema depth.
	 * @param int   $nodes     Visited schema count, updated by reference.
	 *
	 * @return int
	 */
	private static function size( $s, $depth, &$nodes ) {
		self::need( $depth <= 24 && ++$nodes <= 2048 && is_array( $s ) && isset( $s['type'] ) && is_string( $s['type'] ) );
		$type = $s['type'];
		if ( 'literal' === $type ) {
			self::keys( $s, array( 'type', 'value' ) );
			$r = self::encode_strict( $s['value'] );
			self::need( is_array( $r ) );
			return $r['bytes'];
		}
		if ( 'null' === $type || 'bool' === $type ) {
			self::keys( $s, array( 'type' ) );
			return 'null' === $type ? 4 : 5;
		}
		if ( 'int' === $type ) {
			self::keys( $s, array( 'type', 'min', 'max' ) );
			self::need( is_int( $s['min'] ) && is_int( $s['max'] ) && $s['min'] <= $s['max'] );
			return max( strlen( (string) $s['min'] ), strlen( (string) $s['max'] ) );
		}
		if ( 'string' === $type ) {
			self::keys( $s, array( 'type' ), array( 'max_bytes', 'max_encoded_bytes' ) );
			self::need( array_key_exists( 'max_bytes', $s ) xor array_key_exists( 'max_encoded_bytes', $s ) );
			$encoded = array_key_exists( 'max_encoded_bytes', $s );
			$n       = $encoded ? $s['max_encoded_bytes'] : $s['max_bytes'];
			self::need( is_int( $n ) && $n >= ( $encoded ? 2 : 0 ) && $n <= self::CAP );
			return $encoded ? $n : self::add( 2, self::multiply( 6, $n ) );
		}
		if ( 'union' === $type ) {
			self::keys( $s, array( 'type', 'variants' ) );
			self::need( self::is_list( $s['variants'] ) && count( $s['variants'] ) >= 1 && count( $s['variants'] ) <= 64 );
			$max = 0;
			foreach ( $s['variants'] as $variant ) {
				$max = max( $max, self::size( $variant, $depth + 1, $nodes ) );
			}
			return $max;
		}
		if ( 'list' === $type ) {
			self::keys( $s, array( 'type', 'max_items', 'item' ) );
			$n = $s['max_items'];
			self::need( is_int( $n ) && $n >= 0 && $n <= 4096 );
			$item = self::size( $s['item'], $depth + 1, $nodes );
			return self::add( self::add( 2, self::multiply( $n, $item ) ), max( 0, $n - 1 ) );
		}
		self::need( 'object' === $type );
		self::keys( $s, array( 'type', 'properties', 'required', 'additionalProperties' ) );
		self::need( false === $s['additionalProperties'] && is_array( $s['properties'] ) && self::is_list( $s['required'] ) );
		$props = $s['properties'];
		self::need( count( $props ) <= 256 );
		foreach ( $s['required'] as $key ) {
			self::need( is_string( $key ) && array_key_exists( $key, $props ) );
		}
		self::need( count( array_unique( $s['required'] ) ) === count( $s['required'] ) );
		$size = 2;
		foreach ( $props as $key => $child ) {
			self::need( is_string( $key ) && ! is_numeric( $key ) );
			$size = self::add( $size, self::add( strlen( self::json( $key ) ) + 1, self::size( $child, $depth + 1, $nodes ) ) );
		}
		return self::add( $size, max( 0, count( $props ) - 1 ) );
	}

	/**
	 * Calculate the maximum encoded bytes of a finite schema.
	 *
	 * @param array $schema    Complete finite descriptor.
	 *
	 * @return array|WP_Error
	 */
	public static function budget( $schema ) {
		try {
			self::checked_graph( $schema, true );
			$nodes = 0;
			return array( 'maximum_bytes' => self::size( $schema, 0, $nodes ) );
		} catch ( Throwable $e ) {
			return self::error();
		}
	}

	/**
	 * Compare all seven complete branch budgets against a limit.
	 *
	 * @param array $branches  Seven mandatory envelope schemas.
	 * @param int   $limit     Declared result byte limit.
	 *
	 * @return array|WP_Error
	 */
	public static function admit( $branches, $limit ) {
		try {
			self::need( is_int( $limit ) && $limit >= 2048 && $limit <= self::CAP );
			self::keys( $branches, array( 'verified', 'no_op', 'failed', 'partial_failure', 'unknown', 'applied_storage_failure', 'compensated' ) );
			$max = 0;
			foreach ( $branches as $schema ) {
				$r = self::budget( $schema );
				self::need( is_array( $r ) );
				$max = max( $max, $r['maximum_bytes'] );
			}
			return array(
				'maximum_required_bytes' => $max,
				'fits'                   => $max <= $limit,
			);
		} catch ( Throwable $e ) {
			return self::error();
		}
	}

	/**
	 * Check an exact stdClass property mapping.
	 *
	 * @param mixed $v         Candidate object.
	 * @param array $names     Required property names.
	 *
	 * @return void
	 */
	private static function object( $v, $names ) {
		self::need( is_object( $v ) && 'stdClass' === get_class( $v ) );
		self::keys( get_object_vars( $v ), $names );
	}

	/**
	 * Check bounded text; graph traversal checks UTF8.
	 *
	 * @param mixed $v         Candidate text.
	 * @param int   $max       Maximum raw bytes.
	 *
	 * @return void
	 */
	private static function text( $v, $max = 1024 ) {
		self::need( is_string( $v ) && strlen( $v ) <= $max );
	}

	/**
	 * Check a bounded list of texts without changing identifiers or order.
	 *
	 * @param mixed $v         Candidate text list.
	 *
	 * @return void
	 */
	private static function texts( $v ) {
		self::need( self::is_list( $v ) && count( $v ) <= 64 );
		foreach ( $v as $text ) {
			self::text( $text );
		}
	}

	/**
	 * Check an exact lowercase hexadecimal identifier.
	 *
	 * @param mixed $v         Candidate identifier.
	 * @param int   $length    Required byte length.
	 *
	 * @return bool
	 */
	private static function hex( $v, $length ) {
		return is_string( $v ) && 1 === preg_match( '/^[a-f0-9]{' . $length . '}$/D', $v );
	}

	/**
	 * Check canonical decimal uint64 text without numeric coercion.
	 *
	 * @param mixed $v         Candidate identifier.
	 *
	 * @return bool
	 */
	private static function id( $v ) {
		return is_string( $v ) && 1 === preg_match( '/^[1-9][0-9]{0,19}$/D', $v ) && ( strlen( $v ) < 20 || strcmp( $v, '18446744073709551615' ) <= 0 );
	}

	/**
	 * Validate supplied observations without proving WordPress state.
	 *
	 * @param mixed $value     Complete receipt envelope.
	 *
	 * @return array|WP_Error
	 */
	public static function validate_receipt( $value ) {
		try {
			self::checked_graph( $value );
			self::object( $value, array( 'isError', 'receipt', 'error', 'result_withheld' ) );
			$r = $value->receipt;
			self::object( $r, array( 'schema_version', 'operation_id', 'status', 'outcome', 'target', 'before_revision', 'after_revision', 'changed_fields', 'warnings', 'undo_available', 'undo_scope', 'verification', 'recovery', 'cache', 'extensions' ) );
			self::need( 1 === $r->schema_version && self::hex( $r->operation_id, 32 ) );
			$matrix = array(
				'verified'        => 'applied',
				'no_op'           => 'unchanged',
				'failed'          => 'not_applied',
				'partial_failure' => 'partial',
				'compensated'     => 'compensated',
			);
			self::need( is_string( $r->status ) && is_string( $r->outcome ) );
			self::need( 'recovery_required' === $r->status ? in_array( $r->outcome, array( 'unknown', 'applied' ), true ) : ( isset( $matrix[ $r->status ] ) && $matrix[ $r->status ] === $r->outcome ) );
			$success = in_array( $r->status, array( 'verified', 'no_op' ), true );
			self::need( ( ! $success ) === $value->{'isError'} );
			if ( $success ) {
				self::need( null === $value->error );
			} else {
				self::object( $value->error, array( 'code', 'message' ) );
				$code = array(
					'failed'            => 'write_failed',
					'partial_failure'   => 'partial_failure',
					'recovery_required' => 'recovery_required',
					'compensated'       => 'write_failed',
				)[ $r->status ];
				self::need( $code === $value->error->code && 'Inspect state before retry.' === $value->error->message );
			}
			if ( null !== $value->result_withheld ) {
				self::object( $value->result_withheld, array( 'reason', 'limit' ) );
				self::need( 'optional_result_omitted' === $value->result_withheld->reason && is_int( $value->result_withheld->limit ) && $value->result_withheld->limit >= 2048 && $value->result_withheld->limit <= self::CAP );
			}
			self::object( $r->target, array( 'kind', 'id', 'creation_operation_id' ) );
			self::need( in_array( $r->target->kind, array( 'post', 'option', 'meta', 'media', 'product', 'theme', 'snapshot' ), true ) );
			self::need( ( null === $r->target->id && self::hex( $r->target->creation_operation_id, 32 ) ) || ( self::id( $r->target->id ) && ( null === $r->target->creation_operation_id || self::hex( $r->target->creation_operation_id, 32 ) ) ) );
			foreach ( array( $r->before_revision, $r->after_revision ) as $rev ) {
				self::need( null === $rev || self::hex( $rev, 64 ) );
			}
			self::texts( $r->changed_fields );
			self::need( is_bool( $r->undo_available ) );
			self::object( $r->undo_scope, array( 'fields', 'limitations', 'conflicts', 'external_effects' ) );
			foreach ( get_object_vars( $r->undo_scope ) as $list ) {
				self::texts( $list );
			}
			self::object( $r->verification, array( 'status', 'fields', 'before_revision', 'after_revision' ) );
			$v = $r->verification;
			self::need( in_array( $v->status, array( 'passed', 'failed', 'not_run', 'unknown' ), true ) && $v->before_revision === $r->before_revision && $v->after_revision === $r->after_revision );
			self::texts( $v->fields );
			if ( $success || 'compensated' === $r->status || 'applied' === $r->outcome ) {
				self::need( 'passed' === $v->status && null !== $r->after_revision && null !== $r->target->id );
			}
			if ( 'no_op' === $r->status || 'failed' === $r->status ) {
				self::need( array() === $r->changed_fields && $r->before_revision === $r->after_revision );
			}
			if ( 'failed' === $r->status ) {
				self::need( 'passed' === $v->status );
			}
			if ( 'unknown' === $r->outcome ) {
				self::need( 'unknown' === $v->status && false === $r->undo_available );
			}
			if ( 'partial' === $r->outcome ) {
				self::need( 'failed' === $v->status && count( $r->changed_fields ) > 0 && false === $r->undo_available );
			}
			self::need( ! $r->undo_available || count( $r->undo_scope->fields ) > 0 );
			self::need( $r->undo_available || count( $r->undo_scope->limitations ) > 0 );
			if ( 'verified' === $r->status ) {
				self::need( count( $r->changed_fields ) > 0 && $r->before_revision !== $r->after_revision );
			}
			if ( 'compensated' === $r->status ) {
				self::need( $r->before_revision === $r->after_revision );
			}
			self::object( $r->recovery, array( 'snapshot_id', 'template_snapshot_id', 'post_snapshot_id', 'undo_this_restore', 'created_id', 'meta_not_written', 'failed_fields', 'instructions' ) );
			foreach ( array( 'snapshot_id', 'template_snapshot_id', 'post_snapshot_id', 'undo_this_restore', 'created_id' ) as $key ) {
				self::need( null === $r->recovery->$key || self::id( $r->recovery->$key ) );
			}
			self::need( null === $r->target->creation_operation_id || ( $r->target->creation_operation_id === $r->operation_id && null === $r->before_revision ) );
			self::need( null === $r->target->creation_operation_id || null === $r->target->id || $r->recovery->created_id === $r->target->id );
			self::texts( $r->recovery->meta_not_written );
			self::need( ! $success || ( array() === $r->recovery->meta_not_written && array() === $r->recovery->failed_fields ) );
			self::texts( $r->recovery->failed_fields );
			self::texts( $r->recovery->instructions );
			self::need( $success || count( $r->recovery->instructions ) > 0 );
			self::need( null === $r->recovery->created_id || ( null !== $r->target->creation_operation_id && $r->recovery->created_id === $r->target->id ) );
			self::object( $r->cache, array( 'status', 'scope' ) );
			self::need( in_array( $r->cache->status, array( 'passed', 'failed', 'not_run', 'unknown' ), true ) );
			self::texts( $r->cache->scope );
			self::need( self::is_list( $r->warnings ) && count( $r->warnings ) <= 64 );
			foreach ( $r->warnings as $warning ) {
				self::object( $warning, array( 'code', 'message', 'data' ) );
				self::text( $warning->code, 64 );
				self::text( $warning->message );
				self::texts( $warning->data );
			}
			self::need( 'failed' !== $r->cache->status || count( $r->warnings ) > 0 );
			self::need( is_object( $r->extensions ) && 'stdClass' === get_class( $r->extensions ) );
			foreach ( get_object_vars( $r->extensions ) as $namespace => $extension ) {
				self::need( 'kapp.inline.v1' === $namespace );
				self::object( $extension, array( 'schema_version', 'tokens' ) );
				self::need( 1 === $extension->schema_version && self::is_list( $extension->tokens ) && count( $extension->tokens ) <= 64 );
				$names = array();
				foreach ( $extension->tokens as $token ) {
					self::object( $token, array( 'name', 'value' ) );
					self::text( $token->name, 128 );
					self::need( '' !== $token->name && ! in_array( $token->name, $names, true ) );
					$names[] = $token->name;
					self::text( $token->value, self::CAP );
				}
			}
			return self::encode_strict( $value );
		} catch ( Throwable $e ) {
			return self::error();
		}
	}
}
