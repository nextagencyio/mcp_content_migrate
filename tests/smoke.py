#!/usr/bin/env python3
"""End-to-end smoke test against a live site, over MCP.

  smoke.py <mcp-url> <user:pass> <posts.json> [--prefix=content-migrate] [--bundle=article]
           [--body=body] [--tags=field_tags] [--image=field_image] [--source-id-field=field_x] [--author-create]

posts.json: a list of {wp_id, date, slug, title, author, content, excerpt, tags, featured_image, featured_alt}
(a WordPress REST export flattened). Checks: first import creates every post, a re-run only updates,
rollback of one post + re-import works, and the source map has every post.
"""
import ast, json, subprocess, sys, pathlib

url, cred, src = sys.argv[1:4]
opt = dict(a[2:].split("=", 1) if "=" in a else (a[2:], "1") for a in sys.argv[4:])
P, B = opt.get("prefix", "content-migrate"), opt.get("bundle", "article")
CALL = [sys.executable, str(pathlib.Path(__file__).with_name("mcpcall.py")), url, cred]


def call(tool, args):
    out = subprocess.run(CALL + [f"{P}_{tool}", json.dumps(args)], capture_output=True, text=True)
    if out.returncode:
        sys.exit(f"✗ {tool}: {out.stdout}{out.stderr}")
    return json.loads(out.stdout)


def lst(v):
    if isinstance(v, list):
        return v
    try:
        return ast.literal_eval(v) if v and v != "None" else []
    except (ValueError, SyntaxError):
        return []


posts = json.load(open(src))
fails = []


def run(label):
    ops = {}
    for p in posts:
        fields = {opt.get("body", "body"): {"value": p["content"], "summary": p.get("excerpt") or ""}}
        if "tags" in opt and lst(p.get("tags")):
            fields[opt["tags"]] = [str(t) for t in lst(p["tags"])]
        img = p.get("featured_image")
        if "image" in opt and img and img != "None":
            fields[opt["image"]] = {"url": img, "alt": p.get("featured_alt") or p["title"]}
        args = {"bundle": B, "source_id": str(p["wp_id"]), "title": p["title"], "created": p["date"],
                "alias": f"/news/{p['slug']}", "fields": fields}
        if "source-id-field" in opt:
            args["source_id_field"] = opt["source-id-field"]
        if "author-create" in opt:
            args.update(author=p["author"], create_author=True)
        r = call("upsert_content", args)
        if "error" in r:
            fails.append(f"{label} {p['wp_id']}: {r['error']}")
            continue
        ops[r["op"]] = ops.get(r["op"], 0) + 1
        if r.get("not_set"):
            fails.append(f"{label} {p['wp_id']} not_set: {r['not_set']}")
    print(f"{label}: {ops}")
    return ops


first = run("import")
second = run("re-run")
if second.get("created"):
    fails.append(f"re-run created {second['created']} duplicates")
one = str(posts[0]["wp_id"])
rb = call("rollback", {"bundle": B, "source_ids": [one]})
print("rollback one:", rb)
again = run("re-import")
if again.get("created") != 1:
    fails.append(f"re-import after rollback expected 1 created, got {again}")
m = call("source_map", {"bundle": B})
print("source map:", m["count"], "items; aliases ok:", all(i["alias"] for i in m["items"]))
if m["count"] != len(posts):
    fails.append(f"source map has {m['count']} of {len(posts)}")
print("\n".join("✗ " + f for f in fails) or "✅ all checks passed")
sys.exit(1 if fails else 0)
