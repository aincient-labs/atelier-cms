#!/usr/bin/env bash
#
# Shared drafts from before their tables knew documents of any kind (0648) and
# formats (0649), on real Docker (0528). No release has them: this is a site on
# a build of main in between, with work in it. The upgrade must keep
#   1. an open draft with its versions,
#   2. a change that was still waiting: it goes in afterwards,
#   3. a locked draft with work never saved as a version.
#
#   OLD_IMAGE=atelier-cms:before-layers NEW_IMAGE=atelier-cms:candidate bash $0
# OLD_IMAGE is built from cms efa1cf3e.
set -euo pipefail
. "$(dirname "$0")/found.sh"

DOCKER_DIR="$(cd "$(dirname "$0")/.." && pwd)"
OLD_IMAGE="${OLD_IMAGE:-atelier-cms:before-layers}"
NEW_IMAGE="${NEW_IMAGE:-atelier-cms:candidate}"
HASH_SALT="draftstables-$(openssl rand -hex 16)"
export HASH_SALT
export HTTP_PORT="${HTTP_PORT:-8087}"
COMPOSE=(docker compose -p atelier-draftstables -f "$DOCKER_DIR/compose.yaml")

ok()  { printf '  \033[32mok\033[0m   %s\n' "$*"; }
bad() { printf '  \033[31mFAIL\033[0m %s\n' "$*"; exit 1; }
cleanup() { "${COMPOSE[@]}" down -v >/dev/null 2>&1 || true; }
trap cleanup EXIT
drush() { "${COMPOSE[@]}" exec -T app /opt/drupal/vendor/bin/drush --root=/opt/drupal/web "$@"; }
converged() {
  local r=''
  for _ in $(seq 1 240); do
    r=$("${COMPOSE[@]}" exec -T app sh -c 'cat /shared/converge.result 2>/dev/null' 2>/dev/null || true)
    case "$r" in ''|restoring) sleep 2 ;; *) break ;; esac
  done
  [ "$r" = ok ] || { "${COMPOSE[@]}" logs --tail 120 app; bad "$1: converge.result='${r:-<none>}'"; }
}
# What a script says after "GOT="; all of it when it says nothing.
got() { local out; out=$(drush php:eval "$1" 2>&1) || true; printf '%s\n' "$out" | sed -n 's/.*GOT=//p' | tail -1 | grep . || printf '%s' "$out"; }

echo "== a site from before ($OLD_IMAGE) =="
cleanup
AINCIENT_IMAGE="$OLD_IMAGE" "${COMPOSE[@]}" up -d >/dev/null 2>&1
converged "install"
drush aincient:shared-drafts | found 'are on\.' || bad "shared drafts are not on"

seeded=$(got '
  use Drupal\aincient_core\WorkingCopy\Access\DraftSender;
  use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
  $me = \Drupal\user\Entity\User::load(1);
  \Drupal::service("account_switcher")->switchTo($me);
  $s = fn($n) => \Drupal::service("aincient_core.drafts.$n");
  $channel = $s("channels")->open(1, "person", "editor");
  $ids = [];
  foreach (["open", "locked"] as $i => $what) {
    $ids[] = $id = (string) \Drupal::service("aincient_pages.store")->saveDraft(["type" => "landing", "title" => "Page $what", "sections" => [["component" => "cta", "props" => ["heading" => "One"]], ["component" => "cta", "props" => ["heading" => "Two"]]]])["node_id"];
    $target = new WorkingCopyTarget("page", $id, "en");
    $draft = $s("store")->open($target, 1)["draft"];
    $s("intake")->accept(new DraftSender($me), $target, ["channel" => $channel, "seq" => $i + 1, "draft" => $draft, "base_version" => 1, "changes" => [["op" => "update_section", "index" => 0, "props" => ["heading" => "Applied $what"]]]]);
    $s("processor")->process($target);
    if ($what === "locked") { $s("store")->end($draft, 1, "For the test"); }
  }
  $target = new WorkingCopyTarget("page", $ids[0], "en"); $draft = $s("store")->open($target, 1)["draft"];
  $s("intake")->accept(new DraftSender($me), $target, ["channel" => $channel, "seq" => 3, "draft" => $draft, "base_version" => 2, "changes" => [["op" => "update_section", "index" => 1, "props" => ["heading" => "Waiting"]]]]);
  $count = fn($t, $w = "1 = 1") => \Drupal::database()->query("SELECT COUNT(*) FROM {" . $t . "} WHERE $w")->fetchField();
  print "GOT=" . implode(",", [...$ids, $count("aincient_draft"), $count("aincient_draft_version"), $count("aincient_op", "state = \x27queued\x27"), (int) \Drupal::database()->schema()->fieldExists("aincient_draft", "nid")]) . "\n";')
[[ "$seeded" =~ ^([0-9]+),([0-9]+),2,4,1,1$ ]] || bad "seeding: $seeded"
open=${BASH_REMATCH[1]} locked=${BASH_REMATCH[2]}
ok "page $open with an open draft and a waiting change, page $locked with a locked draft; the old tables"

echo "== upgrade onto $NEW_IMAGE, same volumes =="
"${COMPOSE[@]}" exec -T app rm -f /shared/converge.result
AINCIENT_IMAGE="$NEW_IMAGE" "${COMPOSE[@]}" up -d --force-recreate app >/dev/null 2>&1
converged "upgrade"
ok "converged"
[ -z "$(drush config:status --format=string 2>/dev/null | tr -d '[:space:]')" ] || bad "config:status is not clean"
ok "config:status clean"

after=$(got '
  $db = \Drupal::database();
  print "GOT=" . implode("|", [
    (int) $db->schema()->fieldExists("aincient_draft", "nid"),
    $db->query("SELECT COUNT(*) FROM {aincient_draft}")->fetchField(),
    $db->query("SELECT string_agg(DISTINCT format, \x27+\x27) FROM {aincient_draft}")->fetchField(),
    $db->query("SELECT string_agg(DISTINCT format, \x27+\x27) FROM {aincient_op}")->fetchField(),
    $db->query("SELECT string_agg(kind || \x27/\x27 || name || \x27/\x27 || variant, \x27+\x27 ORDER BY id) FROM {aincient_draft_document}")->fetchField(),
  ]) . "\n";')
case "$after" in
  "0|2|page/1|page/1|page/$open/en+page/$locked/en" | "0|2|page/1|page/1|page/$locked/en+page/$open/en") ;;
  *) bad "the tables after the upgrade: $after" ;;
esac
ok "both drafts are there, named and in the format page/1"

text=$(got '
  use Drupal\aincient_core\WorkingCopy\Access\DraftSender;
  use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
  $me = \Drupal\user\Entity\User::load(1);
  \Drupal::service("account_switcher")->switchTo($me);
  $s = fn($n) => \Drupal::service("aincient_core.drafts.$n");
  $texts = fn($d) => implode(",", array_map(fn($x) => $x["props"]["heading"], $d["sections"]));
  $target = new WorkingCopyTarget("page", "'"$open"'", "en");
  $s("processor")->process($target);
  $opened = $s("store")->open($target, 1);
  $s("intake")->accept(new DraftSender($me), $target, ["kind" => "record", "channel" => $s("channels")->open(1, "person", "editor"), "seq" => 1, "draft" => $opened["draft"]]);
  $s("processor")->process($target);
  $old = \Drupal::database()->query("SELECT d.id, d.version FROM {aincient_draft} d JOIN {aincient_draft_document} t ON t.id = d.document WHERE t.name = \x27'"$locked"'\x27")->fetchObject();
  print "GOT=" . implode("|", [$texts($opened["document"]), $texts(\Drupal::service("aincient_pages.store")->loadLatest("'"$open"'")["schema"]), $texts($s("store")->document((int) $old->id, (int) $old->version))]) . "\n";')
[ "$text" = "Applied open,Waiting|Applied open,Waiting|Applied locked,Two" ] || bad "the words after the upgrade: $text"
ok "the waiting change went in, the draft was saved as a version, the locked one kept its words"

echo "== PASS: drafts from before the new tables come along =="
