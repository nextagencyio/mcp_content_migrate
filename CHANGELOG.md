# Changelog

All notable changes to this module. The format follows [Keep a Changelog](https://keepachangelog.com/),
and versions follow [Semantic Versioning](https://semver.org/).

## [2.0.0] - 2026-12-02

### Added
- **MCP Server support.** The four tools are now [Tool API](https://www.drupal.org/project/tool) plugins
  (`mcp_content_migrate:upsert_content`, `:media_from_url`, `:source_map`, `:rollback`), so MCP Server exposes
  them through Tool Bridge and Drupal AI agents can use them too.
- OAuth scope `drupal:content:migrate` and MCP tool configs requiring it (optional config; installs with
  Simple OAuth, MCP Server OAuth and Tool Bridge, e.g. via the Agent Access recipe).
- Permission `use content migration tools`, checked by every Tool API tool.
- `tests/oauth_token.py`: headless MCP OAuth flow (discovery, dynamic client registration, PKCE, consent).
- CI job: Agent Access + MCP Server + OAuth on Drupal 11.4, as a non-admin user, behind a TLS proxy.

### Changed
- All logic moved into the `mcp_content_migrate.migrator` service; the legacy drupal/mcp plugin is a thin
  adapter over it.
- `drupal/mcp` is no longer a hard dependency (module or Composer). Install it yourself for the legacy path.
- `tests/mcpcall.py` speaks Bearer auth, MCP sessions and SSE.

### Fixed
- Non-admin accounts got false "cannot be referenced" warnings for a blocked placeholder author and for
  images the tool had just imported (core only allows referencing a file after it has a usage). The values
  were always saved; the warnings are gone.

## [1.0.0] - 2026-12-01

### Added
- `content-migrate_upsert_content`: create or update one node keyed on its source-system ID. Re-runs never
  duplicate. Converts plain JSON values by field type (text, datetime, link, taxonomy by name, media, image,
  user reference) and reports any field it could not set.
- `content-migrate_media_from_url`: download an image into an image media entity, deduped by URL.
- `content-migrate_source_map`: list migrated items (source ID, node ID, title, alias).
- `content-migrate_rollback`: delete the nodes a migration created, with their aliases.
- Adoption of existing content through `source_id_field`.
- Author by user ID, username or email, with optional creation of blocked placeholder accounts.
- Downloaded files reused by URL across re-runs.
- CI: PHP lint, Drupal coding standards, and an end-to-end MCP run on fresh Drupal 10.3 and 11 sites.

[2.0.0]: https://github.com/nextagencyio/mcp_content_migrate/releases/tag/2.0.0
[1.0.0]: https://github.com/nextagencyio/mcp_content_migrate/releases/tag/1.0.0
