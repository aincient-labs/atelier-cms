import type { ConsoleMessage, TurnAdapter, TurnResult } from "./aui";
import type { StudioCatalog } from "./studios";
import type { CapabilityChip } from "./capabilities";
import { answerWent, takeStagedInterruptAnswer } from "./interrupt-state";
import { clearBrandGlimpse } from "./brand-state";
import { showBrandGlimpse } from "./brand-preview-ops";
import { rememberThreadTitle } from "./thread-meta";
import { clearRunStatus, setRunStatus } from "./run-status";
import { addSessionUsage, addUsage, EMPTY_USAGE, type UsageTotal } from "./usage-state";
import { apiUrl, technicalDetail } from "./console-config";
import { describeStep } from "./step-vocabulary";
import { providerFailureFields } from "./provider-failure";
import { aboutNow, readyTurn, takeReady } from "./turn-body";
import { expectEdits } from "./pending-edits";
import { turnLine } from "./turn-line";
import { claimTurn, dropBubble, releaseTurn, takePickUp, wantTail } from "./turn-pickup";
import { carries, turnSaid, went } from "./turns";
import { NotYetError } from "./wait";

/**
 * Adapters connect the assistant-ui runtime to a backend.
 *
 * Two adapters live here:
 *  - `mockAdapter`  — client-side canned reply, no network (frontend-first dev).
 *  - `httpAdapter`  — POSTs to Drupal's `/atelier/chat` and parses the typed SSE
 *                     event protocol (status/token/tool_call/tool_result/preview/result/
 *                     error/done) into cumulative assistant-ui content.
 *
 * Swap is a config flag: `drupalSettings.aincientChat.mock = false` → real backend.
 */

export type AincientSettings = {
  endpoint?: string;
  /**
   * The SPA client-route base the console is mounted at (e.g. "/atelier"),
   * server-injected from the console route. Read via {@link consoleBase}; the
   * URL codec anchors every deep link and same-surface check here.
   */
  basePath?: string;
  /**
   * The JSON-API prefix every console fetch is built against — decoupled from
   * {@link basePath} so the backend can be relocated. Read via {@link apiBase}
   * / {@link apiUrl}; defaults to basePath when unset.
   */
  apiBase?: string;
  mock?: boolean;
  /** Legacy bare display name (pre-`viewer` shell). Prefer {@link viewer}. */
  user?: string;
  /**
   * Read-only identity card for the account flyout — so the operator never has
   * to visit Drupal's /user/N page. Restricted to Atelier-meaningful fields;
   * `roles` excludes the locked "Authenticated user" role. Server-injected.
   */
  viewer?: {
    /** The EARNED display name ('' until the owner offers one — study 02,
     *  Plate 14: never the machine username, never mined from the email). */
    name: string;
    email?: string | null;
    avatarUrl?: string | null;
    initial: string;
    roles?: string[];
    /** Joined date in owner words — "Jul 2" (with year when not this year). */
    since?: string;
  };
  /** Drupal's "User account menu" links (access-checked, sorted) — e.g. Log out. */
  accountMenu?: { title: string; url: string }[];
  /**
   * Whether to offer the "Studio backend" (/admin — the curated Atelier
   * landing) link in the account flyout. Server-gated on the admin-overview
   * permission so a non-admin never sees a door they can't open.
   */
  canAdmin?: boolean;
  theme?: string;
  allowThemeSwitch?: boolean;
  /**
   * The studio → agents catalog. The console is always in exactly one studio;
   * each studio owns a set of agents (FlowDrop workflows, with per-flow welcome
   * metadata) and a default a new conversation pins. Keyed by studio key (shared
   * with the front-end registry + the backend `Studio` enum).
   */
  studios?: Record<string, StudioCatalog>;
  /** The studio a fresh console session opens in. */
  defaultStudio?: string;
  /**
   * The studio keys this user is permitted to enter (General + every specialised
   * studio they hold `use aincient studio <key>` for). The authoritative access
   * gate: the switcher only offers studios in this list, so EDITOR-ONLY studios
   * (e.g. Globals, which has no server agent and is enabled client-side) are
   * gated too — not just the agent-bearing ones already filtered out of
   * `studios`. Absent (older shell) ⇒ no gate (every registered studio shown).
   */
  studioAccess?: string[];
  /**
   * What this install can DO, in three product verbs (Write / Describe / Draw),
   * each available or needs-setup. Computed server-side, because the same
   * booleans generate the agent's system-prompt capability block — so the chips
   * and the model cannot disagree. Absent (older shell) ⇒ no row is rendered.
   */
  capabilities?: CapabilityChip[];
  /**
   * First-run onboarding. Present (and `needed`) only on an unconfigured site;
   * when set, the console renders the full-screen wizard instead of the chat.
   * Injected server-side by aincient_onboarding (hook_aincient_console_settings_alter).
   */
  onboarding?: OnboardingSettings;
  /**
   * Which surface the shell mounts. Absent = the console. `"kit"` = the kit
   * gallery (`/atelier/dev/kit`, ConsoleController::kitGallery, dev mode only),
   * loaded as its own chunk so the console never carries it.
   */
  view?: "kit";
  /**
   * Human-readable name of the provider an attached image is sent to (e.g.
   * "Anthropic"), so the composer consent line can name it instead of the generic
   * "your connected AI provider". Server-resolved from the VISION role (where the
   * image bytes go — the pre-describe seam). Null/absent ⇒ nothing resolvable, and
   * the consent line stays generic. A consent affordance, not a security control.
   */
  provider?: string | null;
};

/** An AI provider (or key group) offered in the wizard's multi-connect picker. */
export type OnboardingProvider = {
  id: string;
  label: string;
  description?: string;
  /**
   * How the connect step authenticates — the provider's own declared shape.
   *
   * `api_key` is one field; `host` is one field that happens to be a URL and is
   * the whole credential (Ollama); `api_key_endpoint` is TWO fields, a key and
   * the base URL to call (any OpenAI-compatible endpoint).
   */
  auth?: "api_key" | "api_key_endpoint" | "host";
  /** What this provider (or key group) can do — drives the Chat/Image badges. */
  capabilities?: { chat?: boolean; image?: boolean };
  /** The highlighted "first choice" slot (sponsorship seam). */
  recommended?: boolean;
  /** Reserved for the promotion layer — render a "Sponsored" label when true. */
  sponsored?: boolean;
  /** Already configured and ready to use (a key is stored). */
  usable?: boolean;
  /**
   * Configured by the deployment's environment rather than by an operator.
   *
   * Usable, but not manageable here: the server refuses a connect or disconnect
   * for these, because it can neither out-rank the variable nor unset it. The
   * row renders as settled instead of offering a form that would do nothing.
   */
  managed?: boolean;
  /**
   * Our curated guidance label — "recommended" | "tested" | "not-recommended",
   * or "" when we've said nothing. Distinct from `recommended` (the single
   * promoted highlight slot).
   */
  recommendation?: string;
};

/** An Atelier model role — a semantic capability tier the user binds a model to. */
export type OnboardingRole = {
  id: string;
  label: string;
  description: string;
  /** Which model pool the role's picker draws from. Defaults to "chat". */
  pool?: "chat" | "image";
  /** Skippable — never blocks finishing (Vision falls back; Image is off-by-default). */
  optional?: boolean;
};

/** A connected provider's returned models + per-role suggestions (provider:model). */
export type OnboardingConnectResult = {
  models?: { chat?: Record<string, string>; image?: Record<string, string> };
  suggested?: Record<string, string>;
  /** Presets recomputed across every connected provider (see OnboardingPresets). */
  presets?: OnboardingPresets;
};

/**
 * A curated preset — "what are you optimising for?" — from the published
 * recommendation document. The wizard offers these instead of making a beginner
 * answer five independent vendor-model questions.
 */
export type OnboardingProfile = {
  id: string;
  label: string;
  description?: string;
};

/** profile id → role id → "provider:model", precomputed server-side. */
export type OnboardingPresets = Record<string, Record<string, string>>;

/** Where the current suggestions came from, for the "Check for updates" line. */
export type OnboardingRecommendationsMeta = {
  /** The document's own date, e.g. "2026-07-25". */
  updated?: string;
  /** "bundled" (shipped with this release) or "remote" (explicitly fetched). */
  source?: "bundled" | "remote";
  /** Unix seconds of the last successful fetch; null when never fetched. */
  fetchedAt?: number | null;
  /** The published document's URL — shown so the fetch is never a surprise. */
  url?: string;
};

export type OnboardingSettings = {
  needed?: boolean;
  /** Multi-connect: validate + store ONE provider's credential; returns its models. */
  connectProviderUrl?: string;
  /** Multi-connect: bind role → provider:model across all connected providers. */
  finalizeUrl?: string;
  /** Legacy single-provider endpoints (the in-chat onboarding panel). */
  validateUrl?: string;
  saveUrl?: string;
  providers?: OnboardingProvider[];
  recommended?: string;
  /** The model-role taxonomy behind the per-role pickers (display order). */
  roles?: OnboardingRole[];
  /** Whether THIS user may configure AI (else show "ask your admin"). */
  canConfigure?: boolean;
  /** A re-run on a configured site (vs genuine first-run): skippable + pre-filled. */
  forced?: boolean;
  /** Admin on a configured site — the user menu may offer re-entry (no wizard shown). */
  canReenter?: boolean;
  /** Existing role bindings as `{role: "provider:model"}` — seeds the models step. */
  current?: Record<string, string>;
  /**
   * The model catalogue enumerated from STORED keys (chat + image, each
   * "provider:model" => label). Seeds the models step on load so it lists every
   * connected provider's models independent of in-session connects — the seam
   * that decouples the models step from "Connect your AI".
   */
  catalog?: { chat?: Record<string, string>; image?: Record<string, string> };
  /**
   * Curated quality label per available model ("provider:model" =>
   * "recommended" | "tested" | "not-recommended"). Anything absent is "untested".
   */
  modelLabels?: Record<string, string>;
  /** Remove a provider's stored credential (the Connect step's Disconnect action). */
  disconnectUrl?: string;
  /** The curated cost-vs-quality profiles, in display order. */
  profiles?: OnboardingProfile[];
  /** Which profile the models step opens on when nothing is in force yet. */
  defaultProfile?: string;
  /**
   * The profile ACTUALLY in force, or '' for Custom (models picked per role).
   *
   * The operator's stored intent, not a guess. Auto mode's whole promise is that
   * a tier is the only model decision they ever make, so the site has to be able
   * to say which one it is — and a recommendations refresh has to be able to
   * honour it. Inferring it from "are there bindings?" made every configured site
   * report Custom.
   */
  activeProfile?: string;
  /** The recommendations date `activeProfile` last resolved against ('' = Custom). */
  activeProfileUpdated?: string;
  /**
   * Every profile pre-resolved against what's actually connected, so switching
   * profiles is instant. A role absent from a profile's map stays unbound.
   */
  presets?: OnboardingPresets;
  /** Provenance of the suggestions above. */
  recommendationsMeta?: OnboardingRecommendationsMeta;
  /** Fetch the latest published recommendations (explicit operator action). */
  refreshRecommendationsUrl?: string;
  /**
   * Whether this site narrows what the tiers may pick, via
   * `aincient_core.model_preferences`. Only ever used to SAY so — a reshaped tier
   * that looks like ours but isn't is the one thing worth never leaving silent.
   */
  preferencesDeclared?: boolean;
  /**
   * At least one part of this payload could not be read server-side.
   *
   * The setup screen reads stored, upgraded-over state (a catalogue enumerated
   * from keys an older release wrote, the recommendations document, the profile
   * config). Any of it can be a shape this release no longer understands — which
   * used to 500 the whole console (atelier-cms #28). Each part now degrades to
   * its empty shape instead, and says so here so the wizard can show a notice
   * rather than an unexplained empty picker.
   */
  degraded?: boolean;
  /** Which payload keys degraded (e.g. ["profiles", "presets"]). */
  unavailable?: string[];
};

export function settings(): AincientSettings {
  const w = window as unknown as {
    aincientChat?: AincientSettings;
    drupalSettings?: { aincientChat?: AincientSettings };
  };
  // Primary: inline config the shell injects (reliable in a chrome-less page).
  // Fallback: Drupal's drupalSettings, if present.
  return w.aincientChat ?? w.drupalSettings?.aincientChat ?? {};
}

function lastUserText(messages: readonly { role: string; content: readonly unknown[] }[]): string {
  const last = [...messages].reverse().find((m) => m.role === "user");
  if (!last) return "";
  return (last.content as { type: string; text?: string }[])
    .filter((p) => p.type === "text")
    .map((p) => p.text ?? "")
    .join(" ");
}

// MOCK — streams a canned reply word-by-word. No network, no backend.
// First simulates a short workflow run (thinking pause + node trail) so the
// loading states can be shaped frontend-first.
const mockAdapter: TurnAdapter = {
  async *run({ messages, abortSignal }) {
    const text = lastUserText(messages);

    // Thinking pause — exercises the typing indicator.
    await new Promise((r) => setTimeout(r, 900));
    if (abortSignal.aborted) return;

    // A fake node trail — exercises the progress widget (incl. a tool step).
    const steps: NodeStep[] = [];
    const fakeNodes: [string, string, boolean?][] = [
      ["memory_read", "Read conversation memory"],
      ["agent_reason", "Reason about the request"],
      ["create_content", "Create content", true],
      ["invoke_capability", "Run the capability"],
    ];
    for (const [nodeId, label, tool] of fakeNodes) {
      await new Promise((r) => setTimeout(r, 650));
      if (abortSignal.aborted) return;
      steps.push({ nodeId, label, status: "completed", nodeTypeId: nodeId, elapsedMs: 412, ...(tool ? { tool } : {}) });
      yield { content: [progressPart(steps)] };
    }

    const reply =
      `(mock) Got it — you said: "${text}". ` +
      `I'm the Atelier operator console. Right now I'm running on a mock backend so we can ` +
      `shape the experience first. Soon I'll create content, run FlowDrop workflows, and more — ` +
      `all from this chat.`;
    let acc = "";
    for (const word of reply.split(" ")) {
      if (abortSignal.aborted) return;
      acc += (acc ? " " : "") + word;
      await new Promise((r) => setTimeout(r, 22));
      yield { content: [progressPart(steps), { type: "text", text: acc }] };
    }
  },
};

/* ------------------------------------------------------------- node progress */

/** One executed workflow node, as relayed by the backend's `node` frames. */
export type NodeStep = {
  nodeId: string;
  label: string;
  status: string;
  nodeTypeId?: string;
  elapsedMs?: number;
  error?: string;
  /**
   * Present ONLY when this failure was a provider fault, as the machine-readable
   * kind the backend classified it with (`auth`, `rate_limit`, `unavailable`,
   * `model_missing`, `too_long`, `refused`, `rejected`, `unknown`). Its presence
   * is what turns a red node into a calm card — see `provider-failure.ts`.
   */
  errorKind?: string;
  /**
   * The one action that kind earns, chosen server-side and already resolved to a
   * URL (the models form, off Drupal's route table). Absent for the six kinds that
   * offer nothing. NAVIGATION only — never a re-send.
   */
  errorAction?: { label: string; href: string };
  /**
   * TRUE when the backend GRANTED a re-send of this turn: a transient kind AND a
   * turn in which no tool had yet applied anything. Never inferred client-side.
   */
  errorRetry?: boolean;
  /** Why no Retry is offered, when the backend chose to say it out loud. */
  errorNote?: string;
  /** TRUE when this step was a tool call (recorded as a pipeline job). */
  tool?: boolean;
};

/**
 * The live execution trail as a single synthetic tool-call part. It is NOT a
 * real tool call — it reuses the tool-part channel so the trail renders inside
 * the message like tool output (see `progress-widget.tsx`). One stable id per
 * message; every yield replaces it with the grown steps list.
 */
function progressPart(steps: NodeStep[]) {
  return {
    type: "tool-call" as const,
    toolCallId: "aincient_progress",
    toolName: "aincient_progress",
    args: { steps } as unknown as JsonObject,
    argsText: "",
  };
}

/**
 * The per-turn token-usage footer as a single synthetic tool-call part — same
 * channel as the progress trail (see `progressPart`), rendered by
 * `usage-footer.tsx`. It sums every `usage` frame the turn emitted (operator
 * step + any sub-agent calls). One stable id per message; every yield replaces
 * it with the grown total. Live-only, like the trail (not re-hydrated on
 * reload).
 */
function usagePart(usage: UsageTotal) {
  return {
    type: "tool-call" as const,
    toolCallId: "aincient_usage",
    toolName: "aincient_usage",
    args: { usage } as unknown as JsonObject,
    argsText: "",
  };
}

/* --------------------------------------------------------------- SSE parsing */

type SseFrame = { event: string; data: Record<string, unknown> };

// Structurally matches assistant-ui's ReadonlyJSONObject (from assistant-stream,
// a transitive dep) without importing across the package boundary.
export type JsonValue = string | number | boolean | null | readonly JsonValue[] | { readonly [k: string]: JsonValue };
export type JsonObject = { readonly [k: string]: JsonValue };

/**
 * Parse a `ReadableStream` of `text/event-stream` bytes into typed frames.
 *
 * Frames are `event: <type>\n` + `data: <json>\n\n`. We buffer across chunk
 * boundaries (a frame can split mid-flush) and split on the blank-line delimiter.
 */
export async function* parseSse(
  body: ReadableStream<Uint8Array>,
  abortSignal: AbortSignal,
): AsyncGenerator<SseFrame> {
  const reader = body.getReader();
  const decoder = new TextDecoder();
  let buffer = "";

  try {
    while (true) {
      if (abortSignal.aborted) return;
      const { done, value } = await reader.read();
      if (done) break;
      buffer += decoder.decode(value, { stream: true });

      // SSE separates events with a blank line; tolerate \r\n too.
      let sep: number;
      while ((sep = indexOfFrameEnd(buffer)) !== -1) {
        const raw = buffer.slice(0, sep);
        buffer = buffer.slice(sep).replace(/^(\r?\n){1,2}/, "");
        const frame = toFrame(raw);
        if (frame) yield frame;
      }
    }
    // Flush any trailing frame without a closing blank line.
    const frame = toFrame(buffer);
    if (frame) yield frame;
  } finally {
    reader.cancel().catch(() => {});
  }
}

function indexOfFrameEnd(buf: string): number {
  const lf = buf.indexOf("\n\n");
  const crlf = buf.indexOf("\r\n\r\n");
  if (lf === -1) return crlf;
  if (crlf === -1) return lf;
  return Math.min(lf, crlf);
}

function toFrame(raw: string): SseFrame | null {
  let event = "message";
  const dataLines: string[] = [];
  for (const line of raw.split(/\r?\n/)) {
    if (line.startsWith("event:")) {
      event = line.slice(6).trim();
    } else if (line.startsWith("data:")) {
      dataLines.push(line.slice(5).replace(/^ /, ""));
    }
    // Ignore comments (`:`) and other fields (id/retry) — we don't use them.
  }
  if (dataLines.length === 0 && event === "message") return null;
  let data: Record<string, unknown> = {};
  const payload = dataLines.join("\n");
  if (payload) {
    try {
      data = JSON.parse(payload);
    } catch {
      data = { text: payload };
    }
  }
  return { event, data };
}

export const base = (): string => settings().endpoint ?? apiUrl("/chat");

/* ---------------------------------------------------------------- HTTP adapter */

// Monotonic across the whole SPA session (NOT per-run): the live `toolCallId`
// must be unique for every tool call in the thread, because the widget tools
// (page_preview, brand_preview) de-dupe op-applies by toolCallId in a
// module-global Set. A per-run counter resets to 0 each turn, so the first
// widget of turn N collided with turn 1's (`page_preview-0`) and its ops were
// silently skipped — a followup edit never reached the preview. The reload path
// keys ids on the message id, so it's unaffected; only the live path needs this.
let liveToolSeq = 0;

/** The draft the turn is about is not ready, and why. */
const notSent = (e: unknown): never => {
  throw e instanceof NotYetError ? new Error(`Your message was not sent. ${e.message}`) : e;
};

// REAL — POSTs to the Drupal SSE endpoint and parses our event protocol into
// cumulative assistant-ui content (each yield carries the FULL content so far).
// The active thread's backend id is supplied by `getThreadId` (the remote
// thread-list runtime owns thread identity now; see runtime.tsx).
export function makeHttpAdapter(getThreadId: () => Promise<string>): TurnAdapter {
  return {
  async *run({ messages, abortSignal }) {
    const threadId = await getThreadId();

    // An answered HITL pause: the widget staged the structured answer and
    // appended the user bubble; this run resumes the paused workflow instead
    // of starting a turn. The continuation streams the same event protocol,
    // so everything below (trail, interrupts, result) renders as a normal
    // new assistant message.
    const picked = takePickUp(threadId);
    const stagedAnswer = picked ? undefined : takeStagedInterruptAnswer(threadId);

    // A message from the queue comes with everything it is sent with: read when it
    // left, so nothing is awaited here any more. One without is made ready now.
    const last = [...messages].reverse().find((m) => m.role === "user");
    const turn = picked || stagedAnswer
      ? null
      : (takeReady(last?.metadata?.custom?.turn) ??
        (await readyTurn({ message: lastUserText(messages), about: aboutNow(threadId), refs: [] }, threadId, "wait").catch(notSent))());
    const said = last?.metadata?.custom?.turn;
    const number = picked?.number ?? stagedAnswer?.number ?? (typeof said === "string" ? said : crypto.randomUUID());
    carries(threadId, number);
    if (stagedAnswer) claimTurn(number, stagedAnswer.uuid);
    let taken = false;
    turn?.left();
    const line = turnLine({
      url: stagedAnswer ? `${base()}/interrupt/${encodeURIComponent(stagedAnswer.uuid)}` : base(),
      number,
      conversation: threadId,
      body: picked ? undefined : stagedAnswer ? { response: stagedAnswer.response, thread_id: threadId } : turn!.body,
      card: picked?.card ?? stagedAnswer?.uuid,
      signal: abortSignal,
      say: (words) => setRunStatus(threadId, words),
      accepted: () => {
        taken = true;
        if (stagedAnswer) answerWent(stagedAnswer.uuid, "accepted");
      },
      stored: () => {
        taken = true;
        if (stagedAnswer) answerWent(stagedAnswer.uuid, "accepted");
        went(number, threadId, "stored");
      },
      later: ({ event, data }) => {
        // The studio named the thread after its first exchange: rename the
        // sidebar row live (the /threads listing persists it).
        if (event === "thread_title" && typeof data.title === "string" && data.title) rememberThreadTitle(String(data.thread_id ?? threadId), data.title);
      },
    });

    // Assembled content. `text` is the running answer; `steps` is the live
    // node-execution trail (one synthetic progress part, first); `tools` are
    // tool-call parts rendered above the text. All re-emitted on every yield.
    let text = "";
    const steps: NodeStep[] = [];
    const tools: {
      type: "tool-call";
      toolCallId: string;
      toolName: string;
      args: JsonObject;
      argsText: string;
      result?: unknown;
    }[] = [];
    const toolIndexByName = new Map<string, number>();
    // Running token/cost total for THIS turn (the footer); the session total
    // lives in the per-thread side store.
    let usage: UsageTotal = EMPTY_USAGE;

    // What the server kept of it, where the line did not bring it.
    let kept: TurnResult["content"] | null = null;

    const snapshot = (): TurnResult => ({
      content: kept ? [...(steps.length ? [progressPart(steps)] : []), ...kept] : [
        ...(steps.length ? [progressPart(steps)] : []),
        ...tools,
        ...(text ? [{ type: "text" as const, text }] : []),
        ...(usage.calls > 0 ? [usagePart(usage)] : []),
      ],
    });

    try {
      while (true) {
        const next = await line.next();
        if (next.done) {
          const end = next.value;
          if (end.how === "cut") {
            // Given up without a word about it: the card opens again, unless the
            // conversation says that it was answered.
            if (stagedAnswer && !taken) {
              answerWent(stagedAnswer.uuid, "unsure");
              dropBubble(threadId, number);
              wantTail(threadId);
            }
            return;
          }
          releaseTurn(number);
          turnSaid(threadId, end.how === "back" ? (end.back.why === "busy" || end.back.why === "card" ? "done" : "failed") : end.how);
          if (end.how === "back") {
            // Certainly nothing was done: the words go back to the person.
            if (stagedAnswer) {
              answerWent(stagedAnswer.uuid, end.back);
              // Answered elsewhere, or gone: show what became of the card.
              if (end.back.why !== "unsent" && end.back.why !== "busy") wantTail(threadId);
            }
            went(number, threadId, end.back);
            return;
          }
          went(number, threadId, "stored");
          break;
        }
        const { event, data } = next.value;
        switch (event) {
          case "history": {
            const messages = data.messages as ConsoleMessage[];
            // A card that was answered in another tab is still open here.
            if (data.missing || picked?.card) wantTail(threadId);
            const mine = picked === undefined || picked.mine;
            kept = messages.flatMap((m) => m.content as unknown as NonNullable<typeof kept>).map((part) => {
              if (part.type !== "tool-call" || !mine) return part;
              // Sent from this tab, so what it changes is still to be applied here;
              // what was already is known by the card's id.
              const { __historical, __homed, ...args } = part.args as Record<string, JsonValue>;
              if (part.toolName === "page_preview" && !args.written && part.toolCallId) expectEdits(part.toolCallId, threadId);
              return { ...part, args };
            });
            yield snapshot();
            break;
          }

          case "token":
            // Incremental delta — append. (Backend currently sends one chunk.)
            text += String(data.text ?? "");
            yield snapshot();
            break;
  
          case "result":
            // Authoritative final text — replace, so it's idempotent whether or
            // not a `token` frame preceded it.
            text = String(data.text ?? text);
            yield snapshot();
            break;
  
          case "tool_call": {
            const name = String(data.name ?? "tool");
            const args = (data.arguments as JsonObject) ?? {};
            // The server's, the same in the history; it had none before 0.45.0.
            const toolCallId = typeof data.id === "string" ? data.id : `${name}-${liveToolSeq++}`;
            // Not written by the server: the page studio puts them on the page.
            if (name === "page_preview" && !args.written) expectEdits(toolCallId, threadId);
            const idx = tools.push({
              type: "tool-call",
              toolCallId,
              toolName: name,
              args,
              argsText: JSON.stringify(args),
            }) - 1;
            toolIndexByName.set(name, idx);
            yield snapshot();
            break;
          }
  
          case "preview": {
            // A transient repaint, not a transcript entry: the preview paints
            // it while the turn works, and the draft stays as it is. The
            // authoritative widget lands at end-of-turn as a `tool_call` and is
            // the only one persisted — which is what keeps the live view and a
            // reloaded thread showing the same cards (DECISIONS 0381). No
            // `yield` on purpose: there is no content change to snapshot.
            if (String(data.name ?? "") === "brand_preview") {
              showBrandGlimpse((data.arguments as JsonObject) ?? {});
            }
            break;
          }

          case "tool_result": {
            const name = String(data.name ?? "tool");
            const idx = toolIndexByName.get(name);
            if (idx !== undefined) tools[idx].result = data.output;
            yield snapshot();
            break;
          }
  
          case "interrupt": {
            // A human-in-the-loop pause (e.g. a FlowDrop ChoiceNode). Render it
            // as a tool-call part; `FlowDropChoiceToolUI` shows the choices and
            // owns the resolve→resume round-trip. The turn ends after `done`.
            tools.push({
              type: "tool-call",
              toolCallId: `flowdrop_choice-${String(data.uuid ?? "")}`,
              toolName: "flowdrop_choice",
              args: {
                uuid: String(data.uuid ?? ""),
                prompt: String(data.prompt ?? "Please choose:"),
                schema: (data.schema as JsonObject) ?? {},
                threadId,
              },
              argsText: "",
            });
            yield snapshot();
            break;
          }
  
          case "usage": {
            // One metered AI call (input/output/cached tokens + estimated USD
            // cost). Fold into the turn footer AND the running session total.
            const delta = {
              input: Number(data.input ?? 0),
              output: Number(data.output ?? 0),
              cached: Number(data.cached ?? 0),
              // null = the backend could not price this call. Kept as null
              // (never 0) so the footer hides the $ instead of under-stating it.
              cost: data.cost_usd == null ? null : Number(data.cost_usd),
            };
            usage = addUsage(usage, delta);
            addSessionUsage(threadId, delta);
            yield snapshot();
            break;
          }

          case "error": {
            // RENDER the error; don't throw it. Throwing rejects the run and the
            // runtime discards the partial content, so the turn collapsed to an
            // EMPTY BUBBLE — the dispatcher's "the flow failed, please try
            // again" was genuinely on the wire and the user saw a blank reply
            // and a spinner that just stopped. That masked three separate
            // backend failures in one day, each reported as "it did nothing".
            // Ending the stream cleanly keeps whatever the turn produced (the
            // node trail, any tool cards) and puts the reason in the bubble.
            text = text
              ? `${text}\n\n${String(data.message ?? "The assistant returned an error.")}`
              : String(data.message ?? "The assistant returned an error.");
            yield snapshot();
            break;
          }
  
          case "status":
            // Transient progress — not message content. Feeds the thinking
            // indicator via the run-status side store. Frames flagged `debug`
            // (the router's own reasoning) are ENGINE detail: they reach the
            // indicator only when the console runs with technical detail on.
            if (!data.debug || technicalDetail()) {
              setRunStatus(threadId, String(data.message ?? ""));
            }
            break;

          case "node": {
            // One workflow node finished — grow the live work trail.
            const step: NodeStep = {
              nodeId: String(data.node_id ?? ""),
              label: String(data.label ?? data.node_id ?? "node"),
              status: String(data.status ?? "completed"),
              ...(data.node_type_id ? { nodeTypeId: String(data.node_type_id) } : {}),
              ...(typeof data.elapsed_ms === "number" ? { elapsedMs: data.elapsed_ms } : {}),
              ...(data.error ? { error: String(data.error) } : {}),
              // A provider fault (bad key, 429, missing model, truncated answer)
              // arrives as a failed node too, but it is not a crash: the frame
              // carries the classified kind and the one action it earns, and the
              // trail renders a calm card instead of red engine text.
              ...providerFailureFields(data),
              ...(data.tool ? { tool: true } : {}),
            };
            steps.push(step);
            // Narrate real work on the ONE live region (the thinking
            // indicator): a frame arrives when its node FINISHED, so the past
            // tense is the accurate thing to announce. Wiring stays silent —
            // "Prompt template" is not news to the person who asked for a page.
            const phrase = describeStep(step);
            if (phrase.kind === "work") {
              setRunStatus(threadId, phrase.past);
            }
            yield snapshot();
            break;
          }
  
          default:
            break;
        }
      }
    }
    finally {
      // The run is over (or failed/aborted) — drop the transient status line.
      clearRunStatus(threadId);
      // A result that is in clears it; this is for a turn without one. Later, as
      // the card of this turn may still be fetching what it wrote.
      setTimeout(clearBrandGlimpse, 1500);
    }

    // Guard against an empty stream so the message isn't left blank.
    if (kept === null && !text && steps.length === 0 && tools.length === 0) {
      yield { content: [{ type: "text", text: "" }] };
    }
  },
  };
}

export { mockAdapter };

export function isMock(): boolean {
  return settings().mock !== false;
}
