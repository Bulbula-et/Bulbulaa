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

  const brokerSelect = form.querySelector('[name="broker_id"]');
  const brokerName = form.querySelector('[name="business_name_en"]');
  const submitButton = form.querySelector('[data-submit-label]');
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

  function brokerMissing() {
    return brokerSelect && brokerName && brokerSelect.value === '' && brokerName.value.trim() === '';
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
    if (input === brokerName || input === brokerSelect) {
      if (brokerMissing()) {
        if (input === brokerName) clearError(brokerName);
        return;
      }
      clearError(brokerName);
    }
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
    let firstInvalid = null;

    if (brokerMissing()) {
      showError(brokerName, 'Enter the broker or agency name, or pick an existing broker above.');
      firstInvalid = brokerName;
    }

    if (!form.checkValidity() && !firstInvalid) {
      firstInvalid = form.querySelector(':invalid');
    }

    if (firstInvalid) {
      event.preventDefault();
      reveal(firstInvalid);
      return;
    }

    dirty = false;
    if (submitButton) {
      submitButton.disabled = true;
      submitButton.classList.add('is-busy');
      submitButton.textContent = 'Recording listing…';
    }
  }, true);

  /* Anything that leaves the page mid-entry asks first. */
  window.addEventListener('beforeunload', (event) => {
    if (!dirty) return;
    event.preventDefault();
    event.returnValue = '';
  });

  /* Back/forward cache restore: never leave the button locked. */
  window.addEventListener('pageshow', () => {
    if (!submitButton) return;
    submitButton.disabled = false;
    submitButton.classList.remove('is-busy');
    submitButton.textContent = submitButton.dataset.submitLabel || 'Record listing & queue for QC';
  });

  /* Point the server's complaint at the field it is about, when we can tell. */
  const serverError = form.querySelector('.b-lst-form__error');
  if (serverError && /broker/i.test(serverError.textContent) && brokerMissing()) {
    showError(brokerName, serverError.textContent.trim());
  }

  /* A rejected submission comes back with the form open — bring it into view. */
  if (serverError) {
    const card = form.closest('.b-lst-onboard');
    if (card && card.scrollIntoView && window.location.hash !== '#record-listing') {
      card.scrollIntoView({ block: 'start', behavior: 'smooth' });
    }
  }
})();
