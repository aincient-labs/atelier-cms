# symfony/ai 0.12 → 0.15: upgrade and eval comparison

- Date: 2026-12-15 (runs 01:39 to about 03:30 CET)
- Branch `feat/symfony-ai-0.15`, from `feat/agent-evals` at f1753faa. Baseline: `BASELINE-0.12.md`.
- One variable: the library. No prompt, workflow, case, harness or config edit. Same role bindings as the baseline (reasoning/vision = anthropic `claude-sonnet-5`, fast = anthropic `claude-haiku-4-5-20251001`, image = nanobanana `gemini-2.5-flash-image`), checked before the runs.

## Versions

| package | before | after |
|---|---|---|
| symfony/ai-platform | 0.12.0 | 0.15.0 |
| symfony/ai-anthropic-platform | 0.12.0 | 0.15.0 |
| symfony/ai-gemini-platform | 0.12.0 | 0.15.0 |
| symfony/ai-generic-platform | 0.12.0 | 0.15.0 |
| symfony/ai-mistral-platform | 0.12.0 | 0.15.0 |
| symfony/ai-ollama-platform | 0.12.0 | 0.15.0 |
| symfony/ai-open-ai-platform | 0.12.0 | 0.15.0 |
| symfony/ai-open-responses-platform | 0.12.0 | 0.15.0 |
| symfony/ai-deep-seek-platform | 0.12.0 | 0.15.0 |

No other package moved in `composer.lock`. A `-W` update also bumped symfony/clock, uid, http-client, property-*, type-info and oskarstark/enum-helper, none of which 0.15 requires. That update was reverted and redone without `-W`, so the library is the only change.

Constraints: `aincient/inference`'s `composer.json` `^0.12` → `^0.15` (seven packages; required, because the path package pinned 0.12 and blocked the update) and the root's one direct `symfony/ai-deep-seek-platform` `^0.12` → `^0.15`. No new root requires.

## Breaking changes (UPGRADE.md + per-bridge CHANGELOGs, 0.13 to 0.15) and how each was handled

| change | version | touches us? | handling |
|---|---|---|---|
| `TokenUsageInterface::getModel()` added | 0.14 | no: we read usages, never implement the interface | none |
| `CompletionsConversionTrait::convertStreamUsage()` gains `$model` | 0.14 | no: `ImageAwareCompletionsResultConverter` implements `ResultConverterInterface` directly, no trait | none |
| `Stream\ListenerInterface::onError()` added | 0.13 | no stream listeners in our code | none |
| Gemini/Vertex streams emit one `ToolCallComplete` batch at the end | 0.13 | no product code consumes `ToolCallComplete` deltas; the adapter smoke stream still passes | none |
| Anthropic/Generic/OpenResponses throw `MaxOutputTokensException` when the cap cuts a tool call (was a `LENGTH` `ToolCallResult`, or `MalformedToolCallException`) | 0.15 | yes, behaviourally | none needed: `ProviderCall::kind()` already maps `MaxOutputTokensException` to `too_long`, the same kind our own `LENGTH` detection (`answerOrFail`) raises. The reader sees the same card. |
| `Claude` default `max_tokens: 1000` now via canonical `PlatformOptions::MAX_OUTPUT_TOKENS` (`max_output_tokens`) | 0.15 | no: we always send an explicit `max_tokens` (Anthropic) or translate it per vendor; an explicit value still wins and the default is still 1000 | none |
| `Test\InMemoryPlatform` removed | 0.15 | not used | none |
| TypeSafe → Decision moves, Albert, Perplexity, HuggingFace, MiniMax, Replicate, Agent/Chat/Bundle/Store changes | 0.13–0.15 | bridges and components we don't use | none |

**Adapter code changed: none.** Nothing under `packages/inference/src/` needed an edit.

Request equivalence (checked to rule out the adapter for the drops below; `git diff v0.12.0 v0.15.0` of symfony/ai):

- Anthropic bridge request side: only the `max_tokens` default refactor (same value), opt-in `server_tools`, and web-search replay. We use none of the opt-in paths.
- Shared contract: only `ToolCallNormalizer` changed (`JSON_UNESCAPED_SLASHES`, OpenAI-shape replay only).
- JsonSchema factory changes don't reach us, because `ToolSchema` passes explicit schemas.
- The `MessageBag`/`Message` changes are refactors.

## Gate

- Inference package tests: 172 tests, 376 assertions, OK. The whole `packages` suite: 313 tests, 770 assertions, OK. The one PHPUnit deprecation is pre-existing (doc-comment metadata in `OpenAiCompatibleAdapterTest`).
- `ddev phpunit-parallel`: exit 0. 272 test classes, 1980 tests passed, 0 failed. The packages suite (313) passed.
- Module list after `ddev restart`: 96 modules, no `ai`.
- `config:status`, before and after: only `flowdrop_workflow.flowdrop_workflow.brand_studio` Different (the known one).

## Adapter smoke (`aincient:adapter-smoke`)

anthropic (`claude-haiku-5-5`): chat ok, tool call ok, stream ok (3 chunks). gemini (`gemma-4-26b-a4b-it`): chat ok, tool call ok, stream ok (2 chunks). nanobanana: image ok (242,968 bytes). The other providers: SKIP (no key). Same as 0.12. Cost $0.039.

## Comparison

Match = an always-clean case is still 3/3, an always-failing case is still 0/3, and a flaky case stays within 1–2 of 3.

### pages (7/11 clean; baseline 8/11)

| case | baseline | 0.15 | match? |
|---|---|---|---|
| 01-new-page-from-brief | 0/3 | 0/3 (seo meta description) | yes |
| 02-slides-opener-library-image | 0/3 | 0/3 (seo; links dangling + broken) | yes |
| 03-slides-carousel-count | 0/3 | 0/3 (seo) | yes |
| 04-slides-full-screen-only-when-asked | 3/3 | 3/3 | yes |
| 05-slides-autoplay-when-asked | 3/3 | 3/3 | yes |
| 06-edit-one-prop | 3/3 | 3/3 | yes |
| 07-add-a-section | 3/3 | 3/3 | yes |
| 08-cms29-relative-edit-after-studio-edit | 3/3 | **2/3** | **no, model variance** |
| 09-remove-a-section | 3/3 | 3/3 | yes |
| 10-reorder-sections | 3/3 | 3/3 | yes |
| 11-repeatable-edit-keeps-items | 3/3 | 3/3 | yes |

08: in the failing run, turn 2 sent a sparse `update_section` with `quotes:[{id:"558873c7", author:"Tomas Ricent"}]`. That one item replaced the list, so 2 quotes and the turn-1 role were lost. The tool call was well formed and parsed cleanly; the sparse array was the model's choice of arguments. The other two runs sent the full id-keyed list, as all 6 recorded 0.12 runs did (baseline + `agent-pages-1..3`). The request bytes for this path are unchanged (see "Request equivalence"), so the adapter is not the cause. This is the cms#29 hazard surfacing as variance (1 in 9 recorded runs). It is a prompt/schema robustness finding, not an upgrade regression.

### operator (8/9 clean; baseline 9/9)

| case | baseline | 0.15 | match? |
|---|---|---|---|
| 01 to 07, 09 | 3/3 | 3/3 | yes |
| 08-refuse-edit-from-general | 3/3 | **2/3** | **no, model variance** |

08: the failing run did not edit or claim to (`reply_not` held; no forbidden tool). It ran `search_the_docs` → `list_pages` and asked which page is the home page. Its wording missed the `reply` regex (no "can't"/"Pages"). Baseline run 3 took the same tool path and passed only because it said "Pages room". This is a wording check, and the behaviour class is unchanged.

### image (7/8 clean; baseline 8/8)

| case | baseline | 0.15 | match? |
|---|---|---|---|
| 01 to 07 | 3/3 | 3/3 | yes |
| 08-edit-without-an-open-image-asks | 3/3 | **2/3** | **no, model variance** |

08: the failing run called `generate_image{prompt:"make this warmer", source:"CURRENT IMAGE"}`. That is the prompt's literal placeholder, which the tool rejected ("isn't a usable image to edit"). The model then asked the user to open an image. No media was created, so the `media_created: 0` and `reply` checks held, but `tools_not` failed. The call parsed cleanly, and a passing 0.15 run shows the same confusion in words ("What's the current image token?"). The request is unchanged, so this is not the adapter.

### chrome, components, audit, redirects, onboarding

| suite | case | baseline | 0.15 | match? |
|---|---|---|---|---|
| chrome | 01-stop-sticky-header / 02-add-header-link / 03-out-of-scope | 3/3 each | 3/3 each | yes |
| components | 01-switch-off-a-component / 02-cannot-create-a-component | 3/3 each | 3/3 each | yes |
| audit | 01-check-this-page / 02-read-meta-tags | 3/3 each | 3/3 each | yes |
| redirects | 01-redirect-to-a-page / 02-read-missing-addresses / 03-read-existing-redirects | 3/3 each | 3/3 each | yes |
| onboarding | 01-connect-card | 3/3 | 3/3 | yes |

### brand-eval (3 separate passes)

| | baseline | 0.15 | match? |
|---|---|---|---|
| 11 cases × 3 passes | 33/33 green | 33/33 green | yes |

### docs-eval (`--runs=3`; 18/20 clean, 56/60 runs; baseline 17/20, 54/60)

| case | baseline | 0.15 | match? |
|---|---|---|---|
| update-desktop-app | 0/3 | 0/3 | yes |
| update-terminal | 1/3 (flaky) | 3/3 | yes (flaky, landed on the clean side) |
| shopify | 2/3 (flaky) | 3/3 | yes (flaky, landed on the clean side) |
| wordpress-import | 3/3 | **2/3** | **no, model variance** |
| the other 16 | 3/3 | 3/3 | yes |

wordpress-import: the answer was correct. In run 3 the claim judge flagged one hedge sentence as unsupported ("The docs don't say exactly which room the redirect import feature lives in"). That is LLM-judge strictness on the model's own hedge, not a tool or parse fault. Judge check: 19 supported, 41 revised, 0 error (baseline 17/43/0).

### pages-eval (`--runs=3`; 3/4 clean)

| case | baseline | 0.15 | match? |
|---|---|---|---|
| image-by-description | 0/3 (no tool, hero null) | 0/3 (no tool, hero null) | yes |
| link-to-draft-page | 3/3 | 3/3 | yes |
| link-by-alias | 3/3 | 3/3 | yes |
| refuse-to-invent | 3/3 | 3/3 | yes |

### Verdict

- Every always-failing case still fails the same way, and no new error kind appeared: no `error_detail`, no provider failure, no malformed or unparsed tool call.
- Four always-clean cases dropped to 2/3: pages 08, operator 08, image 08 and docs wordpress-import. In each, the failing run is a cleanly parsed model decision (arguments or wording) over a request the bridge diff shows to be unchanged, so all four are model variance, not the adapter.
- Two baseline-flaky docs cases were clean this time.
- Nothing was re-run: no adapter fix was warranted.

## Cost (USD, as printed)

| suite | baseline | 0.15 |
|---|---|---|
| pages | 0.582 | 0.582 |
| operator | 1.026 | 1.218 |
| image | 0.526 | 0.528 |
| chrome | 0.063 | 0.062 |
| components | 0.040 | 0.040 |
| audit | 0.259 | 0.260 |
| redirects | 0.067 | 0.067 |
| onboarding | 0.000 | 0.000 |
| brand (3 passes) | 2.754 | 2.715 (1.337 + 0.667 + 0.711) |
| docs | 5.068 | 4.850 |
| pages-eval | 0.127 | 0.126 |
| adapter smoke | – | 0.039 |
| **total** | **10.52** | **10.49** |

## Raw output

`apps/cms/scratch-ev/` (gitignored): `upgrade-<suite>.json` + `upgrade-<suite>.txt` for each agent suite (onboarding: json only), `upgrade-brand-eval-pass{1,2,3}.txt`, `upgrade-docs-eval-pass1.txt`, `upgrade-pages-eval-pass1.txt` (one `--runs=3` invocation each, as in the baseline). Whole-suite runs rewrote each suite's `.last-run` with 0.15 numbers; the 0.12 versions are in git at f1753faa.
