<?php
/**
 * Transport decision table (fake WordPress, simulated server facts only).
 *
 * Run: php tests/unit/kapp-011-a2/run.php   Exit: 0 = all passed.
 * The orchestrator starts one worker per KAPP_MCP_ALLOW_INSECURE_LOCAL state,
 * because a PHP constant cannot be undefined; everything else is varied in-process.
 * Expectations come from the explicit tables below, not from the product code.
 */

error_reporting( E_ALL );
ini_set( 'display_errors', '1' );

const A2_CONSTANT_STATES = array( 'absent', 'true', 'false', 'int1', 'string-true', 'string-1' );

if ( ! isset( $argv[1] ) ) {
	$fails = 0;
	$total = 0;
	foreach ( A2_CONSTANT_STATES as $state ) {
		$out = array();
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' ' . escapeshellarg( $state ) . ' 2>&1', $out, $rc );
		foreach ( $out as $line ) {
			echo $line . "\n";
		}
		$pass     = count( preg_grep( '/^PASS /', $out ) );
		$fail     = count( preg_grep( '/^FAIL /', $out ) );
		$complete = array_values( preg_grep( '/^worker-complete .* checks=[0-9]+ failures=0$/', $out ) );
		$total   += $complete ? (int) preg_replace( '/^.* checks=([0-9]+) .*$/', '$1', $complete[0] ) : 0;
		if ( 0 !== $rc || 0 !== $fail || 0 === $pass || ! $complete ) {
			echo "FAIL worker constant=$state exit=$rc pass=$pass fail=$fail\n";
			++$fails;
		}
		$fails += $fail;
	}
	echo 'checks=' . $total . ' failures=' . $fails . "\n";
	exit( $fails ? 1 : 0 );
}

/* ------------------------------ worker ------------------------------ */
$state = $argv[1];
require dirname( __DIR__, 2 ) . '/harness.php';
function wp_verify_nonce( $nonce, $action ) { return 'valid' === $nonce && 'wp_rest' === $action; }

$constant_values = array(
	'true'        => true,
	'false'       => false,
	'int1'        => 1,
	'string-true' => 'true',
	'string-1'    => '1',
);
if ( isset( $constant_values[ $state ] ) ) {
	define( 'KAPP_MCP_ALLOW_INSECURE_LOCAL', $constant_values[ $state ] );
} elseif ( 'absent' !== $state ) {
	echo "FAIL unknown constant state\n";
	exit( 1 );
}
$constant_on = 'true' === $state;

/** Counts body access; a denied request must never read it. */
class A2_Request extends WP_REST_Request {
	public $reads = 0;
	private $params = array();
	public function get_body() {
		++$this->reads;
		return parent::get_body();
	}
	public function get_param( $key ) { return $this->params[ $key ] ?? null; }
	public function set_param( $key, $value ) { $this->params[ $key ] = $value; }
}

$fails  = 0;
$passes = 0;
function a2_check( $label, $ok, $info = '' ) {
	global $fails, $passes;
	if ( $ok ) {
		++$passes;
		return;
	}
	echo 'FAIL ' . $label . ( '' === $info ? '' : ' :: ' . $info ) . "\n";
	++$fails;
}
function a2_pass_line( $label, $ok ) {
	global $fails, $passes;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$ok ? ++$passes : ++$fails;
}

const A2_SPOOF = array(
	'HTTP_X_FORWARDED_PROTO' => 'https',
	'HTTP_X_FORWARDED_SSL'   => 'on',
	'HTTP_FRONT_END_HTTPS'   => 'on',
	'HTTP_X_FORWARDED_PORT'  => '443',
	'HTTP_FORWARDED'         => 'for=127.0.0.1;proto=https;host=localhost',
	'HTTP_X_FORWARDED_FOR'   => '127.0.0.1',
	'HTTP_X_REAL_IP'         => '127.0.0.1',
	'HTTP_CLIENT_IP'         => '127.0.0.1',
	'HTTP_X_FORWARDED_HOST'  => 'localhost',
	'HTTP_HOST'              => 'localhost',
);

/** Server transport facts. True rows mirror core is_ssl() semantics. */
const A2_SSL = array(
	'https-on'           => array( true, array( 'HTTPS' => 'on' ) ),
	'https-ON'           => array( true, array( 'HTTPS' => 'ON' ) ),
	'https-1'            => array( true, array( 'HTTPS' => '1' ) ),
	'port-443'           => array( true, array( 'SERVER_PORT' => '443' ) ),
	'https-off'          => array( false, array( 'HTTPS' => 'off' ) ),
	'https-off-port-443' => array( false, array( 'HTTPS' => 'off', 'SERVER_PORT' => '443' ) ),
	'https-0'            => array( false, array( 'HTTPS' => '0' ) ),
	'none-port-80'       => array( false, array( 'SERVER_PORT' => '80' ) ),
);
const A2_ENV = array(
	'local'       => true,
	'development' => true,
	'staging'     => false,
	'production'  => false,
	'Local'       => false,
	''            => false,
);
function a2_peers() {
	return array(
		array( '127.0.0.1', true ),
		array( '127.0.0.2', true ),
		array( '127.1.2.3', true ),
		array( '127.255.255.254', true ),
		array( '::1', true ),
		array( '0:0:0:0:0:0:0:1', true ),
		array( '0000:0000:0000:0000:0000:0000:0000:0001', true ),
		array( null, false ),
		array( '', false ),
		array( '10.0.0.1', false ),
		array( '172.18.0.5', false ),
		array( '192.168.1.10', false ),
		array( '203.0.113.9', false ),
		array( '128.0.0.1', false ),
		array( '126.255.255.255', false ),
		array( '0.0.0.0', false ),
		array( '::', false ),
		array( '::2', false ),
		array( 'fe80::1', false ),
		array( 'fd00::1', false ),
		array( '::ffff:127.0.0.1', false ),
		array( '::ffff:7f00:1', false ),
		array( ' 127.0.0.1', false ),
		array( '127.0.0.1 ', false ),
		array( "127.0.0.1\n", false ),
		array( '127.1', false ),
		array( '0127.0.0.1', false ),
		array( '127.0.0.1:80', false ),
		array( '::1%lo', false ),
		array( '[::1]', false ),
		array( 'localhost', false ),
		array( '127.0.0.1, 10.0.0.1', false ),
		array( array( '127.0.0.1' ), false ),
		array( 2130706433, false ),
	);
}
const A2_AUTH = array(
	'admin-application' => 'allow',
	'admin-cookie'      => 'allow',
	'editor'            => 'kapp_mcp_forbidden/403/',
	'anonymous'         => 'kapp_mcp_unauthenticated/401/',
	'unsupported'       => 'kapp_mcp_unauthenticated/403/',
);
const A2_INSECURE = 'forbidden/403/insecure_transport';

/** Fresh request-local auth state for one simulated request. */
function a2_auth( $auth ) {
	$property = new ReflectionProperty( 'Kapp_MCP_Auth', 'instance' );
	$property->setAccessible( true );
	$a = new Kapp_MCP_Auth();
	$property->setValue( null, $a );
	$GLOBALS['auth_observer']    = $a;
	$GLOBALS['test_logged_in']   = 'anonymous' !== $auth;
	$GLOBALS['test_can']         = 'editor' !== $auth;
	$GLOBALS['auth_actor']       = 1;
	$GLOBALS['auth_blog']        = 1;
	$GLOBALS['wp_rest_auth_cookie'] = false;
	if ( 'admin-application' === $auth || 'editor' === $auth ) {
		a1_simulate_application();
	} elseif ( 'admin-cookie' === $auth ) {
		$GLOBALS['wp_rest_auth_cookie'] = true;
		$a->cookie_success( array( 'scheme' => 'logged_in' ), new WP_User( 1 ) );
		$a->before_cookie( null );
		$a->after_cookie( true );
		$a->completed( true );
	} elseif ( 'unsupported' === $auth ) {
		$a->completed( true );
	}
	return $a;
}

/** Replace every transport fact; nothing else in $_SERVER is trusted or needed. */
function a2_facts( array $server, $env, $peer, $spoof ) {
	foreach ( array_merge( array( 'HTTPS', 'SERVER_PORT', 'REMOTE_ADDR' ), array_keys( A2_SPOOF ) ) as $key ) {
		unset( $_SERVER[ $key ] );
	}
	foreach ( $server as $key => $value ) {
		$_SERVER[ $key ] = $value;
	}
	if ( null !== $peer ) {
		$_SERVER['REMOTE_ADDR'] = $peer;
	}
	if ( $spoof ) {
		foreach ( A2_SPOOF as $key => $value ) {
			$_SERVER[ $key ] = $value;
		}
	}
	$GLOBALS['test_environment_type'] = $env;
}

function a2_request( $auth, $alias, $spoof ) {
	$r = new A2_Request( 'POST', '/kapp-mcp/v1/mcp' );
	$r->set_body( '{"jsonrpc":"2.0","id":1,"method":"ping"}' );
	if ( $alias ) {
		$r->set_query_params( array( 'rest_route' => '/kapp-mcp/v1/mcp' ) );
	}
	if ( 'admin-cookie' === $auth ) {
		$r->set_header( 'X-WP-Nonce', 'valid' );
	}
	if ( $spoof ) {
		foreach ( A2_SPOOF as $key => $value ) {
			$r->set_header( str_replace( '_', '-', substr( $key, 5 ) ), $value );
		}
	}
	return $r;
}

function a2_outcome( $r ) {
	if ( true === $r || null === $r ) {
		return 'allow';
	}
	if ( $r instanceof WP_REST_Response ) {
		return 200 === $r->status && isset( $r->data['result'] ) ? 'allow' : 'response-' . $r->status;
	}
	if ( is_wp_error( $r ) ) {
		$d = $r->get_error_data();
		return $r->get_error_code() . '/' . ( $d['status'] ?? '' ) . '/' . ( $d['reason'] ?? '' );
	}
	return 'unexpected';
}

/** Permission callback, rest_dispatch_request hook and handler entry on one request. */
function a2_enforce( $auth, $alias, $spoof ) {
	a2_auth( $auth );
	$request    = a2_request( $auth, $alias, $spoof );
	$handler    = array( 'callback' => array( 'Kapp_MCP_Server', 'handle' ) );
	$permission = a2_outcome( Kapp_MCP_Server::can_access( $request ) );
	$dispatch   = a2_outcome( $GLOBALS['auth_observer']->before_callback( null, $request, '/kapp-mcp/v1/mcp', $handler ) );
	$entry      = a2_outcome( Kapp_MCP_Server::handle( $request ) );
	return array( $permission, $dispatch, $entry, $request->reads );
}

/* ---- 1. Full matrix: ssl x environment x peer x auth x alias x spoof ---- */
$rows = 0;
foreach ( A2_SSL as $ssl_label => $ssl ) {
	foreach ( A2_ENV as $env => $env_ok ) {
		foreach ( a2_peers() as $peer ) {
			foreach ( A2_AUTH as $auth => $auth_expected ) {
				foreach ( array( false, true ) as $alias ) {
					foreach ( array( false, true ) as $spoof ) {
						a2_facts( $ssl[1], $env, $peer[0], $spoof );
						$transport_ok = $ssl[0] || ( $constant_on && $env_ok && $peer[1] );
						$expected     = $transport_ok ? $auth_expected : A2_INSECURE;
						list( $permission, $dispatch, $entry, $reads ) = a2_enforce( $auth, $alias, $spoof );
						$label = "matrix constant=$state ssl=$ssl_label env=$env peer=" . json_encode( $peer[0] ) . " auth=$auth alias=" . (int) $alias . ' spoof=' . (int) $spoof;
						a2_check( $label . ' permission', $expected === $permission, $permission );
						a2_check( $label . ' dispatch', $expected === $dispatch, $dispatch );
						a2_check( $label . ' handler entry', $expected === $entry, $entry );
						a2_check( $label . ' body reads', ( 'allow' === $expected ? 1 : 0 ) === $reads, (string) $reads );
						++$rows;
					}
				}
			}
		}
	}
}
a2_pass_line( "matrix constant=$state rows=$rows (each: permission, dispatch, handler entry, body reads)", $rows === count( A2_SSL ) * count( A2_ENV ) * count( a2_peers() ) * count( A2_AUTH ) * 4 );

/* ---- 2. Readable decision table, explicit expectations per constant state ---- */
$table = array(
	// label, ssl, env, peer, auth, spoof, expected when constant===true, expected otherwise
	array( 'https admin application', 'https-on', 'production', '203.0.113.9', 'admin-application', false, 'allow', 'allow' ),
	array( 'https admin cookie', 'https-on', 'production', '203.0.113.9', 'admin-cookie', false, 'allow', 'allow' ),
	array( 'https anonymous keeps 401', 'https-on', 'production', '203.0.113.9', 'anonymous', false, 'kapp_mcp_unauthenticated/401/', 'kapp_mcp_unauthenticated/401/' ),
	array( 'https editor keeps 403 forbidden', 'https-on', 'production', '203.0.113.9', 'editor', false, 'kapp_mcp_forbidden/403/', 'kapp_mcp_forbidden/403/' ),
	array( 'http admin denied', 'https-off', 'production', '203.0.113.9', 'admin-application', false, A2_INSECURE, A2_INSECURE ),
	array( 'http anonymous transport first', 'https-off', 'production', '203.0.113.9', 'anonymous', false, A2_INSECURE, A2_INSECURE ),
	array( 'http spoofed forwarding headers denied', 'https-off', 'production', '203.0.113.9', 'admin-application', true, A2_INSECURE, A2_INSECURE ),
	array( 'http relay peer in local env denied', 'https-off', 'local', '172.18.0.5', 'admin-application', false, A2_INSECURE, A2_INSECURE ),
	array( 'http relay peer spoofed loopback headers denied', 'https-off', 'local', '172.18.0.5', 'admin-application', true, A2_INSECURE, A2_INSECURE ),
	array( 'local mode ipv4 loopback', 'https-off', 'local', '127.0.0.1', 'admin-application', false, 'allow', A2_INSECURE ),
	array( 'local mode ipv6 loopback', 'https-off', 'development', '::1', 'admin-cookie', false, 'allow', A2_INSECURE ),
	array( 'local mode anonymous keeps 401', 'https-off', 'local', '127.0.0.1', 'anonymous', false, 'kapp_mcp_unauthenticated/401/', A2_INSECURE ),
	array( 'local mode editor keeps 403', 'https-off', 'local', '127.0.0.1', 'editor', false, 'kapp_mcp_forbidden/403/', A2_INSECURE ),
	array( 'local mode production env denied', 'https-off', 'production', '127.0.0.1', 'admin-application', false, A2_INSECURE, A2_INSECURE ),
	array( 'local mode staging env denied', 'https-off', 'staging', '::1', 'admin-application', false, A2_INSECURE, A2_INSECURE ),
	array( 'local mode private ipv4 peer denied', 'https-off', 'local', '10.0.0.1', 'admin-application', false, A2_INSECURE, A2_INSECURE ),
	array( 'local mode mapped ipv6 peer denied', 'https-off', 'local', '::ffff:127.0.0.1', 'admin-application', false, A2_INSECURE, A2_INSECURE ),
	array( 'local mode missing peer denied', 'https-off', 'local', null, 'admin-application', false, A2_INSECURE, A2_INSECURE ),
);
foreach ( $table as $row ) {
	a2_facts( A2_SSL[ $row[1] ][1], $row[2], $row[3], $row[5] );
	$expected = $constant_on ? $row[6] : $row[7];
	list( $permission, $dispatch, $entry, $reads ) = a2_enforce( $row[4], false, $row[5] );
	list( $p2, $d2, $e2 ) = a2_enforce( $row[4], true, $row[5] );
	$ok = array( $expected, $expected, $expected ) === array( $permission, $dispatch, $entry ) && array( $p2, $d2, $e2 ) === array( $permission, $dispatch, $entry ) && ( 'allow' === $expected ? 1 : 0 ) === $reads;
	a2_pass_line( "table constant=$state {$row[0]} => $expected (both aliases)", $ok );
}

/* ---- 3. Late-callback switches between permission and handler entry ---- */
$handler = array( 'callback' => array( 'Kapp_MCP_Server', 'handle' ) );
a2_facts( array( 'HTTPS' => 'on' ), 'production', '203.0.113.9', false );
a2_auth( 'admin-application' );
$r          = a2_request( 'admin-application', false, false );
$permission = Kapp_MCP_Server::can_access( $r );
$_SERVER['HTTPS'] = 'off'; // A later callback changes the server fact.
$dispatch = $GLOBALS['auth_observer']->before_callback( null, $r, '/kapp-mcp/v1/mcp', $handler );
$entry    = Kapp_MCP_Server::handle( $r );
a2_pass_line( "late switch constant=$state https->http denied at dispatch and handler entry before body", true === $permission && A2_INSECURE === a2_outcome( $dispatch ) && A2_INSECURE === a2_outcome( $entry ) && 0 === $r->reads );

if ( $constant_on ) {
	foreach ( array( 'peer' => array( 'REMOTE_ADDR', '172.18.0.5' ), 'environment' => array( null, 'production' ) ) as $what => $change ) {
		a2_facts( array( 'HTTPS' => 'off' ), 'local', '127.0.0.1', false );
		a2_auth( 'admin-application' );
		$r          = a2_request( 'admin-application', false, false );
		$permission = Kapp_MCP_Server::can_access( $r );
		if ( null === $change[0] ) {
			$GLOBALS['test_environment_type'] = $change[1];
		} else {
			$_SERVER[ $change[0] ] = $change[1];
		}
		$entry = Kapp_MCP_Server::handle( $r );
		a2_pass_line( "late switch local mode $what change denied at handler entry before body", true === $permission && A2_INSECURE === a2_outcome( $entry ) && 0 === $r->reads );
	}
	a2_facts( array( 'HTTPS' => 'off' ), 'local', '127.0.0.1', false );
	a2_auth( 'admin-application' );
	$r = a2_request( 'admin-application', false, false );
	$GLOBALS['auth_actor'] = 2; // A1 principal drift still applies in local mode.
	a2_pass_line( 'local mode keeps A1 actor-drift denial', is_wp_error( Kapp_MCP_Server::handle( $r ) ) && 0 === $r->reads );
	$GLOBALS['auth_actor'] = 1;
}

a2_facts( array( 'HTTPS' => 'off' ), 'production', '203.0.113.9', false );
a2_auth( 'admin-application' );
$r = a2_request( 'admin-application', false, false );
$denied = Kapp_MCP_Server::can_access( $r );
$_SERVER['HTTPS'] = 'on'; // Decision is re-derived, never cached as a denial or an allowance.
a2_pass_line( "decision re-derived per enforcement point constant=$state", A2_INSECURE === a2_outcome( $denied ) && 'allow' === a2_outcome( Kapp_MCP_Server::can_access( $r ) ) );

/* ---- 4. Ordering against A1 core errors, and no identity resolution on denial ---- */
$core = new WP_Error( 'core_synthetic_denied', 'Core policy denied', array( 'status' => 401 ) );
a2_facts( array( 'HTTPS' => 'off' ), 'production', '203.0.113.9', false );
a2_auth( 'admin-application' )->completed( $core );
a2_pass_line( "insecure transport precedes A1 core error constant=$state", A2_INSECURE === a2_outcome( Kapp_MCP_Server::can_access( a2_request( 'admin-application', false, false ) ) ) );
a2_facts( array( 'HTTPS' => 'on' ), 'production', '203.0.113.9', false );
a2_auth( 'admin-application' )->completed( $core );
a2_pass_line( "https keeps A1 core error identical constant=$state", $core === Kapp_MCP_Server::can_access( a2_request( 'admin-application', false, false ) ) );
a2_facts( array( 'HTTPS' => 'off' ), 'production', '203.0.113.9', false );
a2_auth( 'admin-application' );
$GLOBALS['a1_resolution_calls'] = 0;
Kapp_MCP_Server::handle( a2_request( 'admin-application', false, false ) );
a2_pass_line( "transport denial resolves no current user constant=$state", 0 === $GLOBALS['a1_resolution_calls'] );

/* ---- 5. Error shape and redaction ---- */
$errors = array();
foreach ( array(
	'production' => array( 'production', '127.0.0.1' ),
	'peer'       => array( 'local', '172.18.0.5' ),
	'both'       => array( 'staging', '10.9.8.7' ),
) as $reason => $facts ) {
	a2_facts( array( 'HTTPS' => 'off' ), $facts[0], $facts[1], true );
	$errors[ $reason ] = Kapp_MCP_Auth::transport();
}
$e      = $errors['peer'];
$public = wp_json_encode(
	array(
		'code'    => $e->get_error_code(),
		'message' => $e->get_error_messages()[0],
		'data'    => $e->get_error_data(),
	)
);
a2_pass_line( "error shape exact constant=$state", '{"code":"forbidden","message":"HTTPS required.","data":{"status":403,"reason":"insecure_transport"}}' === $public );
a2_pass_line( "every denial reason has one indistinguishable error constant=$state", serialize( $errors['production'] ) === serialize( $errors['peer'] ) && serialize( $errors['peer'] ) === serialize( $errors['both'] ) );
$leak = false;
foreach ( array( 'KAPP_MCP', 'ALLOW', 'INSECURE_LOCAL', 'local', 'development', 'production', 'environment', 'loopback', '127.', '172.18', '10.9.8.7', 'REMOTE', 'Forwarded', 'proxy' ) as $needle ) {
	$leak = $leak || false !== stripos( serialize( array_values( $errors ) ), $needle );
}
a2_pass_line( "error reveals no configuration, peer or header detail constant=$state", ! $leak );
a2_facts( array( 'HTTPS' => 'on' ), 'production', '203.0.113.9', false );
a2_pass_line( "transport mode https constant=$state", array( 'mode' => 'https' ) === Kapp_MCP_Auth::transport() );
a2_facts( array( 'HTTPS' => 'off' ), 'local', '::1', false );
a2_pass_line( "transport mode local only with constant true constant=$state", ( $constant_on ? array( 'mode' => 'local' ) : A2_INSECURE ) === ( $constant_on ? Kapp_MCP_Auth::transport() : a2_outcome( Kapp_MCP_Auth::transport() ) ) );

/* ---- 6. Source: transport never reads headers, Host or private ranges ---- */
$source = file_get_contents( dirname( __DIR__, 3 ) . '/kapp-mcp/includes/core/class-kapp-mcp-auth.php' );
$start  = strpos( $source, 'public static function transport()' );
$body   = false === $start ? '' : substr( $source, $start );
a2_pass_line( 'transport source located', '' !== $body );
$forbidden_tokens = array( 'HTTP_', 'get_header', 'Forwarded', 'SERVER_NAME', 'HTTP_HOST', '10.', '172.', '192.168', 'fc00', 'fd00', 'getenv', '$_GET', '$_POST', '$_COOKIE', '$_REQUEST', 'get_option', 'apply_filters' );
$hits             = array();
foreach ( $forbidden_tokens as $token ) {
	if ( false !== strpos( $body, $token ) ) {
		$hits[] = $token;
	}
}
a2_pass_line( 'transport source has no header/Host/CIDR/request/option/filter input: ' . ( $hits ? implode( ',', $hits ) : 'none' ), ! $hits );
a2_pass_line( 'auth service reads no forwarding or Host superglobal anywhere', ! preg_match( '/HTTP_(X_|FORWARDED|HOST|CLIENT)/', $source ) );

echo "worker-complete constant=$state checks=" . ( $passes + $fails ) . ' failures=' . $fails . "\n";
exit( $fails ? 1 : 0 );
