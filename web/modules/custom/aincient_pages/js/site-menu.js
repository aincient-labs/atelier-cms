/**
 * @file
 * Site menu island — progressive enhancement for the site header's
 * narrow-screen menu (atelier-cms#40).
 *
 * Without this script the menu is a native <details> disclosure: it opens and
 * closes with a tap, Enter or Space, and every link works. This adds what a
 * keyboard or touch user expects from a menu panel:
 *   - Escape closes it and returns focus to the Menu button,
 *   - a tap or click outside closes it,
 *   - following a link closes it (matters for in-page #section links, where
 *     the page does not reload),
 *   - widening the window past the breakpoint closes it, so it is not found
 *     open again when the window is narrowed.
 *
 * Vanilla, no framework, no build step. Loaded only when the header rendered
 * a `details[data-site-menu]` (PageSpikeController::islands(), and the
 * `site-menu` library on the themed render path).
 */
(function () {
  'use strict';

  function init() {
    var menus = Array.prototype.slice.call(document.querySelectorAll('details[data-site-menu]'));
    if (!menus.length) {
      return;
    }

    menus.forEach(function (menu) {
      var summary = menu.querySelector('summary');
      menu.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && menu.open) {
          menu.open = false;
          if (summary) {
            summary.focus();
          }
        }
      });
      menu.addEventListener('click', function (event) {
        if (event.target.closest && event.target.closest('a[href]')) {
          menu.open = false;
        }
      });
    });

    document.addEventListener('click', function (event) {
      menus.forEach(function (menu) {
        if (menu.open && !menu.contains(event.target)) {
          menu.open = false;
        }
      });
    });

    // Tailwind's `md` breakpoint, where the desktop nav takes over.
    var wide = window.matchMedia('(min-width: 48rem)');
    var onWide = function (event) {
      if (event.matches) {
        menus.forEach(function (menu) {
          menu.open = false;
        });
      }
    };
    if (wide.addEventListener) {
      wide.addEventListener('change', onWide);
    }
    else if (wide.addListener) {
      wide.addListener(onWide);
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  }
  else {
    init();
  }
})();
