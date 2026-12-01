#!/usr/bin/env bash

# Adapted from https://github.com/Automattic/jetpack/blob/b3179d4347dcf73269985e1801b61bf53fbc441a/tools/replace-next-version-tag.sh

set -eo pipefail

BASE=$(cd $(dirname "${BASH_SOURCE[0]}")/.. && pwd)
. "$BASE/scripts/includes/chalk-lite.sh"
. "$BASE/scripts/includes/proceed_p.sh"

# Print help and exit.
function usage {
	cat <<-'EOH'
		usage: $0 [-v] <version>

		Replace every `$$next-version$$` token with the specified version, except
		in the release tooling under scripts/ and .github/ and in markdown files.
		It is meant for:
		 - `@since $$next-version$$`
		 - `@deprecated $$next-version$$`
		 - `@deprecated since $$next-version$$`
		 - `_deprecated_function( ..., 'prefix-$$next-version$$' )`, and other
		   WordPress deprecation functions
	EOH
	exit 1
}

if [[ $# -eq 0 ]]; then
	usage
fi

# Sets options.
VERBOSE=
while getopts ":vh" opt; do
	case ${opt} in
		v)
			if [[ -n "$VERBOSE" ]]; then
				VERBOSE="${VERBOSE}v"
			else
				VERBOSE="-v"
			fi
			;;
		h)
			usage
			;;
		:)
			die "Argument -$OPTARG requires a value."
			;;
		?)
			error "Invalid argument: -$OPTARG"
			echo ""
			usage
			;;
	esac
done
shift "$(($OPTIND - 1))"

if [[ -z "$VERBOSE" ]]; then
	function debug {
		:
	}
fi

# Determine the version
[[ -z "$1" ]] && die "A version must be specified."
VERSION="$1"
if ! grep -E -q '^[0-9]+(\.[0-9]+)+(-(a|alpha|beta)([-.]?[0-9]+)?)?$' <<<"$VERSION"; then
	proceed_p "Version $VERSION does not seem to be a valid version number." "Continue?"
fi
VE=$(sed 's/[&\\/]/\\&/g' <<<"$VERSION")

cd "$BASE"
# Every token is replaced, except in the release tooling under scripts/ and
# .github/, which defines and checks the token, and in markdown docs, which
# explain it. Both have to keep it. -z keeps non-ASCII paths unquoted.
while IFS= read -r -d '' FILE; do
	debug "Processing $FILE"
	sed -i.bak -e 's!\$\$next-version\$\$!'"$VE"'!g' "$FILE"
	rm "$FILE.bak" # We need a backup file because macOS requires it.
done < <( git grep -lz -F '$$next-version$$' -- . ':!scripts/' ':!.github/' ':!*.md' )

# The loop above can't see git grep fail, so check the result instead.
# git grep exits 1 when it finds nothing, which is what we want.
LEFT=0
git grep -q -F '$$next-version$$' -- . ':!scripts/' ':!.github/' ':!*.md' || LEFT=$?
case "$LEFT" in
	0) die 'A $$next-version$$ token is still there after replacing.' ;;
	1) ;;
	*) die "git grep failed (exit $LEFT), so tokens may not have been replaced." ;;
esac
