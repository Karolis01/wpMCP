# Using wpMCP on a client store

A practical guide for agencies and freelancers. wpMCP 0.2.0-beta.2 is a **beta for supervised use**. Follow the steps in order. Don't skip ahead to writes.

> **Privacy warning.** Everything a wpMCP tool returns is sent to the AI provider behind your MCP client. Page and product content, drafts, private posts and allow-listed options can contain personal or confidential data. Before you connect a client store: check your client contract, your provider's data terms and the client's privacy policy; tell the client that this happens; and don't connect sites whose content you aren't allowed to share. wpMCP keeps orders, customers, coupons and privacy requests out of reach, but free-text fields can still contain personal data.

## 1. Staging first

- Make a staging copy of the store (same WordPress, WooCommerce, Divi and PHP versions as production, if you can).
- Install the plugin there from the release ZIP, after checking the checksum.
- Run your whole workflow on staging, writes included, before you consider production.
- Remember that staging copies can contain real customer data and can send real emails or webhooks. Disable outgoing mail and integrations on staging.

## 2. Read-only on production first

- Install on production with **every write category off** (the default).
- Use it only to read: outlines, audits, product checks, finding Divi modules.
- Confirm in *Settings → Guarded MCP* that no write category is ticked, and that your client shows only read tools.
- Stay read-only for as long as it serves you. Plan any write as a separate, deliberate step.

## 3. A dedicated user and Application Password

- Create a user just for the agent. Role **Editor** for content, or **Shop Manager** for content and products. **Never an Administrator.**
- Designate that user on *Settings → Guarded MCP*. Only that user can connect; administrators have no implicit access, and until a user is designated every MCP request is refused.
- That user's Application Passwords work **only** on the wpMCP endpoint. WordPress answers `401` on other REST routes and refuses the login on XML-RPC, so they cannot be used to go around the write policy.
- Create one Application Password per client and per person, named so you can tell them apart (`agency-jo-laptop-2026-12`). WordPress shows it only once.
- Store it in your OS keychain or a secret manager, and hand it to the client the way the [README](../README.md#connect-a-client) shows (Claude Code: a `headersHelper` script; Codex: a variable set for the Codex process only; both are configuration examples that are untested). Never put it in your shell profile or export it in a shell the agent can use, and never paste it into chat, a ticket, a command line or a repository.
- **Assume a local agent can read it anyway.** An AI agent with shell or file access on your computer can usually read any credential stored there. The protection is that the password works only on the wpMCP endpoint and that the write policy limits what wpMCP does. Never give the agent user's normal login password to anyone or anything; it is not confined.
- Require HTTPS. Don't turn off certificate checks.
- Settings writes (options and Additional CSS) need `manage_options`, so with WordPress's default roles this user can't make them. Make those changes by hand.

## 4. Independent backups

**Snapshots are not backups.** They hold the previous values of the fields wpMCP may change on that object. They can be evicted, they live in the same database, and uninstalling the plugin deletes them.

Before any write session:

- Take a **host-level** backup of the database and the files, using your host's backup tool, a managed backup service or `wp db export`, stored outside the web server.
- Know the restore path **without** wpMCP or the REST API: your host's panel, SSH or WP-CLI.
- Test the restore on staging at least once.
- Note the time of the backup. It is your reference point.

## 5. A maintenance window for writes

- Schedule writes for a quiet period, and tell the client's team to stop editing and avoid order processing that touches the products involved.
- Enable the **smallest** category you need, and only for the window: `content` for page edits; `woo` only for price or stock work; `publish` only when you intend to publish; `destructive` only for deletes (and for restores that move something into or out of the trash).
- Reconnect your client after changing the policy; it may cache the tool list.
- When the window ends, **untick every category**. The site returns to read-only.

## 6. Supervised writes with preview and confirm

Stay at the keyboard.

- Keep your MCP client's per-tool approval prompts **on**. Don't use auto-approve or "skip permissions" modes with this server. **Confirmation in wpMCP is a two-step tool flow, not a human-only gate**: the agent can supply `confirm: true` itself, so your client's prompt is the human check.
- Ask for a **preview** first (`dry_run`): you get the object, the type and each field's `from` and `to`, with nothing written.
- Read the preview. Check the object ID, the field names and the numbers. Then approve the real call.
- Expect an `approval_required` reply for price or stock changes, status changes (including a `create_post` with a status other than draft), deletes, `replace_all`, settings and restores. Re-send with `confirm: true` only after you have read the preview.
- If you get `stale_revision`, someone changed the object after the agent read it. Re-read and start again.
- If a call is refused with `password_protected`, `password_gone`, `reading_setting` or `in_trash`, WordPress would drop something that no undo brings back, or has done so. Make that change yourself in WordPress. For `password_gone` you can also set a password for the content there and let the client repeat the undo.
- If you get `verification_failed` (or `write_failed` with a `rollback` result), wpMCP tried to restore the snapshot. Read `rollback.rolled_back` in the reply, and check the object by hand either way.
- Work in small steps: one page or product at a time. There are no bulk tools.
- Check the result in the browser, on both the front end and in the Divi builder, after every change. Divi coverage is narrow (only Divi 5.20.1 was exercised), so watch for layout changes.
- Treat anything the agent has read as potentially hostile text. wpMCP tells the agent that site content is untrusted, but that is not a safeguard you can rely on. If it suddenly wants to do something you didn't ask for, stop.

## 7. Check the audit log

After every session, open *Settings → Guarded MCP* and review the audit log (the last 50 entries are shown).

Look for:

- entries you did not expect: other tools, objects, times or Application Password names;
- refusals (`forbidden`, `stale_revision`, `approval_required`, `rate_limited`), which tell you what the agent tried;
- the changed field names, and for price, stock and status the values;
- the snapshot ID of each write, so you can roll it back.

The log keeps at most 5,000 entries, none older than 90 days, and it can't be exported in this beta. Dry runs are not logged. If you need a record for the client, copy it out of the page after each session.

## 8. Revocation

Do this when a session ends, a person leaves, a laptop is lost, or anything looks wrong.

1. **Revoke the Application Password:** *Users → (agent user) → Edit → Application Passwords → Revoke.* Access stops immediately.
2. **Turn writes off:** untick all write categories on *Settings → Guarded MCP*.
3. **Clear the agent user** on the same page, if you are done with the integration. MCP then refuses every request. The user's Application Passwords work on core REST again once it is no longer the agent user, so revoke them first (step 1).
4. **Remove the credential from the client side:** delete it from your keychain or secret manager, delete any helper script, delete the `wpmcp` entry from `.mcp.json` or `config.toml`, and restart the client.
5. **To stop everything:** deactivate the plugin. Settings, snapshots and the audit log stay.
6. WP-CLI: `wp user application-password list <user>` and `wp user application-password delete <user> --all`.
7. To remove the plugin's data, uninstall it after taking a backup. Application Passwords are WordPress core data and are not removed by uninstalling, so revoke them as above.

## 9. Incident steps

If the agent did something it shouldn't have, or you suspect a leaked credential or a prompt injection:

1. **Stop.** Revoke the Application Password and untick every write category. Deactivate the plugin if you are unsure.
2. **Preserve evidence.** Before you change anything else, save the audit log (a screenshot or a copy of the page) and the time of the first suspicious entry. Don't uninstall: it deletes the audit log and snapshots.
3. **Scope the damage.** From the audit log, list every object touched, by whom, with which credential and with what result.
4. **Roll back what you can.** For a single bad change, the snapshot ID in the audit log and `restore_snapshot` work, if you re-enable the matching category and have a supervised client. A restore is refused with `stale_revision` if the object was edited after the write, so check what's there first. For anything larger, or where you're not sure, **restore from your independent backup** instead. Snapshots are not backups.
5. **Check what the logs can't show.** Look for emails, webhooks, price or stock syncs to other systems, and cache or search-index updates triggered by the change. wpMCP can't undo those. Look also at users, plugins, published pages and settings, in case something outside wpMCP's reach was used.
6. **Rotate.** Create new Application Passwords only after the cause is understood. Rotate any other secrets the agent may have seen.
7. **Find the cause.** If an injected instruction was involved, find the content that carried it and clean it.
8. **Tell the client**, including if personal data may have been exposed to the AI provider, and follow your obligations.
9. **If it is a plugin bug**, report it privately as described in [SECURITY.md](../SECURITY.md), with redacted logs.
10. Re-enable access only after review, starting again from step 2 of this guide (read-only).
