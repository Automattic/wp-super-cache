# AGENTS.md

Agent instructions for the wp-super-cache repository.

## Agent skills

### Issue tracker

Issues live on GitHub at `Automattic/wp-super-cache` and are managed with the `gh` CLI. See `docs/agents/issue-tracker.md`.

### Release notes

Release notes go in a `### Release Notes` section of the PR description. There is no changelog file or `changelog/` directory: don't create one. See "Release notes for your PR" in `README.md`.

### Review before you ask for review

Do not open a PR or mark the work complete until you have reviewed the entire branch against `trunk`. Repeat the review after each round of changes. If you cannot complete the review, explain what blocked it to the contributor and stop before opening the PR.

1. Simplify first, because simplifying can introduce bugs of its own. In Claude Code, run `/simplify`.
2. Then ask a separate reviewer subagent to review the full diff if one is available. Otherwise, review it yourself. Check the change against the linked issue or, if there is none, the contributor’s request. Use the `requesting-code-review` skill from [superpowers](https://github.com/obra/superpowers/tree/main), which works in Claude Code, Codex and other agents. In Claude Code, `/code-review` also works.

Without these, use your tool's equivalents: a pass for needless complexity, then a code review for correctness, security, and whether the change does what the issue asks.

Repeat both steps until only minor findings, or none, are left. Fix the bugs your change introduces. If the review finds a bug that was there before your change, open an issue for it or mention it in the PR description; don't widen the PR to fix it.

In the PR description, summarize what the review found and what you fixed. If there were no findings, say so.

### Automatic review on GitHub

Maintainers can enable [Codex automatic review](https://developers.openai.com/codex/integrations/github/) for `Automattic/wp-super-cache` by selecting **All PRs** under **Review code** in Codex settings. This separate review runs on GitHub after submission. Contributors still need to complete the pre-PR review above.

### Test your fix

Run `make test` and `make test-integration`, but passing tests aren't enough: try the fix on a running site before you ask for review, and again after changes from review. Reproduce the bug first, then check that the fix makes it go away. Say in the PR description what you tested and how. `gh pr create --body` skips the PR template, so copy its sections from `.github/pull_request_template.md` yourself.

If the contributor asks for help testing, set up the site for them: `make up` starts WordPress in Docker at http://localhost:8888 (admin/password), with this checkout as the plugin. `make seed` adds test posts and pages, and `make wp CMD="..."` runs WP-CLI. Check `docker ps` first: if another project is using port 8888, start this one with `WP_ENV_PORT=8890 make up`.

The site runs on a port, and a request whose Host has a port only gets legacy wp-cache files: no supercache files, and nothing served by mod_rewrite. To test supercache or expert mode, name the port after `make up`, with `make wp CMD="config set WPSC_SUPERCACHE_PORT 8888 --raw"` (or 8890). For expert mode, update the mod_rewrite rules after that, so they match the port. Without it, a fix to supercache files or the rewrite rules looks tested when it isn't.

Then give them the steps to reproduce the bug and to check the fix.

### Triage labels

Five canonical triage labels (`needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`, `wontfix`) plus categories `bug` and `enhancement`. See `docs/agents/triage-labels.md`.

### Domain docs

Single-context layout — one `CONTEXT.md` and `docs/adr/` at the repo root. See `docs/agents/domain.md`.
