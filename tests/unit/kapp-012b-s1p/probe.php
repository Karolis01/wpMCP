<?php
/**
 * Process-isolated option graph probe (fake WordPress, no DB, no network).
 *
 * Runs ONE case per process so hostile graphs (cycles, depth, huge arrays) cannot
 * exhaust a shared runtime. Uses only API common to the unmodified integration base
 * and the port (Kapp_MCP_Tools::{search_options,get_option,update_option,restore_snapshot},
 * Kapp_MCP_Policy::{strip_sensitive,contains_sensitive,carry_sensitive}), so the same
 * cases reproduce R1-QA03 on the base and prove the refusals on the port.
 *
 * Usage: php probe.php --list | php probe.php <case>
 * Prints one JSON line. Exit 0 = expected S1 behaviour (OK), 3 = deviation (BAD).
 * Run with caps via run-probe.sh (memory_limit=32M, timeout 10 s, no network).
 */
error_reporting( E_ALL );
ini_set( 'display_errors', '1' );
define( 'ABSPATH', dirname( __DIR__ ) . '/fakewp/' );
require dirname( __DIR__, 2 ) . '/harness.php';
// v0.2 adaptation: settings writes are off by default (S1) and need confirm=true (S8);
// this probe acts as a confirming client with the settings category enabled.
$GLOBALS['options']['kapp_mcp_write_policy'] = array( 'settings' );

$GLOBALS['s1p_calls'] = array();
/** Record a magic/serialization hook call. */
function s1p_magic( $m ) {
	$GLOBALS['s1p_calls'][] = $m;
}
/** Sentinel opaque class: every hook records itself. */
class S1P_Spy implements JsonSerializable {
	private $api_key = 'S1P-PRIV' . '-SYNTH-1';
	protected $state = 'S1P-PROT' . '-SYNTH-2';
	public $name     = 'visible';
	public function __get( $n ) { s1p_magic( '__get' ); return null; }
	public function __set( $n, $v ) { s1p_magic( '__set' ); }
	public function __isset( $n ) { s1p_magic( '__isset' ); return false; }
	public function __unset( $n ) { s1p_magic( '__unset' ); }
	public function __toString() { s1p_magic( '__toString' ); return 'x'; }
	public function __sleep() { s1p_magic( '__sleep' ); return array( 'name' ); }
	public function __debugInfo() { s1p_magic( '__debugInfo' ); return array(); }
	public function __clone() { s1p_magic( '__clone' ); }
	#[\ReturnTypeWillChange]
	public function jsonSerialize() { s1p_magic( 'jsonSerialize' ); return array(); }
}
/** Plain opaque class with private/protected state and no hooks. */
class S1P_Plain {
	private $api_key   = 'S1P-PRIV' . '-SYNTH-3';
	protected $secret  = 'S1P-PROT' . '-SYNTH-4';
	public $name       = 'n';
}
/** stdClass subclass (not plain). */
class S1P_SubStd extends stdClass {}

/** Bounded test-side fingerprint (casts objects; never calls hooks). */
function s1p_fp( $v, $d = 0, &$n = 0 ) {
	if ( ++$n > 6000 || $d > 40 ) {
		return '~';
	}
	if ( is_object( $v ) ) {
		$s = 'O' . get_class( $v ) . '#' . spl_object_id( $v ) . '{';
		foreach ( (array) $v as $k => $c ) {
			$s .= str_replace( "\0", '\\0', (string) $k ) . '=' . s1p_fp( $c, $d + 1, $n ) . ';';
		}
		return $s . '}';
	}
	if ( is_array( $v ) ) {
		$s = 'A{';
		foreach ( $v as $k => $c ) {
			$s .= $k . '=' . s1p_fp( $c, $d + 1, $n ) . ';';
		}
		return $s . '}';
	}
	return is_resource( $v ) ? 'R' : gettype( $v ) . ':' . var_export( is_float( $v ) && ! is_finite( $v ) ? (string) $v : $v, true );
}
function s1p_chain( $n ) {
	$v = 1;
	for ( $i = 0; $i < $n; ++$i ) {
		$v = array( $v );
	}
	return $v;
}
function s1p_snaps() {
	return count( array_filter( $GLOBALS['posts'], function ( $p ) { return 'kapp_mcp_snapshot' === $p->post_type; } ) );
}

/* Graph builders. 'ok' graphs are supported; everything else must be refused. */
$graphs = array(
	'opaque_spy_root'      => function () { return new S1P_Spy(); },
	'opaque_plain_root'    => function () { return new S1P_Plain(); },
	'opaque_nested'        => function () { return array( 'branch' => new S1P_Plain(), 'visible' => 1 ); },
	'opaque_spy_nested'    => function () { return array( 'visible' => 1, 'cfg' => (object) array( 'x' => array( new S1P_Spy() ) ) ); },
	'opaque_under_hidden'  => function () { return array( 'api_key' => new S1P_Spy(), 'visible' => 1 ); },
	'substd'               => function () { return array( 'visible' => 1, 's' => new S1P_SubStd() ); },
	'incomplete'           => function () { return array( 'visible' => 1, 'x' => unserialize( 'O:13:"S1PNoSuchCls1":1:{s:7:"api_key";s:3:"abc";}' ) ); },
	'internal_arrayobject' => function () { return array( 'visible' => 1, 'x' => new ArrayObject( array( 'a' => 1 ) ) ); },
	'closure'              => function () { return array( 'visible' => 1, 'x' => function () { s1p_magic( 'closure' ); } ); },
	'resource'             => function () { return array( 'visible' => 1, 'r' => fopen( 'php://memory', 'r' ) ); },
	'float_inf'            => function () { return array( 'visible' => 1, 'f' => INF ); },
	'float_nan'            => function () { return array( 'visible' => 1, 'f' => NAN ); },
	'cycle_object'         => function () { $o = new stdClass(); $o->visible = 1; $o->api_key = 'S1P-HID'; $o->self = $o; return array( 'visible' => 1, 'o' => $o ); },
	'cycle_array'          => function () { $a = array( 'visible' => 1, 'api_key' => 'S1P-HID' ); $a['self'] = &$a; return $a; },
	'cycle_mixed'          => function () { $o = new stdClass(); $o->a = array( 'b' => array( $o ) ); return array( 'visible' => 1, 'o' => $o ); },
	'depth_33'             => function () { return array( 'visible' => 1, 'd' => s1p_chain( 32 ) ); },
	'nodes_4097'           => function () { $a = array_fill( 0, 4095, 0 ); $a['visible'] = 1; return $a; },
	'nodes_200k'           => function () { $a = array_fill( 0, 200000, 0 ); $a['visible'] = 1; return $a; },
	'ok_depth_32'          => function () { return array( 'visible' => 1, 'd' => s1p_chain( 31 ) ); },
	'ok_nodes_4096'        => function () { $a = array_fill( 0, 4094, 0 ); $a['visible'] = 1; return $a; },
	'ok_mixed_hidden'      => function () { return array( 'visible' => 1, 'svc' => (object) array( 'url' => 'u', 'api_key' => 'S1P-HID' . '-SYNTH-5', 'opts' => array( 'n' => 0, 'f' => 1.5, 'z' => '', 'b' => false, 'u' => null ) ) ); },
);
$ops   = array( 'get', 'getpath', 'search', 'replace', 'pathwrite', 'delete', 'restore', 'incoming' );
$cases = array();
foreach ( $graphs as $g => $b ) {
	foreach ( $ops as $op ) {
		$cases[ "$g-$op" ] = array( $g, $op );
	}
}
// Read redaction must never write through PHP references held by the stored graph.
$cases['redact-array-refs']  = array( 'refs_array', 'get' );
$cases['redact-object-refs'] = array( 'refs_object', 'get' );
$cases['redact-shared-std']  = array( 'shared_std', 'get' );
// Path write THROUGH an opaque branch (012a path_set replaces non-arrays with array()).
$cases['opaque_nested-pathinto'] = array( 'opaque_nested', 'pathinto' );
$cases['opaque_spy_nested-pathinto'] = array( 'opaque_spy_nested', 'pathinto' );
// Final merged graph bounds: each part is within bounds, the merge is not.
$cases['merged-depth-33']     = array( 'merge_depth', 'mergedepth33' );
$cases['ok_merged-depth-32']  = array( 'merge_depth', 'mergedepth32' );
$cases['merged-nodes-4097']   = array( 'merge_nodes', 'mergenodes4097' );
$cases['ok_merged-nodes-4096'] = array( 'merge_nodes', 'mergenodes4096' );

if ( '--list' === ( $argv[1] ?? '' ) ) {
	echo implode( "\n", array_keys( $cases ) ), "\n";
	exit( 0 );
}
$case = $argv[1];
list( $g, $op ) = $cases[ $case ];
$name = 'et_divi';

$GLOBALS['options'][ $name ] = array( 'visible' => 0 );
$base_snap = Kapp_MCP_Tools::update_option( array( 'confirm' => true, 'name' => $name, 'value' => array( 'visible' => 0 ) ) );
$base_snap = is_array( $base_snap ) ? $base_snap['snapshot_id'] : 0;

if ( 'refs_array' === $g ) {
	$leaf  = array( 'api_key' => 'S1P-REF' . '-SYNTH-6', 'k' => 1 );
	$graph = array( 'a' => &$leaf, 'b' => array( 'token' => 'S1P-REF' . '-SYNTH-7', 'c' => &$leaf ) );
} elseif ( 'refs_object' === $g ) {
	$leaf     = array( 'auth' => 'S1P-REF' . '-SYNTH-8', 'k' => 1 );
	$o        = new stdClass();
	$o->arr   = &$leaf;
	$graph    = array( 'o' => $o, 'l' => &$leaf );
} elseif ( 'merge_depth' === $g ) {
	$graph = array( 'visible' => 0 );
} elseif ( 'merge_nodes' === $g ) {
	$graph = array( 'visible' => 0, 'big' => array_fill( 0, 3000, 0 ) );
} elseif ( 'shared_std' === $g ) {
	$s     = (object) array( 'password' => 'S1P-REF' . '-SYNTH-9', 'v' => 1 );
	$graph = array( 'a' => $s, 'b' => (object) array( 's' => $s ) );
} else {
	$graph = $graphs[ $g ]();
}
$supported = 0 === strpos( $g, 'ok_' ) || 0 === strpos( $case, 'ok_' ) || in_array( $g, array( 'refs_array', 'refs_object', 'shared_std' ), true );
if ( 'incoming' === $op ) {
	$stored_before = array( 'visible' => 0 );
} else {
	$GLOBALS['options'][ $name ] = $graph;
}
$fp_before = s1p_fp( $GLOBALS['options'][ $name ] );
$snaps     = s1p_snaps();
$GLOBALS['s1p_calls'] = array();
$t0 = microtime( true );
switch ( $op ) {
	case 'get':
		$r = Kapp_MCP_Tools::get_option( array( 'name' => $name ) );
		break;
	case 'getpath':
		$r = Kapp_MCP_Tools::get_option( array( 'name' => $name, 'path' => 'visible' ) );
		break;
	case 'search':
		$r = Kapp_MCP_Tools::search_options( array( 'pattern' => 'et_divi' ) );
		break;
	case 'replace':
		$r = Kapp_MCP_Tools::update_option( array( 'confirm' => true, 'name' => $name, 'value' => array( 'visible' => 2 ) ) );
		break;
	case 'pathwrite':
		$r = Kapp_MCP_Tools::update_option( array( 'confirm' => true, 'name' => $name, 'path' => 'visible', 'value' => 2 ) );
		break;
	case 'delete':
		$r = Kapp_MCP_Tools::update_option( array( 'confirm' => true, 'name' => $name, 'delete' => true ) );
		break;
	case 'restore':
		// v0.2 S7: the stored graph differs from the sealed post-write state, so the
		// client acknowledges it with the current token (computed only for supported graphs).
		$r = Kapp_MCP_Tools::restore_snapshot( array( 'snapshot_id' => $base_snap, 'confirm' => true, 'expected_modified' => $supported ? Kapp_MCP_Snapshots::token( 'option', $name ) : 'unsupported' ) );
		break;
	case 'incoming':
		$r = Kapp_MCP_Tools::update_option( array( 'confirm' => true, 'name' => $name, 'value' => $graph ) );
		break;
	case 'pathinto':
		$r = Kapp_MCP_Tools::update_option( array( 'confirm' => true, 'name' => $name, 'path' => 'opaque_nested' === $g ? 'branch.name' : 'cfg.x', 'value' => 'v' ) );
		break;
	case 'mergedepth33':
	case 'mergedepth32':
		// 20 path segments (root->leaf edges 20) plus a value whose leaf is 13 or 12 edges deeper.
		$r = Kapp_MCP_Tools::update_option( array( 'confirm' => true, 'name' => $name, 'path' => implode( '.', array_fill( 0, 20, 'p' ) ), 'value' => s1p_chain( 'mergedepth33' === $op ? 13 : 12 ) ) );
		break;
	case 'mergenodes4097':
	case 'mergenodes4096':
		// Stored 3003 nodes; incoming list of n items adds 1 + n nodes under key 'add'.
		$r = Kapp_MCP_Tools::update_option( array( 'confirm' => true, 'name' => $name, 'path' => 'add', 'value' => array_fill( 0, 'mergenodes4097' === $op ? 1093 : 1092, 0 ) ) );
		break;
}
$ms    = round( ( microtime( true ) - $t0 ) * 1000, 2 );
$magic = $GLOBALS['s1p_calls'];
// Response encoding as the server does it (may invoke jsonSerialize on opaque leaks).
$GLOBALS['s1p_calls'] = array();
$text  = is_wp_error( $r ) ? '' : (string) json_encode( $r, JSON_PARTIAL_OUTPUT_ON_ERROR );
$enc_magic = $GLOBALS['s1p_calls'];
$res = array(
	'case'  => $case,
	'php'   => PHP_VERSION,
	'ms'    => $ms,
	'peak'  => memory_get_peak_usage( true ),
	'magic' => array_merge( $magic, $enc_magic ),
);
if ( is_wp_error( $r ) ) {
	$d             = $r->get_error_data();
	$res['result'] = 'refused';
	$res['code']   = $r->get_error_code();
	$res['reason'] = is_array( $d ) ? ( $d['reason'] ?? null ) : null;
	$res['msg']    = $r->get_error_messages()[0];
} else {
	$res['result'] = 'value';
	$res['leak']   = (bool) preg_match( '/S1P-(PRIV|PROT|HID|REF)/', $text );
}
$fp_after                = s1p_fp( $GLOBALS['options'][ $name ] ?? null );
$res['stored_unchanged'] = ( $fp_after === $fp_before );
if ( false !== strpos( $fp_before, 'S1P-PRIV' ) ) {
	// Opaque private/protected state: does it survive in the stored option and in the undo snapshot?
	$res['stored_keeps_private'] = false !== strpos( $fp_after, 'S1P-PRIV' );
	if ( s1p_snaps() > $snaps ) {
		$last = end( $GLOBALS['posts'] );
		$res['undo_keeps_private'] = false !== strpos( base64_decode( $last->post_content ), 'S1P-PRIV' );
	}
}
$res['snap_delta']       = s1p_snaps() - $snaps;
if ( 'incoming' === $op ) {
	$res['stored_unchanged'] = ( array( 'visible' => 0 ) === ( $GLOBALS['options'][ $name ] ?? null ) );
}
$writes = ! in_array( $op, array( 'get', 'getpath', 'search' ), true );
if ( 'ok_mixed_hidden-incoming' === $case ) {
	// A supported graph that carries a hidden key is refused by the 0.2 hidden-key rule (now for stdClass too).
	$ok = 'refused' === $res['result'] && 'forbidden' === $res['code'] && $res['stored_unchanged'] && 0 === $res['snap_delta'] && array() === $res['magic'];
} elseif ( $supported ) {
	$ok = 'value' === $res['result'] && empty( $res['leak'] ) && array() === $res['magic'];
	if ( ! $writes ) {
		$ok = $ok && $res['stored_unchanged'] && 0 === $res['snap_delta'];
	} else {
		$ok = $ok && 1 === $res['snap_delta'];
	}
} else {
	$ok = 'refused' === $res['result'] && 'forbidden' === $res['code'] && 'unsupported_shape' === $res['reason']
		&& $res['stored_unchanged'] && 0 === $res['snap_delta'] && array() === $res['magic']
		&& ! preg_match( '/S1P|Spy|Plain|SubStd|NoSuch|ArrayObject/', $res['msg'] );
}
$res['verdict'] = $ok ? 'OK' : 'BAD';
echo json_encode( $res, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR ), "\n";
exit( $ok ? 0 : 3 );
