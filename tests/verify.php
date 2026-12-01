<?php

/**
 * @file
 * Checks the database after tests/smoke.py ran the fixture posts.
 *
 * Run: drush php:script tests/verify.php
 * Exits non-zero on the first failed check. Expects tests/fixtures/posts.json.
 */

use Drupal\node\Entity\Node;
use Drupal\user\Entity\User;

$fails = [];
$check = function (bool $ok, string $what) use (&$fails) {
  echo ($ok ? '✓ ' : '✗ ') . $what . PHP_EOL;
  if (!$ok) {
    $fails[] = $what;
  }
};

$etm = \Drupal::entityTypeManager();
$nids = $etm->getStorage('node')->getQuery()->accessCheck(FALSE)->condition('type', 'article')->execute();
$nodes = Node::loadMultiple($nids);
$check(count($nodes) === 4, 'exactly 4 articles (no duplicates after re-runs), got ' . count($nodes));

$by_title = [];
foreach ($nodes as $node) {
  $by_title[$node->label()] = $node;
}

$with_image = array_filter($nodes, fn($n) => !$n->get('field_image')->isEmpty());
$check(count($with_image) === 2, '2 articles have a featured image, got ' . count($with_image));

$files = $etm->getStorage('file')->getQuery()->accessCheck(FALSE)->count()->execute();
$check((int) $files === 1, 'the shared image URL was downloaded once (1 file), got ' . $files);

$terms = [];
foreach ($etm->getStorage('taxonomy_term')->loadMultiple() as $term) {
  $terms[] = $term->label();
}
sort($terms);
$check(in_array('7.2', $terms, TRUE) && in_array('2026', $terms, TRUE),
  'numeric-looking tags kept as names (7.2, 2026): ' . implode(', ', $terms));

$n = $by_title['Hello from the old site'] ?? NULL;
$check($n && date('Y-m-d', (int) $n->getCreatedTime()) === '2026-09-02', 'original publish date kept');
$check($n && \Drupal::service('path_alias.manager')->getAliasByPath('/node/' . $n->id()) === '/news/hello-from-the-old-site',
  'URL alias set');
$check($n && str_contains((string) $n->get('body')->value, 'source CMS'), 'body imported');

$editor = user_load_by_mail('editor@example.com');
$check($editor instanceof User && $editor->isBlocked(), 'missing author created as a blocked user');
$check($n && $editor && (int) $n->getOwnerId() === (int) $editor->id(), 'article owned by its original author');

if ($fails) {
  echo PHP_EOL . count($fails) . ' check(s) failed' . PHP_EOL;
  exit(1);
}
echo PHP_EOL . 'All database checks passed' . PHP_EOL;
