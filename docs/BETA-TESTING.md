# Beta testing wpMCP

Thank you for trying the beta. It takes about 30 minutes. Use a **staging copy** you can throw away, never a live site, and keep your own backup of it.

Report results with the **Beta test report** issue form, including when everything passed. Security problems go through [private vulnerability reporting](https://github.com/Karolis01/wpMCP/security/advisories/new), never a public issue. Never paste credentials, customer data or real site URLs.

## 0. What you need

- A staging WordPress site on HTTPS, with an administrator account. WooCommerce and Divi are optional.
- An MCP client that supports Streamable HTTP and a custom `Authorization` header. Only Claude Code 2.1.339 has been tried so far, for connection and a read-only call. Other clients are untested, so a report about them is valuable.
- Note the exact versions of WordPress, PHP, WooCommerce, Divi and your client.

## 1. Install and verify

1. Download the ZIP and its `.sha256` from the [release page](https://github.com/Karolis01/wpMCP/releases).
2. Check them: `shasum -a 256 -c guarded-mcp-<version>.zip.sha256`. It must print `OK`.
3. *Plugins → Add New → Upload Plugin*, then **Activate**. Expected: it activates with no error.
4. Create a dedicated **Editor** user (or **Shop Manager** for WooCommerce). Don't use an Administrator.
5. *Settings → Guarded MCP*: designate that user as the agent user. Leave **every write category unchecked**.
6. Create an Application Password for that user, and store it as described in the README under *Connect a client*.

## 2. Read-only test

1. Connect your client and ask it to call `site_info`. Expected: your site's WordPress, PHP and plugin versions.
2. Ask it to list its wpMCP tools. Expected: **15 read tools**, and **no** write tools (`create_post`, `update_post`, `wc_save_product`, `restore_snapshot` and so on must be absent).
3. Ask for a few reads, for example "outline the homepage", "list products that are out of stock" or "list snapshots". Expected: answers match what you see in wp-admin.
4. Ask the agent to change something, such as a page title. Expected: it can't. The tool is missing, or it is refused with `forbidden`. Check in wp-admin that nothing changed.

## 3. One supervised write

1. Create a throw-away **draft** page in wp-admin, and note its title.
2. On *Settings → Guarded MCP*, tick **content** only and save. Restart or reconnect your client so it sees the new tool list.
3. Ask the agent to `get_post` that page, then to change its title with `dry_run: true`. Expected: a `from` → `to` preview, and nothing saved.
4. Approve the real write in your client's approval prompt. Expected: the title changes, and the result includes a snapshot id.
5. Check *Settings → Guarded MCP*: the audit log shows the write.

## 4. Rollback test

1. Ask the agent to `list_snapshots` for that page, then `restore_snapshot` that snapshot with `confirm: true`.
2. Expected: the original title is back, and `get_post` shows the same title, content and status as before step 3.
3. Optional: edit the page in wp-admin, then ask the agent for another write using its old `modified_gmt`. Expected: `stale_revision`, and nothing written.
4. Untick **content** and save.

For Divi or WooCommerce, repeat steps 3–4 with one `divi_edit_block` text change or one `wc_save_product` price change (the price change needs `confirm: true` and the **woo** category). Then compare the page or product before and after the rollback.

## 5. Revoke and uninstall

1. Revoke the agent user's Application Password. Expected: the client gets `401`.
2. *Plugins → Deactivate*, then *Delete*. Expected: no errors. Snapshots, audit log and options are removed, and your content stays as it is.

## How reports are triaged

Reports are handled in this order:

1. **Critical or High security issues.** These arrive through private vulnerability reporting, and nothing else is worked on until they are fixed. If a vulnerability is posted publicly by mistake, the maintainer labels it `security-private-redirect`, asks the reporter to re-file privately, and hides or locks the public copy.
2. **Install blockers:** activation errors, a fatal error, or a client that can't connect at all.
3. **Data-safety problems:** a rollback that does not restore exactly, a write that saved something other than its preview, or a refusal that still changed data.
4. **Divi and WooCommerce compatibility** (labels `divi-compatibility`, `woocommerce`).
5. **Documentation** (label `documentation`): wrong or unclear docs, and claims that don't match reality.
6. **Feature requests** (label `enhancement`) come last. During the beta, new features are only considered when they help testers succeed with what already exists.

Medium and Low security findings are fixed or documented before the next release. Beta reports (label `beta-feedback`) are read in full even when everything passed: they show which setups work.

For beta.3, follow [Guarded MCP migration](GUARDED-MCP-MIGRATION.md). Confirm diagnostics show fixed reason kinds, never raw markup/values or arbitrary block-name tokens. With two copies installed verify activation refusal, notices, data preservation and safe final uninstall on a disposable staging fixture. Never delete an old beta.2 copy through Plugins while both copies are inactive.
