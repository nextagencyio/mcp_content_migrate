#!/usr/bin/env python3
"""Minimal MCP-over-HTTP client for smoke tests.

  mcpcall.py <url> <auth> <tool|--list> [json-args]

<auth> is "user:pass" (Basic, legacy drupal/mcp) or "bearer:<token>" (OAuth, MCP Server).
Handles the Mcp-Session-Id handshake and SSE-framed responses. Prints the tool's result as JSON:
structuredContent (unwrapped from {"result": ...}) when the server sends it, else the first text block.
"""
import base64, json, ssl, sys, urllib.request

url, auth, tool = sys.argv[1], sys.argv[2], sys.argv[3]
args = json.loads(sys.argv[4]) if len(sys.argv) > 4 else {}
H = {"Content-Type": "application/json", "Accept": "application/json, text/event-stream", "User-Agent": "mcp-smoke/1"}
H["Authorization"] = ("Bearer " + auth[7:]) if auth.startswith("bearer:") else ("Basic " + base64.b64encode(auth.encode()).decode())
CTX = ssl.create_default_context()
CTX.check_hostname, CTX.verify_mode = False, ssl.CERT_NONE


def post(payload):
    req = urllib.request.Request(url, json.dumps(payload).encode(), H)
    resp = urllib.request.urlopen(req, timeout=120, context=CTX)
    sid = resp.headers.get("Mcp-Session-Id")
    if sid:
        H["Mcp-Session-Id"] = sid
    body = resp.read().decode()
    if not body.strip():
        return None
    if body.lstrip().startswith("{"):
        return json.loads(body)
    for line in body.splitlines():  # SSE
        if line.startswith("data:") and line[5:].strip():
            return json.loads(line[5:])
    return None


post({"jsonrpc": "2.0", "id": 1, "method": "initialize",
      "params": {"protocolVersion": "2025-06-18", "capabilities": {}, "clientInfo": {"name": "smoke", "version": "1"}}})
post({"jsonrpc": "2.0", "method": "notifications/initialized"})
if tool == "--list":
    for t in post({"jsonrpc": "2.0", "id": 2, "method": "tools/list", "params": {}})["result"]["tools"]:
        print(t["name"])
    sys.exit()
r = post({"jsonrpc": "2.0", "id": 2, "method": "tools/call", "params": {"name": tool, "arguments": args}})
if "error" in r:
    print(json.dumps(r["error"]))
    sys.exit(1)
res = r["result"]
if res.get("isError"):
    print(json.dumps({"error": " ".join(c.get("text", "") for c in res.get("content", []))}))
    sys.exit(0)
sc = res.get("structuredContent")
if isinstance(sc, dict):
    print(json.dumps(sc.get("result", sc)))
else:
    print(res["content"][0]["text"])
