#!/usr/bin/env bash
# Build a throwaway Drupal site with this module enabled and serve its MCP endpoint.
#
#   tests/ci-site.sh <drupal-constraint> <site-dir> [port]
#   e.g. tests/ci-site.sh '^11' /tmp/site 8888
#
# Used by the GitHub Actions smoke job; runs the same way locally (needs PHP 8.3+ with gd + pdo_sqlite,
# composer). DB_URL picks the database (default: SQLite, which Drupal 11 wants at 3.45+).
# Leaves the PHP built-in server running in the background on 127.0.0.1:<port>.
set -euo pipefail

CORE=${1:?drupal constraint, e.g. ^11}
SITE=${2:?site dir}
PORT=${3:-8888}
MODULE=$(cd "$(dirname "$0")/.." && pwd)
export COMPOSER_NO_INTERACTION=1 COMPOSER_NO_SECURITY_BLOCKING=1

composer create-project "drupal/recommended-project:$CORE" "$SITE" --no-progress
cd "$SITE"
composer config repositories.module "{\"type\":\"path\",\"url\":\"$MODULE\",\"options\":{\"symlink\":false}}"
composer require --no-progress drush/drush 'drupal/mcp:^1.2' 'nextagencyio/mcp_content_migrate:*@dev'

DRUSH=vendor/bin/drush
$DRUSH si standard -y --db-url="${DB_URL:-sqlite://sites/default/files/.ht.sqlite}" \
  --account-name=admin --account-pass=admin --site-name='MCP Content Migrate CI'

has_article() { $DRUSH ev 'echo (int) (bool) \Drupal\node\Entity\NodeType::load("article");'; }
# Drupal 11.4's standard profile installs no content types; the core recipes add them.
if [ "$(has_article)" != 1 ]; then $DRUSH recipe core/recipes/standard; $DRUSH cr; fi
if [ "$(has_article)" != 1 ]; then
  $DRUSH recipe core/recipes/article_content_type
  $DRUSH recipe core/recipes/article_tags
fi

$DRUSH en -y mcp mcp_content_migrate
# Notices printed into the response would corrupt the JSON-RPC body.
$DRUSH cset -y system.logging error_level hide
$DRUSH ev '
$c = \Drupal::configFactory()->getEditable("mcp.settings");
$c->set("enable_auth", TRUE)
  ->set("auth_settings.enable_basic_auth", TRUE)
  ->set("auth_settings.enable_token_auth", FALSE);
$p = $c->get("plugins") ?: [];
foreach ($p as $k => $v) { $p[$k]["enabled"] = FALSE; }
$p["content-migrate"] = ["enabled" => TRUE, "roles" => ["administrator"]];
$c->set("plugins", $p)->save();'
$DRUSH cr

echo "Drupal $($DRUSH status --field=drupal-version) ready; serving on 127.0.0.1:$PORT"
# Serve from web/: Drupal resolves module paths relative to the working directory, and a wrong cwd
# silently caches empty plugin lists (no MCP methods at all).
cd web
PHP_CLI_SERVER_WORKERS=4 nohup php -S "127.0.0.1:$PORT" .ht.router.php > /tmp/php-server.log 2>&1 &
for _ in $(seq 1 30); do curl -s -o /dev/null "http://127.0.0.1:$PORT/" && exit 0; sleep 1; done
echo "server did not start"; cat /tmp/php-server.log; exit 1
