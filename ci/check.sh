#!/usr/bin/env bash
set -euo pipefail
: "${RUNNER_TEMP:?set RUNNER_TEMP to a writable scratch directory}"

cargo fmt --check
cargo clippy --locked --lib --example test-peer -- -D warnings
cargo build --locked --release
module=$(realpath "${CARGO_TARGET_DIR:-target}/release/liboctomind.so")

# Enable the tested module for Composer, its subprocesses and the live client
# without changing the runner's php.ini or dropping its existing scan path.
mkdir -p "$RUNNER_TEMP/octomind-conf.d"
printf 'extension="%s"\n' "$module" > "$RUNNER_TEMP/octomind-conf.d/99-octomind.ini"
export PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR-}:$RUNNER_TEMP/octomind-conf.d"
php --ri octomind
composer validate --strict
composer install --prefer-dist --no-interaction
composer check

archive=octomind-0.76.7-x86_64-unknown-linux-musl.tar.gz
(
  cd "$RUNNER_TEMP"
  curl -fsSLO "https://github.com/muvon/octomind/releases/download/0.76.7/$archive"
  echo "ca7ba6ad961e1e657a9a7ff9b22238789cfe88e4eea7c4ded656f06a42799543  $archive" | sha256sum -c -
  tar -xzf "$archive" octomind
)
OCTOMIND_BIN="$RUNNER_TEMP/octomind" python3 tests/live.py
