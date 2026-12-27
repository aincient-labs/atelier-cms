#!/usr/bin/env bash
#
# Row identity on a real upgrade (umbrella DECISIONS 0568, 0528).
#
# 0.41.0 gives every repeatable row (pricing tiers, FAQ questions, slides…) a
# stable id, merges chat edits per row and stores a symmetric translation as
# only what differs from the source. Old rows get ids derived on read, so the
# upgrade must rewrite nothing. On a site installed by a RELEASED image with a
# translated page this proves, on real Docker:
#
#   1. the upgrade converges and config:status is as before;
#   2. the stored page JSON (every language, every revision) is byte-identical,
#      and both languages render the same HTML as before;
#   3. a chat-style edit that resends the tiers reordered and without ids keeps
#      every field it didn't send and every row's id;
#   4. the old (full-copy) German translation keeps showing its own copy, also
#      after it is saved on the new image;
#   5. a French translation made on the new image stores only what it changed,
#      and a later source price change reaches it.
#
# Step 4 needs translations stored as FULL copies, so the site must start before 0.41.0:
# the default is v0.40.0. When that is below the candidate's upgrade floor
# (docker/upgrade-floor), the site first steps through the floor release, exactly the
# route the Manager takes (0577), and those old copies must survive both hops.
#
#   OLD_IMAGE=ghcr.io/aincient-labs/atelier-cms:v0.40.0 NEW_IMAGE=atelier-cms:candidate bash $0
set -euo pipefail
. "$(dirname "$0")/found.sh"

DOCKER_DIR="$(cd "$(dirname "$0")/.." && pwd)"
OLD_IMAGE="${OLD_IMAGE:-ghcr.io/aincient-labs/atelier-cms:v0.40.0}"
NEW_IMAGE="${NEW_IMAGE:-atelier-cms:candidate}"
export HASH_SALT="rows-$(openssl rand -hex 16)"
export HTTP_PORT="${HTTP_PORT:-8091}"
WORK="$(mktemp -d)"
COMPOSE=(docker compose -p atelier-rowids -f "$DOCKER_DIR/compose.yaml")

ok()  { printf '  \033[32mok\033[0m   %s\n' "$*"; }
bad() { printf '  \033[31mFAIL\033[0m %s\n' "$*"; exit 1; }
cleanup() { echo "== teardown =="; "${COMPOSE[@]}" down -v >/dev/null 2>&1 || true; rm -rf "$WORK"; }
trap cleanup EXIT

drush() { "${COMPOSE[@]}" exec -T app /opt/drupal/vendor/bin/drush --root=/opt/drupal/web "$@"; }
psql_q() { "${COMPOSE[@]}" exec -T db psql -U aincient -d aincient -At -v ON_ERROR_STOP=1 -c "$1"; }
script() { # script <name> — run a PHP file piped on stdin as the site admin, print its last line
  "${COMPOSE[@]}" exec -T app sh -c "cat > /tmp/$1.body.php"
  "${COMPOSE[@]}" exec -T app sh -c "{ printf '%s\n' '<?php' '\\Drupal::service(\"account_switcher\")->switchTo(\\Drupal\\user\\Entity\\User::load(1));'; sed '1{/^<?php/d}' /tmp/$1.body.php; } > /tmp/$1.php"
  drush php:script "/tmp/$1.php" | tail -1
}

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

stored() { # every stored content layer, every language and revision
  psql_q "SELECT revision_id || ' ' || langcode || ' ' || md5(field_page_content_value) FROM node_revision__field_page_content ORDER BY revision_id, langcode"
}
page_html() { # the page as an anonymous visitor gets it
  curl -sL "http://localhost:${HTTP_PORT}$1"
}
page_text() { # the text of the page's <main>: what a visitor reads, not asset names
  page_html "$1" | perl -0777 -ne 'print $1 if /<main\b[^>]*>(.*)<\/main>/s' \
    | perl -0777 -pe 's/<[^>]+>/ /g; s/&nbsp;/ /g; s/[ \t\r\n]+/ /g'
}
price_shown() { # price_shown <path> <price> — that price in a pricing tier's price span
  page_html "$1" | found -E "tracking-tight\">$2</span>"
}
path_of() { # path_of <node> <langcode>
  local a
  a=$(drush php:eval "echo \\Drupal::service('path_alias.manager')->getAliasByPath('/node/$1', '$2');" 2>/dev/null | tail -1)
  [ "$2" = en ] && echo "$a" || echo "/$2$a"
}

echo "== fresh install on the RELEASED image ($OLD_IMAGE) =="
"${COMPOSE[@]}" down -v >/dev/null 2>&1 || true
AINCIENT_IMAGE="$OLD_IMAGE" "${COMPOSE[@]}" up -d >/dev/null
r=$(await_converge)
[ "$r" = "ok" ] || bad "released image did not install cleanly (converge.result='${r:-<none>}')"
old_version=$(drush state:get aincient.appliance_version --format=string 2>/dev/null | tr -d '[:space:]' || true)
ok "released image ${old_version:-<unrecorded>} installed"

echo "== a published page with pricing tiers + FAQ, and its German translation =="
N=$(script seed <<'PHP'
<?php
use Drupal\language\Entity\ConfigurableLanguage;
ConfigurableLanguage::createFromLangcode('de')->save();
$store = \Drupal::service('aincient_pages.store');
$id = $store->store([
  'type' => 'landing',
  'title' => 'Plans',
  'sections' => [
    ['component' => 'pricing', 'props' => ['heading' => 'Plans', 'tiers' => [
      ['name' => 'Starter', 'price' => '9', 'period' => 'month', 'description' => 'For one', 'features' => ['One site', 'Email'], 'cta_label' => 'Start', 'cta_url' => '/start'],
      ['name' => 'Team', 'price' => '29', 'period' => 'month', 'description' => 'For five', 'features' => ['Five sites', 'Chat'], 'cta_label' => 'Start', 'cta_url' => '/start', 'featured' => TRUE],
      ['name' => 'Studio', 'price' => '99', 'period' => 'month', 'description' => 'For agencies', 'features' => ['Unlimited'], 'cta_label' => 'Talk to us', 'cta_url' => '/contact'],
    ]]],
    ['component' => 'faq', 'props' => ['heading' => 'Questions', 'questions' => [
      ['question' => 'Can I cancel?', 'answer' => 'Any time.'],
      ['question' => 'Is there a trial?', 'answer' => 'Fourteen days.'],
    ]]],
  ],
]);
if ($store->publish($id) === NULL) { print 'FAIL publish en'; return; }
$de = $store->loadLatest($id)['schema'];
$de['title'] = 'Tarife';
$de['sections'][0]['props']['heading'] = 'Tarife';
$de['sections'][0]['props']['tiers'][0]['name'] = 'Einstieg';
$de['sections'][0]['props']['tiers'][0]['description'] = 'Für eine Person';
$de['sections'][1]['props']['questions'][0]['question'] = 'Kann ich kündigen?';
if ($store->publish($id, $de, 'de') === NULL) { print 'FAIL publish de'; return; }
print $id;
PHP
)
case "$N" in ''|FAIL*) bad "seeding failed: ${N:-no output}" ;; esac
EN=$(path_of "$N" en)
DE=$(path_of "$N" de)
for p in "$EN" "$DE"; do
  code=$(curl -sL -o /dev/null -w '%{http_code}' "http://localhost:${HTTP_PORT}$p")
  [ "$code" = "200" ] || bad "$p returned $code before the upgrade"
done
page_text "$EN" >"$WORK/en.before"; page_text "$DE" >"$WORK/de.before"
grep -q 'Einstieg' "$WORK/de.before" || bad "the German page does not show its translated tier"
grep -q 'Starter' "$WORK/en.before" || bad "the English page does not show its tiers"
stored >"$WORK/stored.before"
status_before=$(drush config:status --format=list 2>/dev/null | grep -v '^$' || true)
ok "page $N at $EN and $DE ($(wc -l <"$WORK/stored.before" | tr -d ' ') stored content rows)"

# Below the candidate's floor converge would refuse: step through the floor release
# first, as the Manager does.
floor=$(sed -e 's/#.*//' -e '/^[[:space:]]*$/d' "$DOCKER_DIR/upgrade-floor" | head -1 | tr -d '[:space:]')
from=${old_version#v}; from=${from%%+*}
if [[ "$from" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] && [ "$from" != "$floor" ] \
  && [ "$(printf '%s\n%s\n' "$from" "$floor" | sort -V | head -1)" = "$from" ]; then
  waypoint="${OLD_IMAGE%:*}:v$floor"
  echo "== step through the upgrade floor: $waypoint =="
  docker pull -q "$waypoint" >/dev/null
  r=$(boot "$waypoint")
  [ "$r" = "ok" ] || bad "the waypoint $waypoint did not converge (converge.result='${r:-<none>}')"
  ok "waypoint v$floor converged"
fi

echo "== upgrade onto $NEW_IMAGE =="
r=$(boot "$NEW_IMAGE")
[ "$r" = "ok" ] || bad "upgrade did not converge (converge.result='${r:-<none>}')"
ok "converge ok"
status=$(drush config:status --format=list 2>/dev/null | grep -v '^$' || true)
[ "$status" = "$status_before" ] || bad "config:status changed on the upgrade: before '$status_before', after '$status'"
ok "config:status as before the upgrade (${status:-clean})"
stored >"$WORK/stored.after"
diff "$WORK/stored.before" "$WORK/stored.after" || bad "the upgrade rewrote stored page content"
ok "stored page content byte-identical in every language and revision"
for l in en de; do
  p=$([ $l = en ] && echo "$EN" || echo "$DE")
  page_text "$p" >"$WORK/$l.after"
  if ! diff -q "$WORK/$l.before" "$WORK/$l.after" >/dev/null; then
    diff "$WORK/$l.before" "$WORK/$l.after" | head -20
    bad "the $l page reads differently after the upgrade"
  fi
done
ok "both languages read the same as on ${old_version:-the released image}"

echo "== a chat edit resends the tiers without ids =="
res=$(script chat <<PHP
<?php
\$store = \Drupal::service('aincient_pages.store');
\$draft = \$store->loadLatest('$N')['schema'];
\$tiers = \$draft['sections'][0]['props']['tiers'];
if (count(array_filter(array_column(\$tiers, 'id'))) !== 3) { print 'FAIL tiers read without ids'; return; }
// What a model sends: names and descriptions only, no ids, Studio moved first.
\$sent = array_map(fn (\$t) => ['name' => \$t['name'], 'description' => \$t['description']], [\$tiers[2], \$tiers[0], \$tiers[1]]);
\$sent[2]['description'] = 'For teams of five';
\$out = \$store->applyOps(\$draft, [['op' => 'update_section', 'id' => \$draft['sections'][0]['id'], 'props' => ['tiers' => \$sent]]], TRUE)['schema'];
\$t = \$out['sections'][0]['props']['tiers'];
\$why = [];
if (array_column(\$t, 'name') !== ['Studio', 'Starter', 'Team']) { \$why[] = 'order ' . json_encode(array_column(\$t, 'name')); }
if (array_column(\$t, 'id') !== [\$tiers[2]['id'], \$tiers[0]['id'], \$tiers[1]['id']]) { \$why[] = 'ids not kept with their rows'; }
if (\$t[2]['description'] !== 'For teams of five') { \$why[] = 'description not changed'; }
if ((\$t[2]['featured'] ?? NULL) !== TRUE) { \$why[] = 'featured lost'; }
if ((\$t[1]['features'] ?? NULL) !== ['One site', 'Email']) { \$why[] = 'features lost'; }
if ((\$t[0]['cta_url'] ?? NULL) !== '/contact' || (\$t[0]['price'] ?? NULL) !== '99') { \$why[] = 'cta or price lost'; }
if (\$store->publish('$N', \$out) === NULL) { \$why[] = 'publish refused'; }
print \$why ? 'FAIL ' . implode('; ', \$why) : 'OK';
PHP
)
[ "$res" = "OK" ] || bad "chat edit: $res"
ok "reordered without ids: each tier kept its id, price, features, featured and buttons"
page_text "$DE" >"$WORK/de.mid"
diff -q "$WORK/de.before" "$WORK/de.mid" >/dev/null || bad "the old German translation changed when the source did"
ok "the old German translation still reads as its own full copy"

echo "== the old German translation is saved on the new image =="
res=$(script translate <<PHP
<?php
\$store = \Drupal::service('aincient_pages.store');
\$de = \$store->loadLatest('$N', 'de')['schema'];
\$de['sections'][1]['props']['questions'][1]['question'] = 'Gibt es eine Testphase?';
if (\$store->publish('$N', \$de, 'de') === NULL) { print 'FAIL publish refused'; return; }
\$node = \Drupal::entityTypeManager()->getStorage('node')->load('$N')->getTranslation('de');
\$c = json_decode(\$node->get('field_page_content')->value, TRUE);
\$tiers = \$c['slots'][\$de['sections'][0]['id']]['tiers'] ?? [];
\$why = [];
if (count(\$tiers) !== 3) { \$why[] = 'stored ' . count(\$tiers) . ' tiers, not the full 3'; }
if (array_filter(array_column(\$tiers, 'id'))) { \$why[] = 'old copy gained row ids'; }
if ((\$tiers[0]['price'] ?? NULL) !== '9') { \$why[] = 'old copy lost its price'; }
print \$why ? 'FAIL ' . implode('; ', \$why) : 'OK';
PHP
)
[ "$res" = "OK" ] || bad "old translation save: $res"
page_text "$DE" >"$WORK/de.saved"
grep -q 'Gibt es eine Testphase' "$WORK/de.saved" || bad "the new German question is missing"
grep -q 'Einstieg' "$WORK/de.saved" || bad "the German tier name is gone"
ok "saved, it stays a full copy with its own words and the new question"

echo "== a French translation made on the new image =="
FR_RES=$(script french <<PHP
<?php
use Drupal\language\Entity\ConfigurableLanguage;
ConfigurableLanguage::createFromLangcode('fr')->save();
\$store = \Drupal::service('aincient_pages.store');
\$fr = \$store->loadLatest('$N', 'fr')['schema'];
\$fr['title'] = 'Tarifs';
foreach (\$fr['sections'][0]['props']['tiers'] as \$i => \$t) {
  if (\$t['name'] === 'Starter') { \$fr['sections'][0]['props']['tiers'][\$i]['name'] = 'Débutant'; }
}
if (\$store->publish('$N', \$fr, 'fr') === NULL) { print 'FAIL publish refused'; return; }
\$node = \Drupal::entityTypeManager()->getStorage('node')->load('$N')->getTranslation('fr');
\$c = json_decode(\$node->get('field_page_content')->value, TRUE);
\$tiers = \$c['slots'][\$fr['sections'][0]['id']]['tiers'] ?? [];
\$why = [];
if (count(\$tiers) !== 1) { \$why[] = 'stored ' . count(\$tiers) . ' tiers, not 1'; }
foreach (\$tiers as \$t) {
  if (array_keys(\$t) !== ['id', 'name']) { \$why[] = 'stored ' . implode(',', array_keys(\$t)); }
}
print \$why ? 'FAIL ' . implode('; ', \$why) : 'OK';
PHP
)
[ "$FR_RES" = "OK" ] || bad "French translation save: $FR_RES"
FR=$(path_of "$N" fr)
ok "the French translation stores only its changed tier name ($FR)"

echo "== a source price change reaches the French page =="
res=$(script price <<PHP
<?php
\$s = \Drupal::service('aincient_pages.store');
\$d = \$s->loadLatest('$N')['schema'];
foreach (\$d['sections'][0]['props']['tiers'] as \$i => \$t) { if (\$t['name'] === 'Starter') { \$d['sections'][0]['props']['tiers'][\$i]['price'] = '15'; } }
print \$s->publish('$N', \$d) === NULL ? 'FAIL publish refused' : 'OK';
PHP
)
[ "$res" = "OK" ] || bad "source price change: $res"
price_shown "$FR" 15 || bad "the new source price did not reach the French page"
price_shown "$FR" 9 && bad "the French page still shows the old price"
page_text "$FR" | found 'Débutant' || bad "the French tier name is gone"
page_text "$FR" | found 'For teams of five' || bad "the source's new description did not reach the French page"
ok "French page: its own tier name, the source's new price and description"
price_shown "$DE" 9 || bad "the old German copy should keep its own price"
ok "the old German copy keeps its own price (it never followed the source)"

echo "== PASS =="
