import type { ComponentType, SVGProps } from "react";
import { Menu, MenuRadioGroup, MenuRadioItem } from "./kit/menu";
import { ChevronDownIcon } from "./kit/icons";

/* -------------------------------------------------------------- breadcrumb */

type CrumbIcon = ComponentType<SVGProps<SVGSVGElement>>;
type CrumbOption = { key: string; label: string; Icon?: CrumbIcon; selected?: boolean };

/**
 * A crumb that picks one of several places (a section, a group's studios, the
 * agent): a crumb-styled trigger over the kit Menu, the current one checked.
 */
export function CrumbMenu({
  ariaLabel,
  className,
  trigger,
  options,
  onChoose,
}: {
  ariaLabel: string;
  className?: string;
  trigger: React.ReactNode;
  options: CrumbOption[];
  onChoose: (key: string) => void;
}) {
  const selected = options.find((o) => o.selected)?.key ?? "";
  return (
    <div className={`ain-crumb${className ? ` ${className}` : ""}`}>
      <Menu
        label={ariaLabel}
        align="start"
        sideOffset={6}
        className="ain-crumb__menu"
        trigger={
          <button className="ain-crumb__trigger" aria-label={ariaLabel}>
            {trigger}
            <ChevronDownIcon className="ain-crumb__caret" aria-hidden />
          </button>
        }
      >
        <MenuRadioGroup value={selected} onValueChange={onChoose}>
          {options.map((o) => (
            <MenuRadioItem key={o.key} value={o.key} icon={o.Icon && <o.Icon className="ain-crumb__icon" aria-hidden />}>
              {o.label}
            </MenuRadioItem>
          ))}
        </MenuRadioGroup>
      </Menu>
    </div>
  );
}
