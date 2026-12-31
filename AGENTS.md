# AGENTS.md

Agent instructions for the wp-super-cache repository.

## Opening a PR

### Review before you ask for review

Open the PR as a draft with `gh pr create --draft` once the change works, before the simplify pass and code review, so that what they change shows up as commits. Don't mark it ready for review, or call the work complete, until you have reviewed the entire branch against `trunk`. Repeat the review after each round of changes. If you cannot complete the review, explain what blocked it to the contributor and leave the PR as a draft.

1. Simplify first, because simplifying can introduce bugs of its own. In Claude Code, run `/simplify`.
2. Then ask a separate reviewer subagent to review the full diff if one is available. Otherwise, review it yourself. Check the change against the linked issue or, if there is none, the contributor's request. Use the `requesting-code-review` skill from [superpowers](https://github.com/obra/superpowers/tree/main), which works in Claude Code, Codex and other agents. In Claude Code, `/code-review` also works.

Without these, use your tool's equivalents: a pass for needless complexity, then a code review for correctness, security, and whether the change does what the issue asks.

Commit and push the fixes from each pass separately, with a message that says what the pass found. Don't amend, squash or force-push the PR's commits: they are the record of the review, and the PR is squashed when it's merged. If a pass changes nothing, don't make an empty commit.

After each pass, update "Simplify and review" in the PR description with what it found and what you did about it, including findings you left alone and why. If it found nothing, say so. Only report passes you ran.

Repeat both steps until only minor findings, or none, are left. Fix the bugs your change introduces. If the review finds a bug that was there before your change, open an issue for it or mention it in the PR description; don't widen the PR to fix it. The exception is a security bug that was there before: issues and PRs are public, so tell the contributor to report it through [HackerOne](https://hackerone.com/automattic/) instead, and leave it out of the PR, including "Simplify and review", commits and comments. Tell the contributor that you left something out, not the PR.

When the review and the testing below are done and the description is up to date, mark the PR ready with `gh pr ready`. If changes are needed after that, push them as new commits and review again.

### Test your change

Run `make install` once, then `make lint`, `make test` and `make test-integration`. Passing tests aren't enough, so try the change on a running site before you ask for review, and again after changes from review. For a bug, reproduce it first, then check that the fix makes it go away. For a feature, go through what the issue asks for. A change that can't affect a running site, such as tests or tooling, doesn't need the site check, and a docs-only change doesn't need the test commands either; say so in the PR description.

To set up the site, run `make up`. It starts WordPress in Docker (admin/password), with this checkout as the plugin, and prints the site's address. That's http://localhost:8888 unless `.wp-env.override.json` sets another port, so use the address it prints. `make seed` adds test posts and pages, and `make wp CMD="..."` runs WP-CLI. The integration tests run in their own site, on port 8889 unless `.wp-env.tests.override.json` sets another.

Check `docker ps` before the first `make up`. If another project is using either port, put a free one in this checkout's override file for that site, e.g. `{ "port": 8890 }`. Git ignores both files, and every `make` target uses them. If the development site already exists, its database still has the old address after its port changes. Run `make up`, then update it with `make wp CMD="search-replace localhost:8888 localhost:8890 --skip-columns=guid"`, using its old and new ports.

The site runs on a port, and a request whose Host has a port only gets legacy wp-cache files: no supercache files, and nothing served by mod_rewrite. To test supercache or expert mode, name the port after `make up`, with `make wp CMD="config set WPSC_SUPERCACHE_PORT <port> --raw"`, using the port `make up` printed. For expert mode, update the mod_rewrite rules after that, so they match the port. Without it, a fix to supercache files or the rewrite rules looks tested when it isn't.

If the contributor asks for help testing, set up the site for them, then give them the steps to check the change, and to reproduce the bug if there is one.

### Write the PR description

`gh pr create --body` skips the PR template, so copy its sections from `.github/pull_request_template.md` yourself. Say what you tested and how.

Under `### Release Notes`, write a line for site owners. Leave it empty only if they won't notice the change, because an empty section keeps the PR out of the changelog. There is no changelog file or `changelog/` directory: don't create one. See "Release notes for your PR" in `README.md`.

## Agent skills

### Issue tracker

Issues live on GitHub at `Automattic/wp-super-cache` and are managed with the `gh` CLI. See `docs/agents/issue-tracker.md`.

### Triage labels

Five canonical triage labels (`needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`, `wontfix`) plus categories `bug` and `enhancement`. See `docs/agents/triage-labels.md`.

### Domain docs

Single-context layout — one `CONTEXT.md` and `docs/adr/` at the repo root. See `docs/agents/domain.md`.
