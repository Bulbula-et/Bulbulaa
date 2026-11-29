/* Category editor on /staff/taxonomy.
 *
 * Each row's Edit button opens the <dialog> that sits beside it. A modal is
 * used deliberately: the register is a horizontally scrollable card, so any
 * popover positioned inside it gets clipped at the table edge on narrow
 * widths. The dialog renders in the top layer, above every overflow.
 */
(() => {
  const openers = document.querySelectorAll('[data-tax-dialog]');
  if (openers.length === 0) return;

  const supportsModal = typeof HTMLDialogElement !== 'undefined'
    && typeof HTMLDialogElement.prototype.showModal === 'function';

  const close = (dialog) => {
    if (typeof dialog.close === 'function' && dialog.open) {
      dialog.close();
    } else {
      dialog.removeAttribute('open');
      document.documentElement.classList.remove('b-tax-dialog-open');
    }
  };

  const open = (dialog, trigger) => {
    if (supportsModal && typeof dialog.showModal === 'function') {
      dialog.showModal();
    } else {
      dialog.setAttribute('open', '');
      document.documentElement.classList.add('b-tax-dialog-open');
    }

    // Focus the first useful field, not the close button.
    const field = dialog.querySelector('.b-tax-dialog__fields input:not([type="hidden"]), .b-tax-dialog__fields select, .b-tax-dialog__fields textarea');
    if (field) field.focus({ preventScroll: true });
    else dialog.focus();

    dialog._trigger = trigger;
  };

  openers.forEach((button) => {
    button.addEventListener('click', () => {
      const dialog = document.getElementById(button.getAttribute('data-tax-dialog') || '');
      if (dialog) open(dialog, button);
    });
  });

  document.querySelectorAll('dialog.b-tax-dialog').forEach((dialog) => {
    dialog.querySelectorAll('[data-tax-dialog-close]').forEach((button) => {
      button.addEventListener('click', () => close(dialog));
    });

    // A click on the sheet's backdrop area (the dialog box itself, outside the
    // sheet) closes it; clicks inside the sheet never do.
    dialog.addEventListener('click', (event) => {
      if (event.target === dialog) close(dialog);
    });

    // Some browsers fire close without a click; keep the fallback class honest.
    dialog.addEventListener('close', () => {
      document.documentElement.classList.remove('b-tax-dialog-open');
      const trigger = dialog._trigger;
      if (trigger instanceof HTMLElement) trigger.focus({ preventScroll: true });
    });
  });
})();
