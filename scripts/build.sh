#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
slug=analytics-for-woocommerce
version=$(awk '/^ \* Version:/ {print $3}' "$slug.php")
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]
mkdir -p dist
stage=$(mktemp -d)
trap 'rm -rf "$stage"' EXIT
mkdir "$stage/$slug"
cp -R assets includes LICENSE README.md "$slug.php" "$stage/$slug/"
zipfile="$PWD/dist/$slug-$version.zip"
(cd "$stage" && zip -rqX "$stage/plugin.zip" "$slug" -x '*.DS_Store')
unzip -tq "$stage/plugin.zip"
mv "$stage/plugin.zip" "$zipfile"
echo "$zipfile"
