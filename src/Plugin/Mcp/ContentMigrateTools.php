<?php

declare(strict_types=1);

namespace Drupal\mcp_content_migrate\Plugin\Mcp;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp\Attribute\Mcp;
use Drupal\mcp\Plugin\McpPluginBase;
use Drupal\mcp\ServerFeatures\Tool;
use Drupal\mcp_content_migrate\ContentMigrator;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Migration-grade content tools for the Drupal MCP server.
 *
 * Legacy adapter for the drupal/mcp module (1.x), which is merging into MCP
 * Server. New sites should use MCP Server + Tool Bridge, which exposes the
 * Tool API plugins in src/Plugin/tool/Tool. Both call the same service,
 * \Drupal\mcp_content_migrate\ContentMigrator.
 */
#[Mcp(
  id: 'content-migrate',
  name: new TranslatableMarkup('Content migration tools'),
  description: new TranslatableMarkup('Idempotent content upsert, media from URL, source map and rollback.'),
)]
class ContentMigrateTools extends McpPluginBase implements ContainerFactoryPluginInterface {

  /**
   * The shared migration service.
   *
   * @var \Drupal\mcp_content_migrate\ContentMigrator
   */
  protected ContentMigrator $migrator;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->migrator = $container->get('mcp_content_migrate.migrator');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function getTools(): array {
    $author = [
      'type' => ['integer', 'string'],
      'description' => 'Author as a user ID, username or email. Defaults to the MCP user.',
    ];
    return [
      new Tool(
        name: 'upsert_content',
        description: 'Create OR update one node keyed on its source-system ID (re-running never duplicates). '
        . 'Field values are plain JSON: text fields take a string (or {value, format}); date fields an ISO date; link fields a URL; '
        . 'taxonomy reference fields take term NAMES as strings (missing terms are created in the field\'s target vocabulary) or term IDs as JSON integers; '
        . 'media reference fields take a media ID or {url, alt} (downloaded into an image media entity, deduped by URL); '
        . 'image fields take {url, alt}. '
        . 'Returns the nid, whether it was created or updated, and any field it could not set.',
        inputSchema: [
          'type' => 'object',
          'properties' => [
            'bundle' => ['type' => 'string', 'description' => 'Content type machine name, e.g. article'],
            'source_id' => [
              'type' => 'string',
              'description' => 'Stable ID in the source system (e.g. WordPress post ID)',
            ],
            'source_id_field' => [
              'type' => 'string',
              'description' => 'Optional field that also stores the source ID (e.g. field_source_id)',
            ],
            'title' => ['type' => 'string'],
            'status' => ['type' => 'boolean', 'default' => TRUE],
            'created' => ['type' => 'string', 'description' => 'Original publish date, ISO 8601'],
            'alias' => ['type' => 'string', 'description' => 'URL alias, e.g. /news/my-post'],
            'author' => $author,
            'create_author' => [
              'type' => 'boolean',
              'description' => 'If the author is not found, create a blocked user for it (needs a username or email)',
              'default' => FALSE,
            ],
            'text_format' => [
              'type' => 'string',
              'description' => 'Text format for text fields given as plain strings. '
                . 'Default: the field\'s first allowed format, else the MCP user\'s default format',
            ],
            'fields' => ['type' => 'object', 'description' => 'Map of field_name => value (see tool description)'],
          ],
          'required' => ['bundle', 'source_id', 'title'],
        ],
      ),
      new Tool(
        name: 'media_from_url',
        description: 'Download an image from a URL into public://imported/ and create (or reuse) an image media entity. '
        . 'The media type is detected (the first media type whose source is "image") unless media_type is given. Deduped by URL. Returns the media ID.',
        inputSchema: [
          'type' => 'object',
          'properties' => [
            'url' => ['type' => 'string'],
            'alt' => ['type' => 'string'],
            'name' => ['type' => 'string', 'description' => 'Optional media name'],
            'media_type' => ['type' => 'string', 'description' => 'Optional media type machine name'],
            'author' => $author,
          ],
          'required' => ['url', 'alt'],
        ],
      ),
      new Tool(
        name: 'source_map',
        description: 'List what has been migrated: source ID => nid, title, alias. Optionally filter by bundle.',
        inputSchema: [
          'type' => 'object',
          'properties' => ['bundle' => ['type' => 'string']],
        ],
      ),
      new Tool(
        name: 'rollback',
        description: 'Delete nodes this migration created (all, or only the given source IDs) for a bundle, and their aliases. Media is kept.',
        inputSchema: [
          'type' => 'object',
          'properties' => [
            'bundle' => ['type' => 'string'],
            'source_ids' => ['type' => 'array', 'items' => ['type' => 'string']],
          ],
          'required' => ['bundle'],
        ],
      ),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function executeTool(string $toolId, mixed $arguments): array {
    $args = is_array($arguments) ? $arguments : (array) json_decode(json_encode($arguments), TRUE);
    $m = $this->migrator;
    try {
      $result = match ($toolId) {
        'upsert_content', md5('upsert_content') => $m->upsert($args),
        'media_from_url', md5('media_from_url') => $m->mediaFromUrl($args['url'], $args['alt'] ?? '', $args['name'] ?? NULL, $args['media_type'] ?? NULL, $m->resolveAuthor($args['author'] ?? NULL)),
        'source_map', md5('source_map') => $m->sourceMap($args['bundle'] ?? NULL),
        'rollback', md5('rollback') => $m->rollback($args['bundle'], $args['source_ids'] ?? NULL),
        default => throw new \InvalidArgumentException("Unknown tool $toolId"),
      };
    }
    catch (\Throwable $e) {
      $result = ['error' => $e->getMessage()];
    }
    return [['type' => 'text', 'text' => json_encode($result, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)]];
  }

}
