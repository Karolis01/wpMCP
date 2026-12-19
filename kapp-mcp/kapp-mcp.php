<?php
/**
 * Plugin Name:       Guarded MCP
 * Plugin URI:        https://github.com/Karolis01/wpMCP
 * Description:       Beta MCP server for supervised use (formerly wpMCP): lets an MCP client (e.g. Claude Code) read this site, and — only for the write categories a site administrator enables — edit posts, pages, Divi 5 layouts, selected settings and simple WooCommerce products, with undo snapshots, previews and an audit log. Read-only by default. No external service.
 * Version:           0.2.0-beta.3
 * Requires at least: 7.1
 * Requires PHP:      8.2
 * Author:            Karolis Juzulenas
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       guarded-mcp
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

defined( 'ABSPATH' ) || exit;

// A forced/stale active_plugins list can load guarded-mcp before an old kapp-mcp
// that predates duplicate guards. Yield to that active legacy entry before it
// loads, otherwise the old entry would redeclare our classes later in the loop.
if ( ! defined( 'KAPP_MCP_VERSION' ) && 'guarded-mcp.php' === basename( __FILE__ )
	&& in_array( 'kapp-mcp/kapp-mcp.php', (array) get_option( 'active_plugins', array() ), true )
	&& is_file( WP_PLUGIN_DIR . '/kapp-mcp/kapp-mcp.php' ) ) {
	if ( ! class_exists( 'Kapp_MCP_Copies', false ) ) {
		require_once __DIR__ . '/includes/class-kapp-mcp-copies.php';
	}
	Kapp_MCP_Copies::inert( __FILE__ );
	return;
}

// Another copy of this plugin (folder kapp-mcp/ or guarded-mcp/) already runs in this
// request: both declare the same classes and share the same data, so this copy stays
// inert and refuses activation.
if ( defined( 'KAPP_MCP_VERSION' ) ) {
	if ( ! class_exists( 'Kapp_MCP_Copies', false ) ) {
		require_once __DIR__ . '/includes/class-kapp-mcp-copies.php';
	}
	Kapp_MCP_Copies::inert( __FILE__ );
	return;
}

define( 'KAPP_MCP_VERSION', '0.2.0-beta.3' );
define( 'KAPP_MCP_DIR', __DIR__ );
define( 'KAPP_MCP_FILE', __FILE__ );

require_once __DIR__ . '/includes/core/class-kapp-mcp-auth.php';
Kapp_MCP_Auth::register();

// grants storage schema (activation + admin_init gate only; not wired to requests).
require_once __DIR__ . '/includes/core/class-kapp-mcp-scopes.php';
require_once __DIR__ . '/includes/core/class-kapp-mcp-grants-store.php';
Kapp_MCP_Grants_Store::register( __FILE__ );

require_once __DIR__ . '/includes/class-kapp-mcp-schema.php';
require_once __DIR__ . '/includes/class-kapp-mcp-policy.php';
require_once __DIR__ . '/includes/class-kapp-mcp-guard.php';
require_once __DIR__ . '/includes/class-kapp-mcp-audit.php';
require_once __DIR__ . '/includes/class-kapp-mcp-snapshots.php';
require_once __DIR__ . '/includes/class-kapp-mcp-blocks.php';
require_once __DIR__ . '/includes/class-kapp-mcp-diagnostics.php';
require_once __DIR__ . '/includes/class-kapp-mcp-tools.php';
require_once __DIR__ . '/includes/class-kapp-mcp-divi.php';
require_once __DIR__ . '/includes/class-kapp-mcp-woo.php';
require_once __DIR__ . '/includes/class-kapp-mcp-server.php';
require_once __DIR__ . '/includes/class-kapp-mcp-admin.php';
if ( ! class_exists( 'Kapp_MCP_Copies', false ) ) {
	require_once __DIR__ . '/includes/class-kapp-mcp-copies.php';
}

// Audit table on activation and, after updates without reactivation, on admin_init.
if ( function_exists( 'register_activation_hook' ) ) {
	register_activation_hook( __FILE__, array( 'Kapp_MCP_Audit', 'ensure_table' ) );
}
// Deactivation intentionally removes nothing (settings, snapshots and the audit log stay).

add_action( 'init', array( 'Kapp_MCP_Snapshots', 'register' ) );
add_action( 'rest_api_init', array( 'Kapp_MCP_Server', 'register_routes' ) );
add_action( 'admin_menu', array( 'Kapp_MCP_Admin', 'register' ) );
add_action( 'admin_init', array( 'Kapp_MCP_Admin', 'admin_init' ) );
add_action( 'admin_notices', array( 'Kapp_MCP_Admin', 'audit_notice' ) );
Kapp_MCP_Copies::register();
add_action( 'admin_post_kapp_mcp_save_settings', array( 'Kapp_MCP_Admin', 'save' ) );
