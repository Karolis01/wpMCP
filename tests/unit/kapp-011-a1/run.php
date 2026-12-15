<?php
require dirname( __DIR__, 2 ) . '/harness.php';
function wp_verify_nonce( $nonce, $action ) { return 'valid' === $nonce && 'wp_rest' === $action; }
class A1_Request extends WP_REST_Request {
	public function get_param( $key ) { return null; }
}
$fails = 0;
function verify( $name, $ok ) {
	global $fails;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . "\n";
	$fails += ! $ok;
}
function app( $a, $actor = 1, $uuid = null ) { $uuid = $uuid ?? implode( '-', array( '11111111', '1111', '4111', '8111', '111111111111' ) ); $a->application_success( new WP_User( $actor ), array( 'uuid' => $uuid ) ); }
function denied( $a, $r = null ) { return is_wp_error( $a->identity( $r ) ); }
function cookie( $a ) {
	$GLOBALS['wp_rest_auth_cookie'] = true;
	$a->cookie_success( array( 'scheme' => 'logged_in' ), new WP_User( 1 ) );
	$a->before_cookie( null ); $a->after_cookie( true ); $a->completed( true );
}
verify( 'registration does not resolve current user', empty( $GLOBALS['a1_resolution_calls'] ) );
a1_simulate_application();
verify( 'shared wrapper allows admin', true === Kapp_MCP_Server::can_access() );
$GLOBALS['test_can'] = false; verify( 'capability removal immediate', is_wp_error( Kapp_MCP_Server::can_access() ) ); $GLOBALS['test_can'] = true;
verify( 'capability restored rechecked', true === Kapp_MCP_Server::can_access() );
$observer = $GLOBALS['auth_observer'];
$handler = array( 'callback' => array( 'Kapp_MCP_Server', 'handle' ) );
$GLOBALS['auth_actor'] = 2;
verify( 'drift after permission denied at callback dispatch', is_wp_error( $observer->before_callback( null, new WP_REST_Request(), '/kapp-mcp/v1/mcp', $handler ) ) );
verify( 'unrelated REST dispatch unchanged', null === $observer->before_callback( null, new WP_REST_Request(), '/wp/v2/posts', array() ) );
$GLOBALS['auth_actor'] = 1;
$a = new Kapp_MCP_Auth();
verify( 'no provenance denies', denied( $a ) );
$a->completed( true ); verify( 'unknown authenticator denies', denied( $a ) );
app( $a ); verify( 'core success identity', 'application_password' === $a->identity()['kind'] );
app( $a ); verify( 'identical capture idempotent', ! denied( $a ) );
verify( 'repeated evaluation', ! denied( $a ) && ! denied( $a ) );
$GLOBALS['auth_actor'] = 2; verify( 'actor drift denies', denied( $a ) ); $GLOBALS['auth_actor'] = 1;
$GLOBALS['auth_blog'] = 2; verify( 'blog drift denies', denied( $a ) ); $GLOBALS['auth_blog'] = 1;
$app_error = new WP_Error( 'core', 'Core error', array( 'status' => 401 ) );
$a->completed( $app_error ); verify( 'core error preserved exactly', $app_error === $a->identity() );
$a->completed( true ); verify( 'later success cannot erase core error', $app_error === $a->identity() );
$a = new Kapp_MCP_Auth(); app( $a ); $a->completed( true ); app( $a, 2 ); verify( 'conflicting actors poison capture', denied( $a ) );
$a = new Kapp_MCP_Auth(); app( $a ); app( $a, 1, implode( '-', array( '22222222', '2222', '4222', '8222', '222222222222' ) ) ); $a->completed( true ); verify( 'conflicting UUID denies', denied( $a ) );
foreach ( array( null, array(), array( 'uuid' => array() ), array( 'uuid' => 'bad' ) ) as $item ) {
	$a = new Kapp_MCP_Auth(); $a->application_success( new WP_User( 1 ), $item ); $a->completed( true ); verify( 'malformed credential denies', denied( $a ) );
}
$a = new Kapp_MCP_Auth(); $a->application_success( (object) array( 'ID' => 1 ), array() ); $a->completed( true ); verify( 'non-core user denies', denied( $a ) );
$r = new A1_Request(); $r->set_header( 'X-WP-Nonce', 'valid' );
$a = new Kapp_MCP_Auth(); cookie( $a ); verify( 'cookie with core outcome and nonce', 'cookie' === $a->identity( $r )['kind'] && ! isset( $a->identity( $r )['uuid'] ) );
verify( 'context cannot authorize request without nonce', denied( $a, new A1_Request() ) );
$r->set_header( 'X-WP-Nonce', 'bad' ); verify( 'changed request nonce denies', denied( $a, $r ) );
$r->set_header( 'X-WP-Nonce', 'valid' );
$a->before_cookie( true ); $a->after_cookie( true ); $a->completed( true ); verify( 'short circuit is not cookie nonce success', denied( $a, $r ) );
$a = new Kapp_MCP_Auth(); cookie( $a ); app( $a ); verify( 'both genuine mechanisms ambiguous', denied( $a, $r ) );
$a = new Kapp_MCP_Auth(); cookie( $a ); app( $a, 2 ); verify( 'cross actor captures ambiguous', denied( $a, $r ) );
$a = new Kapp_MCP_Auth(); cookie( $a ); $a->completed( new WP_Error( 'nonce', 'Failed' ) ); verify( 'nonce failure never identity', denied( $a, $r ) );
$a = new Kapp_MCP_Auth(); verify( 'new request has no cached identity', denied( $a, $r ) );
foreach ( array( null, array(), array( 'scheme' => 'unknown' ), array( 'scheme' => array() ) ) as $elements ) {
    $a = new Kapp_MCP_Auth(); $a->cookie_success( $elements, new WP_User( 1 ) ); $a->completed( true ); verify( 'malformed cookie event denies', denied( $a, $r ) );
}
$a = new Kapp_MCP_Auth();
$a->application_success( new WP_User( 1 ), array( 'uuid'=>implode( '-', array( '11111111', '1111', '4111', '8111', '111111111111' ) ), 'password'=>'synthetic-private-sentinel' ) );
$a->completed( true );
verify( 'whole credential item not retained', false === strpos( serialize( $a ), 'synthetic-private-sentinel' ) );
$a = new Kapp_MCP_Auth(); app( $a ); $a->completed( null ); verify( 'incomplete core outcome denies', denied( $a ) );
$a->completed( false ); verify( 'false core outcome denies', denied( $a ) );
$a = new Kapp_MCP_Auth(); cookie( $a ); $GLOBALS['auth_actor'] = 2; verify( 'cookie actor drift denies', denied( $a, $r ) ); $GLOBALS['auth_actor'] = 1;
$GLOBALS['auth_blog'] = 2; verify( 'cookie blog drift denies', denied( $a, $r ) ); $GLOBALS['auth_blog'] = 1;
verify( 'missing evaluated cookie request denies', denied( $a ) );
echo 'failures=' . $fails . "\n";
exit( $fails ? 1 : 0 );
