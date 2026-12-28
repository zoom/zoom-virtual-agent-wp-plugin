#!/usr/bin/env bash
# Builds build/zoom-virtual-agent.zip from the plugin files at the repo root.
# The archive root is a zoom-virtual-agent/ folder, so WordPress installs it
# as wp-content/plugins/zoom-virtual-agent. Only tracked plugin files ship;
# repo tooling (bin/, wp-env/, package.json, README.md) does not.
set -euo pipefail

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$repo_root"

plugin_paths=(zoom-virtual-agent.php uninstall.php readme.txt changelog.txt includes languages)
stage="build/stage"

mkdir -p build
rm -rf "$stage" build/zoom-virtual-agent.zip
mkdir -p "$stage/zoom-virtual-agent"

# Inside a git checkout, ship only tracked files. A copy without .git ships
# the plugin files on disk, minus macOS metadata.
list_plugin_files() {
	if git rev-parse --is-inside-work-tree >/dev/null 2>&1; then
		git ls-files --cached -- "${plugin_paths[@]}"
	else
		find "${plugin_paths[@]}" -type f ! -name '.DS_Store' ! -name '._*'
	fi
}

list_plugin_files \
	| tar -cf - -T - \
	| tar -xf - -C "$stage/zoom-virtual-agent"

(
	cd "$stage"
	find zoom-virtual-agent -type f \
		| LC_ALL=C sort \
		| zip -X -q ../zoom-virtual-agent.zip -@
)
rm -rf "$stage"

echo "Built build/zoom-virtual-agent.zip"
shasum -a 256 build/zoom-virtual-agent.zip
