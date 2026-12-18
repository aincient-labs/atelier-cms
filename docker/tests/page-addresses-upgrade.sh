#!/usr/bin/env bash
#
# Upgrading onto the site structure moves nothing (DECISIONS 0556, D-06; plan m4-e2).
#
# Update 10021 writes to every existing site: it adds the hidden `structure`
# menu, seeds it from the header's nesting and switches breadcrumbs off. On a
# site installed by a RELEASED image this proves, on real Docker:
#
#   1. the upgrade converges and config:status is as before;
#   2. every page keeps its address (path_alias rows identical), the header
#      menu is identical, and every page renders the same HTML as before;
#   3. breadcrumbs are off and the structure mirrors the header's nesting;
#   4. only `drush atelier:update-addresses --apply` moves addresses, and each
#      old address then answers 301 to the new one.
#
#   OLD_IMAGE=ghcr.io/aincient-labs/atelier-cms:v0.34.1 NEW_IMAGE=atelier-cms:candidate bash $0
set -euo pipefail

DOCKER_DIR="$(cd "$(dirname "$0")/.." && pwd)"
OLD_IMAGE="${OLD_IMAGE:-ghcr.io/aincient-labs/atelier-cms:v0.34.1}"

# Below the candidate's upgrade floor (docker/upgrade-floor) converge refuses the
# old site by design, and every site that can reach this candidate already ran
# the migration this scenario covers: nothing left to test here (0577).
floor_of_candidate="$(sed -e 's/#.*//' -e '/^[[:space:]]*$/d' "$(dirname "$0")/../upgrade-floor" | head -1 | tr -d '[:space:]')"
old_version="${OLD_IMAGE##*:v}"
if [[ "$old_version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] \
  && [ "$(printf '%s\n%s\n' "$old_version" "$floor_of_candidate" | sort -V | head -1)" = "$old_version" ] \
  && [ "$old_version" != "$floor_of_candidate" ]; then
  echo "skipped: $OLD_IMAGE is below this candidate's upgrade floor $floor_of_candidate"
  exit 0
fi
NEW_IMAGE="${NEW_IMAGE:-atelier-cms:candidate}"
export HASH_SALT="addr-$(openssl rand -hex 16)"
export HTTP_PORT="${HTTP_PORT:-8094}"
WORK="$(mktemp -d)"
COMPOSE=(docker compose -p atelier-pageaddr -f "$DOCKER_DIR/compose.yaml")

ok()  { printf '  \033[32mok\033[0m   %s\n' "$*"; }
bad() { printf '  \033[31mFAIL\033[0m %s\n' "$*"; exit 1; }
cleanup() { echo "== teardown =="; "${COMPOSE[@]}" down -v >/dev/null 2>&1 || true; rm -rf "$WORK"; }
trap cleanup EXIT

drush() { "${COMPOSE[@]}" exec -T app /opt/drupal/vendor/bin/drush --root=/opt/drupal/web "$@"; }
psql_q() { "${COMPOSE[@]}" exec -T db psql -U aincient -d aincient -At -v ON_ERROR_STOP=1 -c "$1"; }

await_converge() {
  local r=''
  for _ in $(seq 1 120); do
    r=$("${COMPOSE[@]}" exec -T app sh -c 'cat /shared/converge.result 2>/dev/null' || true)
    [ -n "$r" ] && break
    sleep 5
  done
  printf '%s' "${r:-}"
}

boot() { # boot <image> — swap the app image on the same volumes, print converge.result
  "${COMPOSE[@]}" exec -T app sh -c 'rm -f /shared/converge.result' >/dev/null 2>&1 || true
  AINCIENT_IMAGE="$1" "${COMPOSE[@]}" up -d --force-recreate app >/dev/null
  await_converge
}

# What must not move: every alias, every header/footer link, every page's HTML.
aliases() { psql_q "SELECT path || ' ' || alias || ' ' || langcode FROM path_alias ORDER BY path, langcode, alias"; }
menus() { psql_q "SELECT menu_name || ' ' || coalesce(parent, '-') || ' ' || link__uri || ' ' || title || ' ' || weight || ' ' || enabled FROM menu_link_content_data WHERE menu_name IN ('main', 'footer') ORDER BY menu_name, weight, title"; }
page_html() { # the page as an anonymous visitor gets it, asset version stamps normalised
  curl -sL "http://localhost:${HTTP_PORT}$1" | sed -E 's/\?v=[0-9a-z]+/?v=X/g; s/(itok|h)=[A-Za-z0-9_-]+/\1=X/g'
}

echo "== fresh install on the RELEASED image ($OLD_IMAGE) =="
"${COMPOSE[@]}" down -v >/dev/null 2>&1 || true
AINCIENT_IMAGE="$OLD_IMAGE" "${COMPOSE[@]}" up -d >/dev/null
r=$(await_converge)
[ "$r" = "ok" ] || bad "released image did not install cleanly (converge.result='${r:-<none>}')"
old_version=$(drush state:get aincient.appliance_version --format=string 2>/dev/null | tr -d '[:space:]' || true)
ok "released image ${old_version:-<unrecorded>} installed"

echo "== pages nested in the header: Services > Web design, Branding; About at the top =="
"${COMPOSE[@]}" exec -T app sh -c 'cat > /tmp/seed.php' <<'PHP'
<?php
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\node\Entity\Node;
$mk = function (string $title): Node {
  $n = Node::create(['type' => 'aincient_page', 'title' => $title, 'status' => 1, 'uid' => 1]);
  if ($n->hasField('moderation_state')) { $n->set('moderation_state', 'published'); }
  $n->save();
  return $n;
};
$services = $mk('Services'); $web = $mk('Web design'); $brand = $mk('Branding'); $about = $mk('About us');
$link = function (Node $n, int $w, string $parent = '') {
  $l = MenuLinkContent::create(['menu_name' => 'main', 'title' => $n->label(), 'link' => ['uri' => 'entity:node/' . $n->id()], 'weight' => $w, 'expanded' => TRUE, 'parent' => $parent]);
  $l->save();
  return 'menu_link_content:' . $l->uuid();
};
$p = $link($services, 0);
$link($web, 0, $p);
$link($brand, 1, $p);
$link($about, 1);
print implode(' ', [$services->id(), $web->id(), $brand->id(), $about->id()]);
PHP
read -r S W B A <<<"$(drush php:script /tmp/seed.php | tail -1)"
[ -n "${A:-}" ] || bad "seeding failed"
echo "     pages: services $S, web design $W, branding $B, about $A"
paths=()
for n in $S $W $B $A; do
  p=$(drush php:eval "echo \\Drupal::service('path_alias.manager')->getAliasByPath('/node/$n');")
  paths+=("$p")
  code=$(curl -sL -o /dev/null -w '%{http_code}' "http://localhost:${HTTP_PORT}$p")
  [ "$code" = "200" ] || bad "$p returned $code before the upgrade"
  page_html "$p" >"$WORK/before-$n.html"
done
echo "     addresses: ${paths[*]}"
aliases >"$WORK/aliases.before"; menus >"$WORK/menus.before"
status_before=$(drush config:status --format=list 2>/dev/null | grep -v '^$' || true)
ok "4 pages serve 200 at their addresses; header holds the nesting"

echo "== upgrade onto $NEW_IMAGE =="
r=$(boot "$NEW_IMAGE")
[ "$r" = "ok" ] || bad "upgrade did not converge (converge.result='${r:-<none>}')"
ok "converge ok"
status=$(drush config:status --format=list 2>/dev/null | grep -v '^$' || true)
[ "$status" = "$status_before" ] || bad "config:status changed on the upgrade: before '$status_before', after '$status'"
ok "config:status as before the upgrade (${status:-clean})"

aliases >"$WORK/aliases.after"; menus >"$WORK/menus.after"
diff "$WORK/aliases.before" "$WORK/aliases.after" || bad "addresses changed on the upgrade"
ok "every address unchanged ($(wc -l <"$WORK/aliases.after" | tr -d ' ') aliases)"
diff "$WORK/menus.before" "$WORK/menus.after" || bad "header or footer links changed on the upgrade"
ok "header and footer links unchanged ($(wc -l <"$WORK/menus.after" | tr -d ' ') links)"

i=0
for n in $S $W $B $A; do
  page_html "${paths[$i]}" >"$WORK/after-$n.html"; i=$((i+1))
  if ! diff -q "$WORK/before-$n.html" "$WORK/after-$n.html" >/dev/null; then
    diff "$WORK/before-$n.html" "$WORK/after-$n.html" | head -20
    bad "page $n renders differently after the upgrade"
  fi
done
ok "all 4 pages render the same HTML as on ${old_version:-the released image} (no breadcrumb)"

state=$(drush php:eval "
  \$s = \\Drupal::service('aincient_pages.site_structure');
  \$h = \\Drupal::service('aincient_pages.chrome_repository')->header();
  \$tree = array_map(fn (\$i) => [\$i['page'], array_column(\$i['children'], 'page')], \$s->tree());
  \$top = array_column(\$tree, 1, 0);
  \$why = [];
  if (!\$s->available()) { \$why[] = 'no structure'; }
  if (\$s->nested()) { \$why[] = 'addresses nested'; }
  if ((\$h['breadcrumbs'] ?? NULL) !== FALSE) { \$why[] = 'breadcrumbs not off'; }
  if ((\$top[$S] ?? NULL) !== [$W, $B]) { \$why[] = 'Services children ' . json_encode(\$top[$S] ?? NULL); }
  if (!array_key_exists($A, \$top)) { \$why[] = 'About not at the top'; }
  print json_encode(\$tree) . ' ' . (\$why ? implode('; ', \$why) : 'OK');")
echo "     $state"
case "$state" in *" OK") ;; *) bad "structure after the upgrade: $state" ;; esac
ok "structure seeded from the header; addresses flat, breadcrumbs off until the owner acts"

echo "== the owner runs Update addresses =="
drush atelier:update-addresses --format=tsv --fields=from,to 2>/dev/null | sed 's/^/     /'
[ "$(drush php:eval "echo \\Drupal::service('path_alias.manager')->getAliasByPath('/node/$W');")" = "${paths[1]}" ] \
  || bad "listing the moves changed an address"
ok "listing moves nothing"
drush atelier:update-addresses --apply >/dev/null 2>&1 || bad "update-addresses --apply failed"
new_web=$(drush php:eval "echo \\Drupal::service('path_alias.manager')->getAliasByPath('/node/$W');")
[ "$new_web" = "${paths[0]}${paths[1]}" ] || bad "Web design should move to ${paths[0]}${paths[1]}, got $new_web"
loc=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' "http://localhost:${HTTP_PORT}${paths[1]}")
case "$loc" in "301 "*"$new_web") ok "Web design moved to $new_web; ${paths[1]} answers 301 to it" ;; *) bad "${paths[1]} gave '$loc'" ;; esac
code=$(curl -sL -o /dev/null -w '%{http_code}' "http://localhost:${HTTP_PORT}${paths[3]}")
[ "$code" = "200" ] || bad "About (top level) should keep ${paths[3]}, got $code"
ok "a top-level page keeps its address"

echo "== PASS =="
