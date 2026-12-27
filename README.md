# Guarded MCP

> Safe, self-hosted MCP plugin for WordPress + WooCommerce + Divi — read-only by default, scoped write permissions, preview/confirmation, snapshot before supported writes, rollback, conflict detection, audit log, no hosted relay.

**Status: 0.2.0-beta.5 — BETA, for supervised use only.** Try it on a staging copy first and keep independent backups. It is not a substitute for a backup. It is not claimed to be production-ready, and it is not safe to leave an AI agent running unsupervised on a live site. See [Limitations](#limitations).

![Earlier wpMCP fixture demo: a read-only start, a previewed change, a snapshot and an undo](docs/media/demo.gif)

*Earlier fixture demo (the settings label predates Guarded MCP; if the image does not load): a fresh install is read-only. After a site administrator ticks one write category, the agent shows a preview of a change, applies it with a snapshot taken first, and the change can be undone with `restore_snapshot`.*

Guarded MCP (formerly wpMCP) is a WordPress plugin that turns your site into a [Model Context Protocol](https://modelcontextprotocol.io) (MCP) server. An AI client connects to it with a normal WordPress Application Password and can read your pages, Divi 5 layouts, Theme Builder templates, a few allow-listed settings, and WooCommerce products. After you opt in, it can also make a small set of supervised changes.

- **Read-only until you say otherwise.** A fresh install exposes only read tools.
- **Self-hosted.** Your AI client talks straight to your site. There is no wpMCP service, relay or account in between.
- **Reversible where it counts.** Every supported write takes a snapshot first and checks the result afterwards. If the check fails, wpMCP tries to restore the snapshot, and you can restore it yourself with `restore_snapshot`.

## Requirements

- WordPress **7.1 or newer** and PHP **8.2 or newer**.
- **HTTPS** on the site (plain HTTP is refused, apart from the development-only loopback opt-in described under [Development](#development)).
- Administrator access to install the plugin and to change its settings.
- WooCommerce is needed only for the WooCommerce tools (they answer `not_found` when it is not active).

See the [tested matrix](#tested-matrix) for what has actually been exercised.

## Install (under five minutes)

Do this on **staging**.

1. Download `guarded-mcp-0.2.0-beta.5.zip` and `guarded-mcp-0.2.0-beta.5.zip.sha256` from the [beta.5 release](https://github.com/Karolis01/wpMCP/releases) and check the ZIP against the checksum:
   ```sh
   shasum -a 256 -c guarded-mcp-0.2.0-beta.5.zip.sha256   # or: sha256sum -c guarded-mcp-0.2.0-beta.5.zip.sha256
   ```
2. **Install:** *Plugins → Add New → Upload Plugin*, choose the ZIP, then **Activate**. The new-install plugin folder is `guarded-mcp/`. Existing `kapp-mcp/` installations must first use the legacy-folder update ZIP and follow the [migration steps](docs/GUARDED-MCP-MIGRATION.md); do not uninstall to update.
3. **Create a dedicated agent user:** *Users → Add New*. Use role **Editor** (content) or **Shop Manager** (content + WooCommerce). Do not use an Administrator.
4. **Designate it:** *Settings → Guarded MCP*, pick that user as the agent user and save. Leave every write category unchecked. Until an agent user is designated, **every** MCP request is refused, administrators included; only the designated user can connect.
5. **Create an Application Password** for that user: *Users → (agent user) → Edit → Application Passwords*, name it after the client (for example `claude-code-laptop`). Copy it once. WordPress never shows it again.
6. **Connect a client** (next section).

If the client gets `401`, your host may be stripping the `Authorization` header. If it gets `403` over plain HTTP, that is intended: the endpoint requires HTTPS. A `403` with `kapp_mcp_no_agent_user` or `kapp_mcp_forbidden` means no agent user is designated, or the client is using a different user's password.

The agent user's Application Passwords work **only** on the wpMCP endpoint. On any other REST route WordPress answers `401` (`kapp_mcp_agent_password_confined`). On XML-RPC the login is refused with an XML-RPC fault (HTTP 200, not `401`). Logging in to wp-admin with that user's normal password is not affected.

The endpoint is `https://your-site.example.com/wp-json/kapp-mcp/v1/mcp`. The settings page shows the exact URL for your site.

## Connect a client

**Tested clients:** Claude Code 2.1.339 (HTTP transport with `headersHelper`). It connected, listed the tools and made a read-only `site_info` call. In one agent-driven session against 0.2.0-beta.2 on WordPress 7.2, with only `content` enabled, it read a draft page, previewed a title change with `dry_run`, applied it with `expected_modified` and undid it with `restore_snapshot`. That session ran non-interactively, so the allowed-tools list stood in for the approval prompt. The full read, write, rollback and refusal tests used a scripted HTTPS JSON-RPC client (curl or python). Codex CLI 0.167.2's MCP client, with the configuration below, connected, listed the 15 read tools, made a read-only `site_info` call and had direct write calls refused by the default policy, against a local test site; that test drove the client's MCP connection directly, with no model turn, so agent-driven use through Codex is untested. ChatGPT cannot currently connect (see below).

Handle the agent user's Application Password **in your own terminal**, never through an AI agent or a chat.

**Be realistic about what this protects.** An AI agent that runs on your computer with shell or file access can usually read any credential stored there: config files, environment variables, and keychain items your user account can unlock. Assume the agent can read this password. What bounds the damage is that the password **works only on the wpMCP endpoint** (core REST answers `401` and XML-RPC refuses the login) and that the **write policy** limits what wpMCP will do.

Do not put the credential in your shell profile, and do not export it in a shell that the agent itself can use.

Store `username:application-password` once in your OS keychain or secret manager. On macOS (it prompts for the value):

```sh
security add-generic-password -s wpmcp-staging -a "$USER" -w
```

### Claude Code — tested with 2.1.339 (connection, read-only call, one agent-driven write and rollback)

Create a helper script that prints the header as JSON, for example `~/.config/wpmcp/wpmcp-headers.sh` (mode 700; use its absolute path in the configuration below):

```sh
#!/bin/sh
printf '{"Authorization":"Basic %s"}' "$(security find-generic-password -s wpmcp-staging -w | tr -d '\n' | base64 | tr -d '\n')"
```

Point Claude Code at it with `headersHelper` in `.mcp.json` in your project (or in your user MCP configuration):

```json
{
  "mcpServers": {
    "wpmcp": {
      "type": "http",
      "url": "https://staging.example.com/wp-json/kapp-mcp/v1/mcp",
      "headersHelper": "/path/to/wpmcp-headers.sh"
    }
  }
}
```

Claude Code runs the helper when it connects (for a project's `.mcp.json`, only after you trust that folder). The secret is then not in a config file or in the environment of the shells Claude Code starts. Ask for `site_info` to confirm the connection. Keep Claude Code's per-tool approval prompts on for this server. If a staging site uses a certificate from a private CA, start Claude Code with `NODE_EXTRA_CA_CERTS` pointing at that CA certificate; do not disable TLS verification.

### Codex — MCP connection tested with Codex CLI 0.167.2 (no model-driven use)

Codex reads the header from an environment variable. Set it for the Codex process only, not in your shell profile:

```sh
WPMCP_AUTHORIZATION="Basic $(security find-generic-password -s wpmcp-staging -w | tr -d '\n' | base64 | tr -d '\n')" codex
```

Add to `~/.codex/config.toml`:

```toml
[mcp_servers.wpmcp]
url = "https://staging.example.com/wp-json/kapp-mcp/v1/mcp"
env_http_headers = { Authorization = "WPMCP_AUTHORIZATION" }

[shell_environment_policy]
exclude = ["WPMCP_AUTHORIZATION"]
```

The `exclude` keeps the variable out of the commands Codex runs. Even so, assume the agent can read the credential (see above). Keep Codex's approval prompts on for this server. If a staging site uses a certificate from a private CA, set `CODEX_CA_CERTIFICATE` to that CA certificate for the Codex process; do not disable TLS verification.

### ChatGPT — not supported (untested)

As of December 2026, OpenAI's documentation lists only **OAuth** or **no authentication** for custom MCP servers in ChatGPT (Business and Enterprise/Edu plans, web), and says ChatGPT cannot present custom API keys. wpMCP requires a WordPress Application Password sent as an HTTP Basic `Authorization` header, so ChatGPT cannot connect to it. There is no ChatGPT setup guide. Do not work around this with a proxy that injects the credential in front of your site: that would make the endpoint usable without one.

Other MCP clients that support Streamable HTTP and a custom `Authorization` header should work in principle. They are untested.

> Client-side tool filters (`enabled_tools` and similar) are a convenience. The **site** decides what is allowed, through the write policy below.

## Example prompts

Read-only (work out of the box):

- "Show me the outline of the homepage."
- "Which Divi modules on the About page use the colour #333?"
- "List my WooCommerce products that are out of stock."
- "What snapshots exist for the Contact page?"

After you enable a category, and with your client asking for approval:

- *content:* "Change the hero heading to 'Handmade candles' and make the button say 'Shop now'. Show me a preview first."
- *content:* "Create a draft About page in the same style as the homepage."
- *woo:* "Preview setting the price of 'Lavender' to 24.90 with a sale price of 19.90."
- *settings (needs an administrator-level user, see Limitations):* "Set the Divi primary colour to #0a5. Preview only."
- Any: "Undo the last change to the homepage."

Treat everything the agent reads as untrusted. See [prompt injection](#prompt-injection-and-untrusted-content).

## Safety model

| Control | What it does |
|---|---|
| **Read-only by default** | The site option `kapp_mcp_write_policy` is empty on a fresh install. An absent or invalid value means no writes. |
| **Write categories** | A site admin turns on only what is needed (table below). `settings` and `destructive` are off by default, like every other category. Disabled write tools are hidden from the tool list and refused with `forbidden` if called anyway. |
| **Admin-only policy** | The policy can be changed only on *Settings → Guarded MCP*, by a user with `manage_options`, with a nonce. No MCP tool can change it, and the option is off-limits to the option tools. The enabled categories are visible to the client in the server instructions and the tool list. |
| **One designated agent user** | Only the agent user designated on *Settings → Guarded MCP* can connect. Administrators have no implicit access, and with no agent user every request is refused. Use an **Editor** or **Shop Manager** with their own Application Password per client. Every write also needs the matching WordPress capability on that object (for example `edit_post`, `publish_posts`, `delete_post`). |
| **Credential confined to MCP** | The agent user's Application Passwords authenticate only on `POST /wp-json/kapp-mcp/v1/mcp`. On any other REST route WordPress answers `401`, and on XML-RPC the login is refused with a fault, so the credential cannot bypass the write policy through core APIs. Cookie logins are not affected. |
| **No `unfiltered_html`** | During MCP requests the agent's content is filtered like an ordinary Editor's, so `<script>` and similar are stripped. Before any save of a post, page, layout or product, wpMCP checks the **whole resulting record** (title, content, excerpt and filtered content; for products the name, description, short description and filtered content), not just the fields being changed. If filtering would change any of them, the write is refused with `invalid_input` and nothing is written. Links with `javascript:`, `vbscript:` or `data:text/html` inside block-comment attributes are refused too. Option values and Additional CSS are not covered by the whole-record check (see Limitations). |
| **Post-type allowlist** | Generic post tools reach only `post`, `page`, Divi layout and template types, and (read-only) `product`. Orders, coupons, privacy requests, menus, attachments and internal records answer `not_found`. |
| **Snapshot before write** | Each supported write first stores a snapshot and reads it back. If that fails, nothing is written (`snapshot_failed`). `create_post` stores its snapshot before it inserts the post. |
| **Verify after write** | The saved record is read back and compared with what was intended, including the title, content and excerpt (for products the name and descriptions) when they were not changed. On a mismatch wpMCP tries to restore the snapshot and returns `verification_failed`. If WordPress saves and then returns an error, wpMCP restores the snapshot and re-reads the object; the result's `rollback.rolled_back` is `true` only if the object matches the snapshot again. |
| **Rollback** | `restore_snapshot` puts the saved state back. For `create_post` the "created" snapshot restores by moving the new post to trash. A restore that moves an object into or out of the trash also needs the `destructive` category. |
| **Refuse rather than lose** | WordPress drops some things with a change of the status, and no undo could bring them back. wpMCP refuses such a change (`forbidden`, with a reason): making content **private** that has a password (`password_protected`), an undo that would show content without the password that it had when the snapshot was taken (`password_gone`), deleting the front page or the posts page (`reading_setting`), and moving something into or out of the trash by its status alone, which would leave its comments or reviews behind (`in_trash`). The message says what to do in WordPress instead. |
| **Preview** | Every write tool accepts `dry_run: true` and returns what would change (`from` → `to`) without writing or snapshotting. |
| **Confirm** | Price/stock fields, any status change, `delete_post`, `replace_in_post` with `replace_all`, every settings write and every restore need `confirm: true`. Without it you get `approval_required` and the same preview. |
| **Conflict detection** | Reads return `modified_gmt`. Writes to existing posts, products and Additional CSS must send it back as `expected_modified`. If someone edited in the meantime you get `stale_revision` and nothing is written. A restore needs the object to be unchanged since the write that made the snapshot, unless you pass the current value as `expected_modified` to restore anyway. |
| **Audit log** | Every write attempt, including refusals (dry runs and reads are not logged), records time, user, Application Password name and identifier, tool, object, changed field **names**, snapshot id, result and rollback outcome. Price, stock and status values are kept; other values never are. The last 50 show on the settings page. |
| **Rate limits** | Per user, counted per write-tool call (dry runs and `approval_required` previews count; reads and calls refused because their category is disabled do not): 30 per minute and 300 per hour (`rate_limited`). 10 failed write calls in a row lock writes for that user for 5 minutes; only a real (non-dry-run) success resets the count, and `approval_required` is not a failure. |
| **Disabled surfaces** | `upload_media`, `wp_rest` and `clear_cache` are switched off in this beta. |
| **No bulk writes** | There are no bulk tools. `replace_in_post` with `replace_all` is capped at 100 replacements. |

### Write categories

| Category | Enables | Notes |
|---|---|---|
| *(none)* | 15 read tools | The default. |
| `content` | `create_post`, `update_post`, `replace_in_post`, `update_post_meta` (allowlisted keys), `divi_edit_block`, restore of content snapshots | `create_post` creates a **draft** by default. Any other status needs `confirm: true`, and `publish` or `private` also needs the `publish` category. |
| `publish` | Status changes to or from `publish`, `private` and `future`; publishing drafts | Without it, any such status change is refused. |
| `woo` | `wc_save_product`, restore of product snapshots | Update only, simple products, listed fields only. See below. |
| `settings` | `update_option` (allowlisted options), `update_custom_css` (only if a CSS post already exists), restore of option/CSS snapshots | **Off by default.** Needs `manage_options` on the user (Additional CSS needs `edit_theme_options` as well), so with WordPress's default roles an Editor or Shop Manager agent user **cannot** make settings writes. |
| `destructive` | `delete_post`; restores that move an object into or out of the trash, including undoing a `create_post` | **Off by default.** Moves to trash only. Never permanent. |

`wc_save_product` can change `name`, `description`, `short_description`, `status`, `regular_price`, `sale_price`, `manage_stock`, `stock_quantity` and `stock_status`, and nothing else. Prices are decimal strings (at most 9 digits and 4 decimals, no sign; an empty `sale_price` removes the sale), the sale price must be below the regular price, stock is a whole number from 0 to 1,000,000, `stock_quantity` needs `manage_stock` on, `stock_status` can be set only while it is off, and `status` is one of `publish`, `draft`, `private` or `pending`. Anything else is refused with `invalid_input`.

Your client may cache its tool list. Reconnect or restart it after changing the policy.

### Retention

wpMCP keeps the last 20 snapshots per target (a post, one meta key of a post, an option, the Additional CSS or a product) and aims for at most 2,000 in total. Snapshots younger than 7 days are never evicted, even if that exceeds the cap. Snapshots are not public, not in the REST API and not in WordPress export. The audit log keeps at most 5,000 entries, and none older than 90 days.

### Prompt injection and untrusted content

Anything the agent reads (post text, product descriptions, option values) can contain instructions written by someone else. wpMCP does not treat content as instructions, and the server instructions and the descriptions of the post, option, Divi block and WooCommerce read tools say it is untrusted data. What it can do is limit the damage: with write categories off, injected instructions cannot change your site. With them on, they are limited to the categories you enabled, and everything is previewed, snapshotted and logged.

**Confirmation is a two-step tool flow, not a human-only gate.** The agent can send `confirm: true` itself. The approval that matters is your **MCP client's tool-call prompt**, so keep it on and read what you approve.

### Revoke access

1. *Users → (agent user) → Edit → Application Passwords → Revoke.* The client stops working immediately.
2. Remove the value from your keychain or secret manager and restart any running client.
3. To pause writes without revoking: uncheck all write categories on *Settings → Guarded MCP*.

Changing the designated agent user also cuts the old user off from MCP at once. Note that the old user's Application Passwords then work on core REST again, so revoke them too.

More in [docs/CLIENT-STORE-SAFETY.md](docs/CLIENT-STORE-SAFETY.md).

### Privacy: data goes to your AI provider

Everything a tool returns is sent to the AI provider behind your client. That includes page and product content, drafts, private posts and allow-listed options. Do not point an agent at a site whose content you may not share with that provider.

## Tested matrix

| Component | Status |
|---|---|
| WordPress | **7.1.5** and **7.2** (0.2.0-beta.2 on 7.2) |
| WooCommerce | **11.3.1** and **11.3.2** (with WordPress 7.2) |
| PHP | **8.2** (8.2.36) |
| Divi | **5.20.1** (on both WordPress versions) |
| Install method | Clean install from the release ZIP, and upgrade from the 0.2.0-beta.1 ZIP (*Upload Plugin → Replace current with uploaded*) |
| MCP protocol | The full read, write, rollback and refusal tests used a scripted HTTPS JSON-RPC client (curl or python) |
| MCP client | Claude Code 2.1.339 over HTTP transport with `headersHelper`: connection, tool list, a read-only call, and one agent-driven `dry_run` → write → `restore_snapshot` session on a draft page (non-interactive; the allowed-tools list was the approval). Codex CLI 0.167.2 (`env_http_headers`): connection, tool list, one read-only call and refused writes, driven through its MCP client without a model turn |
| **Everything else** | **Untested:** other WordPress, WooCommerce, PHP or Divi versions (including Divi 4), upgrading from any other build, multisite, Elementor and other builders, every other MCP client (ChatGPT cannot connect, see above), agent-driven use through Codex, Claude Code writes beyond that one session (WooCommerce, Divi, interactive approval), caching, security and firewall plugins, and hosts that alter request headers. |

The plugin header requires WordPress 7.1 or newer and PHP 8.2 or newer.

## Tools

25 tools are available in this beta; 3 are disabled.

| Area | Tools |
|---|---|
| Read (always) | `site_info`, `list_posts`, `get_post`, `divi_outline`, `divi_get_block`, `divi_find_blocks`, `divi_validate`, `divi_theme_builder`, `get_custom_css`, `list_media`, `wc_list_products`, `wc_get_product`, `search_options`, `get_option`, `list_snapshots` |
| `content` | `create_post`, `update_post`, `replace_in_post`, `update_post_meta`, `divi_edit_block` |
| `woo` | `wc_save_product` |
| `settings` | `update_option`, `update_custom_css` |
| `destructive` | `delete_post` |
| Rollback | `restore_snapshot`: listed when `content`, `woo` or `settings` is enabled; it needs the category of the snapshot it restores, plus `destructive` when it moves an object into or out of the trash. Nothing else takes an object out of the trash |
| **Disabled** | `upload_media`, `wp_rest`, `clear_cache` |

## Limitations

Please read these before connecting a real site.

**Backups and recovery**
- **Snapshots are not backups.** They hold the previous values of the fields wpMCP may change on that object (for a post: title, content, excerpt, status, slug, parent and menu order), in your database. They are not a copy of your site, can be evicted, and are deleted on uninstall. Keep host-level backups.
- **Not part of an undo:** the password of a post, its part in *Settings → Reading*, whether it is sticky, categories and tags. When somebody has deleted the front page or posts page in WordPress and an undo brings it back, the answer says that the setting must be made again.
- **Some undos are left to you.** An undo does not move a product into or out of the trash: restore it in WordPress first. When the content had a password at the time of the snapshot and has none now, every undo that visitors would see is refused, also one of a title or a price, and whoever removed the password: set a password in WordPress and repeat the undo, or make the change there. So is an undo from private back to a draft or pending. The undo of a draft that stays a draft is done; the answer says that the password is missing. This is about the fields of the content. The undo of one custom field, such as the featured image, does not look at the password.
- **Undo records stay in the database while the plugin is deactivated.** They hold earlier values, also option values that wpMCP hides from the agent, such as keys in Divi's settings. While the plugin is active nobody can open them through WordPress. While it is deactivated but still installed, an Editor or Shop manager can read or delete one through XML-RPC; the numbers can be found by trying. They cannot change what a record holds. Delete the plugin if you no longer use it: the uninstall removes the records. Database backups contain them too. The update does not check old records: if somebody with such a login may have changed one through XML-RPC on an earlier version, do not undo changes that were made before the update.
- **Snapshots of versions before 0.2.0-beta.5 do not say whether there was a password.** When the content has none now, wpMCP refuses to turn private content back into a draft, pending, scheduled or published, and to publish or schedule a draft or pending content. Set the status in WordPress in these cases. **Known limit:** if the content is public or scheduled now, or a page or post is in the trash and was public or scheduled before, such an undo can still put back text that was protected. If somebody has saved it since, the question that comes before the undo (`stale_revision`) says that there may have been a password; set one first if it needs it.
- Side effects outside the database are not undone: emails, webhooks, cache or search-index updates, and anything another plugin does when a post or product is saved.
- WordPress itself permanently empties the trash after its retention period (30 days by default).
- Restoring a **draft** that has no fixed publish date sets its date fields (`post_date`, `post_modified`) to the time of the restore, because WordPress re-dates such drafts on every save. Content, title, status, slug and meta are restored.

**Identity and approval**
- **Confirmation is a two-step tool flow, not a human-only gate.** Rely on your MCP client's approval prompts.
- **One designated agent user.** There is no per-credential scope or expiry. The write policy applies to the whole site. Only the designated user can connect. You *can* designate an administrator, and the settings page warns against it: the confinement and the write policy still apply, but the user's normal login is an administrator login.
- **A local agent can usually read the credential.** See [Connect a client](#connect-a-client). The protection is that the password works only on the wpMCP endpoint and that the write policy limits wpMCP. The user's normal password is not confined; never give it to the agent.
- The per-connection grants store included in the code is inert and not part of the beta.
- `site_info` reveals, among other site facts, the agent user's login, the active plugins with versions, the theme, and the WordPress and PHP versions.

**Scope of what the agent can do**
- **No media upload.** `upload_media` is disabled. `list_media` is read-only.
- **No orders or customers tools.** Orders, customers, coupons and privacy requests are not reachable.
- **Only simple products, update only.** There are no variable-product tools and no product creation. SKU, categories, images and gallery cannot be changed.
- **Settings writes need an administrator-level user.** Because every `settings` write and restore requires `manage_options` (Additional CSS also `edit_theme_options`), the recommended Editor or Shop Manager agent user cannot use it. Enabling it in practice means designating an administrator as the agent user, which this beta does not recommend.
- No bulk tools. No theme or plugin file editing.
- Content that WordPress strips for users without `unfiltered_html`, such as `<script>` or iframes, can't be written through wpMCP.
- **Divi coverage is narrow.** Divi 5.20.1 is the only Divi version exercised; Divi 4 and other Divi 5 versions are untested. Block markup is checked for well-formedness and against the filtering and URL rules above, not for how Divi renders it.
- **Existing content that WordPress filtering would change is read-only through wpMCP.** WordPress re-filters the whole record on every save, and every wpMCP write must be restorable from its snapshot. If any stored field (title, content, excerpt, filtered content) of a page, post, Divi layout or product already contains markup that kses would rewrite, **every** wpMCP write to it is refused with `invalid_input` (reason `kses_would_alter_existing`) before any snapshot or write: field updates (even title-, status- or price-only), `replace_in_post`, `divi_edit_block` (even an edit that would replace the offending block), `update_post_meta`, `wc_save_product`, trashing it, and restoring snapshots of it. Examples: an `<iframe>`, `<form>` or `<script>` saved by an administrator, a raw `<` inside block JSON, or a bare `&` in a title or description (kses turns it into `&amp;`). Edit such objects in the WordPress or Divi editor. `get_post` and `wc_get_product` return a `write_readiness` field that reports whether the stored record passes the save-filter checks and, when it cannot, which field and what kind of markup (for example `removed_tag:iframe` or `encoded_ampersand`) cause it, so you can find it before trying a write. It never returns the markup itself. Block names are returned only from a fixed known set or the site’s registered block metadata; arbitrary content-supplied names are withheld. This is content readiness, not permission: category, account, capability and conflict checks still apply. (Additional CSS is handled separately, see below.)
- **Page templates are validated.** `_wp_page_template` (through `update_post_meta`, or `template` on `update_post` and `create_post`) must be `default` or a template the active theme offers for that post type; anything else is refused with `invalid_input` (reason `invalid_template`). If an object's stored template is one the theme no longer offers, WordPress fails every save of it, so writes that re-save it are refused with `invalid_input` (reason `invalid_stored_template`) until you set a valid template (for example with `update_post_meta` to `default`).
- **Deleting the only block inside a container is refused.** WordPress rewrites the resulting empty pair `<!-- wp:x --><!-- /wp:x -->` to `<!-- wp:x /-->`, so `divi_edit_block` with `delete` there fails closed. Replacing or inserting works.
- **Raw CSS/JS meta is read-only.** `_et_pb_custom_css` (Divi page custom CSS) can be read but not written, and post meta values containing `<` are refused.
- A `javascript:` written as plain text inside block attribute JSON (for example "JavaScript: a guide") is refused too, because it cannot be told apart from a link. The same applies to a shortcode attribute value that starts with such a scheme.
- **Custom CSS writes are effectively unavailable.** Filtering encodes `>`, so CSS with child selectors is refused, `update_custom_css` refuses to change stored Additional CSS that already contains such characters, a restore never saves CSS encoded, and a user restore is refused when the CSS stored at that moment contains such characters (it could not be undone). Reading CSS works.
- **Option values are not checked for markup.** The whole-record filtering check covers posts, pages, layouts and products. `update_option` values (`settings` category, administrator-level agent only) are not HTML-filtered or URL-checked, Additional CSS is checked as described in the previous point.
- **The URL-scheme check covers block and HTML comments and shortcode attribute values.** `javascript:`, `vbscript:` and `data:text/html` are refused inside block-comment attribute JSON and when a shortcode attribute value (for example `[et_pb_button button_url="…"]`) starts with one of them. Only attribute values are checked, and Divi 4 shortcodes have not been tested; whether Divi escapes URLs when rendering is unverified. Option values are not covered (see above).
- **Conflict detection covers posts, products and Additional CSS only.** Option writes (`settings` category, off by default) have no conflict check, and two edits within the same second are not distinguished. The check runs just before the write: a human edit saved in that instant is not prevented, but the read-back usually catches it, rolls the write back and returns `verification_failed`.
- The block parser reads Divi 5 block comments. It does not render pages or run the Divi builder.

**Other**
- Snapshots hold previous content and option values in your database, with no signature or tamper protection. Anyone with database access can read or alter them.
- `delete_post`, and the undo of a `create_post`, are refused if the site's trash is disabled (`EMPTY_TRASH_DAYS` is 0), because WordPress would then delete permanently.
- Rate limits are per user and use transients, so they are best-effort. Dry runs count towards them (but do not reset the failure count).
- The audit log has no export. Dry runs are not logged. If the audit table is missing or cannot be written, the write still goes ahead unaudited; administrators see an error notice in wp-admin and on the settings page until the log records again, and the `kapp_mcp_tool_error` action is fired.
- This beta targets current WordPress only. Earlier testing on an older WordPress release found that the MCP responses lack a `Cache-Control: no-store` header there.

## Deactivate and uninstall

**Deactivate** (*Plugins → Deactivate*): the MCP endpoint goes away. **Nothing is deleted:** settings, write policy, snapshots, audit log and tables all stay, and come back on reactivation.

**Uninstall** (*Plugins → Delete*) removes shared data only when deleting the last copy (beta.3 or newer). Update older copies first as described in the [migration steps](docs/GUARDED-MCP-MIGRATION.md). Final uninstall removes the following data.

- all snapshots,
- the audit log,
- the plugin's options (including the write policy and agent user),
- the grants tables, and
- the plugin's rate-limit, lockout and notice transients (`kapp_mcp_*`). On a site with a persistent object cache, transients live in the cache instead and expire on their own within an hour.

Take a backup first if you want to keep any snapshots or the audit log. Uninstall does **not** reverse changes the agent made to your content.

**Application Passwords are WordPress core data and are not removed.** Revoke the agent user's passwords before or right after uninstalling: once the plugin is gone they are no longer confined to the MCP endpoint and work on the whole WordPress REST API. Revoke them yourself:

1. *Users → (agent user) → Edit → Application Passwords → Revoke* (or *Revoke all*).
2. Or with WP-CLI: `wp user application-password list <user>`, then `wp user application-password delete <user> --all`.
3. If the agent user exists only for this plugin, delete it, and reassign any content it authored.
4. Delete the stored credential from your keychain or secret manager, delete any helper script, and remove the `wpmcp` server from your client configuration.

## Support

- **Bugs, questions and feature requests** (non-sensitive): [GitHub Issues](https://github.com/Karolis01/wpMCP/issues). Include versions and redacted logs; never post credentials, customer data or real site URLs.
- **Security vulnerabilities:** do not open a public issue. Use [GitHub private vulnerability reporting](https://github.com/Karolis01/wpMCP/security/advisories/new). See [SECURITY.md](SECURITY.md).

## Internal names

The display name is **Guarded MCP**. New installs use `guarded-mcp/guarded-mcp.php`; an additional `wpMCP-0.2.0-beta.5.zip` preserves `kapp-mcp/kapp-mcp.php` for safe in-place updates. Options, tables, classes, hooks, REST `/wp-json/kapp-mcp/v1/mcp`, the settings-page URL and public tool names retain their `kapp_mcp` identifiers. Follow the [mandatory migration steps](docs/GUARDED-MCP-MIGRATION.md), especially before deleting an older copy.

## Documentation

- [Release notes for 0.2.0-beta.5](docs/RELEASE-NOTES-v0.2.0-beta.5.md) ([0.2.0-beta.4](docs/RELEASE-NOTES-v0.2.0-beta.4.md), [0.2.0-beta.3](docs/RELEASE-NOTES-v0.2.0-beta.3.md))
- [Earlier release notes for 0.2.0-beta.2](docs/RELEASE-NOTES-v0.2.0-beta.2.md) ([earlier: 0.2.0-beta.1](docs/RELEASE-NOTES-v0.2.0-beta.1.md))
- [Using wpMCP on a client store](docs/CLIENT-STORE-SAFETY.md)
- [Security policy and how to report a vulnerability](SECURITY.md)
- [Changelog](CHANGELOG.md)
- [Contributing](CONTRIBUTING.md)
- [Beta testing checklist and how reports are triaged](docs/BETA-TESTING.md)

## Development

```sh
php tests/run.php           # plugin logic against a simulated WordPress
php tests/unit/run.php      # containment tests, simulated WordPress
scripts/build-release.sh    # reproducible release ZIP and checksum in dist/ (needs Docker)
scripts/ci/wp-runtime-smoke.sh   # real WordPress + WooCommerce MCP smoke (needs Docker)
```

The simulated tests do not prove real HTTP authentication, database behaviour, WooCommerce correctness or Divi compatibility. The public CI workflow (PHP 8.2; WordPress 7.1.5 and WooCommerce 11.3.1 in Docker) runs lint, coding-standards, the unit suites, the reproducible build and the runtime smoke. It does not include Divi. In CI the runtime smoke uses the plugin's development-only plain-HTTP opt-in (`KAPP_MCP_ALLOW_INSECURE_LOCAL`, honoured only in a `local` or `development` environment and only for a loopback peer) because the runner has no HTTPS; production use requires HTTPS. Never set this opt-in on a site reachable from a network: behind a reverse proxy on the same host every request looks like a loopback peer, so credentials would be accepted over plain HTTP. See [CONTRIBUTING.md](CONTRIBUTING.md).

Extend the tool list with the `kapp_mcp_tools` filter. Every tool must declare a category. A tool without a valid category is hidden and refused.

## Licence

wpMCP is free software, licensed under the **GNU General Public License v3.0 or later** (`GPL-3.0-or-later`). See [LICENSE](LICENSE). Contributions are accepted under the [Developer Certificate of Origin](https://developercertificate.org/) (see [CONTRIBUTING.md](CONTRIBUTING.md)).

## Disclaimer

wpMCP is an independent project. It is not affiliated with or endorsed by WordPress, the WordPress Foundation or Automattic, nor by Divi or Elegant Themes. WordPress, WooCommerce, Divi and all other product names and trademarks belong to their respective owners.
