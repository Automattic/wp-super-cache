#!/usr/bin/env bash
#
# Fixture test for the $$next-version$$ release tooling.
#
# Runs replace-next-version-tag.sh and check-next-version-tag.sh in a throwaway
# git repo and checks the rules a release depends on:
#   - every token in plugin code is replaced, in any of the forms WordPress code
#     uses, and the release does not stop on any of them;
#   - the release tooling and markdown docs keep their tokens. The 3.1.2
#     release rewrote them in check-next-version-tag.sh, and the lint then
#     rejected the real placeholder on every PR;
#   - if the replacer can't list files, it fails instead of shipping tokens;
#   - the PR lint ignores markdown, like the replacer, but still checks code.
#
# Usage: scripts/test-next-version-tag.sh

set -uo pipefail

# A caller's GIT_DIR (from a git hook, say) would point the fixture's git
# commands at the real repository.
unset GIT_DIR GIT_WORK_TREE GIT_INDEX_FILE

ROOT=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
TOKEN='$$next-version$$'
DOCS=( docs/conventions.md docs/RELEASING.markdown docs/NOTES.MD )
FAILED=0

fail() {
	echo "FAIL: $*" >&2
	FAILED=1
}

# Commit in the fixture repo without the developer's signing or hooks.
commit() {
	git -c user.name=test -c user.email=test@example.com -c commit.gpgsign=false -c core.hooksPath=/dev/null commit -q "$@"
}

TMP=$(mktemp -d)
BEFORE=$(mktemp -d) # Outside the repo, so the replacer can't reach it.
NOGIT=$(mktemp -d)
trap 'rm -rf "$TMP" "$BEFORE" "$NOGIT"' EXIT

copy_tooling() { # destination
	mkdir -p "$1/scripts/includes"
	cp "$ROOT/scripts/replace-next-version-tag.sh" "$ROOT/scripts/check-next-version-tag.sh" "$1/scripts/"
	cp "$ROOT"/scripts/includes/*.sh "$1/scripts/includes/"
}

copy_tooling "$TMP"
mkdir -p "$TMP/.github/workflows" "$TMP/inc" "$TMP/docs"
cp "$ROOT/.github/workflows/lint-next-version.yml" "$TMP/.github/workflows/"

# Docs that explain the convention have to keep the token too.
for doc in "${DOCS[@]}"; do
	echo "Use \`@since $TOKEN\` for new code." > "$TMP/$doc"
	mkdir -p "$BEFORE/docs"
	cp "$TMP/$doc" "$BEFORE/$doc"
done

# Each line holds one token in a form plugin code might use.
cat > "$TMP/inc/plugin code.php" <<EOF
<?php
/**
 * @since $TOKEN
 * @deprecated $TOKEN
 * @deprecated since $TOKEN Use something else (added @since $TOKEN).
 */
function wpsc_old() {
	_deprecated_function( __FUNCTION__, 'WP Super Cache $TOKEN' );
	_deprecated_function( __FUNCTION__, "$TOKEN" );
    _deprecated_argument( __FUNCTION__, '$TOKEN' );
	return apply_filters_deprecated( 'wpsc_x', array(), '$TOKEN', 'wpsc_y' );
}
EOF
sed "s/\\\$\\\$next-version\\\$\\\$/9.9.9/g" "$TMP/inc/plugin code.php" > "$BEFORE/expected.php"
# git quotes non-ASCII paths unless asked not to.
cp "$TMP/inc/plugin code.php" "$TMP/inc/café.php"

( cd "$TMP" && git init -q && git add -A && commit -m fixture ) || {
	echo "FAIL: could not set up the fixture repo" >&2
	exit 1
}

# The replacer.
OUTPUT=$(bash "$TMP/scripts/replace-next-version-tag.sh" 9.9.9 </dev/null 2>&1)
STATUS=$?
[ "$STATUS" -eq 0 ] || fail "replacer exited $STATUS: $OUTPUT"

for f in "plugin code.php" "café.php"; do
	if ! diff -u "$BEFORE/expected.php" "$TMP/inc/$f"; then
		fail "inc/$f was not fully replaced (diff above)"
	fi
done

for doc in "${DOCS[@]}"; do
	cmp -s "$BEFORE/$doc" "$TMP/$doc" || fail "$doc was changed; docs must keep their tokens"
done

for f in scripts/replace-next-version-tag.sh scripts/check-next-version-tag.sh .github/workflows/lint-next-version.yml; do
	cmp -s "$ROOT/$f" "$TMP/$f" || fail "$f was changed; release tooling must keep its tokens"
done

# If git grep can't list files, the release must stop rather than ship tokens.
# A copy of the tooling outside any git repo makes git grep fail.
copy_tooling "$NOGIT"
echo "<?php // @since $TOKEN" > "$NOGIT/plugin.php"
OUTPUT=$(GIT_CEILING_DIRECTORIES="$NOGIT" bash "$NOGIT/scripts/replace-next-version-tag.sh" 9.9.9 </dev/null 2>&1)
STATUS=$?
if [ "$STATUS" -eq 0 ] || ! grep -q 'git grep failed' <<<"$OUTPUT"; then
	fail "replacer did not stop on a git grep failure (exit $STATUS): $OUTPUT"
fi

# The PR lint: a markdown doc may quote a real past version, code may not.
lint() { # base commit
	( cd "$TMP" && bash scripts/check-next-version-tag.sh "$1" 2>&1 )
}
( cd "$TMP" && git checkout -q -- . && git rev-parse HEAD ) > "$BEFORE/base" || fail "could not reset the fixture repo"
BASE_COMMIT=$(cat "$BEFORE/base")

echo 'Introduced in `@since 3.1.2`.' > "$TMP/docs/adr.md"
( cd "$TMP" && git add docs/adr.md && commit -m adr )
OUTPUT=$(lint "$BASE_COMMIT") || fail "lint flagged a past version quoted in markdown: $OUTPUT"

printf '<?php\n/**\n * @since 1.2.3\n */\n' > "$TMP/inc/new.php"
( cd "$TMP" && git add inc/new.php && commit -m code )
if OUTPUT=$(lint "$BASE_COMMIT"); then
	fail "lint passed a hard-coded @since in code"
fi

# In CI a base ref that isn't there would otherwise pass every PR unchecked.
if OUTPUT=$( cd "$TMP" && CI=true bash scripts/check-next-version-tag.sh origin/no-such-branch 2>&1 ); then
	fail "lint passed in CI without a base ref to compare against: $OUTPUT"
fi

if [ "$FAILED" -eq 0 ]; then
	echo "OK: next-version tooling"
fi
exit "$FAILED"
