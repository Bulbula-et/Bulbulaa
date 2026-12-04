/* Drag-and-drop + clipboard-paste dropzones for Staff Console image inputs.
 *
 * The two image uploads in the console (listing photos on /staff/listings and
 * /staff/listings/{id}/edit, and the category cover image in the /staff/taxonomy
 * editor) present a visible dropzone component instead of a bare file selector:
 *
 *   - dragging files onto the zone appends them to the picker's selection
 *     (merged with anything already chosen),
 *   - pasting an image (Ctrl/⌘+V) stages it into the one visible dropzone,
 *   - every staged photo is previewed as a thumbnail with a remove button, and
 *   - "Choose files" (and a click anywhere on the zone) opens the native picker.
 *
 * The native <input type="file"> stays in the DOM (visually hidden) so the
 * existing submit pipelines keep working unchanged: the input's change event,
 * the form's own submit validation (photo-upload.js), the CSRF field, and the
 * server-side MediaUploadService checks. Nothing here talks to the server, and
 * a drop or paste never submits a form by itself.
 *
 * View contract:
 *   input[type=file][data-image-drop]                the (visually hidden) file input
 *   [data-image-drop-zone] (else the input's parent) the dropzone element
 *   [data-dropzone-browse]                           optional button that opens the picker
 *   [data-dropzone-thumbs]                           optional list the previews render into
 */
(() => {
  'use strict';

  const inputs = Array.from(document.querySelectorAll('input[type="file"][data-image-drop]'));
  if (inputs.length === 0) return;

  const DRAG_CLASS = 'is-drop-target';
  const dragDepths = new WeakMap();
  const previewUrls = new WeakMap();

  const megabytes = (bytes) => `${Math.round((bytes / 1048576) * 10) / 10} MB`;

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

  const zoneFor = (input) =>
    (typeof input.closest === 'function' && input.closest('[data-image-drop-zone]')) || input.parentElement;

  function stage(input, files) {
    if (files.length === 0) return false;
    if (typeof DataTransfer !== 'undefined') {
      try {
        const transfer = new DataTransfer();
        Array.from(input.files || []).forEach((file) => transfer.items.add(file));
        files.forEach((file) => transfer.items.add(file));
        input.files = transfer.files;
        // The change event is the single seam the rest of the console listens to
        // (photo-upload.js counts the selection; this module renders previews).
        input.dispatchEvent(new Event('change', { bubbles: true }));
        return true;
      } catch (error) {
        // Fall through to the honest complaint below; never fail silently.
      }
    }
    window.alert('This browser cannot add dropped or pasted files to the picker. Use “Choose files” instead.');
    return false;
  }

  function removeAt(input, index) {
    const files = Array.from(input.files || []);
    files.splice(index, 1);
    if (typeof DataTransfer !== 'undefined') {
      try {
        const transfer = new DataTransfer();
        files.forEach((file) => transfer.items.add(file));
        input.files = transfer.files;
        input.dispatchEvent(new Event('change', { bubbles: true }));
        return;
      } catch (error) {
        window.alert('This browser cannot remove a single photo. Use “Choose files” to pick the set again.');
        return;
      }
    }
    window.alert('This browser cannot remove a single photo. Use “Choose files” to pick the set again.');
  }

  /* Previews are rebuilt from input.files on every change, so picker, drop,
     paste and remove all funnel through the same render. */
  function renderThumbs(input) {
    const zone = zoneFor(input);
    if (!zone || typeof zone.querySelector !== 'function') return;
    const thumbs = zone.querySelector('[data-dropzone-thumbs]');
    if (!thumbs || typeof thumbs.appendChild !== 'function') return;

    const previous = previewUrls.get(input) || [];
    previous.forEach((url) => {
      try { window.URL.revokeObjectURL(url); } catch (error) { /* nothing to reclaim */ }
    });
    previewUrls.set(input, []);

    const files = Array.from(input.files || []);
    thumbs.hidden = files.length === 0;
    if (typeof thumbs.innerHTML === 'string') thumbs.innerHTML = '';

    files.forEach((file, index) => {
      const item = document.createElement('li');
      item.className = 'b-dropzone__thumb';

      const canPreview = typeof window.URL !== 'undefined' && typeof window.URL.createObjectURL === 'function';
      if (canPreview) {
        const image = document.createElement('img');
        const url = window.URL.createObjectURL(file);
        (previewUrls.get(input) || []).push(url);
        image.src = url;
        image.alt = file.name;
        item.appendChild(image);
      }

      const label = document.createElement('span');
      label.className = 'b-dropzone__name';
      label.textContent = `${file.name} · ${megabytes(file.size || 0)}`;
      item.appendChild(label);

      const remove = document.createElement('button');
      remove.type = 'button';
      remove.className = 'b-dropzone__remove';
      remove.setAttribute('aria-label', `Remove ${file.name} from the selection`);
      remove.textContent = '×';
      remove.addEventListener('click', (event) => {
        event.stopPropagation(); // never reopen the picker when removing
        removeAt(input, index);
      });
      item.appendChild(remove);

      thumbs.appendChild(item);
    });
  }

  inputs.forEach((input) => {
    const zone = zoneFor(input);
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

    // Clicking the zone (or its Browse button, which bubbles here) opens the
    // picker; clicks on the thumbnail strip are handled by their own buttons.
    zone.addEventListener('click', (event) => {
      if (typeof event.target !== 'object' || event.target === null) return;
      if (typeof event.target.closest === 'function' && event.target.closest('[data-dropzone-thumbs]')) return;
      input.click();
    });

    input.addEventListener('change', () => renderThumbs(input));
  });

  /* A restored or already-populated selection is previewed immediately, so a
     page brought back from the browser cache never shows an empty zone. */
  inputs.forEach((input) => {
    if (input.files && input.files.length > 0) renderThumbs(input);
  });

  /* Pasting an image stages it into the one visible dropzone. Text-only
   * pastes — the common case while typing in a field — are left completely
   * alone, and with no visible dropzone nothing is prevented either. */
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
