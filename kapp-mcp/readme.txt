=== Guarded MCP ===
Tags: mcp, ai, woocommerce, divi, rollback
Requires at least: 7.1
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.2.0-beta.5
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Self-hosted MCP server for AI clients: read-only by default, opt-in scoped writes, preview, snapshots, rollback and audit log. Beta.

== Description ==

**Beta. For supervised use only. Test on a staging copy first and keep independent backups. This beta is not claimed to be production-ready.**

Guarded MCP (formerly wpMCP) turns your WordPress site into a Model Context Protocol (MCP) server. An AI client connects with a normal WordPress Application Password. By default it can only **read**. A site administrator can then switch on individual write categories.

**What it does**

* Read-only stored-content diagnostics on get_post and wc_get_product: field, fixed markup kinds, byte offsets and known/registered block names. No raw markup or attribute values. Diagnostic failure or >1 MB returns unknown; write permissions and policy are checked separately.

* Read-only by default. A fresh install exposes read tools only.
* Opt-in write categories (content, publish, WooCommerce, settings, destructive), all off by default, set by an administrator on the settings page and never by an MCP tool.
* One designated agent user with its own Application Password. Only that user can connect; administrators have no implicit access. Use an Editor or Shop Manager, not an Administrator.
* The agent user's Application Passwords work only on the Guarded MCP endpoint. WordPress refuses them on core REST and XML-RPC, so they cannot be used to go around the write policy.
* Writes to posts, pages, layouts and products are refused, with nothing saved, if WordPress filtering would change any field of the saved record.
* A snapshot before every supported write, read-back verification afterwards, and rollback.
* Preview (`dry_run`) and confirmation (`confirm`) for writes, and conflict detection so a human edit is not silently overwritten.
* An audit log of every write attempt (dry runs excepted) on the settings page.
* Reads and edits Divi 5 block markup, reads Theme Builder layouts and custom CSS, lists media, and updates simple WooCommerce products (name, descriptions, status, prices, stock).

**What it does not do**

* Snapshots are **not backups**. Keep your own.
* It does not upload media, work with orders or customers, edit variable products or create products.
* Divi coverage is narrow: only Divi 5.20.1 was exercised.
* Confirmation is a two-step tool flow, not a human-only gate. Rely on your MCP client's approval prompts.
* One designated agent user. The write policy applies to the whole site.
* Pages, posts or products whose stored markup WordPress filtering would change (for example an iframe saved by an administrator) cannot be edited through wpMCP. Edit them in WordPress.
* An AI agent running on your computer can usually read any credential stored there. The endpoint-only Application Password and the write policy are what bound it.

**Privacy.** Everything a tool returns is sent to the AI provider behind your MCP client. Do not connect a site whose content you cannot share with that provider.

**External services.** In this beta the plugin makes no outbound requests: the only code that can fetch a URL, `upload_media`, is disabled and unreachable. It has no hosted relay or telemetry. Your own MCP client connects to your site and, separately, to its AI provider.

wpMCP is not affiliated with or endorsed by WordPress, the WordPress Foundation or Automattic, nor by Divi or Elegant Themes. All product names and trademarks belong to their owners.

== Installation ==

1. For a new install, upload `guarded-mcp-0.2.0-beta.5.zip` through **Plugins → Add New → Upload Plugin**, or place its `guarded-mcp` folder in `wp-content/plugins/`, and activate it. Your site must use HTTPS. Existing `kapp-mcp` installs must FIRST update in place with `wpMCP-0.2.0-beta.5.zip` using "Replace current with uploaded"; do not uninstall to update. Follow the migration section before switching folders or deleting a copy.
2. Create a dedicated user with the **Editor** or **Shop Manager** role.
3. Go to **Settings → Guarded MCP**, choose that user as the agent user and save. Leave all write categories off. Until an agent user is designated, every MCP request is refused.
4. Create an Application Password for that user under **Users → (agent user) → Edit**.
5. Configure your MCP client with the endpoint shown on the settings page and an `Authorization` header built from the Application Password, kept in your OS keychain or a secret manager rather than your shell profile. See the project README for client configuration: Claude Code (tested for connection and a read-only call) and Codex (MCP connection tested with Codex CLI 0.167.2).

== Security ==

wpMCP gives an AI agent access to your site, so report vulnerabilities privately (see the FAQ). Treat everything the agent reads as untrusted, keep your MCP client's approval prompts on, and revoke the agent user's Application Password when you stop using it.

== Uninstall ==

Deactivating removes nothing. Update copies older than beta.3 to this version before deleting either copy. Deleting the last copy removes its snapshots, audit log, options, tables and rate-limit transients. It does not reverse changes the agent made to your content, and it does not remove Application Passwords: revoke them under **Users → (agent user) → Edit**. Take a backup first if you want to keep the audit log.

== Frequently Asked Questions ==

= Is it read-only? =

Yes, until a site administrator enables a write category on the settings page.

= Can I undo a change? =

Supported writes take a snapshot first and can be restored with `restore_snapshot`. This is not a backup and does not undo side effects outside the database.

= Which clients work? =

Claude Code 2.1.339 over HTTP with `headersHelper` was tested for connection, tool list, a read-only call and one agent-driven session (dry run, write and restore of a draft page title). The full read, write, rollback and refusal tests used a scripted HTTPS JSON-RPC client. Codex CLI 0.167.2's MCP client was tested for connection, tool list, one read-only call and refused writes, without a model turn; agent-driven use through Codex is untested. ChatGPT's custom MCP connectors currently offer only OAuth or no authentication, so ChatGPT cannot connect to wpMCP, which requires an Application Password.

= Does it work with Divi 5? =

Divi 5.20.1 is the only Divi version exercised. Other Divi versions, including Divi 4, are untested.

= What does uninstalling remove? =

Deactivating removes nothing. Update copies older than beta.3 to this version before deleting either copy. Deleting the last copy removes its snapshots, audit log, options, tables and rate-limit transients. It does not remove Application Passwords. Revoke those under **Users → (the agent user) → Edit → Application Passwords**.

= How do I report a security issue? =

Privately, through GitHub private vulnerability reporting: https://github.com/Karolis01/wpMCP/security/advisories/new . Public issues (https://github.com/Karolis01/wpMCP/issues) are only for non-sensitive reports.

== Changelog ==

= 0.2.0-beta.5 =
* An undo could show a password-protected page, post or product, or its old text, without its password. Such a change to private, and such an undo, are now refused.
* Editors and Shop managers could read, change and delete the undo records of the plugin through XML-RPC, including option values that only administrators may see. Nobody can now.
* Undoing the deletion of the front page or posts page did not bring back the setting under Settings → Reading. The deletion is now refused.
* A new status for something in the trash, and an undo that would move a product into or out of the trash, are refused: its comments or reviews stayed in the trash.

= 0.2.0-beta.4 =
* Fixes a clean-up of old undo snapshots that could permanently delete other old private posts or pages. It happened only on a site where a plugin or theme adds post types to queries that name one, and which held 2,000 or more snapshots and private posts together.
* On a site whose trash is disabled (`EMPTY_TRASH_DAYS` is 0) the undo of `create_post`, and the clean-up after a failed `create_post`, deleted the new post permanently. The undo is now refused and a failed create leaves the post where it is and names it.

= 0.2.0-beta.3 =
* Renames the plugin to Guarded MCP, adds read-only content diagnostics and preserves shared data when removing one of two updated copies.

= 0.2.0-beta.2 =
* An administrator now sees a warning when the audit log is not recording (missing table or failed insert). Writes are not refused.
* Only a real (non-dry-run) write resets the consecutive-failure counter.
* The 5-minute write lockout after 10 consecutive failures now also applies on sites without a persistent object cache (it was not enforced there).
* Taking a trashed post or product out of the trash with `update_post` or `wc_save_product` needs the `destructive` category.
* Shortcode attribute values that start with `javascript:`, `vbscript:` or `data:text/html` are refused.
* A user restore of a Custom CSS snapshot is refused when the currently stored CSS would be changed by WordPress filtering.
* A PHP error inside the WooCommerce save now triggers the automatic rollback.
* Readme: corrected which MCP clients were tested (Claude Code 2.1.339; Codex CLI 0.167.2 MCP connection); ChatGPT cannot connect (OAuth or no authentication only).

= 0.2.0-beta.1 =
* Read-only by default; opt-in write categories.
* One designated agent user (no implicit administrator access) and capability checks.
* The agent user's Application Passwords work only on the Guarded MCP endpoint.
* Whole-record filtering check before every save of a post, page, layout or product.
* Snapshot, verify and rollback for supported writes.
* Preview, confirmation and conflict detection.
* Audit log and rate limits.
* Disabled `upload_media`, `wp_rest` and `clear_cache`.
* WooCommerce: update-only, simple products, restricted fields.

== Upgrade Notice ==

= 0.2.0-beta.5 =
An undo could show password-protected content without its password, and Editors could read the undo records. Update before you use any write tool. Back up first.

= 0.2.0-beta.4 =
Fixes two cases in which posts could be deleted permanently. Update before you use any write tool. Back up first.

= 0.2.0-beta.3 =
Update kapp-mcp in place with the legacy ZIP before switching folders. Back up first and follow the migration instructions before deleting any copy.

= 0.2.0-beta.2 =
Maintenance beta. Fixes the 5-minute write lockout on sites without a persistent object cache, and tightens several checks (un-trashing needs the destructive category, unsafe URLs in shortcode attributes are refused). Supervised use only; test on staging first.

= 0.2.0-beta.1 =
Beta, for supervised use only. Test on staging first. All write tools are off until a site administrator enables a category.

== Guarded MCP migration ==

The guarded-mcp ZIP is for new installs. Existing kapp-mcp installs should FIRST update in place with the wpMCP-0.2.0-beta.5 ZIP. Both packages share settings, agent user, snapshots and audit log; they differ only in folder/main-file names. Then install guarded-mcp, deactivate kapp-mcp, activate guarded-mcp and verify the saved data. Delete the old copy only after it has the safe uninstaller of beta.3 or newer, or remove its folder through a file manager without running its old uninstaller. Never delete an old beta.2 copy through Plugins while both copies are inactive: its old code cannot be protected by an inactive new plugin. Final uninstall of the last copy deletes this plugin data; WordPress users and their Application Passwords remain native WordPress data. Keep independent backups.
