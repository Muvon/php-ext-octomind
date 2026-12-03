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

## Client API

```php
use Octomind\Client;

$client = new Client('wss://agent.example.org/', token: $token, timeoutSeconds: 90);
$client->bind('support-42', capabilities: ['commands_v1'], requestId: 'bind-1');
while (($event = $client->receive()) !== null) {
    // Welcome, ack, session greeting, command results and asynchronous output
    // share this connection. An ack confirms receipt, not command completion.
    if ($event->type === 'status' && ($event->session_id ?? null) === 'support-42') {
        break;
    }
    if ($event->type === 'error') {
        throw new RuntimeException($event->message);
    }
}
```

| Method | Octomind operation |
|---|---|
| `bind(sessionId:, cwd:, role:, resume:, capabilities:, requestId:)` | Create, rebind or resume. All parameters are optional. The cwd is on the **server**. Ask for `commands_v1` to receive the available commands in the ack. |
| `message(sessionId, content, attachments:, requestId:)` | Start a turn. Attachments carry `id`, `kind` (image, video or audio), `media_type`, `name` and `size`. Stage media out of band; the WebSocket does not upload files. |
| `command(sessionId, command, args:, requestId:)` | Execute any server-supported command; omit the leading slash. Normal completion is a status with `data`, not the ack. |
| `cancel(sessionId, requestId:)` | Stop a running turn, including from a separate connection. An idle cancel is acknowledged too. |
| `closeSession(sessionId, requestId:)` | Unload an idle session on the server; the saved session remains resumable. |
| `runLog(sessionId, runId, summary:, requestId:)` | Request a delegated run log or its usage summary. Inspect the reply's `error` and `truncated` fields. |
| `answer(sessionId, id, result, requestId:)` | Answer an MCP elicitation. Advertise `elicitation_v1` on each bind only if you handle these events. Supply e.g. `['action' => 'accept', 'content' => ['size' => 'L']]`, or decline/cancel. |
| `observe(sessions:)` | On a dedicated, unbound connection, subscribe to **all** sessions. Optional marks are replay positions, not filters. The connection becomes read-only. |
| `receive()` / `disconnect()` | Read one event / close the local transport. Disconnecting does **not** cancel a turn or unload a session. |

**Receiving.** Call `receive()` throughout the connection's lifetime to drive heartbeats. It blocks until the next application event, a close (returns `null`), or transport failure (throws). The timeout is per socket I/O or address connection attempt, not an overall turn deadline. TLS uses the native trust store; no redirect or automatic retry can resend a token or duplicate a turn. The wire limit is 10 MiB per message. Transport failures throw exceptions; malformed JSON throws `JsonException`; invalid envelopes throw `UnexpectedValueException`. An Octomind `error` is a normal event, not a transport exception.

All incoming event types use the same representation: `stdClass` for JSON objects, arrays for lists, strings for integers larger than PHP's integer range. Unknown types and fields remain visible. This includes thinking, assistant output, tool calls/results, costs/accounting, MCP notifications, skills, evolution, injections, retries, run events/logs and elicitation. Observer frames expose `observing`, `stream_open`, nested `observed.frame` and `stream_closed`.

**Correlation and resume.** Choose a unique request ID per operation. Wait for the matching `cost.request_id` to finish a prompt; a pre-turn rejection can send just an error, and `retry` is not terminal. Stay connected on `pending_work` to see later turns. Save the bind ack's `stream` and each consumed event's `stream_seq`. On a new connection pass `resume: ['stream' => $stream, 'after' => $lastSeq]` to bind. A true `ack.resumed` guarantees replay; false signals a gap, **not** permission to resend the prompt. For observation, pass a list of marks with `session_id`, `stream` and `after` and inspect `stream_open.gap`.

## Development and verification

The protocol baseline is [Octomind 0.76.7's wire types](https://github.com/muvon/octomind/blob/37e2418a5627316ff07ea8012c026eb348aca9e8/src/websocket/protocol.rs) and its [server guide](https://github.com/muvon/octomind/blob/37e2418a5627316ff07ea8012c026eb348aca9e8/doc/integration/01-websocket-server.md). Octolib is not linked: model execution is on the server, not in this client.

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
