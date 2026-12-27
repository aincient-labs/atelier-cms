import { useEffect, useRef, useState } from "react";
import { useThreadState, type ConsoleMessage } from "./aui";
import { Button } from "./kit/button";
import { useStudioUI } from "./kit/studio-ui";
import { useThreadRemoteId } from "./thread-seal-hooks";

const LENGTH = 120;

/** The answer in one line; a question the assistant asks comes first. */
export function peekWords(message: ConsoleMessage | undefined): string {
  if (message?.role !== "assistant") return "";
  const parts = typeof message.content === "string" ? [{ type: "text" as const, text: message.content }] : message.content;
  const asks = parts.some((p) => p.type === "tool-call" && p.toolName === "flowdrop_choice" && (p.args as { status?: string } | undefined)?.status !== "resolved" && p.result === undefined);
  if (asks) return "The assistant asks you something.";
  const text = parts.map((p) => (p.type === "text" ? p.text : "")).join(" ").replace(/!?\[([^\]]*)\]\([^)]*\)/g, "$1").replace(/[*_`#>|]+/g, "").replace(/\s+/g, " ").trim();
  if (!text) return "The answer is there.";
  return text.length > LENGTH ? `${text.slice(0, LENGTH).trimEnd()}…` : text;
}

/** Which answer the last one is. Not its id: loaded again it has another one,
 *  and the reply to a card has no number then. */
function answerKey(messages: readonly ConsoleMessage[]): string {
  const at = messages.map((m) => m.role).lastIndexOf("assistant");
  let cards = 0;
  const asked = messages.slice(0, at + 1).reverse().find((m) => (m.metadata?.custom?.hitlAction ? void cards++ : m.metadata?.custom?.turn !== undefined));
  return `${String(asked?.metadata?.custom?.turn)} ${cards} ${peekWords(messages[at])}`;
}

/**
 * On a phone the conversation is a sheet, closed while the page is shown. What
 * came meanwhile is then one line above the box, and opens it.
 */
export function ConvoPeek() {
  const { convoOpen, toggleConvo } = useStudioUI();
  const conversation = useThreadRemoteId();
  const running = useThreadState((t) => t.isRunning);
  const words = useThreadState((t) => peekWords([...t.messages].pop()));
  const last = useThreadState((t) => answerKey(t.messages));
  // The answer that was the last one before; null: nothing new came.
  const [older, setOlder] = useState<{ last?: string } | null>(null);
  const was = useRef({ running, conversation, last });
  useEffect(() => {
    const before = was.current;
    // While it runs, what was the last one when it began.
    was.current = { running, conversation, last: running ? before.last : last };
    // A new conversation gets its id during its first answer.
    if (before.conversation && before.conversation !== conversation) setOlder(null);
    else if (convoOpen || running) setOlder(null);
    else if (before.running) setOlder({ last: before.last });
  }, [running, conversation, convoOpen, last]);
  return (
    <div className="ain-convopeek" role="status">
      {older && older.last !== last && words ? (
        <Button size="sm" onClick={toggleConvo} aria-label={`${words} Show conversation`}>
          <span className="ain-convopeek__words">{words}</span>
        </Button>
      ) : null}
    </div>
  );
}
