/* Row action menus on the staff register screens (/staff/listings, /staff/taxonomy).
 *
 * The inventory table sits inside a horizontally scrollable card, which clips
 * any absolutely positioned child — the menu was being cut off at the row edge.
 * While a menu is open its panel is therefore lifted to position:fixed and
 * placed against the trigger, flipped upwards when the row sits near the bottom
 * of the viewport, and re-placed on scroll/resize.
 */
(() => {
  'use strict';

  const panels = new WeakMap();
  const openMenus = new Set();
  const GAP = 6;
  const MARGIN = 12;

  const MENU_SELECTOR = 'details.b-lst-menu, details.b-tax-menu';
  const PANEL_SELECTOR = '.b-lst-menu__panel, .b-tax-menu__panel';

  const rootMenus = () => Array.from(document.querySelectorAll(MENU_SELECTOR));

  function place(menu) {
    const summary = menu.querySelector(':scope > summary');
    const panel = panels.get(menu);
    if (!summary || !panel || !menu.open) return;

    const trigger = summary.getBoundingClientRect();
    const vw = window.innerWidth;
    const vh = window.innerHeight;

    const width = Math.min(330, vw - MARGIN * 2);
    panel.style.width = `${width}px`;

    // Right-align with the trigger, then keep the panel inside the viewport.
    let left = trigger.right - width;
    left = Math.max(MARGIN, Math.min(left, vw - width - MARGIN));

    const spaceBelow = vh - trigger.bottom - GAP - MARGIN;
    const spaceAbove = trigger.top - GAP - MARGIN;
    const openUpwards = spaceBelow < 240 && spaceAbove > spaceBelow;

    panel.style.left = `${Math.round(left)}px`;
    panel.style.right = 'auto';

    if (openUpwards) {
      panel.style.top = 'auto';
      panel.style.bottom = `${Math.round(vh - trigger.top + GAP)}px`;
      panel.style.maxHeight = `${Math.max(160, Math.min(460, spaceAbove))}px`;
    } else {
      panel.style.bottom = 'auto';
      panel.style.top = `${Math.round(trigger.bottom + GAP)}px`;
      panel.style.maxHeight = `${Math.max(160, Math.min(460, Math.max(spaceBelow, 160)))}px`;
    }
  }

  function float(menu) {
    const panel = panels.get(menu);
    if (!panel) return;
    panel.classList.add('is-floating');
    place(menu);
    openMenus.add(menu);
  }

  function unfloat(menu) {
    const panel = panels.get(menu);
    openMenus.delete(menu);
    if (!panel) return;
    panel.classList.remove('is-floating');
    panel.removeAttribute('style');
  }

  function closeAll(except) {
    rootMenus().forEach((menu) => {
      if (menu !== except && menu.open) menu.open = false;
    });
  }

  function init() {
    const menus = rootMenus();
    if (menus.length === 0) return;

    menus.forEach((menu) => {
      const panel = menu.querySelector(PANEL_SELECTOR);
      if (!panel) return;
      panels.set(menu, panel);

      menu.addEventListener('toggle', () => {
        if (menu.open) {
          closeAll(menu);
          float(menu);
        } else {
          unfloat(menu);
        }
      });
    });

    const reposition = () => openMenus.forEach((menu) => place(menu));

    window.addEventListener('resize', reposition, { passive: true });
    window.addEventListener('scroll', reposition, { passive: true, capture: true });

    document.addEventListener('click', (event) => {
      const target = event.target;
      if (!(target instanceof Element)) return;
      if (target.closest(MENU_SELECTOR)) return;
      closeAll(null);
    });

    document.addEventListener('keydown', (event) => {
      if (event.key !== 'Escape' || openMenus.size === 0) return;
      const menu = Array.from(openMenus)[0];
      const summary = menu.querySelector(':scope > summary');
      closeAll(null);
      if (summary) {
        summary.focus({ preventScroll: true });
        summary.scrollIntoView({ block: 'nearest' });
      }
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init, { once: true });
  } else {
    init();
  }
})();
