# AIncient as a self-converging appliance

AIncient ships as a **versioned container image**. The image *is* the product and
the unit of versioning — getting the next AIncient means pulling the next image
tag and letting the site heal itself. This is the Drupal equivalent of how
Discourse, GitLab Omnibus, and Ghost are delivered.

## The split that makes it work

| | Lives in | Survives an upgrade? |
| --- | --- | --- |
| **Code** (Drupal core, `aincient_*`, contrib, vendor) | the **image**, frozen at build | replaced wholesale by the new image |
| **State** (database, files, secrets) | **volumes / env** | yes — this is the only thing that persists |

Because code is immutable in a running container, **Drupal cannot upgrade its own
code** — new PHP only arrives as a new image + restart. Everything else (schema +
config migration) the site does to *itself*.

## The edge: one published port

`compose.yaml` publishes a single port — the **`edge`** service (nginx, rule in `edge.conf`). When
`private/frozen/current` points at a snapshot (Freeze & Live, `drush aincient:freeze`), an anonymous
GET/HEAD is answered from those files and a miss is the snapshot's own `404.html` — PHP never runs
for visitors. A Drupal session cookie, a console/Drupal-owned path (`/atelier /user /api /session
/admin /system`), any other method, a dotfile or a `.php` path proxies to `app`; with no symlink
(Live) everything does. While `app` restarts on an upgrade, frozen pages stay up and everyone else
sees a 503 "Atelier is starting" page. `app` publishes nothing and trusts the edge's `X-Forwarded-*`
(`AINCIENT_REVERSE_PROXY=1`). The Apache vhost in the image carries the same rule as a fallback for
image-only runs. `install.sh` and the Manager (`stack.rs`) write byte-identical copies of
`compose.yaml` + `edge.conf`; change all three together.

### Cache headers

The image enables `mod_expires`, so core's `web/.htaccess` expiry policy applies: static
assets get a 1-year `Cache-Control`/`Expires`, and aggregated CSS/JS under
`sites/default/files/{css,js}` are additionally marked `immutable` (content-addressed,
hashed filenames). Pages routed through `index.php` are never expiry-cached — core's own
`ExpiresActive Off` for `.php` keeps them off this path.

## Converge: the site heals itself

`converge.sh` runs on **every** container start (via `entrypoint.sh`) and is
idempotent:

- **Empty database** → fresh install from the baked-in [`config/sync`](../config/sync)
  (`drush site:install minimal --existing-config`), then seed the branded homepage
  (`aincient_demo`). This — not the [`aincient` recipe](../recipes/aincient) — is the
  appliance's desired state: config/sync ships the full site incl. the branded
  `aincient_theme` as the default front end, whereas the recipe leaves Olivero default +
  unbranded and is now **dev/demo-only**. See `.dev` DECISIONS 2026-06-16.
- **Existing database, site bootstraps** → **snapshot** → invalidate the caches an
  image swap makes stale (extension paths, and the parsed-YAML bin — see below) →
  `drush updatedb` (runs this image's `hook_update_N` / `hook_post_update`) →
  `drush config:import` (re-asserts this image's `config/sync`) → `cache:rebuild` →
  **health check** → **roll back to the snapshot** if anything fails. The health
  check (`healthcheck.sh`, also the image's Docker `HEALTHCHECK`) fails only for what
  the upgrade can have broken: a front page that refuses visitors because the owner
  never published it (403) or deleted it (404) is a `[health] WARN:`, not a failure;
  a fresh install is strict (`AINCIENT_HEALTH_STRICT_FRONT=1`). DECISIONS 0562.
- **Existing database, already converged by this very build** (a restart, a host
  reboot, a resting site woken by the Atelier engine) → **restart**: only the
  missing-code check, packs and (when the environment names some) credential seeds
  run; no snapshot, updates, import, rebuild or health gate, because none would change
  anything. "This very build" is the content hash the Dockerfile writes to
  `/etc/atelier/build-fingerprint` (code, config, recipes, these scripts), recorded in
  State (`aincient.appliance_converged`) only after a converge succeeds — so any new
  image, a restored or rolled-back database from another build, or a dev stack with
  mounted pack sources always gets the full upgrade. `AINCIENT_FAST_RESTART=0` turns it
  off. It saves ~20 s per start on a 2-vCPU server (C-03, wake under 20 s). A consequence:
  a hand edit to non-ignored config is no longer reset by a plain restart, only by the
  next image.
- **Existing database, site cannot bootstrap** → **refuse.** Nothing is installed,
  nothing is migrated, the database is not touched, and `converge.result` is
  `missing-code` (when a module's code is gone — the usual cause, named in the log)
  or `unbootable`. The updater sidecar re-pins the previous image on either.

**Three states, and the branch turns on "is the database empty?"** — never on "can
Drupal boot?", which is a different question that happens to share an answer only on
a healthy site. Reading the second as the first is what destroyed a user's site on
2026-08-06 (DECISIONS 0348/0349): a populated database whose site could not boot was
read as "no site here" and reinstalled over, reported `ok`, and repeated on every
restart — so restored snapshots were destroyed too. `site:install` is now reachable
only from a database proven empty, and asserts that again on entry.

So restarting on a new image *is* the upgrade — there is no separate migrate step to
remember, and a failed upgrade leaves the previous database intact.

### An update that is cut off

A container can be killed at any moment (a reboot, `docker stop`, too little memory).
Before the first change, converge writes a **note** to the private volume
(`private/converge.note`: the backup and the old version) and the same
token into the database (State `aincient.appliance_updating`; the recorded version and build
fingerprint are taken out with it). At the next start:

- **Note and token agree** → the update was cut off: the backup is put back, then the update
  starts again from it. No new backup is taken.
- **They don't** (the backup is back, a person restored a database, or an older release ran
  since and wrote its own version) → the note is dropped; nobody's later work is lost for an
  old backup.

The backup has a second name while it is needed (`unfinished-…`, and `first-try-…` until an
update works), which no older release's clean-up touches. Two converges never run at once
(`private/converge.lock`).

A restore is **one transaction that stops at the first error** and compares the number of
tables; its `COMMIT` is sent only after the whole backup was read, so the database is always whole: the backup, or what it was before. When it cannot
be done, the result stays `restoring`, the log names the backup, and every start tries again.

- **No room for the backup** → `no-snapshot`: nothing is changed, the log says how many MB
  are missing.
- **An emptied database beside backups** → `backups-exist`: never a new install. Emptied, not
  new: it still has the `vector` extension. A new database volume gets a new site, as Manager's
  restore onto one needs, and the newest backup is kept as `site-before-*`.
- **Somebody else's restore that was cut off** (an older release's rollback, Manager's) leaves
  all tables and only some rows, and no note. A database whose `users` table has no primary key
  is such a half: `backups-exist`, nothing is changed, the log lists the backups and the steps.
  Which backup it was to be cannot be known here.
- **Maintenance mode the owner switched on** is off during the health check and on again
  after it.

Test: `docker/tests/update-cut-off.sh` (real Docker, killed at every step).

Pre-upgrade snapshots land in `private/snapshots/pre-converge-<UTC timestamp>.sql.gz`,
the newest `AINCIENT_SNAPSHOT_KEEP` (default 5) retained. They used to share one fixed
filename, so during an incident — exactly when restarts come in bursts — each attempt
overwrote the copy taken before the previous one.

### Two caches an image swap makes stale, and why `cache:rebuild` isn't enough

The database is a mounted volume that outlives the image, so it carries caches
describing the code of the image that wrote them. Two of those cannot be fixed by a
normal cache clear, so converge drops both **pre-bootstrap** — before anything loads
the container:

- **Extension paths** (`cache_container`, `system.module.files` state). Drupal resolves
  a module's path once, at container-compile time, and persists it. A release that
  MOVES a module on disk would otherwise load the old path and fatal before `updatedb`
  could run. This is not hypothetical: flowdrop moved from `modules/contrib` to
  `modules/engine`.
- **Parsed YAML** (the `file_parsing` bin: every `*.routing.yml` and `*.libraries.yml`).
  Since 11.4 Drupal reads these through `YamlCacheCollector`, and core intentionally
  keeps this bin out of the cache-bin registry so it **survives `cache:rebuild`**,
  invalidating on **file mtime** instead. Our image stamps a fixed mtime on every file
  so its layers stay byte-stable across rebuilds, so post-swap a changed YAML file is
  mtime-identical to the old one: core's only signal says "unchanged" and the site keeps
  serving the previous image's parse — new routes and changed asset libraries simply do
  not exist at runtime, permanently. `0.8.2` shipped that way (DECISIONS 0392): a route
  present in the file was absent from the router while the code linking to it threw
  `RouteNotFoundException` on every admin page load. If you ever drop the mtime
  normalisation in the `Dockerfile`, this truncate becomes redundant — until then it is
  load-bearing, and each side's comment says so.

> **The migration engine is still Drupal's.** Converge doesn't replace
> `hook_update_N` — it automates invoking it and wraps it in a snapshot + health
> gate. Schema/data changes ride in `hook_update_N` / `hook_post_update`.

### The upgrade floor — how far back a release can migrate

`hook_update_N` migrates forward from any older state, right up until a release
**deletes the code an older site still needs**. Uninstalling a module is the case
that bites: the update that uninstalls `drupal/ai` has to run while `drupal/ai` is
still in the image, so the release that finally drops it from `composer.json`
cannot perform that uninstall — it can only migrate sites that already did.

Each image therefore **declares the oldest version whose database it will migrate**,
in [`upgrade-floor`](upgrade-floor) (one bare `X.Y.Z`; its header documents when to
raise it). One file, read twice:

| Carrier                             | Read by                             | Purpose                          |
| ----------------------------------- | ----------------------------------- | -------------------------------- |
| `/etc/atelier/upgrade-floor` (file) | `converge.sh`, inside the container | **enforcement**                  |
| `dev.atelier.upgrade.min-from` (OCI label) | the manager, **from the registry** | **planning, before pulling** |

(A third label, `dev.atelier.extensions`, carries the non-core extensions the image ships — the
same registry-before-pull idea applied to the *other* refusal below.)

The label is stamped by the release workflow *from the file*, so the enforced floor
and the advertised one can't disagree.

**Raising it is gated.** The release lane's `Upgrade floor` job
(`tools/lane/floor.sh`, decisions 0566, 0578; source in `release/atelier-overlay/tools/lane/`)
judges every site that can reach the candidate: one on a released version from the floor to
the previous release (the newest `vX.Y.Z` tag on the candidate's own line, so a `security/X.Y`
patch compares with the previous patch). It blocks the release when:

- the floor went **down** from the previous release's;
- an extension (module, theme, profile) listed in `core.extension` of **any release from the
  floor on**, or of the candidate, has **no code in the candidate**. The list of what the
  candidate carries comes from the same `composer install --no-dev` the image runs, read without
  `tests/` dirs. This catches our modules, dropped packages, a submodule a contrib bump removed
  and a core module a core major removed; an extension never installed from the floor on (Tome)
  goes freely;
- an update function deleted since the previous release is not shipped by the floor release;
- the floor is not a released version, or anything it must read is unreadable (never a silent
  pass).

No earlier tag: skipped. The gate verdict shows the floor and the releases checked.

**Enforcement.** On upgrade, converge compares the floor against
`aincient.appliance_version` — the version State records after every successful
converge — and if the site is older it **refuses before touching the database**,
naming the version to go through. Nothing is migrated, so running the previous
image again is a clean revert. Recorded as `converge.result=too-old`, which the
[updater sidecar](#one-click-upgrade-the-updater-sidecar) treats like any other bad
outcome and re-pins the previous image for.

A site with **no** recorded version (it converged before this recording existed)
warns and proceeds under the snapshot rather than being refused — refusing every
unrecorded site would strand installs that are perfectly current.

**Edge builds are gated too, since 2026-08-06.** A rolling build is stamped
`<last release tag>+edge.<sha7>` (e.g. `v0.5.1+edge.a1b2c3d`) and `release_version()`
strips the build metadata, so it compares as `0.5.1` — truthful (it contains everything
0.5.1 shipped) and conservative (unreleased work on top counts for nothing). The older
`edge+<sha>` stamp had no position in the version order, so no floor could gate the
population most exposed to one; those installs still read as unverifiable, and still
proceed under the snapshot. See `plans/channel-hardening.md`.

### The other refusal: code this image no longer ships

The floor compares **versions**, and a version is the wrong instrument for this: a release can
drop a module at any point in the version order, and the site that has it installed is at no
particular version. So converge runs a second, version-free check. (It is also what covered
`edge` installs entirely before their stamps became comparable.)

If a module is **installed** but its code isn't in the image, Drupal cannot boot: it resolves
every installed extension's path when the service container is compiled and fatals on the
missing one, long before `updatedb` or `cim` could uninstall it. Converge reads the installed
set out of `core.extension` (with `sql:query` — **bootstrap-free by necessity**, since the very
condition it detects is what makes bootstrapping impossible) and compares it against the
`*.info.yml` files on disk. Anything installed and absent → refuse before the snapshot, naming
the modules, `converge.result=missing-code`.

Themes count too; they fail the same way for the same reason. An unreadable or empty answer is
**unknown**, never "nothing is installed" — it warns and stands aside, because the snapshot and
rollback are still there.

This is what protects a site that never ran the `drupal/ai` uninstall from the release that
dropped those packages, and it generalises: every future release that removes a module is
covered without anyone predicting which one. It runs **before the branch decision** — a site in
this condition cannot boot, so a check that only ran on the upgrade branch was unreachable in
the case it exists for. That was root cause 2 of the 2026-08-06 data loss (DECISIONS 0353).

**The manager asks the same question first, from outside.** Images stamp the non-core extensions
they ship as `dev.atelier.extensions`, a registry-readable label, and the manager diffs it against
the site's installed set **before pulling** — so the answer arrives as "uninstall these two modules
first", on the version that still has them, instead of as a refusal at boot. The label excludes
core and is absent on older images, so converge's filesystem check stays the authority; the label
is the early warning.

A **derived client image** (a component pack baked on top of ours — the `atelier-pack-template`
reference pipeline) must re-stamp this label: inheriting the base value would advertise a
pack-less list, and the diff would read every update as dropping the pack. The template's CI
collects the list out of its own built image exactly the way our release workflow does, and its
Dockerfile stamps an empty label on plain local builds — "unknown", never "ships nothing".

**Planning.** Enforcement alone leaves the operator to work the route out by hand,
so `atelier app update` reads these labels from the registry (no pull), walks them
backwards until it finds a version this install satisfies, and offers to apply the
hops in order — `0.1.1 → 0.3.0 → 0.4.0`. See the manager's README.

### A new db image under old data: indexes rebuilt on a collation change

Postgres sorts text with the db image's glibc and records each database's collation version.
When the `db` image moves to a different C library (pg16 bookworm → pg16-trixie, glibc 2.36 →
2.41, scan #86), indexes built under the old one can disagree with the new sort order.
`refresh_collation_versions` runs on **every** start, fast restarts included (the db image can
change while the app image doesn't): on a mismatch it runs `REINDEX DATABASE`, then
`ALTER DATABASE … REFRESH COLLATION VERSION` for each affected database. A failed reindex
warns and leaves the version stale, so the next start retries. The Manager moves an existing
install's `db` image only after an update, once the running app's converge has this step.

### Config on update — site-owned config is never clobbered

On upgrade converge runs `drush config:import`, so a release ships config changes
(new studios, fields, flows, block placements) **without** hand-writing a
`hook_post_update` for each. This is safe because **`config_ignore`** fences off the
config objects a site owns — `cim` never imports over them:

| Ignored config object                                            | What the site owns                       |
| ---------------------------------------------------------------- | ---------------------------------------- |
| `system.site`                                                      | site name, slogan, mail, front page      |
| `aincient_core.model_roles`                                        | role → provider:model bindings + default |
| `aincient_core.pricing`                                            | the owner's own model rates (Model rates) |
| `aincient_core.model_preferences`                                  | models this site prefers / avoids        |
| `aincient_chat.settings:disabled_studios` (one key)                | which studios are switched off           |
| `aincient_pages.brand` / `.chrome` / `.identity`                   | the site's look, chrome and identity     |
| `aincient_mail.settings`                                           | transport + sender identity              |
| `language.entity.*` / `language.negotiation`                       | which languages exist, and how they route |

(See [`config/sync/config_ignore.settings.yml`](../config/sync/config_ignore.settings.yml).
Our suggested rates are not config: they ship in `aincient_core/model-pricing.yml`,
so a release still corrects a wrong rate on every site, while `aincient_core.pricing`
holds only what the owner set and survives upgrades (0305, 0462). A pattern added to
the file is in force on the upgrade that ships it: config_ignore applies the INCOMING
`config/sync` list on import (its default `config_ignore_storage`), so no update hook is
needed. A fresh install (`site:install --existing-config`) does not run config_ignore,
so it still gets every shipped default.
Provider credentials live in Drupal **State** (named by a Key entity), not config,
so they were never at risk — and since the per-vendor `ai_provider_*` modules were
removed there is no per-provider config object left to fence off.)

**Roles** are merged instead of ignored (`aincient_core/src/Hook/OwnRoles.php`, 0684): a role we do not
ship stays as it is; a role we ship gets our permissions and keeps the ones the owner added. So
**taking a permission or a role away needs an update hook** (`user_role_revoke_permissions()`); leaving
it out of `config/sync` changes fresh installs only. Permissions of something that goes away with the
import are left out, or core would refuse the import; those of a component pack come back with the pack.
On development sites the merging is off (`$settings['aincient_keep_roles'] = FALSE`), so `cim` shows what
`config/sync` really says.

Two consequences worth knowing:

- **The ignore is bidirectional** (config_ignore `simple` mode). `drush cex` won't
  capture your local edits to these objects into `config/sync` either, so a
  developer's site name / model picks can never leak into the distribution. To change
  a *shipped default* (what fresh installs get), **hand-edit the YAML** in
  `config/sync` — `cex` won't do it for you.
- **An ignored object is frozen on existing sites.** Adding a new default *inside* one
  (e.g. a new entry in `model_roles`) won't reach an installed site via `cim`. For
  that, fall back to a guarded `hook_post_update` (`if (empty(...)) { … }`) that
  touches only the new key.

Escape hatch: set `AINCIENT_IMPORT_CONFIG=0` to skip the import for a release.

**Removing a module takes two releases, and the first one keeps the code.** `cim`
uninstalls an extension that has left `core.extension` — that part is automatic. But
Drupal needs the module's **code on disk** to uninstall it: `hook_uninstall` has to run,
schema has to be torn down, dependent config has to be removed. So a release that drops
the package *and* the `core.extension` entry in one go leaves an existing site with the
module still enabled in its database and nothing left to uninstall it with. The order is:

1. **This release** — drop it from `core.extension` (and from the recipe), but leave the
   `composer.json` requirement alone. Converge's `cim` uninstalls it cleanly.
2. **A later release** — `composer remove` it, once every install has converged past
   step 1.

This is why `composer.json` still requires `ai` itself, the `ai_provider_*` modules,
`ai_agents`, `ai_observability`, `gemini_provider`, `modeler_api` and
`flowdrop_ai_provider` — none of which anything loads: they are waiting out step 2, and
sit under `extra._uninstalled-pending-removal` so the list is not folklore.

## One-click upgrade: the updater sidecar

Since the console can't restart itself, a small **privileged sidecar** does the
image pull + recreate:

```
console "Upgrade" / chat command   →  writes /shared/upgrade.request
updater sidecar sees the flag      →  records the running image digest
                                   →  docker compose up -d --pull always app
app restarts on the new image      →  entrypoint runs converge.sh
converge reports its outcome       →  writes /shared/converge.result (ok|rolledback|…)
updater reads the result           →  ok: status=done
                                   →  restoring, updating, backups-exist,
                                                  no-database: status=failed, no
                                                  re-pin (the database is neither
                                                  version's, or gone)
                                   →  anything else: RE-PIN app to the previous
                                                  image (kept as atelier-keep/
                                                  <project>:previous; pulled by
                                                  digest if gone), status=failed
```

The sidecar can't trust container-start alone: the app entrypoint starts the
webserver even when converge fails (only a database that does not answer is waited
for, `no-database`). After a rollback, a refusal, an unfinished restore, or any result it
does not know, it serves only a static **maintenance page** (HTTP 503, no
PHP; frozen snapshot and static files still served), because the database is
the previous version's, not this image's (DECISIONS 0562). The outcome is also
written to `/run/atelier/converge.result` inside the container, which is how the
entrypoint decides without `/shared`. While the data is being changed,
`/shared/converge.updating` is there, and the updater waits ten times as long. So the updater reads `converge.result` to
tell a healthy upgrade from a rolled-back one, and on rollback it re-pins the
app to the image it was running before the pull — DB *and* code return to the
last-known good state, not just the DB.

On-brand: the trigger can be a console action — *"update AIncient to the latest
version"* — with `updatedb` progress and the health result streamed back as chat.
The DB/config side is fully doable from inside Drupal; only the image pull needs the
sidecar.

> ⚠️ **Security.** The updater mounts the Docker socket — that is root-equivalent on
> the host. This is an accepted trade-off for a self-hosted appliance (it is exactly
> what Watchtower and Discourse's launcher require), but it must be documented and the
> sidecar kept minimal. Don't expose the updater to the network; it only watches a
> shared volume.

## Distribution image (public GHCR package)

The image is published to a **public GHCR package**: `ghcr.io/aincient-labs/atelier-cms`.
It is **built and published from the public artifact repo** (`aincient-labs/atelier-cms`), not
from the private dev repo — so the package's source is exactly the public tree. The
[`Release image`](../.github/workflows/release.yml) workflow smoke-tests and pushes it —
`:edge` + `:sha-<short>` on every push to `main`, and `:v1.2.3` + `:latest` on a `v*` git
tag. Nothing is pushed unless `smoke.sh` (build → install → upgrade → rollback) passes, and
the pushed image is the exact one smoke validated.

**Pulling:** the package is public, so no auth is needed:

```bash
docker pull ghcr.io/aincient-labs/atelier-cms:latest   # or :v1.2.3 / :edge
```

`dist/compose.yaml`, `install.sh` and the manager's built-in template all default
`AINCIENT_IMAGE` to `ghcr.io/aincient-labs/atelier-cms:latest`, so a plain `up` follows
released versions. Override `AINCIENT_IMAGE` to follow `:edge` or pin one version; the
manager calls those the **stable** and **edge** channels and can move between them
(`atelier app channel …` — see `apps/manager/README.md`). Installs made before releases
existed carry `:edge` in their `.env` and are moved onto `:latest` once, by both the manager
and a re-run of `install.sh`.

The image is native **linux/amd64 + linux/arm64** (each arch built and smoke-tested on its own
runner, merged into one manifest, cosign-signed).

### Layers: the OS is a pinned base image (DECISIONS 0537)

The image is two images. **`ghcr.io/aincient-labs/atelier-base`** is the OS layer — Debian
trixie-slim + PHP 8.4, Apache, ImageMagick (coder allowlist), PostgreSQL client — built from
[`base/Dockerfile`](base/Dockerfile) by the `Base image` workflow (`.github/workflows/base.yml`):
no cache, each arch pushed untagged, scanned (fixable High/Critical blocks), then tagged
`YYYY-MM-DD.<run number>` (unique per run, never moved) and signed. `docker/Dockerfile` pins it **by digest** in its runtime `FROM`.

Why: `apt-get` is never reproducible, so while it ran in the app build every release re-published
~56–68 MB of packages and every appliance re-downloaded them. With the pin, an update downloads only
the layers Atelier changed (measured v0.29.3 → v0.30.0: 5 of 27 layers, 6.2 MB); the OS moves only
when a cms commit moves the pin, and that release's changelog says "OS packages updated" (one
extra download of the package layer, ~66–68 MB).

- **Refresh the OS** (a scan blocked on a Debian package — PHP itself is one: `php8.4-*` come from
  Debian — or a deliberate refresh; there is no schedule): `gh workflow run base.yml -R
  aincient-labs/atelier-cms`, wait for it, then in the umbrella `bin/base-image bump` (newest dated
  tag; checks public + both arches + cosign, rewrites the `FROM` line), commit in cms, release as
  usual.
- **A security fix in the OS** ships alone as a patch release, ahead of any feature work on main:
  changelog `### Security`, website advisory (0538). Precedent: 0.29.3 (PHP 8.4.28, base
  `2026-11-21.3`), released before 0.30.0 and the feature merge re-applied on top.
- **Change what the OS contains**: edit `base/Dockerfile`; the push to atelier-cms `main` builds a
  new base; bump to it as above. Nothing reaches users until the bump ships.
- **Guards**: `bin/release-appliance prepare` runs `base pin` (the pin is public, multi-arch,
  signed) and `base layer reuse` (the smoke image starts with exactly the base's layers). A
  published base that any release pinned is never deleted — old tags must stay rebuildable.
- **Base labels** are only `dev.atelier.base.*`; the app image inherits them and must never inherit
  a label the Manager reads.

### Worker pool: capped mod_php (DECISIONS 0542)

Apache runs `mpm_prefork` with Debian's mod_php (not thread-safe, so no event/worker MPM). The pool is
capped in `aincient-workers.conf`: at most **16 workers**, 2 started, 2–4 kept spare, each recycled
after 1000 connections. Debian's default of 150 could ask for several GB in a burst; with the cap,
requests beyond 16 queue in Apache's listen backlog instead. The edge serves frozen pages itself, so
Apache only sees the console, logged-in editors and Live pages. php-fpm, FreeUnit and FrankenPHP
were weighed and not adopted (stability, all-Debian SBOM); see 0542 for when to revisit.

`aincient-no-installer.conf` denies `/core/install.php` (403): converge installs with drush, so the
web installer is only ever a probe. Smoke asserts both.

## Try it

```bash
cp .env.example .env   # set HASH_SALT (connect an AI provider later in the console)
# Authenticate to GHCR first (see above) so the default image can be pulled,
# or build locally with --build.
docker compose -f docker/compose.yaml up -d --build
# → http://localhost:41221/  (log in → /atelier)
```

Simulate an upgrade after pushing a new image tag:

```bash
docker compose -f docker/compose.yaml exec app sh -c 'echo 1 > /shared/upgrade.request'
# the sidecar pulls the new image, recreates app, and the site converges
```

## Status

**Verified end-to-end (updated 2026-06-17)** — built and run on Docker 29.4 / Compose v5.
The full `upgrade-e2e.sh` is **12/12 green** (fresh install + good upgrade + broken-upgrade
rollback); the appliance install gate is closed (see `.dev` DECISIONS 2026-06-16/17).

- ✅ Fresh install: empty DB → `drush site:install minimal --existing-config` (from the
  baked-in `config/sync`) → `cache:rebuild` → seed branded homepage (`aincient_demo`) →
  health OK. The branded `aincient_theme` is the default front end out of the box.
- ✅ Serving: front page and `/user/login` return 200; `/atelier` returns 403 to
  anonymous (correct — the console is authenticated-only).
- ✅ Upgrade branch: recreating the container on the existing DB takes the upgrade
  path → snapshot → `drush updatedb` → cache rebuild → health check (under the
  rollback trap) → healthy.
- ✅ Rollback: the snapshot → `sql:cli` round-trip reverts a mutation
  (`GOOD-STATE` → `BROKEN` → restore → `GOOD-STATE`).
- ✅ `settings.appliance.php` reads `DATABASE_URL` / `HASH_SALT` from the env; the AI
  provider is connected in the console's first-run onboarding wizard (no env key).

**Test coverage** (`docker/tests/`, see its README):
- `converge.bats` — 9 hermetic unit tests (mock `drush`) over the branch + rollback
  logic, incl. a regression guard that a failed health check rolls back, the
  `converge.result` marker (ok|rolledback), and the random admin-password mint.
  `./tests/run.sh`.
- `smoke.sh` — integration test on a real isolated container: fresh install from
  config/sync (via converge), module/permission asserts, HTTP reachability, upgrade
  branch, rollback round-trip (14 checks).
- `upgrade-e2e.sh` — full **updater sidecar** end-to-end against an ephemeral registry:
  fresh install → push a new digest → `upgrade.request` → assert the sidecar pulls,
  recreates, converges (`status=done`); then push a health-breaking image → assert the
  DB rolls back, the app is **re-pinned to the previous image** (`status=failed`), and
  the site stays up. Heavy; a CI lane, not a pre-commit hook.

**Production hardening (done 2026-06-16):**

- **`trusted_host_patterns`** is env-driven: set `AINCIENT_TRUSTED_HOSTS` to a
  comma-separated list of regexes; unset falls back to accept-any **and logs a warning**.
- **No default admin password.** Converge mints a random one on first install, never logs it,
  and writes it to `private/INITIAL_ADMIN_PASSWORD`; the installer surfaces it. Pin your
  own with `ADMIN_PASS`.
- **Image rollback.** A failed upgrade now restores the DB snapshot **and** re-pins the
  app to the previous image digest (see the upgrade flow above).

**Resolved (2026-06-17): fresh install via the converge path.** The earlier breakage —
re-applying the `aincient` recipe failed config-sync validation on the Stark theme — is
gone now that converge installs **from `config/sync`** (`site:install minimal
--existing-config`) instead of re-applying the recipe. The recipe is dev/demo-only.
`upgrade-e2e.sh`'s happy path is green; the appliance install gate is closed.

**Remaining release gate (external):** FlowDrop 2.0 publish on drupal.org — see `.dev/STATE.md`.

- CI is wired (`.github/workflows/ci.yml`): PHPUnit on PostgreSQL, `converge.bats`,
  and the `smoke.sh` appliance build on every push/PR to `main`. The
  [`Release image`](../.github/workflows/release.yml) workflow publishes the smoke-tested
  image to GHCR. `upgrade-e2e.sh` is not yet a CI lane (heavy; run it on demand).
