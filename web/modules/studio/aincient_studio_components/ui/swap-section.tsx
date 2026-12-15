import { useCallback, useEffect, useRef, useState } from "react";
import { Button, Dialog, LoadingState, Notice } from "@console/kit";
import { apiUrl } from "@console/sdk";
import { humanizeName, type PairEntry } from "./constraint-model";
import {
  applicablePages,
  applyBody,
  chunk,
  emptyResult,
  lostSentences,
  mergeResults,
  plural,
  problemLines,
  resultSummary,
  retryable,
  titleMap,
  usageSentence,
  type SwapApplyResult,
  type SwapPage,
  type SwapPreview,
  type SwapUsage,
} from "./swap-model";

/**
 * "N pages use Atelier’s testimonials and now offer the other one — Swap all…"
 * (release B, D-07). Shown under a pair once the choice is PUBLISHED; the
 * button opens a preview of every page it would touch, and one confirm
 * switches them (each page a new revision). Server: `SwapController`.
 */

const base = (name: string) => apiUrl(`/constraint/swap/${encodeURIComponent(name)}`);

async function getJson<T>(url: string): Promise<T> {
  const res = await fetch(url, { credentials: "same-origin" });
  const data = await res.json().catch(() => null);
  if (!res.ok) throw new Error(data?.error ?? `HTTP ${res.status}`);
  return data as T;
}

async function postJson<T>(url: string, body: unknown): Promise<T> {
  const res = await fetch(url, {
    method: "POST",
    credentials: "same-origin",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify(body),
  });
  const data = await res.json().catch(() => null);
  if (!res.ok) throw new Error(data?.error ?? `HTTP ${res.status}`);
  return data as T;
}

type Phase = "loading" | "ready" | "applying" | "done" | "error";

function PageRow({ page, kindLabel }: { page: SwapPage; kindLabel: (id: string) => string }) {
  const lost = lostSentences(page);
  return (
    <li className="ain-components-swap__row" data-blocked={!page.can_apply || undefined}>
      <div className="ain-components-swap__rowhead">
        <span className="ain-components-swap__title">{page.title ?? `Page ${page.nid}`}</span>
        {page.kind && <span className="ain-components-swap__kind">{kindLabel(page.kind)}</span>}
      </div>
      {page.error && <p className="ain-components-swap__line ain-components-swap__line--problem">{page.error}</p>}
      {lost.map((l) => (
        <p key={l} className="ain-components-swap__line">{l}</p>
      ))}
      {(page.blockers ?? []).map((b) => (
        <p key={b.code + b.message} className="ain-components-swap__line ain-components-swap__line--problem">{b.message}</p>
      ))}
      {(page.notes ?? []).map((n) => (
        <p key={n.code + n.message} className="ain-components-swap__line">{n.message}</p>
      ))}
    </li>
  );
}

function SwapDialog({ pair, label, open, onOpenChange, onChanged, kindLabel }: {
  pair: PairEntry;
  label: string;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  onChanged: () => void;
  kindLabel: (id: string) => string;
}) {
  const [phase, setPhase] = useState<Phase>("loading");
  const [pages, setPages] = useState<SwapPage[]>([]);
  const [total, setTotal] = useState(0);
  const [result, setResult] = useState<SwapApplyResult | null>(null);
  const [titles, setTitles] = useState<Record<number, string>>({});
  const [error, setError] = useState<string | null>(null);
  const run = useRef(0);

  /** Preview every page, 50 at a time by offset. */
  const load = useCallback(async () => {
    const mine = ++run.current;
    setPhase("loading");
    setError(null);
    try {
      const all: SwapPage[] = [];
      let size = 0;
      do {
        const p = await getJson<SwapPreview>(`${base(pair.name)}/preview?limit=50&offset=${all.length}`);
        if (mine !== run.current) return;
        size = p.pages.length;
        all.push(...p.pages);
        setTotal(p.total);
        if (size === 0 || all.length >= p.total) break;
      } while (size > 0);
      setPages(all);
      setPhase("ready");
    } catch (e) {
      if (mine !== run.current) return;
      setError(e instanceof Error ? e.message : String(e));
      setPhase("error");
    }
  }, [pair.name]);

  useEffect(() => {
    if (open) {
      setResult(null);
      void load();
    } else {
      run.current++;
    }
  }, [open, load]);

  const ready = applicablePages(pages);

  const apply = useCallback(async () => {
    setPhase("applying");
    setTitles(titleMap(pages));
    let acc = emptyResult();
    for (const batch of chunk(ready)) {
      try {
        acc = mergeResults(acc, await postJson<SwapApplyResult>(`${base(pair.name)}/apply`, applyBody(batch)));
      } catch (e) {
        const why = e instanceof Error ? e.message : String(e);
        acc = mergeResults(acc, { done: [], skipped: [], failed: batch.map((p) => ({ nid: p.nid, error: why })) });
      }
    }
    setResult(acc);
    setPhase("done");
    onChanged();
  }, [pages, ready, pair.name, onChanged]);

  const retry = result ? retryable(result) : [];
  const blockedCount = pages.length - ready.length;
  const actions =
    phase === "done" ? (
      <>
        {retry.length > 0 && <Button onClick={() => void load()}>Check them again</Button>}
        <Button variant="primary" onClick={() => onOpenChange(false)}>Done</Button>
      </>
    ) : (
      <>
        <Button onClick={() => onOpenChange(false)} disabled={phase === "applying"}>Cancel</Button>
        <Button variant="primary" onClick={() => void apply()} disabled={phase !== "ready" || ready.length === 0}>
          {phase === "applying" ? "Swapping…" : `Swap ${plural(ready.length, "page", "pages")}`}
        </Button>
      </>
    );

  return (
    <Dialog
      open={open}
      onOpenChange={onOpenChange}
      title={`Swap all ${label.toLowerCase()}`}
      description="Each page gets a new revision; you can restore the old one from its history."
      dismissible={phase !== "applying"}
      closeButton
      className="ain-components-swap"
      actions={actions}
    >
      {phase === "loading" && <LoadingState label="Checking your pages" variant="fields" rows={3} />}
      {phase === "error" && <Notice tone="error">Couldn’t check your pages: {error}</Notice>}
      {(phase === "ready" || phase === "applying") && (
        <>
          <p className="ain-components__hint">
            {total === 0
              ? "No page needs swapping any more."
              : `${plural(total, "page", "pages")} will switch to the ${label.toLowerCase()} the site now offers.${blockedCount > 0 ? ` ${plural(blockedCount, "page", "pages")} can’t be swapped right now.` : ""}`}
          </p>
          <ul className="ain-components-swap__list">
            {pages.map((p) => (
              <PageRow key={p.nid} page={p} kindLabel={kindLabel} />
            ))}
          </ul>
        </>
      )}
      {phase === "done" && result && (
        <>
          <Notice tone={result.failed.length > 0 ? "error" : "success"}>{resultSummary(result)}</Notice>
          {problemLines(result, titles).length > 0 && (
            <ul className="ain-components-swap__list">
              {problemLines(result, titles).map((l) => (
                <li key={l} className="ain-components-swap__row">
                  <p className="ain-components-swap__line ain-components-swap__line--problem">{l}</p>
                </li>
              ))}
            </ul>
          )}
        </>
      )}
    </Dialog>
  );
}

/**
 * The line and button under a pair. `dirty` = the choice has unsaved changes:
 * nothing shows until it is published, since the count describes what the
 * SAVED choice offers.
 */
export function SwapAll({ pair, dirty, kindLabel }: { pair: PairEntry; dirty: boolean; kindLabel: (id: string) => string }) {
  const [usage, setUsage] = useState<SwapUsage | null>(null);
  const [open, setOpen] = useState(false);
  const [stamp, setStamp] = useState(0);
  const label = humanizeName(pair.name);
  const choiceKey = JSON.stringify([pair.chosen, pair.use, pair.per_kind, pair.kinds]);

  useEffect(() => {
    if (dirty || !pair.chosen) {
      setUsage(null);
      return;
    }
    let live = true;
    getJson<SwapUsage>(`${base(pair.name)}/usage`)
      .then((u) => live && setUsage(u))
      .catch(() => live && setUsage(null));
    return () => {
      live = false;
    };
  }, [pair.name, pair.chosen, choiceKey, dirty, stamp]);

  const whose = (id: string) => {
    const o = pair.options.find((x) => x.id === id);
    return o ? (o.provider === "atelier" ? "Atelier’s" : `${o.label}’s`) : "the other";
  };
  const sentence = dirty ? null : usageSentence(usage, whose, label);
  if (!sentence) return null;
  return (
    <div className="ain-components-swap__summary">
      <p className="ain-components__hint">{sentence}</p>
      <Button size="sm" onClick={() => setOpen(true)}>Swap all…</Button>
      <SwapDialog
        pair={pair}
        label={label}
        open={open}
        onOpenChange={setOpen}
        onChanged={() => setStamp((s) => s + 1)}
        kindLabel={kindLabel}
      />
    </div>
  );
}
