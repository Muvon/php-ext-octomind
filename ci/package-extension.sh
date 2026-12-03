#!/bin/sh
# Package the actual PHP module, not the Action runner's notion of its ABI.
set -eu
module=$(realpath "$1")
platform=$2
out=$3
tag=${4:-}
version=$(php -n -d "extension=$module" -r 'echo phpversion("octomind") ?: exit(1);')
if [ -n "$tag" ] && [ "${tag#v}" != "$version" ]; then
    echo "Tag $tag does not match extension version $version" >&2
    exit 1
fi
php_build=$(php -n -r 'printf("%d.%d-%s", PHP_MAJOR_VERSION, PHP_MINOR_VERSION, PHP_ZTS ? "zts" : "nts");')
api=$(php -ni | awk '/^PHP API => / {print $4}')
case "$api" in ''|*[!0-9]*) echo "Invalid PHP API: $api" >&2; exit 1 ;; esac
asset="octomind-$version-php$php_build-api$api-$platform-$(uname -m).so"
mkdir -p "$out"
cd "$out"
cp "$module" "$asset"
sha256sum "$asset" > "$asset.sha256"
