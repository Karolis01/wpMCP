<?php
/**
 * Fail-closed containment policy: stable errors, internal records,
 * option/meta key allowlists, the wp_rest read allowlist and outbound URL checks.
 *
 * Extension points (each can only ADD entries; the fixed deny rules below
 * always win, so no filter can expose KAPP internals or credential-shaped keys):
 *   kapp_mcp_option_allowlist   array of exact option names
 *   kapp_mcp_meta_allowlist     array of exact post meta keys
 *   kapp_mcp_rest_read_routes   array of route regexes (no delimiters), matched
 *                               case-insensitively against the whole path
 *   kapp_mcp_internal_post_types array of post types hidden from generic tools
 *   kapp_mcp_resolve_host       array of IP strings for a host (test seam; the
 *                               returned addresses are still checked)
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * @package KappMCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Containment policy shared by every tool.
 */
class Kapp_MCP_Policy {

	/** ADR 0001 stable error codes. */
	const CODES = array(
		'unauthenticated',
		'forbidden',
		'invalid_input',
		'unsupported_version',
		'not_found',
		'ambiguous_match',
		'stale_revision',
		'approval_required',
		'approval_expired',
		'snapshot_failed',
		'write_failed',
		'verification_failed',
		'partial_failure',
		'recovery_required',
		'rate_limited',
	);

	/** Non-sensitive site settings that option tools may read and write. */
	const OPTION_ALLOWLIST = array(
		// Core reading/general settings.
		'blogname',
		'blogdescription',
		'date_format',
		'time_format',
		'start_of_week',
		'timezone_string',
		'gmt_offset',
		'posts_per_page',
		'show_on_front',
		'page_on_front',
		'page_for_posts',
		'site_icon',
		// Divi theme options, global colors/variables and presets (names per Divi 4/5;
		// unverified against a real Divi install, see docs/MIGRATION-0.2.md).
		'et_divi',
		'et_global_data',
		'et_divi_builder_global_presets_d5',
		'et_divi_builder_global_presets_ng',
		// WooCommerce display settings.
		'woocommerce_currency',
		'woocommerce_currency_pos',
		'woocommerce_price_thousand_sep',
		'woocommerce_price_decimal_sep',
		'woocommerce_price_num_decimals',
		'woocommerce_weight_unit',
		'woocommerce_dimension_unit',
		'woocommerce_shop_page_id',
		'woocommerce_cart_page_id',
		'woocommerce_checkout_page_id',
		'woocommerce_myaccount_page_id',
		'woocommerce_terms_page_id',
	);

	/** Always denied, even if a filter adds them. */
	const OPTION_DENY = array(
		'siteurl',
		'home',
		'active_plugins',
		'active_sitewide_plugins',
		'recently_activated',
		'users_can_register',
		'default_role',
		'admin_email',
		'new_admin_email',
		'template',
		'stylesheet',
		'cron',
		'rewrite_rules',
		'uninstall_plugins',
		'upload_path',
		'upload_url_path',
		// v0.2 S1: the write policy and agent user are editable only on Settings → Guarded MCP.
		'kapp_mcp_write_policy',
		'kapp_mcp_agent_user',
		'kapp_mcp_audit_db_version',
	);

	/** Credential-shaped names (options, meta keys, nested option keys). */
	const SENSITIVE_RE = '/credential|secret|token|key|passw|pwd|salt|auth|nonce|private|session|license|user_roles|capabilit/i';

	/** Nested option keys hidden and protected in addition to SENSITIVE_RE (Divi head/body code injection fields). */
	const SENSITIVE_SUBKEY_RE = '/credential|secret|token|key|passw|pwd|salt|auth|nonce|private|session|license|integration/i';

	/** Option graph budget: most edges from the root to any value. */
	const OPTION_GRAPH_MAX_DEPTH = 32;

	/** Option graph budget: most values visited, root included. */
	const OPTION_GRAPH_MAX_NODES = 4096;

	/** KAPP internal names. */
	const INTERNAL_RE = '/^_?kapp/i';

	/** Post meta keys that meta tools may touch (Divi page settings, template, featured image, alt text). */
	const META_ALLOWLIST = array(
		'_wp_page_template',
		'_thumbnail_id',
		'_wp_attachment_image_alt',
		'_et_pb_use_builder',
		'_et_pb_page_layout',
		'_et_pb_side_nav',
		'_et_pb_post_hide_nav',
		'_et_pb_show_title',
		'_et_pb_show_page_creation',
		'_et_pb_built_for_post_type',
		'_et_builder_version',
		'_et_pb_custom_css',
		'_et_pb_content_area_background_color',
		'_et_pb_section_background_color',
		'_et_pb_light_text_color',
		'_et_pb_dark_text_color',
	);

	/** Allowlisted keys that hold raw CSS/JS/HTML: readable, never writable through MCP (v0.2 M-1). */
	const META_WRITE_DENY = array( '_et_pb_custom_css' );

	/** Read-only REST routes for wp_rest (regex bodies, anchored, case-insensitive). */
	const REST_READ_ROUTES = array(
		'/wp/v2/(posts|pages|media|blocks|categories|tags|menus|menu-items|navigation|templates|template-parts|comments)',
		'/wp/v2/(posts|pages|media|blocks|categories|tags|menus|menu-items|navigation|comments)/\d+',
		'/wp/v2/(posts|pages)/\d+/revisions',
		'/wp/v2/(templates|template-parts)/[A-Za-z0-9_\-]+//[A-Za-z0-9_\-]+',
		'/wp/v2/(types|taxonomies|statuses|menu-locations)',
		'/wp/v2/(types|taxonomies|statuses|menu-locations)/[a-z0-9_\-]+',
		'/wc/v3/products',
		'/wc/v3/products/\d+',
		'/wc/v3/products/\d+/variations',
		'/wc/v3/products/\d+/variations/\d+',
		'/wc/v3/products/(categories|tags|attributes)',
		'/wc/v3/products/(categories|tags|attributes)/\d+',
		'/wc/v3/products/attributes/\d+/terms',
		'/wc/v3/products/attributes/\d+/terms/\d+',
	);

	/** Route prefixes that stay denied whatever the allowlist says. */
	const REST_DENY_RE = '#^/(kapp-mcp|wp/v2/(users|plugins|themes|settings|application-passwords|block-directory|widget-types|widgets|sidebars|global-styles|font-)|wc/v3/(customers|orders|refunds|coupons|settings|payment_gateways|system_status|webhooks|reports|data)|wp-site-health|oembed/1.0/proxy|batch/)#i';

	// Errors.

	/**
	 * A stable, safe tool error.
	 *
	 * @param string     $code    ADR 0001 error code.
	 * @param string     $message Short safe message.
	 * @param array|null $data    Safe extra values (field, status...).
	 * @return WP_Error
	 */
	public static function error( $code, $message, $data = null ) {
		return new WP_Error( $code, $message, $data );
	}

	// Internal records (C7).

	/**
	 * Post types hidden from generic tools.
	 *
	 * @return string[]
	 */
	public static function internal_post_types() {
		$types = array( Kapp_MCP_Snapshots::CPT );
		$extra = apply_filters( 'kapp_mcp_internal_post_types', array() );
		return array_values( array_unique( array_merge( $types, is_array( $extra ) ? $extra : array() ) ) );
	}

	/**
	 * Whether a post type is an internal record type.
	 *
	 * @param string $type Post type.
	 * @return bool
	 */
	public static function is_internal_type( $type ) {
		$type = (string) $type;
		return in_array( $type, self::internal_post_types(), true ) || 1 === preg_match( '/^kapp_/i', $type );
	}

	/**
	 * Load a post for a generic tool. Internal records and post types outside the
	 * v0.2 allowlist (orders, coupons, privacy requests, changesets, ...) look
	 * exactly like missing posts. Reads of non-published posts need read_post.
	 * Read-only types (product) refuse writes: use the dedicated tool.
	 *
	 * @param int  $id    Post ID.
	 * @param bool $write Whether the caller will write to it.
	 * @return WP_Post|WP_Error
	 */
	public static function get_public_post( $id, $write = false ) {
		$p = get_post( (int) $id );
		if ( ! $p || self::is_internal_type( $p->post_type ) || ! Kapp_MCP_Guard::type_allowed( $p->post_type ) ) {
			return self::error( 'not_found', 'Post not found.' );
		}
		if ( $write ) {
			if ( ! Kapp_MCP_Guard::type_allowed( $p->post_type, true ) ) {
				return self::error( 'forbidden', 'Generic post tools cannot change this post type; products change only through wc_save_product.', array( 'post_type' => $p->post_type ) );
			}
		} elseif ( ! Kapp_MCP_Guard::can_read_post( $p ) ) {
			return self::error( 'not_found', 'Post not found.' );
		}
		return $p;
	}

	// Options (C5).

	/**
	 * Allowlisted option names (fixed list plus filter additions).
	 *
	 * @return string[]
	 */
	public static function option_allowlist() {
		$extra = apply_filters( 'kapp_mcp_option_allowlist', array() );
		return array_values( array_unique( array_merge( self::OPTION_ALLOWLIST, is_array( $extra ) ? array_filter( $extra, 'is_string' ) : array() ) ) );
	}

	/**
	 * Whether an option may be read or written.
	 *
	 * @param string $name Option name.
	 * @return bool
	 */
	public static function option_allowed( $name ) {
		$name = (string) $name;
		if ( '' === $name || in_array( strtolower( $name ), self::OPTION_DENY, true ) ) {
			return false;
		}
		if ( preg_match( self::INTERNAL_RE, $name ) || preg_match( self::SENSITIVE_RE, $name ) ) {
			return false;
		}
		return in_array( $name, self::option_allowlist(), true );
	}

	/**
	 * The same answer whether or not a denied option exists.
	 *
	 * @return WP_Error
	 */
	public static function option_denied_error() {
		return self::error( 'forbidden', 'This option is not on the allowlist.' );
	}

	/**
	 * True when a dot path walks through a hidden nested key.
	 *
	 * @param string $path Dot path.
	 * @return bool
	 */
	public static function path_sensitive( $path ) {
		foreach ( explode( '.', (string) $path ) as $seg ) {
			if ( preg_match( self::SENSITIVE_SUBKEY_RE, $seg ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Check a complete option graph before any redaction, merge, snapshot or write.
	 *
	 * Supported: null, bool, int, string, finite float, arrays and plain stdClass.
	 * Everything else (custom or internal classes, stdClass subclasses, incomplete
	 * classes, closures, resources, INF/NAN) is refused. Objects are inspected only
	 * after the exact stdClass check, with get_object_vars(); no magic method,
	 * reflection of private state or serialization is ever invoked. Object cycles
	 * are detected by identity on the current path. Array reference cycles are
	 * refused by the budgets: root depth is 0, at most OPTION_GRAPH_MAX_DEPTH edges
	 * and OPTION_GRAPH_MAX_NODES visited values (repeated non-cyclic objects count
	 * on each visit). The graph is never modified to inspect it.
	 *
	 * @param mixed $value Option graph.
	 * @return true|WP_Error True, or the fixed unsupported_shape error.
	 */
	public static function validate_option_graph( $value ) {
		$nodes = 0;
		$path  = new SplObjectStorage();
		if ( ! self::option_graph_supported( $value, 0, $nodes, $path ) ) {
			return self::unsupported_shape_error();
		}
		return true;
	}

	/**
	 * Bounded recursive check behind validate_option_graph().
	 *
	 * @param mixed            $value Value.
	 * @param int              $depth Edges from the root.
	 * @param int              $nodes Values visited so far.
	 * @param SplObjectStorage $path  Objects on the current path.
	 * @return bool
	 */
	private static function option_graph_supported( $value, $depth, &$nodes, $path ) {
		++$nodes;
		if ( $depth > self::OPTION_GRAPH_MAX_DEPTH || $nodes > self::OPTION_GRAPH_MAX_NODES ) {
			return false;
		}
		if ( is_object( $value ) ) {
			if ( ! self::is_plain_object( $value ) || $path->contains( $value ) ) {
				return false;
			}
			$path->attach( $value );
			foreach ( get_object_vars( $value ) as $child ) {
				if ( ! self::option_graph_supported( $child, $depth + 1, $nodes, $path ) ) {
					return false;
				}
			}
			$path->detach( $value );
			return true;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $child ) {
				if ( ! self::option_graph_supported( $child, $depth + 1, $nodes, $path ) ) {
					return false;
				}
			}
			return true;
		}
		return null === $value || is_bool( $value ) || is_int( $value ) || is_string( $value ) || ( is_float( $value ) && is_finite( $value ) );
	}

	/**
	 * True for an object whose class is exactly stdClass (not a subclass).
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function is_plain_object( $value ) {
		return is_object( $value ) && 'stdClass' === get_class( $value );
	}

	/**
	 * The fixed refusal for an unsupported option graph. It never names a class
	 * or echoes a value.
	 *
	 * @return WP_Error
	 */
	public static function unsupported_shape_error() {
		return self::error(
			'forbidden',
			'This option graph is unsupported; nothing was changed.',
			array(
				'field'  => 'value',
				'reason' => 'unsupported_shape',
			)
		);
	}

	/**
	 * Remove hidden nested keys from an option value before it is returned. The
	 * complete graph is validated first; the result is built from fresh containers
	 * so the source graph and any PHP references it holds are never written.
	 *
	 * @param mixed $value Option value.
	 * @return mixed|WP_Error Redacted copy, or unsupported_shape.
	 */
	public static function strip_sensitive( $value ) {
		$valid = self::validate_option_graph( $value );
		return is_wp_error( $valid ) ? $valid : self::strip_supported( $value );
	}

	/**
	 * Redact a graph that validate_option_graph() accepted.
	 *
	 * @param mixed $value Validated value.
	 * @return mixed
	 */
	private static function strip_supported( $value ) {
		if ( ! is_array( $value ) && ! is_object( $value ) ) {
			return $value;
		}
		$is_obj = is_object( $value );
		$out    = array();
		foreach ( ( $is_obj ? get_object_vars( $value ) : $value ) as $k => $v ) {
			if ( ( $is_obj || is_string( $k ) ) && preg_match( self::SENSITIVE_SUBKEY_RE, (string) $k ) ) {
				continue;
			}
			$out[ $k ] = self::strip_supported( $v );
		}
		return $is_obj ? (object) $out : $out;
	}

	/**
	 * True when a caller-supplied value contains a hidden nested key. Fails closed
	 * (true) for an unsupported graph.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	public static function contains_sensitive( $value ) {
		return is_wp_error( self::validate_option_graph( $value ) ) || self::supported_contains_sensitive( $value );
	}

	/**
	 * Hidden-key search over a graph that validate_option_graph() accepted.
	 *
	 * @param mixed $value Validated value.
	 * @return bool
	 */
	private static function supported_contains_sensitive( $value ) {
		$is_obj = is_object( $value );
		if ( ! $is_obj && ! is_array( $value ) ) {
			return false;
		}
		foreach ( ( $is_obj ? get_object_vars( $value ) : $value ) as $k => $v ) {
			if ( ( ( $is_obj || is_string( $k ) ) && preg_match( self::SENSITIVE_SUBKEY_RE, (string) $k ) ) || self::supported_contains_sensitive( $v ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Carry hidden nested keys of the stored value over into a full replacement.
	 * Both complete graphs are validated first. The result is built from fresh
	 * containers, so neither input (nor a PHP reference inside it) is written.
	 *
	 * @param mixed $old         Stored value.
	 * @param mixed $replacement New value.
	 * @return mixed|WP_Error Merged value, or unsupported_shape.
	 */
	public static function carry_sensitive( $old, $replacement ) {
		foreach ( array( $old, $replacement ) as $graph ) {
			$valid = self::validate_option_graph( $graph );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
		}
		return self::carry_supported( $old, $replacement );
	}

	/**
	 * Merge behind carry_sensitive() for validated graphs (arrays only, as in 0.2).
	 *
	 * @param mixed $old         Validated stored value.
	 * @param mixed $replacement Validated new value.
	 * @return mixed
	 */
	private static function carry_supported( $old, $replacement ) {
		if ( ! is_array( $old ) || ! is_array( $replacement ) ) {
			return $replacement;
		}
		$out = array();
		foreach ( $replacement as $k => $v ) {
			$out[ $k ] = $v;
		}
		foreach ( $old as $k => $v ) {
			if ( is_string( $k ) && preg_match( self::SENSITIVE_SUBKEY_RE, $k ) ) {
				$out[ $k ] = $v;
			} elseif ( array_key_exists( $k, $out ) ) {
				$out[ $k ] = self::carry_supported( $v, $out[ $k ] );
			}
		}
		return $out;
	}

	/**
	 * Convert a SQL LIKE pattern to an anchored, case-insensitive regex.
	 *
	 * @param string $pattern LIKE pattern.
	 * @return string
	 */
	public static function like_to_regex( $pattern ) {
		$out = '';
		$len = strlen( $pattern );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $pattern[ $i ];
			if ( '\\' === $c && $i + 1 < $len ) {
				$out .= preg_quote( $pattern[ ++$i ], '/' );
			} elseif ( '%' === $c ) {
				$out .= '.*';
			} elseif ( '_' === $c ) {
				$out .= '.';
			} else {
				$out .= preg_quote( $c, '/' );
			}
		}
		return '/^' . $out . '$/is';
	}

	// Post meta (C6).

	/**
	 * Allowlisted meta keys (fixed list plus filter additions).
	 *
	 * @return string[]
	 */
	public static function meta_allowlist() {
		$extra = apply_filters( 'kapp_mcp_meta_allowlist', array() );
		return array_values( array_unique( array_merge( self::META_ALLOWLIST, is_array( $extra ) ? array_filter( $extra, 'is_string' ) : array() ) ) );
	}

	/**
	 * Key policy only (no capability check): allowlisted and not KAPP internal.
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	public static function meta_key_allowed( $key ) {
		$key = (string) $key;
		if ( '' === $key || preg_match( self::INTERNAL_RE, $key ) ) {
			return false;
		}
		if ( ! in_array( $key, self::meta_allowlist(), true ) ) {
			return false;
		}
		// Protected meta is only reachable when explicitly allowlisted; credential-shaped
		// keys never are, unless they are part of the fixed allowlist above.
		return in_array( $key, self::META_ALLOWLIST, true ) || ! preg_match( self::SENSITIVE_RE, $key );
	}

	/**
	 * Key policy for writes: allowlisted, and not a raw CSS/JS/HTML key (M-1).
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	public static function meta_key_writable( $key ) {
		return self::meta_key_allowed( $key ) && ! in_array( (string) $key, self::META_WRITE_DENY, true );
	}

	/**
	 * Refuse meta values that could break out of a style or script context: no
	 * string anywhere in the value may contain "<" (v0.2 M-1).
	 *
	 * @param mixed  $value Value.
	 * @param string $field Field name for the error.
	 * @return true|WP_Error
	 */
	public static function meta_value_check( $value, $field ) {
		$found = false;
		$walk  = static function ( $v, $depth ) use ( &$walk, &$found ) {
			if ( $found || $depth > 32 ) {
				$found = true;
				return;
			}
			if ( is_string( $v ) ) {
				$found = false !== strpos( $v, '<' );
			} elseif ( is_array( $v ) || is_object( $v ) ) {
				foreach ( (array) $v as $k => $item ) {
					$walk( (string) $k, $depth + 1 );
					$walk( $item, $depth + 1 );
				}
			}
		};
		$walk( $value, 0 );
		return $found ? self::error(
			'invalid_input',
			'Not saved: meta values may not contain "<" through Guarded MCP.',
			array(
				'field'  => $field,
				'reason' => 'meta_value_markup',
			)
		) : true;
	}

	/**
	 * Full check for a meta write: key policy, then capabilities. Registered meta
	 * keeps its auth_callback (via edit_post_meta); sanitize callbacks run inside
	 * update_metadata(). Protected allowlisted keys without registration need edit_post.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @return true|WP_Error
	 */
	public static function meta_write_check( $post_id, $key ) {
		if ( ! self::meta_key_writable( $key ) ) {
			return self::error( 'forbidden', 'This meta key is not writable through Guarded MCP.', array( 'reason' => 'meta_key_not_allowed' ) );
		}
		$protected  = function_exists( 'is_protected_meta' ) ? is_protected_meta( $key, 'post' ) : ( 0 === strpos( $key, '_' ) );
		$registered = function_exists( 'registered_meta_key_exists' )
			&& ( registered_meta_key_exists( 'post', $key, (string) get_post_type( $post_id ) ) || registered_meta_key_exists( 'post', $key, '' ) );
		if ( $registered || ! $protected ) {
			$ok = current_user_can( 'edit_post_meta', (int) $post_id, $key );
		} else {
			$ok = current_user_can( 'edit_post', (int) $post_id );
		}
		return $ok ? true : self::error( 'forbidden', 'Not allowed to edit this meta key.' );
	}

	// REST (C4).

	/**
	 * Allowlisted REST read routes (fixed list plus filter additions).
	 *
	 * @return string[]
	 */
	public static function rest_read_routes() {
		$extra = apply_filters( 'kapp_mcp_rest_read_routes', array() );
		return array_merge( self::REST_READ_ROUTES, is_array( $extra ) ? array_filter( $extra, 'is_string' ) : array() );
	}

	/**
	 * Route policy for wp_rest.
	 *
	 * @param string $path Route path starting with a slash.
	 * @return true|WP_Error
	 */
	public static function rest_route_allowed( $path ) {
		if ( ! preg_match( '#^/[A-Za-z0-9_\-/.]*$#D', $path ) || false !== strpos( $path, '..' ) || false !== strpos( $path, '/.' ) ) {
			return self::error( 'invalid_input', 'Invalid input: path.', array( 'field' => 'path' ) );
		}
		$trimmed = '/' === $path ? $path : rtrim( $path, '/' );
		if ( preg_match( self::REST_DENY_RE, $trimmed . '/' ) ) {
			return self::error( 'forbidden', 'This REST route is not allowed.' );
		}
		foreach ( self::rest_read_routes() as $re ) {
			if ( preg_match( '#^' . str_replace( '#', '\#', $re ) . '$#iD', $trimmed ) ) {
				return true;
			}
		}
		return self::error( 'forbidden', 'This REST route is not on the read allowlist.' );
	}

	/**
	 * Query parameter policy: scalar values (or lists of scalars), no _method,
	 * _envelope or _embed, view context only.
	 *
	 * @param array $query Query parameters.
	 * @return true|WP_Error
	 */
	public static function rest_query_allowed( $query ) {
		foreach ( (array) $query as $k => $v ) {
			$k = (string) $k;
			if ( ( '' !== $k && '_' === $k[0] && '_fields' !== $k ) || ( 'context' === $k && 'view' !== $v ) ) {
				return self::error( 'forbidden', 'Query parameter not allowed: ' . Kapp_MCP_Schema::safe_field( $k ) . '.' );
			}
			$vals = is_array( $v ) ? $v : array( $v );
			foreach ( $vals as $item ) {
				if ( ! is_scalar( $item ) ) {
					return self::error( 'invalid_input', 'Invalid input: query.' . Kapp_MCP_Schema::safe_field( $k ) . '.', array( 'field' => 'query.' . Kapp_MCP_Schema::safe_field( $k ) ) );
				}
			}
		}
		return true;
	}

	// Outbound URLs (C12).

	/**
	 * Validate a URL before fetching: HTTPS on port 443 only, no credentials,
	 * every resolved address public.
	 *
	 * @param string $url URL.
	 * @return array|WP_Error array( host, ip ).
	 */
	public static function check_fetch_url( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return self::error( 'invalid_input', 'Invalid input: url.', array( 'field' => 'url' ) );
		}
		if ( 'https' !== strtolower( $parts['scheme'] ) ) {
			return self::error( 'invalid_input', 'Only https:// URLs can be fetched.', array( 'field' => 'url' ) );
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] ) ) {
			return self::error( 'invalid_input', 'URLs with credentials or a non-standard port are not fetched.', array( 'field' => 'url' ) );
		}
		$host = strtolower( trim( $parts['host'], '[]' ) );
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			$ips = array( $host );
		} else {
			if ( ! preg_match( '/^[a-z0-9.\-]+$/', $host ) || 'localhost' === $host || preg_match( '/\.(localhost|local|internal|invalid|test|example)$/', $host ) ) {
				return self::error( 'forbidden', 'This host is not allowed.' );
			}
			$ips = self::resolve( $host );
		}
		$ips = apply_filters( 'kapp_mcp_resolve_host', $ips, $host );
		if ( ! is_array( $ips ) || ! $ips ) {
			return self::error( 'invalid_input', 'The host does not resolve.', array( 'field' => 'url' ) );
		}
		foreach ( $ips as $ip ) {
			if ( ! self::is_public_ip( (string) $ip ) ) {
				return self::error( 'forbidden', 'The host resolves to a private, loopback, link-local or reserved address.' );
			}
		}
		return array(
			'host' => $host,
			'ip'   => (string) $ips[0],
		);
	}

	/**
	 * Resolve a host name to IPv4 and IPv6 addresses.
	 *
	 * @param string $host Host name.
	 * @return string[]
	 */
	private static function resolve( $host ) {
		$ips = array();
		$v4  = gethostbynamel( $host );
		if ( is_array( $v4 ) ) {
			$ips = $v4;
		}
		if ( function_exists( 'dns_get_record' ) ) {
			$v6 = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- resolver warnings are expected for missing records.
			foreach ( is_array( $v6 ) ? $v6 : array() as $rec ) {
				if ( ! empty( $rec['ipv6'] ) ) {
					$ips[] = $rec['ipv6'];
				}
			}
		}
		return array_values( array_unique( $ips ) );
	}

	/**
	 * True only for globally routable unicast addresses.
	 *
	 * @param string $ip IP address.
	 * @return bool
	 */
	public static function is_public_ip( $ip ) {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return self::is_public_v4( $ip );
		}
		$bin = inet_pton( $ip );
		if ( false === $bin || 16 !== strlen( $bin ) ) {
			return false;
		}
		$hex = bin2hex( $bin );
		// Embedded IPv4: mapped ::ffff:0:0/96, compatible ::/96, NAT64 64:ff9b::/96 -> check the IPv4 part.
		if ( 0 === strpos( $hex, '00000000000000000000ffff' ) || 0 === strpos( $hex, '000000000000000000000000' ) || 0 === strpos( $hex, '0064ff9b' ) ) {
			return self::is_public_v4( inet_ntop( substr( $bin, 12, 4 ) ) );
		}
		// 6to4 2002::/16 embeds an IPv4 address in bytes 2-5.
		if ( 0 === strpos( $hex, '2002' ) ) {
			return self::is_public_v4( inet_ntop( substr( $bin, 2, 4 ) ) );
		}
		$first = hexdec( substr( $hex, 0, 4 ) );
		if ( ( $first & 0xfe00 ) === 0xfc00 || ( $first & 0xffc0 ) === 0xfe80 || ( $first & 0xffc0 ) === 0xfec0 || ( $first & 0xff00 ) === 0xff00 ) {
			return false; // ULA, link-local, site-local, multicast.
		}
		if ( 0 === strpos( $hex, '20010db8' ) || 0 === strpos( $hex, '2001000' ) ) {
			return false; // Documentation, Teredo/ORCHID-style special ranges.
		}
		return (bool) filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * IPv4 check against private, loopback, link-local and reserved ranges.
	 *
	 * @param string $ip IPv4 address.
	 * @return bool
	 */
	private static function is_public_v4( $ip ) {
		$long = ip2long( (string) $ip );
		if ( false === $long ) {
			return false;
		}
		$blocked = array(
			array( '0.0.0.0', 8 ),
			array( '10.0.0.0', 8 ),
			array( '100.64.0.0', 10 ),
			array( '127.0.0.0', 8 ),
			array( '169.254.0.0', 16 ),
			array( '172.16.0.0', 12 ),
			array( '192.0.0.0', 24 ),
			array( '192.0.2.0', 24 ),
			array( '192.88.99.0', 24 ),
			array( '192.168.0.0', 16 ),
			array( '198.18.0.0', 15 ),
			array( '198.51.100.0', 24 ),
			array( '203.0.113.0', 24 ),
			array( '224.0.0.0', 4 ),
			array( '240.0.0.0', 4 ),
		);
		foreach ( $blocked as $net ) {
			$mask = -1 << ( 32 - $net[1] ) & 0xFFFFFFFF;
			if ( ( $long & $mask ) === ( ip2long( $net[0] ) & $mask ) ) {
				return false;
			}
		}
		return true;
	}
}
