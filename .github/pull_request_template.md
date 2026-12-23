Fixes #

## What changed

<!-- What was wrong or missing, and what the PR changes. -->

## How I tested it

<!--
Steps on a running site: what you did and what you see now. For a bug, also what you saw
before the fix.
Automated tests alone aren't enough. See "Test your change" in AGENTS.md, including how to
set up the Docker site and why supercache needs WPSC_SUPERCACHE_PORT there. If the change
can't affect a running site, such as docs or tests, say so.
-->

## Checklist

- [ ] Ran a simplify pass, then a code review, and fixed everything my change introduced, apart from minor findings. See "Review before you ask for review" in AGENTS.md.
- [ ] Tested the change on a running site, as described above, or it can't affect one.
- [ ] `make lint`, `make test` and `make test-integration` pass, or this PR only changes docs.

<!--
The release note is copied into the changelog. Write one line for site owners, starting with
"Fix:", "Added:" or "Changed:". If site owners won't notice the change, delete the line and
leave the heading, and the PR is left out of the changelog. Keep this section last.
-->
### Release Notes

* Fix: replace this line with what site owners will notice.
