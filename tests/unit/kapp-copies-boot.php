<?php
/**
 * The renamed entry must yield before an older, unguarded active legacy copy.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */
$root = sys_get_temp_dir() . '/kapp-copy-boot-' . bin2hex( random_bytes( 8 ) );
mkdir( $root );
mkdir( $root . '/guarded-mcp' );
mkdir( $root . '/guarded-mcp/includes' );
mkdir( $root . '/kapp-mcp' );
$src = dirname( __DIR__, 2 ) . '/kapp-mcp';
copy( $src . '/kapp-mcp.php', $root . '/guarded-mcp/guarded-mcp.php' );
copy( $src . '/includes/class-kapp-mcp-copies.php', $root . '/guarded-mcp/includes/class-kapp-mcp-copies.php' );
file_put_contents( $root . '/kapp-mcp/kapp-mcp.php', '<?php define("KAPP_MCP_VERSION", "0.2.0-beta.2");' );
define( 'ABSPATH', $root . '/' );
define( 'WP_PLUGIN_DIR', $root );
$GLOBALS['boot_hooks'] = array();
function get_option( $name, $default = false ) { return 'active_plugins' === $name ? array( 'guarded-mcp/guarded-mcp.php', 'kapp-mcp/kapp-mcp.php' ) : $default; }
function add_action( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['boot_hooks'][ $hook ][] = $callback; }
function plugin_basename( $file ) { return substr( $file, strlen( WP_PLUGIN_DIR ) + 1 ); }
function register_activation_hook( $file, $callback ) { $GLOBALS['boot_activation'] = $callback; }
try {
	require $root . '/guarded-mcp/guarded-mcp.php';
	$early = ! defined( 'KAPP_MCP_VERSION' ) && ! class_exists( 'Kapp_MCP_Auth', false ) && ! isset( $GLOBALS['boot_hooks']['rest_api_init'] );
	echo ( $early ? 'PASS' : 'FAIL' ) . " renamed entry yields before booting its pipeline\n";
	require $root . '/kapp-mcp/kapp-mcp.php';
	$legacy = '0.2.0-beta.2' === KAPP_MCP_VERSION && is_callable( $GLOBALS['boot_activation'] ) && isset( $GLOBALS['boot_hooks']['admin_notices'] );
	echo ( $legacy ? 'PASS' : 'FAIL' ) . " legacy entry can load next; inert-copy notice and activation refusal retained\n";
} finally {
	unlink( $root . '/guarded-mcp/guarded-mcp.php' );
	unlink( $root . '/guarded-mcp/includes/class-kapp-mcp-copies.php' );
	unlink( $root . '/kapp-mcp/kapp-mcp.php' );
	rmdir( $root . '/guarded-mcp/includes' );
	rmdir( $root . '/guarded-mcp' );
	rmdir( $root . '/kapp-mcp' );
	rmdir( $root );
}
exit( $early && $legacy ? 0 : 1 );
