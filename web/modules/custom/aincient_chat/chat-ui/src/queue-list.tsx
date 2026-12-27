import { useEffect, useId, useRef, useState, type ReactNode } from "react";
import { useConsoleChat } from "./aui";
import { canRetry } from "./attachment-state";
import { consoleNav } from "./console-nav";
import { roomOfThread } from "./rooms";
import { Button } from "./kit/button";
import { useGuardedNewChat, useGuardedSwitch } from "./switch-guard";
import { useThreadsMissing } from "./thread-list-load";
import { useThreadRemoteId } from "./thread-seal-hooks";
import { bringHere, dropFile, editEntry, moveEntry, queuedIn, removeEntry, retryFile, sendAnyway, sendInstead, sendNow, useQueue, useReasons, type Entry, type Reason } from "./turn-queue";

/** A message that leaves this soon was never waiting: nothing flashes up. */
const SHOW_AFTER_MS = 500;

/** Why it waits, for the person. */
export function reasonWords(reason: Reason): string {
  switch (reason.why) {
    case "closed":
      return "Not sent: this conversation is finished.";
    case "no-assistant":
      return "Not sent: this room’s assistant isn’t connected right now.";
    case "reload":
      return "Not sent before the page was loaded again. Send it now?";
    case "ended":
      return "Not sent, because the answer before it did not finish. Send it now?";
    case "moved":
      return "From another conversation. Send it here?";
    case "card":
      return "The assistant asked you something above. Answer that first, or send this instead.";
    case "page":
      return "Goes out when the page is open.";
    case "edits":
      return "Goes out when the last changes are on the page.";
    case "elsewhere":
      return "Goes out when the page it is about is open.";
    case "busy":
      return reason.said ?? "Goes out after this answer.";
    case "checking":
      return "We don’t know yet if this arrived. Checking.";
    case "unsent":
      return `Not sent: the server could not be reached.${reason.said ? ` ${reason.said}` : ""} Send it again?`;
    case "interrupted":
      return `Interrupted before it started, so nothing was changed.${reason.said ? ` ${reason.said}` : ""} Send it again?`;
    case "stopped":
      return "Stopped before it started, so nothing was changed. Send it again?";
    case "refused":
      return reason.said ?? "The server did not accept this.";
    case "stopping":
      return "Goes out when the last step has finished.";
    case "upload":
      return "Goes out when the file is uploaded.";
    case "file":
      return `“${reason.file.filename}” could not be uploaded.`;
    case "draft":
      return "Saving your last edits first.";
    case "slow":
      return "Your last edits are not saved yet, so the assistant would not see them.";
    case "held":
      return `${reason.reason} The assistant would not see your last edits.`;
    case "behind":
      return "Goes out after the one before it.";
  }
}

/** The messages of the open conversation that have not left yet, above the box. */
export function QueueList() {
  const runtime = useConsoleChat();
  // Renders again when the conversation changes.
  useThreadRemoteId();
  const queue = useQueue();
  const entries = queuedIn(queue, runtime.activeThread());
  const others = queue.filter((e) => !entries.includes(e));
  const reasons = useReasons();
  const [, tick] = useState(0);
  const oldEnough = (e: Entry): boolean => e.paused !== undefined || Date.now() - e.at >= SHOW_AFTER_MS;
  const young = entries.filter((e) => !oldEnough(e)).map((e) => e.number).join();
  useEffect(() => {
    if (young === "") return;
    const timer = setTimeout(() => tick((n) => n + 1), SHOW_AFTER_MS);
    return () => clearTimeout(timer);
  }, [young]);

  const shown = entries.filter(oldEnough);
  return (
    <>
      {shown.length > 0 ? (
        <ul className="ain-queue" aria-label="Messages not sent yet">
          {shown.map((e) => (
            <Row key={e.number} entry={e} reason={reasons.get(e.number) ?? { why: "behind" }} />
          ))}
        </ul>
      ) : null}
      {others.length > 0 ? <Elsewhere entries={others} /> : null}
      {/* Always there, or a screen reader misses the first one. */}
      <p className="ain-sr-only" role="status">
        {shown.length > 0 ? `${shown.length === 1 ? "One message is" : `${shown.length} messages are`} not sent yet. ${reasonWords(reasons.get(shown[0].number) ?? { why: "behind" })}` : ""}
      </p>
    </>
  );
}

/**
 * What waits in other conversations: it leaves only while its own is open, so it
 * must not be out of sight. One the server never heard of cannot be opened again.
 */
function Elsewhere({ entries }: { entries: readonly Entry[] }) {
  const runtime = useConsoleChat();
  const guardedSwitch = useGuardedSwitch();
  const { ids, isLoading } = runtime.threadList();
  // Not reached is not loading: what waits stays in sight.
  const missing = useThreadsMissing();
  if (isLoading && !missing) return null;
  const known = (conversation: string | null): boolean => conversation !== null && ids.some((id) => runtime.threadById(id)?.remoteId === conversation);
  const first = entries[0];
  const more = entries.length - 1;
  return (
    <div className="ain-queue__elsewhere">
      <p className="ain-queue__why">
        Not sent yet, in another conversation: “{first.text.length > 60 ? `${first.text.slice(0, 60)}…` : first.text}”{more > 0 ? ` and ${more} more` : ""}
      </p>
      <div className="ain-queue__ways">
        {known(first.conversation) ? (
          <Button onClick={() => guardedSwitch(() => consoleNav.enterRoom(roomOfThread(first.conversation!), first.conversation!))}>Open it</Button>
        ) : (
          <Button onClick={() => bringHere(first.number)}>Bring it here</Button>
        )}
        <Button onClick={() => removeEntry(first.number)}>Remove</Button>
      </div>
    </div>
  );
}

function Row({ entry, reason }: { entry: Entry; reason: Reason }) {
  const id = useId();
  const guardedNewChat = useGuardedNewChat();
  const { number } = entry;
  // The box is where the person goes on, once the row with the pressed button is gone.
  const toBox = () => document.querySelector<HTMLElement>(".ain-composer__input")?.focus();
  const act = (label: string, go: () => void, extra?: { primary?: boolean; stays?: boolean }): ReactNode => (
    <Button
      key={label}
      variant={extra?.primary ? "primary" : undefined}
      aria-describedby={id}
      onClick={() => {
        go();
        if (!extra?.stays) toBox();
      }}
    >
      {label}
    </Button>
  );

  if (entry.editing) return <EditRow entry={entry} />;
  const ways: ReactNode[] = [];
  if (reason.why === "reload" || reason.why === "ended" || reason.why === "moved") ways.push(act("Send now", () => sendNow(number), { primary: true }));
  if (reason.why === "unsent" || reason.why === "interrupted" || reason.why === "stopped" || reason.why === "refused") ways.push(act("Send again", () => sendNow(number), { primary: true }));
  if (reason.why === "card") ways.push(act("Send instead", () => sendInstead(number)));
  if (reason.why === "slow" || reason.why === "held") ways.push(act("Send anyway", () => sendAnyway(number)));
  if (reason.why === "file") {
    const { file } = reason;
    if (canRetry(file.id)) ways.push(act("Try again", () => retryFile(number, file.id), { primary: true, stays: true }));
    ways.push(act("Send without it", () => dropFile(number, file.id)));
  }
  if (reason.why === "closed") {
    ways.push(
      act("Take it to a new conversation", () =>
        guardedNewChat(() => {
          moveEntry(number);
          consoleNav.newThread();
        }),
      ),
    );
  }
  if (entry.made === "typed" && reason.why !== "closed" && reason.why !== "checking") ways.push(act("Edit", () => editEntry(number, true), { stays: true }));
  ways.push(act("Remove", () => removeEntry(number)));

  return (
    <li className="ain-queue__entry" data-why={reason.why}>
      <p className="ain-queue__text" id={id}>
        {entry.text}
      </p>
      {entry.files.length > 0 ? <p className="ain-queue__files">With {entry.files.map((f) => f.filename).join(", ")}</p> : null}
      <p className="ain-queue__why">{reasonWords(reason)}</p>
      <div className="ain-queue__ways">{ways}</div>
    </li>
  );
}

function EditRow({ entry }: { entry: Entry }) {
  const [text, setText] = useState(entry.text);
  const box = useRef<HTMLTextAreaElement>(null);
  useEffect(() => box.current?.focus(), []);
  return (
    <li className="ain-queue__entry">
      <textarea
        ref={box}
        className="ain-queue__edit"
        aria-label="Edit this message"
        rows={3}
        value={text}
        onChange={(e) => setText(e.target.value)}
        onKeyDown={(e) => {
          if (e.key === "Escape") editEntry(entry.number, false);
        }}
      />
      <div className="ain-queue__ways">
        <Button variant="primary" disabled={text.trim() === ""} onClick={() => editEntry(entry.number, false, text)}>
          Save
        </Button>
        <Button onClick={() => editEntry(entry.number, false)}>Cancel</Button>
      </div>
    </li>
  );
}
