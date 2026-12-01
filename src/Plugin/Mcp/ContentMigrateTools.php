<?php

declare(strict_types=1);

namespace Drupal\mcp_content_migrate\Plugin\Mcp;

use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\file\FileInterface;
use Drupal\mcp\Attribute\Mcp;
use Drupal\mcp\Plugin\McpPluginBase;
use Drupal\mcp\ServerFeatures\Tool;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Migration-grade content tools for the Drupal MCP server.
 *
 * The stock MCP plugins can build a content model and create nodes, but a
 * real migration also needs re-runnable upserts keyed on the source ID,
 * files and media pulled from a URL, a source ID to Drupal ID map, and a
 * rollback. Those four tools live here.
 *
 * Nothing is tied to a particular site: fields are read from the target
 * content type at runtime, text formats come from the field settings or the
 * current user's default format, and the image media type and its source
 * field are discovered from the media configuration.
 *
 * Every write is tracked in the key_value collections
 * "mcp_content_migrate.map" (nodes), "mcp_content_migrate.media" (media)
 * and "mcp_content_migrate.files" (downloaded files), keyed on source ID/URL.
 */
#[Mcp(
  id: 'content-migrate',
  name: new TranslatableMarkup('Content migration tools'),
  description: new TranslatableMarkup('Idempotent content upsert, media from URL, source map and rollback.'),
)]
class ContentMigrateTools extends McpPluginBase implements ContainerFactoryPluginInterface {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The entity field manager.
   *
   * @var \Drupal\Core\Entity\EntityFieldManagerInterface
   */
  protected $fieldManager;

  /**
   * The key/value factory.
   *
   * @var \Drupal\Core\KeyValueStore\KeyValueFactoryInterface
   */
  protected $keyValue;

  /**
   * The file system.
   *
   * @var \Drupal\Core\File\FileSystemInterface
   */
  protected $fileSystem;

  /**
   * The file repository.
   *
   * @var \Drupal\file\FileRepositoryInterface
   */
  protected $fileRepository;

  /**
   * The HTTP client.
   *
   * @var \GuzzleHttp\ClientInterface
   */
  protected $httpClient;

  /**
   * The current user.
   *
   * @var \Drupal\Core\Session\AccountProxyInterface
   */
  protected $account;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->fieldManager = $container->get('entity_field.manager');
    $instance->keyValue = $container->get('keyvalue');
    $instance->fileSystem = $container->get('file_system');
    $instance->fileRepository = $container->get('file.repository');
    $instance->httpClient = $container->get('http_client');
    $instance->account = $container->get('current_user');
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
    try {
      $result = match ($toolId) {
        'upsert_content', md5('upsert_content') => $this->upsert($args),
        'media_from_url', md5('media_from_url') => $this->mediaFromUrl($args['url'], $args['alt'] ?? '', $args['name'] ?? NULL, $args['media_type'] ?? NULL, $this->resolveAuthor($args['author'] ?? NULL)),
        'source_map', md5('source_map') => $this->sourceMap($args['bundle'] ?? NULL),
        'rollback', md5('rollback') => $this->rollback($args['bundle'], $args['source_ids'] ?? NULL),
        default => throw new \InvalidArgumentException("Unknown tool $toolId"),
      };
    }
    catch (\Throwable $e) {
      $result = ['error' => $e->getMessage()];
    }
    return [['type' => 'text', 'text' => json_encode($result, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)]];
  }

  /**
   * Upserts one node.
   */
  protected function upsert(array $a): array {
    $bundle = $a['bundle'];
    if (!$this->entityTypeManager->getStorage('node_type')->load($bundle)) {
      throw new \InvalidArgumentException("Content type '$bundle' does not exist.");
    }
    if (!empty($a['text_format']) && !isset(filter_formats($this->account->getAccount())[$a['text_format']])) {
      throw new \InvalidArgumentException("Text format '{$a['text_format']}' does not exist or is not available to the MCP user. Available: " . implode(', ', array_keys(filter_formats($this->account->getAccount()))));
    }
    $uid = $this->resolveAuthor($a['author'] ?? NULL, !empty($a['create_author']));
    $map = $this->keyValue->get('mcp_content_migrate.map');
    $key = "node:$bundle:" . $a['source_id'];
    $storage = $this->entityTypeManager->getStorage('node');
    $node = ($nid = $map->get($key)) ? $storage->load($nid) : NULL;
    // Adopt content an earlier (non-tool) run already created, matched on the
    // source-ID field, so switching to this tool never duplicates.
    if (!$node && !empty($a['source_id_field'])) {
      $ids = $storage->getQuery()->accessCheck(FALSE)
        ->condition('type', $bundle)
        ->condition($a['source_id_field'], (string) $a['source_id'])
        ->range(0, 1)->execute();
      $node = $ids ? $storage->load(reset($ids)) : NULL;
    }
    $op = $node ? 'updated' : 'created';
    if (!$node) {
      $node = $storage->create(['type' => $bundle]);
    }
    $node->setOwnerId($uid);
    $node->setTitle($a['title']);
    $node->setPublished((bool) ($a['status'] ?? TRUE));
    if (!empty($a['created']) && ($ts = strtotime($a['created']))) {
      $node->setCreatedTime($ts);
      if ($node->isNew()) {
        $node->setChangedTime($ts);
      }
    }
    if (!empty($a['alias']) && $node->hasField('path')) {
      $node->set('path', ['alias' => '/' . ltrim($a['alias'], '/'), 'pathauto' => 0]);
    }
    $skipped = [];
    $defs = $this->fieldManager->getFieldDefinitions('node', $bundle);
    $fields = $a['fields'] ?? [];
    if (!empty($a['source_id_field'])) {
      $fields[$a['source_id_field']] = (string) $a['source_id'];
    }
    $ctx = ['format' => $a['text_format'] ?? NULL, 'uid' => $uid];
    foreach ($fields as $name => $value) {
      if (!isset($defs[$name])) {
        $skipped[$name] = 'no such field on ' . $bundle;
        continue;
      }
      try {
        $node->set($name, $this->convert($defs[$name], $value, $ctx));
      }
      catch (\Throwable $e) {
        $skipped[$name] = $e->getMessage();
      }
    }
    foreach ($node->validate() as $v) {
      $skipped[$v->getPropertyPath() ?: 'entity'] = (string) $v->getMessage();
    }
    $node->save();
    $map->set($key, $node->id());
    if (!empty($a['alias'])) {
      $this->purgeAliases((int) $node->id(), '/' . ltrim($a['alias'], '/'));
    }
    return [
      'op' => $op,
      'nid' => (int) $node->id(),
      'uid' => (int) $node->getOwnerId(),
      'alias' => $node->hasField('path') ? $node->path->alias : NULL,
      'not_set' => $skipped ?: NULL,
    ];
  }

  /**
   * Converts a plain JSON value into a Drupal field value.
   */
  protected function convert(FieldDefinitionInterface $def, mixed $value, array $ctx): mixed {
    $type = $def->getType();
    $target = $def->getSetting('target_type');
    $multi = $def->getFieldStorageDefinition()->getCardinality() !== 1;
    $list = is_array($value) && array_is_list($value) ? $value : [$value];
    $out = [];
    foreach ($list as $v) {
      $out[] = match (TRUE) {
        in_array($type, ['text', 'text_long', 'text_with_summary']) =>
          (is_array($v) ? $v : ['value' => (string) $v]) + ['format' => $this->textFormat($def, $ctx['format'])],
        $type === 'datetime' => ['value' => $this->isoDate((string) $v, $def->getSetting('datetime_type'))],
        $type === 'link' => is_array($v) ? $v : ['uri' => (string) $v],
        $type === 'entity_reference' && $target === 'taxonomy_term' => ['target_id' => $this->termId($def, $v)],
        $type === 'entity_reference' && $target === 'media' =>
          ['target_id' => is_array($v) ? $this->mediaFromUrl($v['url'], $v['alt'] ?? '', $v['name'] ?? NULL, $this->mediaTypeForField($def), $ctx['uid'])['mid'] : (int) $v],
        $type === 'entity_reference' && $target === 'user' => ['target_id' => $this->resolveAuthor($v)],
        $type === 'image' && is_array($v) => $this->imageItem($v, $def),
        default => $v,
      };
    }
    return $multi ? $out : ($out[0] ?? NULL);
  }

  /**
   * Picks the text format: explicit > field's allowed formats > user default.
   */
  protected function textFormat(FieldDefinitionInterface $def, ?string $requested): string {
    $formats = filter_formats($this->account->getAccount());
    if ($requested) {
      if (!isset($formats[$requested])) {
        throw new \InvalidArgumentException("Text format '$requested' does not exist or is not available to the MCP user. Available: " . implode(', ', array_keys($formats)));
      }
      return $requested;
    }
    foreach ($def->getSetting('allowed_formats') ?: [] as $allowed) {
      if (isset($formats[$allowed])) {
        return $allowed;
      }
    }
    return filter_default_format($this->account->getAccount());
  }

  /**
   * ISO date in the storage format the field wants.
   */
  protected function isoDate(string $v, ?string $kind): string {
    $ts = strtotime($v);
    if ($ts === FALSE) {
      throw new \InvalidArgumentException("Unparseable date '$v'.");
    }
    return $kind === 'date' ? gmdate('Y-m-d', $ts) : gmdate('Y-m-d\TH:i:s', $ts);
  }

  /**
   * Finds or creates a term by name in the field's target vocabulary.
   */
  protected function termId(FieldDefinitionInterface $def, mixed $v): int {
    if (is_int($v)) {
      return $v;
    }
    $vids = array_values($def->getSetting('handler_settings')['target_bundles'] ?? []);
    if (!$vids) {
      throw new \InvalidArgumentException('Taxonomy field has no target vocabulary.');
    }
    $ts = $this->entityTypeManager->getStorage('taxonomy_term');
    $name = trim(html_entity_decode((string) $v));
    $found = $ts->loadByProperties(['name' => $name, 'vid' => $vids]);
    if ($found) {
      return (int) reset($found)->id();
    }
    $term = $ts->create(['name' => $name, 'vid' => $vids[0]]);
    $term->save();
    return (int) $term->id();
  }

  /**
   * Resolves an author (uid, username or email) to a user ID.
   *
   * Empty means the MCP user (or uid 1 if the request is anonymous).
   */
  protected function resolveAuthor(mixed $author, bool $create = FALSE): int {
    if ($author === NULL || $author === '') {
      return (int) $this->account->id() ?: 1;
    }
    $us = $this->entityTypeManager->getStorage('user');
    if (is_int($author) || ctype_digit((string) $author)) {
      if ($us->load((int) $author)) {
        return (int) $author;
      }
      throw new \InvalidArgumentException("No user with ID $author.");
    }
    $author = trim((string) $author);
    $key = str_contains($author, '@') ? 'mail' : 'name';
    if ($found = $us->loadByProperties([$key => $author])) {
      return (int) reset($found)->id();
    }
    if (!$create) {
      throw new \InvalidArgumentException("No user '$author' (set create_author to create it).");
    }
    $name = $key === 'mail' ? strstr($author, '@', TRUE) : $author;
    $user = $us->create([
      'name' => $us->loadByProperties(['name' => $name]) ? $name . '-' . substr(md5($author), 0, 6) : $name,
      'mail' => $key === 'mail' ? $author : NULL,
      'status' => 0,
    ]);
    $user->save();
    return (int) $user->id();
  }

  /**
   * Image media type a media reference field accepts (NULL = auto-detect).
   */
  protected function mediaTypeForField(FieldDefinitionInterface $def): ?string {
    $allowed = array_values($def->getSetting('handler_settings')['target_bundles'] ?? []);
    foreach ($allowed as $id) {
      $type = $this->entityTypeManager->getStorage('media_type')->load($id);
      if ($type && $type->getSource()->getPluginId() === 'image') {
        return $id;
      }
    }
    return NULL;
  }

  /**
   * Returns [media type, source field name] for image media.
   */
  protected function imageMediaType(?string $id): array {
    $storage = $this->entityTypeManager->getStorage('media_type');
    $types = $id ? array_filter([$storage->load($id)]) : $storage->loadMultiple();
    if ($id && !$types) {
      throw new \InvalidArgumentException("Media type '$id' does not exist.");
    }
    // Prefer the conventional "image" type when auto-detecting.
    uksort($types, fn($a, $b) => ($b === 'image') <=> ($a === 'image'));
    foreach ($types as $type) {
      if ($type->getSource()->getPluginId() === 'image') {
        return [$type->id(), $type->getSource()->getSourceFieldDefinition($type)->getName()];
      }
    }
    throw new \InvalidArgumentException($id ? "Media type '$id' is not an image media type." : 'No image media type exists on this site.');
  }

  /**
   * Downloads a URL and wraps it in an image media entity (deduped by URL).
   */
  protected function mediaFromUrl(string $url, string $alt, ?string $name, ?string $mediaType = NULL, ?int $uid = NULL): array {
    if (!$this->entityTypeManager->hasDefinition('media')) {
      throw new \InvalidArgumentException('The Media module is not enabled on this site (enable it, or use an image field instead).');
    }
    $map = $this->keyValue->get('mcp_content_migrate.media');
    $ms = $this->entityTypeManager->getStorage('media');
    if (($mid = $map->get($url)) && $ms->load($mid)) {
      return ['op' => 'reused', 'mid' => (int) $mid];
    }
    [$bundle, $sourceField] = $this->imageMediaType($mediaType);
    $file = $this->download($url, 'public://imported');
    $media = $ms->create([
      'bundle' => $bundle,
      'name' => $name ?: ($alt ?: basename((string) parse_url($url, PHP_URL_PATH))),
      'uid' => $uid ?? $this->resolveAuthor(NULL),
      $sourceField => ['target_id' => $file->id(), 'alt' => $alt ?: ($name ?: 'Image')],
    ]);
    $media->save();
    $map->set($url, $media->id());
    return ['op' => 'created', 'mid' => (int) $media->id(), 'media_type' => $bundle, 'file' => $file->getFileUri()];
  }

  /**
   * Image field item from {url, alt}, stored in the field's own directory.
   */
  protected function imageItem(array $v, FieldDefinitionInterface $def): array {
    $scheme = $def->getFieldStorageDefinition()->getSetting('uri_scheme') ?: 'public';
    $dir = trim((string) $def->getSetting('file_directory'), '/');
    $dir = $dir ? \Drupal::token()->replace($dir) : 'imported';
    return ['target_id' => $this->download($v['url'], "$scheme://$dir")->id(), 'alt' => $v['alt'] ?? ''];
  }

  /**
   * Fetches a remote file into $dir.
   */
  protected function download(string $url, string $dir): FileInterface {
    if (!preg_match('#^https?://#i', $url)) {
      throw new \InvalidArgumentException("Only http(s) URLs can be imported: $url");
    }
    // Re-runs reuse the file already fetched from this URL.
    $map = $this->keyValue->get('mcp_content_migrate.files');
    if (($fid = $map->get($url)) && ($existing = $this->entityTypeManager->getStorage('file')->load($fid))) {
      return $existing;
    }
    $res = $this->httpClient->get($url, [
      'timeout' => 30,
      'headers' => ['User-Agent' => 'Mozilla/5.0 (Drupal mcp_content_migrate)'],
    ]);
    $this->fileSystem->prepareDirectory($dir, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
    $basename = preg_replace('/[^A-Za-z0-9._-]/', '-', basename((string) parse_url($url, PHP_URL_PATH))) ?: 'file';
    $file = $this->fileRepository->writeData((string) $res->getBody(), "$dir/$basename", FileExists::Rename);
    $file->setPermanent();
    $file->save();
    $map->set($url, $file->id());
    return $file;
  }

  /**
   * Deletes a node's aliases except $keep (NULL = delete all).
   */
  protected function purgeAliases(int $nid, ?string $keep): void {
    if (!$this->entityTypeManager->hasDefinition('path_alias')) {
      return;
    }
    $as = $this->entityTypeManager->getStorage('path_alias');
    foreach ($as->loadByProperties(['path' => "/node/$nid"]) as $alias) {
      if ($keep === NULL || $alias->getAlias() !== $keep) {
        $alias->delete();
      }
    }
    if ($keep !== NULL && !$as->loadByProperties(['path' => "/node/$nid", 'alias' => $keep])) {
      $as->create(['path' => "/node/$nid", 'alias' => $keep])->save();
    }
  }

  /**
   * Source ID => node map.
   */
  protected function sourceMap(?string $bundle): array {
    $rows = [];
    $storage = $this->entityTypeManager->getStorage('node');
    foreach ($this->keyValue->get('mcp_content_migrate.map')->getAll() as $key => $nid) {
      [, $b, $sid] = explode(':', $key, 3);
      if ($bundle && $b !== $bundle) {
        continue;
      }
      $n = $storage->load($nid);
      $rows[] = [
        'bundle' => $b,
        'source_id' => $sid,
        'nid' => (int) $nid,
        'title' => $n?->label(),
        'alias' => $n && $n->hasField('path') ? $n->path->alias : NULL,
        'missing' => $n ? NULL : TRUE,
      ];
    }
    return ['count' => count($rows), 'items' => $rows];
  }

  /**
   * Deletes migrated nodes.
   */
  protected function rollback(string $bundle, ?array $sourceIds): array {
    $map = $this->keyValue->get('mcp_content_migrate.map');
    $storage = $this->entityTypeManager->getStorage('node');
    $deleted = 0;
    foreach ($map->getAll() as $key => $nid) {
      [, $b, $sid] = explode(':', $key, 3);
      if ($b !== $bundle || ($sourceIds && !in_array($sid, $sourceIds, TRUE))) {
        continue;
      }
      if ($n = $storage->load($nid)) {
        $n->delete();
        $deleted++;
      }
      $this->purgeAliases((int) $nid, NULL);
      $map->delete($key);
    }
    return ['deleted' => $deleted];
  }

}
