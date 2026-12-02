<?php

declare(strict_types=1);

namespace Drupal\mcp_content_migrate\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\ListInputDefinition;
use Drupal\tool\TypedData\OutputDefinition;

/**
 * Deletes nodes a migration created.
 */
#[Tool(
  id: 'mcp_content_migrate:rollback',
  label: new TranslatableMarkup('Roll back migrated content'),
  description: new TranslatableMarkup('Delete nodes this migration created (all, or only the given source IDs) for a bundle, and their aliases. Media is kept.'),
  operation: ToolOperation::Write,
  destructive: TRUE,
  input_definitions: [
    'bundle' => new InputDefinition(data_type: 'string', label: new TranslatableMarkup('Content type'), description: new TranslatableMarkup('Content type machine name.')),
    'source_ids' => new ListInputDefinition(
      label: new TranslatableMarkup('Source IDs'),
      description: new TranslatableMarkup('Only these source IDs. Leave empty to roll back everything this migration created for the bundle.'),
      required: FALSE,
      item_definition: new InputDefinition(data_type: 'string', label: new TranslatableMarkup('Source ID'), description: new TranslatableMarkup('A source-system ID.')),
    ),
  ],
  output_definitions: [
    'result' => new OutputDefinition(data_type: 'map', label: new TranslatableMarkup('Result'), description: new TranslatableMarkup('deleted count.')),
  ],
  permission: 'use content migration tools',
)]
class Rollback extends MigrateToolBase {

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $v = $this->given($values);
    return $this->run(fn() => $this->migrator->rollback($v['bundle'], $v['source_ids'] ?? NULL), 'Rolled back @deleted nodes');
  }

}
