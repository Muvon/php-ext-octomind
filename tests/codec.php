<?php

declare(strict_types=1);

use Octomind\NativeCodec;

require __DIR__ . '/helpers.php';

$codec = new NativeCodec('ws://example.test:1234/session');
check(!$codec->handshake(), 'Upgrade must wait for input');
$request = $codec->drain();
check(str_starts_with($request, "GET /session HTTP/1.1\r\n"), 'Wrong upgrade path');
check(preg_match('/Sec-WebSocket-Key: (.+)\r\n/', $request, $m) === 1, 'Missing handshake key');
$key = base64_encode(sha1($m[1] . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
$reply = "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n";
$codec->feed($reply);
check(!$codec->handshake(), 'Incomplete 101 accepted');
$codec->feed("Sec-WebSocket-Accept: $key\r\n\r\n\x01\x02he");
check($codec->handshake(), 'Upgrade failed');
check($codec->receive() === null, 'Fragment delivered as a message');
$codec->feed("\x89\x02hi\x80\x03llo\x82\x02\xff\x00");
checkMessage($codec, 9, 'hi');

checkFrame($codec->drain(), 10, 'hi');
checkMessage($codec, 1, 'hello');
checkMessage($codec, 2, "\xff\x00");
$codec->send('hello', false);
checkFrame($codec->drain(), 1, 'hello');
$codec->send("\0\xff", true);
checkFrame($codec->drain(), 2, "\0\xff");
expectFailure(fn () => $codec->send(str_repeat('x', 10 * 1024 * 1024 + 1), false), Exception::class, '10 MiB');
$codec->feed("\x88\x00");
checkMessage($codec, 8, '');
checkFrame($codec->drain(), 8, '');

$bad = new NativeCodec('ws://example.test/');
$bad->handshake();
$bad->drain();
$bad->feed($reply . "Sec-WebSocket-Accept: wrong\r\n\r\n");
expectFailure(fn () => $bad->handshake(), Exception::class);
echo "Event-loop codec tests passed\n";
