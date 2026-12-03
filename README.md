# Octomind for PHP

A blocking WebSocket client for the **Octomind session server**, for PHP 8.6. The Rust extension owns the connection, TLS and control frames. The Composer library exposes the session protocol and preserves the server's JSON objects. No Swoole, event loop, Octomind executable or third-party PHP library is needed in the client process.

## Install from this checkout

Build the extension **for the PHP installation that will load it**. On Linux, the build needs Rust/Cargo, a C toolchain, libclang, pkg-config, OpenSSL development files, and matching PHP CLI and development headers. If there are multiple PHP installations, set `PHP` and `PHP_CONFIG` to the absolute paths of the matching executables.

```sh
php -v
php-config --version
cargo build --release --locked
php -n -d "extension=$PWD/target/release/liboctomind.so" --ri octomind
install -m 755 target/release/liboctomind.so "$(php-config --extension-dir)/octomind.so"
```

The last command requires write access to your PHP extension directory. Add `extension=octomind.so` to the intended SAPI's configuration (use `php --ini` to locate the CLI configuration). Composer does **not** build or enable native extensions.

```sh
php --ri octomind
composer install --no-dev
```

Use `vendor/autoload.php` from this checkout, or consume it in another Composer project without waiting for a Packagist release:

```sh
composer config repositories.octomind path /absolute/path/to/octomind-php
composer require 'muvon/octomind:@dev'
```

### Send a prompt

Start a configured Octomind server, then run the example in another terminal:

```sh
octomind server --host 127.0.0.1 --port 8080
# From this checkout:
php examples/chat.php 'What tools are available?'
```

[examples/chat.php](examples/chat.php) is the complete receive loop. It binds an auto-named session, gets its ID from the greeting, sends a correlated prompt, prints assistant output and exits on **that prompt's** cost frame. Set `OCTOMIND_URL` and optionally `OCTOMIND_SERVER_TOKEN` for a different endpoint. Use `wss://` with a trusted TLS endpoint when crossing a network: `ws://` does not encrypt bearer tokens or messages.

## Client documentation

- [Using the WebSocket client](doc/websocket.md): session lifecycle, PHP methods and wire messages, turn completion, observation and reconnects.
- [Version compatibility](doc/compatibility.md): the tested Octomind server release, how to pin it, advertised capabilities and known limits.

## Development and verification

With the extension enabled:

```sh
composer install
cargo fmt --check
cargo clippy --locked --lib --example test-peer -- -D warnings
composer check
OCTOMIND_BIN=/absolute/path/to/octomind python3 tests/live.py
```

- `native/lib.rs`: native text transport; two direct Rust crates, `ext-php-rs` and `tungstenite`. `stubs/` describes the native class for tooling and is never autoloaded.
- `src/Client.php`: JSON mapping, session operations and event delivery. Server validation and capabilities remain authoritative.
- `composer check`: PHPStan at maximum level, PHPCS (PSR-12), and a loopback protocol suite covering all eight client operations and every server and observer event family, plus malformed/oversize frames, fragmentation, heartbeat and close handling.
- `tests/live.py`: real authenticated server, temporary home, locally trusted TLS proxy and deterministic loopback model. Exercises a complete PHP chat turn without provider credentials, as well as commands, replay, observation and session controls. Requires Python 3, OpenSSL CLI and Octomind 0.76.7 on Linux.

Verified platform: Linux x86-64, PHP 8.6 NTS. Native binaries are PHP-ABI- and platform-specific; none are bundled.
