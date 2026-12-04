/* Drag-and-drop + clipboard-paste staging for Staff Console image inputs.
 *
 * The two image uploads in the console (listing photos on /staff/listings/{id}/edit
 * and the category cover image in the /staff/taxonomy editor) keep their native
 * <input type="file"> picker as the primary, fully accessible route. This module
 * adds two conveniences on top of the very same element:
 *
 *   - dragging files onto the marked zone appends them to the picker's current
 *     selection (merged with anything already chosen), and
 *   - pasting an image (Ctrl/⌘+V) stages it into the one visible image input.
 *
 * Staged files travel through the untouched existing pipeline: the input's
 * change event, the form's own submit validation (photo-upload.js), the CSRF
 * field, and the server-side MediaUploadService checks. Nothing here talks to
 * the server, and a drop or paste never submits a form by itself — the operator
 * always presses the existing button.
 *
 * View contract:
 *   input[type=file][data-image-drop]               a file input that accepts staging
 *   [data-image-drop-zone] (else the input's parent) the highlighted drop target
 */
(() => {
  'use strict';

  const inputs = Array.from(document.querySelectorAll('input[type="file"][data-image-drop]'));
  if (inputs.length === 0) return;

  const DRAG_CLASS = 'is-drop-target';
  const dragDepths = new WeakMap();

  /* Only react to real file drags; text/element drags keep their defaults. */
  const hasFiles = (event) => {
    const data = event.dataTransfer;
    return Boolean(data && Array.from(data.types || []).includes('Files'));
  };

  /* A closed <dialog> hides its input; only a visible one may be a paste target. */
  const isVisible = (input) => {
    const dialog = typeof input.closest === 'function' ? input.closest('dialog') : null;
    return dialog === null || dialog.open === true;
  };

  function stage(input, files) {
    if (files.length === 0) return false;
    if (typeof DataTransfer !== 'undefined') {
      try {
        const transfer = new DataTransfer();
        Array.from(input.files || []).forEach((file) => transfer.items.add(file));
        files.forEach((file) => transfer.items.add(file));
        input.files = transfer.files;
        // The native control shows the new selection, and photo-upload.js's
        // change listener announces "N photos ready to upload." on the listing page.
        input.dispatchEvent(new Event('change', { bubbles: true }));
        return true;
      } catch (error) {
        // Fall through to the honest complaint below; never fail silently.
      }
    }
    window.alert('This browser cannot add dropped or pasted files to the picker. Use “Choose files” instead.');
    return false;
  }

  inputs.forEach((input) => {
    const zone = (typeof input.closest === 'function' && input.closest('[data-image-drop-zone]')) || input.parentElement;
    if (!zone || typeof zone.addEventListener !== 'function') return;

    zone.addEventListener('dragenter', (event) => {
      if (!hasFiles(event)) return;
      event.preventDefault();
      if (event.dataTransfer) event.dataTransfer.dropEffect = 'copy';
      dragDepths.set(zone, (dragDepths.get(zone) || 0) + 1);
      zone.classList.add(DRAG_CLASS);
    });

    zone.addEventListener('dragover', (event) => {
      if (!hasFiles(event)) return;
      event.preventDefault(); // required before a drop event fires at all
      if (event.dataTransfer) event.dataTransfer.dropEffect = 'copy';
    });

    zone.addEventListener('dragleave', () => {
      const depth = Math.max(0, (dragDepths.get(zone) || 0) - 1);
      dragDepths.set(zone, depth);
      if (depth === 0) zone.classList.remove(DRAG_CLASS);
    });

    zone.addEventListener('drop', (event) => {
      event.preventDefault();
      event.stopPropagation(); // a zone drop never reaches the document guard below
      dragDepths.set(zone, 0);
      zone.classList.remove(DRAG_CLASS);
      if (!hasFiles(event)) return;
      stage(input, Array.from((event.dataTransfer && event.dataTransfer.files) || []));
    });
  });

  /* Pasting an image stages it into the one visible image input. Text-only
   * pastes — the common case while typing in a field — are left completely
   * alone, and with no visible input nothing is prevented either. */
  document.addEventListener('paste', (event) => {
    const data = event.clipboardData;
    if (!data || !data.files || data.files.length === 0) return;
    const images = Array.from(data.files).filter((file) => file.type && file.type.startsWith('image/'));
    if (images.length === 0) return;
    const target = inputs.find(isVisible);
    if (!target) return;
    event.preventDefault();
    stage(target, images);
  });

  /* Dropping a file anywhere outside a zone must not turn into browser
   * navigation away from the console page. */
  document.addEventListener('dragover', (event) => { if (hasFiles(event)) event.preventDefault(); });
  document.addEventListener('drop', (event) => { if (hasFiles(event)) event.preventDefault(); });
})();
