# Eval baseline on symfony/ai 0.12

- Date: 2026-12-15 (runs 00:13 to 01:30 CET)
- cms commit: efdcaa23 (branch `feat/agent-evals`)
- symfony/ai: all `symfony/ai-*` packages at 0.12.0 (`ai-platform` v0.12.0)
- Models (role bindings on the dev site): reasoning = anthropic `claude-sonnet-5`; fast = anthropic `claude-haiku-4-5-20251001`; vision = anthropic `claude-sonnet-5`; image = nanobanana `gemini-2.5-flash-image`.
- 3 runs per case, one pass per suite, no re-runs. Brand-eval ran against the dev-DB `brand_studio` flow (differs from config/sync, known).
- Flaky = 1 or 2 of 3 passes. Always-failing = 0 of 3.
- `--json` dumps exist for pages, operator, image (`scratch-ev/`, gitignored). The first five agent suites were run with a relative `--json` path that the command wrote to the wrong place (drush cwd is `web/`), so they have tables only.

## Agent suites (`aincient:agent-eval`)

### pages (8/11 clean)

| case | passes | failing check | flaky? |
|---|---|---|---|
| 01-new-page-from-brief | 0/3 | Checks fail: seo "Meta description is missing"; links "Dangling in-page link" | always fails |
| 02-slides-opener-library-image | 0/3 | Checks fail: seo "Meta description is missing"; links "Broken internal link" | always fails |
| 03-slides-carousel-count | 0/3 | Checks fail: seo "Meta description is missing" | always fails |
| 04 to 11 (full-screen, autoplay, edit-one-prop, add, cms29, remove, reorder, repeatable) | 3/3 | none | no |

### operator (9/9 clean)

All nine cases 3/3 (01-route-make-a-page, 02-route-header-navigation, 03-route-generate-image, 04-route-colours-and-logo, 05-list-my-pages, 06-tour-when-asked, 07-docs-question-searches-first, 08-refuse-edit-from-general, 09-redirect-not-claimed). No flaky.

### image (8/8 clean)

All eight cases 3/3. No flaky.

### chrome (3/3 clean), components (2/2), audit (2/2), redirects (3/3), onboarding (1/1)

Every case 3/3. No flaky.

## Existing suites

### brand-eval (11 cases, run 3 times separately; no runs option)

All 11 cases green in each of the 3 passes (33/33). No flaky.

### docs-eval (20 cases, `--runs=3`; 17/20 clean, 54/60 runs)

| case | passes | failing check | flaky? |
|---|---|---|---|
| update-desktop-app | 0/3 | answer never mentions `Check for updates` / `banner` | always fails |
| update-terminal | 1/3 | answer lacks `atelier app update` / `install.sh` (runs 1 and 3; run 2 passed) | flaky |
| shopify (uncovered) | 2/3 | run 3 did not say the docs don't cover it | flaky |
| the other 17 | 3/3 | none | no |

Judge claim check: 17 runs fully supported, 43 revised (unsupported claims stripped), 0 error.

### pages-eval (4 cases, `--runs=3`; 3/4 clean)

| case | passes | failing check | flaky? |
|---|---|---|---|
| image-by-description | 0/3 | hero image stays null. The agent called no tool (`tools none`) and said it found no matching photo; it never ran `find_reference` | always fails |
| link-to-draft-page | 3/3 | none | no |
| link-by-alias | 3/3 | none | no |
| refuse-to-invent | 3/3 | none | no |

## Cost (USD, as printed per suite)

| suite | cost |
|---|---|
| pages | 0.582 |
| operator | 1.026 |
| image | 0.526 |
| chrome | 0.063 |
| components | 0.040 |
| audit | 0.259 |
| redirects | 0.067 |
| onboarding | 0.000 |
| brand (3 passes: 1.355 + 0.700 + 0.699) | 2.754 |
| docs | 5.068 |
| pages-eval | 0.127 |
| **Sum of printed costs** | **10.52** |

`usage_query` totals since the start of the round report $8.21 spend; the printed per-suite figures are the higher number, so the sum above is the conservative one.
