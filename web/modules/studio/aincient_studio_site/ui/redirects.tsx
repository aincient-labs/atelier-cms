import { IconButton, PanelBar, StudioActionsPortal, XIcon, useRailInert, useWideLayout } from "@console/kit";
import { RedirectsView } from "./redirects-view";
import { RedirectsDraftToolUI } from "./redirects-draft-tool";
import "./styles.css";

/**
 * The Redirects room's UI entry (machine id `redirects`; DECISIONS 0560,
 * room:D-03, room:D-06) — the third studio of the Site module, next to
 * Navigation & Pages. Old addresses, the missing-addresses log and the CSV
 * import, at full width: the room asks for the wide layout (room:E-01) and has
 * no preview, so an old and a new address sit side by side unabridged.
 *
 * Every write here is saved at once (a redirect is a deliberate one-row live
 * write); the room's chat proposes groups of changes as a draft card the owner
 * applies (room:D-05). Imports only `@console/kit`, `@console/sdk`, its own
 * files and react — the studio fence.
 */
function RedirectsRoom({ onClose }: { onClose: () => void }) {
  useWideLayout(true);
  const railInert = useRailInert();
  return (
    <div className="ain-studio__rail" data-testid="studio-rail" inert={railInert} data-studio="redirects">
      <StudioActionsPortal>
        <IconButton label="Close Redirects" className="ain-topbar__leave" title="Leave Redirects" onClick={onClose}>
          <XIcon />
        </IconButton>
      </StudioActionsPortal>
      <PanelBar title="Redirects" />
      <div className="ain-studio__groups">
        <RedirectsView />
      </div>
    </div>
  );
}

/** The room (no Preview: the list is the canvas). */
export const Studio = RedirectsRoom;
/** The chat card the Redirects agent emits (`redirects_draft`). */
export const ToolUIs = [RedirectsDraftToolUI];
