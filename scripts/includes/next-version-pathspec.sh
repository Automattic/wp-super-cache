# shellcheck shell=bash
# Where the $$next-version$$ token is replaced at release and checked on PRs:
# everywhere except the release tooling, which defines and checks the token,
# and markdown docs, which explain it. Shared by replace-next-version-tag.sh and
# check-next-version-tag.sh so the two can't drift apart.
NEXT_VERSION_PATHSPEC=(
	.
	':!scripts/'
	':!.github/'
	':(exclude,icase)*.md'
	':(exclude,icase)*.markdown'
)
