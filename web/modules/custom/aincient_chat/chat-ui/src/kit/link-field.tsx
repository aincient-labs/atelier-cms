import { useId, useMemo, useState } from "react";
import type { KeyboardEvent, ReactNode } from "react";
import { DocumentIcon, ExternalIcon, GlobeIcon } from "./icons";
import { filterPages, usePageIndex, type PageIndexEntry } from "./page-index";
import { ReferenceField } from "./reference-field";

/**
 * The studio's ONE link-target control: a single "Link to…" box (0563 m7).
 *
 * Nobody should have to decide "URL or page?" before they start typing. The
 * box searches the page index (kit/page-index.ts) by title or address as you
 * type, and accepts a typed site path (`/pricing`), anchor (`#faq`) or full
 * address (`https://…`, `mailto:`, `tel:`). Each suggestion says what it is.
 *
 * Choosing a page stores an `entity:node:<id>` token, resolved to the page's
 * live address at render, so the link survives an alias change; the field
 * then shows the page as a compact reference row (its ⋯ menu replaces or
 * removes it). Typed text is the value as you type it.
 *
 * Resolution differs per host and is NOT this control's business: a menu link
 * becomes core's `entity:node/<id>` uri (MenuRepository), a page-schema prop is
 * resolved by EntityEmbedResolver::resolveLinks(), which drops the whole button
 * if the target is gone or unviewable.
 */

/** A link target stored as a console reference token (`entity:node:<id>`). */
export function isPageToken(url: unknown): boolean {
  return typeof url === "string" && /^entity:[a-z][a-z0-9_]*:\d+/.test(url.trim());
}

/** What typed text is as a link, or NULL when it is not one yet. */
export function typedLinkKind(text: string): "path" | "anchor" | "external" | null {
  const t = text.trim();
  if (/^\/(?!\/)/.test(t)) return "path";
  if (/^#\S/.test(t)) return "anchor";
  if (/^(?:https?:\/\/\S+|mailto:\S+|tel:[+\d])/i.test(t)) return "external";
  return null;
}

const KIND_LABEL = { path: "Address on this site", anchor: "Section on this page", external: "External address" } as const;

/** Suggestions shown under the box. */
const MAX_PAGES = 8;

type Option = { kind: "page"; page: PageIndexEntry } | { kind: "typed"; text: string; what: keyof typeof KIND_LABEL };

export function LinkField({
  label,
  meaning,
  value,
  onChange,
  disabled = false,
  dirty = false,
  revert,
  placeholder = "Search pages, or type /path, #section or https://…",
}: {
  /** Field label. Omitted in a compact host, where the row labels the control. */
  label?: string;
  meaning?: string;
  value: unknown;
  onChange: (value: string) => void;
  disabled?: boolean;
  /** This field differs from the saved baseline (page-studio per-field dirty). */
  dirty?: boolean;
  /** The pre-built per-field revert marker, shown beside the label when dirty. */
  revert?: ReactNode;
  /** Kept for older hosts; the control is compact everywhere now. */
  compact?: boolean;
  placeholder?: string;
}) {
  const current = typeof value === "string" ? value : "";
  const page = isPageToken(current);
  return (
    <div className="ain-field ain-linkfield" data-dirty={dirty || undefined} title={meaning}>
      {(label || revert) && (
        <span className="ain-field__label">
          {label && <span className="ain-field__labeltext">{label}</span>}
          {revert}
        </span>
      )}
      {page ? (
        <ReferenceField
          label={label ?? "Link"}
          hideLabel
          value={current}
          onChange={(v) => onChange(typeof v === "string" ? v : "")}
          disabled={disabled}
          types={["node"]}
        />
      ) : (
        <LinkCombobox label={label ?? "Link"} value={current} onChange={onChange} disabled={disabled} placeholder={placeholder} />
      )}
    </div>
  );
}

function LinkCombobox({
  label,
  value,
  onChange,
  disabled,
  placeholder,
}: {
  label: string;
  value: string;
  onChange: (value: string) => void;
  disabled: boolean;
  placeholder: string;
}) {
  const id = useId();
  const pages = usePageIndex();
  const [open, setOpen] = useState(false);
  const [active, setActive] = useState(0);
  const what = typedLinkKind(value);
  const options = useMemo<Option[]>(() => {
    const out: Option[] = [];
    if (what === "anchor" || what === "external") {
      out.push({ kind: "typed", text: value.trim(), what });
      return out;
    }
    for (const p of pages ? filterPages(pages, value).slice(0, MAX_PAGES) : []) out.push({ kind: "page", page: p });
    if (what) out.push({ kind: "typed", text: value.trim(), what });
    return out;
  }, [pages, value, what]);
  const shown = open && !disabled && options.length > 0;
  const current = Math.min(active, options.length - 1);

  const choose = (o: Option) => {
    if (o.kind === "page") onChange(o.page.token);
    setOpen(false);
  };
  const onKeyDown = (e: KeyboardEvent<HTMLInputElement>) => {
    if (e.key === "ArrowDown" || e.key === "ArrowUp") {
      e.preventDefault();
      setOpen(true);
      if (options.length) setActive((a) => (Math.min(a, options.length - 1) + (e.key === "ArrowDown" ? 1 : options.length - 1)) % options.length);
    } else if (e.key === "Enter" && shown) {
      e.preventDefault();
      choose(options[current]);
    } else if (e.key === "Escape" && shown) {
      e.preventDefault();
      setOpen(false);
    }
  };

  const hint = value.trim() !== "" && !what && !shown ? "Not a link yet: pick a page, or type an address that starts with /, # or https://" : null;
  return (
    <div className="ain-linkfield__box">
      <input
        className="ain-field__input"
        type="text"
        role="combobox"
        aria-label={`${label}: link to`}
        aria-expanded={shown}
        aria-controls={`${id}-list`}
        aria-autocomplete="list"
        aria-activedescendant={shown ? `${id}-o${current}` : undefined}
        value={value}
        placeholder={placeholder}
        spellCheck={false}
        disabled={disabled}
        onChange={(e) => {
          onChange(e.target.value);
          setActive(0);
          setOpen(true);
        }}
        onFocus={() => setOpen(true)}
        onBlur={() => setOpen(false)}
        onKeyDown={onKeyDown}
      />
      {shown && (
        <div className="ain-linkfield__list" role="listbox" id={`${id}-list`} aria-label="Link targets">
          {options.map((o, i) => (
            <div
              key={o.kind === "page" ? o.page.token : "typed"}
              id={`${id}-o${i}`}
              role="option"
              aria-selected={i === current}
              className="ain-linkfield__option"
              data-active={i === current || undefined}
              // mousedown, not click: the input's blur would close the list first.
              onMouseDown={(e) => {
                e.preventDefault();
                choose(o);
              }}
              onMouseEnter={() => setActive(i)}
            >
              {o.kind === "page" ? (
                <>
                  <DocumentIcon className="ain-linkfield__icon" />
                  <span className="ain-linkfield__title">
                    {o.page.title || "Untitled"}
                    {!o.page.published && <span className="ain-ref__status">Draft</span>}
                  </span>
                  <span className="ain-linkfield__what">{o.page.address}</span>
                </>
              ) : (
                <>
                  {o.what === "external" ? <ExternalIcon className="ain-linkfield__icon" /> : <GlobeIcon className="ain-linkfield__icon" />}
                  <span className="ain-linkfield__title">Use “{o.text}” as typed</span>
                  <span className="ain-linkfield__what">{KIND_LABEL[o.what]}</span>
                </>
              )}
            </div>
          ))}
        </div>
      )}
      {hint && <p className="ain-linkfield__hint">{hint}</p>}
    </div>
  );
}
