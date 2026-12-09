# AGENTS.md

Agent instructions for the wp-super-cache repository.

## Agent skills

### Issue tracker

Issues live on GitHub at `Automattic/wp-super-cache` and are managed with the `gh` CLI. See `docs/agents/issue-tracker.md`.

### Release notes

Release notes go in a `### Release Notes` section of the PR description. There is no changelog file or `changelog/` directory: don't create one. See "Release notes for your PR" in `README.md`.

### Triage labels

Five canonical triage labels (`needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`, `wontfix`) plus categories `bug` and `enhancement`. See `docs/agents/triage-labels.md`.

### Domain docs

Single-context layout — one `CONTEXT.md` and `docs/adr/` at the repo root. See `docs/agents/domain.md`.
