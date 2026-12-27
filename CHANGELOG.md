# Changelog

All notable changes to wpMCP are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [0.2.0-beta.5] — 2026-12-28

Only the changes below. The faults are in 0.2.0-beta.4 and beta.3. The code behind the XML-RPC fault is the same in beta.1 and beta.2; otherwise older versions were not tested.

### Fixed

- **An undo could publish a password-protected page, post or product without its password.** WordPress removes the password when content becomes private. The undo of that change published the content again without it, and without a warning. `update_post` and `wc_save_product` now refuse to make content private that has a password (`forbidden`, reason `password_protected`); use the status draft to hide it. Every undo that would show content without the password that it had when the snapshot was taken is refused too (`password_gone`), also when the undo leaves the status alone and somebody has removed the password since. Before, such an undo could put a protected text back on a page that is public now. Snapshots of older versions do not say whether there was a password: with them an undo is refused when it would take private content out of private, or publish or schedule a draft or pending content. Other undos can still put back text that was protected; the question before the undo of public content that somebody has saved since says that there may have been one.
- **Editors and Shop managers could read, change and delete undo records through XML-RPC.** WordPress has XML-RPC switched on by default and served the private records of the plugin there like private posts, although they were excluded everywhere else. A record can hold option values that only administrators may see, for example keys in Divi's settings. A changed record could be put back by a later undo. Authors could add records, but these could not be restored. Nobody has a right to the records any more; the plugin itself does not need one. Found by our own review; we know of no case where somebody used it.
- **Undoing the deletion of the front page or posts page did not bring back its place in Settings → Reading.** `delete_post` now refuses to delete these pages while the site uses them (`reading_setting`). When somebody has deleted the page in WordPress and an undo brings it back, the answer has `warnings` that say what is missing.
- **A product or post taken out of the trash by its status kept its reviews or comments in the trash.** `update_post` and `wc_save_product` with a new `status` on something in the trash are now refused (`in_trash`), and so is an undo that would move a product into or out of the trash. Restore it in WordPress first. The redo of a deletion (the undo of its undo) now also moves the comments.
- The uninstall also finds the new note of a snapshot (`_kapp_had`) when its record is already gone.

## [0.2.0-beta.4] — 2026-12-26

Only the two fixes below. Both faults could delete posts permanently and are in 0.2.0-beta.3 and older.

### Fixed

- **The clean-up of old undo snapshots could delete other private posts for good.** After every write the plugin removes its own old snapshot records. It looked them up with a WordPress query that other plugins and themes can change. On a site where one of them adds post types to its queries, and with 2,000 or more matching private records, old private posts and pages could be in the answer and were deleted permanently. The plugin now asks the database directly, for its own record type only, and looks at the type once more before it deletes a record.
- **Undoing a `create_post` deleted the post for good when the trash is disabled.** With `EMPTY_TRASH_DAYS` set to 0 WordPress deletes instead of trashing. `restore_snapshot` now refuses this undo (`forbidden`), also in a dry run, as `delete_post` already did. A `create_post` that fails after the post was saved leaves the post where it is and gives its number.

## [0.2.0-beta.3] — 2026-12-19

### Changed

- Guarded MCP display name and guarded-mcp package for new installs; legacy-folder package for safe in-place upgrades. Internal identifiers and REST route retained. Duplicate activation refuses safely; uninstall preserves shared data while another copy remains. Old beta.2 uninstaller deletion is blocked when the new guard runs; upgrading the legacy copy first is mandatory for safe UI deletion even with both copies inactive.
- Diagnostics withhold arbitrary content-supplied tag, attribute and block names. Fixed vocabularies/registered block metadata prevent token leakage. Native WordPress/Divi/Woo beta.3 release gates are pending.

### Added

- **`write_readiness` on `get_post` and `wc_get_product`: "why is this read-only?"** Each read now says whether wpMCP can write to the object: `{"writable": true}`, or `{"writable": false, "reason": …, "fields": [{"field", "kinds", "first_difference_at", "block"}], "hint": …}` naming the stored field and the kind of markup (`removed_tag:iframe`, `removed_attribute:onclick`, `added_rel_noopener`, `encoded_ampersand`, `encoded_lt_gt`, `unsafe_url_scheme`, `other`) that WordPress filtering would change, with the byte offset and, for block content, the block name. It uses the write path's own checks, so it cannot disagree with a refused write, and covers `kses_would_alter_existing`, unsafe URL schemes in stored content and `invalid_stored_template`. It never returns content, attribute values or URLs, writes nothing (no options, transients, snapshots or audit rows), and if the diagnostic fails or the stored text exceeds 1 MB the read still succeeds with `writable: null` and a reason (`diagnostic_failed`, `too_large_to_diagnose`). It is not run in `list_posts` or `wc_list_products`. The number of tools is unchanged; making such objects writable is not part of this change.

### Tested (no code change)

- 0.2.0-beta.2 (the published ZIP) on **WordPress 7.2 with WooCommerce 11.3.2**, PHP 8.2.36 and Divi 5.20.1. Covered: clean install, read tools, refusals with categories off, Divi write and byte-identical rollback, WooCommerce price/stock rollback including the lookup table, conflict refusal, the lockout without an object cache, and uninstall. `readme.txt` now says `Tested up to: 7.2`; the published 0.2.0-beta.2 ZIP still says 7.1.
- Claude Code 2.1.339 in one agent-driven session: `dry_run`, write with `expected_modified`, then `restore_snapshot` of a draft page title. Content, title, status, slug and meta were restored. The draft's date fields moved to the restore time, which is a known WordPress behaviour for drafts without a fixed date.

## 0.2.0-beta.2 — 2026-12-15

Small maintenance fixes found in the security reviews of 0.2.0-beta.1. Each one tightens a check or makes a silent failure visible; none loosens the write policy. Supervised beta: test on staging first. See the [release notes](docs/RELEASE-NOTES-v0.2.0-beta.2.md).

### Fixed

- **Audit log failures are visible.** If the audit table is missing or the last insert failed, administrators see an error notice in wp-admin and on *Settings → KAPP MCP*. Writes are not refused; snapshots, verification and the write policy do not depend on the audit log. The table schema version is now recorded only when the table exists, so a failed creation is retried on the next write or admin page load.
- **Dry runs no longer reset the failure counter.** Only a real (non-dry-run) success resets the count of consecutive failed write calls, so refused writes interleaved with dry runs reach the 10-failure lockout.
- **The 5-minute write lockout now works on sites without a persistent object cache.** WordPress returns a stored integer transient as a string there, and the lockout check required an integer, so the lockout after 10 consecutive failures was never applied. The per-minute and per-hour limits were not affected. Found by the new fixture check; the unit suite's fake WordPress had hidden it.
- **Taking a post or product out of the trash needs `destructive`.** `update_post` and `wc_save_product` with a `status` on a trashed object are refused (`forbidden`, reason `write_disabled`, category `destructive`) unless that category is enabled and the user may delete the object, matching `restore_snapshot`. Nothing is written when refused, dry runs included.
- **Unsafe URLs in shortcode attributes are refused.** A shortcode attribute value that starts with `javascript:`, `vbscript:` or `data:text/html` (after the same normalisation as for block comments), for example `[et_pb_button button_url="javascript:…"]`, is refused with `unsafe_url_scheme`. Only attribute values are checked.
- **CSS restore checks the current CSS.** A user restore of an Additional CSS snapshot is refused (`kses_would_alter_existing`) when the CSS stored at that moment is one WordPress filtering would change, because overwriting it could not be undone.
- **WooCommerce save rolls back on PHP errors.** `wc_save_product` now treats a PHP `Error` thrown inside the WooCommerce save like any failed save: `write_failed` and the automatic rollback.

### Documentation

- `kapp-mcp/readme.txt` and the README tested matrix now state accurately that Claude Code 2.1.339 was tested for connection, tool list and one read-only call only; the full read, write, rollback and refusal tests used a scripted HTTPS JSON-RPC client; Codex CLI 0.167.2's MCP client was then tested with the README configuration: connection, tool list, one read-only call and refused writes, without a model turn (agent-driven use through Codex remains untested).
- README Limitations updated for the fixes above.
- ChatGPT is documented as not supported: OpenAI's custom MCP connectors offer only OAuth or no authentication, and wpMCP requires an Application Password (HTTP Basic).
- New issue forms (Divi compatibility, WooCommerce, documentation, beta test report) and a beta-testing checklist with the triage order (`docs/BETA-TESTING.md`).

## 0.2.0-beta.1 — 2026-12-15

**First public beta, for supervised use only.** Test on staging first and keep independent backups. See the [release notes](docs/RELEASE-NOTES-v0.2.0-beta.1.md). An earlier 0.1.0 was an unreleased internal prototype; there is no upgrade path from it.

### Features

- **Write policy.** A site option, `kapp_mcp_write_policy`, enables write categories one by one: `content`, `publish`, `woo`, `settings`, `destructive`. It is editable only on *Settings → KAPP MCP* (administrator, nonce, POST) and never through an MCP tool.
- **Designated agent user.** *Settings → KAPP MCP* names the one user (recommended roles: Editor, or Shop Manager) who can use MCP. Administrators have no implicit access; with no agent user designated, every MCP request is refused with `kapp_mcp_no_agent_user`. The settings page warns if an administrator is designated. Every write also needs the WordPress capability for the object it touches.
- **Additional CSS is a settings-level write.** `update_custom_css` and CSS restores need `manage_options` as well as `edit_theme_options` (WooCommerce gives Shop Managers the latter), `update_custom_css` refuses to change stored CSS that WordPress filtering would alter, and CSS is never restored encoded (see README Limitations for the remaining restore gap).
- **Agent credential confined to MCP.** The agent user's Application Passwords authenticate only on `POST /wp-json/kapp-mcp/v1/mcp` (also through `?rest_route=`). Other REST routes answer `401` (`kapp_mcp_agent_password_confined`); on XML-RPC the login is refused with a fault (HTTP 200, not `401`). Cookie logins and other users' Application Passwords are unaffected.
- **Refusal reasons:** `meta_key_not_allowed` for meta keys outside the allowlist, and `value_not_allowed` (with the allowed values) for enum inputs such as `status: "future"` on `create_post`.
- **Preview and confirmation.** Every write tool accepts `dry_run: true` and returns a `from` → `to` preview. Consequential writes (price or stock, status changes, `delete_post`, `replace_in_post` with `replace_all`, settings writes, `restore_snapshot`) return `approval_required` until called with `confirm: true`.
- **Conflict detection.** Reads return `modified_gmt`. Writes to existing posts, products and Additional CSS require `expected_modified` and return `stale_revision` on a mismatch (option writes have no conflict check). `restore_snapshot` refuses to overwrite an object edited after the snapshot unless the current `expected_modified` is supplied.
- **Audit log.** Every write attempt, including refusals (dry runs and reads are not logged), is recorded with user, Application Password name and identifier, tool, object, changed field names, snapshot id, result and rollback outcome. The last 50 entries show on the settings page. Retention: at most 5,000 entries, none older than 90 days.
- **Write verification.** Each write is read back and compared with what was intended, over the saved record (title, content and excerpt; for products the name, description and short description), not only the changed fields. On a mismatch wpMCP tries to restore the snapshot and returns `verification_failed`. Snapshots are read back and hash-checked before the write proceeds (`snapshot_failed` otherwise).
- **Rollback for `create_post`.** A "created" snapshot is stored and verified **before** the post is inserted; if that fails, nothing is inserted (`snapshot_failed`). Restoring it moves the new post to trash.
- **Rate limits.** Per user, counted per write-tool call (dry runs and `approval_required` previews count; reads and calls refused because their category is disabled do not): 30 per 60 seconds and 300 per hour (`rate_limited`). 10 failed write calls in a row cause a 5-minute write lockout; a call that succeeds, a dry run included, resets the count.
- **Untrusted-content notice.** The server instructions and the descriptions of the post, option, Divi block and WooCommerce read tools state that returned site content is untrusted data.
- `modified_gmt` in read results for posts and products.

### Behaviour

- **Read-only by default.** A fresh install lists and allows read tools only.
- **Every tool has an explicit category.** A tool added through the `kapp_mcp_tools` filter without a valid category is hidden and refused (`forbidden`).
- **Refusals are stable.** A disabled category returns `forbidden`, with the state unchanged.
- **Content is filtered like an ordinary user's.** `unfiltered_html` is removed during MCP requests. Before every save (`update_post`, `replace_in_post`, `divi_edit_block`, `update_post_meta`, `delete_post`, `restore_snapshot`, `wc_save_product`), the whole stored record (title, content, excerpt and filtered content; for products the name, descriptions and filtered content) is checked. If filtering would change any field, including fields the request did not touch, the write is refused with `invalid_input` (`kses_would_alter` or `kses_would_alter_existing`) and nothing is written. Objects whose stored markup filtering would change are therefore read-only through wpMCP.
- **Objects whose stored markup filtering would change.** A kses-unstable object is read-only for every wpMCP write, including `update_post_meta` and a `divi_edit_block`/`replace_in_post` that would replace the unstable part, so every accepted write can be restored from its snapshot. Page templates must be `default` or offered by the active theme (`invalid_input`, reason `invalid_template`; a stored template the theme does not offer gives reason `invalid_stored_template`). When WordPress saves a post and then returns an error, wpMCP restores the snapshot and re-reads the object; `rolled_back` is true only if the object matches the snapshot again. Uninstall also deletes the `kapp_mcp_*` transients.
- **Dangerous URLs in block attributes are refused.** `javascript:`, `vbscript:` and `data:text/html` inside block-comment JSON are refused (`unsafe_url_scheme`), after normalising case, whitespace, control characters, HTML entities and JSON `\u` escapes. Divi 4-style shortcode attributes are not checked.
- **Raw CSS meta is read-only.** `_et_pb_custom_css` cannot be written through `update_post_meta` or `create_post` (reads work), and meta values containing `<` are refused.
- **`restore_snapshot` into or out of the trash needs `destructive`**, including undoing a `create_post`.
- **The `restore` category is reserved for the built-in `restore_snapshot`.** Tools added through `kapp_mcp_tools` cannot claim it.
- **`create_post` returns the real conflict token** in `modified_gmt`: the value the conflict check compares, including the zero date of a never-modified draft.
- **Generic post tools are confined** to `post`, `page`, Divi layout and template types, and read-only `product`. Other types (orders, coupons, privacy requests, changesets, menus, attachments, internal records) answer `not_found`.
- **`create_post` creates drafts** by default. Any other status needs `confirm: true`, and `publish` or `private` also needs the `publish` category. Without `publish`, any status change involving `publish`, `private` or `future` is refused.
- **`create_post` is all-or-nothing.** A meta failure rolls the post back to trash and returns `write_failed`, instead of success with `meta_not_written`.
- **`update_post` verifies every field** it changed.
- **`wc_save_product` is update-only and restricted** to simple products and the fields `name`, `description`, `short_description`, `status`, `regular_price`, `sale_price`, `manage_stock`, `stock_quantity` and `stock_status`, with strict validation. Every one of those fields is snapshotted and restored.
- **`update_custom_css`** works only when a CSS post already exists.
- **Snapshot retention:** the last 20 per target and 2,000 overall (a soft cap), and snapshots under 7 days old are never evicted.
- **Snapshots are excluded from WordPress export.**
- **`get_post`** returns at most 200,000 bytes of content by default; `max_chars` accepts 1 to 1,000,000 bytes.
- **`replace_in_post` with `replace_all`** is capped at `expected_count` ≤ 100.
- **Uninstall** deletes snapshots, the audit log, the plugin's options and its `kapp_mcp_*` transients, as well as the grants tables. Deactivation deletes nothing.
- The block parser does not slow down quadratically on very large documents.
- Also: strict input validation with stable error codes, HTTPS-only access (the one exception is an explicit `wp-config.php` opt-in for plain HTTP from a loopback address on a local or development environment), HTTP 403 for authenticated users other than the agent user, no JSON-RPC notification dispatch, and trash-only `delete_post`.

### Not available

- The parameters `force` (on `create_post`, `update_post`, `replace_in_post`, `divi_edit_block`), `permanent` on `delete_post` (only `false` is accepted; permanent deletion does not exist), `file_path` (on `upload_media`) and `body` (on `wp_rest`) are rejected with `invalid_input`.

### Disabled

- `upload_media`, `wp_rest` and `clear_cache` are unreachable in this beta. They are not listed and are refused. The code stays in the plugin.
- Product creation through `wc_save_product`.

### Security

- No write is reachable until a site administrator opts in.
- Generic post tools cannot reach WooCommerce orders, coupons, privacy requests or customizer changesets.
- The agent user's Application Password authenticates only on the wpMCP endpoint (other REST routes answer `401`, XML-RPC refuses the login), so it cannot be used to go around the safety core through core REST or XML-RPC. Administrators have no implicit MCP access.
- Agent-written post, page, layout and product content is filtered like an ordinary user's (`unfiltered_html` is dropped during MCP requests), so scripts and disallowed HTML are refused instead of stored. Option values and Divi 4-style shortcode URLs are not covered; see the README limitations.
- Silent loss of stored markup in fields a write did not touch (WordPress re-filters the whole record on save) is prevented, including on trash and restore.
- Script URLs in block-comment attribute JSON and raw page CSS meta are refused.
- WooCommerce price and stock writes are validated and restorable.
- Concurrent human edits to posts, products and Additional CSS are not silently overwritten, including on restore.
- Write rate limits and a lockout after repeated failures.
- Recent snapshots cannot be flushed out by a burst of small writes.
- Snapshots do not leave the site through WordPress export.

### Known limitations

Listed in full in the [README](README.md#limitations). In short: snapshots are not backups; Divi coverage is narrow (only Divi 5.20.1 was exercised); only simple products can be edited; confirmation is a two-step tool flow rather than a human-only gate; one designated agent user, with a site-wide policy; content that filtering would change is read-only through wpMCP.

### Internal names

The legacy `kapp_mcp` / `kapp-mcp` identifiers (plugin folder, options, tables, REST route, hooks, tool names) and the *Settings → KAPP MCP* menu label are unchanged in this release. See the [README](README.md#internal-names).
