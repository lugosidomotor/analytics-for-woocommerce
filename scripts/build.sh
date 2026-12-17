#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
slug=analytics-for-woocommerce
version=$(awk '/^ \* Version:/ {print $3}' "$slug.php")
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]
test "$version" = "$(awk '/^Stable tag:/ {print $3}' readme.txt)"
grep -Fqx "const VERSION = '$version';" "$slug.php"
if [[ "${GITHUB_REF:-}" == refs/tags/* ]]; then
    test "$GITHUB_REF" = "refs/tags/v$version"
fi
mkdir -p dist
stage=$(mktemp -d)
trap 'rm -rf "$stage"' EXIT
mkdir "$stage/$slug"
cp -R assets includes LICENSE README.md readme.txt uninstall.php "$slug.php" "$stage/$slug/"
zipfile="$PWD/dist/$slug-$version.zip"
(cd "$stage" && zip -rqX "$stage/plugin.zip" "$slug" -x '*.DS_Store')
unzip -tq "$stage/plugin.zip"
mv "$stage/plugin.zip" "$zipfile"
echo "$zipfile"
