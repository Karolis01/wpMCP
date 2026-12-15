<?php
require __DIR__ . '/harness.php';
a1_simulate_application();

$fails = 0;
function check( $name, $ok, $info = '' ) {
	global $fails;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || '' === $info ? '' : "\n     " . $info ) . "\n";
	if ( ! $ok ) {
		$fails++;
	}
}
function mcp( $msg ) {
	$req = new WP_REST_Request();
	$req->set_body( json_encode( $msg ) );
	return Kapp_MCP_Server::handle( $req );
}
// v0.2 adaptation: writes are off by default (S1). This legacy functional harness
// enables every category and acts as an up-to-date, confirming client: post writes
// get the current modified_gmt (S7) and confirm=true (S8). Policy, conflict and
// confirmation behaviour is tested in tests/unit/kapp-v02-safety.php.
$GLOBALS['options']['kapp_mcp_write_policy'] = array( 'content', 'publish', 'woo', 'settings', 'destructive' );
function tool( $name, $args ) {
	static $id = 100;
	if ( isset( $args['id'] ) && in_array( $name, array( 'update_post', 'replace_in_post', 'divi_edit_block', 'update_post_meta', 'delete_post' ), true ) && ! isset( $args['expected_modified'] ) && get_post( $args['id'] ) ) {
		$args['expected_modified'] = get_post( $args['id'] )->post_modified_gmt;
	}
	if ( 'restore_snapshot' === $name && ! isset( $args['expected_modified'] ) ) {
		// The legacy undo test restores an older snapshot over later edits: acknowledge them.
		$snap = Kapp_MCP_Snapshots::load( $args['snapshot_id'] );
		if ( $snap ) {
			$args['expected_modified'] = Kapp_MCP_Snapshots::token( $snap['kind'], (string) $snap['target'] );
		}
	}
	if ( in_array( $name, array( 'create_post', 'update_post', 'replace_in_post', 'divi_edit_block', 'update_post_meta', 'delete_post', 'update_option', 'restore_snapshot' ), true ) ) {
		$args['confirm'] = true;
	}
	$res = mcp( array( 'jsonrpc' => '2.0', 'id' => ++$id, 'method' => 'tools/call', 'params' => array( 'name' => $name, 'arguments' => $args ) ) );
	$r   = $res->data['result'];
	$txt = $r['content'][0]['text'];
	$dec = json_decode( $txt, true );
	return array( 'error' => $r['isError'], 'text' => $txt, 'data' => null === $dec ? $txt : $dec );
}

// A Divi 5 style page. Note the JSON unicode escapes: backslashes must survive saving.
$page = '<!-- wp:divi/placeholder -->'
	. '<!-- wp:divi/section {"module":{"meta":{"adminLabel":{"desktop":{"value":"Hero"}}}}} -->'
	. '<!-- wp:divi/row -->'
	. '<!-- wp:divi/column -->'
	. '<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"<h1>Welcome to Kapsule</h1>"}}}} /-->'
	. '<!-- wp:divi/button {"button":{"innerContent":{"desktop":{"value":{"text":"Shop now","linkUrl":"/shop"}}}}} /-->'
	. '<!-- /wp:divi/column -->'
	. '<!-- /wp:divi/row -->'
	. '<!-- /wp:divi/section -->'
	. '<!-- wp:divi/section -->'
	. '<!-- wp:divi/row --><!-- wp:divi/column --><!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"About us"}}}} /--><!-- /wp:divi/column --><!-- /wp:divi/row -->'
	. '<!-- /wp:divi/section -->'
	. '<!-- /wp:divi/placeholder -->';

/* --- Protocol --- */
$init = mcp( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => array( 'protocolVersion' => '2025-06-18' ) ) );
check( 'initialize negotiates version', '2025-06-18' === $init->data['result']['protocolVersion'] );
check( 'initialize has instructions', false !== strpos( $init->data['result']['instructions'], 'Divi' ) );

$unknown = mcp( array( 'jsonrpc' => '2.0', 'id' => 2, 'method' => 'initialize', 'params' => array( 'protocolVersion' => '1999-01-01' ) ) );
check( 'unknown version falls back to latest', Kapp_MCP_Server::PROTOCOL_VERSIONS[0] === $unknown->data['result']['protocolVersion'] );

$note = mcp( array( 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ) );
check( 'notification returns 202', 202 === $note->status );

$list = mcp( array( 'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list' ) );
$names = array_column( $list->data['result']['tools'], 'name' );
check( 'tools/list returns tools (' . count( $names ) . ')', count( $names ) > 20 );
$json = json_encode( $list->data );
check( 'empty schemas encode as objects', false === strpos( $json, '"properties":[]' ) );

$bad = mcp( array( 'jsonrpc' => '2.0', 'id' => 4, 'method' => 'nope' ) );
check( 'unknown method → -32601', -32601 === $bad->data['error']['code'] );

// Changed expectation: batches are rejected unless the negotiated
// protocol version (MCP-Protocol-Version header, only 2025-03-26) allows them.
$batch = mcp( array( array( 'jsonrpc' => '2.0', 'id' => 5, 'method' => 'ping' ), array( 'jsonrpc' => '2.0', 'method' => 'notifications/x' ) ) );
check( 'batch without negotiated batch support → -32600', isset( $batch->data['error'] ) && -32600 === $batch->data['error']['code'] && null === $batch->data['id'] );

$missing = tool( 'get_post', array() );
check( 'missing required arg is a tool error', $missing['error'] );

/* --- Validation --- */
$v = tool( 'divi_validate', array( 'content' => $page ) );
check( 'valid page validates', true === $v['data']['valid'] && 10 === $v['data']['blocks'], $v['text'] );
check( 'valid page has no warnings', array() === $v['data']['warnings'], $v['text'] );

$broken = str_replace( '<!-- /wp:divi/row -->', '', $page );
$v = tool( 'divi_validate', array( 'content' => $broken ) );
check( 'missing closer detected', false === $v['data']['valid'], $v['text'] );

$v = tool( 'divi_validate', array( 'content' => str_replace( '"Hero"}}}}}', '"Hero"}}}}', $page ) ) );
check( 'broken JSON detected', false === $v['data']['valid'], $v['text'] );

$v = tool( 'divi_validate', array( 'content' => '<!-- wp:divi/row --><!-- /wp:divi/row -->' ) );
check( 'structure warnings', count( $v['data']['warnings'] ) >= 2, $v['text'] );

/* --- Create, slashing --- */
$c = tool( 'create_post', array( 'title' => 'Home', 'content' => $page ) );
$id = $c['data']['id'];
check( 'create_post works', $id > 0 && 'draft' === $c['data']['status'], $c['text'] );
check( 'backslashes survive save', get_post( $id )->post_content === $page );
check( 'Divi builder enabled', 'on' === get_post_meta( $id, '_et_pb_use_builder', true ) );

$r = tool( 'create_post', array( 'title' => 'Bad', 'content' => $broken ) );
check( 'invalid content refused', $r['error'] && false !== strpos( $r['text'], 'Not saved' ) );

/* --- Outline / get / find --- */
$o = tool( 'divi_outline', array( 'id' => $id ) );
check( 'outline shows admin label', false !== strpos( $o['text'], '0.0 divi/section — Hero' ), $o['text'] );
check( 'outline shows text snippet', false !== strpos( $o['text'], '0.0.0.0.0 divi/text — Welcome to Kapsule' ), $o['text'] );

$g = tool( 'divi_get_block', array( 'id' => $id, 'path' => '0.0.0.0.1' ) );
check( 'get_block returns button markup', 'divi/button' === $g['data']['name'] && 0 === strpos( $g['data']['markup'], '<!-- wp:divi/button' ), $g['text'] );

$f = tool( 'divi_find_blocks', array( 'id' => $id, 'text' => 'About us' ) );
check( 'find by text returns deepest block', 1 === $f['data']['count'] && '0.1.0.0.0' === $f['data']['blocks'][0]['path'], $f['text'] );

$f = tool( 'divi_find_blocks', array( 'id' => $id, 'name' => 'divi/text' ) );
check( 'find by name', 2 === $f['data']['count'] );

$bad = tool( 'divi_get_block', array( 'id' => $id, 'path' => '9.9' ) );
check( 'bad path is an error', $bad['error'] );

/* --- Block edits --- */
$new_text = '<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"New block"}}}} /-->';
$e = tool( 'divi_edit_block', array( 'id' => $id, 'path' => '0.0.0.0.1', 'action' => 'insert_after', 'markup' => $new_text ) );
check( 'insert_after ok', ! $e['error'], $e['text'] );
$after_insert = get_post( $id )->post_content;
check( 'inserted after button', false !== strpos( $after_insert, 'Shop now","linkUrl":"/shop"}}}}} /-->' . $new_text ) );
check( 'rest of page untouched', false !== strpos( $after_insert, '<h1>Welcome to Kapsule</h1>' ) );
$snap1 = $e['data']['snapshot_id'];

$e = tool( 'divi_edit_block', array( 'id' => $id, 'path' => '0.1', 'action' => 'delete' ) );
check( 'delete section', ! $e['error'] && false === strpos( get_post( $id )->post_content, 'About us' ) );

$e = tool( 'divi_edit_block', array( 'id' => $id, 'path' => '0.0', 'action' => 'replace', 'markup' => '<!-- wp:divi/section --><!-- wp:divi/row -->' ) );
check( 'invalid replacement refused', $e['error'] );

$e = tool( 'divi_edit_block', array( 'id' => $id, 'path' => '0.0.0.0', 'action' => 'append_inside', 'markup' => $new_text ) );
check( 'append_inside column', ! $e['error'], $e['text'] );
$o = tool( 'divi_outline', array( 'id' => $id ) );
check( 'outline after edits has 4 modules in column', false !== strpos( $o['text'], '0.0.0.0.3 divi/text — New block' ), $o['text'] );

/* --- replace_in_post --- */
$r = tool( 'replace_in_post', array( 'id' => $id, 'find' => 'Shop now', 'replace' => 'Browse the shop' ) );
check( 'replace_in_post', ! $r['error'] && 1 === $r['data']['replaced'] && false !== strpos( get_post( $id )->post_content, 'Browse the shop' ) );
$r = tool( 'replace_in_post', array( 'id' => $id, 'find' => 'divi/text', 'replace' => 'x', 'expected_count' => 1 ) );
check( 'expected_count guard', $r['error'] );
$r = tool( 'replace_in_post', array( 'id' => $id, 'find' => '<!-- /wp:divi/row -->', 'replace' => '' ) );
check( 'replace that breaks markup is refused', $r['error'] );

/* --- Undo --- */
$r = tool( 'restore_snapshot', array( 'snapshot_id' => $snap1 ) );
check( 'restore snapshot', ! $r['error'] && get_post( $id )->post_content === $page, $r['text'] );
$r = tool( 'restore_snapshot', array( 'snapshot_id' => $r['data']['undo_this_restore'] ) );
check( 'undo the restore', ! $r['error'] && false !== strpos( get_post( $id )->post_content, 'Browse the shop' ) );

/* --- update_post / meta --- */
$u = tool( 'update_post', array( 'id' => $id, 'title' => 'Home "new"', 'status' => 'publish' ) );
check( 'update_post fields', ! $u['error'] && 'Home "new"' === get_post( $id )->post_title && 'publish' === get_post( $id )->post_status );
$m = tool( 'update_post_meta', array( 'id' => $id, 'key' => '_et_pb_page_layout', 'value' => 'et_full_width_page' ) );
check( 'update_post_meta', ! $m['error'] && 'et_full_width_page' === get_post_meta( $id, '_et_pb_page_layout', true ) );
tool( 'restore_snapshot', array( 'snapshot_id' => $m['data']['snapshot_id'] ) );
check( 'meta undo removes new key', ! metadata_exists( 'post', $id, '_et_pb_page_layout' ) );

/* --- Classic / non-block content --- */
$c2 = tool( 'create_post', array( 'title' => 'Plain', 'content' => '<p>Hello</p>' ) );
$o  = tool( 'divi_outline', array( 'id' => $c2['data']['id'] ) );
check( 'plain HTML page ok', ! $c2['error'] && false !== strpos( $o['text'], 'no blocks' ) );

echo "\n" . ( $fails ? "$fails FAILED" : 'All passed' ) . "\n";
exit( $fails ? 1 : 0 );
