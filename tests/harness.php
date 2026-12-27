<?php
/**
 * Tiny fake WordPress, just enough to exercise KAPP MCP's own logic
 * (MCP protocol, Divi parser, block edits, slashing, snapshots) without a site.
 * Run: php tests/run.php
 */

defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ . '/' ); // tests/unit sets its own fake root first.

// Minimal A1 core-hook stubs. No authentication success until a test explicitly simulates it.
class WP_User {
	public $ID;
	public function __construct( $id ) { $this->ID = $id; }
}
function get_current_user_id() { $GLOBALS['a1_resolution_calls'] = ( $GLOBALS['a1_resolution_calls'] ?? 0 ) + 1; return ( $GLOBALS['test_logged_in'] ?? true ) ? ( $GLOBALS['auth_actor'] ?? 1 ) : 0; }
function get_current_blog_id() { return $GLOBALS['auth_blog'] ?? 1; }
function add_filter( $hook, $callback, $priority = 10 ) {
	if ( 'rest_authentication_errors' === $hook ) { $GLOBALS['auth_observer'] = $callback[0]; }
	$GLOBALS['wp_filter_log'][ $hook ][] = $callback; // v0.2: recorded only, never invoked by the stub.
}
function a1_simulate_application() {
	$a = $GLOBALS['auth_observer'];
	$a->application_success( new WP_User( 1 ), array( 'uuid' => implode( '-', array( '11111111', '1111', '4111', '8111', '111111111111' ) ) ) );
	$a->completed( true );
}

// Minimal A2 transport-fact stubs. is_ssl() mirrors core over simulated server facts only;
// existing suites model an HTTPS deployment, A2 tests vary these facts explicitly.
function is_ssl() {
	if ( isset( $_SERVER['HTTPS'] ) ) {
		return 'on' === strtolower( (string) $_SERVER['HTTPS'] ) || '1' === (string) $_SERVER['HTTPS'];
	}
	return isset( $_SERVER['SERVER_PORT'] ) && '443' === (string) $_SERVER['SERVER_PORT'];
}
function wp_get_environment_type() { return $GLOBALS['test_environment_type'] ?? 'production'; }
$_SERVER['HTTPS'] = $_SERVER['HTTPS'] ?? 'on';

class WP_Error {
	private $c, $m, $d;
	public function __construct( $code = '', $message = '', $data = null ) {
		$this->c = $code;
		$this->m = array( $message );
		$this->d = $data;
	}
	public function get_error_messages() {
		return $this->m;
	}
	public function get_error_message() {
		return $this->m[0];
	}
	public function get_error_code() {
		return $this->c;
	}
	public function get_error_data() {
		return $this->d;
	}
	public function add( $code, $message, $data = null ) {
		if ( '' === $this->c ) {
			$this->c = $code;
			$this->m = array( $message );
			$this->d = $data;
		} else {
			$this->m[] = $message;
		}
	}
	public function has_errors() {
		return '' !== $this->c;
	}
}
class WP_Post {
	public $ID, $post_date_gmt = '', $post_title = '', $post_content = '', $post_excerpt = '', $post_content_filtered = '', $post_status = 'draft', $post_password = '', $post_name = '', $post_parent = 0, $menu_order = 0, $post_type = 'page', $post_date = '2026-01-01', $post_modified = '2026-01-01', $post_modified_gmt = '2026-01-01 00:00:00';
}
class WP_REST_Request {
	private $body, $headers = array();
	public $method, $route, $query = array();
	public function __construct( $m = 'POST', $r = '' ) {
		$this->method = $m;
		$this->route  = $r;
	}
	public function set_body( $b ) {
		$this->body = $b;
	}
	public function get_body() {
		return $this->body;
	}
	public function set_header( $k, $v ) {
		$this->headers[ strtolower( $k ) ] = $v;
	}
	public function get_header( $k ) {
		return $this->headers[ strtolower( $k ) ] ?? null;
	}
	public function set_query_params( $q ) {
		$this->query = $q;
	}
}
class WP_REST_Response {
	public $data, $status, $headers = array();
	public function __construct( $data = null, $status = 200 ) {
		$this->data   = $data;
		$this->status = $status;
	}
	public function header( $k, $v ) {
		$this->headers[ $k ] = $v;
	}
	public function get_status() {
		return $this->status;
	}
}

$GLOBALS['posts']  = array();
$GLOBALS['meta']   = array();
$GLOBALS['nextid'] = 1;

function is_wp_error( $x ) { return $x instanceof WP_Error; }
// Tests may register one callback per hook in $GLOBALS['test_filters'].
function apply_filters( $t, $v, ...$args ) { return isset( $GLOBALS['test_filters'][ $t ] ) ? call_user_func( $GLOBALS['test_filters'][ $t ], $v, ...$args ) : $v; }
function do_action() {}
function add_action() {}
function register_rest_route() {}
function register_post_type( $type, $args = array() ) { $GLOBALS['post_types'][ $type ] = $args; }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function wp_strip_all_tags( $s ) { return strip_tags( $s ); }
function home_url() { return 'http://example.test'; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function rest_url( $p ) { return 'http://example.test/wp-json/' . $p; }
function current_user_can( $cap = '', ...$args ) { if ( isset( $GLOBALS['test_cap_fn'] ) ) { return call_user_func( $GLOBALS['test_cap_fn'], $cap, ...$args ); } return 'manage_options' === $cap && isset( $GLOBALS['test_manage_options'] ) ? $GLOBALS['test_manage_options'] : ( $GLOBALS['test_can'] ?? true ); }
function is_user_logged_in() { return $GLOBALS['test_logged_in'] ?? true; }
function wp_slash( $v ) { return is_array( $v ) ? array_map( 'wp_slash', $v ) : ( is_string( $v ) ? addslashes( $v ) : $v ); }
function wp_unslash( $v ) { return is_array( $v ) ? array_map( 'wp_unslash', $v ) : ( is_string( $v ) ? stripslashes( $v ) : $v ); }
function get_post( $id ) { return $GLOBALS['posts'][ (int) $id ] ?? null; }
function get_post_type( $id ) { $p = get_post( $id ); return $p ? $p->post_type : false; }
function get_post_status( $id ) { $p = get_post( $id ); return $p ? $p->post_status : false; }
function wp_insert_post( $arr, $err = false ) {
	if ( ! empty( $GLOBALS['fail_snapshot'] ) && 'kapp_mcp_snapshot' === ( $arr['post_type'] ?? '' ) ) {
		return new WP_Error( 'empty_content', 'synthetic snapshot storage failure' ); // Fault injection.
	}
	$arr = wp_unslash( $arr ); // Like core: callers must pass slashed data.
	$p   = new WP_Post();
	$p->ID = $GLOBALS['nextid']++;
	foreach ( $arr as $k => $v ) {
		if ( property_exists( $p, $k ) ) {
			$p->$k = $v;
		}
	}
	fake_save_filters( $p );
	fake_touch( $p );
	if ( ! empty( $GLOBALS['insert_tamper'] ) ) {
		call_user_func( $GLOBALS['insert_tamper'], $p ); // v0.2 RC F-2: e.g. core's zero modified date for new drafts.
	}
	$GLOBALS['posts'][ $p->ID ] = $p;
	if ( ! empty( $GLOBALS['drop_meta_input'] ) ) {
		$arr['meta_input'] = array(); // v0.2 fault injection: the store silently loses meta.
	}
	foreach ( $arr['meta_input'] ?? array() as $k => $v ) {
		$GLOBALS['meta'][ $p->ID ][ $k ] = array( $v );
	}
	return $p->ID;
}
function wp_update_post( $arr, $err = false ) {
	if ( ! empty( $GLOBALS['update_error_before_write'] ) ) {
		return $err ? new WP_Error( $GLOBALS['update_error_before_write'], 'synthetic error before the row write' ) : 0; // RC F-A fault injection.
	}
	$arr = wp_unslash( $arr );
	$p   = get_post( $arr['ID'] );
	foreach ( $arr as $k => $v ) {
		if ( property_exists( $p, $k ) && 'ID' !== $k ) {
			$p->$k = $v;
		}
	}
	fake_save_filters( $p );
	if ( 'private' === $p->post_status ) { $p->post_password = ''; } // Like core.
	if ( ! empty( $GLOBALS['update_tamper'] ) ) {
		call_user_func( $GLOBALS['update_tamper'], $p ); // v0.2 fault injection: the store keeps something else.
	}
	fake_touch( $p );
	if ( ! empty( $GLOBALS['update_error_after_write'] ) ) {
		// RC F-A: like core's invalid_page_template, the row is written and THEN an error is returned.
		return $err ? new WP_Error( $GLOBALS['update_error_after_write'], 'synthetic error after the row write' ) : 0;
	}
	return $p->ID;
}
// v0.2 H-1: like core's sanitize_post( 'db' ), every insert/update/trash/untrash re-runs the
// save filters over the WHOLE stored record (only tests register such filters).
function fake_save_filters( $p ) {
	$hooks = array(
		'post_title'            => array( 'pre_post_title', 'title_save_pre' ),
		'post_content'          => array( 'pre_post_content', 'content_save_pre' ),
		'post_excerpt'          => array( 'pre_post_excerpt', 'excerpt_save_pre' ),
		'post_content_filtered' => array( 'pre_post_content_filtered', 'content_filtered_save_pre' ),
	);
	foreach ( $hooks as $f => $names ) {
		$v = wp_slash( (string) $p->$f );
		foreach ( $names as $h ) {
			$v = apply_filters( $h, $v );
		}
		$p->$f = wp_unslash( $v );
	}
}
// v0.2: every insert/update advances a fake clock so post_modified_gmt changes like core's.
function fake_touch( $p ) {
	$GLOBALS['fake_clock'] = ( $GLOBALS['fake_clock'] ?? 0 ) + 1;
	$p->post_modified_gmt  = gmdate( 'Y-m-d H:i:s', 1767225600 + $GLOBALS['fake_clock'] );
	$p->post_modified      = $p->post_modified_gmt;
}
if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $k ) { return $GLOBALS['transients'][ $k ] ?? false; }
	function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['transients'][ $k ] = $v; return true; }
	function delete_transient( $k ) { unset( $GLOBALS['transients'][ $k ] ); return true; }
}
function wp_untrash_post( $id ) { $p = get_post( $id ); unset( $GLOBALS['meta'][ $id ]['_wp_trash_meta_status'], $GLOBALS['comments_in_trash'][ $id ] ); $p->post_status = 'draft'; fake_save_filters( $p ); fake_touch( $p ); return $p; }
function wp_trash_post( $id ) {
	$p = get_post( $id );
	if ( 'trash' === $p->post_status || ( isset( $GLOBALS['on_trash'] ) && ! $GLOBALS['on_trash']( $id ) ) ) { return false; } // Like core; the second is a filter of another plugin.
	if ( 'page' === $p->post_type ) { // Like core: the hook on wp_trash_post for Settings → Reading.
		if ( (int) ( $GLOBALS['options']['page_on_front'] ?? 0 ) === $p->ID ) { $GLOBALS['options']['show_on_front'] = 'posts'; $GLOBALS['options']['page_on_front'] = 0; }
		if ( (int) ( $GLOBALS['options']['page_for_posts'] ?? 0 ) === $p->ID ) { $GLOBALS['options']['page_for_posts'] = 0; }
	}
	add_post_meta( $id, '_wp_trash_meta_status', $p->post_status );
	$GLOBALS['comments_in_trash'][ $id ] = true;
	$p->post_status = 'trash'; fake_save_filters( $p ); fake_touch( $p ); return $p; }
function get_post_meta( $id, $key = '', $single = false ) {
	if ( '' === $key ) {
		return $GLOBALS['meta'][ $id ] ?? array();
	}
	$vals = $GLOBALS['meta'][ $id ][ $key ] ?? array();
	return $single ? ( $vals[0] ?? '' ) : $vals;
}
function metadata_exists( $t, $id, $key ) { return isset( $GLOBALS['meta'][ $id ][ $key ] ); }
function update_post_meta( $id, $key, $v ) {
	if ( ( $GLOBALS['fail_update_meta'] ?? null ) === $key ) {
		return false; // v0.2 fault injection.
	}
	$GLOBALS['meta'][ $id ][ $key ] = array( wp_unslash( $v ) );
	return true;
}
function add_post_meta( $id, $key, $v ) {
	// Fault injection for tests/unit: refuse the 2nd value of the named key.
	if ( ( $GLOBALS['fail_add_meta'] ?? null ) === $key && count( $GLOBALS['meta'][ $id ][ $key ] ?? array() ) >= 1 ) {
		return false;
	}
	$GLOBALS['meta'][ $id ][ $key ][] = wp_unslash( $v );
	return true;
}
function delete_post_meta( $id, $key ) { unset( $GLOBALS['meta'][ $id ][ $key ] ); }
if ( ! function_exists( 'get_posts' ) ) { // tests/unit/kapp-v02-safety.php brings a query-aware one.
	function get_posts() { return array(); }
}
if ( ! isset( $GLOBALS['wpdb'] ) ) { // Suites without a database of their own: every read finds nothing.
	$GLOBALS['wpdb'] = new class() {
		public $prefix = 'wp_', $posts = 'wp_posts', $postmeta = 'wp_postmeta', $options = 'wp_options', $last_error = '';
		public function prepare( $q ) { return $q; }
		public function get_var() { return null; }
		public function get_col() { return array(); }
	};
}
function clean_post_cache() {}
function get_permalink( $p ) { return 'http://example.test/?p=' . ( is_object( $p ) ? $p->ID : $p ); }
function get_preview_post_link( $id ) { return get_permalink( $id ) . '&preview=true'; }
function maybe_unserialize( $v ) { return $v; }
function maybe_serialize( $v ) { return is_array( $v ) || is_object( $v ) ? serialize( $v ) : $v; }
function is_protected_meta( $k ) { return '' !== (string) $k && '_' === ( (string) $k )[0]; }
function registered_meta_key_exists() { return false; }
function post_type_exists( $t ) { return in_array( $t, array( 'page', 'post', 'product', 'attachment', 'et_header_layout', 'et_body_layout', 'et_footer_layout', 'et_pb_layout', 'kapp_mcp_snapshot' ), true ); }
function get_post_types() { return array( 'page' => 'page', 'post' => 'post', 'product' => 'product', 'kapp_mcp_snapshot' => 'kapp_mcp_snapshot' ); }
// Stubs that the test probes define themselves before loading this file.
if ( ! function_exists( 'get_option' ) ) {
	$GLOBALS['options'] = $GLOBALS['options'] ?? array();
	function get_option( $n, $d = false ) { return array_key_exists( $n, $GLOBALS['options'] ) ? $GLOBALS['options'][ $n ] : $d; }
	function update_option( $n, $v ) { $GLOBALS['options'][ $n ] = $v; return true; }
	function delete_option( $n ) { unset( $GLOBALS['options'][ $n ] ); return true; }
}
if ( ! function_exists( 'wp_delete_post' ) ) {
	function wp_delete_post( $id, $force = false ) { $GLOBALS['deleted'][] = array( (int) $id, (bool) $force ); unset( $GLOBALS['posts'][ (int) $id ] ); return true; }
}
if ( ! function_exists( 'wp_cache_flush' ) ) {
	function wp_cache_flush() { return true; }
}
if ( ! function_exists( 'get_page_template_slug' ) ) {
	function get_page_template_slug( $p ) { return get_post_meta( $p->ID, '_wp_page_template', true ); }
}

// v0.2 C-1: only the designated agent user may use MCP. Existing suites act as user 1.
$GLOBALS['options']['kapp_mcp_agent_user'] = $GLOBALS['options']['kapp_mcp_agent_user'] ?? 1;

require dirname( __DIR__ ) . '/kapp-mcp/kapp-mcp.php';
