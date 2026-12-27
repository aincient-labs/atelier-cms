"""A model that answers when it is told to. Speaks enough of the OpenAI API for a console turn.

GET /v1/models · POST /v1/chat/completions · POST /hold, /go · GET /asked (how many calls, how many wait)
"""
import json
import threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

go = threading.Event()
go.set()
lock = threading.Lock()
asked = {"calls": 0, "waiting": 0}


class Stub(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def log_message(self, *args):
        pass

    def say(self, body, kind="application/json"):
        raw = body if isinstance(body, bytes) else json.dumps(body).encode()
        self.send_response(200)
        self.send_header("Content-Type", kind)
        self.send_header("Content-Length", str(len(raw)))
        self.end_headers()
        self.wfile.write(raw)

    def do_GET(self):
        if self.path.endswith("/models"):
            return self.say({"object": "list", "data": [{"id": "stub-1", "object": "model"}]})
        with lock:
            self.say(dict(asked))

    def do_POST(self):
        wants = json.loads(self.rfile.read(int(self.headers.get("Content-Length") or 0)) or b"{}")
        if self.path == "/hold":
            go.clear()
            return self.say({})
        if self.path == "/go":
            go.set()
            return self.say({})
        with lock:
            asked["calls"] += 1
            asked["waiting"] += 1
        go.wait(300)
        with lock:
            asked["waiting"] -= 1
        head = {"id": "stub", "created": 0, "model": "stub-1"}
        text = "The stand-in model answers."
        usage = {"prompt_tokens": 5, "completion_tokens": 5, "total_tokens": 10}
        try:
            if wants.get("stream"):
                chunk = {"object": "chat.completion.chunk", **head}
                lines = [
                    {**chunk, "choices": [{"index": 0, "delta": {"role": "assistant", "content": text}, "finish_reason": None}]},
                    {**chunk, "choices": [{"index": 0, "delta": {}, "finish_reason": "stop"}], "usage": usage},
                ]
                body = "".join(f"data: {json.dumps(line)}\n\n" for line in lines) + "data: [DONE]\n\n"
                return self.say(body.encode(), "text/event-stream")
            self.say({"object": "chat.completion", **head, "usage": usage, "choices": [
                {"index": 0, "finish_reason": "stop", "message": {"role": "assistant", "content": text}}]})
        except (BrokenPipeError, ConnectionResetError):
            pass


ThreadingHTTPServer(("", 8000), Stub).serve_forever()
