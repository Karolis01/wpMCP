<?php
/**
 * Containment unit tests (fake WordPress, no network, no DB).
 *
 * Covers each denial plus the allowed path and untouched-sibling checks.
 * Fake-WP only: it does not prove real WordPress behaviour.
 *
 * Run: php tests/unit/run.php   Exit: 0 = all passed, 1 = failures.
 */

error_reporting( E_ALL );
ini_set( 'display_errors', '1' );
define( 'ABSPATH', __DIR__ . '/fakewp/' );

/* ---- Extra stubs (before the harness so the plugin sees them) ---- */
class ET_Core_PageResource {
	public static function remove_static_resources( $a, $b ) {
		if ( ! empty( $GLOBALS['throw_cache'] ) ) {
			throw new RuntimeException( 'synthetic cache failure /var/www/secret-path' );
		}
	}
}
class WP_Query {
	public $posts = array(), $found_posts = 0;
	public function __construct( $q ) {
		$types = (array) $q['post_type'];
		foreach ( $GLOBALS['posts'] as $p ) {
			if ( in_array( 'any', $types, true ) || in_array( $p->post_type, $types, true ) ) {
				$this->posts[] = $p;
			}
		}
		$this->found_posts = count( $this->posts );
	}
}
class Unit_REST_Server {
	public function response_to_data( $r, $embed ) { return $r->data; }
}
function rest_do_request( $req ) {
	$GLOBALS['rest_log'][] = array( $req->method, $req->route, $req->query );
	return new WP_REST_Response( $GLOBALS['rest_reply'][1] ?? array( 'ok' => true ), $GLOBALS['rest_reply'][0] ?? 200 );
}
function rest_get_server() { return new Unit_REST_Server(); }
function remove_action() {}
function wp_tempnam( $n = '' ) { return tempnam( sys_get_temp_dir(), 'kappunit' ); }
function wp_delete_file( $f ) { @unlink( $f ); }
function sanitize_file_name( $n ) { return preg_replace( '/[^A-Za-z0-9._-]/', '', $n ); }
function wp_max_upload_size() { return 0; }
function media_handle_sideload( $file, $post_id = 0, $title = null ) {
	$GLOBALS['sideloaded'][] = array( 'name' => $file['name'], 'bytes' => file_get_contents( $file['tmp_name'] ) );
	@unlink( $file['tmp_name'] );
	return wp_insert_post( array( 'post_type' => 'attachment', 'post_title' => (string) $title, 'post_parent' => $post_id ) );
}
function wp_get_attachment_url( $id ) { return 'http://example.test/uploads/' . $id; }
function wp_safe_remote_get( $url, $args ) {
	$GLOBALS['http_log'][] = $url;
	$r = $GLOBALS['http_replies'][ $url ] ?? array( 'code' => 404, 'body' => '' );
	if ( isset( $r['body'] ) && isset( $args['filename'] ) ) {
		file_put_contents( $args['filename'], substr( $r['body'], 0, $args['limit_response_size'] ) );
	}
	return array( 'response' => array( 'code' => $r['code'] ), 'headers' => array( 'location' => $r['location'] ?? '' ) );
}
function wp_remote_retrieve_response_code( $r ) { return $r['response']['code']; }
function wp_remote_retrieve_header( $r, $h ) { return $r['headers'][ $h ] ?? ''; }
function wp_get_custom_css() { $p = $GLOBALS['css_post'] ?? 0; return $p ? get_post( $p )->post_content : ''; }
function wp_get_custom_css_post() { $p = $GLOBALS['css_post'] ?? 0; return $p ? get_post( $p ) : null; }
function wp_update_custom_css_post( $css ) { get_post( $GLOBALS['css_post'] )->post_content = $css; return get_post( $GLOBALS['css_post'] ); }
require __DIR__ . '/fake-wc.php';

require dirname( __DIR__ ) . '/harness.php';
a1_simulate_application();

/* ---- v0.2: this containment suite makes hundreds of deliberately refused writes;
 * rate limits and the failure lockout (S10) are tested in kapp-v02-safety.php. ---- */
$GLOBALS['test_filters']['kapp_mcp_write_limits'] = function () {
	return array( 'per_minute' => 100000, 'per_hour' => 100000, 'max_failures' => 100000, 'lockout' => 1 );
};
/* ---- Test tools registered through the public extension filter ---- */
$GLOBALS['test_filters']['kapp_mcp_tools'] = function ( $tools ) {
	// v0.2 S1: filter tools need an explicit category; these are content writes.
	$tools['zz_throw']   = Kapp_MCP_Tools::tool( 'test', array(), array(), function () { throw new RuntimeException( 'boom /var/www/html/wp-config.php UNIT-CANARY-RAW' ); }, false, 'content' );
	$tools['zz_wperror'] = Kapp_MCP_Tools::tool( 'test', array(), array(), function () { return new WP_Error( 'db_query_error', 'SQL error near UNIT-CANARY-RAW in /srv/site' ); }, false, 'content' );
	return $tools;
};

$fails = 0;
$count = 0;
function check( $name, $ok, $info = '' ) {
	global $fails, $count;
	++$count;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || '' === $info ? '' : "\n     " . $info ) . "\n";
	if ( ! $ok ) {
		++$fails;
	}
}
function raw( $body, $headers = array() ) {
	$req = new WP_REST_Request();
	foreach ( $headers as $k => $v ) {
		$req->set_header( $k, $v );
	}
	$req->set_body( $body );
	return Kapp_MCP_Server::handle( $req );
}
function mcp( $msg, $headers = array() ) { return raw( json_encode( $msg ), $headers ); }
/**
 * v0.2 adaptation: act as an up-to-date, confirming client. Writes to existing
 * objects carry the current modified value (S7) and write tools confirm=true (S8);
 * restores of older/forged snapshots acknowledge later edits. The policy, conflict
 * and confirmation behaviour itself is tested in tests/unit/kapp-v02-safety.php.
 */
function adapt( $name, $args ) {
	if ( isset( $args['id'] ) && is_int( $args['id'] ) && in_array( $name, array( 'update_post', 'replace_in_post', 'divi_edit_block', 'update_post_meta', 'delete_post', 'wc_save_product' ), true ) && ! isset( $args['expected_modified'] ) && get_post( $args['id'] ) ) {
		$args['expected_modified'] = get_post( $args['id'] )->post_modified_gmt;
	}
	if ( 'update_custom_css' === $name && ! isset( $args['expected_modified'] ) && ! empty( $GLOBALS['css_post'] ) ) {
		$args['expected_modified'] = get_post( $GLOBALS['css_post'] )->post_modified_gmt;
	}
	if ( 'restore_snapshot' === $name && ! isset( $args['expected_modified'] ) && is_int( $args['snapshot_id'] ?? null ) ) {
		$snap = Kapp_MCP_Snapshots::load( $args['snapshot_id'] );
		// Never serialize a hostile stored option graph from the test side.
		$safe = $snap && ( 'option' !== $snap['kind'] || true === Kapp_MCP_Policy::validate_option_graph( get_option( (string) $snap['target'] ) ) );
		if ( $safe ) {
			$args['expected_modified'] = Kapp_MCP_Snapshots::token( $snap['kind'], (string) $snap['target'] );
		}
	}
	if ( 'read' !== ( Kapp_MCP_Guard::BUILTIN[ $name ] ?? 'content' ) ) {
		$args['confirm'] = $args['confirm'] ?? true;
	}
	return $args;
}
function u_opt( $a ) { return Kapp_MCP_Tools::update_option( adapt( 'update_option', $a ) ); }
function u_restore( $a ) { return Kapp_MCP_Tools::restore_snapshot( adapt( 'restore_snapshot', $a ) ); }
/** Run a tool that v0.2 disables (S4) directly, to keep its dormant hardening covered. */
function dormant( $name, $args ) {
	$t  = Kapp_MCP_Tools::all()[ $name ];
	$ok = Kapp_MCP_Schema::validate_args( $args, (array) $t['props'], (array) ( $t['required'] ?? array() ) );
	$v  = is_wp_error( $ok ) ? $ok : call_user_func( $t['cb'], $args );
	if ( is_wp_error( $v ) ) {
		$m = new ReflectionMethod( 'Kapp_MCP_Tools', 'error_result' );
		$m->setAccessible( true );
		$r = $m->invoke( null, $v, $name );
	} else {
		$r = array( 'isError' => false, 'content' => array( array( 'text' => is_string( $v ) ? $v : wp_json_encode( $v ) ) ) );
	}
	$txt = $r['content'][0]['text'];
	$dec = json_decode( $txt, true );
	return array( 'error' => $r['isError'], 'text' => $txt, 'data' => null === $dec ? $txt : $dec, 'code' => $dec['error']['code'] ?? null, 'field' => $dec['error']['field'] ?? null );
}
function tool( $name, $args ) {
	if ( in_array( $name, array( 'wp_rest', 'upload_media' ), true ) ) {
		return dormant( $name, $args );
	}
	$args = isset( Kapp_MCP_Guard::BUILTIN[ $name ] ) ? adapt( $name, $args ) : $args;
	$res = mcp( array( 'jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => array( 'name' => $name, 'arguments' => $args ) ) );
	$r   = $res->data['result'];
	$txt = $r['content'][0]['text'];
	$dec = json_decode( $txt, true );
	return array( 'error' => $r['isError'], 'text' => $txt, 'data' => null === $dec ? $txt : $dec, 'code' => $dec['error']['code'] ?? null, 'field' => $dec['error']['field'] ?? null );
}
function note( $name, $args ) {
	return mcp( array( 'jsonrpc' => '2.0', 'method' => 'tools/call', 'params' => array( 'name' => $name, 'arguments' => $args ) ) );
}
function mkpost( $title = 'T', $content = '<p>hello</p>', $type = 'page', $status = 'publish' ) {
	return wp_insert_post( array( 'post_type' => $type, 'post_title' => $title, 'post_content' => $content, 'post_status' => $status ) );
}
function nposts() { return count( $GLOBALS['posts'] ); }
function snap_ids() {
	return array_keys( array_filter( $GLOBALS['posts'], function ( $p ) { return 'kapp_mcp_snapshot' === $p->post_type; } ) );
}
/** Store a forged legacy snapshot payload exactly like the plugin would. */
function forge( $kind, $target, $data ) {
	return wp_insert_post( array( 'post_type' => 'kapp_mcp_snapshot', 'post_status' => 'private', 'post_title' => "$kind:$target", 'post_content' => base64_encode( serialize( $data ) ), 'meta_input' => array( '_kapp_kind' => $kind, '_kapp_target' => $target ) ) );
}

$GLOBALS['options'] = array(
	'blogname'           => 'Unit Site',
	'blogdescription'    => 'Tagline',
	'siteurl'            => 'http://example.test',
	'admin_email'        => 'admin@example.invalid',
	'users_can_register' => '0',
	'default_role'       => 'subscriber',
	'active_plugins'     => array( 'kapp-mcp/kapp-mcp.php' ),
	'unit_secret_token'  => 'UNIT-CANARY-OPTION',
	'kapp_mcp_write_policy' => array( 'content', 'publish', 'woo', 'settings', 'destructive' ),
	'kapp_mcp_agent_user' => 1,
	'kapp_internal'      => 'internal',
	'myplugin_color'     => 'red',
	'et_divi'            => array( 'accent_color' => '#2ea3f2', 'et_api_key' => 'UNIT-CANARY-NESTED', 'divi_integration_head' => '<script>x</script>', 'nested' => array( 'auth_token' => 'UNIT-CANARY-DEEP', 'size' => 12 ) ),
);

/* ======================== C1 notifications / batches ======================== */
$n0 = nposts();
$r  = note( 'create_post', array( 'title' => 'via notification' ) );
check( 'C1 notification tools/call create_post: HTTP 202, no body, no write', 202 === $r->status && null === $r->data && nposts() === $n0 );
$r = note( 'update_option', array( 'name' => 'blogname', 'value' => 'PWNED' ) );
check( 'C1 notification update_option: 202, blogname untouched', 202 === $r->status && 'Unit Site' === get_option( 'blogname' ) );
$r = note( 'no_such_tool', array() );
check( 'C1 notification for an unknown tool: 202, no body', 202 === $r->status && null === $r->data );
$r = mcp( array( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => array( 'name' => 'create_post', 'arguments' => array( 'title' => 'batch' ) ) ) ) );
check( 'C1 batch without negotiated batch version → -32600, member not executed', -32600 === ( $r->data['error']['code'] ?? 0 ) && nposts() === $n0 );
$r = mcp( array( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping' ) ), array( 'MCP-Protocol-Version' => '2025-06-18' ) );
check( 'C1 batch under 2025-06-18 → -32600', -32600 === ( $r->data['error']['code'] ?? 0 ) );
$r = mcp(
	array(
		array( 'jsonrpc' => '2.0', 'id' => 'a', 'method' => 'ping' ),
		array( 'jsonrpc' => '2.0', 'method' => 'tools/call', 'params' => array( 'name' => 'create_post', 'arguments' => array( 'title' => 'batched notification' ) ) ),
	),
	array( 'MCP-Protocol-Version' => '2025-03-26' )
);
check( 'C1 batch under 2025-03-26: request answered, notification member not executed', is_array( $r->data ) && 1 === count( $r->data ) && 'a' === $r->data[0]['id'] && nposts() === $n0, json_encode( $r->data ) );
$big = array();
for ( $i = 0; $i < 21; $i++ ) {
	$big[] = array( 'jsonrpc' => '2.0', 'id' => $i, 'method' => 'ping' );
}
$r = mcp( $big, array( 'MCP-Protocol-Version' => '2025-03-26' ) );
check( 'C1 batch over the 20-message cap → -32600', -32600 === ( $r->data['error']['code'] ?? 0 ) );
$r = raw( '[]', array( 'MCP-Protocol-Version' => '2025-03-26' ) );
check( 'C1 empty batch → -32600', -32600 === ( $r->data['error']['code'] ?? 0 ) );
foreach ( array( 'null' => null, 'bool' => true, 'float' => 1.5, 'object' => array( 'x' => 1 ) ) as $label => $bad_id ) {
	$r = mcp( array( 'jsonrpc' => '2.0', 'id' => $bad_id, 'method' => 'tools/call', 'params' => array( 'name' => 'create_post', 'arguments' => array( 'title' => 'bad id' ) ) ) );
	check( "C1 id of type $label → -32600, no write", -32600 === ( $r->data['error']['code'] ?? 0 ) && nposts() === $n0 );
}
$r = raw( '{"0":{"jsonrpc":"2.0","id":1,"method":"ping"}}' );
check( 'C1 object with key "0" is not a batch → -32600', -32600 === ( $r->data['error']['code'] ?? 0 ) );
$r = mcp( array( 'jsonrpc' => '2.0', 'id' => 9, 'method' => 'tools/call', 'params' => array( 'name' => 'get_post', 'arguments' => array( 5 ) ) ) );
check( 'C1/C2 arguments given as a list → -32602', -32602 === ( $r->data['error']['code'] ?? 0 ) );
$r = mcp( array( 'jsonrpc' => '2.0', 'id' => 9, 'method' => 'no/such/method<script>' ) );
check( 'C3/F-17 unknown method error does not echo the method name', -32601 === $r->data['error']['code'] && false === strpos( json_encode( $r->data ), 'script' ) );
$r = mcp( array( 'jsonrpc' => '2.0', 'id' => 9, 'method' => 'ping' ) );
check( 'C1 allowed path: request with id is answered', isset( $r->data['result'] ) && 9 === $r->data['id'] );

/* ======================== C2 strict validation ======================== */
$pid = mkpost( 'Strict', '<p>a</p>' );
$cases = array(
	array( 'get_post', array( 'id' => (string) $pid ), 'id', 'numeric string for integer' ),
	array( 'list_posts', array( 'per_page' => '1e1' ), 'per_page', '"1e1" for integer' ),
	array( 'get_post', array( 'id' => array( $pid ) ), 'id', 'array for integer' ),
	array( 'get_post', array( 'id' => $pid, 'include_meta' => 'true' ), 'include_meta', 'truthy string for boolean' ),
	array( 'get_post', array( 'id' => $pid, 'include_meta' => 1 ), 'include_meta', 'integer 1 for boolean' ),
	array( 'get_post', array(), 'id', 'missing required field' ),
	array( 'get_post', array( 'id' => null ), 'id', 'null for required integer' ),
	array( 'list_posts', array( 'status' => 'bogus' ), 'status', 'enum violation' ),
	array( 'list_posts', array( 'per_page' => 201 ), 'per_page', 'above maximum' ),
	array( 'get_post', array( 'id' => 0 ), 'id', 'below minimum' ),
	array( 'create_post', array( 'title' => str_repeat( 'x', 1001 ) ), 'title', 'over maxLength' ),
	array( 'create_post', array( 'title' => '' ), 'title', 'empty required string' ),
	array( 'get_post', array( 'id' => $pid, 'UNIT-CANARY-PROP' => 1 ), 'UNIT-CANARY-PROP', 'unknown property' ),
	array( 'update_post_meta', array( 'id' => $pid, 'key' => '_et_pb_page_layout', 'value' => array( 'a' => array( 'b' => array( 'c' => array( 'd' => array( 'e' => array( 'f' => array( 'g' => array( 'h' => array( 'i' => array( 'j' => array( 'k' => array( 'l' => array( 'm' => array( 'n' => array( 'o' => array( 'p' => array( 'q' => 1 ) ) ) ) ) ) ) ) ) ) ) ) ) ) ) ) ) ), 'value.a.b.c.d.e.f.g.h.i.j.k.l.m.n.o.p', 'nesting deeper than 16' ),
);
foreach ( $cases as $c ) {
	$r = tool( $c[0], $c[1] );
	check( "C2 {$c[0]} {$c[3]} → invalid_input naming '{$c[2]}'", $r['error'] && 'invalid_input' === $r['code'] && $c[2] === $r['field'], $r['text'] );
}
$r = raw( '{"jsonrpc":"2.0","id":8,"method":"tools/call","params":{"name":"get_post","arguments":{"id":' . $pid . '.0}}}' );
$t = json_decode( $r->data['result']['content'][0]['text'], true );
check( "C2 get_post float {$pid}.0 for integer → invalid_input naming 'id'", true === $r->data['result']['isError'] && 'invalid_input' === $t['error']['code'] && 'id' === $t['error']['field'] );
$r = tool( 'update_post', array( 'id' => $pid, 'title' => 'x', 'status' => 'UNIT-CANARY-VALUE' ) );
check( 'C2 error names the field only, never echoes the value', 'invalid_input' === $r['code'] && false === strpos( $r['text'], 'UNIT-CANARY-VALUE' ) && 'Strict' === get_post( $pid )->post_title );
$r = tool( 'get_post', array( 'id' => $pid, 'include_meta' => false, 'max_chars' => 100 ) );
check( 'C2 allowed path: valid typed arguments pass', ! $r['error'] && $pid === $r['data']['id'] );
$list = mcp( array( 'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list' ) );
$schemas = array_column( $list->data['result']['tools'], 'inputSchema', 'name' );
check( 'C2 tools/list declares additionalProperties:false for every tool', ! in_array( true, array_map( function ( $s ) { return true !== ( false === $s['additionalProperties'] ); }, $schemas ), true ) );

/* ======================== C3 stable redacted errors ======================== */
$r = tool( 'zz_throw', array() );
check( 'C3 exception → write_failed without raw text/path', 'write_failed' === $r['code'] && false === strpos( $r['text'], 'UNIT-CANARY-RAW' ) && false === strpos( $r['text'], 'wp-config' ), $r['text'] );
$r = tool( 'zz_wperror', array() );
check( 'C3 foreign WP_Error code → write_failed, message redacted', 'write_failed' === $r['code'] && false === strpos( $r['text'], 'UNIT-CANARY-RAW' ) && false === strpos( $r['text'], '/srv' ), $r['text'] );
$r = tool( 'get_post', array( 'id' => 999999 ) );
check( 'C3 not_found uses the ADR code', 'not_found' === $r['code'] );
$GLOBALS['throw_cache'] = true;
$r = tool( 'update_post', array( 'id' => $pid, 'title' => 'Saved despite cache' ) );
$GLOBALS['throw_cache'] = false;
check( 'C3/B37 cache listener failure after a write: success + cache_warning, write kept, no raw text', ! $r['error'] && isset( $r['data']['cache_warning'] ) && 'Saved despite cache' === get_post( $pid )->post_title && false === strpos( $r['text'], 'secret-path' ), $r['text'] );

/* ======================== C4 wp_rest ======================== */
$GLOBALS['rest_log'] = array();
foreach ( array( 'POST', 'PUT', 'PATCH', 'DELETE', 'post' ) as $m ) {
	$r = tool( 'wp_rest', array( 'method' => $m, 'path' => '/wp/v2/posts' ) );
	check( "C4 wp_rest $m → forbidden", 'forbidden' === $r['code'] );
}
$denied_routes = array( '/kapp-mcp/v1/mcp', '/wp/v2/users', '/wp/v2/users/me', '/wp/v2/users/1/application-passwords', '/wp/v2/plugins', '/wp/v2/themes', '/wp/v2/settings', '/wc/v3/orders', '/wc/v3/customers', '/wc/v3/system_status', '/WP/V2/USERS', '//wp/v2/users', '/wp/v2/posts/../users', '/wp/v2/block-renderer/core/archives', '/batch/v1', '/' );
foreach ( $denied_routes as $route ) {
	$r = tool( 'wp_rest', array( 'path' => $route ) );
	check( "C4 wp_rest GET $route refused", $r['error'] && in_array( $r['code'], array( 'forbidden', 'invalid_input' ), true ), $r['text'] );
}
foreach ( array( '/wp/v2/posts?context=edit', '/wp/v2/posts%2F..%2Fusers', "/wp/v2/posts\n" ) as $route ) {
	$r = tool( 'wp_rest', array( 'path' => $route ) );
	check( 'C4 wp_rest odd path ' . json_encode( $route ) . ' → invalid_input', 'invalid_input' === $r['code'] );
}
$r = tool( 'wp_rest', array( 'path' => '/wp/v2/posts', 'query' => array( '_method' => 'DELETE' ) ) );
check( 'C4 wp_rest query _method → forbidden', 'forbidden' === $r['code'] );
$r = tool( 'wp_rest', array( 'path' => '/wp/v2/posts', 'query' => array( 'context' => 'edit' ) ) );
check( 'C4 wp_rest context=edit → forbidden', 'forbidden' === $r['code'] );
$r = tool( 'wp_rest', array( 'path' => '/wp/v2/posts', 'body' => array( 'title' => 'x' ) ) );
check( 'C4 wp_rest body → invalid_input (field removed)', 'invalid_input' === $r['code'] && 'body' === $r['field'] );
check( 'C4 no denied call reached rest_do_request', array() === $GLOBALS['rest_log'], json_encode( $GLOBALS['rest_log'] ) );
$r = tool( 'wp_rest', array( 'path' => '/wp/v2/posts', 'query' => array( 'per_page' => 5 ) ) );
check( 'C4 allowed GET /wp/v2/posts succeeds', ! $r['error'] && 200 === $r['data']['status'] && 1 === count( $GLOBALS['rest_log'] ) && 'GET' === $GLOBALS['rest_log'][0][0] );
$r = tool( 'wp_rest', array( 'method' => 'HEAD', 'path' => '/wc/v3/products/12' ) );
check( 'C4 allowed HEAD /wc/v3/products/12 succeeds', ! $r['error'] );
$GLOBALS['rest_reply'] = array( 404, array( 'code' => 'rest_post_invalid_id', 'message' => 'Invalid post ID.', 'data' => array( 'status' => 404 ) ) );
$r = tool( 'wp_rest', array( 'path' => '/wp/v2/posts/999999' ) );
check( 'C4 REST 404 → isError not_found with status', $r['error'] && 'not_found' === $r['code'] && 404 === $r['data']['error']['status'] && 'rest_post_invalid_id' === $r['data']['error']['rest_code'], $r['text'] );
$GLOBALS['rest_reply'] = array( 400, array( 'code' => 'rest_invalid_param' ) );
$r = tool( 'wp_rest', array( 'path' => '/wp/v2/posts', 'query' => array( 'per_page' => 1000 ) ) );
check( 'C4 REST 400 → isError invalid_input with status', 'invalid_input' === $r['code'] && 400 === $r['data']['error']['status'] );
unset( $GLOBALS['rest_reply'] );
$GLOBALS['test_filters']['kapp_mcp_rest_read_routes'] = function () { return array( '/myplugin/v1/items', '/wp/v2/users', '/kapp-mcp/v1/mcp' ); };
$r1 = tool( 'wp_rest', array( 'path' => '/myplugin/v1/items' ) );
$r2 = tool( 'wp_rest', array( 'path' => '/wp/v2/users' ) );
$r3 = tool( 'wp_rest', array( 'path' => '/kapp-mcp/v1/mcp' ) );
unset( $GLOBALS['test_filters']['kapp_mcp_rest_read_routes'] );
check( 'C4 extension filter adds a route, cannot re-enable users or recursion', ! $r1['error'] && 'forbidden' === $r2['code'] && 'forbidden' === $r3['code'] );

/* ======================== C5 options ======================== */
$denied_opts = array( 'siteurl', 'home', 'active_plugins', 'users_can_register', 'default_role', 'admin_email', 'unit_secret_token', 'kapp_internal', '_kapp_x', 'auth_key', 'BLOGNAME', 'myplugin_color' );
$before      = $GLOBALS['options'];
foreach ( $denied_opts as $o ) {
	$g = tool( 'get_option', array( 'name' => $o ) );
	$u = tool( 'update_option', array( 'name' => $o, 'value' => 'PWNED' ) );
	$d = tool( 'update_option', array( 'name' => $o, 'delete' => true ) );
	check( "C5 option $o: get/update/delete forbidden", 'forbidden' === $g['code'] && 'forbidden' === $u['code'] && 'forbidden' === $d['code'] );
}
check( 'C5 denied writes changed no option', $before === $GLOBALS['options'] );
$exists  = tool( 'get_option', array( 'name' => 'unit_secret_token' ) );
$missing = tool( 'get_option', array( 'name' => 'unit_secret_missing' ) );
check( 'C5 denied read does not reveal existence (identical answers)', $exists['text'] === $missing['text'] && false === strpos( $exists['text'], 'UNIT-CANARY' ) );
$s = tool( 'search_options', array( 'pattern' => '%' ) );
$names = array_column( $s['data'], 'option_name' );
check( 'C5 search_options "%" lists only allowlisted names', array( 'blogdescription', 'blogname', 'et_divi' ) === $names, json_encode( $names ) );
$s = tool( 'search_options', array( 'pattern' => 'site%' ) );
check( 'C5 search_options does not list siteurl', array() === $s['data'] );
$g = tool( 'get_option', array( 'name' => 'et_divi' ) );
check( 'C5 nested credential/integration keys hidden from reads', ! $g['error'] && '#2ea3f2' === $g['data']['value']['accent_color'] && false === strpos( $g['text'], 'UNIT-CANARY' ) && false === strpos( $g['text'], 'integration' ) && 12 === $g['data']['value']['nested']['size'], $g['text'] );
$g = tool( 'get_option', array( 'name' => 'et_divi', 'path' => 'et_api_key' ) );
check( 'C5 path into a hidden key → forbidden', 'forbidden' === $g['code'] );
$u = tool( 'update_option', array( 'name' => 'et_divi', 'path' => 'nested.auth_token', 'value' => 'x' ) );
check( 'C5 write to a hidden nested path → forbidden', 'forbidden' === $u['code'] && 'UNIT-CANARY-DEEP' === get_option( 'et_divi' )['nested']['auth_token'] );
$u = tool( 'update_option', array( 'name' => 'et_divi', 'value' => array( 'accent_color' => '#000', 'my_api_key' => 'x' ) ) );
check( 'C5 full value containing a hidden key → forbidden', 'forbidden' === $u['code'] );
$u = tool( 'update_option', array( 'name' => 'et_divi', 'value' => array( 'accent_color' => '#000000', 'nested' => array( 'size' => 14 ) ) ) );
$v = get_option( 'et_divi' );
check( 'C5 full replacement keeps hidden keys it cannot see', ! $u['error'] && '#000000' === $v['accent_color'] && 'UNIT-CANARY-NESTED' === $v['et_api_key'] && '<script>x</script>' === $v['divi_integration_head'] && 'UNIT-CANARY-DEEP' === $v['nested']['auth_token'] && 14 === $v['nested']['size'], json_encode( $v ) );
$u = tool( 'update_option', array( 'name' => 'blogname', 'value' => 'New Name' ) );
check( 'C5 allowed option write works, sibling untouched', ! $u['error'] && $u['data']['snapshot_id'] > 0 && 'New Name' === get_option( 'blogname' ) && 'Tagline' === get_option( 'blogdescription' ) && 'http://example.test' === get_option( 'siteurl' ) );
$GLOBALS['test_filters']['kapp_mcp_option_allowlist'] = function () { return array( 'myplugin_color', 'kapp_internal', 'myplugin_api_token', 'siteurl' ); };
$a1 = tool( 'get_option', array( 'name' => 'myplugin_color' ) );
$a2 = tool( 'get_option', array( 'name' => 'kapp_internal' ) );
$a3 = tool( 'get_option', array( 'name' => 'siteurl' ) );
unset( $GLOBALS['test_filters']['kapp_mcp_option_allowlist'] );
check( 'C5 allowlist filter extends, but cannot expose kapp/credential/denied names', ! $a1['error'] && 'forbidden' === $a2['code'] && 'forbidden' === $a3['code'] );

/* ======================== C6 post meta ======================== */
$mp = mkpost( 'Meta page' );
$GLOBALS['meta'][ $mp ] = array( '_edit_lock' => array( '1:1' ), '_kapp_kind' => array( 'x' ), 'random_key' => array( 'r' ), '_et_pb_page_layout' => array( 'et_right_sidebar' ) );
foreach ( array( '_kapp_kind', '_kapp_target', '_edit_lock', 'random_key', '_wp_attached_file', '_regular_price' ) as $k ) {
	$r = tool( 'update_post_meta', array( 'id' => $mp, 'key' => $k, 'value' => 'PWNED' ) );
	$d = tool( 'update_post_meta', array( 'id' => $mp, 'key' => $k, 'delete' => true ) );
	check( "C6 meta key $k: write/delete forbidden", 'forbidden' === $r['code'] && 'forbidden' === $d['code'] );
}
check( 'C6 denied meta writes changed nothing', '1:1' === get_post_meta( $mp, '_edit_lock', true ) && 'x' === get_post_meta( $mp, '_kapp_kind', true ) && 'r' === get_post_meta( $mp, 'random_key', true ) && ! metadata_exists( 'post', $mp, '_regular_price' ) );
$g = tool( 'get_post', array( 'id' => $mp, 'include_meta' => true ) );
check( 'C6 get_post include_meta returns allowlisted keys only', array( '_et_pb_page_layout' ) === array_keys( $g['data']['meta'] ), json_encode( $g['data']['meta'] ) );
$r = tool( 'update_post_meta', array( 'id' => $mp, 'key' => '_et_pb_page_layout', 'value' => 'et_full_width_page' ) );
check( 'C6 allowlisted Divi key write works, siblings untouched', ! $r['error'] && 'et_full_width_page' === get_post_meta( $mp, '_et_pb_page_layout', true ) && 'r' === get_post_meta( $mp, 'random_key', true ) );
// C6 remains the authenticated agent user (read allowed) while its object capability is denied.
$GLOBALS['test_cap_fn'] = function ( $cap ) { return ! in_array( $cap, array( 'edit_post', 'edit_post_meta' ), true ); };
$r = tool( 'update_post_meta', array( 'id' => $mp, 'key' => '_et_pb_page_layout', 'value' => 'et_no_sidebar' ) );
unset( $GLOBALS['test_cap_fn'] );
check( 'C6 capability/auth check respected for allowlisted key', 'forbidden' === $r['code'] && 'et_full_width_page' === get_post_meta( $mp, '_et_pb_page_layout', true ) );
$n0 = nposts();
$r  = tool( 'create_post', array( 'title' => 'With bad meta', 'meta' => array( '_et_pb_page_layout' => 'x', '_kapp_kind' => 'y' ) ) );
check( 'C6 create_post with a denied meta key → forbidden, nothing created', 'forbidden' === $r['code'] && nposts() === $n0 );
$r = tool( 'create_post', array( 'title' => 'With good meta', 'meta' => array( '_et_pb_page_layout' => 'et_no_sidebar' ) ) );
check( 'C6 create_post with an allowlisted meta key works', ! $r['error'] && 'et_no_sidebar' === get_post_meta( $r['data']['id'], '_et_pb_page_layout', true ) );
$GLOBALS['test_filters']['kapp_mcp_meta_allowlist'] = function () { return array( 'myplugin_subtitle', '_kapp_kind', 'my_secret_token' ); };
$a1 = tool( 'update_post_meta', array( 'id' => $mp, 'key' => 'myplugin_subtitle', 'value' => 'Sub' ) );
$a2 = tool( 'update_post_meta', array( 'id' => $mp, 'key' => '_kapp_kind', 'value' => 'y' ) );
$a3 = tool( 'update_post_meta', array( 'id' => $mp, 'key' => 'my_secret_token', 'value' => 'y' ) );
unset( $GLOBALS['test_filters']['kapp_mcp_meta_allowlist'] );
check( 'C6 meta allowlist filter extends, cannot expose _kapp_* or credential-shaped keys', ! $a1['error'] && 'forbidden' === $a2['code'] && 'forbidden' === $a3['code'] );

/* ======================== C7 internal records ======================== */
$ip = mkpost( 'Internal target', 'body' );
$w  = tool( 'update_post', array( 'id' => $ip, 'title' => 'Changed' ) );
$sid = $w['data']['snapshot_id'];
$snap_before = serialize( get_post( $sid ) );
$ghost       = tool( 'get_post', array( 'id' => 999998 ) );
$probes      = array(
	array( 'get_post', array( 'id' => $sid ) ),
	array( 'get_post', array( 'id' => $sid, 'include_meta' => true ) ),
	array( 'update_post', array( 'id' => $sid, 'title' => 'x' ) ),
	array( 'replace_in_post', array( 'id' => $sid, 'find' => 'a', 'replace' => 'b' ) ),
	array( 'delete_post', array( 'id' => $sid ) ),
	array( 'update_post_meta', array( 'id' => $sid, 'key' => '_et_pb_page_layout', 'value' => 'x' ) ),
	array( 'divi_outline', array( 'id' => $sid ) ),
	array( 'divi_get_block', array( 'id' => $sid, 'path' => '0' ) ),
	array( 'divi_find_blocks', array( 'id' => $sid, 'text' => 'a' ) ),
	array( 'divi_edit_block', array( 'id' => $sid, 'path' => '0', 'action' => 'delete' ) ),
	array( 'divi_validate', array( 'id' => $sid ) ),
	array( 'upload_media', array( 'base64' => base64_encode( 'x' ), 'filename' => 'a.txt', 'post_id' => $sid ) ),
	array( 'create_post', array( 'title' => 'child', 'parent' => $sid ) ),
);
foreach ( $probes as $p ) {
	$r = tool( $p[0], $p[1] );
	check( "C7 {$p[0]} on a snapshot record → not_found", 'not_found' === $r['code'], $r['text'] );
}
check( 'C7 snapshot answer is identical to a missing post', tool( 'get_post', array( 'id' => $sid ) )['text'] === $ghost['text'] );
check( 'C7 snapshot record unchanged by all probes', serialize( get_post( $sid ) ) === $snap_before );
$r = tool( 'list_posts', array( 'post_type' => 'kapp_mcp_snapshot' ) );
check( 'C7 list_posts post_type=kapp_mcp_snapshot → empty', ! $r['error'] && 0 === $r['data']['total'] && array() === $r['data']['items'] );
$r = tool( 'list_posts', array( 'post_type' => 'any' ) );
check( 'C7 list_posts any never includes snapshots', ! in_array( 'kapp_mcp_snapshot', array_column( $r['data']['items'], 'type' ), true ) );
$n0 = nposts();
$r  = tool( 'create_post', array( 'title' => 'forged', 'post_type' => 'kapp_mcp_snapshot' ) );
check( 'C7 create_post post_type=kapp_mcp_snapshot refused', 'invalid_input' === $r['code'] && nposts() === $n0 );
$r = tool( 'get_post', array( 'id' => $ip ) );
check( 'C7 allowed path: the ordinary post stays readable', ! $r['error'] && 'Changed' === $r['data']['title'] );

/* ======================== C8 restore containment ======================== */
$rp      = mkpost( 'Restore me', 'orig' );
$GLOBALS['meta'][ $rp ]['_edit_lock'] = array( 'lock' );
$forgeds = array(
	'meta_input'  => array( 'post_title' => 'x', 'meta_input' => array( '_edit_lock' => 'PWNED' ) ),
	'tax_input'   => array( 'post_title' => 'x', 'tax_input' => array( 'category' => array( 1 ) ) ),
	'post_author' => array( 'post_title' => 'x', 'post_author' => 1 ),
	'post_type'   => array( 'post_title' => 'x', 'post_type' => 'kapp_mcp_snapshot' ),
	'bad_status'  => array( 'post_title' => 'x', 'post_status' => 'inherit' ),
	'object_val'  => array( 'post_title' => array( 'x' ) ),
);
foreach ( $forgeds as $label => $payload ) {
	$f0 = forge( 'post', (string) $rp, $payload );
	$s0 = count( snap_ids() );
	$r  = tool( 'restore_snapshot', array( 'snapshot_id' => $f0 ) );
	check( "C8 post snapshot with $label → recovery_required, no write", 'recovery_required' === $r['code'] && 'Restore me' === get_post( $rp )->post_title && 'lock' === get_post_meta( $rp, '_edit_lock', true ) && count( snap_ids() ) === $s0, $r['text'] );
}
$f1 = forge( 'option', 'siteurl', array( 'name' => 'siteurl', 'exists' => true, 'value' => 'http://evil.invalid' ) );
$r  = tool( 'restore_snapshot', array( 'snapshot_id' => $f1 ) );
check( 'C8 option snapshot for a denied option → recovery_required, untouched', 'recovery_required' === $r['code'] && 'http://example.test' === get_option( 'siteurl' ) );
$f2 = forge( 'option', 'blogname', array( 'name' => 'blogname', 'exists' => true, 'value' => 'x', 'autoload' => 'yes' ) );
$r  = tool( 'restore_snapshot', array( 'snapshot_id' => $f2 ) );
check( 'C8 option snapshot with an extra key → recovery_required', 'recovery_required' === $r['code'] && 'New Name' === get_option( 'blogname' ) );
$f3 = forge( 'meta', "$rp:_edit_lock", array( 'post_id' => $rp, 'key' => '_edit_lock', 'exists' => true, 'values' => array( 'PWNED' ) ) );
$r  = tool( 'restore_snapshot', array( 'snapshot_id' => $f3 ) );
check( 'C8 meta snapshot for a denied key → recovery_required', 'recovery_required' === $r['code'] && 'lock' === get_post_meta( $rp, '_edit_lock', true ) );
$f4 = forge( 'meta', "$rp:_kapp_kind", array( 'post_id' => $rp, 'key' => '_kapp_kind', 'exists' => true, 'values' => array( 'x' ) ) );
check( 'C8 meta snapshot for _kapp_* → recovery_required', 'recovery_required' === tool( 'restore_snapshot', array( 'snapshot_id' => $f4 ) )['code'] );
$f5 = forge( 'shell', 'x', array( 'cmd' => 'id' ) );
check( 'C8 unknown snapshot kind → recovery_required', 'recovery_required' === tool( 'restore_snapshot', array( 'snapshot_id' => $f5 ) )['code'] );
check( 'C8 restore of a non-snapshot id → not_found', 'not_found' === tool( 'restore_snapshot', array( 'snapshot_id' => $rp ) )['code'] );
$prod = mkpost( 'A product', '', 'product' );
$psnap = forge( 'post', (string) $prod, array( 'post_title' => 'old' ) );
$GLOBALS['meta'][ $psnap ]['_kapp_post_type'] = array( 'page' );
check( 'C8 post snapshot recorded for another post type → recovery_required', 'recovery_required' === tool( 'restore_snapshot', array( 'snapshot_id' => $psnap ) )['code'] && 'A product' === get_post( $prod )->post_title );
// Partial failure is reported truthfully (meta restore refuses the 2nd value).
$GLOBALS['meta'][ $rp ]['_et_pb_page_layout'] = array( 'now' );
$f6 = forge( 'meta', "$rp:_et_pb_page_layout", array( 'post_id' => $rp, 'key' => '_et_pb_page_layout', 'exists' => true, 'values' => array( 'v1', 'v2', 'v3' ) ) );
$GLOBALS['fail_add_meta'] = '_et_pb_page_layout';
$r = tool( 'restore_snapshot', array( 'snapshot_id' => $f6 ) );
unset( $GLOBALS['fail_add_meta'] );
check( 'C8 partial meta restore → partial_failure with undo id, not success', 'partial_failure' === $r['code'] && ! empty( $r['data']['error']['undo_this_restore'] ), $r['text'] );
$ok = tool( 'update_post', array( 'id' => $rp, 'title' => 'Edited', 'content' => '<p>edited</p>' ) );
$r  = tool( 'restore_snapshot', array( 'snapshot_id' => $ok['data']['snapshot_id'] ) );
check( 'C8 allowed path: legitimate post restore works, other meta untouched', ! $r['error'] && 'Restore me' === get_post( $rp )->post_title && 'orig' === get_post( $rp )->post_content && 'lock' === get_post_meta( $rp, '_edit_lock', true ) );

/* ======================== C9 snapshot failure aborts the write ======================== */
$sp = mkpost( 'Snap page', '<p>one</p>' );
$GLOBALS['meta'][ $sp ]['_et_pb_page_layout'] = array( 'orig' );
$GLOBALS['css_post'] = mkpost( 'css', 'body{}', 'custom_css' );
$prod2 = mkpost( 'Prod', '', 'product' );
$restorable = tool( 'update_option', array( 'name' => 'blogdescription', 'value' => 'Changed tagline' ) )['data']['snapshot_id'];
$state = function () use ( $sp, $prod2 ) {
	return serialize( array( get_post( $sp ), get_post_meta( $sp ), get_option( 'blogname' ), get_option( 'blogdescription' ), get_post( $GLOBALS['css_post'] ), get_post( $prod2 ), get_post_meta( $prod2 ) ) );
};
$before = $state();
$GLOBALS['fail_snapshot'] = true;
$writes = array(
	array( 'update_post', array( 'id' => $sp, 'title' => 'x' ) ),
	array( 'update_post', array( 'id' => $sp, 'template' => 'default' ) ), // RC fix 2: templates are validated; 'default' is always valid.
	array( 'replace_in_post', array( 'id' => $sp, 'find' => 'one', 'replace' => 'two' ) ),
	array( 'divi_edit_block', array( 'id' => $sp, 'path' => '0', 'action' => 'delete' ) ),
	array( 'delete_post', array( 'id' => $sp ) ),
	array( 'update_post_meta', array( 'id' => $sp, 'key' => '_et_pb_page_layout', 'value' => 'x' ) ),
	array( 'update_option', array( 'name' => 'blogname', 'value' => 'x' ) ),
	array( 'update_custom_css', array( 'css' => 'a{}' ) ),
	array( 'wc_save_product', array( 'id' => $prod2, 'name' => 'x', 'regular_price' => '1' ) ),
	array( 'restore_snapshot', array( 'snapshot_id' => $restorable ) ),
);
foreach ( $writes as $w ) {
	$r = tool( $w[0], $w[1] );
	$expect = 'divi_edit_block' === $w[0] ? array( 'snapshot_failed', 'not_found' ) : array( 'snapshot_failed' );
	check( "C9 {$w[0]} with snapshot storage failing → snapshot_failed", in_array( $r['code'], $expect, true ), $r['text'] );
}
$GLOBALS['fail_snapshot'] = false;
check( 'C9 nothing was written by any of them', $before === $state() );
$p9 = mkpost( 'Divi page', '<!-- wp:divi/text /-->' );
$GLOBALS['fail_snapshot'] = true;
$r = tool( 'divi_edit_block', array( 'id' => $p9, 'path' => '0', 'action' => 'delete' ) );
$GLOBALS['fail_snapshot'] = false;
check( 'C9 divi_edit_block on a real block → snapshot_failed, content kept', 'snapshot_failed' === $r['code'] && '<!-- wp:divi/text /-->' === get_post( $p9 )->post_content );
$r = tool( 'update_post', array( 'id' => $sp, 'title' => 'Allowed' ) );
check( 'C9 allowed path: with storage working the write succeeds', ! $r['error'] && 'Allowed' === get_post( $sp )->post_title && $r['data']['snapshot_id'] > 0 );

/* ======================== C10 destructive flags ======================== */
$dp = mkpost( 'Delete me' );
$r  = tool( 'delete_post', array( 'id' => $dp, 'permanent' => true ) );
check( 'C10 delete_post permanent=true → invalid_input, post kept', 'invalid_input' === $r['code'] && 'publish' === get_post( $dp )->post_status );
foreach ( array( array( 'create_post', array( 'title' => 'f', 'force' => true ) ), array( 'update_post', array( 'id' => $dp, 'title' => 'f', 'force' => true ) ), array( 'replace_in_post', array( 'id' => $dp, 'find' => 'hello', 'replace' => 'x', 'force' => true ) ), array( 'divi_edit_block', array( 'id' => $dp, 'path' => '0', 'action' => 'delete', 'force' => true ) ), array( 'update_post', array( 'id' => $dp, 'title' => 'f', 'force' => false ) ) ) as $f ) {
	$r = tool( $f[0], $f[1] );
	check( "C10 {$f[0]} with force → invalid_input", 'invalid_input' === $r['code'] && 'force' === $r['field'] );
}
check( 'C10 force attempts changed nothing', 'Delete me' === get_post( $dp )->post_title && '<p>hello</p>' === get_post( $dp )->post_content );
$r = tool( 'delete_post', array( 'id' => $dp, 'permanent' => false ) );
check( 'C10 delete_post moves to trash (snapshot kept), never wp_delete_post', ! $r['error'] && 'trash' === get_post( $dp )->post_status && false === $r['data']['permanent'] && $r['data']['snapshot_id'] > 0 && empty( $GLOBALS['deleted'] ) );
$r = tool( 'delete_post', array( 'id' => $dp ) );
check( 'C10 deleting a trashed post is an explicit no-op', ! $r['error'] && true === $r['data']['noop'] && null !== get_post( $dp ) );

/* ======================== C11 replace_in_post ======================== */
$rc = mkpost( 'Replace', '<p>cat cat dog</p><p>bird</p>' );
$r  = tool( 'replace_in_post', array( 'id' => $rc, 'find' => 'cat', 'replace' => 'cow' ) );
check( 'C11 two matches without replace_all → ambiguous_match, no write', 'ambiguous_match' === $r['code'] && '<p>cat cat dog</p><p>bird</p>' === get_post( $rc )->post_content );
$r = tool( 'replace_in_post', array( 'id' => $rc, 'find' => 'zebra', 'replace' => 'x' ) );
check( 'C11 zero matches → not_found', 'not_found' === $r['code'] );
$r = tool( 'replace_in_post', array( 'id' => $rc, 'find' => '', 'replace' => 'x' ) );
check( 'C11 empty find → invalid_input', 'invalid_input' === $r['code'] && 'find' === $r['field'] );
$r = tool( 'replace_in_post', array( 'id' => $rc, 'find' => 'cat', 'replace' => 'cow', 'replace_all' => true ) );
check( 'C11 replace_all without expected_count → invalid_input', 'invalid_input' === $r['code'] && 'expected_count' === $r['field'] );
$r = tool( 'replace_in_post', array( 'id' => $rc, 'find' => 'cat', 'replace' => 'cow', 'replace_all' => true, 'expected_count' => 3 ) );
check( 'C11 replace_all with wrong expected_count → ambiguous_match, no write', 'ambiguous_match' === $r['code'] && false !== strpos( get_post( $rc )->post_content, 'cat cat' ) );
$r = tool( 'replace_in_post', array( 'id' => $rc, 'find' => 'cat', 'replace' => 'cow', 'expected_count' => 2 ) );
check( 'C11 expected_count>1 without replace_all → invalid_input', 'invalid_input' === $r['code'] );
$r = tool( 'replace_in_post', array( 'id' => $rc, 'find' => 'dog', 'replace' => 'fox' ) );
check( 'C11 exactly one match replaces it, siblings untouched', ! $r['error'] && '<p>cat cat fox</p><p>bird</p>' === get_post( $rc )->post_content );
$r = tool( 'replace_in_post', array( 'id' => $rc, 'find' => 'cat', 'replace' => 'cow', 'replace_all' => true, 'expected_count' => 2 ) );
check( 'C11 replace_all with matching expected_count replaces all', ! $r['error'] && 2 === $r['data']['replaced'] && '<p>cow cow fox</p><p>bird</p>' === get_post( $rc )->post_content );

/* ======================== C12 upload_media ======================== */
$GLOBALS['http_log'] = array();
$GLOBALS['sideloaded'] = array();
$secret_file = tempnam( sys_get_temp_dir(), 'kappsecret' );
file_put_contents( $secret_file, 'UNIT-CANARY-FILE' );
$n0 = nposts();
$r  = tool( 'upload_media', array( 'file_path' => $secret_file, 'filename' => 'innocent.txt' ) );
check( 'C12 file_path is rejected (invalid_input), nothing uploaded', 'invalid_input' === $r['code'] && 'file_path' === $r['field'] && nposts() === $n0 && array() === $GLOBALS['sideloaded'] );
@unlink( $secret_file );
$blocked = array(
	'http://example.com/a.png'               => 'invalid_input',
	'ftp://example.com/a.png'                => 'invalid_input',
	'https://user:pw@example.com/a.png'      => 'invalid_input',
	'https://example.com:8443/a.png'         => 'invalid_input',
	'https://127.0.0.1/a.png'                => 'forbidden',
	'https://localhost/a.png'                => 'forbidden',
	'https://169.254.169.254/latest/meta'    => 'forbidden',
	'https://10.0.0.5/a.png'                 => 'forbidden',
	'https://192.168.1.1/a.png'              => 'forbidden',
	'https://100.64.0.1/a.png'               => 'forbidden',
	'https://[::1]/a.png'                    => 'forbidden',
	'https://[::ffff:127.0.0.1]/a.png'       => 'forbidden',
	'https://[fd00::1]/a.png'                => 'forbidden',
	'https://[fe80::1]/a.png'                => 'forbidden',
	'https://0.0.0.0/a.png'                  => 'forbidden',
	'https://metadata.internal/a.png'        => 'forbidden',
);
foreach ( $blocked as $url => $code ) {
	$r = tool( 'upload_media', array( 'url' => $url ) );
	check( "C12 url $url → $code", $code === $r['code'], $r['text'] );
}
$GLOBALS['test_filters']['kapp_mcp_resolve_host'] = function ( $ips, $host ) {
	$map = array( 'rebind.test-dns.example' => array( '93.184.215.14', '10.1.2.3' ), 'public.example.org' => array( '93.184.215.14' ), 'redir.example.org' => array( '93.184.215.15' ), 'big.example.org' => array( '93.184.215.16' ) );
	return $map[ $host ] ?? $ips;
};
$r = tool( 'upload_media', array( 'url' => 'https://rebind.test-dns.example/a.png' ) );
check( 'C12 host resolving to any private address → forbidden', 'forbidden' === $r['code'] );
check( 'C12 no HTTP request was made for any refused URL', array() === $GLOBALS['http_log'], json_encode( $GLOBALS['http_log'] ) );
$GLOBALS['http_replies'] = array(
	'https://redir.example.org/a.png' => array( 'code' => 302, 'location' => 'http://127.0.0.1/x.png' ),
	'https://redir.example.org/b.png' => array( 'code' => 301, 'location' => 'https://169.254.169.254/x' ),
	'https://big.example.org/a.png'   => array( 'code' => 200, 'body' => str_repeat( 'A', Kapp_MCP_Tools::MAX_UPLOAD_BYTES + 10 ) ),
	'https://public.example.org/a.png' => array( 'code' => 200, 'body' => 'PNGDATA' ),
	'https://public.example.org/r1'   => array( 'code' => 302, 'location' => '/r2' ),
	'https://public.example.org/r2'   => array( 'code' => 302, 'location' => '/r3' ),
	'https://public.example.org/r3'   => array( 'code' => 302, 'location' => '/r4' ),
	'https://public.example.org/r4'   => array( 'code' => 302, 'location' => '/a.png' ),
);
$r = tool( 'upload_media', array( 'url' => 'https://redir.example.org/a.png' ) );
check( 'C12 redirect to http://127.0.0.1 is re-checked and refused', 'invalid_input' === $r['code'] && array( 'https://redir.example.org/a.png' ) === $GLOBALS['http_log'] );
$r = tool( 'upload_media', array( 'url' => 'https://redir.example.org/b.png' ) );
check( 'C12 redirect to link-local metadata IP is refused', 'forbidden' === $r['code'] );
$r = tool( 'upload_media', array( 'url' => 'https://public.example.org/r1' ) );
check( 'C12 more than 3 redirects → invalid_input', 'invalid_input' === $r['code'] );
$r = tool( 'upload_media', array( 'url' => 'https://big.example.org/a.png' ) );
check( 'C12 body over the byte limit → invalid_input, nothing stored', 'invalid_input' === $r['code'] && array() === $GLOBALS['sideloaded'] );
$r = tool( 'upload_media', array( 'url' => 'https://public.example.org/a.png', 'alt' => 'Alt' ) );
check( 'C12 allowed path: public https URL is uploaded', ! $r['error'] && 'PNGDATA' === $GLOBALS['sideloaded'][0]['bytes'] && 'Alt' === get_post_meta( $r['data']['id'], '_wp_attachment_image_alt', true ), $r['text'] );
unset( $GLOBALS['test_filters']['kapp_mcp_resolve_host'] );
$r = tool( 'upload_media', array( 'base64' => str_repeat( 'QUFB', 2796300 ), 'filename' => 'big.bin' ) );
check( 'C12 base64 over 8 MiB → invalid_input', 'invalid_input' === $r['code'] && 'base64' === $r['field'] && 1 === count( $GLOBALS['sideloaded'] ) );
$r = tool( 'upload_media', array( 'base64' => 'data:image/png;base64,' . base64_encode( 'TINY' ), 'filename' => 'tiny.png' ) );
check( 'C12 allowed path: small base64 upload works', ! $r['error'] && 'TINY' === $GLOBALS['sideloaded'][1]['bytes'] );
$r = tool( 'upload_media', array( 'url' => 'https://public.example.org/a.png', 'base64' => 'QUFB', 'filename' => 'x' ) );
check( 'C12 url and base64 together → invalid_input', 'invalid_input' === $r['code'] );
$ips = array( '8.8.8.8' => true, '2606:4700:4700::1111' => true, '127.0.0.1' => false, '10.1.1.1' => false, '172.16.5.4' => false, '192.168.0.1' => false, '169.254.1.1' => false, '100.100.1.1' => false, '0.0.0.0' => false, '224.0.0.1' => false, '::1' => false, '::' => false, 'fe80::1' => false, 'fc00::1' => false, '::ffff:10.0.0.1' => false, '64:ff9b::a00:1' => false, '2002:7f00:1::' => false, 'not-an-ip' => false );
$bad = array();
foreach ( $ips as $ip => $want ) {
	if ( Kapp_MCP_Policy::is_public_ip( $ip ) !== $want ) {
		$bad[] = $ip;
	}
}
check( 'C12 is_public_ip classification table', array() === $bad, implode( ', ', $bad ) );

/* ======================== C13 truthful claims ======================== */
$ins = Kapp_MCP_Tools::instructions();
check( 'C13 server instructions no longer claim every write is validated and snapshotted', false === strpos( $ins, 'Every write is validated and snapshotted' ) && false !== strpos( $ins, 'refused with snapshot_failed' ) );
check( 'C13 server instructions no longer advertise arbitrary REST as admin; v0.2 says it is disabled', false === strpos( $ins, 'any WordPress/WooCommerce REST endpoint' ) && false !== strpos( $ins, 'the generic REST tool and cache flushing are disabled' ) );
foreach ( array( 'wp_rest', 'upload_media', 'clear_cache' ) as $off ) {
	$res = mcp( array( 'jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => array( 'name' => $off, 'arguments' => array() ) ) );
	$dec = json_decode( $res->data['result']['content'][0]['text'], true );
	check( "C4/C12 v0.2: $off over MCP → forbidden tool_disabled, not listed", true === $res->data['result']['isError'] && 'forbidden' === $dec['error']['code'] && 'tool_disabled' === ( $dec['error']['reason'] ?? '' ) && ! in_array( $off, array_column( mcp( array( 'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list' ) )->data['result']['tools'], 'name' ), true ), json_encode( $dec ) );
}
$admin = file_get_contents( dirname( __DIR__, 2 ) . '/kapp-mcp/includes/class-kapp-mcp-admin.php' );
check( 'C13 admin page no longer says "nothing leaves your server" or "nothing is sent anywhere"', false === strpos( $admin, 'nothing leaves your server' ) && false === strpos( $admin, 'nothing is sent anywhere' ) );
$readme = file_get_contents( dirname( __DIR__, 2 ) . '/README.md' );
check( 'C13 README no longer advertises any REST route as admin', false === strpos( $readme, 'calls any WordPress or WooCommerce REST route as the admin' ) && false === strpos( $readme, 'failed snapshots currently do not reliably stop writes' ) );

/* ======================== C14 403 for non-admins ======================== */
$GLOBALS['test_can'] = false;
$GLOBALS['test_logged_in'] = true;
$e403 = Kapp_MCP_Server::can_access();
$GLOBALS['test_logged_in'] = false;
$e401 = Kapp_MCP_Server::can_access();
$GLOBALS['test_can'] = true;
$GLOBALS['test_logged_in'] = true;
check( 'C14 authenticated non-admin → 403', is_wp_error( $e403 ) && 403 === $e403->get_error_data()['status'] );
check( 'C14 anonymous → 401', is_wp_error( $e401 ) && 401 === $e401->get_error_data()['status'] );
check( 'C14 administrator → allowed', true === Kapp_MCP_Server::can_access() );

/* ======================== Option graph admission ======================== */
// Hostile cycles are also run process-isolated with a 32M cap by tests/unit/kapp-012b-s1p/run-probe.sh.
class S1Opaque {
	private $api_key = 'S1 synthetic private';
	protected $hidden = 7;
	public $name = 'n';
	public static $calls = 0;
	public function __get( $k ) { ++self::$calls; }
	public function __isset( $k ) { ++self::$calls; return false; }
	public function __clone() { ++self::$calls; }
	public function __sleep() { ++self::$calls; return array(); }
	public function __serialize() { ++self::$calls; return array(); }
}
class S1SubStd extends stdClass {}
function s1_chain( $n ) { $v = 1; for ( $i = 0; $i < $n; ++$i ) { $v = array( $v ); } return $v; }
$s1_opts_before = $GLOBALS['options'];
$s1_cycle       = new stdClass(); $s1_cycle->self = $s1_cycle;
$s1_arrcycle    = array(); $s1_arrcycle['self'] = &$s1_arrcycle;
$s1_mixcycle    = new stdClass(); $s1_mixcycle->a = array( $s1_mixcycle );
$s1_bad = array(
	'opaque root'         => new S1Opaque(),
	'opaque nested'       => array( 'nested' => new S1Opaque() ),
	'opaque under hidden' => array( 'api_key' => new S1Opaque() ),
	'opaque in stdClass'  => (object) array( 'a' => array( new S1Opaque() ) ),
	'stdClass subclass'   => array( 's' => new S1SubStd() ),
	'incomplete class'    => array( 'x' => unserialize( 'O:12:"S1NoSuchCls1":1:{s:1:"n";i:1;}' ) ),
	'internal object'     => array( 'x' => new ArrayObject( array() ) ),
	'closure'             => array( 'x' => function () {} ),
	'object cycle'        => $s1_cycle,
	'array cycle'         => $s1_arrcycle,
	'mixed cycle'         => $s1_mixcycle,
	'depth 33'            => s1_chain( 33 ),
	'nodes 4097'          => array_fill( 0, 4096, 0 ),
	'resource'            => fopen( 'php://memory', 'r' ),
	'INF'                 => INF,
	'NAN'                 => array( 'f' => NAN ),
);
foreach ( $s1_bad as $label => $graph ) {
	$e = Kapp_MCP_Policy::validate_option_graph( $graph );
	check( "S1 $label: validate_option_graph → forbidden/unsupported_shape", is_wp_error( $e ) && 'forbidden' === $e->get_error_code() && 'unsupported_shape' === $e->get_error_data()['reason'] && 'This option graph is unsupported; nothing was changed.' === $e->get_error_messages()[0] );
	check( "S1 $label: read redaction refused", is_wp_error( Kapp_MCP_Policy::strip_sensitive( $graph ) ) );
	check( "S1 $label: carry refused on either side; contains fails closed", is_wp_error( Kapp_MCP_Policy::carry_sensitive( $graph, array( 'a' => 2 ) ) ) && is_wp_error( Kapp_MCP_Policy::carry_sensitive( array( 'a' => 1 ), $graph ) ) && true === Kapp_MCP_Policy::contains_sensitive( $graph ) );
	$GLOBALS['options']['et_divi'] = $graph;
	$n = count( snap_ids() );
	$g = Kapp_MCP_Tools::get_option( array( 'name' => 'et_divi' ) );
	$gp = Kapp_MCP_Tools::get_option( array( 'name' => 'et_divi', 'path' => 'api_key' ) );
	$sr = Kapp_MCP_Tools::search_options( array( 'pattern' => 'et_divi' ) );
	$r1 = u_opt( array( 'name' => 'et_divi', 'value' => array( 'a' => 2 ) ) );
	$r2 = u_opt( array( 'name' => 'et_divi', 'path' => 'a', 'value' => 2 ) );
	$r3 = u_opt( array( 'name' => 'et_divi', 'delete' => true ) );
	$r4 = u_opt( array( 'name' => 'et_divi', 'path' => 'api_key', 'value' => 2 ) );
	$all = array( $g, $gp, $sr, $r1, $r2, $r3, $r4 );
	$codes = array_map( function ( $x ) { return is_wp_error( $x ) ? $x->get_error_data()['reason'] ?? $x->get_error_code() : 'ok'; }, $all );
	check( "S1 $label stored: get/get-path/search/replace/path/delete/hidden-path all refused unsupported_shape, no snapshot, value kept", array_fill( 0, 7, 'unsupported_shape' ) === $codes && $n === count( snap_ids() ) && array_key_exists( 'et_divi', $GLOBALS['options'] ), json_encode( $codes ) );
	$GLOBALS['options']['et_divi'] = array( 'safe' => 1 );
	$r = u_opt( array( 'name' => 'et_divi', 'value' => $graph ) );
	check( "S1 $label incoming: refused before the hidden-key check, no snapshot or write", is_wp_error( $r ) && 'unsupported_shape' === ( $r->get_error_data()['reason'] ?? '' ) && $n === count( snap_ids() ) && array( 'safe' => 1 ) === $GLOBALS['options']['et_divi'] );
}
check( 'S1 opaque graphs: no magic method was invoked', 0 === S1Opaque::$calls, (string) S1Opaque::$calls );
$s1_shared = (object) array( 'plain' => 0 );
$s1_ok = array( null, false, true, 0, '', '0', 1.5, -0.0, array(), new stdClass(), s1_chain( 32 ), array_fill( 0, 4095, 0 ), array( $s1_shared, $s1_shared ), (object) array( 0 => 'a', 'b' => array( 1 ) ) );
foreach ( $s1_ok as $i => $graph ) {
	check( "S1 supported value $i admitted", true === Kapp_MCP_Policy::validate_option_graph( $graph ) );
}
// Final merged graph: each part is in bounds, the merge is not; refused with no snapshot.
$GLOBALS['options']['et_divi'] = array( 'visible' => 0 );
$n = count( snap_ids() );
$r = u_opt( array( 'name' => 'et_divi', 'path' => implode( '.', array_fill( 0, 20, 'p' ) ), 'value' => s1_chain( 13 ) ) );
check( 'S1 merged depth 33 (path 20 + value 13) refused, no snapshot', is_wp_error( $r ) && 'unsupported_shape' === $r->get_error_data()['reason'] && $n === count( snap_ids() ) && array( 'visible' => 0 ) === $GLOBALS['options']['et_divi'] );
$r = u_opt( array( 'name' => 'et_divi', 'path' => implode( '.', array_fill( 0, 20, 'p' ) ), 'value' => s1_chain( 12 ) ) );
check( 'S1 merged depth 32 accepted, one snapshot', ! is_wp_error( $r ) && $n + 1 === count( snap_ids() ) );
$GLOBALS['options']['et_divi'] = array( 'visible' => 0, 'big' => array_fill( 0, 3000, 0 ) );
$n = count( snap_ids() );
$r = u_opt( array( 'name' => 'et_divi', 'path' => 'add', 'value' => array_fill( 0, 1093, 0 ) ) );
check( 'S1 merged nodes 4097 refused, no snapshot', is_wp_error( $r ) && $n === count( snap_ids() ) && ! isset( $GLOBALS['options']['et_divi']['add'] ) );
$r = u_opt( array( 'name' => 'et_divi', 'path' => 'add', 'value' => array_fill( 0, 1092, 0 ) ) );
check( 'S1 merged nodes 4096 accepted', ! is_wp_error( $r ) && 1092 === count( $GLOBALS['options']['et_divi']['add'] ) );
// Read redaction never writes through PHP references or shared objects held by the stored graph.
$s1_leaf = array( 'api_key' => 'S1 synthetic hidden', 'plain' => 1 );
$s1_read = array( 'a' => &$s1_leaf, 'b' => array( 'c' => &$s1_leaf ) );
$s1_before = serialize( $s1_read );
$s1_res = Kapp_MCP_Policy::strip_sensitive( $s1_read );
check( 'S1 redaction does not mutate referenced source arrays', $s1_before === serialize( $s1_read ) && array( 'a' => array( 'plain' => 1 ), 'b' => array( 'c' => array( 'plain' => 1 ) ) ) === $s1_res );
$s1_obj = new stdClass(); $s1_obj->a = &$s1_leaf; $s1_obj->token = 'S1 synthetic hidden 2';
$s1_before = serialize( $s1_obj );
$s1_res = Kapp_MCP_Policy::strip_sensitive( array( 'o' => $s1_obj, 'p' => $s1_obj ) );
check( 'S1 redaction does not mutate referenced/shared source objects', $s1_before === serialize( $s1_obj ) && array( 'plain' => 1 ) === $s1_res['o']->a && ! isset( $s1_res['p']->token ) && $s1_res['o'] !== $s1_obj );
$GLOBALS['options']['et_divi'] = array( 'x' => &$s1_leaf );
$s1_before = serialize( $GLOBALS['options']['et_divi'] );
$g = tool( 'get_option', array( 'name' => 'et_divi' ) );
check( 'S1 get_option over references: hidden key not shown, stored graph unchanged', ! $g['error'] && false === strpos( $g['text'], 'S1 synthetic' ) && $s1_before === serialize( $GLOBALS['options']['et_divi'] ) );
// Supported mixed array/stdClass replacement and undo are byte-exact; hidden leaves carried.
$s1_old = array( 'title' => 't', 'api_key' => 'S1-HID-1', 'svc' => array( 'url' => 'u', 'token' => 'S1-HID-2', 'o' => (object) array( 'n' => 0, 'z' => '', 'b' => false, 'u' => null, 'f' => 1.5, 't' => "a\tb" ) ) );
$GLOBALS['options']['et_divi'] = $s1_old;
$GLOBALS['options']['blogdescription'] = 'S1 untouched sibling';
$s1_new = array( 'title' => 't2', 'svc' => array( 'url' => 'u2', 'o' => (object) array( 'n' => 0, 'z' => '', 'b' => false, 'u' => null, 'f' => 1.5, 'l' => array( 1, 2 ) ) ) );
$n = count( snap_ids() );
$r = u_opt( array( 'name' => 'et_divi', 'value' => $s1_new ) );
$s1_expect = array( 'title' => 't2', 'svc' => array( 'url' => 'u2', 'o' => (object) array( 'n' => 0, 'z' => '', 'b' => false, 'u' => null, 'f' => 1.5, 'l' => array( 1, 2 ) ), 'token' => 'S1-HID-2' ), 'api_key' => 'S1-HID-1' );
check( 'S1 supported mixed replacement: exact bytes, stdClass kept, hidden keys carried, one snapshot', ! is_wp_error( $r ) && serialize( $s1_expect ) === serialize( $GLOBALS['options']['et_divi'] ) && $n + 1 === count( snap_ids() ), serialize( $GLOBALS['options']['et_divi'] ) );
$u = u_restore( array( 'snapshot_id' => $r['snapshot_id'] ) );
check( 'S1 undo restores the exact original bytes; sibling untouched', ! is_wp_error( $u ) && serialize( $s1_old ) === serialize( $GLOBALS['options']['et_divi'] ) && 'S1 untouched sibling' === $GLOBALS['options']['blogdescription'] );
// S1-QA-02: restore_snapshot validates the CURRENT stored graph (and the payload) before any snapshot or overwrite.
$GLOBALS['options']['et_divi'] = array( 'safe' => 1 );
$r = u_opt( array( 'name' => 'et_divi', 'value' => array( 'safe' => 2 ) ) );
$s1_spy = new S1Opaque();
foreach ( array( 'opaque' => $s1_spy, 'cycle' => $s1_cycle, 'depth' => s1_chain( 40 ) ) as $label => $graph ) {
	$GLOBALS['options']['et_divi'] = $graph;
	$n = count( snap_ids() );
	$u = u_restore( array( 'snapshot_id' => $r['snapshot_id'] ) );
	check( "S1-QA-02 restore over a stored $label graph: refused, no snapshot, no overwrite, no magic", is_wp_error( $u ) && 'unsupported_shape' === $u->get_error_data()['reason'] && $n === count( snap_ids() ) && $graph === $GLOBALS['options']['et_divi'] && 0 === S1Opaque::$calls );
}
$GLOBALS['options']['et_divi'] = array( 'safe' => 3 );
$f = forge( 'option', 'et_divi', array( 'name' => 'et_divi', 'exists' => true, 'value' => new S1Opaque() ) );
S1Opaque::$calls = 0;
$n = count( snap_ids() );
$u = u_restore( array( 'snapshot_id' => $f ) );
check( 'S1 restore of a payload holding an object class (loaded as incomplete) refused, nothing written', is_wp_error( $u ) && 'unsupported_shape' === $u->get_error_data()['reason'] && $n === count( snap_ids() ) && array( 'safe' => 3 ) === $GLOBALS['options']['et_divi'] && 0 === S1Opaque::$calls );
$u = u_restore( array( 'snapshot_id' => $r['snapshot_id'] ) );
check( 'S1 restore over a supported stored graph still works', ! is_wp_error( $u ) && array( 'safe' => 1 ) === $GLOBALS['options']['et_divi'] );
$GLOBALS['options'] = $s1_opts_before;
unset( $s1_bad, $graph, $s1_cycle, $s1_arrcycle, $s1_mixcycle, $s1_read, $s1_obj, $s1_leaf );

/* ======================== C10 EMPTY_TRASH_DAYS (must run last: defines a constant) ======================== */
define( 'EMPTY_TRASH_DAYS', 0 );
$tp = mkpost( 'Trash disabled' );
$r  = tool( 'delete_post', array( 'id' => $tp ) );
check( 'C10 trash disabled (EMPTY_TRASH_DAYS=0) → forbidden, post kept', 'forbidden' === $r['code'] && 'publish' === get_post( $tp )->post_status && empty( $GLOBALS['deleted'] ) );

echo "\n$count checks, " . ( $fails ? "$fails FAILED" : 'all passed' ) . "\n";
exit( $fails ? 1 : 0 );
