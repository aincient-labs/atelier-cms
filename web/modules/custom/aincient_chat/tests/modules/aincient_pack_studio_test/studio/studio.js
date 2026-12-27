// The smallest pack studio: plain JS, no build step, no framework — the
// narrow tier of the mount contract (chat-ui/src/mount/contract.ts).
export const apiVersion = 1;

export function mount(el, ctx) {
  const root = document.createElement("section");
  root.className = "pack-hello";
  const title = document.createElement("h2");
  title.textContent = `Hello from ${ctx.studio.name}`;
  const lede = document.createElement("p");
  lede.className = "pack-hello__lede";
  lede.textContent = "This rail is a pack studio, mounted through the console's mount boundary.";
  const ask = document.createElement("button");
  ask.type = "button";
  ask.textContent = "Ask the agent";
  ask.addEventListener("click", () => ctx.chat.send("What can you do in this studio?"), { signal: ctx.signal });
  const note = document.createElement("input");
  note.setAttribute("aria-label", "Note");
  // Unsaved until "Keep": the console asks before the studio is left.
  note.addEventListener("input", () => ctx.setDirty(true), { signal: ctx.signal });
  const keep = document.createElement("button");
  keep.type = "button";
  keep.textContent = "Keep";
  keep.addEventListener("click", () => ctx.setDirty(false), { signal: ctx.signal });
  const phases = document.createElement("output");
  ctx.onPhase((phase) => (phases.textContent += ` ${phase}`));
  root.append(title, lede, ask, note, keep, phases);
  el.append(root);
  // As if it fetched something first.
  const timer = setTimeout(() => ctx.ready(), 300);
  ctx.signal.addEventListener("abort", () => clearTimeout(timer));
  return {
    loading: true,
    unmount() {
      root.remove();
    },
  };
}
