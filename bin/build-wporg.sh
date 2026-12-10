#!/usr/bin/env bash
# Build the wordpress.org zip: dist/sitecourier-<version>-wporg.zip
# Usage: bin/build-wporg.sh [ref]   ref = git ref to build (default: working tree, incl. uncommitted files)
# The source is untouched; the self-updater is stripped from the copy (wordpress.org guideline 8).
set -euo pipefail
cd "$(dirname "$0")/.."
root=$PWD
ref=${1:-}
work=$(mktemp -d)
trap 'rm -rf "$work" "${idx:-}"' EXIT

if [ -n "$ref" ]; then
	tree=$ref
else
	# Snapshot the working tree (respects .gitignore) into a temporary index; never touches the real one.
	idx=$(mktemp -u)
	GIT_INDEX_FILE=$idx git add -A
	tree=$(GIT_INDEX_FILE=$idx git write-tree)
fi
git archive --format=tar "$tree" | tar -x -C "$work"

# Whitelist: only what users need.
stage=$work/stage/sitecourier
mkdir -p "$stage"
for p in sitecourier.php uninstall.php readme.txt LICENSE includes assets languages; do
	[ -e "$work/$p" ] && cp -a "$work/$p" "$stage/"
done

# Strip self-update code.
rm -f "$stage/includes/Updater.php"
sed -i '/^[[:space:]]*Updater::register();[[:space:]]*$/d' "$stage/includes/Plugin.php"
sed -i '/^ \* Update URI:/d' "$stage/sitecourier.php"
if grep -rniE 'Updater|Update URI|api\.github\.com' "$stage" --include='*.php' --include='*.js' --include='*.txt' >&2; then
	echo "build-wporg: updater references remain" >&2
	exit 1
fi

version=$(sed -n 's/^ \* Version:[[:space:]]*//p' "$stage/sitecourier.php")
mkdir -p "$root/dist"
zip="$root/dist/sitecourier-$version-wporg.zip"
rm -f "$zip"
(cd "$work/stage" && zip -qr -X "$zip" sitecourier)
echo "$zip"
