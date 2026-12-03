/* Immediate, honest feedback on every staff form that declares a busy label.
 *
 * Buttons used to look frozen: a form was submitted, nothing visibly changed
 * while the server worked, and if a confirmation (or the browser's leave
 * prompt) cancelled the submit, the button stayed disabled for good. So we
 * never disable the control — we relabel it, mark the form busy, and block a
 * duplicate submit with a flag that always clears.
 */
(() => {
  'use strict';

  const GUARD_MS = 20000;
  const busyForms = new WeakMap();

  function buttonsFor(form) {
    const inside = Array.from(form.querySelectorAll('button[type="submit"], button:not([type])'));
    const outside = Array.from(document.querySelectorAll('button[type="submit"][form], button:not([type])[form], input[type="submit"][form]')).filter((control) => control.form === form);
    return inside.concat(outside);
  }

  function markBusy(form, label) {
    const buttons = buttonsFor(form);
    buttons.forEach((button) => {
      button.dataset.idleLabel = button.textContent;
      button.textContent = label;
      button.classList.add('is-busy');
      button.setAttribute('aria-busy', 'true');
    });
    form.setAttribute('aria-busy', 'true');
    busyForms.set(form, window.setTimeout(() => clearBusy(form), GUARD_MS));
  }

  function clearBusy(form) {
    const timer = busyForms.get(form);
    if (timer) window.clearTimeout(timer);
    busyForms.delete(form);
    buttonsFor(form).forEach((button) => {
      button.classList.remove('is-busy');
      button.removeAttribute('aria-busy');
      if (button.dataset.idleLabel) {
        button.textContent = button.dataset.idleLabel;
        delete button.dataset.idleLabel;
      }
    });
    form.removeAttribute('aria-busy');
  }

  document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) return;
    const label = form.dataset.busyLabel;
    if (!label) return;

    // A second submit while the first is in flight is ignored.
    if (form.getAttribute('aria-busy') === 'true') {
      event.preventDefault();
      return;
    }

    // Run after the whole event dispatch: a cancelled confirmation or a failed
    // field check marks the event, and nothing should look busy then.
    window.setTimeout(() => {
      if (event.defaultPrevented || !form.isConnected) return;
      markBusy(form, label);
    }, 0);
  }, false);

  window.addEventListener('pageshow', () => {
    document.querySelectorAll('form[aria-busy="true"]').forEach((form) => clearBusy(form));
  });
})();
