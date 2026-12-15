# wpMCP 0.2.0-beta.1 release notes

Released: 2026-12-15

> **BETA. For SUPERVISED use only.**
> Test on a **staging copy** of your site first. Keep **independent backups** (host-level database and files). Snapshots made by the plugin are not backups.

wpMCP is a safe, self-hosted MCP plugin for WordPress + WooCommerce + Divi — read-only by default, scoped write permissions, preview/confirmation, snapshot before supported writes, rollback, conflict detection, audit log, no hosted relay.

This is the first public beta. By default nothing can write until a site administrator says so. An earlier 0.1.0 was an unreleased internal prototype; there is no upgrade path from it.

## What you should do

1. Install on **staging**, from the release ZIP (`wpMCP-0.2.0-beta.1.zip`). Check it against `wpMCP-0.2.0-beta.1.zip.sha256` on the release page.
2. Create a dedicated **Editor** or **Shop Manager** user, **designate it** as the agent user on *Settings → KAPP MCP* (until you do, every MCP request is refused), and create an Application Password for each client. Store the password in your keychain or secret manager, not in your shell profile; see the README's *Connect a client* (the client configurations there are examples that have not been tested).
3. Leave every write category off and try the read tools first.
4. Enable one write category at a time, for the shortest time you can, while you watch.
5. Keep your MCP client's tool approval prompts on. Read what you approve.
6. Check the audit log on *Settings → KAPP MCP* after each session.

The full agency workflow is in [CLIENT-STORE-SAFETY.md](CLIENT-STORE-SAFETY.md).

## Tested matrix

| Component | Tested on |
|---|---|
| WordPress | 7.1.5 |
| WooCommerce | 11.3.1 |
| PHP | 8.2 |
| Divi | 5.20.1 |
| Install | Clean install from the release ZIP |
| MCP protocol | A scripted HTTPS JSON-RPC client (curl or python): the full read, write, rollback and refusal tests |
| MCP client | Claude Code 2.1.339 over HTTP transport with `headersHelper`: connection, tool list and one read-only call only |
| Everything else | Untested. This includes Codex, ChatGPT and every other MCP client. |

The plugin requires WordPress 7.1 or newer and PHP 8.2 or newer.

### What the plugin does in this beta

- **Read-only by default.** Fifteen read tools work on a fresh install: site info, posts and pages, Divi outline and block inspection, Theme Builder, custom CSS, media list, WooCommerce product reads, allow-listed options and the snapshot list.
- **Opt-in write categories** set by a site administrator on *Settings → KAPP MCP*: `content`, `publish`, `woo`, `settings`, `destructive`.
- **One designated agent user** (recommended: Editor or Shop Manager), with WordPress capability checks on every write. Only that user can connect; administrators have no implicit access.
- **The agent's credential is confined to wpMCP.** The agent user's Application Passwords authenticate only on the wpMCP endpoint. Other REST routes answer `401` and XML-RPC refuses the login, so the credential cannot be used to go around the write policy. A local agent can usually read any credential on the same computer; this confinement and the write policy are what bound it.
- **Snapshot before every supported write**, read-back verification afterwards and rollback with `restore_snapshot`.
- **Preview** (`dry_run`) on every write, **confirmation** (`confirm: true`) on consequential ones.
- **Conflict detection** with `expected_modified`: no silent overwriting of a human edit.
- **An audit log** of every write attempt (dry runs excepted), shown on the settings page.
- **Rate limits** per user: 30 write calls per minute and 300 per hour, and a 5-minute lockout after 10 failed write calls in a row. Dry runs count towards the limits.
- **WooCommerce:** update an existing **simple** product's name, descriptions, status, regular and sale price, stock management, stock quantity and stock status, with validation and rollback.
- **Content safety:** agent-written content is filtered like an ordinary user's (no `unfiltered_html`). Before any save of a post, page, layout or product, the whole resulting record is checked, not only the changed fields; if WordPress filtering would change any field, nothing is written. `javascript:`, `vbscript:` and `data:text/html` URLs in block-comment attributes are refused, and Divi's raw page CSS meta is read-only.

## What is disabled

| Disabled | Why |
|---|---|
| `upload_media` | No undo; risk of active file uploads and outbound requests. |
| `wp_rest` | A generic route to many parts of WordPress. |
| `clear_cache` | A global cache flush. Writes already clear the cache of the post they change. |
| Product creation | `wc_save_product` updates only. |
| Permanent deletion | `delete_post` only moves to trash. |
| Bulk tools | None exist. |

Disabled tools are not listed and are refused if called. The code remains in the plugin but is unreachable.

## Known limitations

- **Snapshots are not backups.** Keep your own.
- **Confirmation is a two-step tool flow, not a human-only gate.** Rely on your MCP client's approval prompts.
- **Divi coverage is narrow.** Only Divi 5.20.1 was exercised. Content is checked for well-formed block markup and against the filtering and URL rules, not for how Divi renders it. Filtering may refuse Divi content that needs `unfiltered_html`.
- **Only simple products**; no variable products; no product creation; no SKU, category or image changes.
- **No media upload.**
- **No orders or customers tools**, and those post types are out of reach.
- **One designated agent user.** The write policy is site-wide; there are no per-credential scopes or expiry. Designating an administrator is possible but not recommended (the settings page warns).
- **Objects that WordPress filtering would change are read-only through wpMCP**, for every field: for example a page with an `<iframe>` or `<form>` an administrator saved, a raw `<` in block JSON, or a bare `&` in a title. Every wpMCP write to such an object is refused before any snapshot: a title-only, status-only or price-only change, a meta change, a block edit that would replace the offending markup, a trash or a restore. Edit those objects in WordPress.
- **Restores that move an object into or out of the trash** (including undoing a `create_post`) need the `destructive` category.
- **Settings writes (options and Additional CSS) need `manage_options`**, so with WordPress's default roles the recommended Editor or Shop Manager user cannot make them.
- **Everything a tool returns goes to your AI provider.** Don't connect a site whose content you can't share with that provider.
- Side effects outside the database (emails, webhooks, other plugins' reactions to a save) are not undone.
- `site_info` reveals the user login, active plugins with versions and the PHP version.
- **Markup checks have gaps.** Option values and Additional CSS are not covered by the whole-record check, and URL schemes are not checked inside Divi 4-style shortcode attributes. `update_post` and `wc_save_product` can move a trashed object back to draft without the `destructive` category.
- The audit log can be viewed (last 50 entries) but not exported.
- Tested only with a clean install. Upgrading from an earlier build, other WordPress or PHP versions, multisite and other builders are untested.

The full list is in the [README](../README.md#limitations).

## Internal names

This release keeps the legacy `kapp_mcp` / `kapp-mcp` identifiers: the plugin folder, options, tables, REST route `/wp-json/kapp-mcp/v1/mcp`, hooks and tool names, and the *Settings → KAPP MCP* menu label. See the [README](../README.md#internal-names).

## Reporting problems

Report bugs as [GitHub issues](https://github.com/Karolis01/wpMCP/issues), with versions and redacted logs. Report **security** problems privately through [GitHub private vulnerability reporting](https://github.com/Karolis01/wpMCP/security/advisories/new), as described in [SECURITY.md](../SECURITY.md).
