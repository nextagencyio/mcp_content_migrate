#!/usr/bin/env python3
"""Get an OAuth access token for a Drupal MCP Server site, headless, the way an MCP client would.

  oauth_token.py <site-url> <username> <password> [--scope="drupal:mcp:connect drupal:content:migrate"]

Runs the MCP authorization flow end to end: protected-resource metadata -> authorization-server
metadata -> dynamic client registration -> PKCE authorize (signs in with the Drupal login form and
approves the consent form) -> code exchange. Prints the access token on stdout.

For tests and CI only: it signs in with a username and password, which a real MCP client never does.
"""
import base64, hashlib, html, http.cookiejar, json, re, secrets, ssl, sys, urllib.parse, urllib.request

site = sys.argv[1].rstrip("/")
user, password = sys.argv[2], sys.argv[3]
opt = dict(a[2:].split("=", 1) for a in sys.argv[4:] if a.startswith("--") and "=" in a)
scope = opt.get("scope", "drupal:mcp:connect drupal:content:migrate")
REDIRECT = "http://127.0.0.1:8976/callback"

ctx = ssl.create_default_context()
if opt.get("insecure", "1") == "1":  # local ddev certificates
    ctx.check_hostname, ctx.verify_mode = False, ssl.CERT_NONE


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k):
        return None


jar = http.cookiejar.CookieJar()
op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar), urllib.request.HTTPSHandler(context=ctx), NoRedirect)


def req(url, data=None, headers=None, method=None):
    if isinstance(data, dict):
        data = urllib.parse.urlencode(data).encode()
    r = urllib.request.Request(url, data, headers or {}, method=method)
    try:
        resp = op.open(r, timeout=60)
    except urllib.error.HTTPError as e:
        resp = e
    return resp.status, resp.headers, resp.read().decode("utf-8", "replace")


def follow(url, data=None):
    """GET/POST and follow same-site redirects; stop at the client callback."""
    for _ in range(10):
        st, h, body = req(url, data)
        data = None
        loc = h.get("Location")
        if st in (301, 302, 303, 307) and loc:
            url = urllib.parse.urljoin(url, loc)
            if url.startswith(REDIRECT):
                return url, None
            continue
        return url, body
    sys.exit("too many redirects")


def form(body, action_hint):
    """Return (action, fields) of the first form whose action contains action_hint."""
    for m in re.finditer(r"<form[^>]*action=\"([^\"]*)\"[^>]*>(.*?)</form>", body, re.S):
        action, inner = html.unescape(m.group(1)), m.group(2)
        if action_hint not in action:
            continue
        fields = {}
        for i in re.finditer(r"<input[^>]*>", inner):
            tag = i.group(0)
            name = re.search(r'name="([^"]+)"', tag)
            if not name or re.search(r'type="(submit|checkbox)"', tag):
                continue
            val = re.search(r'value="([^"]*)"', tag)
            fields[html.unescape(name.group(1))] = html.unescape(val.group(1)) if val else ""
        subs = [(html.unescape(re.search(r'name="([^"]+)"', t).group(1)), html.unescape(re.search(r'value="([^"]*)"', t).group(1)))
                for t in re.findall(r'<input[^>]*type="submit"[^>]*>', inner) if 'name="' in t]
        return action, fields, subs
    return None


# 1. discovery
st, h, body = req(f"{site}/mcp", b"{}", {"content-type": "application/json"}, "POST")
meta_url = re.search(r'resource_metadata="([^"]+)"', h.get("WWW-Authenticate", "")).group(1)
prm = json.loads(req(meta_url)[2])
asm = json.loads(req(prm["authorization_servers"][0].rstrip("/") + "/.well-known/oauth-authorization-server")[2])

# 2. dynamic client registration
reg = json.loads(req(asm["registration_endpoint"], json.dumps({
    "client_name": "mcp_content_migrate test", "redirect_uris": [REDIRECT],
    "grant_types": ["authorization_code", "refresh_token"], "response_types": ["code"],
    "token_endpoint_auth_method": "none"}).encode(), {"content-type": "application/json"}, "POST")[2])
cid = reg["client_id"]

# 3. PKCE authorize: sign in, then approve
verifier = secrets.token_urlsafe(48)
challenge = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).rstrip(b"=").decode()
auth = asm["authorization_endpoint"] + "?" + urllib.parse.urlencode({
    "response_type": "code", "client_id": cid, "redirect_uri": REDIRECT, "scope": scope, "state": "s1",
    "code_challenge": challenge, "code_challenge_method": "S256", "resource": prm["resource"]})
url, body = follow(auth)
if body and "user/login" in url:
    action, fields, _ = form(body, "/user/login")
    fields.update({"name": user, "pass": password, "op": "Log in"})
    url, body = follow(urllib.parse.urljoin(url, action), fields)
if body is not None:
    f = form(body, "/oauth/authorize")
    if not f:
        sys.exit("no consent form found at " + url)
    action, fields, subs = f
    grant = next((s for s in subs if re.search(r"grant|allow|approve|authorize", s[1], re.I)), subs[0] if subs else ("op", "Grant"))
    fields[grant[0]] = grant[1]
    url, body = follow(urllib.parse.urljoin(url, action or url), fields)
if body is not None or not url.startswith(REDIRECT):
    sys.exit("authorization did not redirect back with a code: " + url)
q = dict(urllib.parse.parse_qsl(urllib.parse.urlparse(url).query))
if "code" not in q:
    sys.exit("authorization failed: " + json.dumps(q))

# 4. code exchange
tok = json.loads(req(asm["token_endpoint"], {
    "grant_type": "authorization_code", "code": q["code"], "redirect_uri": REDIRECT, "client_id": cid,
    "code_verifier": verifier, "resource": prm["resource"]}, {"accept": "application/json"}, "POST")[2])
if "access_token" not in tok:
    sys.exit("token exchange failed: " + json.dumps(tok)[:300])
print(tok["access_token"])
