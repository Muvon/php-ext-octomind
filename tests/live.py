"""Run the PHP client against a disposable, authenticated Octomind server behind TLS."""
import asyncio
import json
import os
import secrets
import shutil
import ssl
import subprocess
import tempfile
import threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


class Model(BaseHTTPRequestHandler):
    def do_POST(self):
        request = json.loads(self.rfile.read(int(self.headers["Content-Length"])))
        assert self.path == "/v1/chat/completions" and request["model"] == "fixture"
        reply = {"role": "assistant", "content": "fixture reply"}
        body = {"id": "1", "model": "fixture", "created": 1,
                "choices": [{"index": 0, "message": reply, "finish_reason": "stop"}],
                "usage": {"prompt_tokens": 10, "completion_tokens": 2, "total_tokens": 12}}
        mime = "application/json"
        if request.get("stream"):
            mime = "text/event-stream"
            body["choices"][0]["delta"] = body["choices"][0].pop("message")
            data = f"data: {json.dumps(body)}\n\ndata: [DONE]\n\n"
        else:
            data = json.dumps(body)
        self.send_response(200)
        self.send_header("Content-Type", mime)
        self.end_headers()
        self.wfile.write(data.encode())

    def log_message(self, fmt, *args):
        pass


async def pipe(reader, writer):
    try:
        while chunk := await reader.read(65536):
            writer.write(chunk)
            await writer.drain()
    finally:
        writer.close()


async def run(home, model_port):
    binary = shutil.which(os.environ.get("OCTOMIND_BIN", "octomind"))
    if not binary:
        raise RuntimeError("Set OCTOMIND_BIN to Octomind 0.76.7")
    token = secrets.token_hex(16)
    cert, key = str(home / "cert.pem"), str(home / "key.pem")
    subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
                    "-subj", "/CN=fixture", "-addext", "subjectAltName=IP:127.0.0.1",
                    "-keyout", key, "-out", cert], check=True, stderr=subprocess.DEVNULL)
    tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    tls.load_cert_chain(cert, key)
    env = {"HOME": str(home), "PATH": "/usr/bin:/bin", "OCTOMIND_SERVER_TOKEN": token,
           "OCTOMIND_MEDIA_ROOT": str(home),
           "OLLAMA_API_URL": f"http://127.0.0.1:{model_port}/v1/chat/completions"}
    server = await asyncio.create_subprocess_exec(
        binary, "server", "task_refiner", "--sandbox", "--port", "0",
        "-c", 'model.name="ollama:fixture"', "-c", "telemetry=false", "-c", "auto_capabilities=false",
        env=env, cwd=home, stdout=asyncio.subprocess.PIPE, stderr=asyncio.subprocess.STDOUT)
    try:
        while line := await server.stdout.readline():
            if b"WebSocket server started on ws://" in line:
                port = int(line.strip().rsplit(b":", 1)[1])
                break
            print(line.decode().rstrip(), flush=True)
        else:
            raise RuntimeError("Octomind did not start")

        async def relay(client, tls_writer):
            upstream, writer = await asyncio.open_connection("127.0.0.1", port)
            await asyncio.gather(pipe(client, writer), pipe(upstream, tls_writer), return_exceptions=True)

        async with await asyncio.start_server(relay, "127.0.0.1", 0, ssl=tls) as proxy:
            url = f"wss://127.0.0.1:{proxy.sockets[0].getsockname()[1]}"
            client_env = dict(os.environ, OCTOMIND_SERVER_TOKEN=token, OCTOMIND_URL=url, SSL_CERT_FILE=cert)
            for args in ([ROOT / "tests/live.php", url, str(home)], [ROOT / "examples/chat.php", "Hello"]):
                php = await asyncio.create_subprocess_exec("php", *args, env=client_env)
                try:
                    if await php.wait() != 0:
                        raise RuntimeError(f"{args[0].name} failed")
                finally:
                    if php.returncode is None:
                        php.kill()
                        await php.wait()
    finally:
        if server.returncode is None:
            server.terminate()
            await server.wait()


if __name__ == "__main__":
    with tempfile.TemporaryDirectory(prefix="octomind-sdk-") as home, ThreadingHTTPServer(("127.0.0.1", 0), Model) as model:
        threading.Thread(target=model.serve_forever, daemon=True).start()
        asyncio.run(asyncio.wait_for(run(Path(home), model.server_port), timeout=90))
