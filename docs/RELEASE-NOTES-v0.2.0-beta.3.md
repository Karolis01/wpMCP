# Guarded MCP 0.2.0-beta.3 — release candidate

Supervised beta for staging use with independent backups. Release gates are pending; this document does not claim a published release.

- Guarded MCP display name, guarded-mcp package and safe legacy-folder update package. Follow [migration](GUARDED-MCP-MIGRATION.md) before removing an old copy. Internal identifiers and REST URL remain unchanged.
- Read-only write_readiness diagnostics on get_post and wc_get_product describe stored-content filtering refusal using field names, fixed markup kinds, offsets and known/registered block names. Content, unsafe HTML, attribute values and arbitrary name-shaped tokens are withheld. Unknown/failed/large diagnostics preserve the read and do not weaken write checks.
- Read-only defaults and administrator-only opt-in categories are retained. Settings/destructive categories remain off by default; no new multisite, uploads, orders/customers, bulk tools or hosted relay.
- Previous beta.2 testing covered WordPress7.2/WooCommerce11.3.2/PHP8.2.36/Divi5.20.1. Beta.3 exact-ZIP testing is pending and must be recorded separately.
- Claude Code2.1.339 previously completed a noninteractive agent dry-run/write/rollback on beta.2. Codex CLI0.167.2 MCP read/refusal testing had no model turn; agent-driven Codex remains untested. ChatGPT Application Password connectivity remains unsupported.

The final tested ZIP hashes, main CI, independent leakage/migration review and asset re-download verification must be recorded before publication. WordPress.org submission remains blocked on the owner’s verified username and explicit approval. No announcements are authorized.
