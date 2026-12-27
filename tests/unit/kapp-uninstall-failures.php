<?php
/** Snapshot cleanup fault regressions; real audit code, simulated WordPress/DB.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */
define( 'ABSPATH', __DIR__ . '/' );
class Cleanup_Stop extends RuntimeException {}
function wp_die( $message, $title = '', $args = array() ) { throw new Cleanup_Stop( $message ); }
function wp_delete_post( $id, $force = false ) {
    if ( 'veto' === $GLOBALS['mode'] || ( 'partial' === $GLOBALS['mode'] && 2 === (int) $id ) ) { return false; }
    if ( 'lie' !== $GLOBALS['mode'] ) { unset( $GLOBALS['snapshots'][$id] ); if ( 'meta-veto' !== $GLOBALS['mode'] ) { unset( $GLOBALS['meta'][$id]); } }
    return (object) array( 'ID' => $id );
}
function delete_metadata_by_mid( $type, $id ) { if ( 'meta-veto' === $GLOBALS['mode'] ) { return false; } unset( $GLOBALS['meta'][$id] ); return true; }
function delete_option( $name ) { unset( $GLOBALS['options'][$name] ); return true; }
function get_option( $name, $default = false ) { return $GLOBALS['options'][$name] ?? $default; }
class Cleanup_DB {
    public $postmeta = 'wp_postmeta'; public $prefix = 'wp_'; public $posts = 'wp_posts'; public $options = 'wp_options';
    public $last_error = ''; public $last_result = array(); public $drops = 0;
    public function esc_like( $text ) { return addcslashes( $text, '_%\\' ); }
    public function prepare( $sql, ...$args ) { foreach ( $args as $arg ) { $sql = preg_replace( '/%[si]/', "'" . $arg . "'", $sql, 1 ); } return $sql; }
    public function get_col( $sql ) { return array_keys( $GLOBALS['snapshots'] ); }
    public function query( $sql ) {
        $this->last_error = ''; $this->last_result = array();
        if ( 0 === strpos( $sql, 'SELECT ID FROM wp_posts' ) ) {
            if ( 'read-fail' === $GLOBALS['mode'] ) { $this->last_error = 'synthetic read failure'; return false; }
            if ( 'empty-query' === $GLOBALS['mode'] ) { return false; }
            $this->last_result = array_map( function ( $id ) { return (object) array( 'ID' => $id ); }, array_keys( $GLOBALS['snapshots'] ) );
            return count( $this->last_result );
        }
        if ( 0 === strpos( $sql, 'SELECT m.meta_id AS ID FROM wp_postmeta' ) ) {
            foreach ( array( '_kapp_kind', '_kapp_target', '_kapp_post_type', '_kapp_after', '_kapp_had' ) as $key ) { if ( false === strpos( $sql, "'$key'" ) ) { throw new RuntimeException( "Orphans of $key are not looked for" ); } }
            $this->last_result = array_map( function ( $id ) { return (object) array( 'ID' => $id ); }, array_keys( $GLOBALS['meta'] ) ); return count( $this->last_result );
        }
        if ( 0 === strpos( $sql, 'DROP TABLE' ) ) {
            if ( 'drop-fail' === $GLOBALS['mode'] ) { return false; }
            ++$this->drops; return true;
        }
        if ( 0 === strpos( $sql, 'SELECT option_name FROM wp_options' ) ) { return 0; }
        if ( 0 === strpos( $sql, 'DELETE FROM wp_options' ) ) { return 0; }
        throw new RuntimeException( 'Unexpected cleanup SQL' );
    }
}
require dirname( __DIR__, 2 ) . '/kapp-mcp/includes/class-kapp-mcp-guard.php';
require dirname( __DIR__, 2 ) . '/kapp-mcp/includes/class-kapp-mcp-audit.php';
$failed = 0;
foreach ( array( 'veto', 'partial', 'lie', 'read-fail', 'empty-query', 'drop-fail', 'meta-veto', 'success' ) as $mode ) {
    $GLOBALS['mode'] = $mode;
    $GLOBALS['snapshots'] = array( 1 => true, 2 => true );
    $GLOBALS['meta'] = array( 1 => true, 2 => true );
    $GLOBALS['options'] = array( Kapp_MCP_Guard::POLICY_OPTION => 'retained', Kapp_MCP_Guard::AGENT_OPTION => 7 );
    $GLOBALS['wpdb'] = new Cleanup_DB(); $stopped = false;
    try { Kapp_MCP_Audit::purge_site(); } catch ( Cleanup_Stop $error ) { $stopped = true; }
    $ok = 'success' === $mode ? ! $stopped && ! $GLOBALS['snapshots'] && ! $GLOBALS['meta'] && ! $GLOBALS['options'] : $stopped && isset( $GLOBALS['options'][Kapp_MCP_Guard::POLICY_OPTION] ) && 0 === $GLOBALS['wpdb']->drops;
    if ( 'partial' === $mode ) { $ok = $ok && ! isset( $GLOBALS['snapshots'][1] ) && isset( $GLOBALS['snapshots'][2] ); }
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . "cleanup $mode\n"; $failed += $ok ? 0 : 1;
    if ('meta-veto' === $mode) {
        $GLOBALS['mode']='success'; Kapp_MCP_Audit::purge_site();
        $retried=empty($GLOBALS['meta']) && empty($GLOBALS['snapshots']) && empty($GLOBALS['options']);
        echo ($retried?'PASS ':'FAIL ')."orphan metadata retry after parent snapshots are gone\n";$failed += $retried?0:1;
    }
}
exit( $failed ? 1 : 0 );
