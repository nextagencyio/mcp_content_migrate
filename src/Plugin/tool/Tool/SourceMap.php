<?php

declare(strict_types=1);

namespace Drupal\mcp_content_migrate\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;

/**
 * Lists what has been migrated.
 */
#[Tool(
  id: 'mcp_content_migrate:source_map',
  label: new TranslatableMarkup('Migration source map'),
  description: new TranslatableMarkup('List what has been migrated: source ID => nid, title, alias. Optionally filter by bundle.'),
  operation: ToolOperation::Read,
  input_definitions: [
    'bundle' => new InputDefinition(data_type: 'string', label: new TranslatableMarkup('Content type'), description: new TranslatableMarkup('Only this content type.'), required: FALSE),
  ],
  output_definitions: [
    'result' => new OutputDefinition(data_type: 'map', label: new TranslatableMarkup('Result'), description: new TranslatableMarkup('count and items (source_id, nid, title, alias).')),
  ],
  permission: 'use content migration tools',
)]
class SourceMap extends MigrateToolBase {

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    return $this->run(fn() => $this->migrator->sourceMap($this->given($values)['bundle'] ?? NULL), '@count migrated items');
  }

}
