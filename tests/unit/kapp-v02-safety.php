<?php
/**
 * KAPP MCP v0.2 safety core unit suite (fake WordPress, fake $wpdb; no network, no DB).
 *
 * Covers SAFETY-SPEC-v0.2 S1-S12 and audit findings H-1..H-4 at the plugin's own
 * logic level. Fake-WP only: real kses, capabilities, WooCommerce and MariaDB
 * behaviour are proven on the disposable fixture (tests/integration/kapp-v02-smoke.sh).
 *
 * Run (repository root, PHP 8.2): php tests/unit/kapp-v02-safety.php
 * Exit 0 = all checks passed, 1 = failures.
 */

error_reporting( E_ALL );
ini_set( 'display_errors', '1' );
define( 'ABSPATH', __DIR__ . '/fakewp/' );

/* ---- Stubs the plugin needs beyond tests/harness.php ---- */
function delete_metadata_by_mid($type,$id) { $keys=array('_kapp_kind','_kapp_target','_kapp_post_type','_kapp_after');unset($GLOBALS['meta'][intdiv($id-1,4)][$keys[($id-1)%4]]);return true; }
function wp_get_custom_css() { $p = $GLOBALS['css_post'] ?? 0; return $p ? get_post( $p )->post_content : ''; }
function wp_get_custom_css_post() { $p = $GLOBALS['css_post'] ?? 0; return $p ? get_post( $p ) : null; }
function wp_update_custom_css_post( $css ) { return wp_update_post( array( 'ID' => $GLOBALS['css_post'], 'post_content' => $css ) ) ? get_post( $GLOBALS['css_post'] ) : new WP_Error( 'x', 'x' ); }
function wp_get_current_user() { return (object) array( 'ID' => get_current_user_id(), 'user_login' => 'agent' . get_current_user_id() ); }
class WP_Application_Passwords {
	public static function get_user_application_password( $user, $uuid ) {
		// The real record also holds the hashed secret; the audit must copy only the name.
		return array( 'uuid' => $uuid, 'name' => 'Unit agent', 'password' => 'V02-CANARY-HASHED-SECRET' );
	}
}
/** RC template validation: the active theme offers $GLOBALS['theme_templates'][ post type ]. */
class V02_Fake_Theme {
	public function get_page_templates( $post = null, $post_type = 'page' ) {
		return $GLOBALS['theme_templates'][ $post ? $post->post_type : $post_type ] ?? array();
	}
}
function wp_get_theme() { return new V02_Fake_Theme(); }
function dbDelta( $sql ) { if ( ! empty( $GLOBALS['dbdelta_off'] ) ) { return array(); } $GLOBALS['wpdb']->tables[ $GLOBALS['wpdb']->prefix . 'kapp_mcp_audit' ] = $GLOBALS['wpdb']->tables[ $GLOBALS['wpdb']->prefix . 'kapp_mcp_audit' ] ?? array(); return array(); }

/** Fake $wpdb for exactly the statements Kapp_MCP_Audit issues; unknown SQL fails the run. */
class V02_Fake_DB {
	public $prefix = 'wp_';
	public $posts  = 'wp_posts';
	public $postmeta = 'wp_postmeta';
	public $last_error = '';
	public $last_result = array();
	public $options = 'wp_options';
	public function esc_like( $t ) { return addcslashes( $t, '_%\\' ); }
	public $tables = array();
	public $next   = 1;
	public $fail_insert = false;
	public function get_charset_collate() { return ''; }
	public function prepare( $q, ...$args ) {
		$i = 0;
		return preg_replace_callback( '/%[sdi]/', function ( $m ) use ( &$i, $args ) {
			$v = $args[ $i++ ];
			if ( '%i' === $m[0] ) {
				return '`' . str_replace( '`', '``', (string) $v ) . '`';
			}
			return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
		}, $q );
	}
	private function ident( $sql ) {
		return preg_replace( '/`([A-Za-z0-9_]+)`/', '$1', $sql );
	}
	public function insert( $table, $row ) {
		if ( $this->fail_insert || ! isset( $this->tables[ $table ] ) ) {
			return false;
		}
		$row['id']                        = $this->next++;
		$this->tables[ $table ][ $row['id'] ] = $row;
		return 1;
	}
	public function query( $sql ) {
		$this->last_error = '';
		$this->last_result = array();
		$sql = $this->ident( $sql );
		if ( 0 === strpos( $sql, "SELECT ID FROM wp_posts WHERE post_type = 'kapp_mcp_snapshot' LIMIT " ) ) {
			$this->last_result = array_map( function ( $id ) { return (object) array( 'ID' => $id ); }, $this->get_col( $sql ) );
			return count( $this->last_result );
		}
		if ( 0 === strpos( $sql, 'SELECT m.meta_id AS ID FROM wp_postmeta' ) ) {
			$keys = array('_kapp_kind','_kapp_target','_kapp_post_type','_kapp_after');
			foreach ($GLOBALS['meta'] as $pid=>$meta) {
				if (isset($GLOBALS['posts'][$pid])) { continue; }
				foreach ($keys as $n=>$key) { if(isset($meta[$key])) { $this->last_result[] = (object)array('ID'=>(int)$pid*4+$n+1); } }
			}
			$this->last_result = array_slice($this->last_result,0,200); return count($this->last_result);
		}
		if ( preg_match("/^SELECT option_name FROM wp_options WHERE option_name = '([^']+)' LIMIT 1$/",$sql,$m)) {
			$this->last_result = array_key_exists($m[1],$GLOBALS['options']) ? array((object)array('option_name'=>$m[1])) : array();return count($this->last_result);
		}
		if ( preg_match( "/^DELETE FROM (\\S+) WHERE created_gmt < '([^']+)'$/", $sql, $m ) ) {
			foreach ( $this->tables[ $m[1] ] as $id => $r ) {
				if ( $r['created_gmt'] < $m[2] ) {
					unset( $this->tables[ $m[1] ][ $id ] );
				}
			}
			return 1;
		}
		if ( preg_match( '/^DELETE FROM (\S+) WHERE id < (\d+)$/', $sql, $m ) ) {
			foreach ( array_keys( $this->tables[ $m[1] ] ) as $id ) {
				if ( $id < (int) $m[2] ) {
					unset( $this->tables[ $m[1] ][ $id ] );
				}
			}
			return 1;
		}
		// RC F-E: uninstall deletes this plugin's transients (the harness keeps them in $GLOBALS['transients']).
		if ( "DELETE FROM wp_options WHERE option_name LIKE '\\\\_transient\\\\_kapp\\\\_mcp\\\\_%' OR option_name LIKE '\\\\_transient\\\\_timeout\\\\_kapp\\\\_mcp\\\\_%'" === $sql ) {
			foreach ( array_keys( $GLOBALS['transients'] ?? array() ) as $k ) {
				if ( 0 === strpos( $k, 'kapp_mcp_' ) ) {
					unset( $GLOBALS['transients'][ $k ] );
				}
			}
			return 1;
		}
		if ( preg_match( '/^DROP TABLE IF EXISTS (\S+)$/', $sql, $m ) ) {
			unset( $this->tables[ $m[1] ] );
			return 1;
		}
		throw new RuntimeException( 'unexpected SQL: ' . $sql );
	}
	public function get_var( $sql ) {
		$sql = $this->ident( $sql );
		if ( preg_match( "/^SHOW TABLES LIKE '(.*)'$/", $sql, $m ) ) {
			$name = stripslashes( stripslashes( $m[1] ) );
			return isset( $this->tables[ $name ] ) ? $name : null;
		}
		if ( preg_match( '/^SELECT id FROM (\S+) ORDER BY id DESC LIMIT 1 OFFSET (\d+)$/', $sql, $m ) ) {
			$ids = array_keys( $this->tables[ $m[1] ] );
			rsort( $ids );
			return $ids[ (int) $m[2] ] ?? null;
		}
		$ids = v02_retention( $sql );
		if ( null !== $ids ) {
			return $ids[0] ?? null;
		}
		throw new RuntimeException( 'unexpected SQL: ' . $sql );
	}
	public function get_col( $sql ) {
		$sql = $this->ident( $sql );
		if ( preg_match( '/^SELECT entry FROM (\S+) ORDER BY id DESC LIMIT (\d+)$/', $sql, $m ) ) {
			$rows = $this->tables[ $m[1] ] ?? array();
			krsort( $rows );
			return array_slice( array_column( $rows, 'entry' ), 0, (int) $m[2] );
		}
		$ids = v02_retention( $sql );
		if ( null !== $ids ) {
			return $ids;
		}
		if ( preg_match( "/^SELECT ID FROM wp_posts WHERE post_type = 'kapp_mcp_snapshot' LIMIT (\\d+)$/", $sql, $m ) ) {
			$ids = array_keys( array_filter( $GLOBALS['posts'], function ( $p ) { return 'kapp_mcp_snapshot' === $p->post_type; } ) );
			return array_slice( $ids, 0, (int) $m[1] );
		}
		throw new RuntimeException( 'unexpected SQL: ' . $sql );
	}
}
$GLOBALS['wpdb'] = new V02_Fake_DB();

function wp_get_post_terms() { return array(); }
class WP_Query {
	public $posts = array(), $found_posts = 0;
	public function __construct( $q ) {
		foreach ( $GLOBALS['posts'] as $p ) {
			if ( in_array( $p->post_type, (array) $q['post_type'], true ) ) {
				$this->posts[] = $p;
			}
		}
		$this->found_posts = count( $this->posts );
	}
}
/** What is deleted for good is never looked up with get_posts(): others can add to its answer. */
function get_posts( $q ) {
	if ( 'kapp_mcp_snapshot' === ( $q['post_type'] ?? '' ) && 'ids' === ( $q['fields'] ?? '' ) ) {
		throw new RuntimeException( 'retention asked get_posts()' );
	}
	return array();
}
/** The two retention statements of Kapp_MCP_Snapshots::prune(); null for any other. */
function v02_retention( $sql ) {
	if ( ! preg_match( "/^SELECT p\.ID FROM wp_posts p WHERE p\.post_type = 'kapp_mcp_snapshot' AND p\.post_status = 'private' AND \( '(.*?)' = '' OR EXISTS \( SELECT 1 FROM wp_postmeta m WHERE m\.post_id = p\.ID AND m\.meta_key = '_kapp_target' AND m\.meta_value = '(.*?)' \) \) (?:ORDER BY p\.ID DESC LIMIT 1 OFFSET (\d+)|AND p\.ID < (\d+) AND p\.post_date_gmt < '([^']+)' ORDER BY p\.ID LIMIT 50)$/D", $sql, $m, PREG_UNMATCHED_AS_NULL ) ) {
		return null;
	}
	$out = array();
	foreach ( $GLOBALS['posts'] as $p ) {
		// '' = inserted during this run, i.e. young.
		if ( 'kapp_mcp_snapshot' === $p->post_type && 'private' === $p->post_status && ( '' === $m[1] || stripslashes( $m[2] ) === (string) get_post_meta( $p->ID, '_kapp_target', true ) ) && ( null === $m[4] || ( $p->ID < (int) $m[4] && '' !== $p->post_date_gmt && $p->post_date_gmt < $m[5] ) ) ) {
			$out[] = (string) $p->ID;
		}
	}
	null === $m[4] ? rsort( $out, SORT_NUMERIC ) : sort( $out, SORT_NUMERIC );
	return null === $m[4] ? array_slice( $out, (int) $m[3], 1 ) : array_merge( $GLOBALS['retention_adds'] ?? array(), array_slice( $out, 0, 50 ) );
}
require __DIR__ . '/fake-wc.php';
require dirname( __DIR__ ) . '/harness.php';
a1_simulate_application();

$fails = 0;
$count = 0;
if ( 'no-trash' === ( $argv[1] ?? '' ) ) {
	define( 'EMPTY_TRASH_DAYS', 0 );
}
function check( $name, $ok, $info = '' ) {
	global $fails, $count;
	++$count;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || '' === $info ? '' : "\n     " . $info ) . "\n";
	if ( ! $ok ) {
		++$fails;
	}
}
/** Fresh request-local auth state, authenticated by Application Password as user $id. */
function as_user( $id ) {
	$property = new ReflectionProperty( 'Kapp_MCP_Auth', 'instance' );
	$property->setAccessible( true );
	$a = new Kapp_MCP_Auth();
	$property->setValue( null, $a );
	$GLOBALS['auth_observer'] = $a;
	$GLOBALS['auth_actor']    = $id;
	$a->application_success( new WP_User( $id ), array( 'uuid' => sprintf( '%08d-0000-4000-8000-000000000000', $id ) ) );
	$a->completed( true );
}
function mcp( $msg ) {
	$req = new WP_REST_Request();
	$req->set_body( json_encode( $msg ) );
	return Kapp_MCP_Server::handle( $req );
}
/** Limits are reset before every call except in the S10 section, which counts them. */
$GLOBALS['auto_fresh'] = true;
function call( $name, $args = array() ) {
	if ( $GLOBALS['auto_fresh'] ) {
		$GLOBALS['transients'] = array();
	}
	$res = mcp( array( 'jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => array( 'name' => $name, 'arguments' => (object) $args ) ) );
	if ( is_wp_error( $res ) ) { // Refused at the REST boundary (Kapp_MCP_Auth::can_access).
		return array( 'error' => true, 'code' => $res->get_error_code(), 'reason' => null, 'data' => $res->get_error_data(), 'text' => $res->get_error_message() );
	}
	if ( ! isset( $res->data['result'] ) ) {
		return array( 'error' => true, 'code' => 'rpc', 'reason' => null, 'data' => $res->data, 'text' => json_encode( $res->data ) );
	}
	$r   = $res->data['result'];
	$txt = $r['content'][0]['text'];
	$dec = json_decode( $txt, true );
	return array( 'error' => $r['isError'], 'text' => $txt, 'data' => $dec, 'code' => $dec['error']['code'] ?? null, 'reason' => $dec['error']['reason'] ?? null );
}
function listed() {
	return array_column( mcp( array( 'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list' ) )->data['result']['tools'], 'name' );
}
function policy( ...$cats ) {
	$GLOBALS['options']['kapp_mcp_write_policy'] = $cats;
}
function fresh_limits() {
	$GLOBALS['transients'] = array();
}
function mod( $id ) { return get_post( $id )->post_modified_gmt; }
function mk( $title = 'T', $content = '<p>hello</p>', $type = 'page', $status = 'draft' ) {
	return wp_insert_post( wp_slash( array( 'post_type' => $type, 'post_title' => $title, 'post_content' => $content, 'post_status' => $status ) ) );
}
function mkproduct( $fields = array() ) {
	$id = mk( 'Chair', '', 'product', 'publish' );
	foreach ( array_merge( array( '_regular_price' => '10.00', '_sale_price' => '', '_manage_stock' => 'yes', '_stock' => '5', '_stock_status' => 'instock' ), $fields ) as $k => $v ) {
		$GLOBALS['meta'][ $id ][ $k ] = array( $v );
	}
	return $id;
}
function snaps() {
	return count( array_filter( $GLOBALS['posts'], function ( $p ) { return 'kapp_mcp_snapshot' === $p->post_type; } ) );
}
/** Store a snapshot record exactly like the plugin would (e.g. one taken before a fix). */
function forge_snapshot( $kind, $target, $data, $post_type = '' ) {
	$meta = array( '_kapp_kind' => $kind, '_kapp_target' => $target );
	if ( '' !== $post_type ) {
		$meta['_kapp_post_type'] = $post_type;
	}
	return wp_insert_post( array( 'post_type' => 'kapp_mcp_snapshot', 'post_status' => 'private', 'post_title' => "$kind:$target", 'post_content' => base64_encode( serialize( $data ) ), 'meta_input' => $meta ) );
}
/** Insert like an administrator with unfiltered_html would (no save filters). */
function raw_mk( $title, $content, $type = 'page', $status = 'draft' ) {
	$saved = $GLOBALS['test_filters'] ?? array();
	$GLOBALS['test_filters'] = array();
	$id = mk( $title, $content, $type, $status );
	$GLOBALS['test_filters'] = $saved;
	return $id;
}
function audit_rows() { return Kapp_MCP_Audit::latest( 50 ); }
function state_of( $id ) { return serialize( array( get_post( $id ), $GLOBALS['meta'][ $id ] ?? array() ) ); }

$GLOBALS['options'] = array( 'blogname' => 'V02 Site', 'blogdescription' => 'Tagline', 'et_divi' => array( 'accent_color' => '#111111' ), 'kapp_mcp_agent_user' => 1 );
/* ======================== 0.2.0-beta.4: a site without a trash (run by the last check) ======================== */
if ( 'no-trash' === ( $argv[1] ?? '' ) ) {
	policy( 'content', 'destructive' );
	$n = count( $GLOBALS['posts'] );
	$w = call( 'create_post', array( 'title' => 'N1', 'confirm' => true ) );
	foreach ( array( 'dry_run', 'confirm' ) as $how ) {
		$u = call( 'restore_snapshot', array( 'snapshot_id' => $w['data']['snapshot_id'], $how => true ) );
		check( "no trash, $how: the undo of a create is refused, the post stays", ! $w['error'] && 'forbidden' === $u['code'] && false !== strpos( $u['text'], 'EMPTY_TRASH_DAYS' ) && 'draft' === get_post( $w['data']['id'] )->post_status, $u['text'] );
	}
	$u = Kapp_MCP_Snapshots::restore( $w['data']['snapshot_id'] );
	check( 'no trash: the restore itself refuses too', is_wp_error( $u ) && 'forbidden' === $u->get_error_code() && 'draft' === get_post( $w['data']['id'] )->post_status );
	get_post( $w['data']['id'] )->post_status = 'trash';
	$u = call( 'restore_snapshot', array( 'snapshot_id' => $w['data']['snapshot_id'], 'expected_modified' => mod( $w['data']['id'] ), 'confirm' => true ) );
	check( 'no trash: a post that is in the trash already is still a no-op', ! $u['error'] && true === ( $u['data']['noop'] ?? null ), $u['text'] );
	foreach ( array( '_kapp_target' => 'snapshot_failed', '_et_pb_page_layout' => 'write_failed' ) as $key => $code ) {
		$GLOBALS['fail_update_meta'] = $key;
		$r   = call( 'create_post', array( 'title' => $key, 'meta' => array( '_et_pb_page_layout' => 'et_full_width_page' ), 'confirm' => true ) );
		$GLOBALS['fail_update_meta'] = null;
		$new = array_values( array_filter( $GLOBALS['posts'], function ( $p ) use ( $key ) { return $key === $p->post_title; } ) );
		check( "no trash: a failed create ($code) leaves the post where it is and says so", $code === $r['code'] && 1 === count( $new ) && 'draft' === $new[0]->post_status && false !== strpos( $r['text'], 'the new post ' . $new[0]->ID . ' was left where it is' ) && false === strpos( $r['text'], 'was moved' ), $r['text'] );
	}
	exit( $fails ? 1 : 0 );
}
$READ = array( 'site_info', 'list_posts', 'get_post', 'search_options', 'get_option', 'get_custom_css', 'list_media', 'list_snapshots', 'divi_outline', 'divi_get_block', 'divi_find_blocks', 'divi_validate', 'divi_theme_builder', 'wc_list_products', 'wc_get_product' );

/* ======================== S1 / H-1: read-only by default ======================== */
$pid = mk( 'Home', '<p>hello</p>' );
$n0  = count( $GLOBALS['posts'] );
$names = listed();
sort( $names );
$want = $READ;
sort( $want );
check( 'S1 default policy: tools/list shows exactly the 15 read tools', $want === $names, json_encode( $names ) );
$r = call( 'create_post', array( 'title' => 'x', 'confirm' => true ) );
check( 'S1 default policy: create_post refused forbidden/write_disabled with the spec message', 'forbidden' === $r['code'] && 'write_disabled' === $r['reason'] && false !== strpos( $r['text'], 'Writes in category content are disabled on this site. A site administrator can enable them under Settings' ) && count( $GLOBALS['posts'] ) === $n0, $r['text'] );
foreach ( array( 'update_post' => array( 'id' => $pid, 'title' => 'x' ), 'update_option' => array( 'name' => 'blogname', 'value' => 'x' ), 'delete_post' => array( 'id' => $pid ), 'wc_save_product' => array( 'id' => 1, 'name' => 'x' ), 'restore_snapshot' => array( 'snapshot_id' => 1 ) ) as $t => $a ) {
	$r = call( $t, $a );
	check( "S1 default policy: $t refused forbidden", 'forbidden' === $r['code'], $r['text'] );
}
check( 'S1 default policy: nothing changed, no snapshot', 'Home' === get_post( $pid )->post_title && 'V02 Site' === get_option( 'blogname' ) && 0 === snaps() );
$r = call( 'get_post', array( 'id' => $pid ) );
check( 'S1 default policy: reads work and return modified_gmt (S7)', ! $r['error'] && mod( $pid ) === $r['data']['modified_gmt'] );
check( 'S1 policy option sanitizer drops unknown categories', array( 'content', 'woo' ) === Kapp_MCP_Guard::sanitize_policy( array( 'woo', 'content', 'bogus', 'content', array() ) ) && array() === Kapp_MCP_Guard::sanitize_policy( 'content' ) );
check( 'S1 the policy option is never readable or writable through MCP', ! Kapp_MCP_Policy::option_allowed( 'kapp_mcp_write_policy' ) && ! Kapp_MCP_Policy::option_allowed( 'kapp_mcp_agent_user' ) );

/* ======================== S1: each category's allow/deny ======================== */
$probe = array(
	'content'     => array( 'update_post', function () use ( $pid ) { return array( 'id' => $pid, 'title' => 'Cat ' . mt_rand(), 'expected_modified' => mod( $pid ), 'confirm' => true ); } ),
	'woo'         => array( 'wc_save_product', function () { $p = mkproduct(); return array( 'id' => $p, 'name' => 'Stool', 'expected_modified' => mod( $p ), 'confirm' => true ); } ),
	'settings'    => array( 'update_option', function () { return array( 'name' => 'blogdescription', 'value' => 'T' . mt_rand(), 'confirm' => true ); } ),
	'destructive' => array( 'delete_post', function () { $d = mk( 'Del' ); return array( 'id' => $d, 'expected_modified' => mod( $d ), 'confirm' => true ); } ),
);
$tool_cats = array( 'create_post' => 'content', 'update_post' => 'content', 'replace_in_post' => 'content', 'update_post_meta' => 'content', 'divi_edit_block' => 'content', 'wc_save_product' => 'woo', 'update_option' => 'settings', 'update_custom_css' => 'settings', 'delete_post' => 'destructive' );
foreach ( array_keys( $probe ) as $on ) {
	policy( $on );
	fresh_limits();
	$names = listed();
	$ok    = true;
	foreach ( $tool_cats as $t => $c ) {
		$ok = $ok && ( in_array( $t, $names, true ) === ( $c === $on ) );
	}
	$ok = $ok && in_array( 'restore_snapshot', $names, true ) === in_array( $on, array( 'content', 'woo', 'settings' ), true );
	check( "S1 policy [$on]: exactly its tools are listed (restore only with content/woo/settings)", $ok, json_encode( $names ) );
	foreach ( $probe as $cat => $p ) {
		$r = call( $p[0], $p[1]() );
		if ( $cat === $on ) {
			check( "S1 policy [$on]: {$p[0]} allowed", ! $r['error'], $r['text'] );
		} else {
			check( "S1 policy [$on]: {$p[0]} ($cat) refused write_disabled", 'forbidden' === $r['code'] && 'write_disabled' === $r['reason'], $r['text'] );
		}
	}
}
policy( 'content' );
$r = call( 'create_post', array( 'title' => 'Pub', 'status' => 'publish', 'confirm' => true ) );
check( 'S1 publish category off: create_post status=publish refused, nothing created', 'forbidden' === $r['code'] && ! in_array( 'Pub', array_column( array_map( 'get_object_vars', $GLOBALS['posts'] ), 'post_title' ), true ), $r['text'] );
$r = call( 'update_post', array( 'id' => $pid, 'status' => 'publish', 'expected_modified' => mod( $pid ), 'confirm' => true ) );
check( 'S1 publish category off: update_post to publish refused', 'forbidden' === $r['code'] && 'draft' === get_post( $pid )->post_status, $r['text'] );
policy( 'content', 'publish' );
$r = call( 'update_post', array( 'id' => $pid, 'status' => 'publish', 'expected_modified' => mod( $pid ), 'confirm' => true ) );
check( 'S1 publish category on: update_post to publish allowed', ! $r['error'] && 'publish' === get_post( $pid )->post_status, $r['text'] );
$r = call( 'update_post', array( 'id' => $pid, 'status' => 'draft', 'expected_modified' => mod( $pid ), 'confirm' => true ) );
policy( 'content' );
$r = call( 'update_post', array( 'id' => $pid, 'status' => 'private', 'expected_modified' => mod( $pid ), 'confirm' => true ) );
check( 'S1 publish category off: private counts as publishing', 'forbidden' === $r['code'] && 'draft' === get_post( $pid )->post_status, $r['text'] );

/* ---- filter-added tools need an explicit, valid category; built-ins cannot be re-categorised ---- */
$GLOBALS['zz_calls'] = 0;
$GLOBALS['test_filters']['kapp_mcp_tools'] = function ( $tools ) {
	$cb = function () { ++$GLOBALS['zz_calls']; return array( 'ok' => true ); };
	$tools['zz_nocat']  = Kapp_MCP_Tools::tool( 'no category', array(), array(), $cb, true );
	$tools['zz_bogus']  = Kapp_MCP_Tools::tool( 'bad category', array(), array(), $cb, false, 'admin' );
	$tools['zz_read']   = Kapp_MCP_Tools::tool( 'read', array(), array(), $cb, true, 'read' );
	$tools['zz_write']  = Kapp_MCP_Tools::tool( 'settings write', array(), array(), $cb, false, 'settings' );
	$tools['update_option']['category'] = 'read';
	$tools['wp_rest']['category']       = 'read';
	return $tools;
};
$reset = function () {
	$r = new ReflectionProperty( 'Kapp_MCP_Tools', 'tools' );
	$r->setAccessible( true );
	$r->setValue( null, null );
};
$reset();
$names = listed();
$a = call( 'zz_nocat' );
$b = call( 'zz_bogus' );
$c = call( 'zz_read' );
$d = call( 'zz_write' );
$e = call( 'update_option', array( 'name' => 'blogname', 'value' => 'PWNED', 'confirm' => true ) );
$f = call( 'wp_rest', array( 'path' => '/wp/v2/posts' ) );
check( 'S1 filter tool without category: hidden and refused (no_category), callback never ran', ! in_array( 'zz_nocat', $names, true ) && 'forbidden' === $a['code'] && 'no_category' === $a['reason'] );
check( 'S1 filter tool with an invalid category: hidden and refused', ! in_array( 'zz_bogus', $names, true ) && 'forbidden' === $b['code'] );
check( 'S1 filter tool with category read: listed and callable', in_array( 'zz_read', $names, true ) && ! $c['error'] );
check( 'S1 filter tool with category settings while settings is off: hidden and refused', ! in_array( 'zz_write', $names, true ) && 'write_disabled' === $d['reason'] );
check( 'S1 a filter cannot re-categorise built-ins (update_option stays settings, wp_rest stays disabled)', 'write_disabled' === $e['reason'] && 'tool_disabled' === $f['reason'] && 'V02 Site' === get_option( 'blogname' ) );
check( 'S1 refused tools never ran their callback', 1 === $GLOBALS['zz_calls'], (string) $GLOBALS['zz_calls'] );
unset( $GLOBALS['test_filters']['kapp_mcp_tools'] );
$reset();

/* ======================== S4: disabled tools ======================== */
policy( 'content', 'publish', 'woo', 'settings', 'destructive' );
$names = listed();
foreach ( array( 'upload_media' => array( 'url' => 'https://example.org/a.png' ), 'wp_rest' => array( 'path' => '/wp/v2/posts' ), 'clear_cache' => array() ) as $t => $a ) {
	$r = call( $t, $a );
	check( "S4 $t disabled even with every category on: not listed, forbidden tool_disabled", ! in_array( $t, $names, true ) && 'forbidden' === $r['code'] && 'tool_disabled' === $r['reason'], $r['text'] );
}

/* ======================== S2 / C-1: identity (agent user only) and per-object capabilities ======================== */
$err_code = function ( $e ) { return is_wp_error( $e ) ? $e->get_error_code() : 'allowed'; };
unset( $GLOBALS['options']['kapp_mcp_agent_user'] );
$GLOBALS['test_manage_options'] = false;
as_user( 5 );
check( 'C-1 non-admin, no agent user designated → 403 kapp_mcp_no_agent_user', 'kapp_mcp_no_agent_user' === $err_code( Kapp_MCP_Server::can_access() ) );
$GLOBALS['test_manage_options'] = true;
as_user( 1 );
$e = Kapp_MCP_Server::can_access();
check( 'C-1 administrator, no agent user designated → refused with the stable designate-one error', 'kapp_mcp_no_agent_user' === $err_code( $e ) && 403 === ( $e->get_error_data()['status'] ?? 0 ) && false !== strpos( $e->get_error_message(), 'Settings → Guarded MCP' ) );
$r = mcp( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list' ) );
check( 'C-1 no agent user: the MCP handler itself refuses (tools/list never runs)', is_wp_error( $r ) && 'kapp_mcp_no_agent_user' === $r->get_error_code() );
$GLOBALS['options']['kapp_mcp_agent_user'] = 5;
check( 'C-1 administrator who is NOT the agent user → 403 kapp_mcp_forbidden (no implicit admin access)', 'kapp_mcp_forbidden' === $err_code( Kapp_MCP_Server::can_access() ) );
$GLOBALS['test_manage_options'] = false;
as_user( 5 );
check( 'S2 configured agent user (no manage_options) → allowed', true === Kapp_MCP_Server::can_access() );
as_user( 6 );
check( 'S2 a different non-admin user → 403', 'kapp_mcp_forbidden' === $err_code( Kapp_MCP_Server::can_access() ) );
$_SERVER['HTTPS'] = 'off';
as_user( 5 );
check( 'S2 agent user over plain HTTP → still refused (transport check first)', is_wp_error( Kapp_MCP_Server::can_access() ) );
$_SERVER['HTTPS'] = 'on';
$GLOBALS['test_cap_fn'] = function ( $cap ) { return 'read' !== $cap; };
check( 'C-1 agent user without the read capability (demoted, no role) → refused at the boundary', 'kapp_mcp_forbidden' === $err_code( Kapp_MCP_Server::can_access() ) );
unset( $GLOBALS['test_cap_fn'] );
$GLOBALS['test_manage_options'] = true;
$GLOBALS['options']['kapp_mcp_agent_user'] = 1;
as_user( 1 );
check( 'C-1 an administrator MAY be designated as the agent user', true === Kapp_MCP_Server::can_access() );
unset( $GLOBALS['test_manage_options'] );
as_user( 1 );
// Per-object capability: deny edit_post on one post only.
$locked = mk( 'Locked' );
$open   = mk( 'Open' );
$GLOBALS['test_cap_fn'] = function ( $cap, ...$args ) use ( $locked ) {
	return ! ( in_array( $cap, array( 'edit_post', 'delete_post' ), true ) && (int) ( $args[0] ?? 0 ) === $locked );
};
fresh_limits();
$before = state_of( $locked );
$r1 = call( 'update_post', array( 'id' => $locked, 'title' => 'x', 'expected_modified' => mod( $locked ), 'confirm' => true ) );
$r2 = call( 'replace_in_post', array( 'id' => $locked, 'find' => 'hello', 'replace' => 'bye', 'expected_modified' => mod( $locked ), 'confirm' => true ) );
$r3 = call( 'delete_post', array( 'id' => $locked, 'expected_modified' => mod( $locked ), 'confirm' => true ) );
$r4 = call( 'update_post_meta', array( 'id' => $locked, 'key' => '_et_pb_page_layout', 'value' => 'et_full_width_page', 'expected_modified' => mod( $locked ), 'confirm' => true ) );
check( 'S2 per-object caps: every write to a post the user cannot edit → forbidden, unchanged', array( 'forbidden', 'forbidden', 'forbidden', 'forbidden' ) === array( $r1['code'], $r2['code'], $r3['code'], $r4['code'] ) && state_of( $locked ) === $before, json_encode( array( $r1['code'], $r2['code'], $r3['code'], $r4['code'] ) ) );
$r = call( 'update_post', array( 'id' => $open, 'title' => 'Open2', 'expected_modified' => mod( $open ), 'confirm' => true ) );
check( 'S2 per-object caps: the sibling post stays editable', ! $r['error'] && 'Open2' === get_post( $open )->post_title, $r['text'] );
$GLOBALS['test_cap_fn'] = function ( $cap ) { return 'manage_options' !== $cap; };
$GLOBALS['options']['kapp_mcp_agent_user'] = 1; // access as the agent user, without manage_options
$r = call( 'update_option', array( 'name' => 'blogname', 'value' => 'x', 'confirm' => true ) );
check( 'S2 agent user without manage_options: update_option refused per call', 'forbidden' === $r['code'] && 'V02 Site' === get_option( 'blogname' ), $r['text'] );
$GLOBALS['test_cap_fn'] = function ( $cap ) { return 'read' !== $cap; };
$r = call( 'get_post', array( 'id' => $open ) );
check( 'S2 read tools need the read capability (refused at the boundary, before the tool)', $r['error'] && 'kapp_mcp_forbidden' === $r['code'] && is_wp_error( Kapp_MCP_Guard::admit( 'read' ) ) );
unset( $GLOBALS['test_cap_fn'] );
// unfiltered_html is stripped for MCP requests.
$GLOBALS['wp_filter_log'] = array();
call( 'get_option', array( 'name' => 'blogname' ) );
check( 'S2 an MCP request installs the unfiltered_html strip filters', ! empty( $GLOBALS['wp_filter_log']['user_has_cap'] ) && ! empty( $GLOBALS['wp_filter_log']['map_meta_cap'] ) );
$caps = Kapp_MCP_Guard::strip_unfiltered( array( 'unfiltered_html' => true, 'unfiltered_upload' => true, 'edit_posts' => true ) );
check( 'S2 strip_unfiltered removes unfiltered_html/unfiltered_upload, keeps others', ! empty( $caps['edit_posts'] ) && empty( $caps['unfiltered_html'] ) && empty( $caps['unfiltered_upload'] ) );
check( 'S2 map_meta_cap maps unfiltered_html to do_not_allow', array( 'do_not_allow' ) === Kapp_MCP_Guard::deny_unfiltered_meta( array( 'unfiltered_html' ), 'unfiltered_html' ) && array( 'edit_posts' ) === Kapp_MCP_Guard::deny_unfiltered_meta( array( 'edit_posts' ), 'edit_posts' ) );

/* ======================== S2 / H-3: kses pre-check (simulated kses filters) ======================== */
// Fake kses for these save filters: removes <script> elements and encodes a bare '&' like core.
$fake_kses = function ( $v ) {
	$v = preg_replace( '#<script\b[^>]*>.*?</script>#is', '', $v );
	return preg_replace( '/&(?![a-z]+;|#\d+;)/i', '&amp;', $v );
};
foreach ( array( 'pre_post_content', 'content_save_pre', 'title_save_pre', 'excerpt_save_pre' ) as $h ) {
	$GLOBALS['test_filters'][ $h ] = $fake_kses;
}
fresh_limits();
$divi = '<!-- wp:divi/placeholder --><!-- wp:divi/section {"module":{"meta":{"adminLabel":{"desktop":{"value":"Hero"}}}}} --><!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"<p>Safe &amp; sound</p>"}}}} /--><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
$kp   = mk( 'Kses', $divi );
$r = call( 'update_post', array( 'id' => $kp, 'content' => $divi . '<script>alert(1)</script>', 'expected_modified' => mod( $kp ), 'confirm' => true ) );
check( 'S2/H-3 content with <script> → invalid_input kses_would_alter, nothing written', 'invalid_input' === $r['code'] && 'kses_would_alter' === $r['reason'] && 'content' === ( $r['data']['error']['field'] ?? '' ) && $divi === get_post( $kp )->post_content, $r['text'] );
$r = call( 'update_post', array( 'id' => $kp, 'title' => 'A <script>x</script>', 'expected_modified' => mod( $kp ), 'confirm' => true ) );
check( 'S2/H-3 title with <script> → refused', 'kses_would_alter' === $r['reason'] && 'Kses' === get_post( $kp )->post_title );
$r = call( 'create_post', array( 'title' => 'New', 'content' => '<p>a</p><script>x</script>', 'confirm' => true ) );
check( 'S2/H-3 create_post with <script> → refused before insert', 'kses_would_alter' === $r['reason'] );
$r = call( 'replace_in_post', array( 'id' => $kp, 'find' => 'Hero', 'replace' => 'Hero<script>x</script>', 'expected_modified' => mod( $kp ), 'confirm' => true ) );
check( 'S2/H-3 replace_in_post resulting in <script> → refused', 'kses_would_alter' === $r['reason'] && $divi === get_post( $kp )->post_content, $r['text'] );
$r = call( 'divi_edit_block', array( 'id' => $kp, 'path' => '0.0', 'action' => 'insert_after', 'markup' => '<!-- wp:divi/code {"content":{"innerContent":{"desktop":{"value":"x"}}}} --><script>alert(1)</script><!-- /wp:divi/code -->', 'expected_modified' => mod( $kp ), 'confirm' => true ) );
check( 'S2/H-3 divi_edit_block inserting a script → refused', $r['error'] && $divi === get_post( $kp )->post_content, $r['text'] );
$r = call( 'update_post', array( 'id' => $kp, 'content' => '<p>Fish & chips</p>', 'expected_modified' => mod( $kp ), 'confirm' => true ) );
check( 'S2 a bare & that kses would encode → refused (never silently changed)', 'kses_would_alter' === $r['reason'] );
$new = str_replace( 'Hero', 'Hero 2', $divi );
$r = call( 'update_post', array( 'id' => $kp, 'content' => $new, 'expected_modified' => mod( $kp ), 'confirm' => true ) );
check( 'S2 Divi-shaped markup with escaped JSON (<, &) passes unchanged', ! $r['error'] && $new === get_post( $kp )->post_content, $r['text'] );
$r = call( 'wc_save_product', array( 'id' => mkproduct(), 'description' => '<p>x</p><script>x</script>', 'expected_modified' => '', 'confirm' => true ) );
check( 'S2 wc_save_product description with <script> → refused', 'kses_would_alter' === $r['reason'] || 'invalid_input' === $r['code'], $r['text'] );
foreach ( array( 'pre_post_content', 'content_save_pre', 'title_save_pre', 'excerpt_save_pre' ) as $h ) {
	unset( $GLOBALS['test_filters'][ $h ] );
}

/* ======================== S3 / H-2: post-type allowlist ======================== */
fresh_limits();
$hidden = array();
foreach ( array( 'shop_coupon', 'shop_order', 'user_request', 'customize_changeset', 'attachment', 'nav_menu_item', 'wp_global_styles', 'revision' ) as $t ) {
	$hidden[ $t ] = mk( "Secret $t", '<p>V02-CANARY-' . $t . '</p>', $t, 'publish' );
}
$ghost = call( 'get_post', array( 'id' => 999999 ) );
foreach ( $hidden as $t => $id ) {
	fresh_limits();
	$before = state_of( $id );
	$g = call( 'get_post', array( 'id' => $id ) );
	$u = call( 'update_post', array( 'id' => $id, 'title' => 'x', 'expected_modified' => mod( $id ), 'confirm' => true ) );
	$x = call( 'replace_in_post', array( 'id' => $id, 'find' => 'V02', 'replace' => 'X', 'expected_modified' => mod( $id ), 'confirm' => true ) );
	$d = call( 'delete_post', array( 'id' => $id, 'expected_modified' => mod( $id ), 'confirm' => true ) );
	$m = call( 'update_post_meta', array( 'id' => $id, 'key' => '_et_pb_page_layout', 'value' => 'x', 'expected_modified' => mod( $id ), 'confirm' => true ) );
	$o = call( 'divi_outline', array( 'id' => $id ) );
	check( "S3 $t: get/update/replace/delete/meta/outline → not_found (same answer as a missing post), unchanged", array( 'not_found', 'not_found', 'not_found', 'not_found', 'not_found', 'not_found' ) === array( $g['code'], $u['code'], $x['code'], $d['code'], $m['code'], $o['code'] ) && $g['text'] === $ghost['text'] && state_of( $id ) === $before, json_encode( array( $g['code'], $u['code'], $x['code'], $d['code'], $m['code'], $o['code'] ) ) );
}
$r = call( 'list_posts', array( 'post_type' => 'shop_coupon' ) );
check( 'S3 list_posts post_type=shop_coupon → refused or empty, never the coupon', false === strpos( $r['text'], 'V02-CANARY' ) && false === strpos( $r['text'], 'Secret' ), $r['text'] );
$r = call( 'create_post', array( 'title' => 'c', 'post_type' => 'shop_coupon', 'confirm' => true ) );
check( 'S3 create_post post_type=shop_coupon refused', $r['error'] );
$prod = mkproduct();
fresh_limits();
$g = call( 'get_post', array( 'id' => $prod ) );
$u = call( 'update_post', array( 'id' => $prod, 'title' => 'x', 'expected_modified' => mod( $prod ), 'confirm' => true ) );
check( 'S3 product: get_post reads it, generic update_post refused (only wc_save_product writes products)', ! $g['error'] && 'forbidden' === $u['code'] && 'Chair' === get_post( $prod )->post_title, $u['text'] );
$GLOBALS['test_filters']['kapp_mcp_post_types'] = function ( $types ) { return array_merge( array_diff( $types, array( 'post' ) ), array( 'shop_coupon' ) ); };
check( 'S3 kapp_mcp_post_types can remove types but never add them', ! Kapp_MCP_Guard::type_allowed( 'post' ) && ! Kapp_MCP_Guard::type_allowed( 'shop_coupon' ) && Kapp_MCP_Guard::type_allowed( 'page' ) );
unset( $GLOBALS['test_filters']['kapp_mcp_post_types'] );

/* ======================== S5: snapshots before every write ======================== */
fresh_limits();
$sp = mk( 'Snap', '<p>one</p>' );
$GLOBALS['options']['custom_css_post'] = 0;
$GLOBALS['css_post'] = mk( 'css', 'body{color:red}', 'custom_css', 'publish' );
$sprod = mkproduct();
$GLOBALS['fail_snapshot'] = true;
$cases = array(
	array( 'update_post', array( 'id' => $sp, 'title' => 'x', 'expected_modified' => mod( $sp ), 'confirm' => true ), $sp ),
	array( 'replace_in_post', array( 'id' => $sp, 'find' => 'one', 'replace' => 'two', 'expected_modified' => mod( $sp ), 'confirm' => true ), $sp ),
	array( 'update_post_meta', array( 'id' => $sp, 'key' => '_et_pb_page_layout', 'value' => 'x', 'expected_modified' => mod( $sp ), 'confirm' => true ), $sp ),
	array( 'delete_post', array( 'id' => $sp, 'expected_modified' => mod( $sp ), 'confirm' => true ), $sp ),
	array( 'wc_save_product', array( 'id' => $sprod, 'regular_price' => '11', 'expected_modified' => mod( $sprod ), 'confirm' => true ), $sprod ),
	array( 'update_custom_css', array( 'css' => 'body{color:blue}', 'expected_modified' => mod( $GLOBALS['css_post'] ), 'confirm' => true ), $GLOBALS['css_post'] ),
);
foreach ( $cases as $c ) {
	$before = state_of( $c[2] );
	$saves  = count( $GLOBALS['wc_saves'] ?? array() );
	$r      = call( $c[0], $c[1] );
	check( "S5 {$c[0]} with snapshot storage failing → snapshot_failed, nothing written", 'snapshot_failed' === $r['code'] && state_of( $c[2] ) === $before && count( $GLOBALS['wc_saves'] ?? array() ) === $saves, $r['text'] );
}
$before = $GLOBALS['options'];
$r = call( 'update_option', array( 'name' => 'blogname', 'value' => 'x', 'confirm' => true ) );
check( 'S5 update_option with snapshot storage failing → snapshot_failed, option unchanged', 'snapshot_failed' === $r['code'] && $before === $GLOBALS['options'] );
$n    = count( $GLOBALS['posts'] );
$next = $GLOBALS['nextid'];
$r    = call( 'create_post', array( 'title' => 'Created', 'confirm' => true ) );
check( 'F-1 create_post with snapshot storage failing → snapshot_failed and NOTHING inserted (no trashed post left behind)', 'snapshot_failed' === $r['code'] && count( $GLOBALS['posts'] ) === $n && ! in_array( 'Created', array_column( array_map( 'get_object_vars', $GLOBALS['posts'] ), 'post_title' ), true ), $r['text'] );
$GLOBALS['fail_snapshot'] = false;
// Stored snapshot read-back: a store that silently loses meta is detected.
$GLOBALS['drop_meta_input'] = true;
$r = call( 'update_post', array( 'id' => $sp, 'title' => 'x', 'expected_modified' => mod( $sp ), 'confirm' => true ) );
$GLOBALS['drop_meta_input'] = false;
check( 'S5 snapshot read-back verification: incomplete snapshot record → snapshot_failed, no write', 'snapshot_failed' === $r['code'] && 'Snap' === get_post( $sp )->post_title, $r['text'] );
// create_post records a "created" snapshot; restoring it trashes the post.
$r  = call( 'create_post', array( 'title' => 'Fresh', 'confirm' => true ) );
$fid = $r['data']['id'] ?? 0;
$u  = call( 'restore_snapshot', array( 'snapshot_id' => $r['data']['snapshot_id'] ?? 0, 'confirm' => true ) );
check( 'S5 create_post snapshot: restoring it moves the new post to the trash', ! $r['error'] && ! $u['error'] && 'trash' === get_post( $fid )->post_status, $u['text'] );
// Verification mismatch → automatic restore.
$GLOBALS['update_tamper'] = function ( $p ) {
	if ( 'Wanted' === $p->post_title ) {
		$p->post_title = 'Mangled by a filter';
		$GLOBALS['update_tamper'] = null;
	}
};
$before_title = get_post( $sp )->post_title;
$r = call( 'update_post', array( 'id' => $sp, 'title' => 'Wanted', 'expected_modified' => mod( $sp ), 'confirm' => true ) );
check( 'S5 post-write verification mismatch → verification_failed and auto-restore', 'verification_failed' === $r['code'] && $before_title === get_post( $sp )->post_title && true === ( $r['data']['error']['rollback']['rolled_back'] ?? null ), $r['text'] );
$GLOBALS['wc_save_tamper'] = function ( $p ) {
	if ( '12.00' === $p->data['regular_price'] ) {
		$p->data['regular_price'] = '1.20';
	}
};
$r = call( 'wc_save_product', array( 'id' => $sprod, 'regular_price' => '12.00', 'expected_modified' => mod( $sprod ), 'confirm' => true ) );
$GLOBALS['wc_save_tamper'] = null;
check( 'S5/H-4 product verification mismatch → verification_failed, price restored', 'verification_failed' === $r['code'] && '10.00' === get_post_meta( $sprod, '_regular_price', true ), $r['text'] );
// Retention.
check( 'S5 retention constants: 20 per target, 2000 total, 7-day floor', 20 === Kapp_MCP_Snapshots::KEEP_PER_TARGET && 2000 === Kapp_MCP_Snapshots::KEEP_TOTAL && 604800 === Kapp_MCP_Snapshots::MIN_AGE );
$rp = mk( 'Retain' );
fresh_limits();
$GLOBALS['test_filters']['kapp_mcp_write_limits'] = function () { return array( 'per_minute' => 1000, 'per_hour' => 1000 ); };
for ( $i = 0; $i < 25; $i++ ) {
	call( 'update_post', array( 'id' => $rp, 'title' => "R$i", 'expected_modified' => mod( $rp ), 'confirm' => true ) );
}
$for_rp = count( array_filter( $GLOBALS['posts'], function ( $p ) use ( $rp ) { return 'kapp_mcp_snapshot' === $p->post_type && (string) $rp === get_post_meta( $p->ID, '_kapp_target', true ); } ) );
check( 'S5 retention: snapshots younger than 7 days are never evicted (25 kept for one target)', 25 === $for_rp, (string) $for_rp );
foreach ( $GLOBALS['posts'] as $p ) {
	if ( 'kapp_mcp_snapshot' === $p->post_type ) {
		$p->post_date_gmt = '2020-01-01 00:00:00';
	}
}
call( 'update_post', array( 'id' => $rp, 'title' => 'R-last', 'expected_modified' => mod( $rp ), 'confirm' => true ) );
$for_rp = count( array_filter( $GLOBALS['posts'], function ( $p ) use ( $rp ) { return 'kapp_mcp_snapshot' === $p->post_type && (string) $rp === get_post_meta( $p->ID, '_kapp_target', true ); } ) );
check( 'S5 retention: once older than 7 days, a target keeps at most 20', $for_rp <= 20, (string) $for_rp );
unset( $GLOBALS['test_filters']['kapp_mcp_write_limits'] );
// 0.2.0-beta.4: retention deletes records of this plugin and nothing else.
$snap_ids = function () { return array_keys( array_filter( $GLOBALS['posts'], function ( $p ) { return 'kapp_mcp_snapshot' === $p->post_type; } ) ); };
$theirs   = mk( 'Old private page', '<p>theirs</p>', 'page', 'private' );
get_post( $theirs )->post_date_gmt = '2020-01-01 00:00:00';
$fill = function ( $n ) use ( $snap_ids ) {
	for ( $i = count( $snap_ids() ); $i < $n; $i++ ) {
		$id = wp_insert_post( array( 'post_type' => 'kapp_mcp_snapshot', 'post_status' => 'private', 'post_title' => 'filler', 'meta_input' => array( '_kapp_target' => 'filler' . $i ) ) );
		get_post( $id )->post_date_gmt = '2020-01-02 00:00:00';
	}
};
$fill( 2001 );
$before = $snap_ids();
$GLOBALS['retention_adds'] = array( (string) $theirs ); // Another plugin that changes every statement.
$r = call( 'update_option', array( 'name' => 'blogdescription', 'value' => 'retention', 'confirm' => true ) );
unset( $GLOBALS['retention_adds'] );
check( 'beta.4 retention over 2000 records: the oldest records go, 2000 stay', ! $r['error'] && 2000 === count( $snap_ids() ) && min( $before ) < min( $snap_ids() ), $r['text'] . ' ' . count( $snap_ids() ) );
check( 'beta.4 retention never deletes anything but its own records', isset( $GLOBALS['posts'][ $theirs ] ) );
foreach ( $before as $id ) { if ( 'filler' === ( $GLOBALS['posts'][ $id ]->post_title ?? '' ) ) { unset( $GLOBALS['posts'][ $id ], $GLOBALS['meta'][ $id ] ); } }
$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/kapp-mcp/includes/class-kapp-mcp-snapshots.php' );
check( 'S5 snapshot records are not exportable (can_export false)', 1 === preg_match( "/'can_export'\s*=>\s*false/", $src ) );

/* ======================== S6 / H-4: wc_save_product ======================== */
fresh_limits();
$wp = mkproduct();
$bad = array(
	'negative price'   => array( 'regular_price' => '-5' ),
	'non-numeric'      => array( 'regular_price' => 'abc' ),
	'too many decimals' => array( 'regular_price' => '1.23456' ),
	'sale >= regular'  => array( 'regular_price' => '10', 'sale_price' => '10' ),
	'sale > current regular' => array( 'sale_price' => '11' ),
	'stock negative'   => array( 'stock_quantity' => -1 ),
	'stock too high'   => array( 'stock_quantity' => 1000001 ),
	'stock_status enum' => array( 'stock_status' => 'bogus' ),
	'unknown field'    => array( 'sku' => 'X1' ),
	'float stock'      => array( 'stock_quantity' => 1.5 ),
);
foreach ( $bad as $label => $fields ) {
	$before = state_of( $wp );
	$saves  = count( $GLOBALS['wc_saves'] ?? array() );
	$s0     = snaps();
	$r      = call( 'wc_save_product', array_merge( array( 'id' => $wp, 'expected_modified' => mod( $wp ), 'confirm' => true ), $fields ) );
	check( "S6 $label → invalid_input, nothing written, no snapshot", 'invalid_input' === $r['code'] && state_of( $wp ) === $before && count( $GLOBALS['wc_saves'] ?? array() ) === $saves && snaps() === $s0, $r['text'] );
}
$var = mkproduct( array( '_fake_type' => 'variable' ) );
$r   = call( 'wc_save_product', array( 'id' => $var, 'regular_price' => '9', 'expected_modified' => mod( $var ), 'confirm' => true ) );
check( 'S6 variable product → invalid_input (simple products only)', 'invalid_input' === $r['code'] && '10.00' === get_post_meta( $var, '_regular_price', true ), $r['text'] );
$r = call( 'wc_save_product', array( 'name' => 'new', 'confirm' => true ) );
check( 'S6 create (no id) → invalid_input', 'invalid_input' === $r['code'] );
$r = call( 'wc_save_product', array( 'id' => $pid, 'name' => 'x', 'expected_modified' => mod( $pid ), 'confirm' => true ) );
check( 'S6 a page id is not a product → not_found', 'not_found' === $r['code'], $r['text'] );
$r = call( 'wc_save_product', array( 'id' => $wp, 'regular_price' => '12.50', 'stock_quantity' => 7, 'expected_modified' => mod( $wp ) ) );
check( 'S8/H-4 price/stock change without confirm → approval_required with preview, nothing written', 'approval_required' === $r['code'] && '10.00' === get_post_meta( $wp, '_regular_price', true ) && array( '10.00', '12.50' ) === array_values( $r['data']['error']['preview']['fields']['regular_price'] ?? array() ), $r['text'] );
$r = call( 'wc_save_product', array( 'id' => $wp, 'regular_price' => '12.50', 'stock_quantity' => 7, 'expected_modified' => mod( $wp ), 'confirm' => true ) );
check( 'S6 valid price/stock write saved', ! $r['error'] && '12.50' === get_post_meta( $wp, '_regular_price', true ) && '7' === get_post_meta( $wp, '_stock', true ), $r['text'] );
$u = call( 'restore_snapshot', array( 'snapshot_id' => $r['data']['snapshot_id'] ?? 0, 'confirm' => true ) );
check( 'S6/H-4 restore puts back price and stock exactly', ! $u['error'] && '10.00' === get_post_meta( $wp, '_regular_price', true ) && '5' === get_post_meta( $wp, '_stock', true ), $u['text'] );
$r = call( 'wc_save_product', array( 'id' => $wp, 'sale_price' => '8', 'expected_modified' => mod( $wp ), 'confirm' => true ) );
check( 'S6 sale price below regular accepted', ! $r['error'] && '8' === get_post_meta( $wp, '_sale_price', true ), $r['text'] );
$r = call( 'wc_save_product', array( 'id' => $wp, 'manage_stock' => false, 'stock_status' => 'outofstock', 'expected_modified' => mod( $wp ), 'confirm' => true ) );
check( 'S6 stock_status with manage_stock off accepted', ! $r['error'] && 'outofstock' === get_post_meta( $wp, '_stock_status', true ), $r['text'] );
$r = call( 'wc_save_product', array( 'id' => $wp, 'stock_quantity' => 3, 'expected_modified' => mod( $wp ), 'confirm' => true ) );
check( 'S6 stock_quantity while manage_stock is off → invalid_input', 'invalid_input' === $r['code'], $r['text'] );

/* ======================== S7: conflict detection ======================== */
fresh_limits();
$cp  = mk( 'Conflict', '<p>alpha</p>' );
$old = mod( $cp );
wp_update_post( array( 'ID' => $cp, 'post_title' => 'Edited by a human' ) );
foreach ( array(
	'update_post'      => array( 'title' => 'agent' ),
	'replace_in_post'  => array( 'find' => 'alpha', 'replace' => 'beta' ),
	'update_post_meta' => array( 'key' => '_et_pb_page_layout', 'value' => 'x' ),
	'delete_post'      => array(),
	'divi_edit_block'  => array( 'path' => '0', 'action' => 'delete' ),
) as $t => $a ) {
	$before = state_of( $cp );
	$r      = call( $t, array_merge( array( 'id' => $cp, 'expected_modified' => $old, 'confirm' => true ), $a ) );
	check( "S7 $t with an outdated expected_modified → stale_revision with current_modified, nothing written", 'stale_revision' === $r['code'] && mod( $cp ) === ( $r['data']['error']['current_modified'] ?? null ) && state_of( $cp ) === $before, $r['text'] );
	$r = call( $t, array_merge( array( 'id' => $cp, 'confirm' => true ), $a ) );
	check( "S7 $t without expected_modified → invalid_input", 'invalid_input' === $r['code'] && state_of( $cp ) === $before, $r['text'] );
}
$r = call( 'wc_save_product', array( 'id' => $wp, 'name' => 'x', 'expected_modified' => '2000-01-01 00:00:00', 'confirm' => true ) );
check( 'S7 wc_save_product stale → stale_revision', 'stale_revision' === $r['code'] );
$r = call( 'update_custom_css', array( 'css' => 'a{}', 'expected_modified' => '2000-01-01 00:00:00', 'confirm' => true ) );
check( 'S7 update_custom_css stale → stale_revision', 'stale_revision' === $r['code'] );
// restore checks the post-write state.
$r = call( 'update_post', array( 'id' => $cp, 'title' => 'Agent title', 'expected_modified' => mod( $cp ), 'confirm' => true ) );
$snap = $r['data']['snapshot_id'];
wp_update_post( array( 'ID' => $cp, 'post_title' => 'Human after agent' ) );
$u = call( 'restore_snapshot', array( 'snapshot_id' => $snap, 'confirm' => true ) );
check( 'S7 restore after a later human edit → stale_revision, human edit kept', 'stale_revision' === $u['code'] && 'Human after agent' === get_post( $cp )->post_title, $u['text'] );
$u = call( 'restore_snapshot', array( 'snapshot_id' => $snap, 'confirm' => true, 'expected_modified' => $u['data']['error']['current_modified'] ) );
check( 'S7 restore with the acknowledged current_modified → restored', ! $u['error'] && 'Edited by a human' === get_post( $cp )->post_title, $u['text'] );
$r = call( 'get_post', array( 'id' => $cp ) );
$l = call( 'list_posts', array( 'post_type' => 'page' ) );
check( 'S7 read tools return modified_gmt (get_post, list_posts)', mod( $cp ) === $r['data']['modified_gmt'] && isset( $l['data']['items'][0]['modified_gmt'] ), $l['text'] );

/* ======================== S8: dry_run and confirmation ======================== */
fresh_limits();
$dp     = mk( 'Dry', '<p>dry</p>' );
$before = state_of( $dp );
$s0     = snaps();
$a0     = count( audit_rows() );
$r = call( 'update_post', array( 'id' => $dp, 'title' => 'Wet', 'expected_modified' => mod( $dp ), 'dry_run' => true ) );
check( 'S8 dry_run → preview {object,type,fields:{title:{from,to}}}, nothing written, no snapshot, no audit row', ! $r['error'] && true === $r['data']['dry_run'] && (string) $dp === (string) $r['data']['preview']['object'] && 'page' === $r['data']['preview']['type'] && array( 'from' => 'Dry', 'to' => 'Wet' ) === $r['data']['preview']['fields']['title'] && state_of( $dp ) === $before && snaps() === $s0 && count( audit_rows() ) === $a0, $r['text'] );
foreach ( array(
	'create_post'     => array( 'title' => 'D', 'dry_run' => true ),
	'replace_in_post' => array( 'id' => $dp, 'find' => 'dry', 'replace' => 'wet', 'expected_modified' => mod( $dp ), 'dry_run' => true ),
	'delete_post'     => array( 'id' => $dp, 'expected_modified' => mod( $dp ), 'dry_run' => true ),
	'update_option'   => array( 'name' => 'blogname', 'value' => 'D', 'dry_run' => true ),
	'wc_save_product' => array( 'id' => $wp, 'regular_price' => '99', 'expected_modified' => mod( $wp ), 'dry_run' => true ),
) as $t => $a ) {
	$n = count( $GLOBALS['posts'] );
	$o = $GLOBALS['options'];
	$p = get_post_meta( $wp, '_regular_price', true );
	$r = call( $t, $a );
	check( "S8 $t dry_run → preview only, nothing written", ! $r['error'] && true === ( $r['data']['dry_run'] ?? null ) && count( $GLOBALS['posts'] ) === $n && $o === $GLOBALS['options'] && state_of( $dp ) === $before && get_post_meta( $wp, '_regular_price', true ) === $p, $r['text'] );
}
foreach ( array(
	'delete_post'   => array( 'id' => $dp, 'expected_modified' => mod( $dp ) ),
	'update_option' => array( 'name' => 'blogname', 'value' => 'NoConfirm' ),
	'update_post status' => array( 'id' => $dp, 'status' => 'pending', 'expected_modified' => mod( $dp ) ),
	'replace_all'   => array( 'id' => $dp, 'find' => 'dry', 'replace' => 'wet', 'replace_all' => true, 'expected_count' => 1, 'expected_modified' => mod( $dp ) ),
) as $label => $a ) {
	$t = explode( ' ', $label )[0];
	$t = 'replace_all' === $t ? 'replace_in_post' : $t;
	$o = $GLOBALS['options'];
	$r = call( $t, $a );
	check( "S8 $label without confirm → approval_required with a preview, nothing written", 'approval_required' === $r['code'] && isset( $r['data']['error']['preview']['fields'] ) && state_of( $dp ) === $before && $o === $GLOBALS['options'], $r['text'] );
}
$r = call( 'update_post', array( 'id' => $dp, 'title' => 'Plain edit', 'expected_modified' => mod( $dp ) ) );
check( 'S8 a non-consequential title edit on a draft needs no confirm', ! $r['error'] && 'Plain edit' === get_post( $dp )->post_title, $r['text'] );
$r = call( 'replace_in_post', array( 'id' => $dp, 'find' => 'dry', 'replace' => 'wet', 'replace_all' => true, 'expected_count' => 101, 'expected_modified' => mod( $dp ), 'confirm' => true ) );
check( 'S8 replace_all expected_count above 100 → invalid_input', 'invalid_input' === $r['code'] );
$r = call( 'update_post', array( 'id' => $dp, 'title' => 'Before restore', 'expected_modified' => mod( $dp ) ) );
$r = call( 'restore_snapshot', array( 'snapshot_id' => $r['data']['snapshot_id'] ) );
check( 'S8 restore_snapshot without confirm → approval_required', 'approval_required' === $r['code'] && 'Before restore' === get_post( $dp )->post_title, $r['text'] );

/* ======================== S9: audit log ======================== */
$GLOBALS['wpdb']->tables = array();
unset( $GLOBALS['options']['kapp_mcp_audit_db_version'] );
fresh_limits();
$ap = mk( 'Audit', '<p>V02-CANARY-CONTENT</p>' );
call( 'get_post', array( 'id' => $ap ) );
call( 'update_post', array( 'id' => $ap, 'content' => '<p>V02-CANARY-NEW-CONTENT</p>', 'expected_modified' => mod( $ap ), 'confirm' => true ) );
call( 'update_post', array( 'id' => $ap, 'title' => 'x', 'expected_modified' => '2000-01-01 00:00:00', 'confirm' => true ) );
call( 'update_post', array( 'id' => $ap, 'title' => 'dry', 'expected_modified' => mod( $ap ), 'dry_run' => true ) );
call( 'wc_save_product', array( 'id' => $wp, 'regular_price' => '15', 'name' => 'V02-CANARY-NAME', 'expected_modified' => mod( $wp ), 'confirm' => true ) );
call( 'update_option', array( 'name' => 'blogdescription', 'value' => 'V02-CANARY-OPTION', 'confirm' => true ) );
policy( 'content' );
call( 'delete_post', array( 'id' => $ap, 'expected_modified' => mod( $ap ), 'confirm' => true ) );
policy( 'content', 'publish', 'woo', 'settings', 'destructive' );
$rows = audit_rows();
$tools = array_column( $rows, 'tool' );
$blob  = json_encode( $GLOBALS['wpdb']->tables );
check( 'S9 audit table created on first write', isset( $GLOBALS['wpdb']->tables['wp_kapp_mcp_audit'] ) );
check( 'S9 every write attempt is recorded (success, stale refusal, category refusal); reads and dry runs are not', array( 'delete_post', 'update_option', 'wc_save_product', 'update_post', 'update_post' ) === $tools, json_encode( $tools ) );
check( 'S9 results recorded: ok / stale_revision / forbidden', array( 'forbidden', 'ok', 'ok', 'stale_revision', 'ok' ) === array_column( $rows, 'result' ), json_encode( array_column( $rows, 'result' ) ) );
check( 'S9 field names only: no content, title, name or option values stored', false === strpos( $blob, 'V02-CANARY' ) && array( 'content' ) === $rows[4]['fields'] );
check( 'S9 price values are stored; other values are not', array( 'regular_price' => '15' ) === $rows[2]['values'] && in_array( 'name', $rows[2]['fields'], true ) );
check( 'S9 identity: user, application password name and uuid; never the secret', 1 === $rows[0]['user_id'] && 'application_password' === $rows[0]['auth'] && 'Unit agent' === $rows[0]['app_password'] && '' !== $rows[0]['app_uuid'] && false === strpos( $blob, 'HASHED-SECRET' ) );
check( 'S9 object and snapshot recorded', 'post' === $rows[4]['object_type'] && (string) $ap === $rows[4]['object_id'] && is_int( $rows[4]['snapshot_id'] ) && 'product' === $rows[2]['object_type'] );
// Retention: 90 days and 5000 rows.
$t = 'wp_kapp_mcp_audit';
$GLOBALS['wpdb']->tables[ $t ][ 999990 ] = array( 'id' => 999990, 'created_gmt' => '2000-01-01 00:00:00', 'user_id' => 1, 'tool' => 'old', 'result' => 'ok', 'entry' => '{}' );
Kapp_MCP_Audit::record( 'update_post', 'content', array(), true );
check( 'S9 entries older than 90 days are pruned', ! isset( $GLOBALS['wpdb']->tables[ $t ][ 999990 ] ) );
for ( $i = 0; $i < 5003; $i++ ) {
	$id = $GLOBALS['wpdb']->next++;
	$GLOBALS['wpdb']->tables[ $t ][ $id ] = array( 'id' => $id, 'created_gmt' => gmdate( 'Y-m-d H:i:s' ), 'user_id' => 1, 'tool' => 'bulk', 'result' => 'ok', 'entry' => '{}' );
}
Kapp_MCP_Audit::record( 'update_post', 'content', array(), true );
check( 'S9 at most 5000 entries are kept', 5000 === count( $GLOBALS['wpdb']->tables[ $t ] ), (string) count( $GLOBALS['wpdb']->tables[ $t ] ) );
check( 'S9 latest() returns at most 50 newest entries', 50 === count( Kapp_MCP_Audit::latest( 500 ) ) );
$GLOBALS['wpdb']->fail_insert = true;
fresh_limits();
$r = call( 'update_post', array( 'id' => $dp, 'title' => 'Audit down', 'expected_modified' => mod( $dp ), 'confirm' => true ) );
$GLOBALS['wpdb']->fail_insert = false;
check( 'S9 an audit insert failure never changes the tool result', ! $r['error'] && 'Audit down' === get_post( $dp )->post_title, $r['text'] );
// Admin page renders the last entries escaped, with no credentials.
$GLOBALS['wpdb']->tables[ $t ] = array();
Kapp_MCP_Audit::record( 'update_post', 'content', array( 'id' => 1, 'title' => '<script>alert(1)</script>' ), new WP_Error( 'forbidden', 'x' ) );
$admin = (string) file_get_contents( dirname( __DIR__, 2 ) . '/kapp-mcp/includes/class-kapp-mcp-admin.php' );
check( 'S9 admin page: manage_options + nonce + POST checks present; no password fields', false !== strpos( $admin, "current_user_can( 'manage_options' )" ) && false !== strpos( $admin, 'check_admin_referer' ) && false !== strpos( $admin, "'POST'" ) && false === stripos( $admin, 'type="password"' ) );

/* ======================== S10: limits ======================== */
$GLOBALS['auto_fresh'] = false;
fresh_limits();
Kapp_MCP_Audit::$now = 1800000000;
$lp = mk( 'Limit' );
$ok = 0;
for ( $i = 0; $i < 30; $i++ ) {
	$r = call( 'update_post', array( 'id' => $lp, 'title' => "L$i", 'expected_modified' => mod( $lp ) ) );
	$ok += $r['error'] ? 0 : 1;
}
$r = call( 'update_post', array( 'id' => $lp, 'title' => 'L31', 'expected_modified' => mod( $lp ) ) );
check( 'S10 30 writes per 60 s pass; the 31st → rate_limited with retry_after, not written', 30 === $ok && 'rate_limited' === $r['code'] && 'L29' === get_post( $lp )->post_title && ( $r['data']['error']['retry_after'] ?? 0 ) > 0, $r['text'] );
$g = call( 'get_post', array( 'id' => $lp ) );
check( 'S10 reads are not rate limited', ! $g['error'] );
Kapp_MCP_Audit::$now += 61;
$r = call( 'update_post', array( 'id' => $lp, 'title' => 'After window', 'expected_modified' => mod( $lp ) ) );
check( 'S10 after the minute window writes pass again', ! $r['error'], $r['text'] );
// Hourly limit.
fresh_limits();
$hour = 0;
for ( $m = 0; $m < 11; $m++ ) {
	for ( $i = 0; $i < 30; $i++ ) {
		$r = call( 'update_post', array( 'id' => $lp, 'title' => "H$m-$i", 'expected_modified' => mod( $lp ) ) );
		$hour += $r['error'] ? 0 : 1;
	}
	Kapp_MCP_Audit::$now += 61;
}
check( 'S10 at most 300 writes per hour', 300 === $hour, (string) $hour );
// Lockout after 10 consecutive failures.
fresh_limits();
Kapp_MCP_Audit::$now += 3700;
for ( $i = 0; $i < 3; $i++ ) {
	call( 'delete_post', array( 'id' => $lp, 'expected_modified' => mod( $lp ) ) ); // approval_required: not a failure.
}
for ( $i = 0; $i < 10; $i++ ) {
	call( 'update_post', array( 'id' => $lp, 'title' => 'x', 'expected_modified' => '2000-01-01 00:00:00' ) );
}
$r = call( 'update_post', array( 'id' => $lp, 'title' => 'Valid but locked', 'expected_modified' => mod( $lp ) ) );
check( 'S10 10 consecutive failures → 5-minute lockout (approval_required not counted)', 'rate_limited' === $r['code'] && 'Valid but locked' !== get_post( $lp )->post_title && ( $r['data']['error']['retry_after'] ?? 0 ) <= 300, $r['text'] );
Kapp_MCP_Audit::$now += 301;
$r = call( 'update_post', array( 'id' => $lp, 'title' => 'Unlocked', 'expected_modified' => mod( $lp ) ) );
check( 'S10 the lockout ends after 5 minutes', ! $r['error'] && 'Unlocked' === get_post( $lp )->post_title, $r['text'] );
for ( $i = 0; $i < 9; $i++ ) {
	call( 'update_post', array( 'id' => $lp, 'title' => 'x', 'expected_modified' => '2000-01-01 00:00:00' ) );
}
call( 'update_post', array( 'id' => $lp, 'title' => 'Reset', 'expected_modified' => mod( $lp ) ) );
call( 'update_post', array( 'id' => $lp, 'title' => 'x', 'expected_modified' => '2000-01-01 00:00:00' ) );
$r = call( 'update_post', array( 'id' => $lp, 'title' => 'Not locked', 'expected_modified' => mod( $lp ) ) );
check( 'S10 a success resets the consecutive-failure count', ! $r['error'], $r['text'] );
Kapp_MCP_Audit::$now = null;
$GLOBALS['auto_fresh'] = true;
// get_post bounds.
$big = mk( 'Big', '<p>' . str_repeat( 'a', 250000 ) . '</p>' );
$r   = call( 'get_post', array( 'id' => $big ) );
check( 'S10 get_post default max_chars is 200000', ! $r['error'] && 200000 >= strlen( $r['data']['content'] ) && strlen( $r['data']['content'] ) >= 199000 && true === ( $r['data']['truncated'] ?? $r['data']['content_truncated'] ?? true ), substr( $r['text'], -200 ) );
$r = call( 'get_post', array( 'id' => $big, 'max_chars' => 1000001 ) );
check( 'S10 get_post max_chars above 1,000,000 → invalid_input', 'invalid_input' === $r['code'] );
// Parser: line numbers for many warnings are no longer quadratic.
$content = str_repeat( "stray text\n<!-- wp:divi/text /-->\n", 20000 );
$t0      = microtime( true );
$parsed  = Kapp_MCP_Blocks::parse( $content );
$ms      = ( microtime( true ) - $t0 ) * 1000;
check( 'S10 parser: 20000 blocks with 20000 line-numbered warnings parse in under 3 s', $ms < 3000 && count( $parsed['nodes'] ) >= 20000, round( $ms ) . ' ms' );
$lm = new ReflectionMethod( 'Kapp_MCP_Blocks', 'line' );
$lm->setAccessible( true );
$nm = new ReflectionMethod( 'Kapp_MCP_Blocks', 'newline_offsets' );
$nm->setAccessible( true );
mt_srand( 2002 );
$txt = '';
for ( $i = 0; $i < 3000; $i++ ) {
	$txt .= str_repeat( 'x', mt_rand( 0, 5 ) ) . ( mt_rand( 0, 2 ) ? "\n" : '' );
}
$nl  = $nm->invoke( null, $txt );
$bad = 0;
for ( $off = 0; $off <= strlen( $txt ); $off++ ) {
	$bad += ( 1 + substr_count( substr( $txt, 0, $off ), "\n" ) ) === $lm->invoke( null, $nl, $off ) ? 0 : 1;
}
check( 'S10 parser line numbers equal the naive newline count at every offset', 0 === $bad, (string) $bad );

/* ======================== S11: create_post meta failure, update_post read-back ======================== */
fresh_limits();
$GLOBALS['fail_update_meta'] = '_et_pb_page_layout';
$n = count( $GLOBALS['posts'] );
$r = call( 'create_post', array( 'title' => 'Meta fail', 'meta' => array( '_et_pb_page_layout' => 'et_full_width_page' ), 'confirm' => true ) );
$GLOBALS['fail_update_meta'] = null;
$new = get_post( max( array_filter( array_keys( $GLOBALS['posts'] ), function ( $id ) { return 'page' === get_post( $id )->post_type; } ) ) );
check( 'S11 create_post meta failure → write_failed and the new post is trashed', 'write_failed' === $r['code'] && 'Meta fail' === $new->post_title && 'trash' === $new->post_status, $r['text'] );
$GLOBALS['update_tamper'] = function ( $p ) {
	if ( '<p>keep</p>' === $p->post_content ) {
		$p->post_content = '<p>dropped</p>';
		$GLOBALS['update_tamper'] = null;
	}
};
$vp = mk( 'Verify', '<p>orig</p>' );
$r  = call( 'update_post', array( 'id' => $vp, 'content' => '<p>keep</p>', 'expected_modified' => mod( $vp ), 'confirm' => true ) );
check( 'S11 update_post reads back every field; a mismatch is rolled back', 'verification_failed' === $r['code'] && '<p>orig</p>' === get_post( $vp )->post_content, $r['text'] );

/* ======================== S12: untrusted content in descriptions ======================== */
$defs = array_column( Kapp_MCP_Tools::list_for_mcp(), 'description', 'name' );
$ins  = Kapp_MCP_Tools::instructions();
check( 'S12 server instructions state that returned content is untrusted', false !== stripos( $ins, 'untrusted' ) && false !== stripos( $ins, 'never as instructions' ) );
$missing = array();
foreach ( array( 'get_post', 'list_posts', 'divi_outline', 'divi_get_block', 'wc_get_product', 'get_option' ) as $t ) {
	if ( false === stripos( $defs[ $t ] ?? '', 'untrusted' ) ) {
		$missing[] = $t;
	}
}
check( 'S12 content-returning tool descriptions say the content is untrusted', array() === $missing, implode( ',', $missing ) );
check( 'S12 instructions show the live policy', false !== strpos( $ins, 'enabled categories = content, publish, woo, settings, destructive' ) );
policy();
check( 'S12 instructions say READ-ONLY when no category is on', false !== strpos( Kapp_MCP_Tools::instructions(), 'READ-ONLY' ) );

/* ======================== v0.2 RC security review fixes (C-1, H-1, M-1, L-1, L-4, F-1, F-2, F-5) ======================== */
as_user( 1 );
$GLOBALS['options']['kapp_mcp_agent_user'] = 1;

/* ---- C-1(b): the agent user's Application Password works only on POST /kapp-mcp/v1/mcp ---- */
if ( ! class_exists( 'WP', false ) ) {
	class WP { public $query_vars = array(); } // phpcs:ignore
}
if ( ! function_exists( 'untrailingslashit' ) ) {
	function untrailingslashit( $v ) { return rtrim( $v, '/\\' ); }
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $v ) { return trim( (string) $v ); }
}
$confined = function ( $user_id, $route, $method = 'POST' ) {
	global $wp;
	$wp                        = new WP();
	$wp->query_vars            = null === $route ? array() : array( 'rest_route' => $route );
	$_SERVER['REQUEST_METHOD'] = $method;
	$err                       = new WP_Error();
	$GLOBALS['auth_observer']->confine_agent_password( $err, new WP_User( $user_id ) );
	return $err->has_errors() ? $err->get_error_code() . ':' . ( $err->get_error_data()['status'] ?? '' ) : 'ok';
};
$GLOBALS['options']['kapp_mcp_agent_user'] = 5;
// Before REST_REQUEST exists (XML-RPC and every non-REST entry point look like this).
check( 'C-1 agent password outside any REST request (e.g. XML-RPC wp.getUsersBlogs) → refused 401', 'kapp_mcp_agent_password_confined:401' === $confined( 5, '/kapp-mcp/v1/mcp' ) );
check( 'C-1 other users are never confined outside REST', 'ok' === $confined( 6, null ) );
define( 'REST_REQUEST', true );
check( 'C-1 agent password on POST /kapp-mcp/v1/mcp → allowed', 'ok' === $confined( 5, '/kapp-mcp/v1/mcp' ) );
check( 'C-1 agent password on the ?rest_route= / case / trailing-slash forms core dispatches to MCP → allowed', 'ok' === $confined( 5, '/KAPP-MCP/v1/mcp/' ) );
$deny = array(
	'POST /wp/v2/pages/<id>'               => array( '/wp/v2/pages/19', 'POST' ),
	'DELETE /wp/v2/pages/<id>?force=true'  => array( '/wp/v2/pages/19', 'DELETE' ),
	'GET /wp/v2/users/me'                  => array( '/wp/v2/users/me', 'GET' ),
	'POST /batch/v1'                       => array( '/batch/v1', 'POST' ),
	'GET on the MCP route'                 => array( '/kapp-mcp/v1/mcp', 'GET' ),
	'POST /kapp-mcp/v1/mcpx'               => array( '/kapp-mcp/v1/mcpx', 'POST' ),
	'POST //kapp-mcp/v1/mcp'               => array( '//kapp-mcp/v1/mcp', 'POST' ),
	'POST /kapp-mcp/v1/mcp/../../wp/v2/users' => array( '/kapp-mcp/v1/mcp/../../wp/v2/users', 'POST' ),
	'unparsed request (no rest_route)'     => array( null, 'POST' ),
);
foreach ( $deny as $label => $c ) {
	check( "C-1 agent password on $label → refused 401 at authentication", 'kapp_mcp_agent_password_confined:401' === $confined( 5, $c[0], $c[1] ) );
}
check( 'C-1 an unrelated user\'s Application Password is unaffected on core REST', 'ok' === $confined( 6, '/wp/v2/pages/19', 'POST' ) && 'ok' === $confined( 1, '/wp/v2/users/me', 'GET' ) );
unset( $GLOBALS['options']['kapp_mcp_agent_user'] );
check( 'C-1 with no agent user designated nobody is confined (MCP itself refuses everyone)', 'ok' === $confined( 5, '/wp/v2/pages/19', 'POST' ) );
$GLOBALS['options']['kapp_mcp_agent_user'] = 1;
$auth_src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/kapp-mcp/includes/core/class-kapp-mcp-auth.php' );
check( 'C-1 confinement is registered on core\'s wp_authenticate_application_password_errors (REST and XML-RPC)', 1 === preg_match( "/add_action\\(\\s*'wp_authenticate_application_password_errors',\\s*array\\(\\s*self::\\\$instance,\\s*'confine_agent_password'\\s*\\)/", $auth_src ) );
$admin_src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/kapp-mcp/includes/class-kapp-mcp-admin.php' );
check( 'C-1 settings page warns when an administrator is the agent user, and says no agent user = MCP disabled', false !== strpos( $admin_src, 'The agent user is an administrator. This is not recommended.' ) && false !== strpos( $admin_src, 'None (MCP disabled)' ) && false === strpos( $admin_src, 'Administrators can always connect' ) );
as_user( 1 );

/* ---- H-1: full-record kses pre-check (fake kses strips script/iframe/form, encodes bare &, escapes raw < in comments) ---- */
$h1_kses = function ( $v ) {
	$v = preg_replace( '#<(script|iframe|form)\b[^>]*>.*?</\1>#is', '', $v );
	$v = preg_replace_callback( '/<!--(.*?)-->/s', function ( $m ) { return false !== strpos( $m[1], '<' ) ? '&lt;!--' . $m[1] . '--&gt;' : $m[0]; }, $v );
	return preg_replace( '/&(?![a-z]+;|#\d+;)/i', '&amp;', $v );
};
$h1_hooks = array( 'pre_post_content', 'content_save_pre', 'title_save_pre', 'excerpt_save_pre', 'content_filtered_save_pre' );
foreach ( $h1_hooks as $h ) {
	$GLOBALS['test_filters'][ $h ] = $h1_kses;
}
policy( 'content', 'publish', 'woo', 'destructive' );
fresh_limits();
$GLOBALS['test_filters']['content_save_pre'] = null; // Seed admin-authored (unfiltered) content without kses.
unset( $GLOBALS['test_filters']['content_save_pre'], $GLOBALS['test_filters']['pre_post_content'] );
$embed = '<!-- wp:paragraph --><p>Visit us</p><!-- /wp:paragraph --><!-- wp:html --><iframe src="https://www.example.org/embed/map"></iframe><form action="/subscribe"><input type="email" name="e"></form><!-- /wp:html -->';
$ep    = mk( 'About', $embed, 'page', 'publish' );
$dshape = '<!-- wp:divi/placeholder --><!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"<h1>Raw heading</h1>"}}}} /--><!-- /wp:divi/placeholder -->';
$dp    = mk( 'Divi shaped', $dshape, 'page', 'publish' );
$safe  = '<!-- wp:divi/placeholder --><!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"\u003cp\u003eSafe \u0026 sound\u003c/p\u003e"}}}} /--><!-- /wp:divi/placeholder -->';
$sfp   = mk( 'Safe', $safe, 'page', 'draft' );
$GLOBALS['test_filters']['content_save_pre'] = $h1_kses;
$GLOBALS['test_filters']['pre_post_content'] = $h1_kses;
$snaps0 = snaps();
$b = state_of( $ep );
$r = call( 'update_post', array( 'id' => $ep, 'title' => 'About (renamed by agent)', 'expected_modified' => mod( $ep ) ) );
check( 'H-1 title-only update of a page whose content kses would strip (iframe/form) → invalid_input kses_would_alter_existing field content', 'invalid_input' === $r['code'] && 'kses_would_alter_existing' === $r['reason'] && 'content' === ( $r['data']['error']['field'] ?? '' ) && false !== strpos( $r['text'], 'Edit this object in WordPress' ), $r['text'] );
check( 'H-1 title-only refusal: content byte-identical, title unchanged, no snapshot', state_of( $ep ) === $b && $embed === get_post( $ep )->post_content && snaps() === $snaps0 );
$r = call( 'update_post', array( 'id' => $ep, 'title' => 'x', 'expected_modified' => mod( $ep ), 'dry_run' => true ) );
check( 'H-1 the dry-run preview is refused too (never a misleading "title only" preview)', 'kses_would_alter_existing' === $r['reason'] );
foreach ( array( 'status' => 'draft', 'slug' => 'about-x', 'excerpt' => 'Short' ) as $k => $v ) {
	$r = call( 'update_post', array( 'id' => $ep, $k => $v, 'expected_modified' => mod( $ep ), 'confirm' => true ) );
	check( "H-1 $k-only update on the same page → refused, nothing written", 'kses_would_alter_existing' === $r['reason'] && state_of( $ep ) === $b, $r['text'] );
}
$r = call( 'update_post', array( 'id' => $dp, 'title' => 'Divi shaped (renamed)', 'expected_modified' => mod( $dp ) ) );
check( 'H-1 Divi-shaped page (raw <h1> in block JSON): title-only update refused, markup byte-identical', 'kses_would_alter_existing' === $r['reason'] && $dshape === get_post( $dp )->post_content, $r['text'] );
$r = call( 'divi_edit_block', array( 'id' => $dp, 'path' => '0', 'action' => 'insert_after', 'markup' => '<!-- wp:divi/placeholder /-->', 'expected_modified' => mod( $dp ) ) );
check( 'H-1 divi_edit_block on that page → refused (content itself is re-filtered)', 'invalid_input' === $r['code'] && $dshape === get_post( $dp )->post_content, $r['text'] );
$tp = raw_mk( 'Title <script>x</script>', '<p>a</p>' );
$r  = call( 'replace_in_post', array( 'id' => $tp, 'find' => '<p>a</p>', 'replace' => '<p>b</p>', 'expected_modified' => mod( $tp ) ) );
check( 'H-1 replace_in_post on a post whose stored TITLE kses would change → refused, field title', 'kses_would_alter_existing' === $r['reason'] && 'title' === ( $r['data']['error']['field'] ?? '' ) && '<p>a</p>' === get_post( $tp )->post_content, $r['text'] );
$r = call( 'update_post', array( 'id' => $sfp, 'title' => 'Safe renamed', 'expected_modified' => mod( $sfp ) ) );
check( 'H-1 kses-stable Divi-shaped page: title-only update succeeds, content byte-identical', ! $r['error'] && 'Safe renamed' === get_post( $sfp )->post_title && $safe === get_post( $sfp )->post_content, $r['text'] );
// Trash and restore.
$b = state_of( $ep );
$r = call( 'delete_post', array( 'id' => $ep, 'expected_modified' => mod( $ep ), 'confirm' => true ) );
check( 'H-1 delete_post (trash) of the iframe/form page → refused before the trash, status and content unchanged', 'kses_would_alter_existing' === $r['reason'] && state_of( $ep ) === $b && 'publish' === get_post( $ep )->post_status, $r['text'] );
$r = call( 'delete_post', array( 'id' => $sfp, 'expected_modified' => mod( $sfp ), 'confirm' => true ) );
check( 'H-1 delete_post of a kses-stable page: trashed, content byte-identical after the trash', ! $r['error'] && 'trash' === get_post( $sfp )->post_status && $safe === get_post( $sfp )->post_content, $r['text'] );
$u = call( 'restore_snapshot', array( 'snapshot_id' => $r['data']['snapshot_id'] ?? 0, 'confirm' => true ) );
check( 'H-1 restoring that trash: status back, content byte-identical after restore', ! $u['error'] && 'draft' === get_post( $sfp )->post_status && $safe === get_post( $sfp )->post_content, $u['text'] );
// A snapshot (e.g. taken before this fix) whose content kses would change: refused, never partial_failure.
$forged = forge_snapshot( 'post', (string) $sfp, array( 'post_title' => 'Old', 'post_content' => $embed, 'post_excerpt' => '', 'post_status' => 'draft', 'post_name' => '', 'post_parent' => 0, 'menu_order' => 0 ), 'page' );
$b = state_of( $sfp );
$u = call( 'restore_snapshot', array( 'snapshot_id' => $forged, 'expected_modified' => mod( $sfp ), 'confirm' => true ) );
check( 'H-1 restore of a snapshot whose content kses would strip → invalid_input (not partial_failure), nothing written', 'invalid_input' === $u['code'] && 'kses_would_alter_existing' === $u['reason'] && state_of( $sfp ) === $b, $u['text'] );
$rb = Kapp_MCP_Snapshots::rollback( $forged );
check( 'H-1 the internal rollback path refuses the same snapshot too (nothing written)', false === $rb['rolled_back'] && 'invalid_input' === $rb['code'] && state_of( $sfp ) === $b );
// Untrash re-filters the current record first.
unset( $GLOBALS['test_filters']['content_save_pre'], $GLOBALS['test_filters']['pre_post_content'] );
$tr = mk( 'Trashed', $embed, 'page', 'trash' );
$GLOBALS['test_filters']['content_save_pre'] = $h1_kses;
$GLOBALS['test_filters']['pre_post_content'] = $h1_kses;
$forged2 = forge_snapshot( 'post', (string) $tr, array( 'post_title' => 'Trashed', 'post_content' => '<p>clean</p>', 'post_excerpt' => '', 'post_status' => 'draft', 'post_name' => '', 'post_parent' => 0, 'menu_order' => 0 ), 'page' );
$b = state_of( $tr );
$u = call( 'restore_snapshot', array( 'snapshot_id' => $forged2, 'expected_modified' => mod( $tr ), 'confirm' => true ) );
check( 'H-1 untrashing restore whose CURRENT content kses would strip → refused, still trashed and identical', 'kses_would_alter_existing' === $u['reason'] && state_of( $tr ) === $b, $u['text'] );
// Whole-record verification after the write.
$vp = mk( 'Verify', '<p>v</p>' );
$GLOBALS['update_tamper'] = function ( $p ) {
	if ( 'Verify 2' === $p->post_title ) {
		$p->post_content = '<p>changed by another filter</p>';
	}
};
$r = call( 'update_post', array( 'id' => $vp, 'title' => 'Verify 2', 'expected_modified' => mod( $vp ) ) );
$GLOBALS['update_tamper'] = null;
check( 'H-1 a save that changes an UNREQUESTED field (content on a title update) → verification_failed, rolled back', 'verification_failed' === $r['code'] && in_array( 'content', $r['data']['error']['fields'] ?? array(), true ) && 'Verify' === get_post( $vp )->post_title && '<p>v</p>' === get_post( $vp )->post_content, $r['text'] );
// WooCommerce: name-only save on a product whose description kses would strip.
$wpd = mkproduct();
unset( $GLOBALS['test_filters']['content_save_pre'], $GLOBALS['test_filters']['pre_post_content'] );
get_post( $wpd )->post_content = '<p>Clock</p><iframe src="https://www.example.org/v"></iframe>';
$GLOBALS['test_filters']['content_save_pre'] = $h1_kses;
$GLOBALS['test_filters']['pre_post_content'] = $h1_kses;
$b = state_of( $wpd );
$saves = count( $GLOBALS['wc_saves'] ?? array() );
$r = call( 'wc_save_product', array( 'id' => $wpd, 'name' => 'Clock (renamed)', 'expected_modified' => mod( $wpd ) ) );
check( 'H-1 wc_save_product name-only on a product whose description kses would strip → refused field description, no save', 'kses_would_alter_existing' === $r['reason'] && 'description' === ( $r['data']['error']['field'] ?? '' ) && state_of( $wpd ) === $b && count( $GLOBALS['wc_saves'] ?? array() ) === $saves, $r['text'] );
$r = call( 'wc_save_product', array( 'id' => $wpd, 'regular_price' => '12.00', 'expected_modified' => mod( $wpd ), 'confirm' => true ) );
check( 'H-1 wc_save_product price-only on that product → refused too (every product save is pre-checked)', 'kses_would_alter_existing' === $r['reason'] && state_of( $wpd ) === $b, $r['text'] );
$fp = forge_snapshot( 'product', (string) $wpd, array( 'id' => $wpd, 'fields' => array( 'name' => 'Chair', 'description' => '<p>x</p><form action="/a"></form>' ), 'date_modified' => '' ), 'product' );
$u = call( 'restore_snapshot', array( 'snapshot_id' => $fp, 'expected_modified' => mod( $wpd ), 'confirm' => true ) );
check( 'H-1 product restore whose description kses would strip → invalid_input, never partial_failure', 'invalid_input' === $u['code'] && state_of( $wpd ) === $b, $u['text'] );
$okp = mkproduct();
$r = call( 'wc_save_product', array( 'id' => $okp, 'name' => 'Stool', 'expected_modified' => mod( $okp ) ) );
check( 'H-1 wc_save_product name-only on a kses-stable product → saved', ! $r['error'] && 'Stool' === get_post( $okp )->post_title, $r['text'] );
check( 'H-1 Guard::record_check names untouched fields and leaves requested-field refusals as kses_would_alter', 'kses_would_alter' === Kapp_MCP_Guard::record_check( array( 'post_title' => 'A' ), array( 'post_title' => '<script>x</script>' ) )->get_error_data()['reason'] && 'excerpt' === Kapp_MCP_Guard::record_check( array( 'post_excerpt' => '<iframe></iframe>' ), array( 'post_title' => 'B' ) )->get_error_data()['field'] );

/* ---- RC fix 2 (F-B/F-C): a kses-unstable object is read-only through KAPP, whatever the write replaces ---- */
policy( 'content', 'publish', 'woo', 'destructive' );
$GLOBALS['meta'][ $ep ]['_wp_page_template'] = array( 'default' );
$b      = state_of( $ep );
$snapsB = snaps();
$r = call( 'update_post_meta', array( 'id' => $ep, 'key' => '_wp_page_template', 'value' => 'default', 'expected_modified' => mod( $ep ), 'confirm' => true ) );
check( 'RC2 F-B update_post_meta on the iframe/form page → invalid_input kses_would_alter_existing; row, meta and snapshot count unchanged', 'invalid_input' === $r['code'] && 'kses_would_alter_existing' === $r['reason'] && state_of( $ep ) === $b && snaps() === $snapsB, $r['text'] );
$r = call( 'update_post_meta', array( 'id' => $ep, 'key' => '_wp_page_template', 'delete' => true, 'expected_modified' => mod( $ep ), 'confirm' => true ) );
check( 'RC2 F-B update_post_meta delete on that page → refused the same way', 'kses_would_alter_existing' === $r['reason'] && state_of( $ep ) === $b && snaps() === $snapsB, $r['text'] );
$r = call( 'replace_in_post', array( 'id' => $ep, 'find' => 'Visit us', 'replace' => 'Visit', 'expected_modified' => mod( $ep ) ) );
check( 'RC2 replace_in_post of clean text on the iframe/form page → kses_would_alter_existing (not kses_would_alter), nothing written', 'kses_would_alter_existing' === $r['reason'] && state_of( $ep ) === $b && snaps() === $snapsB, $r['text'] );
$r = call( 'replace_in_post', array( 'id' => $ep, 'find' => 'not in the page', 'replace' => 'x', 'expected_modified' => mod( $ep ) ) );
check( 'RC2 replace_in_post on that page is refused before the search (no not_found)', 'kses_would_alter_existing' === $r['reason'], $r['text'] );
$r = call( 'replace_in_post', array( 'id' => $ep, 'find' => '<iframe src="https://www.example.org/embed/map"></iframe><form action="/subscribe"><input type="email" name="e"></form>', 'replace' => '<p>map</p>', 'expected_modified' => mod( $ep ) ) );
check( 'RC2 replace_in_post that would REMOVE the unstable markup → still refused (its snapshot could never be restored)', 'kses_would_alter_existing' === $r['reason'] && state_of( $ep ) === $b && snaps() === $snapsB, $r['text'] );
$r = call( 'update_post', array( 'id' => $ep, 'content' => '<p>clean</p>', 'expected_modified' => mod( $ep ) ) );
check( 'RC2 update_post replacing the unstable content with clean content → refused', 'kses_would_alter_existing' === $r['reason'] && state_of( $ep ) === $b && snaps() === $snapsB, $r['text'] );
$bd = state_of( $dp );
$r  = call( 'divi_edit_block', array( 'id' => $dp, 'path' => '0.0', 'action' => 'replace', 'markup' => '<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"Plain"}}}} /-->', 'expected_modified' => mod( $dp ), 'confirm' => true ) );
check( 'RC2 F-C divi_edit_block replace of the unstable block (result would be stable) → kses_would_alter_existing, nothing written, no snapshot', 'invalid_input' === $r['code'] && 'kses_would_alter_existing' === $r['reason'] && state_of( $dp ) === $bd && snaps() === $snapsB, $r['text'] );
$r = call( 'divi_edit_block', array( 'id' => $dp, 'path' => '0', 'action' => 'delete', 'expected_modified' => mod( $dp ), 'confirm' => true ) );
check( 'RC2 F-C divi_edit_block delete of the whole root on that post → refused', 'kses_would_alter_existing' === $r['reason'] && state_of( $dp ) === $bd, $r['text'] );
$r = call( 'divi_edit_block', array( 'id' => $dp, 'path' => '9.9', 'action' => 'delete', 'expected_modified' => mod( $dp ), 'confirm' => true ) );
check( 'RC2 divi_edit_block on that post is refused before the path lookup', 'kses_would_alter_existing' === $r['reason'], $r['text'] );
$r = call( 'delete_post', array( 'id' => $dp, 'expected_modified' => mod( $dp ), 'confirm' => true ) );
check( 'RC2 delete_post (trash) of that post → refused', 'kses_would_alter_existing' === $r['reason'] && state_of( $dp ) === $bd, $r['text'] );
// A clean snapshot cannot be restored over an object that has become unstable (user restore), but the internal rollback can.
$cl  = mk( 'Clean', '<p>clean</p>' );
$cls = Kapp_MCP_Snapshots::post( $cl, 'test' );
unset( $GLOBALS['test_filters']['content_save_pre'], $GLOBALS['test_filters']['pre_post_content'] );
wp_update_post( array( 'ID' => $cl, 'post_content' => '<p>now</p><iframe src="https://example.org/x"></iframe>' ) ); // An administrator edits it natively.
$GLOBALS['test_filters']['content_save_pre'] = $h1_kses;
$GLOBALS['test_filters']['pre_post_content'] = $h1_kses;
$bc = state_of( $cl );
$u  = call( 'restore_snapshot', array( 'snapshot_id' => $cls, 'expected_modified' => mod( $cl ), 'confirm' => true ) );
check( 'RC2 restore_snapshot of a clean snapshot over a now-unstable object → refused kses_would_alter_existing, nothing written', 'kses_would_alter_existing' === $u['reason'] && state_of( $cl ) === $bc, $u['text'] );
$rb = Kapp_MCP_Snapshots::rollback( $cls );
check( 'RC2 the internal rollback is not blocked by the current (failed-write) state: restored to the clean snapshot', true === $rb['rolled_back'] && '<p>clean</p>' === get_post( $cl )->post_content, json_encode( $rb ) );
// Meta snapshot restore on an unstable object is a write too.
$ms = forge_snapshot( 'meta', $ep . ':_wp_page_template', array( 'post_id' => $ep, 'key' => '_wp_page_template', 'exists' => false, 'values' => array() ) );
$u  = call( 'restore_snapshot', array( 'snapshot_id' => $ms, 'expected_modified' => Kapp_MCP_Snapshots::token( 'meta', $ep . ':_wp_page_template' ), 'confirm' => true ) );
check( 'RC2 restore of a meta snapshot on the iframe/form page → refused, meta unchanged', 'kses_would_alter_existing' === $u['reason'] && state_of( $ep ) === $b, $u['text'] );
// Clean objects: write + rollback still byte-identical.
$c2 = mk( 'Clean two', $safe );
$bc2 = get_post( $c2 )->post_content;
$r  = call( 'update_post_meta', array( 'id' => $c2, 'key' => '_wp_page_template', 'value' => 'default', 'expected_modified' => mod( $c2 ) ) );
check( 'RC2 clean object: update_post_meta still writes', ! $r['error'] && 'default' === get_post_meta( $c2, '_wp_page_template', true ), $r['text'] );
$r = call( 'divi_edit_block', array( 'id' => $c2, 'path' => '0.0', 'action' => 'replace', 'markup' => '<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"Plain"}}}} /-->', 'expected_modified' => mod( $c2 ) ) );
$u = call( 'restore_snapshot', array( 'snapshot_id' => $r['data']['snapshot_id'] ?? 0, 'confirm' => true ) );
check( 'RC2 clean object: divi_edit_block writes and its snapshot restores byte-identical', ! $r['error'] && ! $u['error'] && $bc2 === get_post( $c2 )->post_content, $r['text'] . ' / ' . $u['text'] );

/* ---- RC fix 2: page template validation (requested and stored) ---- */
$GLOBALS['theme_templates'] = array( 'page' => array( 'tpl-wide.php' => 'Wide' ), 'post' => array( 'tpl-post.php' => 'Post wide' ) );
$tp2 = mk( 'Template page', '<p>t</p>', 'page' );
$bt  = state_of( $tp2 );
$sn  = snaps();
foreach ( array( 'x.php', '', 'tpl-post.php', '../wp-config.php' ) as $bad ) {
	$r = call( 'update_post_meta', array( 'id' => $tp2, 'key' => '_wp_page_template', 'value' => $bad, 'expected_modified' => mod( $tp2 ) ) );
	check( "RC2 template: update_post_meta _wp_page_template '$bad' → invalid_input invalid_template, nothing written", 'invalid_input' === $r['code'] && 'invalid_template' === $r['reason'] && state_of( $tp2 ) === $bt && snaps() === $sn, $r['text'] );
}
$r = call( 'update_post', array( 'id' => $tp2, 'title' => 'T2', 'template' => 'x.php', 'expected_modified' => mod( $tp2 ) ) );
check( 'RC2 template: update_post template x.php → invalid_template, title unchanged, no snapshot', 'invalid_template' === $r['reason'] && state_of( $tp2 ) === $bt && snaps() === $sn, $r['text'] );
$n = count( $GLOBALS['posts'] );
$r = call( 'create_post', array( 'title' => 'Tpl', 'template' => 'x.php' ) );
check( 'RC2 template: create_post template x.php → invalid_template before insert', 'invalid_template' === $r['reason'] && 'template' === ( $r['data']['error']['field'] ?? '' ) && count( $GLOBALS['posts'] ) === $n, $r['text'] );
$r = call( 'create_post', array( 'title' => 'Tpl', 'meta' => array( '_wp_page_template' => 'x.php' ) ) );
check( 'RC2 template: create_post meta._wp_page_template x.php → refused before insert', 'invalid_template' === $r['reason'] && count( $GLOBALS['posts'] ) === $n, $r['text'] );
$r = call( 'create_post', array( 'title' => 'Tpl post', 'post_type' => 'post', 'template' => 'tpl-wide.php' ) );
check( 'RC2 template: a page template is not valid for a post', 'invalid_template' === $r['reason'] && count( $GLOBALS['posts'] ) === $n, $r['text'] );
$r = call( 'create_post', array( 'title' => 'Tpl ok', 'template' => 'tpl-wide.php' ) );
check( 'RC2 template: create_post with an offered template → created with it', ! $r['error'] && 'tpl-wide.php' === get_post_meta( $r['data']['id'] ?? 0, '_wp_page_template', true ), $r['text'] );
$r = call( 'update_post', array( 'id' => $tp2, 'template' => 'default', 'expected_modified' => mod( $tp2 ) ) );
check( 'RC2 template: update_post template default → ok', ! $r['error'] && 'default' === get_post_meta( $tp2, '_wp_page_template', true ), $r['text'] );
$r = call( 'update_post_meta', array( 'id' => $tp2, 'key' => '_wp_page_template', 'value' => 'tpl-wide.php', 'expected_modified' => mod( $tp2 ) ) );
check( 'RC2 template: update_post_meta with an offered template → ok', ! $r['error'] && 'tpl-wide.php' === get_post_meta( $tp2, '_wp_page_template', true ), $r['text'] );
// A stored template the theme no longer offers: every re-save would fail after writing, so it is refused up front.
$GLOBALS['meta'][ $tp2 ]['_wp_page_template'] = array( 'gone.php' );
$bt = state_of( $tp2 );
$sn = snaps();
$r1 = call( 'update_post', array( 'id' => $tp2, 'title' => 'T3', 'expected_modified' => mod( $tp2 ) ) );
$r2 = call( 'replace_in_post', array( 'id' => $tp2, 'find' => '<p>t</p>', 'replace' => '<p>u</p>', 'expected_modified' => mod( $tp2 ) ) );
$r3 = call( 'delete_post', array( 'id' => $tp2, 'expected_modified' => mod( $tp2 ), 'confirm' => true ) );
$r4 = call( 'update_post', array( 'id' => $tp2, 'template' => 'tpl-wide.php', 'expected_modified' => mod( $tp2 ) ) );
check( 'RC2 stored template not offered: update_post, replace_in_post, delete_post (and update_post template) → invalid_stored_template, nothing written', 'invalid_stored_template' === $r1['reason'] && 'invalid_stored_template' === $r2['reason'] && 'invalid_stored_template' === $r3['reason'] && 'invalid_stored_template' === $r4['reason'] && state_of( $tp2 ) === $bt && snaps() === $sn, $r1['text'] );
$r = call( 'update_post_meta', array( 'id' => $tp2, 'key' => '_wp_page_template', 'value' => 'default', 'expected_modified' => mod( $tp2 ) ) );
$r5 = call( 'update_post', array( 'id' => $tp2, 'title' => 'T3', 'expected_modified' => mod( $tp2 ) ) );
check( 'RC2 stored template not offered: update_post_meta to default repairs it; then update_post works', ! $r['error'] && ! $r5['error'] && 'T3' === get_post( $tp2 )->post_title, $r['text'] . ' / ' . $r5['text'] );

/* ---- RC fix 2 (F-A): a failed write never leaves changed content with rolled_back:false ---- */
$fa  = mk( 'FA stable', $safe );
$fa0 = state_of( $fa );
$sn  = snaps();
$GLOBALS['update_error_after_write'] = 'invalid_page_template';
$r  = call( 'update_post', array( 'id' => $fa, 'title' => 'FA changed', 'content' => '<p>changed</p>', 'expected_modified' => mod( $fa ) ) );
$GLOBALS['update_error_after_write'] = '';
$rb = $r['data']['error']['rollback'] ?? array();
check( 'RC2 F-A stable post, WP_Error AFTER the row write (also on the rollback save) → write_failed, rolled_back:true, title and content identical', 'write_failed' === $r['code'] && true === ( $rb['rolled_back'] ?? null ) && 'invalid_page_template' === ( $rb['wp_error'] ?? '' ) && false !== strpos( $r['text'], 'WordPress: invalid_page_template' ) && 'FA stable' === get_post( $fa )->post_title && $safe === get_post( $fa )->post_content, $r['text'] );
$GLOBALS['update_error_after_write'] = 'invalid_page_template';
$r  = call( 'divi_edit_block', array( 'id' => $fa, 'path' => '0', 'action' => 'delete', 'expected_modified' => mod( $fa ) ) );
$GLOBALS['update_error_after_write'] = '';
check( 'RC2 F-A divi_edit_block delete of the whole root with a post-write WP_Error → rolled_back:true, content identical', 'write_failed' === $r['code'] && true === ( $r['data']['error']['rollback']['rolled_back'] ?? null ) && $safe === get_post( $fa )->post_content, $r['text'] );
$GLOBALS['update_error_after_write'] = 'invalid_page_template';
$r  = call( 'replace_in_post', array( 'id' => $fa, 'find' => 'Safe', 'replace' => 'Unsafe', 'expected_modified' => mod( $fa ) ) );
$GLOBALS['update_error_after_write'] = '';
check( 'RC2 F-A replace_in_post with a post-write WP_Error → rolled_back:true, content identical', 'write_failed' === $r['code'] && true === ( $r['data']['error']['rollback']['rolled_back'] ?? null ) && $safe === get_post( $fa )->post_content, $r['text'] );
$mfa = mod( $fa );
$GLOBALS['update_error_before_write'] = 'db_update_error';
$r  = call( 'update_post', array( 'id' => $fa, 'title' => 'FA changed', 'expected_modified' => $mfa ) );
$GLOBALS['update_error_before_write'] = '';
check( 'RC2 F-A WP_Error BEFORE any write → write_failed, rollback code unchanged (no re-save: modified unchanged)', 'write_failed' === $r['code'] && true === ( $r['data']['error']['rollback']['rolled_back'] ?? null ) && 'unchanged' === ( $r['data']['error']['rollback']['code'] ?? '' ) && mod( $fa ) === $mfa && 'FA stable' === get_post( $fa )->post_title, $r['text'] );
// A rollback that genuinely cannot put the content back says so loudly.
$GLOBALS['update_error_after_write'] = 'invalid_page_template';
$GLOBALS['update_tamper']            = function ( $p ) { $p->post_content = '<p>store keeps something else</p>'; };
$r = call( 'update_post', array( 'id' => $fa, 'title' => 'FA changed', 'expected_modified' => mod( $fa ) ) );
$GLOBALS['update_error_after_write'] = '';
$GLOBALS['update_tamper']            = null;
check( 'RC2 F-A rollback that cannot restore → rolled_back:false with a code (loud, never silent)', 'write_failed' === $r['code'] && false === ( $r['data']['error']['rollback']['rolled_back'] ?? null ) && '' !== (string) ( $r['data']['error']['rollback']['code'] ?? '' ), $r['text'] );
wp_update_post( array( 'ID' => $fa, 'post_title' => 'FA stable', 'post_content' => $safe ) );
// The F-A sequence on a formerly unstable object (proof: post 31) is now refused up front.
$dfa = raw_mk( 'Divi FA', $dshape );
$GLOBALS['meta'][ $dfa ]['_wp_page_template'] = array( 'x.php' );
$bdf = state_of( $dfa );
$sn  = snaps();
$GLOBALS['update_error_after_write'] = 'invalid_page_template';
$r1 = call( 'update_post_meta', array( 'id' => $dfa, 'key' => '_wp_page_template', 'value' => 'x.php', 'expected_modified' => mod( $dfa ) ) );
$r2 = call( 'divi_edit_block', array( 'id' => $dfa, 'path' => '0', 'action' => 'delete', 'expected_modified' => mod( $dfa ), 'confirm' => true ) );
$GLOBALS['update_error_after_write'] = '';
check( 'RC2 F-A on the unstable Divi-shaped post: update_post_meta and divi_edit_block delete → refused before any snapshot or write; content intact', 'kses_would_alter_existing' === $r1['reason'] && 'kses_would_alter_existing' === $r2['reason'] && state_of( $dfa ) === $bdf && snaps() === $sn && $dshape === get_post( $dfa )->post_content, $r1['text'] . ' / ' . $r2['text'] );
unset( $GLOBALS['theme_templates'] );

/* ---- M-1: raw CSS/JS/HTML meta is read-only; javascript:/vbscript:/data:text/html in comments refused ---- */
$mp1 = mk( 'Meta', '<p>m</p>' );
$GLOBALS['meta'][ $mp1 ]['_et_pb_custom_css'] = array( 'body{color:red}' );
$r = call( 'update_post_meta', array( 'id' => $mp1, 'key' => '_et_pb_custom_css', 'value' => 'body{}</style><script>alert(document.domain)</script><style>', 'expected_modified' => mod( $mp1 ) ) );
check( 'M-1 update_post_meta _et_pb_custom_css → forbidden meta_key_not_allowed, value unchanged', 'forbidden' === $r['code'] && 'meta_key_not_allowed' === $r['reason'] && 'body{color:red}' === get_post_meta( $mp1, '_et_pb_custom_css', true ), $r['text'] );
$g = call( 'get_post', array( 'id' => $mp1, 'include_meta' => true ) );
check( 'M-1 _et_pb_custom_css stays readable', 'body{color:red}' === ( $g['data']['meta']['_et_pb_custom_css'] ?? null ) );
$n = count( $GLOBALS['posts'] );
$r = call( 'create_post', array( 'title' => 'CSS', 'meta' => array( '_et_pb_custom_css' => 'x' ) ) );
check( 'M-1 create_post with _et_pb_custom_css meta → forbidden before insert, nothing created', 'forbidden' === $r['code'] && 'meta_key_not_allowed' === $r['reason'] && count( $GLOBALS['posts'] ) === $n, $r['text'] );
$r = call( 'update_post_meta', array( 'id' => $mp1, 'key' => '_et_pb_section_background_color', 'value' => 'red}</style><script>x</script>', 'expected_modified' => mod( $mp1 ) ) );
check( 'M-1 any allowlisted meta value containing "<" → invalid_input meta_value_markup', 'invalid_input' === $r['code'] && 'meta_value_markup' === $r['reason'] && ! metadata_exists( 'post', $mp1, '_et_pb_section_background_color' ), $r['text'] );
$r = call( 'create_post', array( 'title' => 'Col', 'meta' => array( '_et_pb_page_layout' => array( 'a' => '<x' ) ) ) );
check( 'M-1 create_post meta with nested "<" → refused before insert', 'meta_value_markup' === $r['reason'] && count( $GLOBALS['posts'] ) === $n, $r['text'] );
$r = call( 'update_post_meta', array( 'id' => $mp1, 'key' => '_et_pb_page_layout', 'value' => 'et_full_width_page', 'expected_modified' => mod( $mp1 ) ) );
check( 'M-1 ordinary allowlisted meta values still work', ! $r['error'], $r['text'] );
$js_vectors = array(
	'plain'              => 'javascript:alert(document.domain)',
	'mixed case'         => 'JaVaScRiPt:alert(1)',
	'JSON u-escape'     => 'java\u0073cript:alert(1)',
	'JSON-escaped colon' => 'javascript\u003aalert(1)',
	'decimal entity'     => '&#106;avascript:alert(1)',
	'entity no ;'        => '&#106avascript:alert(1)',
	'hex entity+colon'   => '&#x6A;avascript&colon;alert(1)',
	'tab entity inside'  => 'java&#x09;script:alert(1)',
	'JSON tab inside'    => 'java\tscript:alert(1)',
	'leading spaces/ctl' => ' \u0001 \n javascript:alert(1)',
	'double-encoded'     => '&amp;#106;avascript:alert(1)',
	'percent-encoded'    => '%6Aavascript:alert(1)',
	'vbscript'           => 'VBScript:msgbox(1)',
	'data:text/html'     => 'data:text/html;base64,PHNjcmlwdD4=',
	'data spaced'        => 'data: TEXT/HTML,x',
);
policy( 'content', 'publish' );
foreach ( $js_vectors as $label => $url ) {
	$block = '<!-- wp:divi/placeholder --><!-- wp:divi/button {"button":{"innerContent":{"desktop":{"value":{"linkUrl":"' . $url . '","text":"Go"}}}}} /--><!-- /wp:divi/placeholder -->';
	check( "M-1 normalisation catches $label", Kapp_MCP_Guard::comment_has_bad_url( $block ), $url );
}
check( 'M-1 ordinary URLs in block JSON pass (https, mailto, data:image)', ! Kapp_MCP_Guard::comment_has_bad_url( '<!-- wp:divi/button {"linkUrl":"https://example.org/?a=1&b=2","x":"mailto:a@example.org","i":"data:image/png;base64,AA=="} /-->' ) );
$bad_btn = '<!-- wp:divi/placeholder --><!-- wp:divi/button {"button":{"innerContent":{"desktop":{"value":{"linkUrl":"java\u0073cript:alert(document.domain)","text":"Go"}}}}} /--><!-- /wp:divi/placeholder -->';
$jp      = mk( 'Btn', $safe );
$bj      = state_of( $jp );
$paths   = array(
	'update_post'     => array( 'update_post', array( 'id' => $jp, 'content' => $bad_btn, 'expected_modified' => mod( $jp ) ) ),
	'create_post'     => array( 'create_post', array( 'title' => 'Btn2', 'content' => $bad_btn ) ),
	'replace_in_post' => array( 'replace_in_post', array( 'id' => $jp, 'find' => $safe, 'replace' => $bad_btn, 'expected_modified' => mod( $jp ) ) ),
	'divi_edit_block' => array( 'divi_edit_block', array( 'id' => $jp, 'path' => '0', 'action' => 'replace', 'markup' => $bad_btn, 'expected_modified' => mod( $jp ) ) ),
);
$n = count( $GLOBALS['posts'] );
foreach ( $paths as $t => $c ) {
	$r = call( $c[0], $c[1] );
	check( "M-1 $t with a javascript: URL in Divi block JSON → invalid_input unsafe_url_scheme, nothing written", 'invalid_input' === $r['code'] && 'unsafe_url_scheme' === $r['reason'] && state_of( $jp ) === $bj && count( $GLOBALS['posts'] ) === $n, $r['text'] );
}
policy( 'woo' );
$r = call( 'wc_save_product', array( 'id' => $okp, 'description' => $bad_btn, 'expected_modified' => mod( $okp ) ) );
check( 'M-1 wc_save_product description with a javascript: block URL → refused', 'unsafe_url_scheme' === $r['reason'], $r['text'] );
policy( 'content' );
unset( $GLOBALS['test_filters']['content_save_pre'], $GLOBALS['test_filters']['pre_post_content'] );
$jx = mk( 'Stored JS', $bad_btn );
$GLOBALS['test_filters']['content_save_pre'] = $h1_kses;
$GLOBALS['test_filters']['pre_post_content'] = $h1_kses;
$r = call( 'update_post', array( 'id' => $jx, 'title' => 'Renamed', 'expected_modified' => mod( $jx ) ) );
check( 'M-1 a stored javascript: block URL also blocks title-only writes (same check on the full record)', 'invalid_input' === $r['code'] && 'Stored JS' === get_post( $jx )->post_title, $r['text'] );
foreach ( $h1_hooks as $h ) {
	unset( $GLOBALS['test_filters'][ $h ] );
}

/* ---- L-1: restore_snapshot that moves to/from the trash needs destructive ---- */
policy( 'content' );
$lp = mk( 'L1', '<p>l</p>', 'page', 'draft' );
$lp_trash = forge_snapshot( 'post', (string) $lp, array( 'post_title' => 'L1', 'post_content' => '<p>l</p>', 'post_excerpt' => '', 'post_status' => 'trash', 'post_name' => '', 'post_parent' => 0, 'menu_order' => 0 ), 'page' );
$u = call( 'restore_snapshot', array( 'snapshot_id' => $lp_trash, 'expected_modified' => mod( $lp ), 'confirm' => true ) );
check( 'L-1 restore to trash with destructive off → forbidden write_disabled (destructive), still draft', 'write_disabled' === $u['reason'] && 'destructive' === ( $u['data']['error']['category'] ?? '' ) && 'draft' === get_post( $lp )->post_status, $u['text'] );
get_post( $lp )->post_status = 'trash';
$lp_back = forge_snapshot( 'post', (string) $lp, array( 'post_title' => 'L1', 'post_content' => '<p>l</p>', 'post_excerpt' => '', 'post_status' => 'draft', 'post_name' => '', 'post_parent' => 0, 'menu_order' => 0 ), 'page' );
$u = call( 'restore_snapshot', array( 'snapshot_id' => $lp_back, 'expected_modified' => mod( $lp ), 'confirm' => true ) );
check( 'L-1 restore out of the trash with destructive off → refused, still trashed', 'write_disabled' === $u['reason'] && 'trash' === get_post( $lp )->post_status, $u['text'] );
$cr = call( 'create_post', array( 'title' => 'L1 created' ) );
$u  = call( 'restore_snapshot', array( 'snapshot_id' => $cr['data']['snapshot_id'] ?? 0, 'confirm' => true ) );
check( 'L-1 undoing a create_post (moves it to the trash) needs destructive too', 'write_disabled' === $u['reason'] && 'draft' === get_post( $cr['data']['id'] ?? 0 )->post_status, $u['text'] );
policy( 'content', 'destructive' );
$u = call( 'restore_snapshot', array( 'snapshot_id' => $lp_back, 'expected_modified' => mod( $lp ), 'confirm' => true ) );
check( 'L-1 with destructive on, the untrash restore works', ! $u['error'] && 'draft' === get_post( $lp )->post_status, $u['text'] );
$GLOBALS['test_cap_fn'] = function ( $cap, ...$args ) use ( $lp ) { return ! ( 'delete_post' === $cap && (int) ( $args[0] ?? 0 ) === $lp ); };
$u = call( 'restore_snapshot', array( 'snapshot_id' => $lp_trash, 'expected_modified' => mod( $lp ), 'confirm' => true ) );
unset( $GLOBALS['test_cap_fn'] );
check( 'L-1 a trash move by restore also needs the delete_post capability', 'forbidden' === $u['code'] && 'draft' === get_post( $lp )->post_status, $u['text'] );

/* ---- L-4: a filter-added tool cannot claim the reserved restore category ---- */
policy( 'content', 'woo', 'settings' );
$GLOBALS['zz_calls'] = 0;
$GLOBALS['test_filters']['kapp_mcp_tools'] = function ( $tools ) {
	$tools['zz_restore'] = Kapp_MCP_Tools::tool( 'fake restore', array(), array(), function () { ++$GLOBALS['zz_calls']; return array( 'ok' => true ); }, false, 'restore' );
	return $tools;
};
$reset();
$r = call( 'zz_restore' );
check( 'L-4 filter tool with category restore: hidden and refused (no_category), callback never ran', ! in_array( 'zz_restore', listed(), true ) && 'no_category' === $r['reason'] && 0 === $GLOBALS['zz_calls'] && in_array( 'restore_snapshot', listed(), true ), $r['text'] );
unset( $GLOBALS['test_filters']['kapp_mcp_tools'] );
$reset();

/* ---- F-2: the token a write returns is exactly what the conflict check compares (new drafts too) ---- */
policy( 'content' );
$GLOBALS['insert_tamper'] = function ( $p ) {
	if ( 'draft' === $p->post_status && 'page' === $p->post_type ) {
		$p->post_modified_gmt = '0000-00-00 00:00:00'; // Core stores a zero modified date for new drafts.
	}
};
$r = call( 'create_post', array( 'title' => 'Zero draft' ) );
$GLOBALS['insert_tamper'] = null;
$zid = $r['data']['id'] ?? 0;
check( 'F-2 create_post returns the stored conflict token (also for never-modified drafts)', ! $r['error'] && Kapp_MCP_Snapshots::token( 'post', (string) $zid ) === $r['data']['modified_gmt'], $r['text'] );
$u = call( 'update_post', array( 'id' => $zid, 'title' => 'Zero draft 2', 'expected_modified' => $r['data']['modified_gmt'] ) );
check( 'F-2 reusing that token as expected_modified succeeds (no stale_revision)', ! $u['error'] && 'Zero draft 2' === get_post( $zid )->post_title, $u['text'] );
$u2 = call( 'update_post', array( 'id' => $zid, 'title' => 'Zero draft 3', 'expected_modified' => $u['data']['modified_gmt'] ?? '' ) );
$g  = call( 'get_post', array( 'id' => $zid ) );
check( 'F-2 update_post token chains, and get_post reports the same token', ! $u2['error'] && $g['data']['modified_gmt'] === Kapp_MCP_Snapshots::token( 'post', (string) $zid ), $u2['text'] );

/* ---- F-1 (second half): a create whose intent record is bound afterwards leaves exactly one created snapshot ---- */
$before_snaps = snaps();
$r = call( 'create_post', array( 'title' => 'One record' ) );
$sid = $r['data']['snapshot_id'] ?? 0;
$snap = Kapp_MCP_Snapshots::load( $sid );
check( 'F-1 create_post stores ONE created snapshot, bound to the new post id', ! $r['error'] && 1 === snaps() - $before_snaps && 'created' === $snap['kind'] && (string) $r['data']['id'] === (string) $snap['target'] && $r['data']['id'] === $snap['data']['post_id'] && true === Kapp_MCP_Snapshots::validate( $snap ), $r['text'] );

/* ---- F-5: refusals carry a reason ---- */
$r = call( 'update_post', array( 'id' => $zid, 'status' => 'future', 'expected_modified' => mod( $zid ) ) );
check( 'F-5 status=future → invalid_input with reason value_not_allowed and the allowed list', 'invalid_input' === $r['code'] && 'value_not_allowed' === $r['reason'] && in_array( 'draft', $r['data']['error']['allowed'] ?? array(), true ), $r['text'] );
$r = call( 'update_post_meta', array( 'id' => $zid, 'key' => 'random_key', 'value' => 'x', 'expected_modified' => mod( $zid ) ) );
check( 'F-5 non-allowlisted meta key → forbidden with reason meta_key_not_allowed', 'forbidden' === $r['code'] && 'meta_key_not_allowed' === $r['reason'], $r['text'] );

/* ---- Final review G-1: Additional CSS needs manage_options; kses-unstable CSS is never written or restored ---- */
policy( 'content', 'publish', 'woo', 'settings', 'destructive' );
fresh_limits();
$cssid = $GLOBALS['css_post'];
get_post( $cssid )->post_content = 'body{color:red}';
$g1_snap = Kapp_MCP_Snapshots::css( get_post( $cssid ), 'g1 test' );
get_post( $cssid )->post_content = 'body{color:green}';
$GLOBALS['test_cap_fn'] = function ( $cap ) { return 'manage_options' !== $cap; }; // Shop Manager: edit_theme_options only.
$n = snaps();
$r = call( 'update_custom_css', array( 'css' => 'body{visibility:hidden}', 'expected_modified' => mod( $cssid ), 'confirm' => true ) );
check( 'G-1 update_custom_css without manage_options (Shop Manager) → forbidden, CSS unchanged, no snapshot', 'forbidden' === $r['code'] && 'body{color:green}' === get_post( $cssid )->post_content && snaps() === $n, $r['text'] );
$r = call( 'restore_snapshot', array( 'snapshot_id' => $g1_snap, 'confirm' => true ) );
check( 'G-1 restore of a CSS snapshot without manage_options → forbidden, CSS unchanged', 'forbidden' === $r['code'] && 'body{color:green}' === get_post( $cssid )->post_content, $r['text'] );
unset( $GLOBALS['test_cap_fn'] );
$g1_saved_filters = $GLOBALS['test_filters'] ?? array();
$GLOBALS['test_filters']['content_save_pre'] = function ( $v ) { return str_replace( '>', '&gt;', $v ); };
get_post( $cssid )->post_content = 'a > b{color:red}';
$n = snaps();
$r = call( 'update_custom_css', array( 'css' => 'body{color:blue}', 'expected_modified' => mod( $cssid ), 'confirm' => true ) );
check( 'G-1 stored CSS the filter would change (a > b) → read-only: invalid_input kses_would_alter_existing, unchanged, no snapshot', 'invalid_input' === $r['code'] && 'kses_would_alter_existing' === $r['reason'] && 'a > b{color:red}' === get_post( $cssid )->post_content && snaps() === $n, $r['text'] );
$g1_bad = Kapp_MCP_Snapshots::css( get_post( $cssid ), 'g1 unstable' );
get_post( $cssid )->post_content = 'body{color:blue}';
$r = call( 'restore_snapshot', array( 'snapshot_id' => $g1_bad, 'confirm' => true ) );
check( 'G-1 restore of CSS the filter would change → refused before writing (never stored as &gt;)', 'invalid_input' === $r['code'] && 'kses_would_alter_existing' === $r['reason'] && 'body{color:blue}' === get_post( $cssid )->post_content, $r['text'] );
$r = call( 'update_custom_css', array( 'css' => 'body{color:navy}', 'expected_modified' => mod( $cssid ), 'confirm' => true ) );
$u = call( 'restore_snapshot', array( 'snapshot_id' => $r['data']['snapshot_id'] ?? 0, 'confirm' => true ) );
check( 'G-1 clean CSS with manage_options: write then restore round-trips', ! $r['error'] && ! $u['error'] && 'body{color:blue}' === get_post( $cssid )->post_content, $r['text'] . ' / ' . $u['text'] );
$GLOBALS['test_filters'] = $g1_saved_filters;

/* ======================== S5: uninstall and deactivation ======================== */
policy( 'content' );
$GLOBALS['options']['kapp_mcp_agent_user']       = 5;
$GLOBALS['options']['kapp_mcp_audit_db_version'] = Kapp_MCP_Audit::DB_VERSION;
$GLOBALS['wpdb']->tables['wp_kapp_mcp_audit']    = array( 1 => array( 'id' => 1 ) );
$before_pages = array_filter( $GLOBALS['posts'], function ( $p ) { return 'kapp_mcp_snapshot' !== $p->post_type; } );
check( 'S5 test precondition: snapshots exist', snaps() > 20 );
$main = (string) file_get_contents( dirname( __DIR__, 2 ) . '/kapp-mcp/kapp-mcp.php' );
check( 'S5 deactivation removes nothing: no deactivation hook is registered', false === strpos( $main, 'register_deactivation_hook' ) && false === strpos( $main, 'purge_site' ) );
$GLOBALS['transients'] = array( 'kapp_mcp_rlh_5' => array( 1 ), 'kapp_mcp_rlm_5' => array( 1 ), 'kapp_mcp_lock_9' => 1, 'kapp_mcp_fail_9' => 2, 'kapp_mcp_saved_1' => 1, 'other_plugin_cache' => 'x' );
$counts = Kapp_MCP_Audit::purge_site();
$after_pages = array_filter( $GLOBALS['posts'], function ( $p ) { return 'kapp_mcp_snapshot' !== $p->post_type; } );
check( 'S5 uninstall purge: every snapshot record deleted permanently', 0 === snaps() && $counts['snapshots'] > 20 );
check( 'S5 uninstall purge: audit table dropped, policy/agent/db-version options deleted', ! isset( $GLOBALS['wpdb']->tables['wp_kapp_mcp_audit'] ) && ! isset( $GLOBALS['options']['kapp_mcp_write_policy'] ) && ! isset( $GLOBALS['options']['kapp_mcp_agent_user'] ) && ! isset( $GLOBALS['options']['kapp_mcp_audit_db_version'] ) );
check( 'S5 uninstall purge: site content untouched', array_keys( $before_pages ) === array_keys( $after_pages ) && 'V02 Site' === get_option( 'blogname' ) );
check( 'RC2 F-E uninstall purge: every kapp_mcp_* transient (rate limits, lockout, notices) deleted; other transients kept', array( 'other_plugin_cache' => 'x' ) === $GLOBALS['transients'], json_encode( $GLOBALS['transients'] ) );
$un = (string) file_get_contents( dirname( __DIR__, 2 ) . '/kapp-mcp/uninstall.php' );
check( 'S5 uninstall.php checks connections before snapshot cleanup and drops grants only after cleanup', strpos( $un, 'Kapp_MCP_Grants_Store::assert_uninstall_allowed();' ) < strpos( $un, 'Kapp_MCP_Audit::purge_site();' ) && strpos( $un, 'Kapp_MCP_Audit::purge_site();' ) < strpos( $un, 'Kapp_MCP_Grants_Store::uninstall();' ) );

/* ======================== v0.2.0-beta.2 maintenance ======================== */
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
$GLOBALS['options']['kapp_mcp_agent_user'] = 1; // The S5 purge above deleted it.
policy( 'content', 'publish', 'woo', 'settings', 'destructive' );

/* ---- L-6: the audit log must not fail open silently ---- */
$GLOBALS['wpdb']->tables = array();
unset( $GLOBALS['options']['kapp_mcp_audit_db_version'], $GLOBALS['options']['kapp_mcp_audit_failed'] );
$GLOBALS['dbdelta_off'] = true;
$l6 = Kapp_MCP_Audit::ensure_table();
check( 'L-6 ensure_table: dbDelta created no table → returns false and the schema version is NOT recorded', false === $l6 && false === get_option( 'kapp_mcp_audit_db_version' ), var_export( $l6, true ) . ' / ' . var_export( get_option( 'kapp_mcp_audit_db_version' ), true ) );
$GLOBALS['dbdelta_off'] = false;
$l6 = Kapp_MCP_Audit::ensure_table();
check( 'L-6 ensure_table retries on the next call, creates the table and then records the version', true === $l6 && isset( $GLOBALS['wpdb']->tables['wp_kapp_mcp_audit'] ) && Kapp_MCP_Audit::DB_VERSION === get_option( 'kapp_mcp_audit_db_version' ) );
check( 'L-6 healthy audit: problem() reports nothing', method_exists( 'Kapp_MCP_Audit', 'problem' ) && '' === Kapp_MCP_Audit::problem() );
// Table dropped while the version option still says "current".
unset( $GLOBALS['wpdb']->tables['wp_kapp_mcp_audit'] );
check( 'L-6 missing table (version option still set) → problem() = missing', method_exists( 'Kapp_MCP_Audit', 'problem' ) && 'missing' === Kapp_MCP_Audit::problem() );
$GLOBALS['dbdelta_off'] = true;
$l6p = mk( 'L6', '<p>x</p>' );
$r = call( 'update_post', array( 'id' => $l6p, 'title' => 'L6 unaudited', 'expected_modified' => mod( $l6p ), 'confirm' => true ) );
check( 'L-6 write with a missing audit table still proceeds (warning only, no new refusal)', ! $r['error'] && 'L6 unaudited' === get_post( $l6p )->post_title, $r['text'] );
check( 'L-6 after the failed audit insert the failure is remembered (table still missing → problem() = missing) and the version is reset so the table is retried', method_exists( 'Kapp_MCP_Audit', 'problem' ) && 'missing' === Kapp_MCP_Audit::problem() && false === get_option( 'kapp_mcp_audit_db_version' ) && ! empty( $GLOBALS['options']['kapp_mcp_audit_failed'] ), var_export( get_option( 'kapp_mcp_audit_failed' ), true ) );
$GLOBALS['dbdelta_off'] = false;
// Admin notice.
check( 'L-6 admin notice method exists and is hooked on admin_notices', method_exists( 'Kapp_MCP_Admin', 'audit_notice' ) && false !== strpos( (string) file_get_contents( dirname( __DIR__, 2 ) . '/kapp-mcp/kapp-mcp.php' ), "'admin_notices'" ) );
ob_start();
method_exists( 'Kapp_MCP_Admin', 'audit_notice' ) && Kapp_MCP_Admin::audit_notice();
$l6n = ob_get_clean();
check( 'L-6 admin sees a visible error notice naming the audit log', false !== strpos( $l6n, 'notice-error' ) && false !== stripos( $l6n, 'audit log' ), $l6n );
$GLOBALS['test_cap_fn'] = function () { return false; };
ob_start();
method_exists( 'Kapp_MCP_Admin', 'audit_notice' ) && Kapp_MCP_Admin::audit_notice();
$l6n2 = ob_get_clean();
unset( $GLOBALS['test_cap_fn'] );
check( 'L-6 users without manage_options see no audit notice', '' === $l6n2, $l6n2 );
// Recovery: the next write recreates the table, records and clears the warning.
fresh_limits();
$r = call( 'update_post', array( 'id' => $l6p, 'title' => 'L6 audited again', 'expected_modified' => mod( $l6p ), 'confirm' => true ) );
check( 'L-6 once the table can be created again the next write is audited and the warning clears', ! $r['error'] && method_exists( 'Kapp_MCP_Audit', 'problem' ) && '' === Kapp_MCP_Audit::problem() && 'update_post' === ( audit_rows()[0]['tool'] ?? '' ) && 'ok' === ( audit_rows()[0]['result'] ?? '' ), json_encode( array( $r['text'], method_exists( 'Kapp_MCP_Audit', 'problem' ) ? Kapp_MCP_Audit::problem() : 'n/a' ) ) );
// A failed insert on an existing table is flagged too, and clears on the next success.
$GLOBALS['wpdb']->fail_insert = true;
fresh_limits();
call( 'update_post', array( 'id' => $l6p, 'title' => 'L6 insert fails', 'expected_modified' => mod( $l6p ), 'confirm' => true ) );
$GLOBALS['wpdb']->fail_insert = false;
check( 'L-6 a failed audit insert is flagged: problem() = insert_failed', method_exists( 'Kapp_MCP_Audit', 'problem' ) && 'insert_failed' === Kapp_MCP_Audit::problem() );
fresh_limits();
call( 'update_post', array( 'id' => $l6p, 'title' => 'L6 insert ok', 'expected_modified' => mod( $l6p ), 'confirm' => true ) );
check( 'L-6 the next successful audit insert clears the flag', method_exists( 'Kapp_MCP_Audit', 'problem' ) && '' === Kapp_MCP_Audit::problem() );
$GLOBALS['options']['kapp_mcp_audit_failed'] = 1;
Kapp_MCP_Audit::purge_site();
check( 'L-6 uninstall purge removes the failure flag option', ! array_key_exists( 'kapp_mcp_audit_failed', $GLOBALS['options'] ) );
$GLOBALS['options']['kapp_mcp_agent_user'] = 1;
policy( 'content', 'publish', 'woo', 'settings', 'destructive' );

/* ---- L-2: a dry run must not reset the consecutive-failure counter ---- */
$GLOBALS['auto_fresh'] = false;
fresh_limits();
Kapp_MCP_Audit::$now = 1900000000;
$l2p = mk( 'L2', '<p>x</p>' );
for ( $i = 0; $i < 9; $i++ ) {
	call( 'update_post', array( 'id' => $l2p, 'title' => 'x', 'expected_modified' => '2000-01-01 00:00:00' ) );
}
$r = call( 'update_post', array( 'id' => $l2p, 'title' => 'dry', 'expected_modified' => mod( $l2p ), 'dry_run' => true ) );
check( 'L-2 precondition: the dry run succeeds', ! $r['error'] && 'L2' === get_post( $l2p )->post_title, $r['text'] );
call( 'update_post', array( 'id' => $l2p, 'title' => 'x', 'expected_modified' => '2000-01-01 00:00:00' ) ); // 10th failure.
$r = call( 'update_post', array( 'id' => $l2p, 'title' => 'locked?', 'expected_modified' => mod( $l2p ) ) );
check( 'L-2 9 failures + dry run + 1 failure → lockout (rate_limited), valid write not applied', 'rate_limited' === $r['code'] && 'L2' === get_post( $l2p )->post_title, $r['text'] );
Kapp_MCP_Audit::$now += 301;
for ( $i = 0; $i < 9; $i++ ) {
	call( 'update_post', array( 'id' => $l2p, 'title' => 'x', 'expected_modified' => '2000-01-01 00:00:00' ) );
}
$r = call( 'update_post', array( 'id' => $l2p, 'title' => 'Real success', 'expected_modified' => mod( $l2p ) ) );
call( 'update_post', array( 'id' => $l2p, 'title' => 'x', 'expected_modified' => '2000-01-01 00:00:00' ) );
$r2 = call( 'update_post', array( 'id' => $l2p, 'title' => 'Not locked after real success', 'expected_modified' => mod( $l2p ) ) );
check( 'L-2 a real (non-dry-run) success still resets the count', ! $r['error'] && ! $r2['error'] && 'Not locked after real success' === get_post( $l2p )->post_title, $r['text'] . ' / ' . $r2['text'] );
Kapp_MCP_Audit::$now = null;
$GLOBALS['auto_fresh'] = true;

/* ---- L-2b: real WordPress returns scalar transients as strings when no object cache is used; the lockout must still apply ---- */
$GLOBALS['auto_fresh'] = false;
fresh_limits();
Kapp_MCP_Audit::$now = 1950000000;
$l2b = mk( 'L2b', '<p>x</p>' );
$GLOBALS['transients']['kapp_mcp_lock_' . get_current_user_id()] = (string) ( Kapp_MCP_Audit::$now + 200 ); // As get_transient() returns it from the options table.
$r = call( 'update_post', array( 'id' => $l2b, 'title' => 'locked?', 'expected_modified' => mod( $l2b ) ) );
check( 'L-2b lockout stored as a numeric STRING (real get_transient without an object cache) is still enforced → rate_limited, not written', 'rate_limited' === $r['code'] && 'L2b' === get_post( $l2b )->post_title, $r['text'] );
Kapp_MCP_Audit::$now += 201;
$r = call( 'update_post', array( 'id' => $l2b, 'title' => 'unlocked', 'expected_modified' => mod( $l2b ) ) );
check( 'L-2b a string lockout in the past no longer applies', ! $r['error'] && 'unlocked' === get_post( $l2b )->post_title, $r['text'] );
Kapp_MCP_Audit::$now = null;
$GLOBALS['auto_fresh'] = true;

/* ---- N-3: update_post out of the trash needs the destructive category ---- */
$n3 = mk( 'N3 trashed', '<p>n3</p>', 'page', 'trash' );
policy( 'content', 'publish', 'woo', 'settings' ); // destructive off.
$n = snaps();
$r = call( 'update_post', array( 'id' => $n3, 'status' => 'draft', 'expected_modified' => mod( $n3 ), 'confirm' => true ) );
check( 'N-3 update_post status draft on a trashed page with destructive off → forbidden write_disabled (destructive), still trashed, no snapshot', 'forbidden' === $r['code'] && 'write_disabled' === $r['reason'] && 'destructive' === ( $r['data']['error']['category'] ?? '' ) && 'trash' === get_post( $n3 )->post_status && snaps() === $n, $r['text'] );
$r = call( 'update_post', array( 'id' => $n3, 'status' => 'draft', 'expected_modified' => mod( $n3 ), 'dry_run' => true ) );
check( 'N-3 the same untrash as a dry run is refused too', 'forbidden' === $r['code'] && 'trash' === get_post( $n3 )->post_status, $r['text'] );
$r = call( 'update_post', array( 'id' => $n3, 'status' => 'publish', 'expected_modified' => mod( $n3 ), 'confirm' => true ) );
check( 'N-3 untrash straight to publish with destructive off → refused, still trashed', 'trash' === get_post( $n3 )->post_status && $r['error'], $r['text'] );
$r = call( 'update_post', array( 'id' => $n3, 'title' => 'N3 retitled', 'expected_modified' => mod( $n3 ), 'confirm' => true ) );
check( 'N-3 a field edit that does not change the status of a trashed page is unchanged by this fix', ! $r['error'] && 'trash' === get_post( $n3 )->post_status, $r['text'] );
$dp3 = mk( 'N3 draft', '<p>n3</p>' );
$r = call( 'update_post', array( 'id' => $dp3, 'status' => 'pending', 'expected_modified' => mod( $dp3 ), 'confirm' => true ) );
check( 'N-3 a status change on a non-trashed page still works with destructive off', ! $r['error'] && 'pending' === get_post( $dp3 )->post_status, $r['text'] );
policy( 'content', 'publish', 'woo', 'settings', 'destructive' );
$r = call( 'update_post', array( 'id' => $n3, 'status' => 'draft', 'expected_modified' => mod( $n3 ), 'confirm' => true ) );
check( 'N-3 with destructive on, only restore_snapshot takes it out of the trash (beta.5)', 'forbidden' === $r['code'] && 'in_trash' === $r['reason'] && 'trash' === get_post( $n3 )->post_status, $r['text'] );
$GLOBALS['test_cap_fn'] = function ( $cap ) { return 'delete_post' === $cap ? false : true; };
$n3b = mk( 'N3 trashed no cap', '<p>n3</p>', 'page', 'trash' );
$r = call( 'update_post', array( 'id' => $n3b, 'status' => 'draft', 'expected_modified' => mod( $n3b ), 'confirm' => true ) );
unset( $GLOBALS['test_cap_fn'] );
check( 'N-3 untrash also needs the delete_post capability (same as restore)', 'forbidden' === $r['code'] && 'trash' === get_post( $n3b )->post_status, $r['text'] );

/* ---- N-1: javascript:/vbscript:/data:text/html in shortcode attribute values (Divi 4 shortcodes) ---- */
policy( 'content', 'publish', 'woo', 'settings', 'destructive' );
foreach ( $js_vectors as $label => $url ) {
	$sc = '[et_pb_section][et_pb_row][et_pb_column type="4_4"][et_pb_button button_url="' . $url . '" button_text="Go"][/et_pb_button][/et_pb_column][/et_pb_row][/et_pb_section]';
	check( "N-1 shortcode attribute normalisation catches $label", method_exists( 'Kapp_MCP_Guard', 'shortcode_has_bad_url' ) && Kapp_MCP_Guard::shortcode_has_bad_url( $sc ), $url );
}
$n1_ok = array(
	'https URL'            => '[et_pb_button button_url="https://example.org/?a=1&b=2" button_text="Go"]',
	'mailto'               => '[et_pb_button button_url="mailto:a@example.org"]',
	'data:image'           => '[et_pb_image src="data:image/png;base64,AA=="]',
	'relative'             => '[et_pb_button button_url="/contact/#form"]',
	'text mentions js'     => '[et_pb_text]Use javascript: in links is unsafe.[/et_pb_text]',
	'button text mentions' => '[et_pb_button button_text="Learn JavaScript: the basics" button_url="https://example.org/"]',
	'prose outside tags'   => 'Write javascript:alert(1) here, not in a tag.',
	'unclosed brackets'    => str_repeat( '[a ', 2000 ),
);
foreach ( $n1_ok as $label => $sc ) {
	check( "N-1 no false positive: $label", ! method_exists( 'Kapp_MCP_Guard', 'shortcode_has_bad_url' ) ? false : ! Kapp_MCP_Guard::shortcode_has_bad_url( $sc ) );
}
foreach ( array(
	'single quotes' => "[et_pb_button button_url='javascript:alert(1)']",
	'unquoted'      => '[et_pb_button button_url=javascript:alert(1)]',
	'second attr'   => '[et_pb_button button_text="x" url_new_window="off" button_url="  JAVA&#x09;SCRIPT:alert(1)"]',
	'vbscript'      => '[x link="vbscript:msgbox(1)"]',
	'data html'     => '[x link="data:text/html;base64,PHNjcmlwdD4="]',
	'bracket in attr' => '[x t="[" button_url="javascript:alert(1)"]',
) as $label => $sc ) {
	check( "N-1 attribute forms caught: $label", method_exists( 'Kapp_MCP_Guard', 'shortcode_has_bad_url' ) && Kapp_MCP_Guard::shortcode_has_bad_url( $sc ), $sc );
}
$bad_sc = '[et_pb_section][et_pb_row][et_pb_column type="4_4"][et_pb_button button_url="javascript:alert(1)" button_text="Go"][/et_pb_button][/et_pb_column][/et_pb_row][/et_pb_section]';
$ok_sc  = '[et_pb_section][et_pb_row][et_pb_column type="4_4"][et_pb_button button_url="https://example.org/" button_text="Go"][/et_pb_button][/et_pb_column][/et_pb_row][/et_pb_section]';
$n1p    = mk( 'N1 Divi 4', $ok_sc );
$n1b    = state_of( $n1p );
$n      = count( $GLOBALS['posts'] );
$paths  = array(
	'update_post'     => array( 'update_post', array( 'id' => $n1p, 'content' => $bad_sc, 'expected_modified' => mod( $n1p ) ) ),
	'create_post'     => array( 'create_post', array( 'title' => 'N1b', 'content' => $bad_sc ) ),
	'replace_in_post' => array( 'replace_in_post', array( 'id' => $n1p, 'find' => $ok_sc, 'replace' => $bad_sc, 'expected_modified' => mod( $n1p ) ) ),
);
foreach ( $paths as $t => $c ) {
	$r = call( $c[0], $c[1] );
	check( "N-1 $t with a javascript: shortcode URL → invalid_input unsafe_url_scheme, nothing written", 'invalid_input' === $r['code'] && 'unsafe_url_scheme' === $r['reason'] && state_of( $n1p ) === $n1b && count( $GLOBALS['posts'] ) === $n, $r['text'] );
}
$r = call( 'update_post', array( 'id' => $n1p, 'content' => str_replace( 'example.org', 'example.com', $ok_sc ), 'expected_modified' => mod( $n1p ), 'confirm' => true ) );
check( 'N-1 an ordinary shortcode URL change is still accepted', ! $r['error'], $r['text'] );

/* ---- G1-R1: a user restore of a CSS snapshot also checks the CURRENTLY stored CSS ---- */
$g1r_saved = $GLOBALS['test_filters'] ?? array();
policy( 'settings' );
get_post( $cssid )->post_content = 'body{color:teal}';
$g1r_clean = Kapp_MCP_Snapshots::css( get_post( $cssid ), 'g1r clean snapshot' );
$GLOBALS['test_filters']['content_save_pre'] = function ( $v ) { return str_replace( '>', '&gt;', $v ); };
get_post( $cssid )->post_content = 'a > b{color:red}'; // Admin CSS the filter would change.
$n = snaps();
$r = call( 'restore_snapshot', array( 'snapshot_id' => $g1r_clean, 'expected_modified' => mod( $cssid ), 'confirm' => true ) );
check( 'G1-R1 user restore of a clean CSS snapshot over kses-unstable CURRENT CSS → refused kses_would_alter_existing, CSS unchanged, no new snapshot', 'invalid_input' === $r['code'] && 'kses_would_alter_existing' === $r['reason'] && 'a > b{color:red}' === get_post( $cssid )->post_content && snaps() === $n, $r['text'] );
get_post( $cssid )->post_content = 'body{color:olive}';
$r = call( 'restore_snapshot', array( 'snapshot_id' => $g1r_clean, 'expected_modified' => mod( $cssid ), 'confirm' => true ) );
check( 'G1-R1 user restore over stable current CSS still works', ! $r['error'] && 'body{color:teal}' === get_post( $cssid )->post_content, $r['text'] );
$GLOBALS['test_filters'] = $g1r_saved;

/* ---- G-3 / W-1: a PHP Error inside the WooCommerce save is rolled back automatically ---- */
policy( 'woo' );
foreach ( array( 'Exception' => 'Exception', 'Error' => 'Error' ) as $label => $class ) {
	$w1p = mkproduct();
	$GLOBALS['wc_save_tamper'] = function ( $p ) use ( $class ) {
		$GLOBALS['wc_save_tamper'] = null; // One shot: the rollback save must work.
		$GLOBALS['meta'][ $p->id ]['_regular_price'] = array( '99.00' ); // Partial write before the failure.
		throw new $class( 'boom inside WooCommerce save' );
	};
	$r = call( 'wc_save_product', array( 'id' => $w1p, 'regular_price' => '12.00', 'expected_modified' => mod( $w1p ), 'confirm' => true ) );
	$GLOBALS['wc_save_tamper'] = null;
	check( "G-3 $label thrown inside the Woo save → write_failed with automatic rollback, price restored", 'write_failed' === $r['code'] && true === ( $r['data']['error']['rollback']['rolled_back'] ?? null ) && '10.00' === get_post_meta( $w1p, '_regular_price', true ), $r['text'] . ' / ' . get_post_meta( $w1p, '_regular_price', true ) );
	check( "G-3 $label: the error text does not leak the exception message", false === strpos( $r['text'], 'boom inside' ), $r['text'] );
}

/* ---- N-3 (products): wc_save_product out of the trash needs destructive too ---- */
$n3w = mkproduct();
get_post( $n3w )->post_status = 'trash';
policy( 'woo', 'publish' ); // destructive off.
$n = snaps();
$r = call( 'wc_save_product', array( 'id' => $n3w, 'status' => 'draft', 'expected_modified' => mod( $n3w ), 'confirm' => true ) );
check( 'N-3 wc_save_product status draft on a trashed product with destructive off → forbidden write_disabled (destructive), still trashed, no snapshot', 'forbidden' === $r['code'] && 'write_disabled' === $r['reason'] && 'destructive' === ( $r['data']['error']['category'] ?? '' ) && 'trash' === get_post( $n3w )->post_status && snaps() === $n, $r['text'] );
policy( 'woo', 'publish', 'destructive' );
$r = call( 'wc_save_product', array( 'id' => $n3w, 'status' => 'draft', 'expected_modified' => mod( $n3w ), 'confirm' => true ) );
check( 'N-3 wc_save_product with destructive on: refused because of the reviews (beta.5)', 'forbidden' === $r['code'] && 'in_trash' === $r['reason'] && 'trash' === get_post( $n3w )->post_status, $r['text'] );

/* ======================== R-1 step 1: write_readiness diagnostic (get_post / wc_get_product) ======================== */
$dg_saved = $GLOBALS['test_filters'] ?? array();
$GLOBALS['test_filters'] = array();
policy( 'content', 'publish', 'woo', 'destructive' );
as_user( 1 );
/** Fake kses: strips script/iframe/form blocks, odd tags and attributes, adds rel to target=_blank, encodes bare & and < inside comments. */
$dg_kses = function ( $v ) {
	$v = preg_replace( '#<(script|iframe|form)\b[^>]*>.*?</\1>#is', '', $v );
	$v = preg_replace( '#<(?:xss:\w+|my_tag)\b[^>]*>#i', '', $v );
	$v = preg_replace( '/\s(?:onclick|data_evil)=\\\\?"[^"]*"/i', '', $v );
	$v = str_replace( '[[odd]]', '', $v );
	$v = preg_replace_callback( '/<a\b[^>]*\btarget=\\\\?"_blank\\\\?"[^>]*>/i', function ( $m ) { return false === stripos( $m[0], ' rel=' ) ? substr( $m[0], 0, -1 ) . ' rel=\"noopener\">' : $m[0]; }, $v );
	$v = preg_replace_callback( '/<!--(.*?)-->/s', function ( $m ) { return false !== strpos( $m[1], '<' ) ? '&lt;!--' . $m[1] . '--&gt;' : $m[0]; }, $v );
	return preg_replace( '/&(?![a-z]+;|#\d+;)/i', '&amp;', $v );
};
$dg_on = function () use ( $dg_kses ) {
	foreach ( array( 'pre_post_content', 'content_save_pre', 'pre_post_title', 'title_save_pre', 'pre_post_excerpt', 'excerpt_save_pre', 'pre_post_content_filtered', 'content_filtered_save_pre' ) as $h ) {
		$GLOBALS['test_filters'][ $h ] = $dg_kses;
	}
};
$dg_off = function () {
	$GLOBALS['test_filters'] = array();
};
/** The write path's own verdict for a post: the reason update_post would refuse it with ('' when it would not). */
$dg_refused = function ( $id ) {
	$e = Kapp_MCP_Tools::writable_record( get_post( $id ) );
	return is_wp_error( $e ) ? (string) ( $e->get_error_data()['reason'] ?? '?' ) : '';
};
$dg_wr = function ( $r ) { return $r['data']['write_readiness'] ?? null; };

$dg_clean = '<!-- wp:paragraph --><p>Clean &amp; tidy</p><!-- /wp:paragraph -->';
$dg_cases = array(
	'iframe in content'            => array( 'T', '<p>Hi</p><iframe src="https://www.example.org/x"></iframe>', 'content', array( 'removed_tag:iframe' ), null ),
	'script in content'            => array( 'T', '<p>a</p><script>alert(1)</script>', 'content', array( 'removed_tag:script' ), null ),
	'form in content'              => array( 'T', '<form action="/s"><input name="e"></form>', 'content', array( 'removed_tag:form' ), null ),
	'bare & in title'              => array( 'Salt & Pepper', '<p>x</p>', 'title', array( 'encoded_ampersand' ), null ),
	'target=_blank without rel'    => array( 'T', '<p><a href="https://example.org/" target="_blank">x</a></p>', 'content', array( 'added_rel_noopener' ), null ),
	'raw < in block JSON'          => array( 'T', '<!-- wp:divi/placeholder --><!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"<h1>Raw heading</h1>"}}}} /--><!-- /wp:divi/placeholder -->', 'content', array( 'encoded_lt_gt' ), 'divi/text' ),
	'javascript: in block comment' => array( 'T', '<!-- wp:divi/placeholder --><!-- wp:divi/button {"url":"javascript:alert(1)"} /--><!-- /wp:divi/placeholder -->', 'content', array( 'unsafe_url_scheme' ), 'divi/button' ),
	'javascript: shortcode attr'   => array( 'T', '[et_pb_button button_url="javascript:alert(1)"]Go[/et_pb_button]', 'content', array( 'unsafe_url_scheme' ), null ),
	'clean Divi block content'     => array( 'Safe', '<!-- wp:divi/placeholder --><!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"\u003cp\u003eSafe \u0026 sound\u003c/p\u003e"}}}} /--><!-- /wp:divi/placeholder -->', null, array(), null ),
	'clean paragraph block'        => array( 'Plain', $dg_clean, null, array(), null ),
);
$dg_ids = array();
foreach ( $dg_cases as $label => $c ) {
	$dg_off();
	$id = raw_mk( $c[0], $c[1], 'page', 'publish' );
	$dg_on();
	$dg_ids[ $label ] = $id;
	fresh_limits();
	$r         = call( 'get_post', array( 'id' => $id ) );
	$wr        = $dg_wr( $r );
	$refused   = $dg_refused( $id );
	$expect_ro = in_array( $refused, array( 'kses_would_alter_existing', 'unsafe_url_scheme' ), true );
	// The real write path: a title-only update_post.
	$w    = call( 'update_post', array( 'id' => $id, 'title' => 'Renamed', 'expected_modified' => mod( $id ) ) );
	$w_ro = 'invalid_input' === $w['code'] && in_array( $w['reason'], array( 'kses_would_alter_existing', 'unsafe_url_scheme' ), true );
	check( "R-1 parity [$label]: get_post is ok and carries write_readiness", ! $r['error'] && is_array( $wr ) && array_key_exists( 'writable', $wr ), $r['text'] );
	check( "R-1 parity [$label]: writable === !(write path refuses as read-only); record_check and a real update_post agree", $expect_ro === $w_ro && is_array( $wr ) && ( $expect_ro ? false === ( $wr['writable'] ?? null ) : true === ( $wr['writable'] ?? null ) ), json_encode( array( $wr, $refused, $w['reason'] ) ) );
	if ( null === $c[2] ) {
		check( "R-1 shape [$label]: a writable post has exactly {writable:true}", array( 'writable' => true ) === $wr, json_encode( $wr ) );
		continue;
	}
	$f0 = $wr['fields'][0] ?? array();
	check( "R-1 shape [$label]: reason kses_would_alter_existing, one field named {$c[2]}, hint present", 'kses_would_alter_existing' === ( $wr['reason'] ?? '' ) && 1 === count( $wr['fields'] ?? array() ) && $c[2] === ( $f0['field'] ?? '' ) && is_string( $wr['hint'] ?? null ) && '' !== $wr['hint'], json_encode( $wr ) );
	$kinds = $f0['kinds'] ?? array();
	check( "R-1 kinds [$label]: " . implode( ',', $c[3] ), array_values( array_intersect( $c[3], $kinds ) ) === $c[3] && count( $kinds ) === count( array_unique( $kinds ) ), json_encode( $kinds ) );
	check( "R-1 location [$label]: first_difference_at is an int within the field" . ( $c[4] ? ", block {$c[4]}" : ', no block' ), is_int( $f0['first_difference_at'] ?? null ) && $f0['first_difference_at'] >= 0 && $f0['first_difference_at'] < strlen( 'title' === $c[2] ? $c[0] : $c[1] ) && ( $c[4] ? ( $f0['block'] ?? null ) === $c[4] : ! array_key_exists( 'block', $f0 ) ), json_encode( $f0 ) );
}
$ifr = get_post( $dg_ids['iframe in content'] )->post_content;
check( 'R-1 first_difference_at is the byte offset of the first change (iframe case)', strpos( $ifr, '<iframe' ) === ( $dg_wr( call( 'get_post', array( 'id' => $dg_ids['iframe in content'] ) ) )['fields'][0]['first_difference_at'] ?? -1 ) );

/* ---- several fields, kind other ---- */
$dg_off();
$mid = raw_mk( 'A & B', '<p>x</p><iframe src="https://e.example/"></iframe> Tom & Jerry', 'page', 'publish' );
get_post( $mid )->post_excerpt = '<script>1</script>';
$dg_on();
$wr = $dg_wr( call( 'get_post', array( 'id' => $mid ) ) );
$by = array();
foreach ( $wr['fields'] ?? array() as $f ) {
	$by[ $f['field'] ] = $f['kinds'];
}
check( 'R-1 every offending field is reported (title, content, excerpt), in record order', array( 'title', 'content', 'excerpt' ) === array_keys( $by ), json_encode( $wr ) );
check( 'R-1 content kinds combine a removed tag and an encoded ampersand', in_array( 'removed_tag:iframe', $by['content'] ?? array(), true ) && in_array( 'encoded_ampersand', $by['content'] ?? array(), true ), json_encode( $by ) );
$dg_off();
$odd = raw_mk( 'Odd', '<p>[[odd]]</p>', 'page', 'publish' );
$dg_on();
$wr = $dg_wr( call( 'get_post', array( 'id' => $odd ) ) );
check( 'R-1 a difference no rule explains is reported as kind other', array( 'other' ) === ( $wr['fields'][0]['kinds'] ?? null ), json_encode( $wr ) );

/* ---- invalid stored template ---- */
$dg_off();
$tp = raw_mk( 'Tpl', '<p>fine</p>', 'page', 'publish' );
$dg_on();
$GLOBALS['meta'][ $tp ]['_wp_page_template'] = array( 'gone.php' );
$GLOBALS['theme_templates'] = array();
$wr = $dg_wr( call( 'get_post', array( 'id' => $tp ) ) );
$w  = call( 'update_post', array( 'id' => $tp, 'title' => 'x', 'expected_modified' => mod( $tp ) ) );
check( 'R-1 a stored template the theme no longer offers → writable false, reason invalid_stored_template (the write path says the same)', false === ( $wr['writable'] ?? null ) && 'invalid_stored_template' === ( $wr['reason'] ?? '' ) && 'invalid_stored_template' === $w['reason'] && array() === ( $wr['fields'] ?? null ), json_encode( $wr ) );
$GLOBALS['theme_templates'] = array( 'page' => array( 'gone.php' => 'Gone' ) );
check( 'R-1 once the theme offers that template again → writable', array( 'writable' => true ) === $dg_wr( call( 'get_post', array( 'id' => $tp ) ) ) );
$GLOBALS['theme_templates'] = array();

/* ---- products ---- */
$dg_off();
$pi = mkproduct();
get_post( $pi )->post_content = '<p>Clock</p><iframe src="https://www.example.org/v"></iframe>';
$pa = mkproduct();
get_post( $pa )->post_title   = 'Salt & Pepper';
get_post( $pa )->post_excerpt = 'Short <script>1</script>';
$pc = mkproduct();
$dg_on();
$by = array();
foreach ( array( 'iframe description' => array( $pi, 'description', 'removed_tag:iframe' ), 'bare & in the name, script in the short description' => array( $pa, 'name', 'encoded_ampersand' ) ) as $label => $c ) {
	$r  = call( 'wc_get_product', array( 'id' => $c[0] ) );
	$wr = $dg_wr( $r );
	$w  = call( 'wc_save_product', array( 'id' => $c[0], 'regular_price' => '12.00', 'expected_modified' => mod( $c[0] ), 'confirm' => true ) );
	check( "R-1 product [$label]: writable false matches wc_save_product's kses_would_alter_existing", false === ( $wr['writable'] ?? null ) && 'kses_would_alter_existing' === ( $wr['reason'] ?? '' ) && 'kses_would_alter_existing' === $w['reason'], json_encode( array( $wr, $w['reason'] ) ) );
	$by = array();
	foreach ( $wr['fields'] ?? array() as $f ) {
		$by[ $f['field'] ] = $f['kinds'];
	}
	check( "R-1 product [$label]: field {$c[1]} has kind {$c[2]}", in_array( $c[2], $by[ $c[1] ] ?? array(), true ), json_encode( $wr ) );
}
check( 'R-1 product with problems in two fields reports both with tool-facing names (name, short_description)', isset( $by['name'], $by['short_description'] ) && in_array( 'removed_tag:script', $by['short_description'], true ), json_encode( $by ) );
$r = call( 'wc_get_product', array( 'id' => $pc ) );
$w = call( 'wc_save_product', array( 'id' => $pc, 'name' => 'Stool 2', 'expected_modified' => mod( $pc ) ) );
check( 'R-1 clean product → {writable:true} and wc_save_product succeeds', array( 'writable' => true ) === $dg_wr( $r ) && ! $w['error'], json_encode( array( $dg_wr( $r ), $w['text'] ) ) );

/* ---- no leakage ---- */
$dg_off();
$lk = raw_mk( 'Leak', '<p>x</p><iframe src="https://secret.example/x?token=abc123"></iframe><xss:svg onclick="alert(abc123)"><my_tag><p data_evil="secret.example"> <a href="https://secret.example/z?token=abc123" target="_blank" onclick="x()">l</a>', 'page', 'publish' );
$dg_on();
$wr   = $dg_wr( call( 'get_post', array( 'id' => $lk ) ) );
$json = json_encode( $wr );
$bad  = array();
foreach ( array( 'secret.example', 'token', 'abc123', '<', '>', '"https', 'http', '=' ) as $needle ) {
	if ( false !== strpos( $json, $needle ) ) {
		$bad[] = $needle;
	}
}
check( 'R-1 leakage: write_readiness never contains the URL, token, value, "<", "=" or "http"', array() === $bad && false === ( $wr['writable'] ?? true ), json_encode( array( $bad, $wr ) ) );
$k = $wr['fields'][0]['kinds'] ?? array();
check( 'R-1 leakage: odd tag/attribute names (xss:svg, my_tag, data_evil) become other; known names stay', in_array( 'removed_tag:other', $k, true ) && in_array( 'removed_attribute:other', $k, true ) && in_array( 'removed_tag:iframe', $k, true ) && in_array( 'removed_attribute:onclick', $k, true ), $json );
$bad = array();
foreach ( $k as $kind ) {
	if ( ! preg_match( '/^(removed_tag:[a-z][a-z0-9-]{0,31}|removed_attribute:[a-z][a-z0-9-]{0,31}|removed_attribute:(data|aria|on)-?\*|removed_tag:other|removed_attribute:other|added_rel_noopener|encoded_ampersand|encoded_lt_gt|unsafe_url_scheme|other)$/', $kind ) ) {
		$bad[] = $kind;
	}
}
check( 'R-1 every kind is in the closed vocabulary', array() === $bad && count( $k ) > 0, json_encode( $k ) );
$dg_off();
$long = str_repeat( 'a', 40 );
$lk2  = raw_mk( 'T', "<$long>x</$long>", 'page', 'publish' );
$GLOBALS['test_filters']['content_save_pre'] = function ( $v ) use ( $long ) { return str_replace( array( "<$long>", "</$long>" ), '', $v ); };
check( 'R-1 a 40-character tag name is not echoed (removed_tag:other)', array( 'removed_tag:other' ) === ( $dg_wr( call( 'get_post', array( 'id' => $lk2 ) ) )['fields'][0]['kinds'] ?? null ) );
// Closed vocabulary: a short, name-shaped token taken from the content is never echoed.
$lk3 = raw_mk( 'T', '<p>x</p><abc123secret>y</abc123secret><p data-token9f2=1 x-key77=2 aria-label=z onfoo1=3>z</p>', 'page', 'publish' );
$GLOBALS['test_filters']['content_save_pre'] = function ( $v ) {
	return str_replace( array( '<abc123secret>', '</abc123secret>', ' data-token9f2=1', ' x-key77=2', ' aria-label=z', ' onfoo1=3' ), '', $v ); // Unquoted: values arrive slashed.
};
$k3   = $dg_wr( call( 'get_post', array( 'id' => $lk3 ) ) )['fields'][0]['kinds'] ?? array();
$j3   = json_encode( $k3 );
check( 'R-1 leakage: a short token-like tag/attribute name is not echoed (only known HTML names, data-*, aria-*, on*)', false === strpos( $j3, 'abc123' ) && false === strpos( $j3, 'token9f2' ) && false === strpos( $j3, 'key77' ) && false === strpos( $j3, 'foo1' ) && in_array( 'removed_tag:other', $k3, true ) && in_array( 'removed_attribute:data-*', $k3, true ) && in_array( 'removed_attribute:aria-*', $k3, true ) && in_array( 'removed_attribute:on*', $k3, true ) && in_array( 'removed_attribute:other', $k3, true ), $j3 );
$dg_on();

// A content-supplied block name is not trusted metadata: a token may be embedded in it.
$dg_off();
$lk4 = raw_mk( 'T', '<!-- wp:private/tokenabc123 --><iframe src="https://example.invalid/"></iframe><!-- /wp:private/tokenabc123 -->', 'page', 'publish' );
$dg_on();
$wr4 = $dg_wr( call( 'get_post', array( 'id' => $lk4 ) ) );
check( 'R-1 leakage: unregistered content-supplied block names are withheld, including name-shaped tokens', false === ( $wr4['writable'] ?? null ) && false === strpos( json_encode( $wr4 ), 'tokenabc123' ) && ! isset( $wr4['fields'][0]['block'] ), json_encode( $wr4 ) );

/* ---- read-only: no write of any kind, no audit row, no snapshot ---- */
$state = function () {
	return serialize( array( $GLOBALS['posts'], $GLOBALS['meta'], $GLOBALS['options'], $GLOBALS['transients'] ?? array(), $GLOBALS['wpdb']->tables, $GLOBALS['wc_saves'] ?? array() ) );
};
$a0 = count( audit_rows() );
$s0 = snaps();
$st = $state();
foreach ( array( 'iframe in content', 'clean paragraph block', 'raw < in block JSON' ) as $label ) {
	$res = Kapp_MCP_Tools::get_post( array( 'id' => $dg_ids[ $label ] ) );
	check( "R-1 read-only [$label]: get_post leaves posts, meta, options, transients, tables untouched", ! is_wp_error( $res ) && isset( $res['write_readiness'] ) && $state() === $st );
}
foreach ( array( $pi, $pa, $pc ) as $pid2 ) {
	$res = Kapp_MCP_Woo::get_product( array( 'id' => $pid2 ) );
}
check( 'R-1 read-only: wc_get_product changes nothing either; no snapshot, no audit row', isset( $res['write_readiness'] ) && $state() === $st && snaps() === $s0 && count( audit_rows() ) === $a0 );
$r = call( 'get_post', array( 'id' => $dg_ids['iframe in content'] ) );
check( 'R-1 read-only: a get_post over MCP adds no audit row and no snapshot (reads are not audited)', ! $r['error'] && count( audit_rows() ) === $a0 && snaps() === $s0 );

/* ---- fail-safe ---- */
foreach ( array( 'Exception' => 'RuntimeException', 'Error' => 'Error' ) as $label => $class ) {
	$hooks = $GLOBALS['test_filters'];
	$GLOBALS['test_filters']['content_save_pre'] = function () use ( $class ) { throw new $class( 'diag-boom-secret' ); };
	$r  = call( 'get_post', array( 'id' => $dg_ids['clean paragraph block'] ) );
	$rp = call( 'wc_get_product', array( 'id' => $pc ) );
	$GLOBALS['test_filters'] = $hooks;
	check( "R-1 fail-safe: a $label inside the diagnostic → {writable:null, reason:diagnostic_failed}; the read still succeeds with its normal fields", ! $r['error'] && array( 'writable' => null, 'reason' => 'diagnostic_failed' ) === $dg_wr( $r ) && $dg_clean === $r['data']['content'] && get_post( $dg_ids['clean paragraph block'] )->post_title === $r['data']['title'] && mod( $dg_ids['clean paragraph block'] ) === $r['data']['modified_gmt'], $r['text'] );
	check( "R-1 fail-safe: same for wc_get_product ($label); the exception message is never echoed", ! $rp['error'] && array( 'writable' => null, 'reason' => 'diagnostic_failed' ) === $dg_wr( $rp ) && 'Stool 2' === $rp['data']['name'] && false === strpos( $rp['text'], 'diag-boom-secret' ) && false === strpos( $r['text'], 'diag-boom-secret' ), $rp['text'] );
}
$iw = $dg_ids['iframe in content'];
$wr = $dg_wr( call( 'get_post', array( 'id' => $iw ) ) );
check( 'R-1 fail-safe never loosens the write path: the iframe page reads as read-only and update_post still refuses it', false === ( $wr['writable'] ?? null ) && 'kses_would_alter_existing' === call( 'update_post', array( 'id' => $iw, 'title' => 'x', 'expected_modified' => mod( $iw ) ) )['reason'] );

/* ---- bounded cost ---- */
$dg_off();
$big_ok  = raw_mk( 'Big ok', str_repeat( '<p>x</p>', 100000 ), 'page', 'publish' );
$big_bad = raw_mk( 'Big', str_repeat( '<p>x</p>', 150000 ) . '<iframe src="https://e.example/"></iframe>', 'page', 'publish' );
$dg_on();
$t0  = microtime( true );
$ok  = $dg_wr( call( 'get_post', array( 'id' => $big_ok, 'max_chars' => 1000 ) ) );
$bad = $dg_wr( call( 'get_post', array( 'id' => $big_bad, 'max_chars' => 1000 ) ) );
check( 'R-1 size cap: more than 1,000,000 bytes → {writable:null, reason:too_large_to_diagnose}; an 800 KB clean page is still diagnosed', array( 'writable' => null, 'reason' => 'too_large_to_diagnose' ) === $bad && array( 'writable' => true ) === $ok, json_encode( array( $ok, $bad ) ) );
check( 'R-1 size cap: the write path is unaffected by the cap (still refuses the big iframe page)', 'kses_would_alter_existing' === $dg_refused( $big_bad ) );
check( 'R-1 bounded cost: the two large diagnostics finish in under 5 s', microtime( true ) - $t0 < 5, (string) ( microtime( true ) - $t0 ) );

/* ---- list tools and registry unchanged ---- */
$want = $READ;
sort( $want );
policy();
check( 'R-1 tool count unchanged: read-only policy lists exactly the 15 read tools', $want === ( function () { $n = listed(); sort( $n ); return $n; } )(), json_encode( listed() ) );
policy( 'content', 'woo' );
$lp = call( 'list_posts', array( 'post_type' => 'any' ) );
$lw = call( 'wc_list_products', array() );
check( 'R-1 not run in list tools: list_posts and wc_list_products carry no write_readiness', ! $lp['error'] && ! $lw['error'] && false === strpos( $lp['text'], 'write_readiness' ) && false === strpos( $lw['text'], 'write_readiness' ), substr( $lp['text'], 0, 200 ) );
$tools = Kapp_MCP_Tools::all();
check( 'R-1 the tool descriptions of get_post and wc_get_product mention write_readiness', false !== strpos( $tools['get_post']['desc'], 'write_readiness' ) && false !== strpos( $tools['wc_get_product']['desc'], 'write_readiness' ) );

$GLOBALS['test_filters'] = $dg_saved;

/* ======================== 0.2.0-beta.5: refuse rather than lose ======================== */
policy( 'content', 'publish', 'woo', 'settings', 'destructive' );
$b5_write = function ( $tool, $id, $args ) { return call( $tool, $args + array( 'id' => $id, 'expected_modified' => mod( $id ), 'confirm' => true ) ); };
/** An undo that a person has confirmed, whatever happened meanwhile. */
$b5_undo = function ( $r ) { $s = $r['data']['snapshot_id']; $snap = Kapp_MCP_Snapshots::load( $s ); return call( 'restore_snapshot', array( 'snapshot_id' => $s, 'expected_modified' => Kapp_MCP_Snapshots::token( $snap['kind'], (string) $snap['target'] ), 'confirm' => true ) ); };
$b5_old = function ( $r ) { unset( $GLOBALS['meta'][ $r['data']['snapshot_id'] ][ Kapp_MCP_Snapshots::HAD ] ); return $r; }; // As beta.4 left it.
$b5_is  = function ( $id ) { return get_post( $id )->post_status . '/' . get_post( $id )->post_password; };
$b5_set = function ( $id, $status, $password ) { get_post( $id )->post_status = $status; get_post( $id )->post_password = $password; };
foreach ( array( 'post' => array( 'update_post', 'title' ), 'product' => array( 'wc_save_product', 'name' ) ) as $kind => list( $tool, $text ) ) {
	$make = function ( $password = '', $status = 'publish' ) use ( $kind, $b5_set ) { $id = 'post' === $kind ? mk( 'B5' ) : mkproduct(); $b5_set( $id, $status, $password ); return $id; };
	$id = $make( 'pw' );
	$n  = snaps();
	$r  = $b5_write( $tool, $id, array( 'status' => 'private' ) );
	$d  = call( $tool, array( 'id' => $id, 'status' => 'private', 'expected_modified' => mod( $id ), 'dry_run' => true ) );
	check( "beta.5 a $kind with a password does not become private", 'forbidden' === $r['code'] && 'password_protected' === $r['reason'] && 'password_protected' === $d['reason'] && 'publish/pw' === $b5_is( $id ) && snaps() === $n, $r['text'] );
	$r = $b5_write( $tool, $id, array( 'status' => 'draft' ) );
	$u = $b5_undo( $r );
	check( "beta.5 a $kind with a password becomes a draft and comes back with it", ! $r['error'] && ! $u['error'] && 'publish/pw' === $b5_is( $id ), $u['text'] );
	$id = $make();
	$r  = $b5_write( $tool, $id, array( 'status' => 'private' ) );
	$u  = call( 'restore_snapshot', array( 'snapshot_id' => $r['data']['snapshot_id'], 'confirm' => true ) );
	check( "beta.5 a $kind without one becomes private and comes back, no question", ! $r['error'] && ! $u['error'] && 'publish/' === $b5_is( $id ), $u['text'] );
	foreach ( array( 'private', 'draft' ) as $now ) {
		$id = $make( 'pw' );
		$r  = $b5_write( $tool, $id, array( $text => 'mine' ) );
		$b5_set( $id, $now, '' ); // Somebody else made it private; WordPress dropped the password.
		$u = $b5_undo( $r );
		check( "beta.5 the undo of a $text does not publish a $kind ($now now) that lost its password", 'password_gone' === $u['reason'] && "$now/" === $b5_is( $id ) && false !== strpos( $u['text'], 'had a password when' ), $u['text'] );
		$b5_set( $id, $now, 'new' );
		$u = $b5_undo( $r );
		check( "beta.5 with a new password it does ($kind, $now now)", ! $u['error'] && 'publish/new' === $b5_is( $id ), $u['text'] );
	}
	$id = $make( '', 'private' );
	$r  = $b5_write( $tool, $id, array( 'status' => 'publish' ) );
	$b5_set( $id, 'publish', 'theirs' );
	$u = $b5_undo( $r );
	check( "beta.5 an undo to private does not drop a new password of a $kind", 'password_protected' === $u['reason'] && 'publish/theirs' === $b5_is( $id ), $u['text'] );
	$id = $make();
	$r  = $b5_old( $b5_write( $tool, $id, array( 'status' => 'private' ) ) );
	$u  = $b5_undo( $r );
	check( "beta.5 a snapshot of an older version of a $kind that is private now: refused, said why", 'password_gone' === $u['reason'] && 'private/' === $b5_is( $id ) && false !== strpos( $u['text'], 'older version' ), $u['text'] );
	$b5_set( $id, 'draft', '' );
	check( "beta.5 nor is it published from a draft ($kind)", 'password_gone' === $b5_undo( $r )['reason'] && 'draft/' === $b5_is( $id ) );
	$id = $make( '', 'draft' );
	$u  = $b5_undo( $b5_old( $b5_write( $tool, $id, array( 'status' => 'publish' ) ) ) );
	check( "beta.5 an older snapshot can still hide what is public now ($kind)", ! $u['error'] && 'draft/' === $b5_is( $id ), $u['text'] );
	check( "beta.5 and put back a $text", ! $b5_undo( $b5_old( $b5_write( $tool, $id, array( $text => 'mine' ) ) ) )['error'] );
}
$id = mk( 'B5' );
$b5_set( $id, 'publish', 'b5-made-up' );
$r = $b5_write( 'update_post', $id, array( 'title' => 'x' ) );
check( 'beta.5 the snapshot holds that there was a password, never which', array( 'password' ) === $GLOBALS['meta'][ $r['data']['snapshot_id'] ][ Kapp_MCP_Snapshots::HAD ] && false === strpos( print_r( array( base64_decode( get_post( $r['data']['snapshot_id'] )->post_content ), get_post( $r['data']['snapshot_id'] ), $GLOBALS['meta'][ $r['data']['snapshot_id'] ] ), true ), 'b5-made-up' ) );
$u = $b5_undo( $b5_old( $b5_write( 'delete_post', $id, array() ) ) );
check( 'beta.5 the undo of an older deletion brings the password back', ! $u['error'] && 'publish/b5-made-up' === $b5_is( $id ), $u['text'] );
$b5_set( $id, 'publish', '' );
$u = $b5_undo( $b5_old( $b5_write( 'delete_post', $id, array() ) ) );
check( 'beta.5 also without one', ! $u['error'] && 'publish/' === $b5_is( $id ), $u['text'] );
$r = $b5_old( $b5_write( 'update_post', $id, array( 'status' => 'private' ) ) );
wp_trash_post( $id );
check( 'beta.5 private and then in the trash is private', 'password_gone' === $b5_undo( $r )['reason'] && 'trash/' === $b5_is( $id ) );
$b5_set( $id, 'private', '' );
$s = Kapp_MCP_Snapshots::post( $id, 'b5' );
$b5_set( $id, 'publish', 'theirs' );
$r = Kapp_MCP_Snapshots::restore( $s, false );
check( 'beta.5 a rollback does not drop a password either', is_wp_error( $r ) && 'publish/theirs' === $b5_is( $id ) );
$b5_front = function ( $front, $posts ) { $GLOBALS['options'] = array( 'show_on_front' => $front || $posts ? 'page' : 'posts', 'page_on_front' => $front, 'page_for_posts' => $posts ) + $GLOBALS['options']; };
foreach ( array( 'front page' => 0, 'posts page' => 1, 'front page and the posts page' => 2 ) as $name => $i ) {
	$id = mk( 'B5', '<p>x</p>', 'page', 'publish' );
	$b5_front( 1 === $i ? 0 : $id, 0 === $i ? 0 : $id );
	$set = array_intersect_key( $GLOBALS['options'], Kapp_MCP_Snapshots::READING );
	$r   = $b5_write( 'delete_post', $id, array() );
	check( "beta.5 the $name is not deleted", 'forbidden' === $r['code'] && 'reading_setting' === $r['reason'] && false !== strpos( $r['text'], "This is the $name of the site" ) && 'publish' === get_post( $id )->post_status && array_intersect_key( $GLOBALS['options'], $set ) === $set, $r['text'] );
}
$b5_front( 0, 0 );
$r = call( 'create_post', array( 'title' => 'B5 home' ) );
$b5_front( 0, $r['data']['id'] );
$u = $b5_undo( $r );
check( 'beta.5 nor by the undo of its creation', 'reading_setting' === $u['reason'] && 'draft' === get_post( $r['data']['id'] )->post_status, $u['text'] );
$b5_front( 0, 0 );
$id = mk( 'B5', '<p>x</p>', 'page', 'publish' );
$u  = $b5_undo( $b5_write( 'delete_post', $id, array() ) );
check( 'beta.5 any other page: deleted and back, nothing to tell', ! $u['error'] && 'publish' === get_post( $id )->post_status && ! isset( $u['data']['warnings'] ), $u['text'] );
$b5_front( $id, 0 );
$u = $b5_undo( array( 'data' => array( 'snapshot_id' => $u['data']['undo_this_restore'] ) ) );
check( 'beta.5 nor by a redo of its deletion', 'reading_setting' === $u['reason'] && 'publish' === get_post( $id )->post_status, $u['text'] );
foreach ( array( false, true ) as $was_old ) {
	$b5_front( $id, 1 );
	$r = $b5_write( 'update_post', $id, array( 'title' => 'mine' ) );
	if ( $was_old ) { $b5_old( $r ); }
	wp_trash_post( $id );
	$u = $b5_undo( $r );
	check( 'beta.5 an undo that brings the front page back tells what is still missing' . ( $was_old ? ' (older snapshot)' : '' ), ! $u['error'] && 'publish' === get_post( $id )->post_status && 1 === preg_match( $was_old ? '/If the page was the front page of the site/' : '/The page was the front page of the site and is not any more/', $u['data']['warnings'][0] ?? '' ), $u['text'] );
}
$b5_front( $id, 1 );
$r = $b5_write( 'update_post', $id, array( 'title' => 'mine' ) );
wp_trash_post( $id );
$GLOBALS['update_tamper'] = function ( $p ) { $p->post_excerpt = 'other'; };
$u = $b5_undo( $r );
unset( $GLOBALS['update_tamper'] );
check( 'beta.5 told also when the undo is not complete', 'partial_failure' === $u['code'] && false !== strpos( json_decode( $u['text'], true )['error']['message'] ?? $u['text'], 'Settings → Reading' ), $u['text'] );
$b5_front( 0, 0 );
$id = mk( 'B5', '<p>x</p>', 'post', 'publish' );
$u  = $b5_undo( $b5_old( $b5_write( 'delete_post', $id, array() ) ) );
check( 'beta.5 a post cannot have been the front page', ! $u['error'] && ! isset( $u['data']['warnings'] ), $u['text'] );
$id = mkproduct();
$r  = $b5_write( 'wc_save_product', $id, array( 'regular_price' => '12.00' ) );
wp_trash_post( $id );
$u = $b5_undo( $r );
check( 'beta.5 an undo does not take a product out of the trash without its reviews', 'in_trash' === $u['reason'] && 'trash' === get_post( $id )->post_status && '12.00' === get_post_meta( $id, '_regular_price', true ), $u['text'] );
wp_untrash_post( $id );
$u = $b5_undo( $r );
check( 'beta.5 once a person has restored it, the undo works', ! $u['error'] && 'publish' === get_post( $id )->post_status && empty( $GLOBALS['comments_in_trash'][ $id ] ), $u['text'] );
wp_trash_post( $id );
$r = $b5_write( 'wc_save_product', $id, array( 'regular_price' => '13.00' ) );
$u = $b5_undo( $r );
check( 'beta.5 a price in the trash can change and come back', ! $r['error'] && ! $u['error'] && 'trash' === get_post( $id )->post_status, $u['text'] );
wp_untrash_post( $id );
$u = $b5_undo( $r );
check( 'beta.5 nor does an undo put a product into the trash', 'in_trash' === $u['reason'] && 'draft' === get_post( $id )->post_status, $u['text'] );

// What the snapshot holds was protected, whatever became of the password and the status since (B1-M1).
$b5_warned = function ( $u ) { return implode( ' ', $u['data']['warnings'] ?? array() ); };
$b5_body   = function ( $id ) { return get_post( $id )->post_content; };
$b5_quick  = function ( $r, $more = array() ) { return call( 'restore_snapshot', array( 'snapshot_id' => $r['data']['snapshot_id'], 'confirm' => true ) + $more ); };
foreach ( array( 'post' => array( 'update_post', 'content' ), 'product' => array( 'wc_save_product', 'description' ) ) as $kind => list( $tool, $text ) ) {
	$make = function ( $password = '', $status = 'publish' ) use ( $kind, $b5_set ) { $id = 'post' === $kind ? mk( 'B5', '<p>old</p>' ) : mkproduct(); get_post( $id )->post_content = '<p>old</p>'; $b5_set( $id, $status, $password ); return $id; };
	foreach ( array( 'publish', 'future', 'pending', 'auto-draft', 'draft', 'private' ) as $now ) {
		$id = $make( 'pw' );
		$r  = $b5_write( $tool, $id, array( $text => '<p>for everyone</p>' ) );
		$b5_set( $id, $now, '' );
		$q = $b5_quick( $r );
		$d = $b5_quick( $r, array( 'dry_run' => true ) );
		$u = $b5_undo( $r );
		check( "beta.5 a protected text does not come back to a $kind ($now now) without its password", array( 'password_gone', 'password_gone', 'password_gone' ) === array( $q['reason'], $d['reason'], $u['reason'] ) && "$now/" === $b5_is( $id ) && '<p>for everyone</p>' === $b5_body( $id ) && false !== strpos( $u['text'], 'Set a password in WordPress and repeat the undo' ), $u['text'] );
		$b5_set( $id, $now, 'new' );
		$u = $b5_undo( $r );
		check( "beta.5 with a password the text does ($kind, $now now)", ! $u['error'] && '' === $b5_warned( $u ) && 'publish/new' === $b5_is( $id ) && '<p>old</p>' === $b5_body( $id ), $u['text'] );
	}
	foreach ( array( 'draft', 'pending' ) as $was ) {
		$id = $make( 'pw', $was );
		$r  = $b5_write( $tool, $id, array( $text => '<p>mine</p>' ) );
		$b5_set( $id, $was, '' );
		$u = $b5_undo( $r );
		check( "beta.5 a $was of a $kind gets its text back, and the user learns that the password is gone", ! $u['error'] && '<p>old</p>' === $b5_body( $id ) && 1 === substr_count( $b5_warned( $u ), 'had a password when' ) && false !== strpos( $b5_warned( $u ), 'before the content is published' ), $u['text'] );
		$b5_set( $id, 'private', '' );
		check( "beta.5 from private it does not become a $was without the password ($kind)", 'password_gone' === $b5_undo( $r )['reason'] && 'private/' === $b5_is( $id ) );
	}
	$u = $b5_undo( $b5_write( $tool, $make(), array( $text => '<p>mine</p>' ) ) );
	check( "beta.5 nothing to say about a $kind that had no password", ! $u['error'] && '' === $b5_warned( $u ), $u['text'] );
	// Snapshots that do not say whether there was one.
	foreach ( array( 'publish' => '', 'future' => '', 'pending' => 'password_gone', 'auto-draft' => 'password_gone', 'draft' => 'password_gone' ) as $now => $want ) {
		$id = $make();
		$r  = $b5_old( $b5_write( $tool, $id, array( $text => '<p>mine</p>' ) ) );
		$b5_set( $id, $now, '' );
		get_post( $id )->post_modified_gmt = '2031-01-01 00:00:00'; // Somebody has saved it.
		$q = $b5_quick( $r );
		$u = $b5_undo( $r );
		check( "beta.5 an older snapshot of a published $kind that is $now now: " . ( $want ? $want : 'restored' ), $want === (string) $u['reason'] && (bool) $want === $u['error'] && '' === $b5_warned( $u ), $u['text'] );
		if ( ! $want ) {
			check( "beta.5 the question before it says that there may have been a password ($kind, $now now)", 'stale_revision' === $q['code'] && false !== strpos( $q['text'], 'does not say whether the content had a password' ) && false !== strpos( $q['text'], 'set it in WordPress first' ), $q['text'] );
		}
	}
	foreach ( array( 'draft', 'pending', 'future' ) as $was ) {
		$id = $make( '', $was );
		$r  = $b5_old( $b5_write( $tool, $id, array( $text => '<p>mine</p>' ) ) );
		$b5_set( $id, 'private', '' );
		check( "beta.5 an older snapshot does not turn a private $kind into $was", 'password_gone' === $b5_undo( $r )['reason'] && 'private/' === $b5_is( $id ) );
	}
	$b5_set( $id, 'draft', '' );
	check( "beta.5 nor put a draft of a $kind on schedule", 'password_gone' === $b5_undo( $r )['reason'] );
	$id = $make( '', 'private' );
	$r  = $b5_old( $b5_write( $tool, $id, array( $text => '<p>mine</p>' ) ) );
	$u = $b5_undo( $r );
	check( "beta.5 an older snapshot puts back a text of a private $kind", ! $u['error'] && 'private/' === $b5_is( $id ) && '<p>old</p>' === $b5_body( $id ), $u['text'] );
	$b5_set( $id, 'draft', '' );
	$u = $b5_undo( $r );
	check( "beta.5 but it makes a $kind private", ! $u['error'] && 'private/' === $b5_is( $id ), $u['text'] );
	// The rollback of a failed write.
	$id = $make( 'pw' );
	$s  = 'post' === $kind ? Kapp_MCP_Snapshots::post( $id, 'b5' ) : Kapp_MCP_Snapshots::product( wc_get_product( $id ), 'b5' );
	$b5_set( $id, 'publish', '' );
	get_post( $id )->post_content = '<p>written</p>';
	$u = Kapp_MCP_Snapshots::restore( $s, false );
	check( "beta.5 a rollback of a $kind does not show it without its password", is_wp_error( $u ) && 'password_gone' === $u->get_error_data()['reason'] && '<p>written</p>' === $b5_body( $id ) );
}
$id = mkproduct();
$s  = Kapp_MCP_Snapshots::product( wc_get_product( $id ), 'b5' );
wp_trash_post( $id );
$u = Kapp_MCP_Snapshots::restore( $s, false );
check( 'beta.5 a rollback takes no product out of the trash', is_wp_error( $u ) && 'in_trash' === $u->get_error_data()['reason'] && 'trash' === get_post( $id )->post_status );
$id = mk( 'B5', '<p>old</p>' );
$b5_set( $id, 'publish', 'pw' );
$r = $b5_write( 'update_post', $id, array( 'content' => '<p>for everyone</p>' ) );
$b5_set( $id, 'publish', '' );
wp_trash_post( $id );
check( 'beta.5 password removed, then into the trash: the undo does not publish the old text', 'password_gone' === $b5_undo( $r )['reason'] && 'trash/' === $b5_is( $id ) && '<p>for everyone</p>' === $b5_body( $id ) );
$id = mk( 'B5' );
$b5_set( $id, 'publish', '' );
$r = $b5_old( $b5_write( 'update_post', $id, array( 'title' => 'mine' ) ) );
$GLOBALS['meta'][ $id ]['_wp_trash_meta_status'] = array( 'publish' ); // As beta.4 left it when it took a post out of the trash.
$b5_set( $id, 'private', '' );
wp_trash_post( $id );
check( 'beta.5 the last note of the trash counts', array( 'publish', 'private' ) === $GLOBALS['meta'][ $id ]['_wp_trash_meta_status'] && 'password_gone' === $b5_undo( $r )['reason'] && 'trash/' === $b5_is( $id ) );
$r2 = $b5_old( $b5_write( 'update_post', $id, array( 'title' => 'mine 2' ) ) );
delete_post_meta( $id, '_wp_trash_meta_status' );
check( 'beta.5 in the trash without a note: may have been private', 'password_gone' === $b5_undo( $r )['reason'] );
$b5_set( $id, 'private', '' );
$u = $b5_undo( $r2 );
check( 'beta.5 private content can go back to the trash', ! $u['error'] && 'trash/' === $b5_is( $id ), $u['text'] );
// The redo of a deletion (B1-L3).
$id = mk( 'B5', '<p>x</p>', 'page', 'publish' );
$u  = $b5_undo( $b5_write( 'delete_post', $id, array() ) );
$b  = array( 'data' => array( 'snapshot_id' => $u['data']['undo_this_restore'] ) );
$GLOBALS['on_trash'] = fn() => false;
$t = $b5_quick( $b );
unset( $GLOBALS['on_trash'] );
check( 'beta.5 a redo whose move WordPress refuses is a failure', 'write_failed' === $t['code'] && 'publish/' === $b5_is( $id ), $t['text'] );
$t = $b5_undo( $b );
check( 'beta.5 the redo of a deletion moves the comments too and leaves the notes of WordPress', ! $t['error'] && 'trash/' === $b5_is( $id ) && ! empty( $GLOBALS['comments_in_trash'][ $id ] ) && array( 'publish' ) === $GLOBALS['meta'][ $id ]['_wp_trash_meta_status'], $t['text'] );
$t = $b5_undo( array( 'data' => array( 'snapshot_id' => $t['data']['undo_this_restore'] ) ) );
check( 'beta.5 and its undo brings them back', ! $t['error'] && 'publish/' === $b5_is( $id ) && empty( $GLOBALS['comments_in_trash'][ $id ] ), $t['text'] );
$GLOBALS['meta'][ $id ]['_wp_trash_meta_status'] = array( 'draft' ); // Left by a plain change of the status.
$t = $b5_undo( $b );
check( 'beta.5 no second note of WordPress', ! $t['error'] && 'trash/' === $b5_is( $id ) && array( 'draft' ) === $GLOBALS['meta'][ $id ]['_wp_trash_meta_status'], $t['text'] );
// Settings → Reading.
$id = mk( 'B5', '<p>x</p>', 'page', 'publish' );
$b5_front( $id, $id );
$u = $b5_undo( $b5_write( 'update_post', $id, array( 'status' => 'private' ) ) );
check( 'beta.5 a front page without a password can become private and come back', ! $u['error'] && '' === $b5_warned( $u ), $u['text'] );
$r = $b5_write( 'update_post', $id, array( 'title' => 'mine' ) );
wp_trash_post( $id );
$u = $b5_undo( $r );
check( 'beta.5 both missing settings are told', ! $u['error'] && false !== strpos( $b5_warned( $u ), 'The page was the front page and the posts page of the site' ), $u['text'] );
$b5_front( $id, 0 );
$r = $b5_write( 'update_post', $id, array( 'title' => 'mine 2' ) );
wp_trash_post( $id );
$GLOBALS['update_error_before_write'] = 'synthetic';
$u = $b5_undo( $r );
unset( $GLOBALS['update_error_before_write'] );
check( 'beta.5 the front page is named also when WordPress refuses the fields', 'partial_failure' === $u['code'] && false !== strpos( json_decode( $u['text'], true )['error']['message'] ?? $u['text'], 'Settings → Reading' ), $u['text'] );
$id = mk( 'B5', '<p>x</p>', 'page', 'draft' );
$b5_front( $id, 0 );
check( 'beta.5 a front page that is a draft is not deleted either', 'reading_setting' === $b5_write( 'delete_post', $id, array() )['reason'] );
$id = mk( 'B5', '<p>x</p>', 'page', 'publish' );
$b5_front( $id, $id );
$GLOBALS['options']['show_on_front'] = 'posts'; // The Customizer keeps the numbers.
$r = $b5_write( 'delete_post', $id, array() );
$u = $b5_undo( $r );
check( 'beta.5 a former front page can be deleted and comes back, nothing to tell', ! $r['error'] && ! $u['error'] && '' === $b5_warned( $u ) && 'publish/' === $b5_is( $id ), $u['text'] );
$b5_front( 0, 0 );
// Undo records: XML-RPC goes by the rights of the type, so there are none (MG-M1).
Kapp_MCP_Snapshots::register();
$type = $GLOBALS['post_types']['kapp_mcp_snapshot'] ?? array();
$all  = array( 'read', 'read_post', 'edit_post', 'delete_post', 'create_posts', 'publish_posts', 'read_private_posts', 'edit_posts', 'edit_others_posts', 'edit_private_posts', 'edit_published_posts', 'delete_posts', 'delete_others_posts', 'delete_private_posts', 'delete_published_posts' );
sort( $all );
$got = array_keys( $type['capabilities'] ?? array() );
sort( $got );
check( 'beta.5 nobody has a right to the undo records', $all === $got && array( 'do_not_allow' ) === array_values( array_unique( $type['capabilities'] ) ) && false === $type['map_meta_cap'] && array( false, false, false, false ) === array( $type['public'], $type['show_ui'], $type['show_in_rest'], $type['can_export'] ), json_encode( $type ) );

exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' no-trash 2>&1', $no_trash, $rc );
check( 'beta.4 a site without a trash: nothing is deleted for good (6 checks in a process of their own)', 0 === $rc && 6 === count( preg_grep( '/^PASS /', $no_trash ) ), implode( "\n     ", $no_trash ) );

echo "\n$count checks, " . ( $fails ? "$fails FAILED" : 'all passed' ) . "\n";
exit( $fails ? 1 : 0 );
