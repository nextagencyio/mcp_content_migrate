# Changelog

All notable changes to this module. The format follows [Keep a Changelog](https://keepachangelog.com/),
and versions follow [Semantic Versioning](https://semver.org/).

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

[1.0.0]: https://github.com/nextagencyio/mcp_content_migrate/releases/tag/1.0.0
