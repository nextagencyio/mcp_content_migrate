# MCP Content Migrate

[![CI](https://github.com/nextagencyio/mcp_content_migrate/actions/workflows/ci.yml/badge.svg)](https://github.com/nextagencyio/mcp_content_migrate/actions/workflows/ci.yml)
[![Latest release](https://img.shields.io/github/v/release/nextagencyio/mcp_content_migrate)](https://github.com/nextagencyio/mcp_content_migrate/releases)
[![Drupal 10.3+ | 11](https://img.shields.io/badge/Drupal-10.3%2B%20%7C%2011-0678be?logo=drupal)](https://www.drupal.org)
[![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)](LICENSE.txt)

Migration-grade tools for the [Drupal MCP server](https://www.drupal.org/project/mcp), so an AI agent
(Claude, or any MCP client) can move content into Drupal safely and repeatably.

![Claude migrating WordPress posts into Drupal over MCP: the terminal on the left, the Drupal content list filling up on the right](docs/demo.gif)

*A live run: one prompt, 12 WordPress posts into Drupal with images, tags, authors and aliases, then a re-run
and a rollback to prove nothing duplicates.
[Watch the narrated 100-second video](https://assets.nextagency.site/demos/mcp-migrate/mcp-migrate-demo.mp4).*

The stock MCP plugins are good at building a content model: content types, fields, vocabularies and
display settings. They fall short on the content itself. They can't pull in images, can't tell whether a
post was already imported, and can't undo a run. This module adds the four tools that close that gap.

| Tool | What it does |
| --- | --- |
| `content-migrate_upsert_content` | Create **or update** one node keyed on its source-system ID. Re-running never duplicates. Takes plain JSON field values. |
| `content-migrate_media_from_url` | Download an image and wrap it in an image media entity. Deduped by URL. |
| `content-migrate_source_map` | List what has been migrated: source ID → node ID, title, alias. |
| `content-migrate_rollback` | Delete the nodes a migration created (all, or specific source IDs), with their aliases. |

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

- Drupal 10.3+ or 11
- [`drupal/mcp`](https://www.drupal.org/project/mcp) 1.2+
- Media module only if you use media tools or media reference fields

## Install

```bash
composer config repositories.mcp_content_migrate vcs https://github.com/nextagencyio/mcp_content_migrate
composer require nextagencyio/mcp_content_migrate:^1.0
drush en mcp_content_migrate
```

Then enable the **Content migration tools** plugin for the right roles at
`/admin/config/services/mcp` (or in `mcp.settings`, plugin id `content-migrate`).

Tip: if PHP notices or deprecations are printed on screen, they corrupt the JSON-RPC response. On a
migration environment set `drush cset system.logging error_level hide`.

## Use it with Claude Code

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
on fresh Drupal 10.3 and 11 sites. The end-to-end job:

1. builds a clean site with `drupal/mcp` and this module (`tests/ci-site.sh`),
2. imports the fixture posts, re-runs them, rolls one back and re-imports it, all through the MCP endpoint
   (`tests/smoke.py`),
3. checks the database (`tests/verify.php`): no duplicates, images attached and downloaded once, tags like
   `7.2` kept as names, original dates, aliases, and missing authors created as blocked users.

Run the same thing against your own site:

```bash
python3 tests/smoke.py https://example.ddev.site/mcp/post admin:pass tests/fixtures/posts.json \
  --tags=field_tags --image=field_image --author-create
drush php:script tests/verify.php   # only against the fixture posts
```

Or build a throwaway site locally the way CI does (PHP 8.3+, composer, a database URL):

```bash
DB_URL=mysql://root:root@127.0.0.1:3306/drupal tests/ci-site.sh '^11' /tmp/site 8888
```

## Security

The MCP endpoint is write access to your content. Use a dedicated migration user with only the permissions
the migration needs, prefer token auth, and turn the plugin off after cutover.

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
