<?php
/**
 * Reference model for the per-connection grants store: pure PHP (no WordPress).
 *
 * REFERENCE VECTORS ONLY. Not product code and not evidence that any
 * implementation behaves like this. Pins the decision tables the store is
 * compared against. Unknown always means deny.
 */

const KAPP_B_SCOPE_SET_VERSION = 1;
const KAPP_B_LEGACY            = 'admin:legacy-full';
const KAPP_B_LAST_SEEN_EVERY   = 900;        // 15 minutes.
const KAPP_B_MIN_TTL           = 3600;       // 1 hour.
const KAPP_B_MAX_TTL           = 31536000;   // 365 days.
const KAPP_B_MAX_TTL_LEGACY    = 2592000;    // 30 days.
const KAPP_B_MAX_SCOPES_BYTES  = 255;
const KAPP_B_MAX_LABEL         = 100;
const KAPP_B_REAUTH_MAX_AGE    = 900;        // OQ-3 session-age fallback.
const KAPP_B_UUID_RE           = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
const KAPP_C_ROUTE             = '/kapp-mcp/v1/mcp';
const KAPP_C_HANDLER           = 'Kapp_MCP_Server::handle';
const KAPP_C_BASENAME          = 'kapp-mcp/kapp-mcp.php';

/** Closed scope set v1, in canonical (sorted) order. */
function kapp_b_scopes() {
	return array( 'admin:legacy-full', 'read:content', 'read:divi', 'read:shop', 'read:site' );
}

/**
 * Fixed tool table (design 3.2). scopes = all-of; cap = INTERIM admin-floor
 * primitive (M-5, not for B6); write = legacy-full only; readonly = the
 * registered flag; cb = the built-in callable identity (I-1).
 */
function kapp_b_tool_table() {
	$r = function ( $scopes, $cap, $cb, $write = false, $readonly = null ) {
		return array( 'scopes' => $scopes, 'cap' => $cap, 'cb' => $cb, 'write' => $write, 'readonly' => null === $readonly ? ! $write : $readonly );
	};
	$l = array( KAPP_B_LEGACY );
	$t = 'Kapp_MCP_Tools::';
	$d = 'Kapp_MCP_Divi::';
	$w = 'Kapp_MCP_Woo::';
	return array(
		'site_info'          => $r( array( 'read:site' ), 'manage_options', $t . 'site_info' ),
		'list_posts'         => $r( array( 'read:content' ), 'edit_posts', $t . 'list_posts' ),
		'get_post'           => $r( array( 'read:content' ), 'edit_posts', $t . 'get_post' ),
		'search_options'     => $r( array( 'read:site' ), 'manage_options', $t . 'search_options' ),
		'get_option'         => $r( array( 'read:site' ), 'manage_options', $t . 'get_option' ),
		'get_custom_css'     => $r( array( 'read:site' ), 'edit_theme_options', $t . 'get_custom_css' ),
		'list_media'         => $r( array( 'read:content' ), 'upload_files', $t . 'list_media' ),
		'list_snapshots'     => $r( array( 'read:content', 'read:site' ), 'manage_options', $t . 'list_snapshots' ),
		// The single readonly=false tool reachable by read scopes (012a GET/HEAD-only containment).
		'wp_rest'            => $r( array( 'read:content', 'read:shop' ), 'edit_posts', $t . 'wp_rest', false, false ),
		'divi_outline'       => $r( array( 'read:content', 'read:divi' ), 'edit_posts', $d . 'outline' ),
		'divi_get_block'     => $r( array( 'read:content', 'read:divi' ), 'edit_posts', $d . 'get_block' ),
		'divi_find_blocks'   => $r( array( 'read:content', 'read:divi' ), 'edit_posts', $d . 'find_blocks' ),
		'divi_validate'      => $r( array( 'read:content', 'read:divi' ), 'edit_posts', $d . 'validate' ),
		'divi_theme_builder' => $r( array( 'read:content', 'read:divi' ), 'edit_theme_options', $d . 'theme_builder' ),
		'wc_list_products'   => $r( array( 'read:shop' ), 'edit_products', $w . 'list_products' ),
		'wc_get_product'     => $r( array( 'read:shop' ), 'edit_products', $w . 'get_product' ),
		'create_post'        => $r( $l, 'edit_posts', $t . 'create_post', true ),
		'update_post'        => $r( $l, 'edit_posts', $t . 'update_post', true ),
		'replace_in_post'    => $r( $l, 'edit_posts', $t . 'replace_in_post', true ),
		'delete_post'        => $r( $l, 'delete_posts', $t . 'delete_post', true ),
		'update_post_meta'   => $r( $l, 'edit_posts', $t . 'update_post_meta', true ),
		'update_option'      => $r( $l, 'manage_options', $t . 'update_option', true ),
		'update_custom_css'  => $r( $l, 'edit_css', $t . 'update_custom_css', true ),
		'upload_media'       => $r( $l, 'upload_files', $t . 'upload_media', true ),
		'restore_snapshot'   => $r( $l, 'manage_options', $t . 'restore_snapshot', true ),
		'clear_cache'        => $r( $l, 'manage_options', $t . 'clear_cache', true ),
		'divi_edit_block'    => $r( $l, 'edit_posts', $d . 'edit_block', true ),
		'wc_save_product'    => $r( $l, 'edit_products', $w . 'save_product', true ),
	);
}

/** The registry as WordPress would build it with no extension filter. */
function kapp_b_default_registry() {
	$out = array();
	foreach ( kapp_b_tool_table() as $name => $t ) {
		$out[ $name ] = array( 'readonly' => $t['readonly'], 'cb' => $t['cb'] );
	}
	return $out;
}

/* ---------------- Scope parsing (unchanged from R0) ---------------- */

function kapp_b_canonicalize_input( $tokens ) {
	if ( ! is_array( $tokens ) || ! $tokens ) {
		return null;
	}
	$set = array();
	foreach ( $tokens as $t ) {
		if ( ! is_string( $t ) || ! in_array( $t, kapp_b_scopes(), true ) ) {
			return null;
		}
		$set[ $t ] = true;
	}
	$set = array_keys( $set );
	sort( $set, SORT_STRING );
	if ( in_array( KAPP_B_LEGACY, $set, true ) && count( $set ) > 1 ) {
		return null;
	}
	$out = implode( ',', $set );
	return strlen( $out ) <= KAPP_B_MAX_SCOPES_BYTES ? $out : null;
}

function kapp_b_parse_stored( $stored ) {
	if ( ! is_string( $stored ) || '' === $stored || strlen( $stored ) > KAPP_B_MAX_SCOPES_BYTES ) {
		return null;
	}
	$tokens = explode( ',', $stored );
	$canon  = kapp_b_canonicalize_input( $tokens );
	return $canon === $stored ? $tokens : null;
}

/* ---------------- Row normalisation (L-3) ---------------- */

/**
 * Strict integer from a $wpdb value: PHP int >= 0, or a canonical digit string.
 *
 * @param mixed $v Value.
 * @return int|null
 */
function kapp_b_norm_int( $v ) {
	if ( is_int( $v ) ) {
		return $v >= 0 ? $v : null;
	}
	if ( ! is_string( $v ) || ! preg_match( '/^(0|[1-9][0-9]{0,18})$/D', $v ) ) {
		return null;
	}
	if ( strlen( $v ) === 19 && strcmp( $v, (string) PHP_INT_MAX ) > 0 ) {
		return null;
	}
	return (int) $v;
}

/**
 * $wpdb row -> typed row, or null (row invalid -> connection_invalid).
 *
 * @param mixed $raw Raw row.
 * @return array|null
 */
function kapp_b_normalize_row( $raw ) {
	if ( ! is_array( $raw ) ) {
		return null;
	}
	$out = array();
	foreach ( array( 'id', 'blog_id', 'user_id', 'scope_version', 'expires_at' ) as $k ) {
		if ( ! array_key_exists( $k, $raw ) ) {
			return null;
		}
		$out[ $k ] = kapp_b_norm_int( $raw[ $k ] );
		if ( null === $out[ $k ] ) {
			return null;
		}
	}
	foreach ( array( 'revoked_at', 'last_seen_at' ) as $k ) {
		if ( ! array_key_exists( $k, $raw ) ) {
			return null;
		}
		if ( null === $raw[ $k ] ) {
			$out[ $k ] = null;
			continue;
		}
		$out[ $k ] = kapp_b_norm_int( $raw[ $k ] );
		if ( null === $out[ $k ] ) {
			return null;
		}
	}
	if ( ! isset( $raw['app_password_uuid'] ) || ! is_string( $raw['app_password_uuid'] ) || ! preg_match( KAPP_B_UUID_RE, $raw['app_password_uuid'] ) ) {
		return null;
	}
	if ( ! isset( $raw['scopes'] ) || ! is_string( $raw['scopes'] ) ) {
		return null;
	}
	$out['app_password_uuid'] = $raw['app_password_uuid'];
	$out['scopes']            = $raw['scopes'];
	return $out;
}

/* ---------------- Connection decision (5.3) ---------------- */

function kapp_b_connection_decision( array $req, $raw_row, $now ) {
	$deny = function ( $reason, $status = 403, $code = 'forbidden' ) {
		return array( 'allow' => false, 'code' => $code, 'reason' => $reason, 'status' => $status, 'scopes' => null, 'connection_id' => null );
	};
	if ( true !== ( $req['storage_ok'] ?? null ) ) {
		return $deny( 'grants_unavailable', 503, 'internal_error' );
	}
	if ( 'application_password' !== ( $req['kind'] ?? null ) || ! is_string( $req['uuid'] ?? null ) || ! preg_match( KAPP_B_UUID_RE, $req['uuid'] ) ) {
		return $deny( 'no_connection' );
	}
	if ( null === $raw_row ) {
		return $deny( 'no_connection' );
	}
	$row = kapp_b_normalize_row( $raw_row );
	if ( null === $row ) {
		return $deny( 'connection_invalid' );
	}
	if ( $row['user_id'] !== ( $req['actor'] ?? null ) || $row['blog_id'] !== ( $req['blog'] ?? null ) || $row['app_password_uuid'] !== $req['uuid'] ) {
		return $deny( 'no_connection' );
	}
	$scopes = kapp_b_parse_stored( $row['scopes'] );
	if ( KAPP_B_SCOPE_SET_VERSION !== $row['scope_version'] || null === $scopes ) {
		return $deny( 'connection_invalid' );
	}
	if ( null !== $row['revoked_at'] ) {
		return $deny( 'connection_revoked' );
	}
	if ( ! is_int( $now ) || $now >= $row['expires_at'] ) {
		return $deny( 'connection_expired' ); // Includes inert rows (expires_at = created_at).
	}
	return array( 'allow' => true, 'code' => null, 'reason' => null, 'status' => 200, 'scopes' => $scopes, 'connection_id' => $row['id'] );
}

/* ---------------- Extension mapping (M-2) and tool decision (I-1, M-7) ---------------- */

/**
 * Sanitise kapp_mcp_tool_scopes against the registry (design 3.4).
 *
 * @param mixed      $raw      Filter output.
 * @param array|null $registry name => [readonly, cb] as registered.
 * @return array name => [scopes|null, legacy_only, cap]
 */
function kapp_b_ext_map( $raw, $registry = null ) {
	$registry = null === $registry ? kapp_b_default_registry() : $registry;
	$fixed    = kapp_b_tool_table();
	$out      = array();
	if ( ! is_array( $raw ) ) {
		return $out;
	}
	foreach ( $raw as $name => $entry ) {
		if ( ! is_string( $name ) || isset( $fixed[ $name ] ) || ! is_array( $entry ) || ! isset( $registry[ $name ] ) || ! is_array( $registry[ $name ] ) ) {
			continue;
		}
		$ro  = $registry[ $name ]['readonly'] ?? null;
		$cap = $entry['cap'] ?? null;
		if ( ! is_bool( $ro ) || ! is_string( $cap ) || '' === $cap ) {
			continue;
		}
		$has_scopes = array_key_exists( 'scopes', $entry );
		$legacy     = array_key_exists( 'legacy_only', $entry );
		if ( $legacy && ! $has_scopes ) {
			if ( true === $entry['legacy_only'] ) {
				$out[ $name ] = array( 'scopes' => null, 'legacy_only' => true, 'cap' => $cap );
			}
			continue;
		}
		if ( ! $has_scopes || $legacy || true !== $ro || ! is_array( $entry['scopes'] ) || in_array( KAPP_B_LEGACY, $entry['scopes'], true ) ) {
			continue; // Read scopes only for tools registered readonly===true.
		}
		$canon = kapp_b_canonicalize_input( $entry['scopes'] );
		if ( null !== $canon ) {
			$out[ $name ] = array( 'scopes' => explode( ',', $canon ), 'legacy_only' => false, 'cap' => $cap );
		}
	}
	return $out;
}

/**
 * Direct tool decision. Reasons: unknown | registry_mismatch | scope_denied | capability_denied.
 *
 * @param mixed      $tool     Tool name.
 * @param string[]   $scopes   Grant scopes (from a valid context).
 * @param string[]   $caps     Primitive caps of the current user on this blog.
 * @param mixed      $ext_raw  kapp_mcp_tool_scopes output.
 * @param array|null $registry Registered tools.
 */
function kapp_b_tool_decision( $tool, array $scopes, array $caps, $ext_raw = array(), $registry = null ) {
	$registry = null === $registry ? kapp_b_default_registry() : $registry;
	$fixed    = kapp_b_tool_table();
	if ( ! is_string( $tool ) ) {
		return array( 'allow' => false, 'reason' => 'unknown' );
	}
	$legacy = in_array( KAPP_B_LEGACY, $scopes, true );
	if ( isset( $fixed[ $tool ] ) ) {
		$reg = $registry[ $tool ] ?? null;
		if ( ! is_array( $reg ) || ( $reg['cb'] ?? null ) !== $fixed[ $tool ]['cb'] || ( $reg['readonly'] ?? null ) !== $fixed[ $tool ]['readonly'] ) {
			return array( 'allow' => false, 'reason' => 'registry_mismatch' );
		}
		$ok  = $legacy || ! array_diff( $fixed[ $tool ]['scopes'], $scopes );
		$cap = $fixed[ $tool ]['cap'];
	} else {
		$ext = kapp_b_ext_map( $ext_raw, $registry );
		if ( ! isset( $ext[ $tool ] ) ) {
			return array( 'allow' => false, 'reason' => 'unknown' );
		}
		$ok  = $legacy || ( ! $ext[ $tool ]['legacy_only'] && ! array_diff( $ext[ $tool ]['scopes'], $scopes ) );
		$cap = $ext[ $tool ]['cap'];
	}
	if ( ! $ok ) {
		return array( 'allow' => false, 'reason' => 'scope_denied' );
	}
	if ( ! in_array( $cap, $caps, true ) ) {
		return array( 'allow' => false, 'reason' => 'capability_denied' );
	}
	return array( 'allow' => true, 'reason' => null );
}

function kapp_b_filter_tools_list( array $names, array $scopes, array $caps, $ext_raw = array(), $registry = null ) {
	$out = array();
	foreach ( $names as $name ) {
		if ( kapp_b_tool_decision( $name, $scopes, $caps, $ext_raw, $registry )['allow'] ) {
			$out[] = $name;
		}
	}
	return $out;
}

/**
 * M-7: the chokepoint denies without a valid request-bound context.
 *
 * @param mixed $ctx Context as passed by the caller.
 * @return string[]|null Scopes, or null (deny / empty list).
 */
function kapp_b_context_scopes( $ctx ) {
	if ( ! is_array( $ctx ) || true !== ( $ctx['minted_by_grants'] ?? null ) || true !== ( $ctx['grants_loaded'] ?? null ) || true !== ( $ctx['recheck_ok'] ?? null ) ) {
		return null;
	}
	$scopes = kapp_b_parse_stored( $ctx['scopes'] ?? null );
	return $scopes;
}

/* ---------------- Row state changes (M-3, M-4, D-9) ---------------- */

function kapp_b_last_seen_should_write( array $row, $now ) {
	if ( null !== $row['revoked_at'] ) {
		return false;
	}
	return null === $row['last_seen_at'] || $row['last_seen_at'] <= $now - KAPP_B_LAST_SEEN_EVERY;
}

/**
 * Conditional UPDATE model. Returns [row, affected_rows].
 * ops: last_seen | revoke | activate | edit (needs $arg = [version, fields]).
 */
function kapp_b_apply( array $row, $op, $now, $arg = null ) {
	if ( null !== $row['revoked_at'] ) {
		return array( $row, 0 );
	}
	switch ( $op ) {
		case 'last_seen':
			if ( ! kapp_b_last_seen_should_write( $row, $now ) ) {
				return array( $row, 0 );
			}
			$row['last_seen_at'] = $now; // row_version untouched.
			return array( $row, 1 );
		case 'revoke':
			$row['revoked_at'] = $now;   // No version precondition: a stale revoke still revokes.
			$row['row_version']++;
			return array( $row, 1 );
		case 'activate':
			if ( $row['expires_at'] !== $row['created_at'] || 1 !== $row['row_version'] ) {
				return array( $row, 0 );
			}
			$row['expires_at'] = $arg;
			$row['row_version']++;
			return array( $row, 1 );
		case 'edit':
			if ( ! is_array( $arg ) || ! is_int( $arg[0] ?? null ) || $arg[0] !== $row['row_version'] ) {
				return array( $row, 0 ); // CAS: stale or missing version.
			}
			$row = array_merge( $row, $arg[1] );
			$row['row_version']++;
			return array( $row, 1 );
	}
	throw new InvalidArgumentException( 'unknown op' );
}

/**
 * M-4 create: insert inert -> audit created -> activate -> audit activated.
 * $fail_at = index of the first failing step (4 = none); later steps are not attempted.
 *
 * @return array [row|null, audit events]
 */
function kapp_b_create_sequence( $fail_at, $now, $expires ) {
	$row   = null;
	$audit = array();
	if ( $fail_at <= 0 ) {
		return array( $row, $audit );
	}
	$row = array( 'id' => 1, 'blog_id' => 1, 'user_id' => 7, 'app_password_uuid' => implode( '-', array( '0b6f4c1e', '2a3d', '4e5f', '8a9b', '0c1d2e3f4a5b' ) ), 'scopes' => 'read:site', 'scope_version' => 1, 'created_at' => $now, 'expires_at' => $now, 'revoked_at' => null, 'last_seen_at' => null, 'row_version' => 1 );
	if ( $fail_at <= 1 ) {
		return array( $row, $audit ); // Audit failed: abort, row stays inert.
	}
	$audit[] = 'created';
	if ( $fail_at <= 2 ) {
		$audit[] = 'activation_failed?'; // Best effort; may itself fail.
		return array( $row, $audit );
	}
	list( $row ) = kapp_b_apply( $row, 'activate', $now, $expires );
	if ( $fail_at <= 3 ) {
		return array( $row, $audit ); // 'activated' audit lost; 'created' already holds intent.
	}
	$audit[] = 'activated';
	return array( $row, $audit );
}

/* ---------------- Admin mutation gate (6.1) ---------------- */

function kapp_b_reauth_ok( array $r ) {
	if ( true === ( $r['password_ok'] ?? null ) ) {
		return true;
	}
	return true === ( $r['no_password_login'] ?? null ) && is_int( $r['session_age'] ?? null ) && $r['session_age'] >= 0 && $r['session_age'] <= KAPP_B_REAUTH_MAX_AGE;
}

function kapp_b_admin_mutation_allowed( array $ctx ) {
	return 'POST' === ( $ctx['method'] ?? null )
		&& true === ( $ctx['logged_in'] ?? null )
		&& is_string( $ctx['session_token'] ?? null ) && '' !== $ctx['session_token']
		&& true === ( $ctx['nonce_valid'] ?? null )
		&& false === ( $ctx['rest_request'] ?? null )
		&& false === ( $ctx['xmlrpc_request'] ?? null )
		&& false === ( $ctx['doing_ajax'] ?? null )
		&& false === ( $ctx['app_password_captured'] ?? null )
		&& true === ( $ctx['can_manage_options'] ?? null )
		&& true === ( $ctx['can_edit_target_user'] ?? null )
		&& true === ( $ctx['network_active_ok'] ?? null )
		&& ( true !== ( $ctx['reauth_required'] ?? true ) || true === ( $ctx['reauth_ok'] ?? null ) )
		&& is_bool( $ctx['reauth_required'] ?? null );
}

/** Re-auth is required for every create and for adding/extending legacy-full. */
function kapp_b_reauth_required( $op, $old_scopes, $new_scopes, $old_exp = null, $new_exp = null ) {
	if ( 'create' === $op ) {
		return true;
	}
	if ( 'edit' === $op ) {
		$adds_legacy = KAPP_B_LEGACY === $new_scopes && KAPP_B_LEGACY !== $old_scopes;
		$extends     = KAPP_B_LEGACY === $new_scopes && is_int( $old_exp ) && is_int( $new_exp ) && $new_exp > $old_exp;
		return $adds_legacy || $extends;
	}
	return false; // revoke never needs re-auth (safe direction).
}

function kapp_b_validate_grant_input( array $in, $now, $existing, array $bound, array $user_uuids ) {
	$fail = function ( $e ) {
		return array( 'ok' => false, 'error' => $e, 'scopes' => null );
	};
	if ( null !== $existing && null !== $existing['revoked_at'] ) {
		return $fail( 'revoked_is_final' );
	}
	if ( null === $existing ) {
		$uuid = $in['uuid'] ?? null;
		if ( ! is_string( $uuid ) || ! preg_match( KAPP_B_UUID_RE, $uuid ) || ! in_array( $uuid, $user_uuids, true ) ) {
			return $fail( 'unknown_credential' );
		}
		if ( in_array( $uuid, $bound, true ) ) {
			return $fail( 'credential_already_bound' );
		}
	}
	$label = $in['label'] ?? null;
	if ( ! is_string( $label ) || '' === trim( $label ) || strlen( $label ) > KAPP_B_MAX_LABEL ) {
		return $fail( 'bad_label' );
	}
	$canon = kapp_b_canonicalize_input( $in['scopes'] ?? null );
	if ( null === $canon ) {
		return $fail( 'bad_scopes' );
	}
	$exp = $in['expires_at'] ?? null;
	$max = KAPP_B_LEGACY === $canon ? KAPP_B_MAX_TTL_LEGACY : KAPP_B_MAX_TTL;
	if ( ! is_int( $exp ) || $exp < $now + KAPP_B_MIN_TTL || $exp > $now + $max ) {
		return $fail( 'bad_expiry' );
	}
	return array( 'ok' => true, 'error' => null, 'scopes' => $canon );
}

/* ================= Credential confinement (design section 4) ================= */

/** WordPress untrailingslashit(): rtrim '/' and '\'. */
function kapp_c_untrailingslashit( $s ) {
	return rtrim( $s, '/\\' );
}

/** C1 rules 6-7: the route string REST will serve is exactly the KAPP route. */
function kapp_c_route_is_kapp( $parse_request_done, $rest_route ) {
	return true === $parse_request_done && is_string( $rest_route ) && KAPP_C_ROUTE === kapp_c_untrailingslashit( $rest_route );
}

/* ---- Errata E-1: storage classification from direct, error-checked reads (design 2.5) ---- */

/**
 * kapp_db_read success test (F-33): query() !== false AND last_error === '' AND
 * the returned count equals count( last_result ). Anything else is a FAILED read.
 *
 * @param array|null $q ['r' => int|false, 'last_error' => string, 'rows' => int] or null (not run).
 */
function kapp_db_read_ok( $q ) {
	return is_array( $q )
		&& array_key_exists( 'r', $q ) && is_int( $q['r'] ) && $q['r'] >= 0
		&& array_key_exists( 'last_error', $q ) && '' === $q['last_error']
		&& array_key_exists( 'rows', $q ) && $q['rows'] === $q['r'];
}

/**
 * Confinement storage classification. Option/cache inputs are deliberately ignored.
 *
 * @param array|null $lookup Bound lookup read (LIMIT 1).
 * @param array|null $exists Table-existence read (only consulted if the lookup failed), plus 'names'.
 * @param string     $table  Exact table name.
 * @param mixed      $ignored Option/cache state (never consulted).
 * @return array ['state' => installed|not_installed|error, 'bound' => bool|null]
 */
function kapp_c_classify_storage( $lookup, $exists, $table, $ignored = null ) {
	if ( kapp_db_read_ok( $lookup ) ) {
		if ( 1 === $lookup['r'] ) {
			return array( 'state' => 'installed', 'bound' => true );
		}
		if ( 0 === $lookup['r'] ) {
			return array( 'state' => 'installed', 'bound' => false );
		}
		return array( 'state' => 'error', 'bound' => null );
	}
	if ( ! kapp_db_read_ok( $exists ) || ! isset( $exists['names'] ) || ! is_array( $exists['names'] ) || count( $exists['names'] ) !== $exists['r'] ) {
		return array( 'state' => 'error', 'bound' => null );
	}
	if ( 0 === $exists['r'] ) {
		return array( 'state' => 'not_installed', 'bound' => false );
	}
	// Table present (or anything else) while the lookup failed: ambiguous.
	return array( 'state' => 'error', 'bound' => null );
}

/** Rules 4-8 shared by C1 and C1b (E-4: no C4 sweep). */
function kapp_c_kapp_entry( array $c ) {
	if ( true === ( $c['xmlrpc'] ?? null ) ) {
		return 'xmlrpc';
	}
	if ( true !== ( $c['rest'] ?? null ) ) {
		return 'not_rest';
	}
	if ( ! kapp_c_route_is_kapp( $c['parse_request_done'] ?? null, $c['rest_route'] ?? null ) ) {
		return 'route';
	}
	if ( 'POST' !== ( $c['method'] ?? null ) ) {
		return 'method';
	}
	return null;
}

/**
 * C1: wp_authenticate_application_password_errors. Returns [allow, reason].
 * $c: storage, bound, xmlrpc, rest, parse_request_done, rest_route, method.
 */
function kapp_c_auth_decision( array $c ) {
	$s = $c['storage'] ?? null;
	if ( 'not_installed' !== $s && 'installed' !== $s ) {
		return array( 'allow' => false, 'reason' => 'confinement_unavailable' );
	}
	if ( 'not_installed' === $s ) {
		return array( 'allow' => true, 'reason' => null );
	}
	if ( false === ( $c['bound'] ?? null ) ) {
		return array( 'allow' => true, 'reason' => null );
	}
	if ( true !== ( $c['bound'] ?? null ) ) {
		return array( 'allow' => false, 'reason' => 'confinement_unavailable' );
	}
	$why = kapp_c_kapp_entry( $c );
	return null === $why ? array( 'allow' => true, 'reason' => null ) : array( 'allow' => false, 'reason' => 'credential_confined:' . $why );
}

/**
 * C1b (Errata E-3): rest_authentication_errors at PHP_INT_MAX-1.
 * Returns 'pass' | 'deny401' | 'deny503'.
 * $c: pending_error, stored_code (code of a WP_Error in wp_rest_application_password_status, or null),
 *     app_uuid (core global), storage, bound, + kapp_entry fields (rest=true implied).
 */
function kapp_c_rest_errors_decision( array $c ) {
	if ( true === ( $c['pending_error'] ?? null ) ) {
		return 'pass'; // Row 1: never replace an error by success.
	}
	$stored = $c['stored_code'] ?? null;
	if ( 'kapp_mcp_credential_confined' === $stored ) {
		return 'deny401'; // Row 2: surface the stored C1 failure (L-R1-1).
	}
	if ( 'kapp_mcp_confinement_unavailable' === $stored ) {
		return 'deny503'; // Row 3.
	}
	if ( null === ( $c['app_uuid'] ?? null ) ) {
		return 'pass'; // Row 4.
	}
	$s = $c['storage'] ?? null;
	if ( 'installed' !== $s && 'not_installed' !== $s ) {
		return 'deny503'; // Row 5.
	}
	if ( 'not_installed' === $s || false === ( $c['bound'] ?? null ) ) {
		return 'pass'; // Row 6.
	}
	if ( true !== ( $c['bound'] ?? null ) ) {
		return 'deny503';
	}
	return null === kapp_c_kapp_entry( array( 'rest' => true ) + $c ) ? 'pass' : 'deny401'; // Rows 7-8.
}

/**
 * C2: rest_request_before_callbacks at PHP_INT_MAX, for every matched dispatch.
 * $c: has_app_uuid (bool; missing = true), principal_bound (bool|null unknown), storage,
 *     depth, handler, route, method, first_dispatch.
 */
function kapp_c_dispatch_decision( array $c ) {
	if ( false === ( $c['has_app_uuid'] ?? true ) ) {
		return 'pass'; // Cookie / anonymous principals are never constrained by C2 (E-1 note).
	}
	$s = $c['storage'] ?? null;
	if ( 'not_installed' === $s ) {
		return 'pass';
	}
	if ( 'installed' !== $s ) {
		return 'deny';
	}
	if ( false === ( $c['principal_bound'] ?? null ) ) {
		return 'pass'; // C2 never widens or narrows unbound principals.
	}
	if ( true !== ( $c['principal_bound'] ?? null ) ) {
		return 'deny';
	}
	$depth = $c['depth'] ?? null;
	if ( is_int( $depth ) && $depth > 0 ) {
		return 'pass'; // Inside KAPP's handler: grants + containment govern.
	}
	if ( 0 === $depth && KAPP_C_HANDLER === ( $c['handler'] ?? null ) && is_string( $c['route'] ?? null ) && KAPP_C_ROUTE === strtolower( $c['route'] ) && 'POST' === ( $c['method'] ?? null ) && true === ( $c['first_dispatch'] ?? null ) ) {
		return 'pass';
	}
	return 'deny';
}

/** D-16: does this event remove KAPP from the active set? */
function kapp_c_deactivation_deletes( $event, $old = null, $new = null ) {
	if ( 'deactivate_hook' === $event ) {
		return true;
	}
	if ( 'update_option_active_plugins' === $event ) {
		return is_array( $old ) && in_array( KAPP_C_BASENAME, $old, true ) && ( ! is_array( $new ) || ! in_array( KAPP_C_BASENAME, $new, true ) );
	}
	if ( 'update_site_option_active_sitewide_plugins' === $event ) {
		return is_array( $old ) && array_key_exists( KAPP_C_BASENAME, $old ) && ( ! is_array( $new ) || ! array_key_exists( KAPP_C_BASENAME, $new ) );
	}
	return false;
}

/**
 * Credentials to delete on deactivation/uninstall: every bound (user, uuid)
 * in any state that still exists in core. Returns sorted "user|uuid" keys.
 */
function kapp_c_credentials_to_delete( array $rows, array $existing ) {
	$bound = array();
	foreach ( $rows as $r ) {
		$bound[ $r['user_id'] . '|' . $r['app_password_uuid'] ] = true;
	}
	$out = array_values( array_intersect( array_keys( $bound ), $existing ) );
	sort( $out );
	return $out;
}

/* ================= Errata E-2: verified deletion and write veto (design 4.7) ================= */

/**
 * Simulated world + observations for one bound (user, uuid) pair.
 *   present      : the credential really exists before the run (truth).
 *   pre_read     : 'ok' | 'fail' | 'unparsable'      (direct usermeta read)
 *   delete_ret   : 'true' | 'db_error' | 'not_found' | 'other'
 *   delete_works : whether the delete call really removed it (truth)
 *   post_read    : 'ok' | 'fail' | 'unparsable'
 * Successful reads are truthful (DB consistency); failed reads say nothing.
 *
 * @return array ['ok' => bool, 'alive' => bool] for the pair.
 */
function kapp_c_delete_pair( array $p ) {
	$alive = (bool) $p['present'];
	if ( 'ok' !== $p['pre_read'] ) {
		return array( 'ok' => false, 'alive' => $alive );
	}
	if ( ! $alive ) {
		return array( 'ok' => true, 'alive' => false ); // Proven absent by a successful direct read.
	}
	if ( true === $p['delete_works'] ) {
		$alive = false;
	}
	if ( ! in_array( $p['delete_ret'], array( 'true', 'not_found' ), true ) ) {
		return array( 'ok' => false, 'alive' => $alive );
	}
	if ( 'ok' !== $p['post_read'] ) {
		return array( 'ok' => false, 'alive' => $alive );
	}
	return array( 'ok' => ! $alive, 'alive' => $alive ); // Post-verify: success only if truly absent.
}

/**
 * Verified deletion over all bound pairs.
 *
 * @param bool  $enum_ok Enumeration read succeeded.
 * @param array $pairs   Pair simulations (see kapp_c_delete_pair).
 * @return array ['ok' => bool, 'alive' => int] alive = credentials really still present.
 */
function kapp_c_delete_bound( $enum_ok, array $pairs ) {
	$alive = 0;
	$ok    = true === $enum_ok;
	foreach ( $pairs as $p ) {
		if ( true !== $enum_ok ) {
			$alive += $p['present'] ? 1 : 0; // Nothing attempted.
			continue;
		}
		$r      = kapp_c_delete_pair( $p );
		$ok     = $ok && $r['ok'];
		$alive += $r['alive'] ? 1 : 0;
	}
	return array( 'ok' => $ok, 'alive' => $alive );
}

/** pre_update_option_active_plugins( $value, $old_value, $option ): returns the value to write. */
function kapp_c_pre_update_option_active_plugins( $value, $old_value, $option, $delete_ok ) {
	if ( 'active_plugins' !== $option || ! kapp_c_deactivation_deletes( 'update_option_active_plugins', $old_value, $value ) ) {
		return $value;
	}
	return true === $delete_ok ? $value : $old_value; // Veto: equal value => update_option writes nothing.
}

/** pre_update_site_option_active_sitewide_plugins( $value, $old_value, $option, $network_id ) (I-R1-3 order). */
function kapp_c_pre_update_site_option_sitewide( $value, $old_value, $option, $network_id, $delete_ok ) {
	if ( 'active_sitewide_plugins' !== $option || ! is_int( $network_id ) || ! kapp_c_deactivation_deletes( 'update_site_option_active_sitewide_plugins', $old_value, $value ) ) {
		return $value;
	}
	return true === $delete_ok ? $value : $old_value;
}

/** deactivate_{$plugin} (normal path, before the write): 'proceed' | 'die'. */
function kapp_c_deactivate_hook( $delete_ok ) {
	return true === $delete_ok ? 'proceed' : 'die';
}

/** uninstall.php: 'drop' | 'die' (die before dropping anything; files are not deleted, F-41). */
function kapp_c_uninstall( $delete_ok ) {
	return true === $delete_ok ? 'drop' : 'die';
}

/** wp_validate_site_deletion: 'proceed' | 'abort'. Rows are revoked and retained either way. */
function kapp_c_site_deletion( $revoke_ok, $delete_ok ) {
	return ( true === $revoke_ok && true === $delete_ok ) ? 'proceed' : 'abort';
}

/**
 * End-to-end deactivation outcome. $path: 'normal' (hook then write) | 'silent' (write only).
 * Returns ['active' => bool, 'alive' => int].
 */
function kapp_c_deactivation_outcome( $path, $enum_ok, array $pairs ) {
	$del = kapp_c_delete_bound( $enum_ok, $pairs );
	if ( 'normal' === $path && 'die' === kapp_c_deactivate_hook( $del['ok'] ) ) {
		return array( 'active' => true, 'alive' => $del['alive'] );
	}
	// The pre-write veto re-runs the (idempotent) deletion; model it with the same truth.
	$old     = array( 'a/a.php', KAPP_C_BASENAME );
	$new     = array( 'a/a.php' );
	$written = kapp_c_pre_update_option_active_plugins( $new, $old, 'active_plugins', $del['ok'] );
	return array( 'active' => in_array( KAPP_C_BASENAME, $written, true ), 'alive' => $del['alive'] );
}

/* ================= Errata E-6: audit-first widening edits (design 6.3) ================= */

/** Is the edit widening? Inputs are typed rows (scopes canonical strings). */
function kapp_b_edit_is_widening( array $old, array $new ) {
	if ( $old['expires_at'] === $old['created_at'] && $new['expires_at'] !== $old['created_at'] ) {
		return true; // Activates an inert row.
	}
	$old_s = kapp_b_parse_stored( $old['scopes'] );
	$new_s = kapp_b_parse_stored( $new['scopes'] );
	if ( null === $old_s || null === $new_s ) {
		return true; // Unknown is treated as widening (stricter path).
	}
	// legacy-full is a superset of every scope set; otherwise adding any scope widens.
	$adds_scope = ! in_array( KAPP_B_LEGACY, $old_s, true ) && (bool) array_diff( $new_s, $old_s );
	return $adds_scope || $new['expires_at'] > $old['expires_at'];
}

/**
 * Edit sequence. $fail: 'none' | 'audit' (pre-audit insert fails) | 'cas' (0 rows) | 'post_audit'.
 * Returns [row, audit[]].
 */
function kapp_b_edit_sequence( array $row, array $new, $fail ) {
	$audit = array();
	if ( kapp_b_edit_is_widening( $row, $new ) ) {
		if ( 'audit' === $fail ) {
			return array( $row, $audit ); // Refused: no UPDATE.
		}
		$audit[] = 'edit_intent';
		if ( 'cas' === $fail ) {
			$audit[] = 'edit_aborted?';
			return array( $row, $audit );
		}
		return array( array_merge( $row, $new, array( 'row_version' => $row['row_version'] + 1 ) ), $audit );
	}
	if ( 'cas' === $fail ) {
		return array( $row, $audit );
	}
	$row = array_merge( $row, $new, array( 'row_version' => $row['row_version'] + 1 ) );
	if ( 'audit' !== $fail && 'post_audit' !== $fail ) {
		$audit[] = 'edit';
	}
	return array( $row, $audit );
}
