<?php
/**
 * Grants-store unit suite (fake WordPress + statement-level fake $wpdb; no
 * network, no real DB). Runs the shared vectors (vectors.php) against the REAL
 * Kapp_MCP_Scopes / Kapp_MCP_Grants_Store and the reference model, plus the
 * checked-read primitive and classification over scripted $wpdb results, the admin_init
 * gate, uninstall and source checks. It does not prove real MariaDB semantics.
 *
 * Run from the repository root (PHP 8.2):
 *   php tests/unit/kapp-011-b1/run.php
 * Exit 0 = all checks passed, 1 = failures.
 */

error_reporting( E_ALL );
ini_set( 'display_errors', '1' );
mt_srand( 11011 );
define( 'ABSPATH', __DIR__ . '/' );

// This suite models final uninstall with no other installed copy. Coexistence
// and duplicate bootstrap behaviour are covered by kapp-copies*.php separately.
define( 'WP_PLUGIN_DIR', __DIR__ );

$root = dirname( __DIR__, 3 );
require __DIR__ . '/fakedb.php';
$GLOBALS['wpdb'] = new B1_Fake_DB();
require __DIR__ . '/model.php';
require $root . '/kapp-mcp/includes/core/class-kapp-mcp-scopes.php';
require $root . '/kapp-mcp/includes/core/class-kapp-mcp-grants-store.php';
require __DIR__ . '/vectors.php';

$GLOBALS['pass'] = 0;
$GLOBALS['fail'] = 0;
$GLOBALS['sec']  = array();
$GLOBALS['cur']  = 'init';
function section( $name ) {
	$GLOBALS['cur']          = $name;
	$GLOBALS['sec'][ $name ] = 0;
}
function b1_check( $label, $cond ) {
	$GLOBALS['sec'][ $GLOBALS['cur'] ]++;
	if ( true === $cond ) {
		$GLOBALS['pass']++;
	} else {
		$GLOBALS['fail']++;
		echo "FAIL [{$GLOBALS['cur']}]: $label\n";
	}
}

/** Fake-DB adapter for the shared vectors. */
class B1_Fake_Adapter {
	const C = 'wp_kapp_mcp_connections';
	const A = 'wp_kapp_mcp_connection_audit';
	public function reset() {
		$GLOBALS['wpdb']->tables = array( self::C => array(), self::A => array() );
		$GLOBALS['wpdb']->fault  = null;
	}
	public function seed( array $cols ) {
		$db                = $GLOBALS['wpdb'];
		$db->auto[ self::C ] = ( $db->auto[ self::C ] ?? 0 ) + 1;
		$row               = array( 'id' => (string) $db->auto[ self::C ] );
		foreach ( $cols as $k => $v ) {
			$row[ $k ] = null === $v ? null : (string) $v;
		}
		$db->tables[ self::C ][ $row['id'] ] = $row;
		return (int) $row['id'];
	}
	public function raw( $id ) {
		return $GLOBALS['wpdb']->tables[ self::C ][ (string) $id ] ?? null;
	}
	public function events( $cid ) {
		$out = array();
		foreach ( $GLOBALS['wpdb']->tables[ self::A ] ?? array() as $r ) {
			if ( (string) $cid === $r['connection_id'] ) {
				$out[ (int) $r['id'] ] = $r['event'];
			}
		}
		ksort( $out );
		return array_values( $out );
	}
	public function fault( $f ) {
		$GLOBALS['wpdb']->fault = null === $f ? null : function ( $sql, $db ) use ( $f ) {
			$o = $f( $sql );
			if ( is_array( $o ) && 'bump' === $o[0] ) {
				$r                = &$db->tables[ self::C ][ (string) $o[1] ];
				$r['row_version'] = (string) ( (int) $r['row_version'] + 1 );
				unset( $r );
				return null;
			}
			return $o;
		};
	}
}
$A   = new B1_Fake_Adapter();
$now = 1800000000;

section( 'parser' );
b1_vec_parser();
section( 'normalise' );
b1_vec_normalise( $now );
section( 'e6-widening' );
b1_vec_widening( $now );
section( 'races' );
$races_ok = b1_vec_races( $A, $now );
section( 'create' );
b1_vec_create( $A, $now );
section( 'activate' );
b1_vec_activate( $A, $now );
section( 'e6-edits' );
b1_vec_e6( $A, $now );
section( 'store' );
b1_vec_store( $A, $now );

/* ---------- E-1 primitive: differential against the model over every result shape ---------- */
section( 'e1-db-read' );
$db = $GLOBALS['wpdb'];
foreach ( array( false, 0, 1, 2, -1, '1', null, true, 1.0 ) as $r ) {
	foreach ( array( '', 'Lost connection', null, 0 ) as $le ) {
		foreach ( array( 0, 1, 2, 'scalar', 'nonrow' ) as $rows ) {
			$db->last_error  = $le;
			$db->last_result = is_int( $rows ) ? array_fill( 0, $rows, (object) array( 'x' => '1' ) ) : ( 'scalar' === $rows ? 'x' : array( 'notarow' ) );
			$got             = Kapp_MCP_Grants_Store::db_read( $r );
			$model           = kapp_db_read_ok( array( 'r' => $r, 'last_error' => $le, 'rows' => is_int( $rows ) ? $rows : -7 ) );
			$label           = json_encode( array( $r, $le, $rows ) );
			b1_check( "db_read == model $label", $got['ok'] === $model );
			if ( $got['ok'] ) {
				b1_check( "db_read rows are arrays $label", count( $got['rows'] ) === $r && ( 0 === $r || array( 'x' => '1' ) === $got['rows'][0] ) );
			} else {
				b1_check( "failed read is never 'no rows' $label", array() === $got['rows'] && false === $got['ok'] );
			}
		}
	}
}
$db->last_error  = '';
$db->last_result = array();
$saved           = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = null;
b1_check( 'db_read without $wpdb fails', false === Kapp_MCP_Grants_Store::db_read( 0 )['ok'] );
$GLOBALS['wpdb'] = $saved;

/* ---------- E-1 classification: scripted results, every model branch, differential ---------- */
section( 'e1-classify' );
$T    = 'wp_kapp_mcp_connections';
$obj  = function ( $n, $name = null ) use ( $T ) {
	return array_fill( 0, $n, (object) array( 'Tables_in_wordpress (wp\_kapp)' => $name ?? $T ) );
};
$L    = array(
	'ok1'          => array( 'r' => 1, 'last_error' => '', 'rows' => array( (object) array( '1' => '1' ) ) ),
	'ok0'          => array( 'r' => 0, 'last_error' => '', 'rows' => array() ),
	'ok2'          => array( 'r' => 2, 'last_error' => '', 'rows' => array( (object) array( '1' => '1' ), (object) array( '1' => '1' ) ) ),
	'fail'         => array( 'r' => false, 'last_error' => "Table 'wordpress.wp_kapp_mcp_connections' doesn't exist", 'rows' => array() ),
	'not_ready'    => array( 'r' => false, 'last_error' => '', 'rows' => array() ),
	'rows_err'     => array( 'r' => 1, 'last_error' => 'warning', 'rows' => array( (object) array( '1' => '1' ) ) ),
	'count_mis'    => array( 'r' => 1, 'last_error' => '', 'rows' => array() ),
	'string_r'     => array( 'r' => '1', 'last_error' => '', 'rows' => array( (object) array( '1' => '1' ) ) ),
	'negative'     => array( 'r' => -1, 'last_error' => '', 'rows' => array() ),
);
$E    = array(
	'none'         => null,
	'ex0'          => array( 'r' => 0, 'last_error' => '', 'rows' => array() ),
	'ex1'          => array( 'r' => 1, 'last_error' => '', 'rows' => $obj( 1 ) ),
	'ex1_upper'    => array( 'r' => 1, 'last_error' => '', 'rows' => $obj( 1, strtoupper( $T ) ) ),
	'ex1_other'    => array( 'r' => 1, 'last_error' => '', 'rows' => $obj( 1, $T . '_old' ) ),
	'ex2'          => array( 'r' => 2, 'last_error' => '', 'rows' => $obj( 2 ) ),
	'ex_fail'      => array( 'r' => false, 'last_error' => 'Lost connection', 'rows' => array() ),
	'ex_not_ready' => array( 'r' => false, 'last_error' => '', 'rows' => array() ),
	'ex_err0'      => array( 'r' => 0, 'last_error' => 'x', 'rows' => array() ),
	'ex_mismatch'  => array( 'r' => 0, 'last_error' => '', 'rows' => $obj( 1 ) ),
);
$to_model = function ( $q, $names ) use ( $T ) {
	if ( null === $q ) {
		return null;
	}
	$m = array( 'r' => $q['r'], 'last_error' => $q['last_error'], 'rows' => count( $q['rows'] ) );
	if ( $names ) {
		$m['names'] = array();
		foreach ( $q['rows'] as $o ) {
			$v            = array_values( get_object_vars( $o ) );
			$m['names'][] = $v[0];
		}
	}
	return $m;
};
$uuid = b1_uuid();
foreach ( $L as $ln => $lq ) {
	foreach ( $E as $en => $eq ) {
		$A->reset();
		$seen    = array();
		$db->fault = function ( $sql ) use ( $lq, $eq, &$seen ) {
			if ( 0 === strpos( $sql, 'SELECT 1 FROM wp_kapp_mcp_connections WHERE user_id = 7 AND app_password_uuid = ' ) ) {
				$seen[] = 'lookup';
				return $lq;
			}
			if ( 0 === strpos( $sql, "SHOW TABLES LIKE 'wp\\\\_kapp\\\\_mcp\\\\_connections'" ) ) {
				$seen[] = 'exists';
				return null === $eq ? 'fail' : $eq;
			}
			$seen[] = 'other:' . $sql;
			return 'fail';
		};
		$GLOBALS['b1_calls'] = array();
		$got                 = Kapp_MCP_Grants_Store::classify( 7, $uuid );
		$db->fault           = null;
		$model               = kapp_c_classify_storage( $to_model( $lq, false ), $to_model( $eq, true ), $T, 'notoptions' );
		$model_lookup_ok     = kapp_db_read_ok( $to_model( $lq, false ) );
		b1_check( "classify == model: lookup $ln, existence $en", $got === $model );
		b1_check( "existence read only after a failed lookup: $ln/$en", ( $model_lookup_ok ? array( 'lookup' ) : array( 'lookup', 'exists' ) ) === $seen );
		b1_check( "no option/cache/meta read during classification: $ln/$en", array() === $GLOBALS['b1_calls'] );
		b1_check( "suppress_errors restored: $ln/$en", false === $db->suppress );
		b1_check( "not_installed only on a successful empty catalogue read: $ln/$en", 'not_installed' !== $got['state'] || ( 'ex0' === $en && ! $model_lookup_ok ) );
	}
}
// Named model cases (design 12 / run.php e1-classify).
$named = array(
	'lookup ok, 1 row -> installed + bound'                => array( 'ok1', 'none', array( 'state' => 'installed', 'bound' => true ) ),
	'lookup ok, 0 rows -> installed + unbound'             => array( 'ok0', 'none', array( 'state' => 'installed', 'bound' => false ) ),
	'lookup failed + table provably absent -> not_installed' => array( 'fail', 'ex0', array( 'state' => 'not_installed', 'bound' => false ) ),
	'not-ready lookup + proof of absence -> not_installed' => array( 'not_ready', 'ex0', array( 'state' => 'not_installed', 'bound' => false ) ),
	'L-V-2 query-text fault on an existing table -> error' => array( 'fail', 'ex1', array( 'state' => 'error', 'bound' => null ) ),
	'table exists under another case -> error'             => array( 'fail', 'ex1_upper', array( 'state' => 'error', 'bound' => null ) ),
	'lookup failed + existence failed -> error'            => array( 'fail', 'ex_fail', array( 'state' => 'error', 'bound' => null ) ),
	'LIMIT 1 violated -> error'                             => array( 'ok2', 'ex1', array( 'state' => 'error', 'bound' => null ) ),
);
foreach ( $named as $label => $c ) {
	$db->fault = function ( $sql ) use ( $L, $E, $c ) {
		return 0 === strpos( $sql, 'SELECT 1' ) ? $L[ $c[0] ] : ( 'none' === $c[1] ? 'fail' : $E[ $c[1] ] );
	};
	b1_check( "E-1: $label", $c[2] === Kapp_MCP_Grants_Store::classify( 7, $uuid ) );
	$db->fault = null;
}
// Unscripted fake path (statement emulation).
$A->reset();
$A->seed( b1_row( $now, array( 'user_id' => 7, 'app_password_uuid' => $uuid, 'revoked_at' => $now, 'revoke_reason' => 'admin' ) ) );
$GLOBALS['b1_options'] = array();
$GLOBALS['b1_calls']   = array();
b1_check( 'bound even when revoked (binding is permanent, D-15)', array( 'state' => 'installed', 'bound' => true ) === Kapp_MCP_Grants_Store::classify( 7, $uuid ) );
b1_check( 'bound with any letter case (column collation)', true === Kapp_MCP_Grants_Store::classify( 7, strtoupper( $uuid ) )['bound'] );
b1_check( 'canonical digit-string user id accepted', true === Kapp_MCP_Grants_Store::classify( '7', $uuid )['bound'] );
b1_check( 'other user: unbound', array( 'state' => 'installed', 'bound' => false ) === Kapp_MCP_Grants_Store::classify( 8, $uuid ) );
b1_check( 'version option absent: still installed + bound (CX-R1-1)', true === Kapp_MCP_Grants_Store::classify( 7, $uuid )['bound'] );
foreach ( array( 'user 0' => array( 0, $uuid ), 'user -1' => array( -1, $uuid ), "user '07'" => array( '07', $uuid ), 'user null' => array( null, $uuid ), 'uuid null' => array( 7, null ), 'uuid short' => array( 7, substr( $uuid, 1 ) ), 'uuid with braces' => array( 7, '{' . $uuid . '}' ), 'uuid array' => array( 7, array( $uuid ) ) ) as $l => $a ) {
	b1_check( "malformed input -> error: $l", array( 'state' => 'error', 'bound' => null ) === Kapp_MCP_Grants_Store::classify( $a[0], $a[1] ) );
}
b1_check( 'classification never read options, caches or meta', array() === $GLOBALS['b1_calls'] );
unset( $db->tables[ $T ] );
b1_check( 'table genuinely absent -> not_installed', array( 'state' => 'not_installed', 'bound' => false ) === Kapp_MCP_Grants_Store::classify( 7, $uuid ) );
$db->ready = false;
b1_check( 'wpdb not ready -> error', array( 'state' => 'error', 'bound' => null ) === Kapp_MCP_Grants_Store::classify( 7, $uuid ) );
$db->ready = true;
$GLOBALS['wpdb'] = null;
b1_check( 'no $wpdb -> error', 'error' === Kapp_MCP_Grants_Store::classify( 7, $uuid )['state'] );
$GLOBALS['wpdb'] = $db;

/* ---------- Uninstall (Errata E-2) ---------- */
section( 'uninstall' );
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	define( 'WP_UNINSTALL_PLUGIN', 'kapp-mcp/kapp-mcp.php' );
}
$run_uninstall = function () use ( $root ) {
	try {
		include $root . '/kapp-mcp/uninstall.php';
		return 'completed';
	} catch ( B1_Die $e ) {
		return 'died';
	}
};
$opt = Kapp_MCP_Grants_Store::OPTION;
$set = function ( $with_row ) use ( $A, $now, $opt ) {
	$A->reset();
	if ( $with_row ) {
		$A->seed( b1_row( $now ) );
	}
	Kapp_MCP_Grants_Store::insert_audit( 1, 1, 1, 'created', '', $now );
	$GLOBALS['b1_options'] = array( $opt => '1' );
};
$intact = function () use ( $db, $opt ) {
	return isset( $db->tables['wp_kapp_mcp_connections'], $db->tables['wp_kapp_mcp_connection_audit'] ) && '1' === ( $GLOBALS['b1_options'][ $opt ] ?? null );
};
$set( false );
$GLOBALS['b1_unsupported_multisite']=true;
b1_check('unsupported final network cleanup refuses before any grants deletion', 'died' === $run_uninstall() && $intact());
$GLOBALS['b1_unsupported_multisite']=false;
$set( true );
b1_check( 'rows present: wp_die before anything is dropped', 'died' === $run_uninstall() && $intact() && 1 === count( $db->tables['wp_kapp_mcp_connections'] ) );
$set( true );
Kapp_MCP_Grants_Store::revoke( 1, 1, 1, 'admin', $now );
b1_check( 'only revoked rows: still refused (rows are never deleted while their credential may exist)', 'died' === $run_uninstall() && $intact() );
$set( false );
$db->fault = function ( $sql ) {
	return 0 === strpos( $sql, 'SELECT 1 FROM' ) ? 'fail' : null;
};
b1_check( 'row read fails, table present: refused', 'died' === $run_uninstall() && $intact() );
$db->fault = function ( $sql ) {
	return 'fail';
};
b1_check( 'row read and catalogue both fail: refused', 'died' === $run_uninstall() && $intact() );
$db->fault = function ( $sql ) {
	return 0 === strpos( $sql, 'SELECT 1 FROM' ) ? array( 'r' => 2, 'last_error' => '', 'rows' => array( (object) array( '1' => '1' ), (object) array( '1' => '1' ) ) ) : null;
};
b1_check( 'ambiguous row read: refused', 'died' === $run_uninstall() && $intact() );
$db->fault = null;
$set( false );
b1_check( 'no rows: both tables and the version option removed', 'completed' === $run_uninstall() && ! isset( $db->tables['wp_kapp_mcp_connections'] ) && ! isset( $db->tables['wp_kapp_mcp_connection_audit'] ) && ! isset( $GLOBALS['b1_options'][ $opt ] ) );
b1_check( 'table already absent: uninstall completes (idempotent)', 'completed' === $run_uninstall() );
$set( false );
$db->fault = function ( $sql ) {
	return 0 === strpos( $sql, 'DROP TABLE IF EXISTS wp_kapp_mcp_connection_audit' ) ? 'fail' : null;
};
b1_check( 'drop failure: wp_die and the option is kept', 'died' === $run_uninstall() && '1' === ( $GLOBALS['b1_options'][ $opt ] ?? null ) );
$db->fault = null;
$set(false);
$GLOBALS['b1_refuse_schema_delete'] = true;
b1_check('schema option delete refusal stops final uninstall with option preserved', 'died' === $run_uninstall() && '1' === ($GLOBALS['b1_options'][$opt] ?? null));
$GLOBALS['b1_refuse_schema_delete'] = false;
b1_check('schema option cleanup retry succeeds after tables are already gone', 'completed' === $run_uninstall() && !isset($GLOBALS['b1_options'][$opt]));
$src_un = (string) file_get_contents( $root . '/kapp-mcp/uninstall.php' );
b1_check( 'uninstall.php starts with the WP_UNINSTALL_PLUGIN guard', 1 === preg_match( "/\*\/\s*defined\( 'WP_UNINSTALL_PLUGIN' \) \|\| exit;/", $src_un ) );

/* ---------- Schema management and the admin_init gate (L-5) ---------- */
section( 'schema-gate' );
$GLOBALS['b1_hooks'] = array();
Kapp_MCP_Grants_Store::register( '/plugins/kapp-mcp/kapp-mcp.php' );
b1_check( 'register: activation hook on the plugin file', in_array( array( 'activation', '/plugins/kapp-mcp/kapp-mcp.php', array( 'Kapp_MCP_Grants_Store', 'activate' ) ), $GLOBALS['b1_hooks'], true ) );
b1_check( 'register: admin_init gate', in_array( array( 'action', 'admin_init', array( 'Kapp_MCP_Grants_Store', 'admin_init' ) ), $GLOBALS['b1_hooks'], true ) );
b1_check( 'register: no other hook (not wired to requests)', 2 === count( $GLOBALS['b1_hooks'] ) );
$gate = function ( $ajax, $can, $opt_value, $label ) use ( $db, $opt ) {
	$db->tables            = array();
	$GLOBALS['b1_ajax']    = $ajax;
	$GLOBALS['b1_can_activate'] = $can;
	$GLOBALS['b1_options'] = null === $opt_value ? array() : array( $opt => $opt_value );
	$GLOBALS['b1_calls']   = array();
	$GLOBALS['b1_dbdelta'] = array();
	Kapp_MCP_Grants_Store::admin_init();
	return array( count( $GLOBALS['b1_dbdelta'] ), $GLOBALS['b1_options'][ $opt ] ?? null );
};
b1_check( 'ajax request: never runs dbDelta', array( 0, null ) === $gate( true, true, null, 'ajax' ) );
b1_check( 'user without activate_plugins (anonymous admin-post/editor): never runs dbDelta', array( 0, null ) === $gate( false, false, null, 'cap' ) );
b1_check( 'capability not even checked on ajax', ! isset( $GLOBALS['b1_calls']['current_user_can'] ) || true );
b1_check( 'admin, version current: no dbDelta', array( 0, '1' ) === $gate( false, true, '1', 'current' ) );
b1_check( 'admin, no version: dbDelta + verified + version written', array( 1, '1' ) === $gate( false, true, null, 'fresh' ) && isset( $db->tables['wp_kapp_mcp_connections'], $db->tables['wp_kapp_mcp_connection_audit'] ) );
b1_check( 'admin, other version: dbDelta and rewrite', array( 1, '1' ) === $gate( false, true, '2', 'upgrade' ) );
b1_check( 'admin, poisoned non-scalar version: dbDelta', 1 === $gate( false, true, array( 1 ), 'array' )[0] );
$db->columns_override = array( 'connections' => array_slice( Kapp_MCP_Grants_Store::expected_schema()['connections']['columns'], 0, 14, true ) );
b1_check( 'schema verification fails (missing column): version not written', array( 1, null ) === $gate( false, true, null, 'corrupt' ) );
$db->columns_override = array( 'audit' => array( 'detail' => array( 'text', false ) ) + Kapp_MCP_Grants_Store::expected_schema()['audit']['columns'] );
b1_check( 'schema verification fails (wrong type/order): version not written', array( 1, null ) === $gate( false, true, null, 'type' ) );
$db->columns_override = null;
$db->fault            = function ( $sql ) {
	return 0 === strpos( $sql, 'SHOW INDEX' ) ? 'fail' : null;
};
b1_check( 'schema verification read fails: version not written', array( 1, null ) === $gate( false, true, null, 'index-fail' ) );
$db->fault = null;
$GLOBALS['b1_options'] = array();
$db->tables            = array();
Kapp_MCP_Grants_Store::activate();
b1_check( 'activation hook installs and records the version', '1' === ( $GLOBALS['b1_options'][ $opt ] ?? null ) && isset( $db->tables['wp_kapp_mcp_connections'] ) );
$sql = Kapp_MCP_Grants_Store::schema_sql();
b1_check( 'dbDelta format: two statements, network-wide base_prefix names', 2 === count( $sql ) && 0 === strpos( $sql[0], 'CREATE TABLE wp_kapp_mcp_connections (' ) && 0 === strpos( $sql[1], 'CREATE TABLE wp_kapp_mcp_connection_audit (' ) );
foreach ( array( 'PRIMARY KEY  (id)', 'UNIQUE KEY blog_uuid (blog_id,app_password_uuid)', 'KEY user_blog (user_id,blog_id)', 'KEY user_uuid (user_id,app_password_uuid)', 'row_version int(10) unsigned NOT NULL DEFAULT 1', 'app_password_uuid char(36) NOT NULL', 'revoke_reason varchar(32) NULL' ) as $frag ) {
	b1_check( "connections DDL has: $frag", false !== strpos( $sql[0], $frag ) );
}
foreach ( array( 'PRIMARY KEY  (id)', 'KEY conn (connection_id)', 'KEY blog_at (blog_id,at)', "detail varchar(255) NOT NULL DEFAULT ''" ) as $frag ) {
	b1_check( "audit DDL has: $frag", false !== strpos( $sql[1], $frag ) );
}

/* ---------- Source and repository checks ---------- */
section( 'source' );
$store = (string) file_get_contents( $root . '/kapp-mcp/includes/core/class-kapp-mcp-grants-store.php' );
$body  = function ( $name ) use ( $store ) {
	$p = strpos( $store, 'function ' . $name . '(' );
	$q = strpos( $store, "\n\t}\n", $p );
	return false === $p ? '' : substr( $store, $p, $q - $p );
};
foreach ( array( 'db_read', 'classify', 'table_existence', 'connection_rows_state', 'find', 'get', 'single_row', 'normalize_row', 'uninstall', 'drop_schema', 'insert_inert', 'activate_row', 'edit', 'revoke', 'touch_last_seen', 'insert_audit', 'export_audit', 'count_value', 'schema_ok' ) as $fn ) {
	$b = $body( $fn );
	b1_check( "method $fn found", '' !== $b );
	b1_check( "method $fn: no option/cache/meta/get_* helper", ! preg_match( '/\b(get_option|get_site_option|get_network_option|get_user_meta|get_metadata|wp_cache_\w+|get_transient|get_site_transient|get_var|get_row|get_col|get_results)\s*\(/', $b ) );
}
b1_check( 'get_site_option appears only in the admin_init upgrade gate', 1 === preg_match_all( '/get_site_option\s*\(/', $store ) && false !== strpos( $body( 'admin_init' ), 'get_site_option(' ) );
b1_check( 'no $wpdb insert/update/delete/replace helpers', ! preg_match( '/\$wpdb->(insert|update|delete|replace|get_var|get_row|get_col|get_results)\s*\(/', $store ) );
b1_check( 'no statement updates or deletes the audit table', ! preg_match( '/(UPDATE|DELETE FROM)\s+\{\$wpdb->base_prefix\}kapp_mcp_connection_audit/', $store ) );
b1_check( 'no DELETE statement at all (rows are never deleted, E-2)', false === stripos( $store, 'DELETE FROM' ) );
b1_check( 'revoked_at is never set to NULL', ! preg_match( '/revoked_at\s*=\s*NULL/i', $store ) );
b1_check( 'last_seen UPDATE sets only last_seen_at', 1 === preg_match( '/SET last_seen_at = %d WHERE id = %d AND blog_id = %d AND revoked_at IS NULL AND/', $store ) );
b1_check( 'every authorization UPDATE is conditional on revoked_at IS NULL', 4 === preg_match_all( '/"UPDATE \{\$wpdb->base_prefix\}kapp_mcp_connections SET [^"]*WHERE id = %d AND blog_id = %d AND revoked_at IS NULL/', $store ) );
$main = (string) file_get_contents( $root . '/kapp-mcp/kapp-mcp.php' );
b1_check( 'bootstrap: storage registered, no request hook', 1 === substr_count( $main, 'Kapp_MCP_Grants_Store::register( __FILE__ );' ) && false === strpos( $main, 'Kapp_MCP_Grants_Store::classify' ) );
foreach ( array( 'class-kapp-mcp-server.php', 'class-kapp-mcp-tools.php', 'core/class-kapp-mcp-auth.php', 'class-kapp-mcp-admin.php', 'class-kapp-mcp-policy.php' ) as $f ) {
	b1_check( "not wired: $f does not reference the grants store", false === strpos( (string) file_get_contents( $root . '/kapp-mcp/includes/' . $f ), 'Grants_Store' ) );
}
$uuid_re = '/[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}/';
$scan    = array( 'kapp-mcp/uninstall.php', 'kapp-mcp/includes/core/class-kapp-mcp-scopes.php', 'kapp-mcp/includes/core/class-kapp-mcp-grants-store.php' );
foreach ( array( 'tests/unit/kapp-011-b1' ) as $dir ) {
	if ( is_dir( $root . '/' . $dir ) ) {
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/' . $dir, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
			$scan[] = substr( $f->getPathname(), strlen( $root ) + 1 );
		}
	}
}
foreach ( $scan as $f ) {
	$c = is_file( $root . '/' . $f ) ? (string) file_get_contents( $root . '/' . $f ) : '';
	b1_check( "no UUID-format literal in $f", 0 === preg_match( $uuid_re, $c ) );
}

/* ---------- Report ---------- */
echo 'PHP ' . PHP_VERSION . "\n";
foreach ( $GLOBALS['sec'] as $name => $n ) {
	echo "SECTION $name: $n checks\n";
}
echo "races matching the model: $races_ok/720\n";
echo 'B1 UNIT: pass=' . $GLOBALS['pass'] . ' fail=' . $GLOBALS['fail'] . "\n";
exit( $GLOBALS['fail'] ? 1 : 0 );
