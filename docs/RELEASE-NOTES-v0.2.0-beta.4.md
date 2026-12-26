# Guarded MCP 0.2.0-beta.4

Supervised beta for staging use with independent backups. It contains two fixes and nothing else. Both faults could delete posts **permanently**, so update before you use any write tool.

- **Clean-up of old undo snapshots.** After every write the plugin removes its own old snapshot records. On a site where a plugin or theme adds post types to its queries, and with 2,000 or more matching private records, that clean-up could also delete old private posts and pages of the site, without the trash and without a message. It now looks at its own records only.
- **Sites without a trash.** With `EMPTY_TRASH_DAYS` set to 0 WordPress deletes a post instead of moving it to the trash. The undo of a `create_post` deleted the new post permanently, and so did the clean-up after a `create_post` that failed. The undo is now refused, and a failed create leaves the post where it is and names it.

If you used beta.3 or older on such a site, compare your private pages with a backup. Neither fault leaves a trace in the audit log of the plugin beyond the write itself.

Install: new sites use `guarded-mcp-0.2.0-beta.4.zip`. Existing `kapp-mcp` installations first update in place with `wpMCP-0.2.0-beta.4.zip` and "Replace current with uploaded". See [migration](GUARDED-MCP-MIGRATION.md). Settings, agent user, snapshots and the endpoint stay as they are.

Known limits that this version does not change: an undo can still take back a change that somebody else made during the write or in the same second.
