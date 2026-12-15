<?php
/** Ordinary handler-entry permission checks, not live principal-substitution proof. */
require dirname( __DIR__, 2 ) . '/harness.php';
class Maintenance_Unread_Request extends WP_REST_Request {
	public function get_body() { throw new RuntimeException( 'Denied request body must not be read' ); }
}
$fails = 0;
function maintenance_check( $label, $ok ) {
	global $fails;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$fails += ! $ok;
}
$request = new Maintenance_Unread_Request();
$denied = Kapp_MCP_Server::handle( $request );
maintenance_check( 'missing provenance denies before body access', is_wp_error( $denied ) && 403 === $denied->get_error_data()['status'] );
$GLOBALS['test_logged_in'] = false;
$denied = Kapp_MCP_Server::handle( $request );
maintenance_check( 'anonymous denies with 401 before body access', is_wp_error( $denied ) && 401 === $denied->get_error_data()['status'] );
$GLOBALS['test_logged_in'] = true;
a1_simulate_application();
$normal = new WP_REST_Request();
$normal->set_body( '{"jsonrpc":"2.0","id":1,"method":"ping"}' );
$response = Kapp_MCP_Server::handle( $normal );
maintenance_check( 'supported authenticated ping works', $response instanceof WP_REST_Response && 200 === $response->status && isset( $response->data['result'] ) );
$GLOBALS['test_can'] = false;
$denied = Kapp_MCP_Server::handle( $request );
maintenance_check( 'permission denied with 403 before body access', is_wp_error( $denied ) && 'kapp_mcp_forbidden' === $denied->get_error_code() && 403 === $denied->get_error_data()['status'] );
$GLOBALS['test_can'] = true;
maintenance_check( 'supported request remains usable after denied request', Kapp_MCP_Server::handle( $normal ) instanceof WP_REST_Response );
$error = new WP_Error( 'core_synthetic_denied', 'Core policy denied', array( 'status' => 403 ) );
$GLOBALS['auth_observer']->completed( $error );
maintenance_check( 'original authentication error returned unchanged', $error === Kapp_MCP_Server::handle( $request ) );
echo 'failures=' . $fails . "\n";
exit( $fails ? 1 : 0 );
