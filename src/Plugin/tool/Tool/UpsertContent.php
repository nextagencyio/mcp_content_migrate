<?php

declare(strict_types=1);

namespace Drupal\mcp_content_migrate\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\MapInputDefinition;
use Drupal\tool\TypedData\OutputDefinition;

/**
 * Creates or updates one node keyed on its source-system ID.
 */
#[Tool(
  id: 'mcp_content_migrate:upsert_content',
  label: new TranslatableMarkup('Upsert migrated content'),
  description: new TranslatableMarkup('Create OR update one node keyed on its source-system ID (re-running never duplicates). Field values are plain JSON: text fields take a string (or {value, format}); date fields an ISO date; link fields a URL; taxonomy reference fields take term NAMES as strings (missing terms are created in the field target vocabulary) or term IDs as JSON integers; media reference fields take a media ID or {url, alt} (downloaded into an image media entity, deduped by URL); image fields take {url, alt}. Returns the nid, whether it was created or updated, and any field it could not set.'),
  operation: ToolOperation::Write,
  destructive: FALSE,
  input_definitions: [
    'bundle' => new InputDefinition(data_type: 'string', label: new TranslatableMarkup('Content type'), description: new TranslatableMarkup('Content type machine name, e.g. article.')),
    'source_id' => new InputDefinition(data_type: 'string', label: new TranslatableMarkup('Source ID'), description: new TranslatableMarkup('Stable ID in the source system, e.g. the WordPress post ID.')),
    'title' => new InputDefinition(data_type: 'string', label: new TranslatableMarkup('Title'), description: new TranslatableMarkup('Node title.')),
    'source_id_field' => new InputDefinition(data_type: 'string', label: new TranslatableMarkup('Source ID field'), description: new TranslatableMarkup('Optional field that also stores the source ID (e.g. field_source_id); existing nodes with that value are adopted instead of duplicated.'), required: FALSE),
    'status' => new InputDefinition(data_type: 'boolean', label: new TranslatableMarkup('Published'), description: new TranslatableMarkup('Publish the node. Defaults to TRUE.'), required: FALSE),
    'created' => new InputDefinition(data_type: 'string', label: new TranslatableMarkup('Created'), description: new TranslatableMarkup('Original publish date, ISO 8601.'), required: FALSE),
    'alias' => new InputDefinition(data_type: 'string', label: new TranslatableMarkup('URL alias'), description: new TranslatableMarkup('URL alias, e.g. /news/my-post.'), required: FALSE),
    'author' => new InputDefinition(data_type: 'string', label: new TranslatableMarkup('Author'), description: new TranslatableMarkup('Author as a user ID, username or email. Defaults to the connected user.'), required: FALSE),
    'create_author' => new InputDefinition(data_type: 'boolean', label: new TranslatableMarkup('Create author'), description: new TranslatableMarkup('If the author is not found, create a blocked user for it (needs a username or email).'), required: FALSE),
    'text_format' => new InputDefinition(data_type: 'string', label: new TranslatableMarkup('Text format'), description: new TranslatableMarkup("Text format for text fields given as plain strings. Default: the field's first allowed format, else the user's default format."), required: FALSE),
    'fields' => new MapInputDefinition(label: new TranslatableMarkup('Fields'), description: new TranslatableMarkup('Map of field_name => value (see the tool description).'), required: FALSE),
  ],
  output_definitions: [
    'result' => new OutputDefinition(data_type: 'map', label: new TranslatableMarkup('Result'), description: new TranslatableMarkup('op (created|updated), nid, uid, alias and not_set (fields that could not be set, with the reason).')),
  ],
  permission: 'use content migration tools',
)]
class UpsertContent extends MigrateToolBase {

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    return $this->run(fn() => $this->migrator->upsert($this->given($values)), '@op node @nid');
  }

}
