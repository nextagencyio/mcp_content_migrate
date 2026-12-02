#!/usr/bin/env bash
# Build a throwaway Drupal site with this module enabled and serve its MCP endpoint.
#
#   tests/ci-site.sh <drupal-constraint> <site-dir> [port]
#   e.g. tests/ci-site.sh '^11' /tmp/site 8888
#
# STACK=legacy (default): drupal/mcp 1.x with Basic auth for admin.
# STACK=mcp_server: MCP Server + Tool Bridge + OAuth via the Agent Access recipe, with a non-admin
#   "migrator" user (password "migrator") holding only the permissions the recipe asks for plus ours.
#   Needs `caddy` on PATH: OAuth requires HTTPS, so the site is served behind a local TLS proxy on
#   https://127.0.0.1:${TLS_PORT:-8443}.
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
STACK=${STACK:-legacy}
if [ "$STACK" = mcp_server ]; then
  # Same package list the Agent Access README asks for (Composer ignores transitive stability flags).
  composer require --no-progress drush/drush 'drupal/simple_oauth:^6.1.4' 'drupal/tool:^1.0.0-beta12@beta' \
    'drupal/tool_belt:^1.0.0-alpha7@alpha' 'drupal/mcp_server:^2.0.0-beta7@beta' \
    'drupal/mcp_server_tool_bridge:^1.0.0-beta5@beta' 'drupal/mcp_server_oauth:^1.0.0-alpha3@alpha' \
    'drupal/agent_access:^1.0.0-alpha9@alpha' 'nextagencyio/mcp_content_migrate:*@dev'
else
  composer require --no-progress drush/drush 'drupal/mcp:^1.2' 'nextagencyio/mcp_content_migrate:*@dev'
fi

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

# Notices printed into the response would corrupt the JSON-RPC body.
$DRUSH cset -y system.logging error_level hide
if [ "$STACK" = mcp_server ]; then
  BASE="http://127.0.0.1:$PORT"
  $DRUSH recipe "$PWD/recipes/agent_access" --uri="$BASE" || { $DRUSH cr; $DRUSH recipe "$PWD/recipes/agent_access" --uri="$BASE"; }
  $DRUSH en -y mcp_content_migrate
  mkdir -p oauth-keys
  $DRUSH simple-oauth:generate-keys "$PWD/oauth-keys"
  $DRUSH cset -y simple_oauth.settings public_key "$PWD/oauth-keys/public.key"
  $DRUSH cset -y simple_oauth.settings private_key "$PWD/oauth-keys/private.key"
  $DRUSH config:delete simple_oauth_server_metadata.settings registration_endpoint -y || true
  $DRUSH role:create migrator Migrator
  $DRUSH role:perm:add migrator 'access mcp server,grant simple_oauth codes,use content migration tools,access content'
  $DRUSH user:create migrator --password=migrator
  $DRUSH user:role:add migrator migrator
else
  $DRUSH en -y mcp mcp_content_migrate
  $DRUSH ev '
$c = \Drupal::configFactory()->getEditable("mcp.settings");
$c->set("enable_auth", TRUE)
  ->set("auth_settings.enable_basic_auth", TRUE)
  ->set("auth_settings.enable_token_auth", FALSE);
$p = $c->get("plugins") ?: [];
foreach ($p as $k => $v) { $p[$k]["enabled"] = FALSE; }
$p["content-migrate"] = ["enabled" => TRUE, "roles" => ["administrator"]];
$c->set("plugins", $p)->save();'
fi
$DRUSH cr

if [ "$STACK" = mcp_server ]; then
  # OAuth metadata always advertises https:// (Simple OAuth builds the issuer with https forced), so
  # serve the site behind a local TLS proxy and trust it as a reverse proxy, like a real deployment.
  chmod u+w web/sites/default web/sites/default/settings.php
  cat >> web/sites/default/settings.php <<'PHP'
$settings['reverse_proxy'] = TRUE;
$settings['reverse_proxy_addresses'] = ['127.0.0.1'];
PHP
fi

echo "Drupal $($DRUSH status --field=drupal-version) ready; serving on 127.0.0.1:$PORT"
# Serve from web/: Drupal resolves module paths relative to the working directory, and a wrong cwd
# silently caches empty plugin lists (no MCP methods at all).
cd web
PHP_CLI_SERVER_WORKERS=4 nohup php -S "127.0.0.1:$PORT" .ht.router.php > /tmp/php-server.log 2>&1 &
for _ in $(seq 1 30); do curl -s -o /dev/null "http://127.0.0.1:$PORT/" && break; sleep 1; done
curl -s -o /dev/null "http://127.0.0.1:$PORT/" || { echo "server did not start"; cat /tmp/php-server.log; exit 1; }

if [ "$STACK" = mcp_server ]; then
  TLS_PORT=${TLS_PORT:-8443}
  cat > /tmp/Caddyfile <<CADDY
{
	auto_https disable_redirects
	skip_install_trust
	admin off
}
https://127.0.0.1:$TLS_PORT {
	tls internal
	reverse_proxy 127.0.0.1:$PORT
}
CADDY
  nohup caddy run --config /tmp/Caddyfile > /tmp/caddy.log 2>&1 &
  for _ in $(seq 1 30); do curl -sk -o /dev/null "https://127.0.0.1:$TLS_PORT/" && break; sleep 1; done
  curl -sk -o /dev/null "https://127.0.0.1:$TLS_PORT/" || { echo "TLS proxy did not start"; cat /tmp/caddy.log; exit 1; }
  echo "MCP Server + OAuth at https://127.0.0.1:$TLS_PORT/mcp (user migrator / migrator)"
fi
