#!/usr/bin/env bash

# Stop before wp-env does its slow work if something else holds this site's port.
# Docker only reports the clash after wp-env has built the site.
#
# Usage: check-port.sh <config> <override config> [port]

set -euo pipefail

config="$1"
override="$2"
port="$(node -e '
	const { existsSync, readFileSync } = require( "fs" );
	const [ port, ...files ] = process.argv.slice( 1 );
	const config = Object.assign( {}, ...files.filter( existsSync ).map( f => JSON.parse( readFileSync( f ) ) ) );
	// With autoPort, wp-env finds a free port itself.
	process.stdout.write( config.autoPort ? "" : String( port || config.port || "" ) );
' "${3:-}" "$config" "$override")"

if [ -n "${3:-}" ]; then
	advice="Set a different port in the make argument or environment variable"
else
	advice="Put a free port in $override, e.g. { \"port\": 8890 },"
fi

if [ -z "$port" ]; then
	exit 0
fi

# If Docker isn't running, let wp-env say so.
container="$(docker ps --filter "publish=$port" --format '{{.Names}}' 2>/dev/null | head -n 1)" || exit 0

if [ -n "$container" ]; then
	# This checkout's own site is already running. Docker Desktop on macOS puts
	# /host_mnt before the paths it reports. On WSL2 it can report paths that
	# don't name the checkout, so let wp-env decide there.
	mounts="$(docker inspect --format '{{range .Mounts}}{{println .Source}}{{end}}' "$container" | sed 's#^/host_mnt/#/#')"
	if grep -qxF "$(pwd -P)" <<<"$mounts" || grep -qE '^/(run/desktop|mnt/wsl)/' <<<"$mounts"; then
		exit 0
	fi
	holder="the container $container"
elif command -v lsof >/dev/null && lsof -nP -iTCP:"$port" -sTCP:LISTEN >/dev/null 2>&1; then
	holder="another program"
else
	exit 0
fi

echo "Error: port $port is in use by $holder. $advice and try again." >&2
exit 1
