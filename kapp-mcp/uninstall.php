<?php
/**
 * KAPP MCP uninstall.
 *
 * While any KAPP connection row exists, or
 * when that cannot be proven with a direct checked read, uninstall refuses with
 * wp_die() before anything is dropped; delete_plugins() then stops before
 * deleting the plugin files. Otherwise both grants tables and the schema
 * version option are removed.
 *
 * Then this site's undo snapshots (kapp_mcp_snapshot records), the
 * audit log table and the write-policy / agent-user options are deleted. On
 * multisite only the current site is cleaned (multisite is unsupported in v0.2).
 * Deactivation deletes nothing.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * @package Kapp_MCP
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/core/class-kapp-mcp-scopes.php';
require_once __DIR__ . '/includes/core/class-kapp-mcp-grants-store.php';
require_once __DIR__ . '/includes/class-kapp-mcp-guard.php';
require_once __DIR__ . '/includes/class-kapp-mcp-audit.php';

Kapp_MCP_Grants_Store::uninstall();
Kapp_MCP_Audit::purge_site();
