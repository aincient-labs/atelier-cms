# Security Policy

We take the security of Atelier seriously. Atelier is self-hosted software that runs
people's websites, so a vulnerability here can affect real sites — thank you for helping
us keep them safe.

## Reporting a vulnerability

**Please do not report security issues in public GitHub issues, pull requests, or
discussions.** Public disclosure before a fix is available puts every running install at
risk.

Instead, report privately through **GitHub's private vulnerability reporting**:

1. Go to the **[Security tab](https://github.com/aincient-labs/atelier-cms/security)** of
   this repository.
2. Click **Report a vulnerability**.
3. Fill in the advisory form.

This opens a private channel visible only to you and the maintainers, where we can discuss,
fix, and coordinate disclosure. It's the fastest way to reach us about a security issue.

If you can't use GitHub, email **[security@aincient-labs.com](mailto:security@aincient-labs.com)**.

A good report includes:

- The affected component and version (image tag, or `atelier --version` for the CLI).
- A clear description of the issue and its impact.
- Steps to reproduce, ideally with a minimal proof of concept.
- Any known mitigations or workarounds.

## What to expect

- **Acknowledgement** within **3 business days** that we've received your report.
- An **initial assessment** (severity, whether we can reproduce it, and a rough timeline)
  within **7 business days**.
- Regular updates as we work on a fix.
- **Credit** in the advisory and release notes when the fix ships, unless you'd prefer to
  stay anonymous.

We follow **coordinated disclosure**: we'll agree a disclosure date with you, publish a
GitHub Security Advisory when the fix is available, and ask that details stay private until
then.

## Supported versions

Atelier is distributed as a **rolling container appliance**. The image is the unit of
versioning, and every install **self-converges to the current release on upgrade**
(`atelier app update`, or re-running the installer / `docker compose pull`).

Because of this model, **security fixes ship in the next image release**, and only the
**latest published release** is supported. If you're running an older image, upgrading is
the way to receive a security fix — there are no backported patches for prior tags. Each
advisory also says whether the release before the latest was affected, so you know how
urgent your upgrade is.

| Component | Supported |
| --- | --- |
| `ghcr.io/aincient-labs/atelier-cms` — latest release / `:latest` | ✅ |
| Older image tags | ⚠️ upgrade to receive fixes |
| The `atelier` CLI ([manager](https://github.com/aincient-labs/manager)) — latest release | ✅ |

## Security releases

Security fixes ship as patch releases of the latest release line, without waiting for feature work.
A patch release holds only the fixes: no new features and no database schema changes. The
changelog and the GitHub release mark them.

Security fixes are provided for the latest release; upgrading to it is how you receive them.

Every release is built, tested and signed on GitHub, in public, and published only after a
maintainer approves it there. One exception keeps fixes moving when no maintainer is available: a
patch release that only updates packages to their upstream security releases ships by itself after
waiting 24 hours for an approval, if the automatic checks pass (the updated versions are the ones
the advisory names, they match the package registry, and nothing else changed). A maintainer can
stop it by rejecting the release.

## Security release window

We release security fixes in a weekly window, from **Wednesday 16:00 UTC to Thursday**. Fixes
for the week ship by the end of Thursday (UTC). The window follows where most fixes come from:
Drupal publishes its security advisories on Wednesdays, and PHP and PostgreSQL release on
Thursdays.

An issue that is **actively exploited**, or that is rated **Highly critical**, does not wait
for the window: its fix ships on any day, as soon as it is ready.

## Security announcements

Every release that fixes a security issue, in Atelier itself or in Drupal, PHP or another
component it ships, gets an advisory at **[aincient-labs.com/security](https://aincient-labs.com/security/)**
with its severity and the affected and fixed versions. To hear about them first, subscribe
to the Atom feed, which carries security releases only:

```
https://aincient-labs.com/security/feed.xml
```

## Verifying what you run

Every published image is **signed with [cosign](https://docs.sigstore.dev/)**. The public
key ships in this repo as [`cosign.pub`](cosign.pub):

```bash
cosign verify --key cosign.pub ghcr.io/aincient-labs/atelier-cms:latest
```

The signing key was replaced in November 2026. Images released **after 0.27.0** verify against
[`cosign.pub`](cosign.pub); **0.27.0 and earlier** were signed with the previous key, kept as
[`cosign-2026-07.pub`](cosign-2026-07.pub):

```bash
cosign verify --key cosign-2026-07.pub ghcr.io/aincient-labs/atelier-cms:v0.27.0
```

## What's inside: SBOMs and VEX

Each release lists everything it ships in a **CycloneDX SBOM** (software bill of materials),
attached to its [GitHub Release](https://github.com/aincient-labs/atelier-cms/releases) as
`*.cdx.json` files: one per image the appliance runs (the Atelier image and the `db`, `edge`
and updater images) plus `appliance.cdx.json`, which ties them together. The Atelier image's
SBOM also names what no scanner can see: the npm packages bundled into the console. PHP, Apache
and ImageMagick are Debian packages, so scanners see them directly (releases up to 0.23.1 compiled
ImageMagick from source and declared it in the SBOM by hand). Releases after 0.21.0 carry them, and their images also
carry SBOM and build provenance attestations on GHCR.

When a scanner reports an advisory that cannot affect Atelier (the vulnerable code is never
reached), we say so in [`vex.openvex.json`](vex.openvex.json), an
[OpenVEX](https://openvex.dev) file that scanners such as grype read with `--vex`.

We scan the latest two releases against new advisories every week. How to read the files:
[aincient-labs.com/docs/sbom](https://aincient-labs.com/docs/sbom).

## Scope

This repository is the **public source home** of Atelier — a history-free snapshot published
by our deployment pipeline. Security reports about **any part of the shipped product** (the
container image, the operator console, the custom modules and themes, the appliance
convergence flow) are in scope and belong here.

Atelier is built on **[Drupal](https://www.drupal.org)** and bundles third-party
dependencies. If a vulnerability is in an upstream project rather than Atelier's own code,
we'll help coordinate with the relevant maintainers — the [Drupal Security
Team](https://www.drupal.org/drupal-security-team) for Drupal core and contributed modules,
or the project's own channel — but reporting it there directly is often faster.

Thank you for helping keep Atelier and the sites it runs safe.
