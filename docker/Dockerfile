# syntax=docker/dockerfile:1
# AIncient CMS — the appliance image. The image IS the product and the unit of
# versioning: "get the next AIncient" = pull the next tag of this image. Code is
# frozen here at build time; state (DB, files) lives in mounted volumes.
#
# Build from the repo root:  docker build -f docker/Dockerfile -t aincient/cms:dev .

# --- Stage 1: resolve PHP dependencies (core + contrib + vendor) ------------
FROM composer:2@sha256:0049ce90b432795bf413a738b073963ada1a689e1a8708104684baafe94586ec AS vendor
WORKDIR /app
# Copy only the manifests first so this layer caches until deps change.
COPY composer.json composer.lock patches.lock.json ./
# The local patches referenced by extra.patches (cweagans/composer-patches) must
# be present in the build context before `composer install`, or composer-patches
# can't stat the file, falls into its remote-download branch, and dies with a
# TypeError (RemoteFilesystem::copy() gets a null origin URL). patches/ changes
# rarely, so it sits alongside the manifests without hurting layer caching.
#
# patches.lock.json rides along for the same reason, one level up: under
# composer-patches 2.x it, not composer.json, is what the plugin applies. The
# plugin would regenerate a missing one from composer.json and still patch
# correctly, but then the image's patch set would be resolved at build time
# instead of pinned by the sha256 we committed. Copying it makes the appliance
# build reproduce exactly the patch set CI verified.
COPY patches ./patches
# Our shared Composer packages (docs/packages.md) are `path` repositories under
# web/modules/custom/*/packages/*, so `composer install` must see each one's
# composer.json or it fails ("source path not found"). Only the composer.json —
# copying the source would invalidate this layer on every code change. Composer
# links vendor/aincient/<x> RELATIVELY (../../web/modules/custom/…), which
# survives the /split move and the COPY --from=vendor below, and resolves once
# `COPY web/modules/custom` lands the real source in stage 2. One line per package.
COPY web/modules/custom/aincient_core/packages/capability/composer.json web/modules/custom/aincient_core/packages/capability/
COPY web/modules/custom/aincient_core/packages/inference/composer.json web/modules/custom/aincient_core/packages/inference/
COPY web/modules/custom/aincient_pages/packages/page-model/composer.json web/modules/custom/aincient_pages/packages/page-model/
# Materialise web/core, web/modules/contrib, vendor/, and the scaffolded docroot.
# --no-dev: the appliance image never ships phpunit/phpcs/etc.
# --ignore-platform-reqs: this stage only fetches packages; the runtime image
# below has the real PHP extensions (gd, pdo_pgsql, …).
#
# All deps are public (flowdrop resolves from drupal.org), so composer needs no
# private credentials — but the many Packagist dist zipballs served from
# api.github.com hit a 60/hr anonymous rate limit. A GitHub token (the caller's
# GITHUB_TOKEN) wired into github-oauth avoids that. It's provided as a BuildKit
# secret (id=composer_github_token); --mount=secret (not a build-arg) keeps it
# OUT of every image layer and the history. Optional: no secret → anonymous.
RUN --mount=type=secret,id=composer_github_token \
    if [ -s /run/secrets/composer_github_token ]; then \
      echo "[composer] github token secret received: $(wc -c < /run/secrets/composer_github_token) bytes"; \
      composer config --global --auth github-oauth.github.com "$(cat /run/secrets/composer_github_token)"; \
    else \
      echo "[composer] no github token secret — using anonymous GitHub API (subject to the 60/hr rate limit)"; \
    fi && \
    composer install --no-dev --no-interaction --no-progress --prefer-dist --ignore-platform-reqs \
      --optimize-autoloader

# Stock scaffold .htaccess EXEMPTS /favicon.ico from the index.php rewrite, so
# Apache 404s it before Drupal's /favicon.ico route (aincient_pages.favicon —
# operator icon or bundled default) can answer. Drop the exemption; grep -c
# fails the build if a future core scaffold rewords the line and the sed
# silently stops matching.
RUN test "$(grep -c '!=/favicon\.ico' web/.htaccess)" = 1 \
    && sed -i '/!=\/favicon\.ico/d' web/.htaccess

# Drop Drupal core's test trees (~45 MB) before they reach a runtime layer. They
# are never loaded in production: the --no-dev autoloader maps nothing under them,
# and extension discovery skips tests/ dirs unless extension_discovery_scan_tests
# is set (the appliance never sets it). Shipping them made scanners flag the
# package_manager fake_site fixture's installed.json (drupal/core 9.8.0) as High/
# Critical vulnerabilities in the image (DECISIONS 0505).
#
# Contrib, engine (FlowDrop) and vendor test trees go too (DECISIONS 0510): test
# code and fixtures get far less review than the code they test, so they are
# attack and scanner surface the appliance never runs. Contrib/engine: every
# tests/ dir at any depth (submodules and their test modules included; discovery
# skips them for the same reason as core's). Vendor: only a package's root-level
# tests/ or test/ — nothing in the --no-dev autoloader maps there (checked
# against installed.json), whereas a capitalised Test/ (symfony/*/Test) is a
# PSR-4 namespace inside the package and stays. Docs dirs stay: markdown, not
# code, and drush reads its own docs/ for `drush topic`. Our own modules' tests
# never enter the build context (.dockerignore).
#
# Core uses the same any-depth sweep: its test trees also sit in profiles/tests,
# recipes/*/tests and nested submodules, which a fixed glob list misses.
RUN find web/core web/modules/contrib web/modules/engine -depth -type d -name tests -exec rm -rf {} + \
    && find vendor -mindepth 3 -maxdepth 3 -type d \( -name tests -o -name test \) -exec rm -rf {} + \
    && test ! -e web/core/modules/package_manager/tests \
    && test -z "$(find web/core web/modules/contrib web/modules/engine -type d -name tests -print -quit)"

# --- Partition the resolved tree into cache tiers ---------------------------
# The four big trees composer just materialised change at very different rates,
# but a single `COPY --from=vendor /app` put them in ONE 216 MB layer — so the
# fastest-moving tier dragged all the others with it on every dependency bump.
# Measured across the 50 deploys in the umbrella's ledger (bin/atelier-deploys.tsv),
# as a share of the 11 bumps that actually changed composer.lock's runtime set:
#
#   web/core            80 MB   18%   Drupal core releases
#   web/modules/contrib 24 MB   36%   almost entirely the uninstalled ai_provider_*
#                                     set, which leaves next release → ~0% after
#   vendor              76 MB   54%   symfony/ai-* bridges are pre-1.0 and thin
#   web/modules/engine  22 MB   63%   flowdrop — versions with the product
#
# Four of the eleven bumps were flowdrop and nothing else: 22 MB of change that
# re-shipped 216 MB to every appliance. Moving each tier OUT of /app lets stage 2
# copy them as four independent layers, ordered least- to most-volatile.
#
# /app keeps whatever is left — the scaffolded docroot remainder (index.php,
# .htaccess, robots.txt, sites/, profiles/, libraries/) plus the manifests — and
# is copied as a catch-all, so anything composer-scaffold adds in a future core
# release still ships without anyone editing a file list here. That catch-all is
# copied LAST because it holds composer.json/composer.lock, which change on
# *every* dependency bump; ahead of the big tiers it would invalidate all of them.
#
# mkdir -p first: `mv` on a non-existent path is a hard build failure, and
# web/modules/engine only exists while a flowdrop package is required.
RUN mkdir -p /split /app/web/modules/contrib /app/web/modules/engine \
    && mv /app/web/core            /split/core \
    && mv /app/vendor              /split/vendor \
    && mv /app/web/modules/contrib /split/contrib \
    && mv /app/web/modules/engine  /split/engine

# Normalise mtimes across the resolved tree so the COPY --from=vendor layers below
# is byte-stable across rebuilds. composer stamps every file with the build time;
# BuildKit's layer digest hashes those mtimes, so a cache MISS on this stage (GHA
# cache eviction, a cancelled cache export, …) would otherwise hand the unchanged
# core+contrib+vendor layer a brand-new digest and force every appliance to
# re-download ~75 MB it already has. Pinning to a fixed epoch makes identical
# content → identical layer, independent of when it was built. (-h so symlinks are
# stamped in place; -t <YYYYMMDDhhmm> is busybox-portable — this is Alpine.) The
# runtime image's opcache runs validate_timestamps=0, so these mtimes are inert
# for PHP. They are NOT inert for Drupal: since 11.4 the `file_parsing` cache bin
# (parsed *.routing.yml / *.libraries.yml) survives cache clears and invalidates on
# filemtime alone, so a fixed mtime makes a changed YAML file look unchanged across
# an image swap. converge.sh truncates that bin on every upgrade to compensate —
# do not drop that truncate while this normalisation stands.
RUN find /app /split -exec touch -h -t 202401010000 {} +

# --- Stage 2: runtime -------------------------------------------------------
# The OS layer — Debian trixie-slim + PHP 8.4, Apache, ImageMagick (coder
# allowlist), PostgreSQL client, and the checks that prove them — is its own
# image, built from docker/base/Dockerfile by .github/workflows/base.yml and
# pinned here BY DIGEST (DECISIONS 0537). apt-get is never reproducible, so while
# it ran in this build every release re-published ~56 MB of packages and every
# appliance re-downloaded them. Now an update downloads only what changed in
# Atelier; the OS moves only when a cms commit moves this pin:
#
#   bin/base-image bump [YYYY-MM-DD | sha256:…]   (umbrella) — checks the base is
#   public, multi-arch and cosign-signed, then rewrites this line.
#
# The digest is the authority; the date tag is for humans. Never pin a tag alone.
FROM ghcr.io/aincient-labs/atelier-base:2026-12-17.11@sha256:f1083d98df2c707133039d5f706622da52b025262190bb2b3dba133698abd3e3 AS runtime

# Defence against a wrong pin: the base proves all of this when it is built, so
# here it is a cheap re-check that writes no file (an empty layer). PHP floor =
# the PHP2Shell fix (CVE-2026-109618/109619); the extension list is the parity
# set the base guarantees; no compiler may ride along.
RUN php -r 'exit(version_compare(PHP_VERSION, "8.4.27", "<") ? 1 : 0);' \
    && mods="$(php -m)" \
    && for ext in ctype curl date dom fileinfo filter gd hash iconv json libxml mbstring openssl pcre PDO \
         pdo_pgsql pdo_sqlite Phar posix random readline Reflection session SimpleXML sodium SPL sqlite3 \
         standard tokenizer xml xmlreader xmlwriter 'Zend OPcache' zip zlib; do \
         printf '%s\n' "$mods" | grep -qx "$ext" || { echo "missing PHP extension: $ext — wrong base pinned?" >&2; exit 1; }; done \
    && for bin in apache2 apache2-foreground psql pg_dump magick; do command -v "$bin" >/dev/null || exit 1; done \
    && ! command -v gcc && ! command -v make \
    && grep -q 'pattern="{AVIF,GIF,' /etc/ImageMagick-7/policy.xml

ENV DRUPAL_ROOT=/opt/drupal/web
WORKDIR /opt/drupal

# ---------------------------------------------------------------------------
# LAYER ORDER BELOW IS LOAD-BEARING. Every layer is re-downloaded by every
# appliance whenever it OR ANY LAYER ABOVE IT changes, so these are ordered
# least- to most-volatile. Churn figures are measured over the 50 deploys in the
# umbrella's ledger (bin/atelier-deploys.tsv) — see the partition comment in the
# vendor stage. Adding a COPY in the wrong place silently inflates every future
# appliance update; put new static config high and new product source low.
# ---------------------------------------------------------------------------

# Apache serves the Drupal docroot. A <Directory> grant is required — just
# moving DocumentRoot leaves the new path under Debian's default "deny", and
# AllowOverride All lets Drupal's .htaccess rewrite rules (clean URLs) work.
# Freeze & Live (DECISIONS 0416): when private/frozen/current points at a
# snapshot, anonymous visitors get its files; a request carrying a Drupal
# session cookie, a console path, or a path the snapshot lacks falls through to
# Drupal. No symlink = Live. The DDEV nginx config mirrors this rule; keep both
# in step. Live is "no symlink", never "symlink to the docroot" — a
# file-exists rule aimed at the docroot would serve settings.php.
# Maintenance (DECISIONS 0562): while entrypoint.sh holds /run/atelier/maintenance
# (the database belongs to another version), every request that is not the frozen
# snapshot or an existing non-PHP file in the docroot gets 503 + the static page
# docker/maintenance.html; no PHP runs. Nothing in the DDEV nginx config mirrors it.
RUN printf '%s\n' \
      '<VirtualHost *:80>' \
      '  DocumentRoot /opt/drupal/web' \
      '  <Directory /opt/drupal/web>' \
      '    AllowOverride All' \
      '    Require all granted' \
      '    DirectoryIndex index.php' \
      '  </Directory>' \
      '  <Directory /opt/drupal/private/frozen>' \
      '    Options FollowSymLinks' \
      '    AllowOverride None' \
      '    Require all granted' \
      '    <FilesMatch "^\.|\.ph(p[0-9]?|tml|ar)$">' \
      '      Require all denied' \
      '    </FilesMatch>' \
      '  </Directory>' \
      '  RewriteEngine On' \
      '  RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$' \
      '  RewriteCond %{HTTP_COOKIE} !(^|;\s*)S?SESS[0-9a-f]+= [NC]' \
      '  RewriteCond $1 !^(atelier|user|api|session|admin|system)(/|$)' \
      '  RewriteCond /opt/drupal/private/frozen/current/$1/index.html -f' \
      '  RewriteRule ^/(.*)$ /opt/drupal/private/frozen/current/$1/index.html [L,E=ATELIER_FROZEN:1]' \
      '  RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$' \
      '  RewriteCond %{HTTP_COOKIE} !(^|;\s*)S?SESS[0-9a-f]+= [NC]' \
      '  RewriteCond $1 !^(atelier|user|api|session|admin|system)(/|$)' \
      '  RewriteCond $1 !(^|/)\.' \
      '  RewriteCond $1 !\.ph(p[0-9]?|tml|ar)$ [NC]' \
      '  RewriteCond /opt/drupal/private/frozen/current/$1 -f' \
      '  RewriteRule ^/(.+)$ /opt/drupal/private/frozen/current/$1 [L,E=ATELIER_FROZEN:1]' \
      '  Header set X-Atelier-Served frozen env=ATELIER_FROZEN' \
      '  Header set Cache-Control "public, max-age=300, stale-while-revalidate=86400" env=ATELIER_FROZEN' \
      '  Alias /__atelier/maintenance.html /usr/local/share/atelier/maintenance.html' \
      '  <Directory /usr/local/share/atelier>' \
      '    AllowOverride None' \
      '    Require all granted' \
      '  </Directory>' \
      '  ErrorDocument 503 /__atelier/maintenance.html' \
      '  RewriteCond /run/atelier/maintenance -f' \
      '  RewriteCond %{REQUEST_URI} !=/__atelier/maintenance.html' \
      '  RewriteCond %{DOCUMENT_ROOT}%{REQUEST_URI} !-f [OR]' \
      '  RewriteCond %{REQUEST_URI} \.ph(p[0-9]?|tml|ar)$ [NC]' \
      '  RewriteRule ^ - [R=503,L]' \
      '  Header always set Retry-After "120" "expr=-f '"'"'/run/atelier/maintenance'"'"' && %{REQUEST_STATUS} == 503"' \
      '  Header always set Cache-Control "no-store" "expr=-f '"'"'/run/atelier/maintenance'"'"' && %{REQUEST_STATUS} == 503"' \
      '</VirtualHost>' \
      > /etc/apache2/sites-available/000-default.conf \
    && printf 'ServerName localhost\n' > /etc/apache2/conf-available/servername.conf \
    && a2enconf servername \
    && apache2ctl -t

# Apache 2.4 defaults Timeout to 60s, which would sever a long console/AI request
# before PHP's 600s budget (and the 540s flow loop) elapses. Match the PHP budget.
RUN printf 'Timeout 600\n' > /etc/apache2/conf-available/aincient-timeout.conf \
    && a2enconf aincient-timeout

# Bound the mod_php worker pool. Debian's prefork defaults allow 150 workers,
# each holding a full Drupal heap (20-80 MiB measured, memory_limit 512M), so a
# burst could ask for many GB and get the app OOM-killed on the 4 GB Docker the
# docs recommend (shared with PostgreSQL). 16 workers caps PHP near 1 GB; extra
# requests wait in Apache's listen queue instead of forking — a slower page, not
# a dead container. Anonymous traffic on a frozen site never reaches Apache (the
# edge serves the snapshot), so 16 covers the console, logged-in editors and
# Live-mode pages; a long console turn holds one worker for up to 600s.
# MaxConnectionsPerChild recycles a worker after 1000 connections (the edge
# opens one per request), returning any heap growth; OPcache is shared memory,
# so a fresh child starts warm. Keep mpm_prefork: mod_php is not thread-safe.
RUN printf '%s\n' \
      '<IfModule mpm_prefork_module>' \
      '  StartServers 2' \
      '  MinSpareServers 2' \
      '  MaxSpareServers 4' \
      '  ServerLimit 16' \
      '  MaxRequestWorkers 16' \
      '  MaxConnectionsPerChild 1000' \
      '</IfModule>' \
      > /etc/apache2/conf-available/aincient-workers.conf \
    && a2enconf aincient-workers

# Core's web/.htaccess wraps its static-asset ExpiresDefault (1 year; Off for
# .php) in <IfModule mod_expires.c> — inert unless the module is on, so static
# assets shipped with no Cache-Control at all. mod_headers is already enabled
# above; layer content-addressed immutability on top: aggregated CSS/JS under
# sites/default/files/{css,js} carry a hash in the filename, so they never need
# revalidation once cached. Pages (routed through index.php) are untouched —
# core's own ExpiresActive Off for .php keeps them off this path.
RUN a2enmod expires \
    && printf '%s\n' \
      '<LocationMatch "^/sites/default/files/(css|js)/">' \
      '  Header merge Cache-Control "immutable"' \
      '</LocationMatch>' \
      > /etc/apache2/conf-available/aincient-cache.conf \
    && a2enconf aincient-cache

# The web installer never runs here: converge.sh installs with drush, so
# /core/install.php is only ever a probe (it answers with the Drupal version
# and, on a broken settings.php, would offer to install over the site). Deny it
# at Apache, before any PHP runs; drush is unaffected.
RUN printf '%s\n' \
      '<LocationMatch "^/core/install\.php">' \
      '  Require all denied' \
      '</LocationMatch>' \
      > /etc/apache2/conf-available/aincient-no-installer.conf \
    && a2enconf aincient-no-installer

# Debian's apache2 and cli php.ini are already production-based (display_errors
# Off). Our overrides are mods-available snippets enabled for BOTH SAPIs, so
# drush (cli) and Apache read the same limits — as the single php.ini did.

# Drush (recipe apply, updatedb) needs more than PHP's default 128M.
RUN printf 'memory_limit = 512M\n' > /etc/php/8.4/mods-available/aincient-memory.ini \
    && phpenmod -s ALL aincient-memory

# Uploads: the Library takes pictures up to 20 MB (the media field's own limit),
# but PHP's default stops at 2 MB, less than most phone photos. The request is a
# little larger than its file.
RUN printf 'upload_max_filesize = 20M\npost_max_size = 24M\n' > /etc/php/8.4/mods-available/aincient-uploads.ini \
    && phpenmod -s ALL aincient-uploads

# Long-request budget for the operator console. A console turn runs the FlowDrop
# agent loop inline within the request; the loop's own wall-clock budget is 540s
# (flowdrop.settings.yml / FlowDropDispatcher `timeout`). PHP's php.ini-production
# default max_execution_time is only 30s, which would kill the request long before
# the flow budget — so pin 600s here to leave ~60s headroom above the loop. Mirrors
# .ddev/php/timeouts.ini for the local dev stack.
RUN printf 'max_execution_time = 600\n' > /etc/php/8.4/mods-available/aincient-timeouts.ini \
    && phpenmod -s ALL aincient-timeouts

# OPcache, tuned for an immutable appliance image. Code is frozen at build time,
# so validate_timestamps=0 skips the per-request stat() entirely — the whole
# opcache is warmed once and never revalidated for the life of the container.
# (Safe here precisely because "new code" means a new image tag, never an in-place
# edit — the dev-mode stale-opcache gotcha does not apply to the appliance.)
RUN printf '%s\n' \
      'opcache.enable=1' \
      'opcache.enable_cli=0' \
      'opcache.validate_timestamps=0' \
      'opcache.memory_consumption=256' \
      'opcache.interned_strings_buffer=32' \
      'opcache.max_accelerated_files=100000' \
      > /etc/php/8.4/mods-available/aincient-opcache.ini \
    && phpenmod -s ALL aincient-opcache

# Converge + health scripts. Below the static ini layers (a converge.sh edit
# shouldn't re-digest them) but above the dependency tiers, since these three
# scripts changed in only 3 of 49 deploys.
COPY docker/converge.sh docker/healthcheck.sh docker/entrypoint.sh /usr/local/bin/
COPY docker/maintenance.html /usr/local/share/atelier/maintenance.html
RUN chmod +x /usr/local/bin/converge.sh /usr/local/bin/healthcheck.sh /usr/local/bin/entrypoint.sh

# The upgrade floor — the oldest site version this image's converge will migrate.
# A FILE, not only the build-arg that stamps the label below, because converge
# reads it INSIDE the container and must be right even in a local `docker build`
# that passes no build-args. Its own header documents when to raise it.
COPY docker/upgrade-floor /etc/atelier/upgrade-floor

# Pack seams (plans/byo-components.md §6): /opt/drupal/packs.d holds the
# declarative enablement drop-ins a client image COPYs (or `atelier pack dev`
# mounts); /opt/drupal/packs is where a DEV stack bind-mounts a pack source —
# converge symlinks it into web/modules/packs so Drupal discovers it while the
# repo root stays outside the docroot (its non-module files are never served).
# Production packs are BAKED into web/modules/custom instead (§6.5).
RUN mkdir -p /opt/drupal/packs.d /opt/drupal/packs /opt/drupal/web/modules/packs

# --- The composer-resolved dependency tiers, least- to most-volatile ---------
# Partitioned in the vendor stage; see the rationale there. Each is an
# independent layer, so a flowdrop bump now re-ships 22 MB instead of 216 MB.
COPY --chmod=a+rX --from=vendor /split/core    /opt/drupal/web/core
COPY --chmod=a+rX --from=vendor /split/contrib /opt/drupal/web/modules/contrib
COPY --chmod=a+rX --from=vendor /split/vendor  /opt/drupal/vendor
COPY --chmod=a+rX --from=vendor /split/engine  /opt/drupal/web/modules/engine
# The scaffolded docroot remainder + the manifests. LAST of the tiers: it carries
# composer.json/composer.lock, which change on every dependency bump, so placing
# it above the four big trees would invalidate all of them every time.
COPY --chmod=a+rX --from=vendor /app           /opt/drupal

# Environment-driven settings.php (DB creds + salt come from the container).
# MUST stay after the remainder COPY above: core-composer-scaffold can place its
# own sites/default/settings.php, which would otherwise overwrite ours.
COPY --chmod=a+rX docker/settings.appliance.php /opt/drupal/web/sites/default/settings.php

# --- The product's own source, least- to most-volatile ----------------------
# These are what make this image "Atelier" and not vanilla Drupal. Ordered by
# measured churn across the 49 build-to-build transitions: recipes 6%, custom
# themes 14%, config 34%, custom modules 59%.
COPY --chmod=a+rX recipes /opt/drupal/recipes
COPY --chmod=a+rX web/themes/custom /opt/drupal/web/themes/custom
COPY --chmod=a+rX config /opt/drupal/config
COPY --chmod=a+rX web/modules/custom /opt/drupal/web/modules/custom
# The studio tier (DECISIONS 0430) is its own layer, not folded into custom's:
# studios will churn at their own rate, like engine/ above, and a studio-only
# change should not re-ship the whole core tier. Tiny today (a README), so the
# layer costs nothing until studios land.
COPY --chmod=a+rX web/modules/studio /opt/drupal/web/modules/studio

# The application code must be READABLE BY www-data, whatever the build host's
# file modes were. `COPY` preserves the context's permissions, so a checkout with
# a restrictive umask (or any tool that leaves 600/700 behind) produces an image
# whose modules Apache cannot read — while root, and therefore every `drush`
# command converge runs, reads them fine.
#
# That failure is vicious out of proportion to its cause. Drupal resolves every
# extension by scanning for `*.info.yml`; an unreadable one makes
# InfoParserDynamic parse `false` and die on `array_keys(null)`, so ANY request
# that compiles the service container 500s — while `/` keeps serving 200 from
# the page cache, and converge (running as root) reports a healthy site. It cost
# a full session to diagnose on 2026-08-07, because CI checks out fresh at 644
# and never reproduces it; only a developer's working copy does.
#
# So every COPY into /opt/drupal above carries --chmod=a+rX. Not a `RUN chmod -R`
# after them: that rewrote every file into a second 137 MB layer, below all the
# volatile COPYs, so each release re-shipped the whole app twice.
#
# a+rX, not a blanket mode: `X` sets the execute bit on directories and on files
# that already have one, so traversal works without making every YAML executable.
# The `find` below fails the build if a new COPY forgets the flag.

# Writable state dirs; the webserver owns files, root runs converge/install.
# After every COPY above — the remainder tier creates web/sites.
RUN mkdir -p /opt/drupal/private/snapshots /opt/drupal/web/sites/default/files \
    && chown -R www-data:www-data /opt/drupal/web/sites/default/files /opt/drupal/private \
    && unreadable="$(find /opt/drupal \( ! -perm -o+r -o \( -type d ! -perm -o+x \) \) -print | head -5)" \
    && { [ -z "$unreadable" ] || { echo "not readable by www-data (COPY without --chmod=a+rX?):" >&2; echo "$unreadable" >&2; exit 1; }; }

# The build fingerprint: one content hash of everything converge brings a
# database TO — the code tree, config/sync, recipes, converge's own scripts and
# the upgrade floor. converge.sh records it in State after a converge succeeds;
# a later start of the same build on that database (a restart, a woken resting
# site) skips the upgrade work it would only repeat. After every COPY above, so
# any code or config change is a new fingerprint and a full upgrade. Contents
# and paths only (no mtimes), so it is as reproducible as the layers it hashes.
RUN { find /opt/drupal \( -path /opt/drupal/web/sites/default/files -o -path /opt/drupal/private \) -prune \
        -o -type f -print0; \
      printf '%s\0' /usr/local/bin/converge.sh /usr/local/bin/healthcheck.sh \
        /usr/local/bin/entrypoint.sh /etc/atelier/upgrade-floor; } \
    | sort -z | xargs -0 sha256sum | sha256sum | cut -c1-64 > /etc/atelier/build-fingerprint \
    && touch -h -t 202401010000 /etc/atelier/build-fingerprint

# settings.php is expected to read DB creds + hash salt from the environment
# (DATABASE_URL, HASH_SALT) and the config sync dir — standard containerised
# Drupal wiring. (Left to the deployment to mount/template; noted in README.)

# ---------------------------------------------------------------------------
# Build stamp — what this image IS. Two carriers, because they're read by two
# different consumers at two different times:
#
#   ENV ATELIER_VERSION  — read at RUNTIME from inside the container (PHP
#     getenv()), so the site can show it on the status report. This is the
#     line a bug reporter pastes.
#   LABEL org.opencontainers.image.*  — read from OUTSIDE via
#     `docker image inspect`, WITHOUT starting the container. This is what the
#     manager compares before/after a pull to report "0.1.0 → 0.2.0" and to
#     refuse a downgrade.
#
# MUST stay at the end of the file. These are zero-byte metadata layers, but a
# build-arg changes on every deploy — placed earlier, it would invalidate every
# COPY/RUN below it and re-digest the big core+contrib+vendor (~75 MB) layers,
# defeating the SOURCE_DATE_EPOCH reproducibility work in the release workflow
# and making every appliance re-pull layers it already has. (The OS packages are
# the pinned base image, 0537 — no build-arg here can touch them.)
#
# Both default to "dev": a local `docker build` (and docker/tests/smoke.sh)
# passes no build-arg, and an unstamped image must be recognisably NOT a
# release rather than silently claiming to be one.
ARG ATELIER_VERSION=dev
ARG ATELIER_REVISION=dev
ENV ATELIER_VERSION=${ATELIER_VERSION}
LABEL org.opencontainers.image.title="Atelier CMS by AIncient Labs" \
      org.opencontainers.image.version="${ATELIER_VERSION}" \
      org.opencontainers.image.revision="${ATELIER_REVISION}" \
      org.opencontainers.image.source="https://github.com/aincient-labs/atelier-cms" \
      org.opencontainers.image.licenses="GPL-2.0-or-later"

# The upgrade floor, as METADATA — the same value as /etc/atelier/upgrade-floor,
# stamped by the release workflow (which reads that file, so the two cannot be
# typed apart). This carrier exists because the manager has to know an image's
# floor BEFORE deciding to pull it: `docker buildx imagetools inspect` reads a
# label straight from the registry, while the file inside the image is only
# readable once the ~500 MB it lives in is already on the machine — by which
# point the doomed upgrade is the cheap part. Absent on a local build; the
# manager reads absence as "declares no floor" and plans a single hop.
ARG ATELIER_UPGRADE_FLOOR=
LABEL dev.atelier.upgrade.min-from="${ATELIER_UPGRADE_FLOOR}"

# The non-core extensions this image SHIPS, comma-separated — the second thing
# the manager needs to know before pulling. The floor answers "is this site too
# old?"; this answers "does this image still contain the code this site has
# installed?", which is the question that took a user's site down on 2026-08-06:
# fourteen installed modules the new release no longer carried, so Drupal could
# not resolve their paths and could not boot (DECISIONS 0348/0353).
#
# Read from the REGISTRY without pulling, for the same reason as the floor —
# by the time the ~500 MB image is local, the doomed update is the cheap part.
# The manager diffs it against the site's installed extensions and refuses
# BEFORE the pull, naming the modules to uninstall while their code still
# exists. converge.sh asks the same question inside the container against the
# real filesystem and REMAINS THE AUTHORITY: this label is absent on older
# images, excludes core (~700 more names for 18 KB of metadata, and core
# extensions don't vanish between our releases without a Drupal major, which
# the floor gates), and describes the image rather than the running site.
#
# Stamped by the release workflow, which extracts the list from the
# smoke-validated image it just built. Empty on a local build → "unknown", never
# "ships nothing". See plans/channel-hardening.md.
ARG ATELIER_EXTENSIONS=
LABEL dev.atelier.extensions="${ATELIER_EXTENSIONS}"

# The BUILT-IN component short names this image ships — the third thing the
# manager reads before pulling (D-05). When a release adds a built-in whose
# short name equals a pack component's on a site, nothing breaks (the new
# built-in lands hidden, the owner's pair choice stands), but the owner should
# hear about it BEFORE the update, with a pointer to Site → Components →
# Same-name components. The manager diffs this label against the site's
# components (`drush atelier:components`) and warns; it never blocks.
#
# Format: comma-separated, sorted, no spaces, the machine name of every SDC of
# the atelier module (one per web/modules/custom/atelier/components/*/*.component.yml),
# e.g. "accordion,article-header,banner,…,team,testimonials". Stamped by the
# release workflow from the smoke-validated image, like the extensions. Empty on
# a local build or an older image → "unknown", never "ships no components".
ARG ATELIER_COMPONENTS=
LABEL dev.atelier.components="${ATELIER_COMPONENTS}"

HEALTHCHECK --interval=30s --timeout=10s --start-period=120s --retries=3 \
  CMD /usr/local/bin/healthcheck.sh || exit 1

# Converge on every start, then run Apache in the foreground.
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["apache2-foreground"]
