# Security policy

Guarded MCP (formerly wpMCP) gives an AI agent access to a WordPress site, so we take security reports seriously. Version 0.2.0-beta.5 is for supervised use only; see the [README](README.md).

## Reporting a vulnerability

**Please do not open a public issue for a security problem.** Public issues are only for non-sensitive reports.

1. Use GitHub private vulnerability reporting: <https://github.com/Karolis01/wpMCP/security/advisories/new> (the repository's **Security** tab, then **Report a vulnerability**). The report is visible only to the maintainers.
2. Include: the plugin version, WordPress, WooCommerce and PHP versions, what an attacker can do, and the steps to reproduce. Redact real credentials, customer data and site URLs.

We will acknowledge your report, keep you informed until it is resolved, and credit you in the advisory if you ask us to, by name or GitHub handle. Credit is opt-in. Please give us reasonable time to fix a problem before disclosing it. There is no bug bounty.

## Supported versions

| Version | Supported |
|---|---|
| 0.2.0-beta.5 | Yes. Supervised use only. |
| 0.2.0-beta.4 | No. Upgrade to 0.2.0-beta.5 (an undo could show password-protected content without its password, and people with an Editor or Shop manager login could read, change and delete undo records through XML-RPC). |
| 0.2.0-beta.3, 0.2.0-beta.2 | No. Upgrade to 0.2.0-beta.5 (beta.4 fixed two cases in which posts could be deleted permanently). |
| 0.2.0-beta.1 | No. Upgrade to 0.2.0-beta.5. |
| Earlier builds | **No.** An earlier 0.1.0 was an unreleased internal prototype with no write policy. Do not use. |

Only the latest release receives fixes during the beta.

## Scope

**In scope**

- The Guarded MCP plugin: `guarded-mcp/` for new installs, `kapp-mcp/` for legacy in-place updates, and both corresponding release ZIPs. See the [migration instructions](docs/GUARDED-MCP-MIGRATION.md) before removing a copy.
- Bypassing the write policy, the agent-user restriction or the post-type allowlist.
- Using the agent user's Application Password anywhere other than the wpMCP endpoint (core REST, XML-RPC or another route).
- A wpMCP write that changes or strips a stored field it was not asked to change.
- Writing without a snapshot, or a write that cannot be rolled back despite a reported snapshot.
- Reading data the documentation says is out of reach, such as orders, customers, credentials, snapshot contents or the audit log through an MCP tool.
- Authentication, transport (HTTPS) and rate-limit bypasses.
- Stored script injection through content written by the plugin.
- Leaking secrets or content through errors, logs or the audit log.

**Out of scope**

- Problems that need an attacker to already hold an administrator account, database access or file access.
- The behaviour of AI models, or a prompt injection that only leads to actions the site administrator has enabled, inside the limits described below.
- Vulnerabilities in WordPress, WooCommerce, Divi, other plugins or MCP clients. Please report those to their vendors.
- Disabled surfaces (`upload_media`, `wp_rest`, `clear_cache`) in this beta, unless they can be reached.
- Missing features listed under *Limitations* in the [README](README.md#limitations).
- Denial of service by an authenticated user who is allowed to call the tools, other than the bypass of a documented limit.

## Threat model summary

wpMCP assumes the AI agent may be manipulated, mistaken or compromised. It does not assume a malicious site administrator.

| Threat | What wpMCP does | What remains |
|---|---|---|
| **Prompt injection.** Text on the site (a post, product description or option) tells the agent to do something harmful. | Read-only by default. Writes are limited to the categories an administrator enabled. Post, page, layout and product content is filtered as for an ordinary user, with no `unfiltered_html`, and a write is refused if filtering would change any field of the saved record. The server instructions and the main read tools state that content is untrusted. Writes can be previewed (`dry_run`), and are snapshotted, verified and logged. | Within an enabled category, an injected instruction can still lead to an unwanted change. Your MCP client's approval prompt is the human check. |
| **Credential theft.** An Application Password is leaked, a client is compromised, or the agent itself reads the credential. A local agent with shell or file access can usually read any credential stored on the same computer. | Only the one designated agent user can connect; administrators have no implicit access. That user's Application Passwords work **only** on the wpMCP endpoint: other REST routes answer `401` and XML-RPC refuses the login, so the credential cannot go around the write policy. HTTPS required, per-user rate limits and a lockout, and an audit log that names the credential. Revoking the password cuts access at once. | A stolen password acts as that user on the wpMCP endpoint until you revoke it, within the policy ceiling. There is no per-credential scope or expiry. The user's normal login password is not confined; never give it to the agent. Designating an administrator is possible but not recommended. |
| **Agent mistakes.** The agent changes the wrong object, prices, or overwrites a human edit. | Preview with `dry_run`, `confirm` for consequential writes, conflict detection (`expected_modified`), snapshot before write, read-back after write and rollback. | Snapshots are not backups. Effects outside the database are not undone. `confirm` is a two-step tool flow, not a human-only gate. |
| **Data exposure to the AI provider.** | Orders, customers, coupons and privacy requests are out of reach, and secrets-like options are hidden. | Anything a tool returns is sent to your AI provider. |

The controls are summarised in the [README safety model](README.md#safety-model). Practical guidance is in [docs/CLIENT-STORE-SAFETY.md](docs/CLIENT-STORE-SAFETY.md).

## Safe harbour

We will not pursue action against researchers who act in good faith. Good-faith research means:

- test only against sites you own or have permission to test;
- do not access, modify or exfiltrate other people's data;
- no denial of service, no spam, no social engineering and no persistence;
- stop and report promptly through the private channel above;
- keep the details private until a fix is available or we agree otherwise.

Credit is opt-in: tell us whether you want to be named, and how (name or GitHub handle). We do not offer a bounty.
