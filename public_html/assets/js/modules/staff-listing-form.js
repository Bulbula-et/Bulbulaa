/*
 * "Record a listing" — live field state.
 *
 * The server stays the final validator; this only removes the round trip for
 * mistakes we can already see in the browser:
 *   - inline messages instead of the browser's speech-bubble
 *   - the offending field is revealed (folded groups open) and focused
 *   - the operator's typing is never silently lost: leaving with unsaved
 *     values asks first, and a submit locks the button so a double click
 *     cannot create two listings
 */
(() => {
  'use strict';

  const form = document.querySelector('[data-listing-form]');
  if (!form) return;

  const submitButton = form.querySelector('[data-submit-label]') || (form.id ? document.querySelector('[data-submit-label][form="' + form.id + '"]') : null);
  let dirty = false;

  const holderOf = (input) => input.closest('.b-lst-field') || input.closest('label') || input.parentElement;
  const errorId = (input) => `lst-error-${input.name || input.id}`;

  function slotFor(input) {
    if (!input.name && !input.id) return null;
    const holder = holderOf(input);
    if (!holder) return null;
    let slot = holder.querySelector('.b-lst-field__error');
    if (!slot) {
      slot = document.createElement('p');
      slot.className = 'b-lst-field__error';
      slot.id = errorId(input);
      slot.setAttribute('aria-live', 'polite');
      holder.appendChild(slot);
    }
    return slot;
  }

  function clearError(input) {
    input.removeAttribute('aria-invalid');
    const holder = holderOf(input);
    const slot = holder && holder.querySelector('.b-lst-field__error');
    if (slot) slot.textContent = '';
  }

  function showError(input, message) {
    const slot = slotFor(input);
    if (!slot) return;
    slot.textContent = message;
    input.setAttribute('aria-invalid', 'true');
  }

  function messageFor(input) {
    const v = input.validity;
    if (v.valueMissing) {
      return input.tagName === 'SELECT' ? 'Choose an option.' : 'This field is required.';
    }
    if (v.patternMismatch) return 'Use lowercase letters, numbers and single dashes only.';
    if (v.typeMismatch) return input.type === 'email' ? 'Enter an email address like name@example.com.' : 'Enter a valid value.';
    if (v.rangeUnderflow) return `Enter ${input.min} or more.`;
    if (v.rangeOverflow) return `Enter ${input.max} or less.`;
    if (v.stepMismatch) return 'Use at most two decimal places.';
    if (v.tooLong) return `Keep this under ${input.maxLength} characters.`;
    return 'Please check this field.';
  }

  function openAncestors(element) {
    let details = element.closest('details');
    while (details) {
      details.open = true;
      details = details.parentElement ? details.parentElement.closest('details') : null;
    }
  }

  function reveal(input) {
    openAncestors(input);
    if (typeof input.focus === 'function') input.focus({ preventScroll: true });
    const box = holderOf(input);
    if (box && box.scrollIntoView) box.scrollIntoView({ block: 'center', behavior: 'smooth' });
  }

  /* Native bubble replaced by an inline message directly under the field. */
  form.addEventListener('invalid', (event) => {
    const input = event.target;
    if (!(input instanceof HTMLElement)) return;
    event.preventDefault();
    showError(input, messageFor(input));
  }, true);

  const revalidate = (input) => {
    if (input.checkValidity()) clearError(input);
    else if (input.getAttribute('aria-invalid') === 'true') showError(input, messageFor(input));
  };

  form.addEventListener('input', (event) => {
    dirty = true;
    if (event.target instanceof HTMLElement) revalidate(event.target);
  });

  form.addEventListener('change', (event) => {
    dirty = true;
    if (event.target instanceof HTMLElement) revalidate(event.target);
  });

  form.addEventListener('submit', (event) => {
    const firstInvalid = form.checkValidity() ? null : (Array.from(form.elements).find((candidate) => typeof candidate.checkValidity === 'function' && !candidate.checkValidity()) || null);

    if (firstInvalid) {
      event.preventDefault();
      reveal(firstInvalid);
      return;
    }

    dirty = false;

    // form-busy.js owns the button state; it waits for the whole dispatch so a
    // cancelled confirmation never leaves a dead button behind.
  }, true);

  /* Submitting a different form on the page (e.g. a photo upload) is a
     deliberate action, so it must not trigger the unsaved-changes prompt. */
  document.addEventListener('submit', (event) => {
    const target = event.target;
    if (target instanceof HTMLFormElement && target !== form) dirty = false;
  }, true);

  /* Anything that leaves the page mid-entry asks first. */
  window.addEventListener('beforeunload', (event) => {
    if (!dirty) return;
    event.preventDefault();
    event.returnValue = '';
  });

  /* Back/forward cache restore: the button is never left in a busy state. */
  window.addEventListener('pageshow', () => {
    if (!submitButton) return;
    submitButton.disabled = false;
    submitButton.classList.remove('is-busy');
    submitButton.textContent = submitButton.dataset.submitLabel || submitButton.textContent;
  });

  const serverError = form.querySelector('.b-lst-form__error');

  /* A rejected submission comes back with the form open — bring it into view. */
  if (serverError) {
    const card = form.closest('.b-lst-onboard');
    if (card && card.scrollIntoView && window.location.hash !== '#record-listing') {
      card.scrollIntoView({ block: 'start', behavior: 'smooth' });
    }
  }
})();
