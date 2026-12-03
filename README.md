# Octomind for PHP

Send prompts to an [Octomind](https://github.com/Muvon/octomind) session server from PHP, stream its replies, and reconnect to a session without resending the prompt. The client is blocking: your application reads one WebSocket event at a time. It needs neither Swoole nor a local Octomind executable when connecting to a remote server.

| Install | What it provides |
| --- | --- |
| `ext-octomind` (Rust extension) | The WebSocket connection, TLS and control frames. Build it for the PHP installation that will load it. |
| `muvon/octomind` (Composer library) | The `Octomind\Client` API for session messages, commands, observation and replay. Composer does not install the native extension. |

**Tested baseline:** PHP 8.6.0 NTS on Linux x86-64, extension 0.1.0, Octomind server 0.76.7. See [compatibility and limits](doc/compatibility.md) before using a different server release.

## Install

### 1. Build and enable the extension

On Linux, install Rust/Cargo, a C toolchain, libclang, pkg-config, OpenSSL development files, and the CLI and development headers for your target PHP. Check that `php` and `php-config` report the same version. If you have multiple installations, set `PHP` and `PHP_CONFIG` to the matching executables.

```sh
git clone https://github.com/Muvon/php-ext-octomind.git
cd php-ext-octomind
php -v
php-config --version
cargo build --release --locked
php -n -d "extension=$PWD/target/release/liboctomind.so" --ri octomind
install -m 755 target/release/liboctomind.so "$(php-config --extension-dir)/octomind.so"
```

The install step needs write access to the extension directory. Use `php --ini` to locate the CLI configuration and add `extension=octomind.so` there. If your app runs under FPM, enable it in FPM's configuration too.

### 2. Load the PHP client

To run the example from this checkout:

```sh
php --ri octomind          # Expected: Version => 0.1.0
composer install --no-dev
```

To use the checkout in **another application**, run these commands from that application's directory, substituting the actual checkout path:

```sh
composer config repositories.octomind path /absolute/path/to/php-ext-octomind
composer require 'muvon/octomind:@dev'
```

## Send your first prompt

If you already have a server, set `OCTOMIND_URL` to its WebSocket endpoint and, if required, supply `OCTOMIND_SERVER_TOKEN` through the environment. Use `wss://` for remote connections; `ws://` does not encrypt messages or tokens.

For a local session, start a configured Octomind server:

```sh
octomind server --host 127.0.0.1 --port 8080
```

In another terminal, from the client checkout:

```sh
php examples/chat.php 'What tools are available?'
```

The [example](examples/chat.php) connects to `ws://127.0.0.1:8080` by default, waits for the session ID, and prints the assistant's reply. It stops on the **cost event for its own request ID**, not on the first assistant message.

## Go further

- [WebSocket client guide](doc/websocket.md) — bind a session, handle errors, observe activity and resume after a disconnect.
- [Compatibility guide](doc/compatibility.md) — server pin, capabilities, protocol coverage and replay limits.
- [Issue tracker](https://github.com/Muvon/php-ext-octomind/issues) — report a problem with the PHP, extension and server versions. Omit tokens and private session content.

## Development

With the extension enabled:

```sh
composer install
cargo fmt --check
cargo clippy --locked --lib --example test-peer -- -D warnings
composer check
```

`composer check` runs PHPStan, PHPCS and the loopback protocol tests. To test against a real server on Linux, use Python 3, the OpenSSL CLI and an Octomind 0.76.7 binary. The test starts a local model fixture; no provider credentials are needed.

```sh
OCTOMIND_BIN=/absolute/path/to/octomind python3 tests/live.py
```

[Apache License 2.0](LICENSE)
