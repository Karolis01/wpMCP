<?php
/** Isolated resolver lifecycle guards; authentication is tested in real WP. */
define( 'ABSPATH', __DIR__ . '/' );
$mode = $argv[1] ?? 'rest';
if ( 'missing' !== $mode ) {
	define( 'REST_REQUEST', 'false' !== $mode );
}
class WP { public $query_vars = array(); }
class WP_Error { public function __construct( ...$args ) {} }
class Kapp_MCP_Server { const NS = 'kapp-mcp/v1'; }
$GLOBALS['guard_hooks'] = array();
$GLOBALS['guard_lookups'] = 0;
$GLOBALS['guard_cap_checks'] = 0;
function add_filter( $name, $callback, $priority = 10, $accepted = 1 ) {
	$GLOBALS['guard_hooks'][ $name ][ $priority ][] = $callback;
}
function add_action( $name, $callback, $priority = 10, $accepted = 1 ) {
	add_filter( $name, $callback, $priority, $accepted );
}
function did_action( $name ) { return 'wp_loaded' === $name ? $GLOBALS['guard_loaded'] : 0; }
function doing_action( $name = null ) { return 'wp_loaded' === $name && $GLOBALS['guard_loading']; }
function is_ssl() { return $GLOBALS['guard_ssl']; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function untrailingslashit( $value ) { return rtrim( $value, '/\\' ); }
function wp_unslash( $value ) { return stripslashes( $value ); }
function wp_get_current_user() { ++$GLOBALS['guard_lookups']; return (object) array( 'ID' => 1 ); }
function get_current_user_id() { return 1; }
function get_current_blog_id() { return 1; }
function current_user_can( $capability ) { ++$GLOBALS['guard_cap_checks']; return true; }
function reset_guard() {
	$GLOBALS['wp'] = new WP();
	$GLOBALS['wp']->query_vars = array( 'rest_route' => '/kapp-mcp/v1/mcp' );
	$GLOBALS['guard_loaded'] = 1;
	$GLOBALS['guard_loading'] = false;
	$GLOBALS['guard_ssl'] = true;
	$GLOBALS['guard_lookups'] = 0;
	$_SERVER = array( 'REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '192.0.2.10' );
}
$failures = 0;
$checks = 0;
function check_guard( $label, $condition ) {
	global $failures, $checks;
	++$checks;
	if ( ! $condition ) { ++$failures; }
	echo ( $condition ? 'PASS ' : 'FAIL ' ) . $label . "\n";
}
set_error_handler( static function () { throw new RuntimeException( 'Unexpected PHP warning' ); } );
require dirname( __DIR__, 3 ) . '/kapp-mcp/includes/core/class-kapp-mcp-auth.php';
reset_guard();
Kapp_MCP_Auth::register();
check_guard( 'registration performs no user lookup', 0 === $GLOBALS['guard_lookups'] );
$registered = $GLOBALS['guard_hooks']['rest_authentication_errors'][89] ?? array();
check_guard( 'one callable resolver before core90', 1 === count( $registered ) && is_callable( $registered[0] ) );
if ( 1 !== count( $registered ) || ! is_callable( $registered[0] ) ) { exit( 1 ); }
$resolver = $registered[0];
if ( 'rest' !== $mode ) {
	$value = $resolver( null );
	check_guard( 'unsupported REST phase skips lookup', null === $value && 0 === $GLOBALS['guard_lookups'] );
	echo 'RESOLVER GUARDS: ' . ( $failures ? 'FAIL' : 'PASS' ) . "\n";
	exit( $failures ? 1 : 0 );
}
$cases = array(
	array( 'known secure KAPP POST', static function () {}, null, 1 ),
	array( 'case-insensitive route', static function () { $GLOBALS['wp']->query_vars['rest_route'] = '/KAPP-MCP/v1/MCP'; }, null, 1 ),
	array( 'core trailing slash', static function () { $GLOBALS['wp']->query_vars['rest_route'] .= '/'; }, null, 1 ),
	array( 'bootstrap incomplete', static function () { $GLOBALS['guard_loaded'] = 0; }, null, 0 ),
	array( 'bootstrap action running', static function () { $GLOBALS['guard_loading'] = true; }, null, 0 ),
	array( 'no WP route context', static function () { unset( $GLOBALS['wp'] ); }, null, 0 ),
	array( 'opaque route context', static function () { $GLOBALS['wp'] = new stdClass(); }, null, 0 ),
	array( 'invalid query-var type', static function () { $GLOBALS['wp']->query_vars = false; }, null, 0 ),
	array( 'missing route', static function () { $GLOBALS['wp']->query_vars = array(); }, null, 0 ),
	array( 'array route', static function () { $GLOBALS['wp']->query_vars['rest_route'] = array(); }, null, 0 ),
	array( 'unrelated native REST', static function () { $GLOBALS['wp']->query_vars['rest_route'] = '/wp/v2/users/me'; }, null, 0 ),
	array( 'request URI is not scope authority', static function () { $GLOBALS['wp']->query_vars['rest_route'] = '/wp/v2/types'; $_SERVER['REQUEST_URI'] = '/wp-json/kapp-mcp/v1/mcp'; }, null, 0 ),
	array( 'GET unchanged', static function () { $_SERVER['REQUEST_METHOD'] = 'GET'; }, null, 0 ),
	array( 'DELETE unchanged', static function () { $_SERVER['REQUEST_METHOD'] = 'DELETE'; }, null, 0 ),
	array( 'missing method', static function () { unset( $_SERVER['REQUEST_METHOD'] ); }, null, 0 ),
	array( 'array method', static function () { $_SERVER['REQUEST_METHOD'] = array(); }, null, 0 ),
	array( 'method markup is not normalized', static function () { $_SERVER['REQUEST_METHOD'] = '<b>POST</b>'; }, null, 0 ),
	array( 'method whitespace is not normalized', static function () { $_SERVER['REQUEST_METHOD'] = ' POST '; }, null, 0 ),
	array( 'insecure transport', static function () { $GLOBALS['guard_ssl'] = false; }, null, 0 ),
	array( 'forwarding header grants no transport', static function () { $GLOBALS['guard_ssl'] = false; $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https'; }, null, 0 ),
);
foreach ( array( true, false, 0, '', array(), new WP_Error(), new stdClass() ) as $index => $value ) {
	$cases[] = array( 'nonnull result unchanged ' . $index, static function () {}, $value, 0 );
}
foreach ( $cases as $case ) {
	reset_guard();
	$case[1]();
	$returned = $resolver( $case[2] );
	check_guard( $case[0], $returned === $case[2] && $GLOBALS['guard_lookups'] === $case[3] );
}
reset_guard();
$resolver( null );
check_guard( 'lookup alone grants no authentication', is_wp_error( Kapp_MCP_Auth::can_access() ) && 0 === $GLOBALS['guard_cap_checks'] );
echo 'RESOLVER GUARDS: ' . ( $failures ? 'FAIL' : 'PASS' ) . ' checks=' . $checks . "\n";
exit( $failures ? 1 : 0 );
