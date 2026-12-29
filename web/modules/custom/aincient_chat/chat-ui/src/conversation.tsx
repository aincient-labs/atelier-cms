/**
 * The conversation: transcript, composer and what stands in the composer's place.
 *
 * Like `App.tsx` it takes the layout primitives, and only those, straight from
 * the vendor: they are markup. Hooks come from `./aui` (see `aui/seam.test.ts`).
 */
import { acceptOf } from "./uploads";
import { useCallback, useEffect, useRef, useState, useSyncExternalStore } from "react";
import {
  ThreadPrimitive,
  MessagePrimitive,
  ComposerPrimitive,
  ActionBarPrimitive,
} from "@assistant-ui/react";
import { MarkdownTextPrimitive } from "@assistant-ui/react-markdown";
import remarkGfm from "remark-gfm";
import {
  DictationAdapter,
  useComposerHandle,
  useComposerState,
  useConsoleChat,
  useConsoleThread,
  useThreadState,
  useTurnState,
} from "./aui";
import { isMock, settings } from "./adapter";
import { wrapUp } from "./wrap-up";
import { starterAsks, useActiveStudio, useActiveThreadWorkflow, useSelectedWorkflow } from "./flow";
import { CapabilityChips } from "./capability-chips";
import { takeComposerPrefill } from "./composer-prefill";
import { PanelBar } from "./kit/panel-bar";
import { Button, IconButton } from "./kit/button";
import { agentsForStudio, studioOfAgent, studioVerbs } from "./studios";
import { consoleNav } from "./console-nav";
import { AssistantWatches } from "./who-is-writing";
import { loadOlderPage, useActiveThreadWindowEdge } from "./thread-pages";
import { syncPendingInterrupt } from "./thread-sync";
import { stopTurn, useTurnPhase } from "./turns";
import { sendTurn, takeAlong } from "./turn-queue";
import { ConvoPeek } from "./convo-peek";
import { QueueList } from "./queue-list";
import { useActiveThreadRunStatus } from "./run-status";
import { isConsoleHref } from "./surface-nav";
import { SessionUsageChip } from "./usage-footer";
import { NameInvite } from "./name-invite";
import { ToolUsageCard } from "./tool-card";
import {
  MenuIcon,
  AtelierMark,
  PlusIcon,
  SendIcon,
  StopIcon,
  MicIcon,
  ChevronDownIcon,
  ChevronUpIcon,
  CopyIcon,
  CheckIcon,
  XIcon,
  ArrowDownIcon,
  PaperclipIcon,
  SpinnerIcon,
  DocumentIcon,
} from "./kit/icons";
import { MarkdownImage } from "./markdown-image";
import { useConvoInert, useStudioUI } from "./kit/studio-ui";
import { ErrorBoundary } from "./kit/error-boundary";
import { ThreadEndState } from "./thread-end-state";
import { useThreadLeaving } from "./thread-leave";
import {
  getPendingWrapup,
  requestWrapup,
  subscribeWrapup,
  threadPublished,
} from "./thread-seal";
import { useThreadRemoteId, useThreadSealed } from "./thread-seal-hooks";
import { composerMode } from "./console-machine";
import { MESSAGE_ANCHOR_ATTR } from "./message-anchor";
import { attachFile, getAttachments, removeAttachment, subscribeAttachments } from "./attachment-state";
import { useGuardedNewChat, useGuardedSwitch } from "./switch-guard";
import { RoomAgentPicker } from "./room-agent-picker";

/* ------------------------------------------------------------------ markdown */
/**
 * Chat links are real links. A link INTO the console (`/atelier/*`) is a
 * within-workspace move — it opens in the SAME tab (surface-nav policy), so the
 * agent can hand you to another room without spawning tabs. Everything else is
 * output: a live-site link ("view the page at /node/5") or an external URL opens
 * in a NEW tab so the conversation never navigates away mid-stream (external
 * also gets noreferrer).
 */
function ChatLink({ href, children, ...rest }: React.AnchorHTMLAttributes<HTMLAnchorElement>) {
  if (!href) return <span {...rest}>{children}</span>;
  let internal = true;
  try {
    internal = new URL(href, window.location.origin).origin === window.location.origin;
  } catch {
    /* unparsable → treat as external, be strict */
    internal = false;
  }
  const workspace = isConsoleHref(href);
  return (
    <a
      {...rest}
      href={href}
      target={workspace ? undefined : "_blank"}
      rel={internal ? "noopener" : "noopener noreferrer"}
    >
      {children}
    </a>
  );
}

function MarkdownText() {
  // remark-gfm autolinks bare URLs ("https://…") the agent emits as plain text.
  return (
    <MarkdownTextPrimitive
      remarkPlugins={[remarkGfm]}
      components={{ a: ChatLink, img: MarkdownImage }}
    />
  );
}

/* ------------------------------------------------------------------- messages */
/** "2:32 PM" today, "Jun 5 · 2:32 PM" otherwise. Empty when unknown. */
function messageTime(d: Date | undefined): string {
  if (!d) return "";
  const time = d.toLocaleTimeString([], { hour: "numeric", minute: "2-digit" });
  return d.toDateString() === new Date().toDateString()
    ? time
    : `${d.toLocaleDateString([], { month: "short", day: "numeric" })} · ${time}`;
}

/** The shape the HITL widget/adapter stamp on resolved-interrupt turns. */
type HitlAction = { verb: string; by?: string };

/**
 * A resolved HITL interrupt as a system-style event chip ("✓ admin approved ·
 * 8:56 PM"), centered between the bubbles. It IS a user-role message (the
 * answer resumes the workflow like any turn), but visually it's an action the
 * account performed — clicked, not typed. `by` names whoever resolved the
 * interrupt: an approval can also happen outside this thread (a pending-
 * interrupts inbox), so the actor isn't assumed to be the viewer.
 */
function ActionEvent({ action }: { action: HitlAction }) {
  const time = messageTime(useTurnState((m) => m.createdAt));
  const label = useTurnState((m) =>
    m.content
      .filter((p): p is { type: "text"; text: string } => p.type === "text")
      .map((p) => p.text)
      .join(" ")
      .trim(),
  );
  const declined = action.verb === "declined";
  return (
    <MessagePrimitive.Root className="ain-msg ain-msg--action">
      <div className="ain-action" data-declined={declined || undefined}>
        {declined ? <XIcon className="ain-action__icon" /> : <CheckIcon className="ain-action__icon" />}
        <span>
          <strong>{action.by || "Someone"}</strong>{" "}
          {action.verb === "chose" ? (
            <>chose <strong>{label}</strong></>
          ) : (
            action.verb
          )}
        </span>
        {time && <span className="ain-action__time">· {time}</span>}
      </div>
    </MessagePrimitive.Root>
  );
}

function UserMessage() {
  const time = messageTime(useTurnState((m) => m.createdAt));
  // A HITL answer is an action, not typed chat — render the event chip.
  const action = useTurnState(
    (m) => (m.metadata?.custom as { hitlAction?: HitlAction } | undefined)?.hitlAction,
  );
  if (action) return <ActionEvent action={action} />;
  // No byline, no avatar (study 02, Plate 9): the user's words sit
  // right-aligned in the ONE cinnabar-tinted surface on screen — that
  // placement + tint IS the attribution. The timestamp surfaces on hover.
  return (
    <MessagePrimitive.Root className="ain-msg ain-msg--user">
      <div className="ain-msg__col">
        <div className="ain-bubble">
          <MessagePrimitive.Parts />
        </div>
        {time && <span className="ain-msg__hovertime">{time}</span>}
      </div>
    </MessagePrimitive.Root>
  );
}

/**
 * The live "the backend is working" row: a 5-cell pixel bar + the latest
 * transient `status` frame ("Getting started…", "Generated an image" — the
 * owner words for the newest completed step; see `step-vocabulary.ts`, and
 * `run-status.ts` for why this is the only live region that narrates a turn).
 * Shown inside the bubble while the turn runs and no answer text
 * has arrived — the FlowDrop turn executes synchronously server-side, so
 * without this the bubble sat empty (and felt stuck) for the whole run.
 *
 * The bar escalates with elapsed time (styling keyed off data-stage) so a
 * long run is visibly acknowledged instead of looping the same calm
 * animation forever: 0–10s a calm blink, 10–30s a sweep, 30s+ a hot fast
 * sweep — the logo's spectrum heating up. The stage label is only the
 * FALLBACK text: a live status frame is more specific and keeps precedence.
 * "Running", not "Thinking" — a workflow turn may not involve AI at all.
 *
 * A RUNNING CLOCK sits beside the text, because the text can legitimately stand
 * still for a long time: a reasoning node routinely takes ~50s and FlowDrop
 * dispatches nothing until it finishes (its orchestrator has no job-STARTED
 * event), so between frames there is genuinely nothing new to say. A second-by
 * -second count is the honest answer — the run is alive, this is how long it has
 * been — and past 30s / 1m it carries the escalation the stage labels used to,
 * which a live status frame otherwise suppressed for the whole run.
 *
 * The clock is `aria-hidden`: this element is the turn's live region, and a
 * per-second counter inside it would announce itself every second.
 */
const RUN_STAGES = [
  { at: 0, label: "Running…" },
  { at: 10_000, label: "Still working…" },
  { at: 30_000, label: "Heavy lifting…" },
] as const;

/** The stage index for an elapsed-milliseconds reading (drives the bar's heat). */
function runStage(elapsedMs: number): number {
  let stage = 0;
  RUN_STAGES.forEach((s, i) => {
    if (elapsedMs >= s.at) stage = i;
  });
  return stage;
}

/**
 * The wait, in words: a clock, and past 30s a reason to keep waiting. Empty for
 * the first few seconds — a counter on a quick turn is just flicker.
 */
function waitNote(elapsedMs: number): string {
  const seconds = Math.floor(elapsedMs / 1000);
  if (seconds < 4) return "";
  const clock = seconds < 60 ? `${seconds}s` : `${Math.floor(seconds / 60)}m ${seconds % 60}s`;
  if (seconds >= 120) return `${clock} · still going, this one is long`;
  if (seconds >= 60) return `${clock} · this can take a couple of minutes`;
  if (seconds >= 30) return `${clock} · still working`;
  return clock;
}

function ThinkingIndicator() {
  const progress = useActiveThreadRunStatus();
  const stopping = useTurnPhase(useConsoleChat().activeThread().remoteId) === "stopping";
  const status = stopping ? "Stopping after this step…" : progress;
  const [elapsed, setElapsed] = useState(0);
  useEffect(() => {
    // One 1s tick for the whole wait — it drives the clock AND the bar's heat,
    // so there is a single timer per run rather than one per stage.
    const started = Date.now();
    const timer = window.setInterval(() => setElapsed(Date.now() - started), 1000);
    return () => window.clearInterval(timer);
  }, []);
  const stage = runStage(elapsed);
  const note = waitNote(elapsed);
  return (
    <div className="ain-thinking" role="status" aria-live="polite" data-stage={stage}>
      <span className="ain-thinking__cells" aria-hidden>
        <span /><span /><span /><span /><span />
      </span>
      <span className="ain-thinking__text">{status || RUN_STAGES[stage].label}</span>
      {note && (
        <span className="ain-thinking__wait" aria-hidden>
          {note}
        </span>
      )}
    </div>
  );
}

function AssistantMessage() {
  const id = useTurnState((m) => m.id);
  const time = messageTime(useTurnState((m) => m.createdAt));
  const running = useTurnState((m) => m.status?.type === "running");
  const hasText = useTurnState((m) =>
    m.content.some((p) => p.type === "text" && p.text.trim().length > 0),
  );
  // The studio signs with the A-monogram + "Atelier" — one voice, whichever
  // agent served the turn (study 02, Plate 9); the per-thread workflow stays
  // visible in the top-bar picker. Timestamps surface on hover.
  return (
    <MessagePrimitive.Root className="ain-msg ain-msg--assistant" {...{ [MESSAGE_ANCHOR_ATTR]: id }}>
      <div className="ain-msg__col">
        <span className="ain-msg__name">
          <AtelierMark className="ain-msg__mark" aria-hidden />
          <span>Atelier</span>
          {time && <span className="ain-msg__time"> · {time}</span>}
        </span>
        <div className="ain-bubble">
          {/* Dedicated tool UIs (choice widget, progress trail) keep
              precedence; the Fallback card covers every other tool part so
              tool usage never silently vanishes. */}
          <MessagePrimitive.Parts
            components={{ Text: MarkdownText, tools: { Fallback: ToolUsageCard } }}
          />
          {running && !hasText && <ThinkingIndicator />}
        </div>
        <div className="ain-actions">
          <ActionBarPrimitive.Root hideWhenRunning autohide="not-last" className="ain-actionbar">
            {/* Copies the message text via the Clipboard API; the primitive
                sets data-copied for a few seconds, which swaps in the check. */}
            <ActionBarPrimitive.Copy className="ain-btn ain-iconbtn ain-copybtn" aria-label="Copy">
              <CopyIcon className="ain-copybtn__copy" />
              <CheckIcon className="ain-copybtn__check" />
            </ActionBarPrimitive.Copy>
          </ActionBarPrimitive.Root>
        </div>
      </div>
    </MessagePrimitive.Root>
  );
}

/* ------------------------------------------------------------------ composer */

/**
 * The "did something settle elsewhere?" hook. An interrupt answered outside
 * this console (a pending-interrupts inbox, another tab) has no push channel,
 * so user INTENT — focusing/typing in the composer, clicking the scroll-down
 * arrow — triggers a quiet re-check. No-op (throttled) unless the thread is
 * showing an unanswered HITL card; see thread-sync.ts.
 */
function useInteractionSync() {
  const runtime = useConsoleChat();
  const thread = useConsoleThread();
  return () => {
    void syncPendingInterrupt(thread, runtime.activeThread().remoteId);
  };
}

/** Ends the answer on the server, which then says what was changed. */
function StopButton({ conversation }: { conversation: string | undefined }) {
  const thread = useConsoleThread();
  const stopping = useTurnPhase(conversation) === "stopping";
  // The answer says it itself while its line is open.
  const listening = useThreadState((t) => t.isRunning);
  const label = stopping ? "Stopping…" : "Stop";
  return (
    <>
      <button
        type="button"
        className="ain-btn ain-composer__send ain-composer__send--stop"
        aria-label={label}
        title={label}
        aria-disabled={stopping}
        onClick={() =>
          void stopTurn(isMock() ? undefined : conversation, () => thread.cancelRun())
        }
      >
        <StopIcon />
      </button>
      {stopping && !listening ? <span className="ain-composer__stopping" role="status">Stopping. The last step is finishing.</span> : null}
    </>
  );
}

/**
 * Mic button: voice-to-text via the browser's native Web Speech API (wired up
 * as the runtime's dictation adapter in runtime.tsx). No model, no API key —
 * recognised speech streams straight into the composer, which the user reviews
 * and sends manually. Hidden where the browser has no Web Speech support.
 */
const DICTATION_SUPPORTED = DictationAdapter.isSupported();

function DictateButton() {
  const composer = useComposerHandle();
  const active = useComposerState((c) => {
    const type = c.dictation?.status.type;
    return type === "starting" || type === "running";
  });
  if (!DICTATION_SUPPORTED) return null;
  return (
    <button
      type="button"
      className={"ain-composer__mic" + (active ? " ain-composer__mic--active" : "")}
      aria-label={active ? "Stop dictation" : "Dictate"}
      title={active ? undefined : "Dictate. Your browser turns speech into text; some browsers, such as Chrome, send the sound to their maker for that."}
      aria-pressed={active}
      onClick={() => (active ? composer.stopDictation() : composer.startDictation())}
    >
      <MicIcon />
    </button>
  );
}

/**
 * Attach a file to the next message (attachment-state.ts). The server stores it
 * privately and prepares it at send time — an image is described by a vision
 * model, a text document's contents are folded in as fenced DATA.
 *
 * A brand-new conversation gets its id here, so that the file has a home. The
 * message need not wait for the upload: it takes the file along, and the queue
 * waits for it.
 */
function AttachButton() {
  const runtime = useConsoleChat();
  const inputRef = useRef<HTMLInputElement>(null);
  const [error, setError] = useState<string | null>(null);

  const add = async (file: File) => {
    setError(null);
    const why = await attachFile(await runtime.claimThread(), file);
    if (why) setError(`Couldn’t attach ${file.name}: ${why}`);
  };

  return (
    <>
      {error ? <p className="ain-composer__attach-error" role="alert">{error}</p> : null}
      <button
        type="button"
        className="ain-btn ain-composer__attach"
        aria-label="Attach a file"
        title="Attach an image or a design file (.md, .txt)"
        onClick={() => inputRef.current?.click()}
      >
        <PaperclipIcon />
      </button>
      <input
        ref={inputRef}
        type="file"
        accept={acceptOf("image", "document")}
        hidden
        onChange={(e) => {
          const file = e.target.files?.[0];
          if (file) void add(file);
          e.target.value = "";
        }}
      />
    </>
  );
}

/**
 * The pending-attachment chip row + consent line, rendered above the composer
 * input. Driven by the attachment store; renders nothing until a file is
 * attached. An image chip previews the thumbnail; a document chip shows a file
 * icon and its size. Each names the file and offers a remove button; the consent
 * line reminds the user the attachment leaves for the AI provider (naming the
 * bound provider for images, where the server resolved the vision provider).
 */
function AttachmentChips({ conversation }: { conversation: string | undefined }) {
  const attachments = useSyncExternalStore(subscribeAttachments, () => getAttachments(conversation));
  const provider = settings().provider;
  if (attachments.length === 0) return null;
  const hasDocument = attachments.some((a) => a.kind === "document");
  return (
    <div className="ain-composer__attachments">
      <ul className="ain-attach-chips">
        {attachments.map((a) => (
          <li key={a.id} className="ain-attach-chip">
            {a.state === "uploading" ? (
              <span className="ain-attach-chip__icon" role="img" aria-label="Uploading">
                <SpinnerIcon className="ain-spin" />
              </span>
            ) : a.kind === "document" ? (
              <span className="ain-attach-chip__icon" aria-hidden="true">
                <DocumentIcon />
              </span>
            ) : (
              <img className="ain-attach-chip__thumb" src={a.thumb} alt="" width={28} height={28} />
            )}
            <span className="ain-attach-chip__name">{a.filename}</span>
            {a.kind === "document" && a.size ? (
              <span className="ain-attach-chip__size">{formatBytes(a.size)}</span>
            ) : null}
            <button
              type="button"
              className="ain-attach-chip__remove"
              aria-label={"Remove " + a.filename}
              onClick={() => removeAttachment(conversation!, a.id)}
            >
              <XIcon />
            </button>
          </li>
        ))}
      </ul>
      <p className="ain-attach-consent">
        {hasDocument
          ? "The attached file’s contents will be sent to your connected AI provider."
          : provider
            ? `This image will be sent to ${provider}.`
            : "This image will be sent to your connected AI provider."}
      </p>
    </div>
  );
}

/** Compact human byte size for a document chip, e.g. "1.2 KB". */
function formatBytes(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`;
  const kb = bytes / 1024;
  if (kb < 1024) return `${kb < 10 ? kb.toFixed(1) : Math.round(kb)} KB`;
  return `${(kb / 1024).toFixed(1)} MB`;
}

/**
 * The receiving half of the one-hop ask carry (see `composer-prefill.ts`).
 *
 * A one-room studio-tour card stages the user's own sentence for the room it
 * hands off to; this drops it into that room's composer on arrival. Renders
 * nothing, and sits OUTSIDE the composer-mode branches so it runs even where the
 * composer is withheld (an editor-only room like Settings) — arriving anywhere
 * clears the stage, which is what makes a stale sentence impossible rather than
 * merely unlikely.
 *
 * The text is never sent: the user reads their own words and presses. The studio
 * key is the trigger, so the fill lands after `enterRoom`'s thread switch has
 * settled — the fresh thread's composer, not the one we left.
 */
function ComposerPrefill() {
  const composer = useComposerHandle();
  const studio = useActiveStudio();
  useEffect(() => {
    // Takes unconditionally: a hop to a room OTHER than the staged one forgets
    // the sentence instead of leaving it to surface on some later navigation.
    const text = takeComposerPrefill(studio);
    if (!text) return;
    try {
      composer.setText(text);
    } catch {
      /* composer not writable in this room — degrade to no prefill */
    }
  }, [studio, composer]);
  return null;
}

/** Tallest the dictation height-lock will hold; matches the input's max-height. */
const DICTATION_MAX_LOCK = 200;

function Composer() {
  const checkExternal = useInteractionSync();
  const inputRef = useRef<HTMLTextAreaElement>(null);

  // The composer starts EMPTY after onboarding. The wizard used to stage a
  // sample ask here, which meant a brand-new owner arrived to someone else's
  // sentence sitting on top of the welcome screen's three one-click asks — a
  // choice turned into a chore, and slower than the chips it obscured. The
  // landing is now the welcome screen itself; see the wizard's docblock.
  //
  // Interim speech results churn the text (lines appear, then get replaced),
  // which would make the auto-sizing textarea jump as it re-fits. While
  // dictating we lock min-height to the tallest height seen so it can only
  // grow; the lock is released once the composer empties (i.e. after send),
  // so a stopped-but-unsent dictation keeps its grown size.
  const dictating = useComposerState((c) => {
    const type = c.dictation?.status.type;
    return type === "starting" || type === "running";
  });
  const isEmpty = useComposerState((c) => c.isEmpty);

  useEffect(() => {
    const ta = inputRef.current;
    if (!ta) return;
    if (isEmpty) {
      ta.style.minHeight = "";
      return;
    }
    if (!dictating) return;
    const lock = () => {
      const current = ta.offsetHeight;
      const min = parseFloat(ta.style.minHeight) || 0;
      if (current > min) ta.style.minHeight = `${Math.min(current, DICTATION_MAX_LOCK)}px`;
    };
    lock();
    const observer = new ResizeObserver(lock);
    observer.observe(ta);
    return () => observer.disconnect();
  }, [dictating, isEmpty]);

  const { convoOpen, toggleConvo } = useStudioUI();
  const composer = useComposerHandle();
  const conversation = useThreadRemoteId() || undefined;
  const running = useThreadState((t) => t.isRunning);
  const working = useTurnPhase(conversation) !== "idle" || running;

  // The box is free at any time: what may not leave yet waits in the queue.
  const send = (text: string) => {
    if (sendTurn(text, { made: "typed" }) === null) return;
    if (dictating) composer.stopDictation();
    composer.setText("");
  };
  return (
    <ComposerPrimitive.Root
      className="ain-composer"
      onSubmit={(e) => {
        e.preventDefault();
        send(inputRef.current?.value ?? "");
      }}
    >
      {/* Pending image attachments + the provider-consent line, above the input. */}
      <AttachmentChips conversation={conversation} />
      <ComposerPrimitive.Input
        ref={inputRef}
        className="ain-composer__input"
        placeholder="How can I help you today?"
        autoFocus
        rows={1}
        submitMode="none"
        // Escape would only stop listening, and focus would leave a message being edited.
        cancelOnEscape={false}
        unstable_focusOnRunStart={false}
        onKeyDown={(e) => {
          if (e.key !== "Enter" || e.shiftKey || e.nativeEvent.isComposing) return;
          e.preventDefault();
          e.currentTarget.form?.requestSubmit();
        }}
        onFocus={checkExternal}
        onInput={checkExternal}
      />
      {/* Action toolbar — its own row beneath the input, so the text field keeps
          the full width however many controls the composer grows (two-row
          layout). Convo-toggle + attach + dictate sit at the leading edge; send
          is pushed to the trailing edge by the spacer. */}
      <div className="ain-composer__toolbar">
        {/* Lift/drop the conversation over the preview canvas. Only shown when the
            chat is docked to the bottom (editor studio, phone width) — CSS gates
            it; inert everywhere else. */}
        <IconButton
          className="ain-composer__convotoggle"
          onClick={toggleConvo}
          aria-pressed={convoOpen}
          label={convoOpen ? "Hide conversation" : "Show conversation"}
        >
          {convoOpen ? <ChevronDownIcon /> : <ChevronUpIcon />}
        </IconButton>
        <AttachButton />
        <DictateButton />
        <span className="ain-composer__spacer" />
        {working ? <StopButton conversation={conversation} /> : null}
        {working && isEmpty ? null : (
          <button type="submit" className="ain-btn ain-composer__send" aria-label={working ? "Send after this answer" : "Send"} title={working ? "Send after this answer" : undefined} disabled={isEmpty}>
            <SendIcon />
          </button>
        )}
      </div>
    </ComposerPrimitive.Root>
  );
}

/* -------------------------------------------------------------------- thread */
/**
 * The "load earlier messages" sentinel at the top of the viewport. A thread
 * opens on its newest page (thread-pages.ts); when older turns remain, this
 * renders a button that ALSO auto-fires as it scrolls into view — so reaching
 * the top of the history pulls the next page in.
 *
 * Scroll anchoring: the message that was on screen must stay put. The anchor
 * is captured synchronously at IMPORT time (not request time — the fetch
 * takes long enough for the user to keep scrolling): the topmost rendered
 * message's viewport offset. After the prepend, that same message sits at
 * index `added`, so once the DOM has demonstrably grown we nudge scrollTop
 * by exactly how far it moved. The rAF poll matters: a single frame can fire
 * before React commits the new messages, which corrected against the OLD
 * layout — the "scroll jumps on load" bug.
 */
function LoadEarlier({ viewportRef }: { viewportRef: React.RefObject<HTMLDivElement | null> }) {
  const runtime = useConsoleChat();
  const thread = useConsoleThread();
  const edge = useActiveThreadWindowEdge();
  const sentinelRef = useRef<HTMLDivElement>(null);
  // The latest load callback, readable from the (once-mounted) observer.
  const loadRef = useRef<() => void>(() => {});

  loadRef.current = () => {
    const threadId = runtime.activeThread().remoteId;
    const viewport = viewportRef.current;
    if (!threadId || !viewport) return;

    let anchor: { top: number; count: number } | null = null;
    loadOlderPage(thread, threadId, () => {
      // Right before the import: where is the topmost message now?
      const messages = viewport.querySelectorAll(".ain-msg");
      if (messages.length > 0) {
        anchor = { top: messages[0].getBoundingClientRect().top, count: messages.length };
      }
    })
      .then((added) => {
        if (added <= 0 || !anchor) return;
        const { top, count } = anchor;
        // Wait until the prepended messages are actually in the DOM, then
        // shift by how far the anchored message moved. ~1s cap.
        let frames = 60;
        const settle = () => {
          const messages = viewport.querySelectorAll(".ain-msg");
          if (messages.length >= count + added) {
            const moved = messages[added].getBoundingClientRect().top - top;
            // behavior: "instant" bypasses the viewport's scroll-behavior:
            // smooth — a plain scrollTop assignment would ANIMATE the
            // correction (the visible jump-and-glide on load).
            viewport.scrollTo({ top: viewport.scrollTop + moved, behavior: "instant" });
          } else if (--frames > 0) {
            requestAnimationFrame(settle);
          }
        };
        requestAnimationFrame(settle);
      })
      .catch((e: unknown) => console.error("[aincient] load earlier failed:", e));
  };

  const hasMore = edge?.hasMore === true;
  const failedRef = useRef(false);
  failedRef.current = edge?.failed === true;
  useEffect(() => {
    const sentinel = sentinelRef.current;
    if (!hasMore || !sentinel) return;
    const observer = new IntersectionObserver(
      (entries) => {
        if (entries.some((e) => e.isIntersecting) && !failedRef.current) loadRef.current();
      },
      // Start fetching a little before the user actually hits the top.
      { root: viewportRef.current, rootMargin: "200px 0px 0px 0px" },
    );
    observer.observe(sentinel);
    return () => observer.disconnect();
  }, [hasMore, viewportRef]);

  if (!hasMore) return null;
  return (
    <div ref={sentinelRef} className="ain-loadearlier">
      <span role="status">{edge?.failed && "The earlier messages could not be loaded. "}</span>
      <Button onClick={() => loadRef.current()} disabled={edge?.loading}>
        {edge?.loading ? "Loading…" : edge?.failed ? "Try again" : "Load earlier messages"}
      </Button>
    </div>
  );
}

/** The active (main) thread's title, reactively — empty until the server names it. */
function useActiveThreadTitle(): string {
  const runtime = useConsoleChat();
  return useSyncExternalStore(
    (cb) => runtime.subscribe(cb),
    () => runtime.activeThread().title ?? "",
  );
}

/**
 * The active (main) thread's local id, reactively. Used as the transcript
 * boundary's reset key: when the user navigates to another thread, the id
 * changes and the boundary clears any error from the switch — so a stale-index
 * throw mid-transition can never stick across the navigation that caused it.
 */
function useActiveThreadId(): string {
  const runtime = useConsoleChat();
  return useSyncExternalStore(
    (cb) => runtime.subscribe(cb),
    () => runtime.threadList().activeId,
  );
}

export function ChatThread({ onToggleSidebar, docked = false }: { onToggleSidebar: () => void; docked?: boolean }) {
  const checkExternal = useInteractionSync();
  const convoInert = useConvoInert(docked);
  const runtime = useConsoleChat();
  const guardedNewChat = useGuardedNewChat();
  const viewportRef = useRef<HTMLDivElement>(null);
  // Reset key for the transcript boundary below: a thread change remounts it
  // clean, so a render race during the switch never persists past it.
  const threadId = useActiveThreadId();
  // A navigation has committed but the runtime still shows the thread it left:
  // hide that transcript at once rather than let it linger (thread-leave.ts).
  const leaving = useThreadLeaving(threadId);
  // The active thread's backend id + wrapped-up state: a sealed thread swaps the
  // composer for the celebration end-state (read-only), and a just-published
  // thread shows the cancelable wrap-up offer in the same slot.
  const guardedSwitch = useGuardedSwitch();
  const remoteId = useThreadRemoteId();
  const sealed = useThreadSealed(remoteId);
  // An archived thread is read-only history (studio-navigation.md §4): opened to
  // read, never re-entered as live. Like a lock it swaps the composer for a
  // read-only pane — the way to continue is a fresh thread on the same resource.
  const archived = useSyncExternalStore(
    (cb) => runtime.subscribe(cb),
    () => runtime.activeThread().status === "archived",
  );
  // Already on a fresh (unsent) thread: the runtime's new-thread is a singleton,
  // so "New chat" would dry-fire (switchToThread(sameId) early-returns). Law 12 —
  // no silent controls: dim the "+" and teach the fresh-context idea on hover.
  const fresh = useSyncExternalStore(
    (cb) => runtime.subscribe(cb),
    () => runtime.activeThread().status === "new",
  );
  const pendingWrapup = useSyncExternalStore(subscribeWrapup, getPendingWrapup);
  const pendingHere = pendingWrapup && pendingWrapup.threadId === remoteId ? pendingWrapup : null;
  const published = threadPublished(remoteId);
  // No agent in this studio's catalog (an editor-only studio, or its workflow is
  // missing) — the transcript stays readable but nothing can take a turn. NOT a
  // capability state: a room is never dropped for what it cannot do.
  const activeStudio = useActiveStudio();
  const noAgent = agentsForStudio(activeStudio).length === 0;
  // The composer mode is a pure projection of thread status
  // (INV‑4): sealed → archived → pendingWrapup → noAgent → live.
  const mode = composerMode({ sealed, archived, pendingWrapup: !!pendingHere, noAgent });
  // Hoisted so they narrow to a concrete string for the optional `href`
  // (exactOptionalPropertyTypes rejects string | undefined there).
  const sealedViewUrl = published?.url;
  const pendingViewUrl = pendingHere?.published.url;
  // Commit the offered wrap-up (D8): seal the backend (which auto-archives the
  // thread out of the room in the same save) + flip locally so the row drops at
  // once, then SEAL the machine — it opens a fresh thread in this same room.
  const commitWrapup = useCallback(() => {
    if (!pendingHere) return;
    // The document is read again: what was typed since asks first.
    guardedSwitch(() => {
      const tid = pendingHere.threadId;
      wrapUp(tid, pendingHere.published);
      requestWrapup(null);
      // What was not sent yet goes along, and asks there.
      takeAlong(tid);
      consoleNav.seal();
    });
  }, [pendingHere, guardedSwitch]);
  // The conversation's own head: the burger summons the thread list, the title
  // names the open chat, New starts a fresh one — the chat-specific controls
  // that used to live in the global top bar now sit on the panel they act on.
  const chatTitle = useActiveThreadTitle();
  // The fresh-thread welcome follows the flow: a pinned thread's workflow if
  // known, else the next-new-conversation pick. An empty welcome/description
  // falls back to the console defaults; the CHIPS never fall back — they come
  // only from the flow's configured `sample_asks` (see starterAsks), so a room
  // with none configured shows none rather than another room's.
  const pinned = useActiveThreadWorkflow();
  const selected = useSelectedWorkflow();
  const flow = pinned ?? selected;
  const heading = flow?.welcomeText || "What would you like to create?";
  const body = flow?.description || "Pages, posts, whole sites — just say the word.";
  const asks = starterAsks(flow);
  return (
    <ThreadPrimitive.Root className="ain-thread" data-leaving={leaving || undefined}>
      <PanelBar
        className="ain-panelbar--chat"
        lead={
          <IconButton onClick={onToggleSidebar} label="Conversations">
            <MenuIcon />
          </IconButton>
        }
        title={chatTitle || "New chat"}
        titleClassName="ain-panelbar__title--convo"
        actions={
          <>
            {/* Which agent a new conversation in this room runs — only offered
                where the room has a real choice (see RoomAgentPicker). */}
            <RoomAgentPicker />
            {/* Not ThreadListPrimitive.New: the primitive switches on click, which
                would drop an unsaved page draft. Route through the dirty-guard. */}
            <IconButton
              label={fresh ? "You're already in a fresh chat — it starts with a clean slate" : "New chat — starts fresh, with a clean context"}
              disabled={fresh}
              onClick={() => guardedNewChat(() => consoleNav.newThread())}
            >
              <PlusIcon />
            </IconButton>
          </>
        }
      />
      <ThreadPrimitive.Viewport className="ain-viewport" ref={viewportRef} inert={convoInert}>
        <LoadEarlier viewportRef={viewportRef} />
        <ThreadPrimitive.Empty>
          <div className="ain-welcome">
            <AtelierMark className="ain-logo" />
            <h1>{heading}</h1>
            {body ? <p>{body}</p> : null}
            {asks.length ? (
              <div className="ain-suggestions">
                {asks.map((s) => (
                  <button key={s} type="button" className="ain-suggestion" onClick={() => sendTurn(s)}>
                    {s}
                  </button>
                ))}
              </div>
            ) : null}
          </div>
        </ThreadPrimitive.Empty>

        {/* The transcript is the console's crash-prone region: switching studio
            or thread can re-render a message-bound tool widget against a thread
            whose store just emptied, and assistant-ui's part lookup throws
            mid-render. This boundary keeps that contained to the message list —
            the shell (top bar, sidebar, composer, studio) stays alive — and
            recovers it: auto-reset rides out the one-frame race, and the
            thread-id reset key remounts clean on a real navigation. Only a
            persistent failure surfaces the "Try again" fallback. */}
        <ErrorBoundary
          label="transcript"
          autoReset
          resetKeys={[threadId]}
          fallback={(retry) => (
            <div className="ain-transcript-error" role="alert">
              <p>This conversation couldn’t be displayed.</p>
              <Button onClick={retry}>Try again</Button>
            </div>
          )}
        >
          <ThreadPrimitive.Messages components={{ UserMessage, AssistantMessage }} />
        </ErrorBoundary>
        <div className="ain-viewport-spacer" />

        <ThreadPrimitive.ScrollToBottom className="ain-btn ain-scrollbtn" aria-label="Scroll to bottom" onClick={checkExternal}><ArrowDownIcon /></ThreadPrimitive.ScrollToBottom>
      </ThreadPrimitive.Viewport>

      <div className="ain-composer-dock">
        <SessionUsageChip />
        {/* Renders only in the one moment it's earned — after the studio's first
            live build, and only if the owner has no name yet. See name-invite.ts. */}
        <NameInvite />
        {/* Hands the user back the sentence that sent them here (never sends it).
            Outside the branches below on purpose — see ComposerPrefill. */}
        <ComposerPrefill />
        {/* Also where the composer is withheld: what waits is never out of sight. */}
        <ConvoPeek />
        <QueueList />
        {mode === "sealed" ? (
          // Wrapped up (read-only) — history stays readable above; the composer
          // is gone so the finished conversation can't keep running.
          <ThreadEndState
            variant="published"
            className="ain-endstate--composer"
            actions={[
              ...(sealedViewUrl
                ? [{ label: "View page", href: sealedViewUrl, onClick: () => {} }]
                : []),
              {
                label: "Start a new thread",
                primary: true,
                onClick: () => guardedNewChat(() => consoleNav.newThread()),
              },
            ]}
          />
        ) : mode === "archived" ? (
          // Archived (read-only history) — the transcript stays readable above;
          // to continue this line of work, start fresh (the resource has moved on).
          <div className="ain-composer-locked" role="status">
            This conversation is archived (read-only).{" "}
            <button
              type="button"
              className="ain-btn ain-linkbtn"
              onClick={() => guardedNewChat(() => consoleNav.newThread())}
            >
              Start a new thread
            </button>{" "}
            to keep working.
          </div>
        ) : mode === "pendingWrapup" ? (
          // First publish just happened — offer to wrap up, cancelably.
          <ThreadEndState
            variant="published"
            className="ain-endstate--composer"
            actions={[
              ...(pendingViewUrl
                ? [{ label: "View page", href: pendingViewUrl, onClick: () => {} }]
                : []),
              { label: "Start a new thread", primary: true, onClick: commitWrapup },
              { label: "Keep editing", onClick: () => requestWrapup(null) },
            ]}
          />
        ) : mode === "noAgent" ? (
          // The studio's assistant is gone from the catalog (its provider came
          // unbound) — history stays readable above; the composer can't run a
          // turn, so it says why instead of silently failing.
          <div className="ain-composer-locked" role="status">
            This room’s assistant isn’t connected right now, so the conversation is
            read-only. Connect a provider to pick it back up.
          </div>
        ) : (
          <>
            {/* What this room can DO — present in every room, always, so the row
                is familiar from a healthy install and a dimmed chip later reads
                as information rather than alarm. Scoped twice: the STUDIO decides
                which verbs the room raises at all (General never mentions
                pictures), the room's own AGENT decides which of those are live.
                Display only: it gates nothing, and each tool still reports its
                own failure. */}
            <CapabilityChips
              studioVerbs={studioVerbs(studioOfAgent(flow?.id) ?? activeStudio)}
              agentVerbs={flow?.verbs}
            />
            <AssistantWatches />
            <Composer />
            <p className="ain-disclaimer">Atelier can make mistakes. Review important changes.</p>
          </>
        )}
      </div>
    </ThreadPrimitive.Root>
  );
}
