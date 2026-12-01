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

		Replace the `$$next-version$$` token in doc tags with the specified version.
		Recognized patterns:
		 - `@since $$next-version$$`
		 - `@deprecated $$next-version$$`
		 - `@deprecated since $$next-version$$`
		 - `_deprecated_function( ..., 'prefix-$$next-version$$' )`
		   Other WordPress deprecation functions also work. The call must be on one
		   line, indented with tabs, and the '$$next-version$$' token must be in a
		   single-quoted string.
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
EXIT=0
T='\$\$next-version\$\$'
# Release tooling defines and checks the token, so it has to keep it.
while IFS= read -r FILE; do
	debug "Processing $FILE"

	# Only the patterns listed in usage(). A token anywhere else is left alone and
	# reported below, rather than silently replaced.
	sed -i.bak -E \
		-e "s!(@since[[:space:]]+)$T!\1$VE!" \
		-e "s!(@deprecated([[:space:]]+since)?[[:space:]]+)$T!\1$VE!" \
		-e "s!^(	+_deprecated_[a-z_]+\(.*'[^']*)$T([^']*')!\1$VE\2!" \
		"$FILE"
	rm "$FILE.bak" # We need a backup file because macOS requires it.

	while IFS=':' read -r LINE DUMMY; do
		EXIT=1
		if [[ -n "$CI" ]]; then
			echo "::error file=$FILE,line=$LINE::"'Unexpected `$$next-version$$` token.'
		else
			error "$FILE:$LINE:"' Unexpected `$$next-version$$` token.'
		fi
	done < <( grep --line-number -F '$$next-version$$' "$FILE" )
done < <( git grep -l -F '$$next-version$$' -- . ':!scripts/' ':!.github/' )

exit $EXIT
