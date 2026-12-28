#!/usr/bin/env bash
# Builds the plugin ZIP, installs it in a running wp-env site, and runs
# tests/test-snippet.php inside WordPress.
#
# Usage: bin/test.sh <latest|min> [snippet ...]
# Start the environment first: npm run env:latest -- start
# Each extra argument is a real Zoom snippet that must be accepted and printed.
set -euo pipefail

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$repo_root"

env_name="${1:?Usage: bin/test.sh <latest|min> [snippet ...]}"
shift
wp_env=(npx wp-env --config="wp-env/${env_name}/.wp-env.json")

bin/build-zip.sh >/dev/null
"${wp_env[@]}" run cli wp plugin install wp-content/zva-build/zoom-virtual-agent.zip --force --activate
"${wp_env[@]}" run cli wp eval-file wp-content/zva-tests/test-snippet.php "$@"
