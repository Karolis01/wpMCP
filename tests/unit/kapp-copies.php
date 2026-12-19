<?php
/**
 * Duplicate-copy refusal and uninstall preservation contracts. WordPress stubs;
 * native activation/migration/final-uninstall proof is a separate release gate.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */
$root = sys_get_temp_dir() . '/kapp-copies-' . bin2hex( random_bytes( 8 ) );
mkdir( $root );
foreach ( array( 'kapp-mcp', 'guarded-mcp' ) as $dir ) {
	mkdir( $root . '/' . $dir );
	file_put_contents( $root . '/' . $dir . '/' . $dir . '.php', '<?php // Owned synthetic plugin entry.' );
}
define( 'ABSPATH', $root . '/' );
define( 'WP_PLUGIN_DIR', $root );
define( 'KAPP_MCP_DIR', $root . '/guarded-mcp' );
define( 'KAPP_MCP_FILE', $root . '/guarded-mcp/guarded-mcp.php' );
define( 'KAPP_MCP_VERSION', '0.2.0-beta.2' ); // Represents a copy already loaded.
$GLOBALS['copy_plugins'] = array(
	'kapp-mcp/kapp-mcp.php'       => array( 'Version' => '0.2.0-beta.2' ),
	'guarded-mcp/guarded-mcp.php' => array( 'Version' => '0.2.0-beta.3' ),
);
$GLOBALS['copy_admin'] = true;
$GLOBALS['copy_ajax'] = false;
$GLOBALS['copy_hooks'] = array();
$GLOBALS['copy_activation'] = array();
$GLOBALS['copy_state'] = array( 'agent_user' => 7, 'categories' => array(), 'snapshots' => array( 11, 12 ), 'audit' => array( 17 ) );
class WP_Error { public $code; public function __construct($code,$message){$this->code=$code;} }
class Copy_Test_Stop extends RuntimeException {}
function plugin_basename( $file ) { global $root; return 0 === strpos( $file, $root . '/' ) ? substr( $file, strlen( $root ) + 1 ) : basename( dirname( $file ) ) . '/' . basename( $file ); }
function get_plugins() { return $GLOBALS['copy_plugins']; }
function get_plugin_data( $file, $markup = true, $translate = true ) { return $GLOBALS['copy_plugins'][ plugin_basename( $file ) ] ?? array(); }
function current_user_can( $cap ) { return $GLOBALS['copy_admin']; }
function get_current_screen() { return (object) array( 'id' => 'plugins' ); }
function esc_html( $text ) { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $text ) { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function add_action( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['copy_hooks'][ $hook ][] = $callback; }
function register_activation_hook( $file, $callback ) { $GLOBALS['copy_activation'][ $file ] = $callback; }
function wp_die( $message, $title = '', $args = array() ) { $GLOBALS['copy_die'] = array( $message, $title, $args ); throw new Copy_Test_Stop( 'stopped' ); }
function wp_doing_ajax() { return $GLOBALS['copy_ajax']; }
function wp_send_json_error( $data ) { $GLOBALS['copy_json'] = $data; throw new Copy_Test_Stop( 'ajax stopped' ); }
$fail = 0;
$count = 0;
function copies_check( $name, $ok ) { global $fail, $count; ++$count; if ( ! $ok ) { ++$fail; } echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . "\n"; }
define( 'WP_UNINSTALL_PLUGIN', 'kapp-mcp/kapp-mcp.php' );
require dirname( __DIR__, 2 ) . '/kapp-mcp/includes/class-kapp-mcp-copies.php';
try {
	$before = serialize( $GLOBALS['copy_state'] );
	$original_error = new WP_Error('existing', 'existing');
	copies_check( 'activation preserves an existing requirement failure', $original_error === Kapp_MCP_Copies::activation_requirements($original_error, 'kapp-mcp/kapp-mcp.php') );
	copies_check( 'activation permits unrelated plugins and own entry', true === Kapp_MCP_Copies::activation_requirements(true, 'other/other.php') && true === Kapp_MCP_Copies::activation_requirements(true, 'guarded-mcp/guarded-mcp.php') );
	$activation_refusal = Kapp_MCP_Copies::activation_requirements(true, 'kapp-mcp/kapp-mcp.php');
	copies_check( 'activation refuses another copy before its PHP can load', $activation_refusal instanceof WP_Error && 'kapp_mcp_duplicate_copy' === $activation_refusal->code );

	copies_check( 'running copy uses the actual renamed entry file', 'guarded-mcp/guarded-mcp.php' === Kapp_MCP_Copies::running() );
	copies_check( 'only the other existing copy is listed', array( 'kapp-mcp/kapp-mcp.php' => '0.2.0-beta.2' ) === Kapp_MCP_Copies::others() );
	chmod( $root . '/kapp-mcp', 0444 );
	try {
		copies_check( 'readable but unsearchable survivor is unknown, never absent', null === Kapp_MCP_Copies::others() );
		try { require dirname( __DIR__, 2 ) . '/kapp-mcp/uninstall.php'; copies_check( 'unsearchable survivor refuses cleanup', false ); }
		catch ( Copy_Test_Stop $e ) { copies_check( 'unsearchable survivor stops uninstall with shared state intact', false !== strpos( $GLOBALS['copy_die'][0], 'installed copies could not be verified' ) && $before === serialize( $GLOBALS['copy_state'] ) ); }
	} finally { chmod( $root . '/kapp-mcp', 0755 ); }
	$saved_inventory = $GLOBALS['copy_plugins'];
	$GLOBALS['copy_plugins'] = array();
	copies_check( 'stale negative inventory cannot hide a canonical survivor', isset( Kapp_MCP_Copies::others()['kapp-mcp/kapp-mcp.php'] ) );
	require dirname( __DIR__, 2 ) . '/kapp-mcp/uninstall.php';
	copies_check( 'stale negative inventory cannot allow shared data purge', ! class_exists( 'Kapp_MCP_Audit', false ) && ! class_exists( 'Kapp_MCP_Grants_Store', false ) );
	$GLOBALS['copy_plugins'] = $saved_inventory;
	mkdir( $root . '/custom-copy' );
	file_put_contents( $root . '/custom-copy/guarded-mcp.php', '<?php // Synthetic custom folder.' );
	$GLOBALS['copy_plugins'] = array();
	copies_check( 'fresh discovery also finds a survivor in a noncanonical folder', isset( Kapp_MCP_Copies::others()['custom-copy/guarded-mcp.php'] ) );
	unlink( $root . '/custom-copy/guarded-mcp.php' ); rmdir( $root . '/custom-copy' );
	$GLOBALS['copy_plugins'] = $saved_inventory;
	copies_check( 'ordinary unrelated plugin is not a copy', ! Kapp_MCP_Copies::is_copy( 'example/example.php' ) && ! Kapp_MCP_Copies::is_copy( 'kapp-mcp.php' ) );
	copies_check( 'beta.2 and unknown uninstallers are unsafe; beta.3 and newer are safe', ! Kapp_MCP_Copies::safe_uninstaller( '' ) && ! Kapp_MCP_Copies::safe_uninstaller( '0.2.0-beta.2' ) && Kapp_MCP_Copies::safe_uninstaller( '0.2.0-beta.3' ) && Kapp_MCP_Copies::safe_uninstaller( '0.2.1' ) );
	try { Kapp_MCP_Copies::guard_uninstall( 'kapp-mcp/kapp-mcp.php' ); copies_check( 'old destructive uninstaller is stopped', false ); }
	catch ( Copy_Test_Stop $e ) { copies_check( 'old destructive uninstaller is stopped before any shared data change', 409 === $GLOBALS['copy_die'][2]['response'] && $before === serialize( $GLOBALS['copy_state'] ) ); }
	$GLOBALS['copy_ajax'] = true;
	try { Kapp_MCP_Copies::guard_uninstall( 'kapp-mcp/kapp-mcp.php' ); copies_check( 'AJAX deletion stopped', false ); }
	catch ( Copy_Test_Stop $e ) { copies_check( 'AJAX deletion reports a clear refusal and leaves shared state intact', 'kapp_mcp_shared_data' === $GLOBALS['copy_json']['errorCode'] && $before === serialize( $GLOBALS['copy_state'] ) ); }
	$GLOBALS['copy_ajax'] = false;
	ob_start(); Kapp_MCP_Copies::notice(); $notice = ob_get_clean();
	copies_check( 'old copy notice gives in-place update and manual folder removal steps', false !== strpos( $notice, 'Do not delete' ) && false !== strpos( $notice, 'Replace current with uploaded' ) && false !== strpos( $notice, 'SFTP' ) );
	$GLOBALS['copy_admin'] = false;
	ob_start(); Kapp_MCP_Copies::notice(); Kapp_MCP_Copies::inert_notice(); $notice = ob_get_clean();
	copies_check( 'non-administrators receive no installed-copy details', '' === $notice );
	$GLOBALS['copy_admin'] = true;
	$GLOBALS['copy_plugins']['kapp-mcp/kapp-mcp.php']['Version'] = '0.2.0-beta.3';
	Kapp_MCP_Copies::guard_uninstall( 'kapp-mcp/kapp-mcp.php' );
	copies_check( 'new safe uninstaller is permitted without changing shared state', $before === serialize( $GLOBALS['copy_state'] ) );
	require dirname( __DIR__, 2 ) . '/kapp-mcp/uninstall.php';
	copies_check( 'actual uninstall.php returns before loading purge services while another copy exists', ! class_exists( 'Kapp_MCP_Audit', false ) && ! class_exists( 'Kapp_MCP_Grants_Store', false ) && $before === serialize( $GLOBALS['copy_state'] ) );
	unlink( $root . '/kapp-mcp/kapp-mcp.php' );
	copies_check( 'stale cached plugin metadata does not count as another installed copy', array() === Kapp_MCP_Copies::others() );
	file_put_contents( $root . '/kapp-mcp/kapp-mcp.php', '<?php // Owned synthetic plugin entry.' );
	require dirname( __DIR__, 2 ) . '/kapp-mcp/kapp-mcp.php';
	copies_check( 'second bootstrap stays inert without loading a second server/auth pipeline', ! class_exists( 'Kapp_MCP_Server', false ) && ! class_exists( 'Kapp_MCP_Auth', false ) && ! isset( $GLOBALS['copy_hooks']['rest_api_init'] ) && 1 === count( $GLOBALS['copy_activation'] ) );
	try { call_user_func( reset( $GLOBALS['copy_activation'] ) ); copies_check( 'duplicate activation refused', false ); }
	catch ( Copy_Test_Stop $e ) { copies_check( 'duplicate activation is refused with safe switching instructions', false !== strpos( $GLOBALS['copy_die'][0], 'Deactivate that copy first' ) && $before === serialize( $GLOBALS['copy_state'] ) ); }
	rename( $root, $root . '-unavailable' );
	try {
		copies_check( 'unavailable plugin directory is uncertain, never an empty inventory', null === Kapp_MCP_Copies::others() );
		try { require dirname( __DIR__, 2 ) . '/kapp-mcp/uninstall.php'; copies_check( 'uncertain uninstall refuses', false ); }
		catch ( Copy_Test_Stop $e ) { copies_check( 'uncertain inventory refuses uninstall before services or state changes', false !== strpos( $GLOBALS['copy_die'][0], 'installed copies could not be verified' ) && ! class_exists( 'Kapp_MCP_Audit', false ) && $before === serialize( $GLOBALS['copy_state'] ) ); }
	} finally { rename( $root . '-unavailable', $root ); }

} finally {
	foreach ( array( 'kapp-mcp', 'guarded-mcp' ) as $dir ) {
		$file = $root . '/' . $dir . '/' . $dir . '.php';
		if ( file_exists( $file ) ) { unlink( $file ); }
		rmdir( $root . '/' . $dir );
	}
	rmdir( $root );
}
echo "$count checks, $fail failed; native migration/final uninstall remain separate release gates\n";
exit( $fail ? 1 : 0 );
