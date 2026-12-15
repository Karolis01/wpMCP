<?php
/**
 * Strict input validation shared by every tool.
 *
 * Supports the JSON Schema subset the tool registry uses: type (string,
 * integer, number, boolean, object, array, null, or a list of them), enum,
 * minimum/maximum, minLength/maxLength, pattern, items, maxItems,
 * properties/required/additionalProperties and maxProperties. A property
 * schema without "type" accepts any JSON value (bounded in depth).
 *
 * Booleans must be real JSON booleans and integers real JSON integers:
 * "true", 1, "1e1", 1.0 and arrays are rejected. Objects reject unknown
 * properties unless the schema sets additionalProperties.
 *
 * Limitation: request bodies are decoded with json_decode( ..., true ), so an
 * empty JSON object {} and an empty array [] are indistinguishable; both are
 * accepted wherever an object or an array is expected.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * @package KappMCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shared strict validator.
 */
class Kapp_MCP_Schema {

	const MAX_DEPTH = 16;

	/**
	 * Validate tool arguments against a tool's declared properties.
	 *
	 * @param array $args     Decoded arguments.
	 * @param array $props    Property schemas.
	 * @param array $required Required property names.
	 * @return true|WP_Error  WP_Error code invalid_input, data field = offending field name.
	 */
	public static function validate_args( $args, array $props, array $required ) {
		$schema = array(
			'type'                 => 'object',
			'properties'           => $props,
			'required'             => $required,
			'additionalProperties' => false,
		);
		return self::check( $args, $schema, '', 0 );
	}

	/**
	 * Validate one value.
	 *
	 * @param mixed  $value  Value.
	 * @param array  $schema Schema.
	 * @param string $field  Field path for errors.
	 * @param int    $depth  Nesting depth.
	 * @return true|WP_Error invalid_input naming the field.
	 */
	public static function check( $value, array $schema, $field, $depth ) {
		if ( $depth > self::MAX_DEPTH ) {
			return self::fail( $field );
		}
		if ( isset( $schema['type'] ) ) {
			$types = (array) $schema['type'];
			$ok    = false;
			foreach ( $types as $type ) {
				if ( self::is_type( $value, $type ) ) {
					$ok = true;
					break;
				}
			}
			if ( ! $ok ) {
				return self::fail( $field );
			}
		}
		if ( isset( $schema['enum'] ) && ! in_array( $value, $schema['enum'], true ) ) {
			$fail = self::fail( $field );
			$data = (array) $fail->get_error_data();
			// Named, scalar-only allowed values (RC F-5); never the rejected value itself.
			$data['reason']  = 'value_not_allowed';
			$data['allowed'] = array_values( array_filter( (array) $schema['enum'], 'is_scalar' ) );
			return new WP_Error( 'invalid_input', $fail->get_error_message(), $data );
		}
		if ( is_string( $value ) ) {
			$len = function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
			if ( isset( $schema['minLength'] ) && $len < $schema['minLength'] ) {
				return self::fail( $field );
			}
			if ( isset( $schema['maxLength'] ) && $len > $schema['maxLength'] ) {
				return self::fail( $field );
			}
			if ( isset( $schema['pattern'] ) && ! preg_match( '/' . str_replace( '/', '\/', $schema['pattern'] ) . '/uD', $value ) ) {
				return self::fail( $field );
			}
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			if ( isset( $schema['minimum'] ) && $value < $schema['minimum'] ) {
				return self::fail( $field );
			}
			if ( isset( $schema['maximum'] ) && $value > $schema['maximum'] ) {
				return self::fail( $field );
			}
		}
		if ( is_array( $value ) ) {
			$list = self::is_list( $value );
			if ( isset( $schema['items'] ) && $list ) {
				if ( isset( $schema['maxItems'] ) && count( $value ) > $schema['maxItems'] ) {
					return self::fail( $field );
				}
				foreach ( $value as $i => $item ) {
					$r = self::check( $item, $schema['items'], self::join( $field, (string) $i ), $depth + 1 );
					if ( true !== $r ) {
						return $r;
					}
				}
			} elseif ( isset( $schema['properties'] ) || isset( $schema['additionalProperties'] ) ) {
				$r = self::check_object( $value, $schema, $field, $depth );
				if ( true !== $r ) {
					return $r;
				}
			} else {
				if ( isset( $schema['maxProperties'] ) && count( $value ) > $schema['maxProperties'] ) {
					return self::fail( $field );
				}
				// Free-form value: only bound its depth.
				foreach ( $value as $k => $item ) {
					if ( is_array( $item ) ) {
						$r = self::check( $item, array(), self::join( $field, (string) $k ), $depth + 1 );
						if ( true !== $r ) {
							return $r;
						}
					}
				}
			}
		}
		return true;
	}

	/**
	 * Validate an object value.
	 *
	 * @param array  $value  Value.
	 * @param array  $schema Schema.
	 * @param string $field  Field path for errors.
	 * @param int    $depth  Nesting depth.
	 * @return true|WP_Error
	 */
	private static function check_object( array $value, array $schema, $field, $depth ) {
		$props = isset( $schema['properties'] ) ? (array) $schema['properties'] : array();
		$extra = isset( $schema['additionalProperties'] ) ? $schema['additionalProperties'] : false;
		if ( isset( $schema['maxProperties'] ) && count( $value ) > $schema['maxProperties'] ) {
			return self::fail( $field );
		}
		foreach ( (array) ( $schema['required'] ?? array() ) as $req ) {
			if ( ! array_key_exists( $req, $value ) ) {
				return self::fail( self::join( $field, $req ) );
			}
		}
		foreach ( $value as $key => $item ) {
			$key = (string) $key;
			if ( isset( $props[ $key ] ) ) {
				$sub = $props[ $key ];
			} elseif ( is_array( $extra ) ) {
				$sub = $extra;
			} elseif ( true === $extra ) {
				$sub = array();
			} else {
				return self::fail( self::join( $field, $key ) );
			}
			$r = self::check( $item, $sub, self::join( $field, $key ), $depth + 1 );
			if ( true !== $r ) {
				return $r;
			}
		}
		return true;
	}

	/**
	 * Strict JSON type check.
	 *
	 * @param mixed  $value Value.
	 * @param string $type  JSON Schema type.
	 * @return bool
	 */
	private static function is_type( $value, $type ) {
		switch ( $type ) {
			case 'string':
				return is_string( $value );
			case 'integer':
				return is_int( $value );
			case 'number':
				return is_int( $value ) || is_float( $value );
			case 'boolean':
				return is_bool( $value );
			case 'null':
				return null === $value;
			case 'array':
				return is_array( $value ) && self::is_list( $value );
			case 'object':
				return is_array( $value ) && ( array() === $value || ! self::is_list( $value ) );
		}
		return false;
	}

	/**
	 * True for a PHP array with keys 0..n-1 in order (a JSON array).
	 *
	 * @param array $value Array.
	 * @return bool
	 */
	public static function is_list( array $value ) {
		$i = 0;
		foreach ( $value as $k => $unused ) {
			if ( $k !== $i ) {
				return false;
			}
			++$i;
		}
		return true;
	}

	/**
	 * Join a field path.
	 *
	 * @param string $field Parent path.
	 * @param string $key   Key.
	 * @return string
	 */
	private static function join( $field, $key ) {
		return '' === $field ? $key : $field . '.' . $key;
	}

	/**
	 * Field names are caller-supplied: keep them short and printable.
	 *
	 * @param string $field Field path.
	 * @return string
	 */
	public static function safe_field( $field ) {
		$field = preg_replace( '/[^A-Za-z0-9_.\-]/', '?', (string) $field );
		return strlen( $field ) > 80 ? substr( $field, 0, 80 ) . '…' : $field;
	}

	/**
	 * Build the invalid_input error.
	 *
	 * @param string $field Field path.
	 * @return WP_Error
	 */
	private static function fail( $field ) {
		$field = self::safe_field( $field );
		return new WP_Error( 'invalid_input', 'Invalid input: ' . ( '' === $field ? 'arguments' : $field ) . '.', array( 'field' => '' === $field ? 'arguments' : $field ) );
	}
}
