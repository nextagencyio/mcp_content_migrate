# MCP Content Migrate

[![CI](https://github.com/nextagencyio/mcp_content_migrate/actions/workflows/ci.yml/badge.svg)](https://github.com/nextagencyio/mcp_content_migrate/actions/workflows/ci.yml)
[![Latest release](https://img.shields.io/github/v/release/nextagencyio/mcp_content_migrate)](https://github.com/nextagencyio/mcp_content_migrate/releases)
[![Drupal 10.3+ | 11](https://img.shields.io/badge/Drupal-10.3%2B%20%7C%2011-0678be?logo=drupal)](https://www.drupal.org)
[![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)](LICENSE.txt)

Migration-grade tools for AI agents in Drupal, so Claude (or any MCP client) can move content into
Drupal safely and repeatably.

**2.x works with [MCP Server](https://www.drupal.org/project/mcp_server) + OAuth (recommended).** The tools
are [Tool API](https://www.drupal.org/project/tool) plugins, so MCP Server exposes them through
[Tool Bridge](https://www.drupal.org/project/mcp_server_tool_bridge), and Drupal AI agents can use them too.
The legacy [MCP module](https://www.drupal.org/project/mcp), which is merging into MCP Server, is still
supported. All adapters call the same service, so they behave identically.

![Claude migrating WordPress posts into Drupal over MCP: the terminal on the left, the Drupal content list filling up on the right](docs/demo.gif)

*A live run: one prompt, 12 WordPress posts into Drupal with images, tags, authors and aliases, then a re-run
and a rollback to prove nothing duplicates.
[Watch the narrated 100-second video](https://assets.nextagency.site/demos/mcp-migrate/mcp-migrate-demo.mp4).*

The stock tools ([Tool Belt](https://www.drupal.org/project/tool_belt) on MCP Server, or the MCP module's
own plugins) are good at building a content model and creating entities. They fall short on migrating
content: they can't pull in images from a URL, can't tell whether a post was already imported, and can't
undo a run. This module adds the four tools that close that gap.

| Tool (MCP Server name / legacy name) | What it does |
| --- | --- |
| `tool_api__content_migrate_upsert_content` / `content-migrate_upsert_content` | Create **or update** one node keyed on its source-system ID. Re-running never duplicates. Takes plain JSON field values. |
| `tool_api__content_migrate_media_from_url` / `content-migrate_media_from_url` | Download an image and wrap it in an image media entity. Deduped by URL. |
| `tool_api__content_migrate_source_map` / `content-migrate_source_map` | List what has been migrated: source ID → node ID, title, alias. |
| `tool_api__content_migrate_rollback` / `content-migrate_rollback` | Delete the nodes a migration created (all, or specific source IDs), with their aliases. |

## Works on any Drupal site

Nothing is tied to a particular distribution or content model. Everything is read from the site at runtime:

- **Fields** come from the target content type. Values are converted by field type: text (string or
  `{value, format}`), datetime (any ISO date), link (URL), taxonomy reference (term **names**, created in the
  field's vocabulary if missing, or term IDs), media reference (media ID or `{url, alt}`), image
  (`{url, alt}`, saved to the field's own upload directory), user reference (ID, username or email).
- **Text format** is the `text_format` argument if you give one, else the field's first allowed format, else
  the MCP user's default format. An unknown format is rejected before anything is written.
- **Image media type** is detected: the first media type whose source is "image" (preferring one named
  `image`), restricted to the types a media field accepts. The source field name is read from the type.
- **Author** is a user ID, username or email (`author`). With `create_author: true` a missing author becomes
  a blocked user account. Default: the MCP user.
- **Adoption:** pass `source_id_field` (a field that stores the source ID) and existing content created by
  an earlier run or another tool is matched and updated instead of duplicated.
- Downloaded files are reused by URL, so re-runs don't pile up copies.

Tested on Drupal 11.4 (core `standard` recipe) and on a DrupalX distribution site with a custom content model.

## Requirements

- Drupal 10.3+ or 11 (the MCP Server + OAuth setup below needs Drupal 11.4.14+, like Agent Access)
- One of:
  - **MCP Server stack (recommended):** [`drupal/mcp_server`](https://www.drupal.org/project/mcp_server) 2.x,
    [`drupal/tool`](https://www.drupal.org/project/tool), [`drupal/mcp_server_tool_bridge`](https://www.drupal.org/project/mcp_server_tool_bridge)
    and, for OAuth, [`drupal/mcp_server_oauth`](https://www.drupal.org/project/mcp_server_oauth) with Simple OAuth.
    The [Agent Access](https://www.drupal.org/project/agent_access) recipe installs all of it.
  - **Legacy:** [`drupal/mcp`](https://www.drupal.org/project/mcp) 1.2+
- Media module only if you use media tools or media reference fields

All of the MCP Server stack is beta or alpha today and not covered by Drupal's security advisory policy.
Use a non-production site and a dedicated migration account.

## Install with MCP Server + OAuth (recommended)

1. Install Agent Access (it brings MCP Server, Tool Bridge, MCP Server OAuth, Simple OAuth and Tool API)
   and this module. Follow the [Agent Access README](https://git.drupalcode.org/project/agent_access) for the
   exact package list, then:

   ```bash
   composer config repositories.mcp_content_migrate vcs https://github.com/nextagencyio/mcp_content_migrate
   composer require nextagencyio/mcp_content_migrate:^2.0
   drush recipe ../recipes/agent_access
   drush en mcp_content_migrate
   ```

2. Finish the Agent Access steps: generate the OAuth keys, and check that
   `/.well-known/oauth-authorization-server` shows the right `registration_endpoint`.

3. Give the migration account's role these permissions: `access mcp server`, `grant simple_oauth codes`
   and **`use content migration tools`** (added by this module). Never grant them to `authenticated`.

Enabling the module also adds:

- an OAuth scope **`drupal:content:migrate`**, mapped to `use content migration tools`, and
- MCP tool configs that expose the four tools, each requiring the `drupal:mcp:connect` and
  `drupal:content:migrate` scopes.

(These are optional config, so they only install when Simple OAuth, MCP Server OAuth and Tool Bridge are
present.)

To let the agent build the content model too, enable Tool Belt's `tool_belt_entity` module and expose the
tools you want at `/admin/config/services/mcp-server/tools` (or ship `mcp_tool_config` entities).

## Install with the legacy MCP module

```bash
composer config repositories.mcp_content_migrate vcs https://github.com/nextagencyio/mcp_content_migrate
composer require drupal/mcp nextagencyio/mcp_content_migrate:^2.0
drush en mcp mcp_content_migrate
```

Then enable the **Content migration tools** plugin for the right roles at
`/admin/config/services/mcp` (or in `mcp.settings`, plugin id `content-migrate`).

Tip: if PHP notices or deprecations are printed on screen, they corrupt the JSON-RPC response. On a
migration environment set `drush cset system.logging error_level hide`.

## Use it with Claude Code

**MCP Server + OAuth:** create an OAuth client for Claude Code once, then add the site as a remote
server. Claude Code opens Drupal in your browser; you sign in with the migration account and approve the
scopes. No password or API key in any config file.

1. At `/admin/config/services/consumer/add` create a consumer (as in the Agent Access setup guide):
   client ID `claude-code`, redirect URI `http://localhost:8765/callback`, **Use PKCE** on, grant type
   *Authorization Code*, and the scopes you want to allow (include `drupal:content:migrate`).
2. Add the server with the same client ID and callback port, then sign in:

```bash
claude mcp add --transport http drupal https://example.com/mcp \
  --client-id claude-code --callback-port 8765
claude mcp login drupal   # or in Claude Code: /mcp -> drupal -> Authenticate
```

Why a manual client: Simple OAuth's dynamic client registration only accepts loopback IP redirect URIs
(`http://127.0.0.1:...`), and Claude Code registers with `http://localhost:...`, so automatic
registration is rejected today. Clients that register with a loopback IP can skip step 1.

**Legacy MCP module:**

```json
{
  "mcpServers": {
    "drupal": {
      "type": "http",
      "url": "https://example.ddev.site/mcp/post",
      "headers": { "Authorization": "Basic <base64 user:pass>" }
    }
  }
}
```

Then hand Claude the source data (a WordPress export, a CSV, a JSON API dump) and a short brief. A typical
run: Claude builds the content model with the stock MCP tools, then calls `upsert_content` once per item,
checks its work with a re-run and `source_map`, and rolls back anything that's wrong.

Example call:

```json
{
  "bundle": "article",
  "source_id": "22114",
  "source_id_field": "field_wp_id",
  "title": "WordPress 7.2 Release Candidate 3",
  "created": "2026-11-24T15:53:15",
  "alias": "/news/wordpress-7-2-release-candidate-3",
  "author": "editor@example.com",
  "create_author": true,
  "fields": {
    "body": { "value": "<p>Release Candidate 3 ...</p>", "summary": "RC3 is ready" },
    "field_tags": ["7.2", "development", "releases"],
    "field_image": { "url": "https://example.com/hero.png", "alt": "Release banner" }
  }
}
```

The result lists the node ID, whether it was `created` or `updated`, and any field it could not set (with
the reason). Nothing fails silently.

## Tests

Every push runs [CI](https://github.com/nextagencyio/mcp_content_migrate/actions/workflows/ci.yml): PHP lint on
8.3 and 8.4, Drupal coding standards (`phpcs` with Drupal + DrupalPractice), and an **end-to-end run over MCP**
on fresh sites for **both** stacks: the legacy MCP module (Drupal 10.3 and 11, Basic auth) and MCP Server +
OAuth via Agent Access (Drupal 11.4, a non-admin user, a real OAuth flow). The end-to-end jobs:

1. build a clean site with the stack and this module (`tests/ci-site.sh`, `STACK=legacy|mcp_server`); the
   MCP Server site sits behind a local TLS proxy because OAuth requires HTTPS,
2. (MCP Server) get an OAuth token the way an MCP client does: discovery, dynamic client registration,
   PKCE, sign-in and consent (`tests/oauth_token.py`),
3. import the fixture posts, re-run them, roll one back and re-import it, all through the MCP endpoint
   (`tests/smoke.py`),
4. check the database (`tests/verify.php`): no duplicates, images attached and downloaded once, tags like
   `7.2` kept as names, original dates, aliases, and missing authors created as blocked users.

Run the same thing against your own site:

```bash
# MCP Server + OAuth
TOKEN=$(python3 tests/oauth_token.py https://example.ddev.site migrator 'password')
python3 tests/smoke.py https://example.ddev.site/mcp "bearer:$TOKEN" tests/fixtures/posts.json \
  --prefix=tool_api__content_migrate --tags=field_tags --image=field_image --author-create
# Legacy MCP module
python3 tests/smoke.py https://example.ddev.site/mcp/post admin:pass tests/fixtures/posts.json \
  --tags=field_tags --image=field_image --author-create
drush php:script tests/verify.php   # only against the fixture posts
```

Or build a throwaway site locally the way CI does (PHP 8.3+, composer, a database URL):

```bash
DB_URL=mysql://root:root@127.0.0.1:3306/drupal tests/ci-site.sh '^11' /tmp/site 8888
# MCP Server + OAuth (needs caddy on PATH; serves https://127.0.0.1:8443)
STACK=mcp_server DB_URL=mysql://root:root@127.0.0.1:3306/drupal tests/ci-site.sh '^11.4.14' /tmp/site 8888
```

## Security

The MCP endpoint is write access to your content. Use a dedicated migration account with only the
permissions the migration needs. With MCP Server, prefer OAuth: the agent acts as that account, Drupal's
permissions apply, the four tools also require the `drupal:content:migrate` scope, and you can revoke
the token. Turn the tools off (or remove the permission) after cutover.

## State and uninstall

Mappings live in the key/value collections `mcp_content_migrate.map` (nodes), `.media` and `.files`.
Uninstalling the module clears them; migrated content stays.

## Limits

- Nodes only (no taxonomy-term or user migrations as first-class items yet).
- Inline images inside body HTML are left pointing at their original URLs.
- One item per call: fine for hundreds of items. For tens of thousands, let the agent write the mapping and
  run it through the core Migrate API.

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## License

GPL-2.0-or-later, like Drupal itself.
