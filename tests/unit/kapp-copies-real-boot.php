<?php
/** Real physical beta.3 source copies, isolated PHP process per load order.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */
if ( ! isset( $argv[1] ) ) {
    $failed = 0;
    foreach ( array( 'renamed-first', 'legacy-first' ) as $order ) {
        $process = proc_open( array( PHP_BINARY, __FILE__, $order ), array( 1 => STDOUT, 2 => STDERR ), $pipes );
        $failed += 0 === proc_close( $process ) ? 0 : 1;
    }
    exit( $failed ? 1 : 0 );
}
$root = sys_get_temp_dir() . '/kapp-real-boot-' . bin2hex( random_bytes( 8 ) );
mkdir( $root );
$source = dirname( __DIR__, 2 ) . '/kapp-mcp';
foreach ( array( 'kapp-mcp', 'guarded-mcp' ) as $folder ) {
    $iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $source, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
    mkdir( $root . '/' . $folder );
    foreach ( $iterator as $item ) {
        $relative = substr( $item->getPathname(), strlen( $source ) + 1 );
        if ( 'kapp-mcp.php' === $relative ) { $relative = $folder . '.php'; }
        $target = $root . '/' . $folder . '/' . $relative;
        if ( $item->isDir() ) { mkdir( $target ); } else { copy( $item->getPathname(), $target ); }
    }
}
register_shutdown_function( function () use ( $root ) {
    $iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
    foreach ( $iterator as $item ) { $item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() ); }
    rmdir( $root );
} );
define( 'ABSPATH', $root . '/' );
define( 'WP_PLUGIN_DIR', $root );
$GLOBALS['hooks'] = array();
$GLOBALS['activation'] = array();
function get_option( $name, $default = false ) { return 'active_plugins' === $name ? array( 'guarded-mcp/guarded-mcp.php', 'kapp-mcp/kapp-mcp.php' ) : $default; }
function add_action( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['hooks'][$hook][] = $callback; }
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { add_action( $hook, $callback, $priority, $args ); }
function register_activation_hook( $file, $callback ) { $GLOBALS['activation'][$file][] = $callback; }
function plugin_basename( $file ) { return substr( $file, strlen( WP_PLUGIN_DIR ) + 1 ); }
function current_user_can( $cap ) { return true; }
function esc_html( $text ) { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function wp_die( $message, $title = '', $args = array() ) { throw new RuntimeException( $message, $args['response'] ?? 0 ); }
$order = array( 'guarded-mcp/guarded-mcp.php', 'kapp-mcp/kapp-mcp.php' );
if ( 'legacy-first' === $argv[1] ) { $order = array_reverse( $order ); }
foreach ( $order as $file ) { require $root . '/' . $file; }
$ok = 'kapp-mcp/kapp-mcp.php' === Kapp_MCP_Copies::running() && 1 === count( $GLOBALS['hooks']['rest_api_init'] ) && 1 === count( $GLOBALS['hooks']['application_password_did_authenticate'] );
ob_start(); Kapp_MCP_Copies::inert_notice(); $notice = ob_get_clean();
$ok = $ok && false !== strpos( $notice, 'Only kapp-mcp/kapp-mcp.php runs' );
try { Kapp_MCP_Copies::refuse_activation(); $ok = false; } catch ( RuntimeException $e ) { $ok = $ok && 409 === $e->getCode(); }
echo ( $ok ? 'PASS ' : 'FAIL ' ) . $argv[1] . " actual beta.3 copies: single pipeline, correct identity, notice, activation refusal\n";
exit( $ok ? 0 : 1 );
