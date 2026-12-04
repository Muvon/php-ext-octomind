<div align="center">
  <h1>Octomind for PHP</h1>
  <h3>Streaming PHP client for Octomind's WebSocket session server.</h3>
  <p>Send prompts from PHP, stream the replies, reconnect to a session without resending the prompt.<br />A native Rust extension carries the WebSocket, TLS and control frames — no Swoole, and no local Octomind executable when the server is remote.</p>

  [![CI](https://github.com/Muvon/php-ext-octomind/actions/workflows/check.yml/badge.svg)](https://github.com/Muvon/php-ext-octomind/actions/workflows/check.yml)
  [![PHP](https://img.shields.io/badge/PHP-%5E8.5.13-7c3aed?style=flat-square)](composer.json)
  [![Server](https://img.shields.io/badge/Octomind%20server-0.76.7%20tested-7c3aed?style=flat-square)](doc/compatibility.md)
  [![License](https://img.shields.io/badge/license-Apache%202.0-7c3aed?style=flat-square)](LICENSE)

  [Octomind harness](https://github.com/Muvon/octomind) · [Website](https://octomind.run) · [Quick Start](#quick-start) · [Client guide](doc/websocket.md) · [Compatibility](doc/compatibility.md) · [Issues](https://github.com/Muvon/php-ext-octomind/issues)
</div>

---

[Octomind](https://github.com/Muvon/octomind) runs coding-agent sessions; `octomind server` exposes them over WebSocket. This package lets a PHP application drive those sessions: create or resume one, send messages and commands, read every event in arrival order, observe all sessions, and replay what was missed after a disconnect. The high-level client is blocking — your application reads one event at a time with `receive()`.

Two pieces, one checkout:

| Piece | What it does |
| --- | --- |
| `ext-octomind` (Rust extension) | The WebSocket connection, TLS and control frames. Build it for the PHP installation that will load it. |
| `muvon/octomind` (Composer library) | The `Octomind\Client` API for session messages, commands, observation and replay. Composer does not install the native extension. |

**Tested baseline:** PHP 8.5.13 and 8.6.0 (NTS and ZTS) on Linux x86-64, extension 0.1.1, Octomind server 0.76.7. Other server releases are unverified, not necessarily incompatible — see [compatibility and limits](doc/compatibility.md).

## Quick Start

**1. Install and enable the extension** (Linux):

On Linux x86-64 with PHP 8.5.13 or 8.6, choose a [release asset](https://github.com/Muvon/php-ext-octomind/releases) for your runtime:

| PHP host | Asset label |
| --- | --- |
| Ubuntu 26.04 (NTS or ZTS) | `ubuntu26.04` |
| RHEL 9, Debian Bookworm, or compatible glibc host (glibc 2.34 or newer; NTS) | `linux-glibc2.34` |
| Alpine or compatible musl host (built on musl 1.2.5; NTS) | `linux-musl1.2.5` |

Match the PHP minor version, API number and threading mode (`nts` or `zts`) in the filename to `php -i`. If a release lacks your build, compile from source. The Linux binaries use system OpenSSL 3; [compatibility notes](doc/compatibility.md#native-binaries) explain the other requirements. Download just the matching `.so` and `.so.sha256` to an empty directory:

```sh
sha256sum -c octomind-*.so.sha256 && install -m 755 octomind-*.so "$(php-config --extension-dir)/octomind.so"
```

Otherwise build from source:

Prerequisites: Rust/Cargo, a C toolchain, libclang, pkg-config, OpenSSL development files, and the CLI plus development headers of the target PHP. `php` and `php-config` must report the same version; set `PHP` and `PHP_CONFIG` to the matching executables when you have several installations.

```sh
git clone https://github.com/Muvon/php-ext-octomind.git
cd php-ext-octomind
cargo build --release --locked
install -m 755 target/release/liboctomind.so "$(php-config --extension-dir)/octomind.so"
```

The install step needs write access to the extension directory. Add `extension=octomind.so` to the CLI configuration (`php --ini` locates it), and to FPM's configuration too if your app runs under FPM. Verify: `php --ri octomind` reports `Version => 0.1.1`.

**2. Load the PHP client:**

```sh
composer install --no-dev   # in this checkout, to run the example
```

To use the checkout in another application, run these from that application's directory:

```sh
composer config repositories.octomind path /absolute/path/to/php-ext-octomind
composer require 'muvon/octomind:@dev'
```

**3. Send your first prompt.** Start a configured Octomind server, then run the example from this checkout:

```sh
octomind server --host 127.0.0.1 --port 8080        # terminal 1
php examples/chat.php 'What tools are available?'   # terminal 2
```

[examples/chat.php](examples/chat.php) connects to `ws://127.0.0.1:8080`, waits for the session greeting, prints the assistant's reply and stops on the **cost event for its own request ID**, not on the first assistant message. Point it at another server with `OCTOMIND_URL`; supply `OCTOMIND_SERVER_TOKEN` when the server requires one. Use `wss://` across a network — `ws://` does not encrypt messages or tokens.

## The API in one loop

The core of the example, without its error handling:

```php
use Octomind\Client;

require __DIR__ . '/vendor/autoload.php';

$client = new Client('ws://127.0.0.1:8080');
$client->bind(requestId: 'bind');

$sent = false;
while (($event = $client->receive()) !== null) {
    if (!$sent && $event->type === 'status' && is_string($event->session_id ?? null)) {
        $client->message($event->session_id, 'Explain the auth module', requestId: 'prompt');
        $sent = true;
    } elseif ($event->type === 'assistant' && is_string($event->content ?? null)) {
        echo $event->content, PHP_EOL;
    } elseif ($event->type === 'cost' && ($event->request_id ?? null) === 'prompt') {
        break; // this turn is complete; background work may continue
    }
}
$client->disconnect();
```

Beyond messages, [`Octomind\Client`](src/Client.php) exposes these session operations:

| Method | What it does |
| --- | --- |
| `bind()` | Create or resume a session, opt into capabilities, replay missed events after a disconnect |
| `message()` | Send text and references to media already staged on the server |
| `command()` | Run session commands such as `info` or `done` |
| `cancel()` / `closeSession()` | Stop a running turn / unload an idle session |
| `runLog()` | Snapshot or usage summary of a delegated run |
| `answer()` | Accept, decline or cancel an MCP elicitation question |
| `observe()` | Read-only feed of all sessions on a dedicated connection |
| `receive()` | One event at a time; drives heartbeat replies; `null` on close |

Semantics, named arguments and reconnect rules: [WebSocket client guide](doc/websocket.md).

## Event-loop transports

For a coroutine server, use `Octomind\NativeCodec` rather than calling the blocking client from a worker. The codec performs no I/O: call `handshake()`, write the bytes from `drain()`, and `feed()` bytes from the peer until the handshake succeeds. Then call `receive()` until it returns null (needs more input, not EOF). It returns `[opcode, payload]`; drain after each call to send control replies. Call `send($payload, $binary)` and drain for application writes. Serialize all writes on the stream, enforce I/O deadlines and handle EOF in the event loop. For `wss://`, the caller must provide an authenticated TLS stream. See [the codec test](tests/codec.php) for a complete exchange.

## Development

With the extension enabled:

```sh
composer install
cargo fmt --check
cargo clippy --locked --lib --example test-peer -- -D warnings
composer check
```

`composer check` runs PHPStan, PHPCS and the loopback protocol tests. To test against a real server on Linux, use Python 3, the OpenSSL CLI and an Octomind 0.76.7 binary; the test starts a local model fixture, so no provider credentials are needed:

```sh
OCTOMIND_BIN=/absolute/path/to/octomind python3 tests/live.py
```

Report problems in the [issue tracker](https://github.com/Muvon/php-ext-octomind/issues) with the PHP, extension and server versions. Omit tokens and private session content.

## Releases

Push a tag matching the extension version in `Cargo.toml` (for example, `0.1.1` or `v0.1.1`) with release notes under the matching `## [0.1.1]` heading in [CHANGELOG.md](CHANGELOG.md). Tag CI runs the same checks as branches and pull requests, then publishes a GitHub Release with a separate extension binary and SHA-256 checksum for each PHP build. The tag also identifies the Composer library source; this workflow does not publish to a package registry.

## License

Apache License 2.0 — see [LICENSE](LICENSE).

---

<div align="center">
  <strong>Octomind for PHP</strong> by <a href="https://muvon.io">Muvon</a> · <a href="https://octomind.run">Website</a> · <a href="https://github.com/Muvon/octomind">Octomind harness</a>
</div>
