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
 * Downloads an image into an image media entity, deduped by URL.
 */
#[Tool(
  id: 'mcp_content_migrate:media_from_url',
  label: new TranslatableMarkup('Image media from URL'),
  description: new TranslatableMarkup('Download an image from a URL into public://imported/ and create (or reuse) an image media entity. The media type is detected (the first media type whose source is "image") unless media_type is given. Deduped by URL. Returns the media ID.'),
  operation: ToolOperation::Write,
  destructive: FALSE,
  input_definitions: [
    'url' => new InputDefinition(data_type: 'string', label: new TranslatableMarkup('URL'), description: new TranslatableMarkup('http(s) URL of the image.')),
    'alt' => new InputDefinition(data_type: 'string', label: new TranslatableMarkup('Alt text'), description: new TranslatableMarkup('Alternative text.'), required: FALSE),
    'name' => new InputDefinition(data_type: 'string', label: new TranslatableMarkup('Name'), description: new TranslatableMarkup('Optional media name.'), required: FALSE),
    'media_type' => new InputDefinition(data_type: 'string', label: new TranslatableMarkup('Media type'), description: new TranslatableMarkup('Optional media type machine name.'), required: FALSE),
    'author' => new InputDefinition(data_type: 'string', label: new TranslatableMarkup('Author'), description: new TranslatableMarkup('Owner as a user ID, username or email. Defaults to the connected user.'), required: FALSE),
  ],
  output_definitions: [
    'result' => new OutputDefinition(data_type: 'map', label: new TranslatableMarkup('Result'), description: new TranslatableMarkup('mid, fid, url and whether it was reused.')),
  ],
  permission: 'use content migration tools',
)]
class MediaFromUrl extends MigrateToolBase {

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $v = $this->given($values);
    return $this->run(fn() => $this->migrator->mediaFromUrl(
      $v['url'], $v['alt'] ?? '', $v['name'] ?? NULL, $v['media_type'] ?? NULL, $this->migrator->resolveAuthor($v['author'] ?? NULL),
    ), 'Media @mid ready');
  }

}
