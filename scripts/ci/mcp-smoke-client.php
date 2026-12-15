<?php
/**
 * MCP smoke client for scripts/ci/wp-runtime-smoke.sh.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * Runs INSIDE the WordPress container (so the plugin's development-only loopback
 * opt-in sees a loopback peer) and speaks plain JSON-RPC over HTTP to the plugin's
 * endpoint. It never prints the credential. Environment:
 *   WPMCP_SMOKE_AUTH    base64 of "user:application-password" (required)
 *   WPMCP_SMOKE_HOST    Host header, e.g. 127.0.0.1:18080 (default 127.0.0.1)
 *   WPMCP_EXPECT_WP     expected WordPress version  (optional)
 *   WPMCP_EXPECT_WC     expected WooCommerce version (optional)
 * Prints one PASS/FAIL line per check, then SMOKE: PASS or SMOKE: FAIL. Exit 0 or 1.
 */

$auth = getenv( 'WPMCP_SMOKE_AUTH' );
$host = getenv( 'WPMCP_SMOKE_HOST' );
$host = false === $host || '' === $host ? '127.0.0.1' : $host;
if ( false === $auth || '' === $auth ) {
	fwrite( STDERR, "WPMCP_SMOKE_AUTH is not set\n" );
	exit( 2 );
}
$url   = 'http://127.0.0.1/?rest_route=/kapp-mcp/v1/mcp';
$fails = 0;

function smoke_check( $name, $ok, $detail = '' ) {
	global $fails;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : ' :: ' . $detail ) . "\n";
	if ( ! $ok ) {
		++$fails;
	}
}

/** POST a JSON-RPC message; returns array( http status, decoded body or null, raw body ). */
function smoke_post( $message, $with_auth = true ) {
	global $url, $host, $auth;
	$headers = array( 'Content-Type: application/json', 'Accept: application/json', 'Host: ' . $host );
	if ( $with_auth ) {
		$headers[] = 'Authorization: Basic ' . $auth;
	}
	$context = stream_context_create(
		array(
			'http' => array(
				'method'        => 'POST',
				'header'        => implode( "\r\n", $headers ),
				'content'       => json_encode( $message ),
				'ignore_errors' => true,
				'timeout'       => 30,
			),
		)
	);
	$raw    = @file_get_contents( $url, false, $context );
	$status = 0;
	if ( isset( $http_response_header[0] ) && preg_match( '#HTTP/\S+\s+(\d{3})#', $http_response_header[0], $m ) ) {
		$status = (int) $m[1];
	}
	return array( $status, is_string( $raw ) ? json_decode( $raw, true ) : null, is_string( $raw ) ? $raw : '' );
}

/** tools/call helper: returns array( http status, isError bool, decoded tool text or null ). */
function smoke_call( $id, $tool, $args ) {
	list( $status, $body ) = smoke_post(
		array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'method'  => 'tools/call',
			'params'  => array(
				'name'      => $tool,
				'arguments' => (object) $args,
			),
		)
	);
	$result  = is_array( $body ) && isset( $body['result'] ) ? $body['result'] : array();
	$is_err  = ! empty( $result['isError'] );
	$text    = isset( $result['content'][0]['text'] ) ? (string) $result['content'][0]['text'] : '';
	$decoded = json_decode( $text, true );
	return array( $status, $is_err, is_array( $decoded ) ? $decoded : null, $text );
}

// 1. No credential: refused with 401.
list( $status ) = smoke_post( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping', 'params' => (object) array() ), false );
smoke_check( 'unauthenticated request is refused with 401', 401 === $status, 'HTTP ' . $status );

// 2. initialize.
list( $status, $body ) = smoke_post(
	array(
		'jsonrpc' => '2.0',
		'id'      => 2,
		'method'  => 'initialize',
		'params'  => (object) array(
			'protocolVersion' => '2025-06-18',
			'capabilities'    => (object) array(),
			'clientInfo'      => (object) array( 'name' => 'wpmcp-smoke', 'version' => '1' ),
		),
	)
);
$result = is_array( $body ) && isset( $body['result'] ) ? $body['result'] : array();
smoke_check( 'initialize returns HTTP 200 with a protocolVersion and serverInfo', 200 === $status && ! empty( $result['protocolVersion'] ) && ! empty( $result['serverInfo'] ), 'HTTP ' . $status );

// 3. notifications/initialized has no id and gets 202.
list( $status ) = smoke_post( array( 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ) );
smoke_check( 'notification is accepted with 202 and no body', 202 === $status, 'HTTP ' . $status );

// 4. tools/list: read tools only on a fresh install.
list( $status, $body ) = smoke_post( array( 'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list', 'params' => (object) array() ) );
$names = array();
if ( is_array( $body ) && isset( $body['result']['tools'] ) && is_array( $body['result']['tools'] ) ) {
	foreach ( $body['result']['tools'] as $tool ) {
		$names[] = isset( $tool['name'] ) ? (string) $tool['name'] : '';
	}
}
smoke_check( 'tools/list returns HTTP 200 and at least one tool', 200 === $status && count( $names ) > 0, 'HTTP ' . $status );
echo 'INFO tools listed: ' . count( $names ) . "\n";
$write_tools = array( 'create_post', 'update_post', 'replace_in_post', 'update_post_meta', 'divi_edit_block', 'wc_save_product', 'update_option', 'update_custom_css', 'delete_post', 'restore_snapshot', 'upload_media', 'wp_rest', 'clear_cache' );
smoke_check( 'default policy: no write tool is listed', array() === array_intersect( $write_tools, $names ), implode( ',', array_intersect( $write_tools, $names ) ) );
smoke_check( 'default policy: read tools are listed (site_info, list_posts, get_post)', array() === array_diff( array( 'site_info', 'list_posts', 'get_post' ), $names ) );

// 5. A read-only call.
list( $status, $is_err, $info ) = smoke_call( 4, 'site_info', array() );
smoke_check( 'site_info (read-only) succeeds', 200 === $status && ! $is_err && is_array( $info ), 'HTTP ' . $status );
if ( is_array( $info ) ) {
	$want_wp = getenv( 'WPMCP_EXPECT_WP' );
	$want_wc = getenv( 'WPMCP_EXPECT_WC' );
	echo 'INFO wordpress=' . ( isset( $info['wordpress'] ) ? $info['wordpress'] : '?' ) . ' woocommerce=' . ( isset( $info['woocommerce'] ) ? (string) $info['woocommerce'] : 'none' ) . ' php=' . ( isset( $info['php'] ) ? $info['php'] : '?' ) . "\n";
	if ( $want_wp ) {
		smoke_check( 'WordPress version is ' . $want_wp, isset( $info['wordpress'] ) && $want_wp === $info['wordpress'] );
	}
	if ( $want_wc ) {
		smoke_check( 'WooCommerce version is ' . $want_wc, isset( $info['woocommerce'] ) && $want_wc === $info['woocommerce'] );
	}
}
list( $status, $is_err, $list ) = smoke_call( 5, 'list_posts', array( 'per_page' => 1 ) );
smoke_check( 'list_posts (read-only) succeeds', 200 === $status && ! $is_err && is_array( $list ), 'HTTP ' . $status );

// 6. Writes are refused by the default policy, and nothing is created.
foreach ( array(
	array( 'create_post', array( 'title' => 'wpmcp smoke' ) ),
	array( 'update_post', array( 'id' => 1, 'title' => 'wpmcp smoke', 'expected_modified' => '2000-01-01 00:00:00' ) ),
	array( 'delete_post', array( 'id' => 1, 'expected_modified' => '2000-01-01 00:00:00', 'confirm' => true ) ),
) as $i => $case ) {
	list( $status, $is_err, $err ) = smoke_call( 10 + $i, $case[0], $case[1] );
	$code = is_array( $err ) && isset( $err['error']['code'] ) ? (string) $err['error']['code'] : '';
	smoke_check( 'write ' . $case[0] . ' is refused by the default policy (forbidden)', $is_err && 'forbidden' === $code, 'HTTP ' . $status . ' code=' . $code );
}
list( , , $list ) = smoke_call( 20, 'list_posts', array( 'post_type' => 'any', 'per_page' => 50, 'status' => 'any' ) );
$titles = array();
if ( is_array( $list ) ) {
	$items = isset( $list['items'] ) ? $list['items'] : ( isset( $list['posts'] ) ? $list['posts'] : $list );
	foreach ( (array) $items as $item ) {
		if ( is_array( $item ) && isset( $item['title'] ) ) {
			$titles[] = $item['title'];
		}
	}
}
smoke_check( 'the refused write created nothing', ! in_array( 'wpmcp smoke', $titles, true ) );

echo $fails ? "SMOKE: FAIL ($fails failed)\n" : "SMOKE: PASS\n";
exit( $fails ? 1 : 0 );
