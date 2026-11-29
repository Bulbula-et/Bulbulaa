/* Multi-photo uploader for /staff/listings/{id}/edit.
 *
 * What it adds over a plain form post:
 *   - the choice is checked before anything is sent (type, per-file size,
 *     number of photos the listing can still hold),
 *   - a real progress bar and "Uploading 3 of 5 · 48%" text, so the button
 *     never looks frozen,
 *   - per-file results: the server answers in JSON and the page reloads with
 *     the new gallery and a summary, keeping every skipped file explained.
 */
(() => {
  'use strict';

  const form = document.querySelector('form[data-photo-upload]');
  if (!form) return;

  const input = form.querySelector('input[type="file"]');
  const button = form.querySelector('button[type="submit"]');
  const status = document.querySelector('[data-upload-status]');
  const bar = document.querySelector('[data-upload-progress]');
  const fill = bar ? bar.querySelector('span') : null;

  const maxFiles = parseInt(form.dataset.maxFiles || '12', 10);
  const existing = parseInt(form.dataset.existing || '0', 10);
  const maxBytes = parseInt(form.dataset.maxFileBytes || '0', 10);
  const maxRequestBytes = parseInt(form.dataset.maxRequestBytes || '0', 10);
  const allowed = ['image/jpeg', 'image/png', 'image/webp'];
  const idleLabel = button ? (button.dataset.submitLabel || button.textContent) : 'Upload photos';

  const megabytes = (bytes) => `${Math.round((bytes / 1048576) * 10) / 10} MB`;

  function say(message, kind) {
    if (!status) return;
    status.textContent = message;
    status.dataset.kind = kind || '';
  }

  function setProgress(percent) {
    if (!bar || !fill) return;
    bar.hidden = false;
    fill.style.width = `${Math.max(2, Math.min(100, percent))}%`;
  }

  function resetProgress() {
    if (!bar || !fill) return;
    bar.hidden = true;
    fill.style.width = '0%';
  }

  function busy(on, label) {
    if (!button) return;
    button.classList.toggle('is-busy', on);
    button.setAttribute('aria-busy', on ? 'true' : 'false');
    button.textContent = on ? label : idleLabel;
  }

  form.addEventListener('submit', (event) => {
    event.preventDefault();

    const files = Array.from(input && input.files ? input.files : []);
    if (files.length === 0) {
      say('Choose at least one photo first.', 'error');
      return;
    }
    if (existing + files.length > maxFiles) {
      say(`A listing holds up to ${maxFiles} photos and ${existing} already exist — pick ${Math.max(0, maxFiles - existing)} or fewer.`, 'error');
      return;
    }
    const wrongType = files.find((file) => !allowed.includes(file.type));
    if (wrongType) {
      say(`${wrongType.name} is not a JPEG, PNG or WebP image.`, 'error');
      return;
    }
    if (maxBytes > 0) {
      const tooBig = files.find((file) => file.size > maxBytes);
      if (tooBig) {
        say(`${tooBig.name} is ${megabytes(tooBig.size)}; this server accepts ${megabytes(maxBytes)} per photo.`, 'error');
        return;
      }
    }

    const totalBytes = files.reduce((sum, file) => sum + file.size, 0);
    if (maxRequestBytes > 0 && totalBytes > maxRequestBytes * 0.95) {
      say(`These photos total ${megabytes(totalBytes)} and this server accepts about ${megabytes(maxRequestBytes)} per upload — pick fewer and upload again.`, 'error');
      return;
    }

    const body = new FormData(form);
    const request = new XMLHttpRequest();
    request.open('POST', form.action, true);
    request.setRequestHeader('Accept', 'application/json');
    request.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

    say(`Uploading ${files.length} photo${files.length === 1 ? '' : 's'}…`, '');
    setProgress(0);
    busy(true, 'Uploading…');

    request.upload.addEventListener('progress', (event) => {
      if (!event.lengthComputable) return;
      const percent = Math.round((event.loaded / event.total) * 100);
      setProgress(percent);
      busy(true, `Uploading… ${percent}%`);
    });

    request.addEventListener('load', () => {
      let payload = null;
      try {
        payload = JSON.parse(request.responseText);
      } catch (error) {
        payload = null;
      }

      if (request.status >= 200 && request.status < 300 && payload && payload.ok) {
        setProgress(100);
        say(payload.message || 'Photos added.', 'success');
        busy(true, 'Saved');
        window.setTimeout(() => window.location.reload(), 700);
        return;
      }

      resetProgress();
      busy(false);
      const detail = payload && (payload.error || (Array.isArray(payload.errors) ? payload.errors.join(' ') : ''));
      say(detail || `The upload failed (HTTP ${request.status}). Try again or use fewer photos.`, 'error');
    });

    request.addEventListener('error', () => {
      resetProgress();
      busy(false);
      say('The upload was interrupted. Check the connection and try again.', 'error');
    });

    request.send(body);
  });

  /* Choosing files clears an old complaint and shows what is queued. */
  if (input) {
    input.addEventListener('change', () => {
      const count = input.files ? input.files.length : 0;
      if (count > 0) say(`${count} photo${count === 1 ? '' : 's'} ready to upload.`, '');
      resetProgress();
    });
  }
})();
