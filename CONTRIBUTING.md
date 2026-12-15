# Contributing to wpMCP

Thanks for helping. wpMCP gives an AI agent access to a live WordPress site, so the bar for changes is **safety first**: when in doubt, disable rather than build.

Found a vulnerability? Don't open a public issue. Follow [SECURITY.md](SECURITY.md) and use [private vulnerability reporting](https://github.com/Karolis01/wpMCP/security/advisories/new).

## Developer Certificate of Origin (DCO)

wpMCP is licensed under GPL-3.0-or-later. Contributions are accepted under the [Developer Certificate of Origin](https://developercertificate.org/): by signing off a commit you certify that you wrote the change or have the right to submit it under the project's licence.

Sign off every commit with `git commit -s`, which adds a line like this using your configured name and email:

```
Signed-off-by: Your Name <you@example.com>
```

Pull requests with commits that lack a `Signed-off-by` line will be asked to fix them (`git commit --amend -s`, or `git rebase --signoff` for several commits). The pull request template has a checkbox for this.

## Development setup

You need PHP 8.2 and Docker. (The CI and the helper scripts run PHP in a pinned container, so a host PHP is optional.)

```sh
git clone <your fork>
cd wpMCP

php tests/run.php          # plugin logic against a simulated WordPress (expects 40 PASS, 0 FAIL)
php tests/unit/run.php     # containment unit tests against a simulated WordPress
php tests/unit/kapp-v02-safety.php   # write-policy, confirmation and conflict tests
```

These are fast and need no WordPress. They do **not** prove real HTTP authentication, database behaviour, WooCommerce correctness or Divi compatibility.

The other suites are in `tests/unit/` (each is a plain `php <file>` run that exits non-zero on failure); `scripts/ci/unit-tests.sh` runs all of them in the pinned PHP 8.2 container.

### Public CI checks

```sh
scripts/ci/lint.sh              # PHP 8.2 syntax lint
scripts/ci/composer-install.sh  # locked dev tooling (PHPCS, WPCS) into vendor/ (needs network)
scripts/ci/phpcs.sh             # coding standards; new violations fail
scripts/ci/unit-tests.sh        # tests/run.php and every tests/unit suite
scripts/build-release.sh        # reproducible release ZIP + checksum in dist/
scripts/ci/wp-runtime-smoke.sh  # real WordPress 7.1.5 + WooCommerce 11.3.1 MCP smoke
```

All tools run in digest-pinned containers, so Docker is required. Each step prints PASS or FAIL.

`wp-runtime-smoke.sh` starts a throw-away WordPress + MariaDB stack with Docker Compose, installs the built ZIP, creates a temporary agent user and Application Password inside the stack (never printed), and checks `initialize`, `tools/list`, a read-only call, a write refused by the default policy and plugin activation without fatals. Because the stack has no HTTPS, it sets the plugin's development-only opt-in `KAPP_MCP_ALLOW_INSECURE_LOCAL` with `WP_ENVIRONMENT_TYPE=local`; the plugin honours it only for a loopback peer. Never use that opt-in on a real site. Set `WPMCP_SMOKE_PROJECT` (Docker project name) and `WPMCP_SMOKE_PORT` (loopback port) to run it next to other stacks.

Divi is **not** part of the public CI: Divi is commercial software and cannot be redistributed. Divi behaviour is therefore only exercised by maintainers on their own licensed copy.

## Coding standards

- WordPress Coding Standards (WPCS 3.4.1) and PHPCompatibilityWP, run by `scripts/ci/phpcs.sh`. Existing findings are recorded in `scripts/ci/phpcs-baseline.json`; **new** violations fail the check. Don't add `phpcs:ignore` to hide a security or database finding. The check rejects it.
- Tabs for indentation, WordPress naming (`Kapp_MCP_*` classes, `kapp_mcp_*` hooks and options: these legacy names are kept in this release, see the README's *Internal names*).
- Keep PHP syntax compatible with PHP 8.2 (the declared minimum).
- Every PHP file in `kapp-mcp/` carries `SPDX-License-Identifier: GPL-3.0-or-later` in its header.
- Escape output, sanitise and validate input, use nonces and capability checks on every admin action.
- Every tool needs a strict input schema (`additionalProperties: false`), bounds on sizes and counts, and a stable error code.
- Add a test with every behaviour change. Prefer a negative test (the thing that must be refused) as well as the happy path.
- No secrets, real URLs, emails or local paths in code, tests, fixtures or docs. Use `example.com`.

## Proposing changes

1. For anything beyond a small fix, **open an issue first** and describe the problem and the smallest change that solves it.
2. Branch from `main`, keep the pull request small and focused, and describe what it changes and how you tested it. State what you did **not** test.
3. Run the unit tests and the CI checks above before you push. Say which ones you could not run.
4. Update the README, CHANGELOG and any affected docs in the same pull request. Docs must describe only what the code does.
5. A maintainer reviews every pull request. Changes to the security-sensitive areas below get a closer review.

## Security-sensitive changes

These rules protect the people who install the plugin. A pull request that breaks one will not be merged.

- **Never widen write defaults.** A fresh install must stay read-only. A new write must be off until an administrator enables its category.
- **Never add an uncategorised tool.** Every tool declares exactly one category, and a tool without a valid category must stay hidden and refused.
- **Never let an MCP tool read or change the write policy, the agent-user setting, snapshots or the audit log.**
- **Snapshot before every write, fail closed.** If the snapshot can't be stored and verified, the write does not happen.
- **No new generic escape hatches**: no arbitrary REST dispatch, option or meta access outside an allowlist, file-path input, URL fetching, code or SQL execution.
- **Never widen the post-type allowlist** to orders, coupons, customers, privacy requests or internal records.
- **Don't raise or remove limits** (rate limits, retention, size bounds) without an issue discussing why.
- **No customer or other personal data in logs, errors, snapshots' metadata or the audit log.** The audit log records field names, not values, apart from price, stock and status.
- No new network calls or external services, and no telemetry.
- Don't weaken error handling. Failures return a stable code and never raw exception text or file paths.

If a change makes the plugin less safe by default, say so in the pull request description and expect it to be declined.

## Good first issues

These small, self-contained tasks come from the parked low-severity, non-security items. None widens what an agent can do. If you'd like one, comment on the issue first so we can confirm it is still wanted.

1. **Export the audit log.** The audit log (last 50 entries on the settings page, up to 5,000 stored) has no export. Add an administrator-only (`manage_options`, nonce) download as JSON or CSV, with tests. It must not add an MCP tool or any value that the log does not already hold. *Skills: PHP, WordPress admin.*
2. **Show an admin notice when the audit table cannot be written.** Today, if the audit table is not writable the write still proceeds and the failure is reported only through the `kapp_mcp_tool_error` action. Add a visible admin notice (no change to what is written or refused), with a test. *Skills: PHP, WordPress admin.*
3. **Mark the disabled `wp_rest` tool correctly.** It only does GET and HEAD but is not marked `readOnlyHint`. Fix the annotation and add a test that checks it. The tool stays disabled. *Skills: PHP.*
4. **Try another MCP client and write the setup guide.** Check whether a client other than those in the README (for example Cursor or Claude Desktop; ChatGPT currently supports only OAuth or no authentication, so it cannot connect) can connect with an Application Password header, and document the exact configuration shape (placeholder secrets only) or the reason it can't. *Skills: any MCP client, docs.*

## Licence

wpMCP is licensed under the GNU General Public License v3.0 or later (see [LICENSE](LICENSE)). By contributing you agree that your contribution is licensed under the same licence, and you certify the DCO above with your sign-off.
