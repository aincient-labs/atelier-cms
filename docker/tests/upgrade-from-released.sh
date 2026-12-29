#!/usr/bin/env bash
#
# Validates the scenario every other upgrade test structurally misses: an
# appliance installed by the LAST RELEASED image upgrading to this build.
#
# smoke.sh upgrades an image to ITSELF, and upgrade-e2e.sh swaps between two
# images built from the SAME tree. In both, the database the migration runs
# against was written by the code being tested, so a migration that assumes
# unreleased state passes. Real installs are not shaped like that: they carry
# the config the last RELEASE shipped, and nothing since.
#
# That gap shipped a real abort. The Phase 6 post_update rewired the six agent
# workflows by node id, and was authored against a dev database that had already
# taken an unreleased commit's config. On a genuine v0.8.x site the ids it
# expected did not exist, `updatedb` aborted, and converge rolled the upgrade
# back — every appliance would have refused to move. Nothing caught it, because
# no test had ever installed an old site and upgraded it.
#
# The load-bearing assertion is not "the migration ran" but `config:status`:
# whatever route a release takes — post_update, config:import, or both — a
# converged site must END matching the config/sync it shipped with. That holds
# the invariant without naming any one release's migration, so this test does
# not need editing when the next release migrates something else.
#
# Heavy (pulls a released image, runs Docker + PostgreSQL); a CI lane, not a
# pre-commit hook. Requires the NEW image to be built already.
#
#   OLD_IMAGE   the released baseline. Defaults to :latest, which the release
#               workflow moves to each pinned vX.Y.Z (:edge would NOT do — it
#               follows main and carries the very unreleased state whose absence
#               this test exists to simulate).
#   NEW_IMAGE   the candidate build.
#
#   OLD_IMAGE=ghcr.io/...:v0.8.1 NEW_IMAGE=atelier-cms:candidate bash $0
set -euo pipefail
. "$(dirname "$0")/found.sh"

DOCKER_DIR="$(cd "$(dirname "$0")/.." && pwd)"
OLD_IMAGE="${OLD_IMAGE:-ghcr.io/aincient-labs/atelier-cms:latest}"
NEW_IMAGE="${NEW_IMAGE:-atelier-cms:candidate}"

export HASH_SALT="fromreleased-$(openssl rand -hex 16)"
export HTTP_PORT="${HTTP_PORT:-8099}"
COMPOSE=(docker compose -p "${PROJECT:-atelier-fromreleased}" -f "$DOCKER_DIR/compose.yaml")

ok()  { printf '  \033[32mok\033[0m   %s\n' "$*"; }
bad() { printf '  \033[31mFAIL\033[0m %s\n' "$*"; exit 1; }
cleanup() { echo "== teardown =="; "${COMPOSE[@]}" down -v >/dev/null 2>&1 || true; }
trap cleanup EXIT

drush() { "${COMPOSE[@]}" exec -T app /opt/drupal/vendor/bin/drush --root=/opt/drupal/web "$@"; }

await_converge() {
  local r=''
  for _ in $(seq 1 120); do
    r=$("${COMPOSE[@]}" exec -T app sh -c 'cat /shared/converge.result 2>/dev/null' || true)
    # `restoring` passes (converge is restoring its snapshot); wait for what follows.
    case "$r" in ''|restoring) ;; *) break ;; esac
    sleep 5
  done
  printf '%s' "${r:-}"
}

echo "== fresh install on the RELEASED image ($OLD_IMAGE) =="
"${COMPOSE[@]}" down -v >/dev/null 2>&1 || true
AINCIENT_IMAGE="$OLD_IMAGE" "${COMPOSE[@]}" up -d >/dev/null

r=$(await_converge)
[ "$r" = "ok" ] || bad "released image did not install cleanly (converge.result='${r:-<none>}')"
ok "released image installed"

# The same state key converge.sh stamps and reads back as recorded_version().
old_version=$(drush state:get aincient.appliance_version --format=string 2>/dev/null | tr -d '[:space:]' || true)
echo "     baseline version: ${old_version:-<unrecorded>}"

# The baseline must be a PINNED release. An edge build carries unreleased state
# and would silently reproduce the blind spot this test exists to remove.
case "$old_version" in
  *+edge.*) bad "baseline is an edge build ('$old_version') — point OLD_IMAGE at a released vX.Y.Z" ;;
esac

# A real site's owner can make a never-published page the front page (OSS
# Kerala did; visitors get 403 at `/`). That is content, not a broken site, so
# the upgrade must still go through (DECISIONS 0562): the health check warns
# instead of rolling the upgrade back. Seeded through the same identity write
# the console's Publish uses.
echo "== owner state: a never-published page is the front page =="
draft_front=$(drush php:eval '
  $n = \Drupal\node\Entity\Node::create(["type" => "aincient_page", "title" => "Draft home", "status" => 0, "moderation_state" => "draft", "uid" => 1]);
  $n->save();
  \Drupal::service("aincient_pages.site_identity")->updateSite(["front" => "entity:node:" . $n->id()]);
  print "DRAFTFRONT=" . $n->id();
' 2>/dev/null | sed -n 's/.*DRAFTFRONT=\([0-9]\{1,\}\).*/\1/p' | tail -1)
[ -n "$draft_front" ] || bad "could not seed a draft front page"
# A released image up to 0.44.0 can answer 301 here for good: its own health check
# visits `/` every 30 s, and a visit under way while the front page changed kept the
# old page as the answer (2026-12-21; fixed after 0.44.0 by FrontPageRouteCacheSubscriber).
# That is the old version's fault, not the upgrade's: rebuild its router and ask again.
for _ in 1 2 3; do
  code=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' "http://localhost:${HTTP_PORT}/" 2>/dev/null || true)
  case "$code" in 301*) echo "     '/' answered $code: rebuilding the old version's router" ;; *) break ;; esac
  drush php:eval '\Drupal::service("router.builder")->rebuild();' >/dev/null 2>&1 || true
done
[ "${code%% *}" = "403" ] || bad "a draft front page should refuse visitors before the upgrade, got '$code'"
ok "front page is draft node $draft_front (403 for visitors)"

# Two pages somebody was working on: one in review, one live with a waiting
# draft. Shared drafts read the newest version of a language, so the versions the
# released code wrote must be the ones the studio opens (0639).
echo "== owner state: a page in review and a live page with a waiting draft =="
work=$(drush php:eval '
  $s = \Drupal::entityTypeManager()->getStorage("node");
  $step = function ($id, $title, $state) use ($s) {
    $n = $id ? $s->loadRevision($s->getLatestRevisionId($id)) : $s->create(["type" => "aincient_page", "uid" => 1]);
    if ($title) { $n->setTitle($title); }
    $n->set("moderation_state", $state); $n->setNewRevision(TRUE); $n->save();
    return $n->id();
  };
  $r = $step(0, "In review", "draft"); $step($r, NULL, "needs_review");
  $l = $step(0, "Live", "published"); $step($l, "Waiting", "draft");
  print "WORK=$r,$l";
' 2>/dev/null | sed -n 's/.*WORK=\([0-9]*,[0-9]*\).*/\1/p' | tail -1)
[ -n "$work" ] || bad "could not seed the pages in work"
ok "pages in work: $work"

# A brand of the owner's own. It must stay live as it is, and then be edited in a
# shared draft like any page (0671).
echo "== owner state: a brand of their own =="
brand=$(drush php:eval '
  \Drupal::service("aincient_pages.brand")->update(["brand_primary" => "#123456"]);
  \Drupal::service("aincient_pages.site_identity")->update(["name" => "Kept Ltd"], "");
  print "BRAND=" . \Drupal::service("aincient_pages.brand")->tokens()["brand_primary"];
' 2>/dev/null | sed -n 's/.*BRAND=//p' | tail -1)
[ "$brand" = "#123456" ] || bad "could not seed a brand (got '$brand')"
ok "brand set"

# A page in two languages with a reusable block on it, and a role of the owner's
# own with somebody in it (the three things an owner adds that no other step has).
echo "== owner state: a translated page with a reusable block, and a role of their own =="
mine=$(drush php:eval '
  \Drupal\language\Entity\ConfigurableLanguage::createFromLangcode("de")->save();
  $c = \Drupal::getContainer();
  $c->get("account_switcher")->switchTo(\Drupal\user\Entity\User::load(1));
  $blocks = $c->get("aincient_pages.block_store");
  $block = $blocks->store(["title" => "Shared call", "sections" => [["component" => "cta", "props" => ["heading" => "Call the kept shop", "cta_label" => "Go", "cta_url" => "/"]]]]);
  $blocks->publish((string) $block);
  $pages = $c->get("aincient_pages.store");
  $id = $pages->store(["type" => "landing", "title" => "Opening hours", "sections" => [
    ["component" => "hero", "props" => ["variant" => "centered", "heading" => "Open every day"]],
    ["component" => "block", "props" => ["ref" => (string) $block]],
  ]]);
  if ($pages->publish($id) === NULL) { print "MINE=en refused"; return; }
  $de = $pages->loadLatest($id)["schema"];
  $de["title"] = "Zeiten"; $de["sections"][0]["props"]["heading"] = "Immer offen";
  if ($pages->publish($id, $de, "de") === NULL) { print "MINE=de refused"; return; }
  \Drupal\user\Entity\Role::create(["id" => "shop_staff", "label" => "Shop staff"])->grantPermission("access content")->grantPermission("access user profiles")->save();
  \Drupal\user\Entity\Role::load("content_editor")->grantPermission("access user profiles")->save();
  $u = \Drupal\user\Entity\User::create(["name" => "staff", "mail" => "staff@example.com", "status" => 1]); $u->addRole("shop_staff"); $u->save();
  print "MINE=$id," . $u->id();
' 2>&1 | sed -n 's/.*MINE=//p' | tail -1)
case "$mine" in [0-9]*,[0-9]*) ;; *) bad "could not seed the translated page, block and role: '$mine'" ;; esac
page="${mine%,*}"; staff="${mine#*,}"
drush php:eval '\Drupal::service("router.builder")->rebuild();' >/dev/null 2>&1 || true
reads() {   # <path>: which of the four texts a visitor reads there
  local html; html=$(curl -sL "http://localhost:${HTTP_PORT}$1" 2>/dev/null || true)
  for t in "Open every day" "Immer offen" "Call the kept shop"; do grep -q "$t" <<<"$html" && printf '%s|' "$t"; done
}
[ "$(reads "/node/$page")" = "Open every day|Call the kept shop|" ] || bad "the page before the upgrade reads '$(reads "/node/$page")'"
[ "$(reads "/de/node/$page")" = "Immer offen|Call the kept shop|" ] || bad "the German page before the upgrade reads '$(reads "/de/node/$page")'"
ok "page $page in two languages with a block; account $staff with a role of its own"

echo "== upgrade onto the CANDIDATE image ($NEW_IMAGE), same DB volume =="
"${COMPOSE[@]}" exec -T app sh -c 'rm -f /shared/converge.result' >/dev/null 2>&1 || true
AINCIENT_IMAGE="$NEW_IMAGE" "${COMPOSE[@]}" up -d --force-recreate app >/dev/null

r=$(await_converge)
if [ "$r" != "ok" ]; then
  echo "---- converge log (upgrade boot) ----"
  "${COMPOSE[@]}" logs --tail 200 app || true
  bad "upgrade from $old_version did not converge (converge.result='${r:-<none>}')"
fi
ok "upgrade from the released baseline converged healthy"
"${COMPOSE[@]}" logs app 2>/dev/null | found "WARN: front page returns HTTP 403 because \"Draft home\"" \
  || bad "the upgrade log does not name the draft front page"
ok "the draft front page was a warning, not a rollback (0562)"

# THE assertion: the site now matches the config/sync this image shipped. A
# migration that half-ran, or a post_update that skipped a workflow it could not
# find, shows up here as a difference even when converge reported ok.
status=$(drush config:status --format=string 2>/dev/null || true)
if [ -n "$(printf '%s' "$status" | tr -d '[:space:]')" ]; then
  echo "---- config:status ----"
  printf '%s\n' "$status"
  bad "the upgraded site does not match config/sync"
fi
ok "config:status clean — the site matches the config/sync it shipped with"

# The pages were made ready for shared drafts, and both open at the version they were left at.
got=$(drush php:eval '
  $s = \Drupal::entityTypeManager()->getStorage("node");
  $out = [(int) \Drupal::service("aincient_core.shared_drafts_preparation")->done(), count(\Drupal::service("router.route_provider")->getRoutesByNames(["aincient_core.drafts.open"]))];
  foreach (['"$work"'] as $id) {
    $n = $s->loadRevision(\Drupal::service("revision_graph.lineage")->head((int) $id, "en"));
    $out[] = $n->label() . ":" . $n->get("moderation_state")->value;
  }
  print "DRAFTS=" . implode("|", $out);
' 2>&1 | sed -n 's/.*DRAFTS=//p' | tail -1)
[ "$got" = "1|1|In review:needs_review|Waiting:draft" ] || bad "shared drafts after the upgrade: '$got'"
ok "ready for shared drafts; the page in review and the waiting draft open where they were left"

# The owner's brand is still live, opens as a draft, and a person's Publish records it.
got=$(drush php:eval '
  $c = \Drupal::getContainer();
  $live = fn() => $c->get("aincient_pages.brand")->tokens()["brand_primary"] . "," . $c->get("aincient_pages.site_identity")->guidelines()["name"];
  $out = [$live()];
  $me = \Drupal\user\Entity\User::load(1);
  $c->get("account_switcher")->switchTo($me);
  $brand = new \Drupal\aincient_core\WorkingCopy\WorkingCopyTarget("brand", "site");
  $open = $c->get("aincient_core.drafts.store")->open($brand, 1);
  $about = ["channel" => $c->get("aincient_core.drafts.channels")->open(1, "person", "editor"), "draft" => $open["draft"]];
  $send = function (array $op) use ($c, $me, $brand, $about) {
    $stored = $c->get("aincient_core.drafts.intake")->accept(new \Drupal\aincient_core\WorkingCopy\Access\DraftSender($me), $brand, $op + $about);
    if (!$stored->isStored()) { return $stored->refusal->reason; }
    $c->get("aincient_core.drafts.processor")->process($brand);
    return $c->get("aincient_core.drafts.answers")->answer($stored->op)["changes"][0]["result"] ?? "?";
  };
  $out[] = $send(["seq" => 1, "base_version" => $open["version"], "format" => $open["format"], "changes" => [["op" => "set_tokens", "tokens" => ["brand_primary" => "#654321"]]]]);
  $out[] = $live();
  // Publish names the list that was looked at: this version of the draft, against this live brand.
  $shown = ["version" => (int) $c->get("aincient_core.drafts.store")->open($brand, 1)["version"], "page" => $c->get("aincient_brand.draft_lifecycle")->fingerprint($brand)];
  $out[] = $send(["seq" => 2, "kind" => "record", "shown" => $shown]);
  $out[] = $live();
  print "BRAND=" . implode("|", $out);
' 2>&1 | sed -n 's/.*BRAND=//p' | tail -1)
[ "$got" = "#123456,Kept Ltd|done|#123456,Kept Ltd|done|#654321,Kept Ltd" ] || bad "the brand after the upgrade: '$got'"
ok "the owner's brand stayed live, was edited in a shared draft and published"

[ "$(reads "/node/$page")" = "Open every day|Call the kept shop|" ] || bad "the page after the upgrade reads '$(reads "/node/$page")'"
[ "$(reads "/de/node/$page")" = "Immer offen|Call the kept shop|" ] || bad "the German page after the upgrade reads '$(reads "/de/node/$page")'"
got=$(drush php:eval '
  $c = \Drupal::getContainer();
  $c->get("account_switcher")->switchTo(\Drupal\user\Entity\User::load(1));
  $out = [];
  foreach (["en", "de"] as $lang) {
    $open = $c->get("aincient_core.drafts.store")->open(new \Drupal\aincient_core\WorkingCopy\WorkingCopyTarget("page", "'"$page"'", $lang), 1);
    $out[] = empty($open["draft"]) ? "no draft" : "draft";
  }
  print "OPENS=" . implode("|", $out);
' 2>&1 | sed -n 's/.*OPENS=//p' | tail -1)
[ "$got" = "draft|draft" ] || bad "the translated page after the upgrade opens as: '$got'"
ok "the translated page and its block read as before, and both languages open as shared drafts"

# The owner's own role stays with its account and permissions, and ours keeps what
# the owner added to it (0677, 0684).
got=$(drush php:eval '
  $u = \Drupal\user\Entity\User::load('"$staff"');
  $r = \Drupal\user\Entity\Role::load("shop_staff"); $e = \Drupal\user\Entity\Role::load("content_editor");
  $has = fn($role) => $role && $role->hasPermission("access user profiles") ? "kept" : "lost";
  print "ROLE=" . $has($r) . "," . ($u && $u->isActive() && $u->hasRole("shop_staff") ? "in it" : "not in it") . "," . $has($e);
' 2>&1 | sed -n 's/.*ROLE=//p' | tail -1)
[ "$got" = "kept,in it,kept" ] || bad "roles after the upgrade: '$got' (own role, its account, permission added to ours)"
ok "the owner's own role, its account and a permission added to ours are kept"
# A right the release gives to our roles arrives in them, and only in them (0676).
got=$(drush php:eval '
  $out = [];
  foreach (["content_editor", "content_reviewer", "shop_staff"] as $id) { $out[] = \Drupal\user\Entity\Role::load($id)->hasPermission("edit any block media") ? "may" : "may not"; }
  print "BLOCKS=" . implode(",", $out);
' 2>&1 | sed -n 's/.*BLOCKS=//p' | tail -1)
[ "$got" = "may,may,may not" ] || bad "editing blocks after the upgrade: '$got' (editor, reviewer, own role)"
ok "editors and reviewers may edit blocks; the owner's own role was not touched"
got=$(drush config:status --format=list 2>&1) || bad "config:status failed: $got"
got=$(grep "user\.role\." <<<"$got" || true)
[ -z "$got" ] || bad "the next import would change roles again: $got"
ok "the next import leaves the roles alone"

# Config that a release DELETES has to actually go. cim processes deletes before
# creates and updates, so a retired node type is removed while workflows still
# declare it as a dependency; this asserts nothing cascaded the dependents away.
orphans=$(drush php:eval \
  'print implode(",", \Drupal::entityQuery("flowdrop_workflow")->accessCheck(FALSE)->execute());' \
  2>/dev/null || true)
for wf in aincient_operator_agent_loop aincient_pages_agent aincient_audit_agent \
          aincient_chrome_agent aincient_image_agent brand_studio; do
  case ",$orphans," in
    *",$wf,"*) ;;
    *) bad "workflow '$wf' did not survive the upgrade (a dependency removal cascaded?)" ;;
  esac
done
ok "all six agent workflows survived the config deletes"

# Every route THIS build declares has to exist at runtime, not just on disk.
#
# Drupal >= 11.4 parses *.routing.yml through the `file_parsing` cache bin, which
# survives cache clears by design and invalidates on filemtime alone — and the
# image stamps a fixed mtime for reproducible layers, so across an image swap a
# changed routing.yml looks unchanged and the site keeps the OLD image's parse.
# v0.8.2 shipped that way: aincient_onboarding.refresh_recommendations existed in
# the file, was absent from the router, and every console page load by an admin
# threw RouteNotFoundException from the code that links to it. converge.sh now
# truncates the bin; this asserts the outcome rather than the mechanism, so it
# also catches the next cache that pins a stale parse.
#
# Scoped to OUR modules (both tiers: custom and studio) on purpose: contrib and core legitimately remove routes
# during the ALTER pass (unmet _module_dependencies, views, rest), so a whole-site
# comparison would fail on routes that are absent by design.
missing=$(drush php:eval '
$dirs = array_filter(
  \Drupal::service("module_handler")->getModuleDirectories(),
  fn($d) => str_contains($d, "/modules/custom/") || str_contains($d, "/modules/studio/")
);
$discovery = new \Drupal\Core\Discovery\YamlDiscovery("routing", $dirs);
$provider = \Drupal::service("router.route_provider");
$missing = [];
foreach ($discovery->findAll() as $routes) {
  unset($routes["route_callbacks"]);
  foreach (array_keys($routes) as $name) {
    try { $provider->getRouteByName($name); }
    catch (\Throwable $e) { $missing[] = $name; }
  }
}
print implode(",", $missing);' 2>/dev/null || true)
if [ -n "${missing//[[:space:]]/}" ]; then
  bad "routes this build declares are missing from the router after the upgrade: $missing"
fi
ok "every route our modules declare resolves after the upgrade (no stale parsed-YAML cache)"

# The owner publishes the draft front page: the front door must now open.
drush php:eval '
  $n = \Drupal\node\Entity\Node::load('"$draft_front"');
  $n->set("moderation_state", "published");
  $n->save();
' >/dev/null 2>&1 || bad "could not publish the draft front page"
code=$(curl -s -o /dev/null -w '%{http_code}' "http://localhost:${HTTP_PORT}/" 2>/dev/null || true)
[ "$code" = "200" ] && ok "front door serves 200 after the upgrade (front page published)" \
  || bad "front door returned '$code' after the upgrade"

echo "== PASS: a released appliance upgrades to this build =="
