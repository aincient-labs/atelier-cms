<?php

declare(strict_types=1);

namespace Aincient\Inference;

/**
 * The AIncient model-role taxonomy — product vocabulary, not operator data.
 *
 * AIncient never hard-codes a vendor model id in a workflow. Instead the product
 * speaks in *roles* (semantic capability tiers); an operator binds each role to a
 * concrete `provider:model` once, and {@see \Drupal\aincient_core\ModelRoleResolver} projects those
 * bindings onto drupal/ai's operation-type defaults so the framework's native
 * routing carries them to every LLM call (FlowDrop agent nodes inherit via their
 * empty-model → site-default fallback).
 *
 * This class holds the parts that are *product definition* (the role set, labels,
 * the operation types each role drives, and per-provider model preferences). The
 * mutable parts — which provider+model an operator actually picked — live in the
 * `aincient_core.model_roles` config object, owned by the resolver.
 *
 * The role set is intentionally small and extensible: add a key here (+ schema +
 * UI) and the rest of the system follows.
 */
final class ModelRoles {

  /**
   * "High thinking" — deep reasoning, planning, complex/structured JSON, tools.
   */
  public const REASONING = 'reasoning';

  /**
   * "Task executor" — the everyday tier: fast chat turns, bulk operations.
   */
  public const TASK = 'task';

  /**
   * "Fast" — cheapest/quickest tier for trivial classify/extract calls.
   */
  public const FAST = 'fast';

  /**
   * "Image" — image generation/editing (text→image, image→image).
   *
   * The odd one out: it is NOT a chat tier. It binds to an *image* provider
   * (e.g. `nanobanana`), not a chat one, so it lives OUTSIDE {@see self::definitions()}
   * — the chat-role taxonomy that onboarding auto-binds and the role form renders.
   * Keeping it out of that set means a chat-provider connect never accidentally
   * binds it (which would falsely light up the Media studio's AI rail). It is bound
   * explicitly (Media studio provider config) and consumed only through
   * {@see \Drupal\aincient_core\ModelRoleResolver::imageBinding()} — never the ambiguous op-default,
   * since more than one installed provider advertises `text_to_image`.
   */
  public const IMAGE = 'image';

  /**
   * "Vision" — image→text: reads an image and describes it (alt text, captions).
   *
   * The other capability role that lives OUTSIDE {@see self::definitions()} (the
   * chat-tier taxonomy). Unlike {@see self::IMAGE}, vision is NOT its own provider
   * class: drupal/ai has no `image_to_text` operation type — "seeing" an image is a
   * {@see \Drupal\ai\OperationType\Chat\ChatInterface} call with the image attached,
   * so this role binds to a vision-capable *chat* model (Gemini, GPT-4o, Claude),
   * drawn from the chat pool like the tiers. It is kept out of the tier set only so
   * it reads as a distinct capability on the models page — not a thinking tier.
   *
   * Consumed through {@see \Drupal\aincient_core\ModelRoleResolver::resolve()} (NOT a hard gate like
   * image): when unbound it falls back to the default chat role, so alt-text
   * generation works out of the box; the explicit binding is an override that
   * pins a specific vision model. It carries NO operation-type projection so it
   * never clobbers the tier that already owns `chat_with_image_vision`.
   */
  public const VISION = 'vision';

  /**
   * Human-facing label + description per role, in display order.
   *
   * @return array<string, array{label: string, description: string}>
   */
  public static function definitions(): array {
    return [
      self::REASONING => [
        'label' => 'High thinking',
        'description' => 'Deep reasoning, planning, complex and structured JSON, tool use. The most capable (and costliest) tier.',
      ],
      self::TASK => [
        'label' => 'Task executor',
        'description' => 'The everyday tier — fast chat turns and bulk operations. Drives the assistant console by default.',
      ],
      self::FAST => [
        'label' => 'Fast',
        'description' => 'Cheapest, quickest tier for trivial classify/extract steps. Reserved until per-node roles land.',
      ],
    ];
  }

  /**
   * Every role an operator picks a model for, in the order they are shown.
   *
   * The chat tiers ({@see self::definitions()}) plus the two capability roles
   * that live outside that set — Vision and Image. This is a strictly larger
   * set than `definitions()` and exists for a different reason: `definitions()`
   * is the *chat-tier taxonomy* the resolver projects onto operation types,
   * while this is the *picker list* — the five rows an operator recognises from
   * the onboarding "Set the pace" screen.
   *
   * TWO SURFACES ITERATE IT, and they must show the same five rows in the same
   * order with the same words: the wizard (`_aincient_onboarding_role_taxonomy()`)
   * and the rate sheet ({@see \Drupal\aincient_core\Form\PricingForm}).
   * The rate sheet's entire value is being comparable at a glance against how the
   * site was configured, and a page whose rows drift from the wizard's — a
   * renamed role, a reordered pair — silently stops being that comparison while
   * still looking like one. So the list lives here, in the product vocabulary,
   * once.
   *
   * `pool` (which model pool the picker draws from) and `optional` (never blocks
   * finishing onboarding) are product facts about the role, not wizard chrome,
   * which is why they travel with the definition rather than being re-derived.
   *
   * @return array<string, array{label: string, description: string, pool: string, optional: bool}>
   */
  public static function pickerDefinitions(): array {
    $roles = [];
    foreach (self::definitions() as $id => $def) {
      $roles[$id] = $def + ['pool' => 'chat', 'optional' => FALSE];
    }
    $roles[self::VISION] = [
      'label' => 'Image description',
      'description' => 'Reads an image to write alt text and captions. Pick a vision-capable chat model (Gemini, GPT-4o, Claude). Optional — falls back to your task model.',
      'pool' => 'chat',
      'optional' => TRUE,
    ];
    $roles[self::IMAGE] = [
      'label' => 'Image generation',
      'description' => 'Generates and edits images in the Media studio (text→image, image→image). Needs an image provider such as Google Gemini / Nano Banana.',
      'pool' => 'image',
      'optional' => TRUE,
    ];
    return $roles;
  }

  /**
   * Providers that RE-SERVE other vendors' models under one credential.
   *
   * A proxy's catalogue is other people's models, namespaced by vendor
   * (`anthropic/claude-opus-5`, `openai/gpt-5.6-sol`). Everything we curate is
   * written about the UPSTREAM vendor, so both halves of that curation have to
   * look through the proxy to find it: {@see \Drupal\aincient_core\ModelPresetResolver} for which model
   * a profile picks, {@see \Drupal\aincient_core\ModelRecommendations} for the quality label a model
   * carries. Neither works on a proxy-only site without this.
   *
   * Lives here, in the product vocabulary, precisely so the two cannot drift into
   * disagreeing about what a proxy is.
   */
  public const PROXY_PROVIDERS = ['litellm', 'openrouter'];

  /**
   * Whether a provider id re-serves other vendors' models.
   */
  public static function isProxyProvider(string $providerId): bool {
    return in_array($providerId, self::PROXY_PROVIDERS, TRUE);
  }

  /**
   * The upstream vendor a proxy model id names, and the id without it.
   *
   * `anthropic/claude-opus-5` → `['anthropic', 'claude-opus-5']`. A proxy id with
   * no vendor segment yields an empty vendor and the id unchanged, which callers
   * read as "the vendor is unknown, match across all of them".
   *
   * The vendor is the FIRST segment — LiteLLM namespaces as `<provider>/<model>`,
   * and a deeper id (`vertex_ai/google/gemini-3`) names its provider first, with
   * the rest being route detail. What is left keeps any inner segments, which is
   * harmless: every needle we match with it is a substring test.
   *
   * @return array{0: string, 1: string}
   *   The vendor id (or '') and the model id without the vendor segment.
   */
  public static function splitProxyModel(string $modelId): array {
    $modelId = strtolower(trim($modelId));
    $slash = strpos($modelId, '/');
    if ($slash === FALSE) {
      return ['', $modelId];
    }
    return [substr($modelId, 0, $slash), substr($modelId, $slash + 1)];
  }

  /**
   * Per-provider, per-role model preference (ordered substring needles).
   *
   * When an operator connects a provider, {@see \Drupal\aincient_core\ModelRoleResolver::suggestForProvider()}
   * picks each role's model by walking these needles against the provider's
   * available chat models — the first match wins; no match ⇒ the first model.
   * A provider absent here just gets "first available" for every role, which is a
   * safe neutral default for anything we haven't tuned (e.g. Ollama).
   *
   * @return array<string, array<string, list<string>>>
   *   provider id => role id => ordered needles.
   */
  public static function tierHints(): array {
    // The needle set for the two multi-vendor ids (`openai_compatible`, and the
    // legacy `litellm`). A chat-completions endpoint is either a proxy re-serving
    // other vendors under namespaced ids ("anthropic/claude-opus-5",
    // "deepseek/deepseek-chat") or a vendor serving its own bare ones
    // ("deepseek-reasoner", "glm-4.7"), and WHICH ids exist is the operator's
    // choice — a hosted demo may expose three models, a company proxy fifty. So
    // these are FAMILIES rather than model ids, and because every match is a
    // substring test one needle covers both shapes.
    //
    // Order is the whole design. Two bands:
    //   1. Vendor families, frontier labs first, then the direct-vendor lines
    //      (DeepSeek, Kimi/Moonshot, GLM/Z.ai, Qwen). Before these existed a
    //      catalogue naming none of the frontier families — i.e. anyone
    //      connecting DeepSeek or Kimi or GLM *directly* — matched no needle at
    //      all and every role fell to first-in-pool, collapsing the tiers into
    //      one model. That is the same failure the entry itself was added to fix,
    //      one layer down.
    //   2. Generic size words (`pro`, `flash`, `small`…) LAST, as the
    //      cost-shaped guess for a family we have never seen. They must stay
    //      last: `flash` would otherwise take `glm-4.7-flash` for the TASK role
    //      while the `glm-4.7` needle behind it never fired.
    //
    // Substring matching cannot express "not", so a needle can be out-specified
    // by a longer id it is a prefix of: on a catalogue carrying both `glm-4.7`
    // and `glm-4.7-flash`, whichever the endpoint lists first wins the REASONING
    // role. Cheap models are a safe way to be wrong, and the operator can
    // re-pick; a needle per variant would not survive the next model release.
    $multiVendor = [
      self::REASONING => [
        'opus', '-astra', '-sol', 'gpt-5.6-terra', 'sonnet', 'gpt-5', 'mistral-large',
        'deepseek-reasoner', 'deepseek-r1',
        'kimi-k3', 'kimi-k2-thinking',
        'glm-5', 'glm-4.7', 'glm-4.6',
        'qwen3-max', 'qwen-max',
        'pro',
      ],
      self::TASK => [
        'sonnet', 'gpt-6-luna', 'gpt-5.6-luna', 'haiku', 'gpt-5', 'mistral-medium',
        'deepseek-chat', 'deepseek-v',
        'kimi-k2.6', 'kimi-k2.7', 'kimi-k2',
        'glm-4.7', 'glm-4.6',
        'qwen-plus', 'qwen3-coder',
        'flash',
      ],
      self::FAST => [
        'haiku', 'nano', 'mini', 'luna',
        'deepseek-chat',
        'kimi-k2.5', 'kimi-k2', 'moonshot-v1-8k',
        'glm-4.7-flash', '-air',
        'qwen-turbo', 'qwen-flash',
        'flash-lite', 'flash', 'small',
      ],
    ];

    return [
      'anthropic' => [
        self::REASONING => ['opus'],
        self::TASK => ['sonnet'],
        self::FAST => ['haiku'],
      ],
      // Refreshed 2026-08-02, when `openai` became connectable again and these
      // needles therefore became REACHABLE. They had named the GPT-4/o-series
      // generation OpenAI retired on 2026-07-25 — harmless while no adapter could
      // serve the provider, and a fallback that matches nothing the moment one
      // can. The curated document (`models.yml`) is still tried first; this is
      // what catches an account whose catalogue names none of its candidates.
      // 2026-12-17 (0580): GPT-6 renamed the tiers — astra is the top model, sol the
      // middle one (sol was the TOP of 5.6), luna the small one. `-astra` / `-sol`
      // are version-free so 6.x point releases still match; either sol is a sound
      // reasoning landing place.
      'openai' => [
        self::REASONING => ['-astra', '-sol', 'gpt-5.6-terra', 'gpt-5.6', 'gpt-5'],
        self::TASK => ['gpt-6-luna', 'gpt-5.6-luna', 'gpt-5.6', 'gpt-5'],
        self::FAST => ['nano', 'mini', 'luna'],
      ],
      // Mistral had no entry at all until it became connectable. `magistral` is
      // Mistral's reasoning family and a distinct id rather than a `mistral-*`
      // match, so it needs its own needle; `ministral` is the small/cheap line and
      // must be listed before `mistral-small` or the longer family wins the FAST
      // role. Medium is the model the curated document actually backs, so it is
      // the safe landing place for both of the thinking roles.
      'mistral' => [
        self::REASONING => ['magistral', 'mistral-large', 'mistral-medium'],
        self::TASK => ['mistral-medium', 'mistral-small'],
        self::FAST => ['ministral', 'mistral-small'],
      ],
      // OpenRouter aggregates many vendors; ids are namespaced (e.g.
      // "anthropic/claude-opus-5", "openai/gpt-5-mini"), so the needles favour
      // a strong frontier model for reasoning and a cheap one for fast. The
      // OpenAI needles mirror the `openai` entry above (gpt-5 families), which
      // replaced the GPT-4/o-series generation retired 2026-07-25.
      'openrouter' => [
        self::REASONING => ['opus', 'gpt-5.6-sol', 'gpt-5.6-terra', 'gpt-5', 'gemini-2.5-pro', 'pro'],
        self::TASK => ['sonnet', 'gpt-5.6-luna', 'gpt-5', 'gemini-2.5-flash'],
        self::FAST => ['haiku', 'nano', 'mini', 'flash'],
      ],
      // Both multi-vendor ids share ONE needle set, defined above as
      // $multiVendor — they used to be two identical literals kept in sync by
      // hand, and a vendor family added to one of them would silently not exist
      // in the other.
      //
      // `litellm` is retained even though it is no longer a provider id: a stored
      // role binding may still name it.
      'litellm' => $multiVendor,
      // The entry that actually gets consulted: a LiteLLM proxy — and every
      // direct chat-completions vendor — is now reached as `openai_compatible`.
      // Without it the provider had NO hints at all, and because it reports
      // isProxy() === FALSE the curated document's candidates cannot reach it
      // either (they are tried against proxies only) — so every role fell all
      // the way to "the first model in the pool" and all four tiers resolved
      // identically, which is precisely what the Forge demo showed.
      'openai_compatible' => $multiVendor,
      // The named presets — the same adapter with a baked base URL, so the same
      // needles apply, and a single-vendor catalogue can only match its own
      // families anyway. Sharing the set rather than splitting out four
      // single-vendor entries is deliberate: a preset must never be the reason a
      // family's needles exist in one place and not the other, and these ids are
      // also reachable through the generic row.
      'deepseek' => $multiVendor,
      'kimi' => $multiVendor,
      'glm' => $multiVendor,
      'qwen' => $multiVendor,
    ];
  }

  /**
   * All role ids, in display order.
   *
   * @return list<string>
   */
  public static function ids(): array {
    return array_keys(self::definitions());
  }

  /**
   * Whether a string is a known role id.
   *
   * Covers the chat-tier roles ({@see self::definitions()}) PLUS the out-of-band
   * capability roles ({@see self::IMAGE}, {@see self::VISION}), so
   * {@see \Drupal\aincient_core\ModelRoleResolver::bind()}/`resolve()` accept them
   * even though they never appear in the chat-tier UI.
   */
  public static function isRole(string $role): bool {
    return isset(self::definitions()[$role]) || in_array($role, [self::IMAGE, self::VISION], TRUE);
  }

}
