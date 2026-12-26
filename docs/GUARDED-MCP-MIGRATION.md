# Guarded MCP migration (beta.3 and newer)

This release keeps the internal kapp_mcp options, tables, snapshot type, agent-user selection, Application Password authentication and REST route. The two ZIPs contain the same plugin code with different folder/main-file names.

For a new staging install choose guarded-mcp-0.2.0-beta.4.zip. Existing installations in kapp-mcp must first update in place using wpMCP-0.2.0-beta.4.zip and WordPress’s “Replace current with uploaded” flow. Back up the database and plugin files first; do not uninstall to update.

To change folders after that safe update:

1. Install the guarded-mcp ZIP. Keep only one copy active. If activation is refused, deactivate the running copy first, then activate Guarded MCP.
2. Verify the agent user, unchanged write categories, existing snapshots/audit records and an old snapshot restore on staging. Reconnect the client; the REST URL is unchanged.
3. Delete the deactivated legacy copy only after its version is beta.3 or newer. Its safe uninstaller preserves the shared data while Guarded MCP remains installed. Alternatively remove only the old folder through a file manager/SFTP, which does not run uninstall.php.
4. Deleting the last installed copy (beta.3 or newer) performs final uninstall as documented. Deactivation removes nothing; native WordPress users and Application Passwords are not deleted by plugin uninstall.

An old beta.2 uninstaller erases shared data. The guard of an active beta.3 or newer copy blocks its deletion and shows safe steps, but an inactive plugin cannot protect against an old uninstaller. Never delete beta.2 through Plugins while both copies are inactive. Update it in place first. If a stale/forced active list contains both packages, the renamed entry yields to the active legacy entry; the admin notice identifies the copy that runs. Resolve the duplicate before using beta.3 features.

Source and unit checks do not prove a native migration. The install/upgrade/migration/rollback/uninstall release gates of the exact ZIP and independent review must pass before release. No WordPress.org submission is authorized; the owner’s verified Contributors username is still required.

Final uninstall verifies that no copy remains using fresh filesystem discovery. If discovery is uncertain, it stops without deleting shared data. Snapshot cleanup also stops on a refusal, database error or lack of progress, retaining the plugin files for a retry. Some earlier cleanup may already have completed: inspect the error, resolve the blocking filter or database issue, then retry or restore your independent backup. Uninstall is not an atomic database rollback.

Before activation, WordPress validates that no other copy is running, including when an old beta.2 package is activated from WP-CLI. Deactivate the running copy first. Directory enumeration and search access must both be available for final-copy discovery; uncertain filesystem access stops uninstall. Cleanup verifies orphan snapshot metadata through the native metadata deletion API and verifies option removal with checked database reads. A deletion veto retains the files for retry after the cause is resolved. Final uninstall on unsupported multisite installations is refused before data removal.
