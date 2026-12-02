<?php

declare(strict_types=1);

namespace Drupal\mcp_content_migrate\Plugin\tool\Tool;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_content_migrate\ContentMigrator;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shared plumbing for the content migration Tool API plugins.
 *
 * Every tool is a thin wrapper around the ContentMigrator service, so MCP
 * Server (through Tool Bridge), Drupal AI agents and the legacy drupal/mcp
 * plugin all behave the same way.
 */
abstract class MigrateToolBase extends ToolBase {

  /**
   * The shared migration service.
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
   * Runs one migrator call and wraps its array result.
   *
   * @param callable $operation
   *   Returns the result array.
   * @param string $summary
   *   Message on success; may use @placeholders filled from the result.
   */
  protected function run(callable $operation, string $summary): ExecutableResult {
    try {
      $result = $operation();
    }
    catch (\Throwable $e) {
      return ExecutableResult::failure(new TranslatableMarkup('@message', ['@message' => $e->getMessage()]));
    }
    $args = [];
    foreach ($result as $k => $v) {
      if (is_scalar($v)) {
        $args["@$k"] = (string) $v;
      }
    }
    // phpcs:ignore Drupal.Semantics.FunctionT.NotLiteralString
    return ExecutableResult::success(new TranslatableMarkup($summary, $args), ['result' => $result]);
  }

  /**
   * Drops optional inputs the caller left empty.
   */
  protected function given(array $values): array {
    return array_filter($values, fn($v) => $v !== NULL && $v !== '' && $v !== []);
  }

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    $access = AccessResult::allowedIfHasPermission($account, 'use content migration tools');
    return $return_as_object ? $access : $access->isAllowed();
  }

}
