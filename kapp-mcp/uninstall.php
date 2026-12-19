<?php
/**
 * Guarded MCP uninstall.
 *
 * While any KAPP connection row exists, or
 * when that cannot be proven with a direct checked read, uninstall refuses with
 * wp_die() before anything is dropped; delete_plugins() then stops before
 * deleting the plugin files. Otherwise snapshot cleanup must complete before tables and options
 * are removed. A refused or failed cleanup stops deletion of the plugin files;
 * some earlier cleanup may already have completed. Retrying is safe.
 *
 * Then this site's undo snapshots (kapp_mcp_snapshot records), the
 * audit log table and the write-policy / agent-user options are deleted. Final cleanup refuses unsupported multisite installations before data removal.
 * Deactivation deletes nothing.
 *
 * Two copies (v0.2.0-beta.3+): the GitHub folder kapp-mcp/ and the WordPress.org
 * folder guarded-mcp/ use the same data. While another copy stays installed this
 * uninstaller removes nothing, so deleting one copy never erases the data the
 * other uses. Deleting the last copy is the final uninstall and removes the data.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * @package Kapp_MCP
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! class_exists( 'Kapp_MCP_Copies', false ) ) {
	require_once __DIR__ . '/includes/class-kapp-mcp-copies.php';
}
$kapp_mcp_others = Kapp_MCP_Copies::others( (string) WP_UNINSTALL_PLUGIN );
if ( null === $kapp_mcp_others ) {
	wp_die( 'Guarded MCP was not uninstalled: installed copies could not be verified. Nothing was removed. Restore access to the plugin directories and retry.', 'Guarded MCP', array( 'response' => 500 ) );
}
if ( $kapp_mcp_others ) {
	return; // Another copy stays installed and uses this data: keep it.
}

// Final cleanup is supported only on a single site; never infer network cleanup.
if ( is_multisite() ) {
	wp_die( 'Guarded MCP was not uninstalled: final cleanup on multisite is unsupported. No shared data was removed.', 'Guarded MCP', array( 'response' => 500 ) );
}

require_once __DIR__ . '/includes/core/class-kapp-mcp-scopes.php';
require_once __DIR__ . '/includes/core/class-kapp-mcp-grants-store.php';
require_once __DIR__ . '/includes/class-kapp-mcp-guard.php';
require_once __DIR__ . '/includes/class-kapp-mcp-audit.php';

Kapp_MCP_Grants_Store::assert_uninstall_allowed();
Kapp_MCP_Audit::purge_site();
Kapp_MCP_Grants_Store::uninstall();
