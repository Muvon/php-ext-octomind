# Using the Octomind WebSocket client

Start with the [installation instructions](../README.md) and the [runnable chat example](../examples/chat.php). This guide describes the [tested server protocol](compatibility.md), not ACP over stdio or an HTTP API.

## From connection to completed turn

1. Create an `Octomind\Client` with the server's `ws://` or `wss://` URL. If the server requires a token, pass it as the `token:` argument; the native transport sends it in the handshake. Use a trusted TLS endpoint when crossing a network.
2. Call `bind()` to create a session, or pass a session ID to create or resume a named one. The first `status` on the socket is a **connection welcome**. The later session greeting carries the bound `session_id`; use that ID even if you asked the server to name the session.
3. Call `message($sessionId, $content, requestId: $id)` with a unique ID. Sending does not consume replies. Read with `receive()`: an `ack` confirms receipt, not success; a `retry` is progress, not failure.
4. A started turn ends with `cost`. Match its `request_id` to your prompt: background turns can produce their own output. A pre-turn rejection (for example, an unreadable attachment) returns an `error` **without** a cost frame. If a running turn fails, an error can precede its cost frame. If `pending_work` is true, stay connected to receive the follow-up turn.
5. Call `disconnect()` to close your socket. That does **not** cancel the turn or unload the session. Use `cancel()` to stop work or `closeSession()` when the session is idle and you want to unload it.

## PHP operations and wire messages

Each operation sends one JSON text message with a `type` discriminator. For example, `$client->command('support-42', 'info', requestId: 'info-1')` sends:

```json
{"type":"command","session_id":"support-42","command":"info","request_id":"info-1"}
```

| PHP method → wire type | What to send and what to expect |
|---|---|
| `bind()` → `session` | Optional `cwd` is an absolute directory **on the server**; `role` selects the role for a newly created session. Pass client capabilities on each bind. See [capability negotiation](compatibility.md#capability-negotiation). |
| `message()` → `message` | Send text and/or attachment references. Each reference has `id`, `kind` (image, video or audio), `media_type`, `name` and `size`. Stage the bytes out of band; a client-side file path is not an upload. |
| `command()` → `command` | Send the name without a leading slash, plus a list of string arguments. Normal completion is a `status` with `data`, or an `error`. A command such as `done` with arguments can also start a turn after its command status. |
| `cancel()` → `cancel` | May be sent from a separate connection. A stopped turn ends with `cost.cancelled: true` on its output stream; an idle cancel receives only an ack. |
| `closeSession()` → `close` | Unload an idle session, leaving its log resumable. Look for completion status, not just the ack; a busy session can refuse. |
| `runLog()` → `run_log` | Request a delegated run's snapshot, or set `summary: true` for usage. Inspect `error` and `truncated` on the reply. If merging with live `run_event` frames, buffer them until the snapshot arrives, then apply only those newer than its `seq`. |
| `answer()` → `elicitation_response` | On an `elicitation` frame, use its session ID and question `id`. Send e.g. `['action' => 'accept', 'content' => ['size' => 'L']]`, or decline/cancel. Deduplicate re-sent questions by ID; `error.code === 'elicitation_gone'` means the question is no longer pending. |
| `observe()` → `observe` | Use a dedicated connection that has not bound a session. It becomes read-only and receives **all sessions**. Registration returns `observing`, not an ack. |

See the [method signatures](../src/Client.php) for named arguments and the [wire examples](../tests/requests.jsonl) for serialized requests.

## Reading and resuming streams

`receive()` blocks and drives heartbeat replies. It returns one `stdClass` event, or `null` on close. A transport failure throws; malformed JSON throws `JsonException` and an invalid envelope throws `UnexpectedValueException`. A server `error` is an **event**, not a PHP exception. The default 90-second timeout applies to socket I/O or an address connection attempt, not the whole turn. The message limit is 10 MiB.

| Incoming types | How to use them |
|---|---|
| `ack`, `status`, `error`, `cost` | Track acceptance, command results, failures and turn boundaries separately. |
| `assistant`, `thinking`, `tool_use`, `tool_result`, `mcp_notification`, `retry` | Render turn output and progress in arrival order. |
| `skill`, `evolution`, `injected`, `elicitation` | Handle session activity and requests for input, even between user prompts. |
| `run_event`, `run_log` | Track delegated runs; their `seq` is **not** the session's `stream_seq`. |
| `observing`, `stream_open`, `observed`, `stream_closed` | Track observer registration and per-session streams. The original event is inside `observed.frame`. |

JSON objects stay objects, lists stay arrays, and unknown types and fields remain visible. See [sample events](../tests/events.jsonl).

**Reconnect explicitly.** Store the bind ack's `stream` and the last `stream_seq` your application actually processed, not the highest sequence announced by the ack. On a new connection:

```php
$client->bind($sessionId, resume: ['stream' => $stream, 'after' => $lastProcessed]);
```

A successful resume takes over session output. If `ack.resumed` is true, process the missed frames **after the ack and before the session greeting**; waiting only for the greeting would discard replay. If false, the missing range was not replayed. Reconcile with your saved state; don't resubmit the prompt. For an observer, pass one mark per known session to `observe()`, each with `session_id`, `stream` and `after`. These marks control replay, not filtering; `stream_open.gap` reports missing history.
