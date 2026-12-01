#!/usr/bin/env bash
#
# Fixture test for replace-next-version-tag.sh.
#
# Runs the replacer on a throwaway git repo and checks the rules a release
# depends on:
#   - every $$next-version$$ token in plugin code is replaced, in any of the
#     forms WordPress code uses, and the release does not stop on any of them;
#   - the release tooling and markdown docs keep their tokens. The 3.1.2
#     release rewrote them in check-next-version-tag.sh, and the lint then
#     rejected the real placeholder on every PR;
#   - if the replacer can't list files, it fails instead of shipping tokens.
#
# Usage: scripts/test-replace-next-version-tag.sh

set -uo pipefail

ROOT=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
TOKEN='$$next-version$$'
FAILED=0

fail() {
	echo "FAIL: $*" >&2
	FAILED=1
}

TMP=$(mktemp -d)
DOCS_BEFORE=$(mktemp) # Outside the repo, so the replacer can't reach it.
trap 'rm -rf "$TMP" "$DOCS_BEFORE"' EXIT

mkdir -p "$TMP/scripts/includes" "$TMP/.github/workflows" "$TMP/inc" "$TMP/docs"
cp "$ROOT/scripts/replace-next-version-tag.sh" "$ROOT/scripts/check-next-version-tag.sh" "$TMP/scripts/"
cp "$ROOT"/scripts/includes/*.sh "$TMP/scripts/includes/"
cp "$ROOT/.github/workflows/lint-next-version.yml" "$TMP/.github/workflows/"

# Docs that explain the convention have to keep the token too.
echo "Use \`@since $TOKEN\` for new code." > "$TMP/docs/conventions.md"
cp "$TMP/docs/conventions.md" "$DOCS_BEFORE"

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
cp "$TMP/inc/plugin code.php" "$TMP/inc/expected.php"
# git quotes non-ASCII paths unless asked not to.
cp "$TMP/inc/plugin code.php" "$TMP/inc/café.php"
sed -i.bak "s/\\\$\\\$next-version\\\$\\\$/9.9.9/g" "$TMP/inc/expected.php" && rm "$TMP/inc/expected.php.bak"

(
	cd "$TMP" &&
		git init -q &&
		git add -A &&
		git -c user.name=test -c user.email=test@example.com -c commit.gpgsign=false -c core.hooksPath=/dev/null commit -q -m fixture
) || {
	echo "FAIL: could not set up the fixture repo" >&2
	exit 1
}

OUTPUT=$(bash "$TMP/scripts/replace-next-version-tag.sh" 9.9.9 </dev/null 2>&1)
STATUS=$?

[ "$STATUS" -eq 0 ] || fail "replacer exited $STATUS: $OUTPUT"

for f in "plugin code.php" "café.php"; do
	if ! diff -u "$TMP/inc/expected.php" "$TMP/inc/$f"; then
		fail "inc/$f was not fully replaced (diff above)"
	fi
done

cmp -s "$DOCS_BEFORE" "$TMP/docs/conventions.md" || fail "docs/conventions.md was changed; docs must keep their tokens"

for f in scripts/replace-next-version-tag.sh scripts/check-next-version-tag.sh .github/workflows/lint-next-version.yml; do
	if ! cmp -s "$ROOT/$f" "$TMP/$f"; then
		fail "$f was changed; release tooling must keep its tokens"
	fi
done

# If git grep can't list files, the release must stop rather than ship tokens.
# A copy of the tooling outside any git repo makes git grep fail.
NOGIT=$(mktemp -d)
trap 'rm -rf "$TMP" "$DOCS_BEFORE" "$NOGIT"' EXIT
mkdir -p "$NOGIT/scripts/includes"
cp "$ROOT/scripts/replace-next-version-tag.sh" "$NOGIT/scripts/"
cp "$ROOT"/scripts/includes/*.sh "$NOGIT/scripts/includes/"
echo "<?php // @since $TOKEN" > "$NOGIT/plugin.php"
if GIT_CEILING_DIRECTORIES="$NOGIT" bash "$NOGIT/scripts/replace-next-version-tag.sh" 9.9.9 </dev/null >/dev/null 2>&1; then
	fail "replacer exited 0 when git grep could not run"
fi

if [ "$FAILED" -eq 0 ]; then
	echo "OK: replace-next-version-tag.sh"
fi
exit "$FAILED"
