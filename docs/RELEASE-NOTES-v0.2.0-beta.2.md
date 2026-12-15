# wpMCP 0.2.0-beta.2 release notes

Released: 2026-12-15

> **BETA. For SUPERVISED use only.**
> Test on a **staging copy** of your site first. Keep **independent backups** (host-level database and files). Snapshots made by the plugin are not backups. wpMCP is not claimed to be production-ready, and it is not safe to leave an AI agent running unsupervised on a live site.

A maintenance beta. It fixes one bug that affected 0.2.0-beta.1 and tightens several checks found in the 0.2.0-beta.1 security reviews. Nothing in this release loosens the write policy, and the defaults are unchanged: read-only until a site administrator enables a write category, with `settings` and `destructive` off.

## Upgrade if you run 0.2.0-beta.1

**The write lockout did not work on most sites.** The 5-minute lockout after 10 consecutive failed write calls was never applied on sites without a persistent object cache, which covers most shared hosting. WordPress returns the stored value as a string there, and the check expected a number. The per-minute (30) and per-hour (300) write limits were not affected, and every refused write was still refused and audited. Fixed in this release and verified on a site without an object cache.

To upgrade: *Plugins → Add New → Upload Plugin*, choose `wpMCP-0.2.0-beta.2.zip`, then **Replace current with uploaded**. Settings, write policy, agent user, snapshots and audit log are kept. Check the ZIP against `wpMCP-0.2.0-beta.2.zip.sha256` first.

## Changes

**Fixed**
- **Write lockout without an object cache:** see above.
- **Dry runs no longer reset the failure counter.** Only a real (non-dry-run) success resets it, so refused writes mixed with dry runs still reach the lockout.

**Tightened**
- **Un-trashing needs `destructive`.** Taking a trashed post or product out of the trash with `update_post` or `wc_save_product` needs the `destructive` category (and the right to delete it), as `restore_snapshot` already did. Dry runs are refused too.
- **Unsafe URLs in shortcode attributes are refused.** A shortcode attribute value that starts with `javascript:`, `vbscript:` or `data:text/html`, for example `[et_pb_button button_url="javascript:…"]`, is refused with `unsafe_url_scheme`.
- **A Custom CSS restore also checks the CSS stored now.** It is refused if that CSS is one WordPress filtering would change, because the restore could not then be undone.
- **WooCommerce rolls back on PHP errors too.** A PHP `Error` thrown during a WooCommerce product save now triggers the automatic rollback, like any failed save.

**Made visible**
- **Audit log failures show an admin notice.** If the audit table is missing or the last insert failed, administrators see an error notice in wp-admin. Writes are not refused. A failed table creation is retried.

**Documentation**
- **Tested clients are stated exactly** (below).
- **ChatGPT is documented as not supported.** OpenAI's custom MCP connectors offer only OAuth or no authentication, and wpMCP needs an Application Password.
- **New for testers:** issue forms for Divi compatibility, WooCommerce, documentation and beta test reports, and a [beta-testing checklist](BETA-TESTING.md) with the triage order.

## Tested matrix

| Component | Tested on |
|---|---|
| WordPress | 7.1.5 |
| WooCommerce | 11.3.1 |
| PHP | 8.2 |
| Divi | 5.20.1 (fixture suites and earlier real-Divi gates; see the release proof) |
| Install | Clean install from the release ZIP, and upgrade from the 0.2.0-beta.1 ZIP |
| MCP protocol | A scripted HTTPS JSON-RPC client (curl or python): the full read, write, rollback and refusal tests |
| MCP client: Claude Code 2.1.339 | HTTP transport with `headersHelper`: connection, tool list and one read-only call only, against 0.2.0-beta.1 |
| MCP client: Codex CLI 0.167.2 | README configuration (`env_http_headers`): connection, tool list, one read-only call and refused writes, against 0.2.0-beta.1. Driven through Codex's MCP client without a model turn, so **agent-driven use through Codex is untested**. |
| ChatGPT | **Not supported:** cannot authenticate (OAuth or no authentication only). |
| Everything else | Untested. This includes WordPress 7.2, other WooCommerce, PHP or Divi versions, multisite, other builders and other MCP clients. |

The plugin requires WordPress 7.1 or newer and PHP 8.2 or newer. The MCP and tool layer used by the client tests is unchanged between 0.2.0-beta.1 and 0.2.0-beta.2.

## Known limitations (unchanged unless noted)

- **Snapshots are not backups.** Keep your own.
- **Confirmation is a two-step tool flow, not a human-only gate.** Rely on your MCP client's approval prompts.
- **Objects that WordPress filtering would change are read-only through wpMCP.** For example, a page with an `<iframe>` an administrator saved, a raw `<` in block JSON, or a bare `&` in a title. Every write to such an object is refused before any snapshot. Edit those objects in WordPress.
- **Divi coverage is narrow.** Only Divi 5.20.1 was exercised. Divi 4 shortcodes are untested; this release only adds the URL-scheme check for shortcode attribute values.
- **Only simple WooCommerce products, update only.** No media upload. No orders or customers tools.
- **Option values are not markup-checked.** Settings writes need an administrator-level agent user, which is not recommended.
- **Everything a tool returns goes to your AI provider.**
- **The audit log is not a hard gate.** If it can't record, writes still go ahead; administrators now see a warning.

The full list is in the [README](../README.md#limitations).

## Internal names

Unchanged: the plugin folder `kapp-mcp/`, options, tables, the REST route `/wp-json/kapp-mcp/v1/mcp`, hooks, tool names and the *Settings → KAPP MCP* menu label. See the [README](../README.md#internal-names).

## Reporting problems

- **Bugs:** [GitHub issues](https://github.com/Karolis01/wpMCP/issues), using the issue forms.
- **Security problems:** report them privately through [GitHub private vulnerability reporting](https://github.com/Karolis01/wpMCP/security/advisories/new). See [SECURITY.md](../SECURITY.md).
