# Version compatibility

**Pin the Octomind server release, not a guessed WebSocket protocol version.** The client speaks the Octomind session server's JSON protocol. It does not check the server's release at connection time. The bind ack advertises individual capabilities; it is not a global protocol version.

| Component | Tested baseline | What the pin means |
|---|---|---|
| Octomind server | [0.76.7 release](https://github.com/muvon/octomind/releases/tag/0.76.7) | Use this exact server release to reproduce the integration tests. Older and newer releases are unverified, not necessarily incompatible. |
| Protocol source | [Wire types at `37e2418a`](https://github.com/muvon/octomind/blob/37e2418a5627316ff07ea8012c026eb348aca9e8/src/websocket/protocol.rs) · [server guide at the same revision](https://github.com/muvon/octomind/blob/37e2418a5627316ff07ea8012c026eb348aca9e8/doc/integration/01-websocket-server.md) | Reference for message names, fields and semantics. This pin concerns the application messages, not the underlying WebSocket transport. |
| PHP client runtime | PHP 8.5.13 and 8.6.0 (NTS and ZTS CLI) on Linux x86-64; native extension 0.1.1 | [Composer](../composer.json) requires PHP `^8.5.13` and `ext-octomind:^0.1.1`. These constraints neither install nor pin the remote server. Build the extension for the PHP ABI that will load it. |

## Native binaries

A PHP extension is a shared object loaded into an existing PHP process, not a standalone executable. The release builds link their Rust code into the extension, but use the host's libc and OpenSSL so TLS fixes can come from OS updates. A fully static libc would not make one module safe to load into both glibc and musl PHP processes. There is no Rust installation requirement on the host.

The portable glibc build targets the RHEL 9 environment (Rocky Linux 9, x86-64-v2); CI checks that no required glibc symbol is newer than 2.34 and also loads the same binary on Debian Bookworm. The musl build targets Alpine 3.21 (musl 1.2.5). These portable builds are NTS/non-debug; the Ubuntu 26.04 job builds both NTS and ZTS. Match libc, CPU, PHP module API and threading mode. Compatible system libraries, including `libssl.so.3` and `libcrypto.so.3`, must be present; a glibc version alone is not a compatibility guarantee. Run `php -n -d extension=/absolute/path/to/octomind.so --ri octomind` to check before enabling the module. Build from source for older libc, ZTS on other distributions, debug PHP, or other architectures.

## Reproduce the baseline

Pin the server in the environment that runs it. For Linux x86-64 the [CI check script](../ci/check.sh) names the exact release archive and verifies its SHA-256 before extraction. An application using a remotely managed server should confirm its release with the operator; a successful handshake alone doesn't establish compatibility.

From the client checkout, with development dependencies installed and the extension enabled:

```sh
octomind --version                         # expected: octomind 0.76.7
php --ri octomind                          # expected extension version: 0.1.1
composer check
OCTOMIND_BIN="$(command -v octomind)" python3 tests/live.py
```

The last command starts a disposable server and local model fixture; it does not send prompts to a paid provider.

## Capability negotiation

Read `capabilities` from the session bind ack (or the observer's `observing` event). Treat an absent feature as unavailable rather than inferring it from another feature's version. Two features also require the **client** to opt in on each bind:

| Server capability | Meaning for the client |
|---|---|
| `commands_v1` | Include it in `bind(capabilities: ...)` to get this session's callable command list in `ack.commands`. |
| `elicitation_v1` | Include it only if your application will answer MCP questions. Without it the session declines them. |
| `message_attachments_v1` | Send references to media already staged on the server. |
| `session_control_v1` | Use bind roles, cancel/close operations and request-correlated turn costs. |
| `run_events_v1` | Read delegated run events and request their log. |
| `stream_resume_v1` | Keep a session stream cursor and request replay on reconnect. |
| `observe_v1` | Subscribe to server-wide output on a dedicated read-only connection. |

## Coverage and limits

At this baseline the client sends all eight request types and exposes all 20 incoming session and observer event types. The [protocol guide](websocket.md) maps them to the PHP API. That is **message-type coverage**, not exhaustive end-to-end coverage: for example, the [live test](../tests/live.php) exercises idle cancellation, a missing run log and an expired elicitation, not their active or successful counterparts.

One numeric limit matters for replay: the wire uses unsigned 64-bit sequence numbers. PHP decodes integers above `PHP_INT_MAX` as strings in this client, but outbound `resume.after` and observer marks need a JSON integer. Do not cast an oversized cursor to a float or send it as a string; this client cannot resume exactly from that position. ACP over stdio and out-of-band media upload are outside the scope of this package.

**Before changing the supported release:** compare its wire types and capabilities with the pinned source; update the [request](../tests/requests.jsonl) and [event](../tests/events.jsonl) fixtures and client mappings where they differ. Run the checks above against the candidate binary. Update the CI archive version **and checksum**, then record the verified release and source revision here.
