"""Isolated HTTPS contract fixture. Does not connect to real providers."""
import json
import ssl
from http.server import BaseHTTPRequestHandler, HTTPServer


class Fixture(BaseHTTPRequestHandler):
    def do_POST(self):
        body = json.loads(self.rfile.read(int(self.headers["Content-Length"])))
        action = body.get("action")
        answer = {"ok": True}
        if self.path == "/payment" and action == "start":
            answer["redirect"] = "https://stub/checkout"
        elif self.path == "/payment" and action == "verify":
            answer.update(body, status="paid", receipt="local-receipt")
        elif self.path == "/catalog" and action == "catalog":
            quote = next(item for item in body["products"] if item["sku"] == "quote-only")
            assert quote["retail_price"] is None and quote["active"] is False and quote["available"] == 0
            answer["orders"] = [{"id": "local-order", "items": [{"sku": "test-item", "qty": 1}]}]
            answer["prices"] = [{"sku": "test-item", "price": 1100}]
        elif self.path == "/ai" and action in ("draft", "analysis"):
            answer["text"] = "Fixture suggestion"
        elif self.path == "/post" and action == "shipment":
            answer["tracking"] = "LOCAL-TRACKING"
        else:
            answer["ok"] = False
        data = json.dumps(answer).encode()
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)


server = HTTPServer(("0.0.0.0", 8443), Fixture)
context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
context.load_cert_chain("/fixture/public.pem", "/fixture/private.pem")
server.socket = context.wrap_socket(server.socket, server_side=True)
server.serve_forever()
