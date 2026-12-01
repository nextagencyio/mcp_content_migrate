#!/usr/bin/env python3
"""Minimal MCP-over-HTTP client for smoke tests: mcpcall.py <url> <user:pass> <tool|--list> [json-args]"""
import base64, json, sys, urllib.request
url, cred, tool = sys.argv[1], sys.argv[2], sys.argv[3]
args = json.loads(sys.argv[4]) if len(sys.argv) > 4 else {}
H = {"Content-Type": "application/json", "Accept": "application/json",
     "User-Agent": "mcp-smoke/1", "Authorization": "Basic " + base64.b64encode(cred.encode()).decode()}
def rpc(method, params, i=1):
    req = urllib.request.Request(url, json.dumps({"jsonrpc": "2.0", "id": i, "method": method, "params": params}).encode(), H)
    body = urllib.request.urlopen(req, timeout=120).read().decode()
    return json.loads(body)
rpc("initialize", {"protocolVersion": "2025-03-26", "capabilities": {}, "clientInfo": {"name": "smoke", "version": "1"}})
if tool == "--list":
    for t in rpc("tools/list", {}, 2)["result"]["tools"]:
        print(t["name"])
else:
    r = rpc("tools/call", {"name": tool, "arguments": args}, 2)
    if "error" in r: print(json.dumps(r["error"])); sys.exit(1)
    print(r["result"]["content"][0]["text"])
