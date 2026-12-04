// Dependency-free runtime smoke tests for js/modules/image-drop-paste.js.
// These mocks are not a real browser; they verify the staging contract only:
// dropped/pasted files are merged into the input's selection, a change event
// fires, and nothing is prevented or staged when it should not be.
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const code = fs.readFileSync(path.join(__dirname, '../public_html/assets/js/modules/image-drop-paste.js'), 'utf8');

function makeElement(tag) {
  const listeners = {};
  const classes = new Set();
  return {
    tagName: tag,
    open: true,
    classList: {
      add: (c) => classes.add(c),
      remove: (c) => classes.delete(c),
      contains: (c) => classes.has(c)
    },
    addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
    dispatch(type, event) { (listeners[type] || []).slice().forEach((fn) => fn(event)); },
    dispatchEvent(event) { this.dispatch(event.type, event); return true; },
    _classes: classes
  };
}

const makeFile = (name, type) => ({ name, type, size: 1024 });

function dragEvent(types, files) {
  return {
    defaultPrevented: false,
    stopped: false,
    dataTransfer: { types, files: files || [], dropEffect: '' },
    preventDefault() { this.defaultPrevented = true; },
    stopPropagation() { this.stopped = true; }
  };
}

function pasteEvent(files) {
  return {
    defaultPrevented: false,
    clipboardData: { files: files || [] },
    preventDefault() { this.defaultPrevented = true; }
  };
}

// Mirrors the browser DataTransfer contract the module uses: items.add()
// accumulates and .files snapshots the merged list.
class FakeDataTransfer {
  constructor() {
    const list = [];
    this.items = { add: (file) => list.push(file) };
    Object.defineProperty(this, 'files', { get: () => list.slice(), configurable: true });
  }
}

function makeInput({ dialog = null, zone = null, existing = [] } = {}) {
  const input = makeElement('input');
  input.type = 'file';
  input.files = existing.slice();
  input.parentElement = zone;
  input.closest = (selector) => {
    if (selector === 'dialog') return dialog;
    if (selector === '[data-image-drop-zone]') return zone;
    return null;
  };
  input.changes = 0;
  input.addEventListener('change', () => { input.changes += 1; });
  return input;
}

function boot({ inputs = [], withDataTransfer = true } = {}) {
  const docListeners = {};
  const alerts = [];
  const document = {
    querySelectorAll(selector) {
      assert.equal(selector, 'input[type="file"][data-image-drop]');
      return inputs;
    },
    addEventListener(type, fn) { (docListeners[type] = docListeners[type] || []).push(fn); },
    dispatch(type, event) { (docListeners[type] || []).slice().forEach((fn) => fn(event)); },
    _docListeners: docListeners
  };
  const context = {
    document,
    window: { alert: (message) => alerts.push(message) },
    Event: class { constructor(type, options) { this.type = type; this.bubbles = Boolean(options && options.bubbles); } },
    alerts
  };
  if (withDataTransfer) context.DataTransfer = FakeDataTransfer;
  vm.runInNewContext(code, context, { filename: 'image-drop-paste.js' });
  return { document, alerts };
}

// 1. A page with no registered inputs changes nothing at all.
{
  const { document } = boot({ inputs: [] });
  assert.deepEqual(Object.keys(document._docListeners), []);
}

// 2. Drag-and-drop merges files into the picker selection and announces once.
{
  const zone = makeElement('div');
  const input = makeInput({ zone, existing: [makeFile('picked.jpg', 'image/jpeg')] });
  boot({ inputs: [input] });

  const enter = dragEvent(['Files'], [makeFile('over.jpg', 'image/jpeg')]);
  zone.dispatch('dragenter', enter);
  assert.equal(enter.defaultPrevented, true);
  assert.equal(enter.dataTransfer.dropEffect, 'copy');
  assert.ok(zone._classes.has('is-drop-target'));

  zone.dispatch('dragover', dragEvent(['Files'], []));
  zone.dispatch('dragleave', dragEvent(['Files'], []));
  zone.dispatch('dragenter', dragEvent(['Files'], []));
  assert.ok(zone._classes.has('is-drop-target')); // depth counter survives child flicker

  const drop = dragEvent(['Files'], [makeFile('dropped-a.jpg', 'image/jpeg'), makeFile('dropped-b.png', 'image/png')]);
  zone.dispatch('drop', drop);
  assert.equal(drop.defaultPrevented, true);
  assert.equal(drop.stopped, true); // zone drops never reach the document guard
  assert.ok(!zone._classes.has('is-drop-target'));
  assert.equal(input.files.length, 3);
  assert.equal(input.files[2].name, 'dropped-b.png');
  assert.equal(input.changes, 1); // photo-upload.js hears the same event the picker fires
}

// 3. Text drags and empty (folder) drops are ignored, not staged.
{
  const zone = makeElement('div');
  const input = makeInput({ zone });
  boot({ inputs: [input] });

  const textDrag = dragEvent(['text/plain'], []);
  zone.dispatch('dragenter', textDrag);
  assert.equal(textDrag.defaultPrevented, false);
  assert.ok(!zone._classes.has('is-drop-target'));

  zone.dispatch('drop', dragEvent(['Files'], []));
  assert.equal(input.files.length, 0);
}

// 4. Pasting an image stages it into the visible input; text pastes are untouched.
{
  const input = makeInput({ zone: makeElement('div') });
  const { document } = boot({ inputs: [input] });

  const text = pasteEvent([]);
  document.dispatch('paste', text);
  assert.equal(text.defaultPrevented, false);

  const pdf = pasteEvent([makeFile('doc.pdf', 'application/pdf')]);
  document.dispatch('paste', pdf);
  assert.equal(pdf.defaultPrevented, false);
  assert.equal(input.files.length, 0);

  const shot = pasteEvent([makeFile('image.png', 'image/png')]);
  document.dispatch('paste', shot);
  assert.equal(shot.defaultPrevented, true);
  assert.equal(input.files.length, 1);
  assert.equal(input.changes, 1);
}

// 5. Only the input of an open dialog may receive a paste.
{
  const closed = makeElement('dialog');
  closed.open = false;
  const hiddenInput = makeInput({ zone: makeElement('div'), dialog: closed });
  const openDialog = makeElement('dialog');
  const openInput = makeInput({ zone: makeElement('div'), dialog: openDialog });
  const { document } = boot({ inputs: [hiddenInput, openInput] });

  const shot = pasteEvent([makeFile('image.png', 'image/png')]);
  document.dispatch('paste', shot);
  assert.equal(shot.defaultPrevented, true);
  assert.equal(hiddenInput.files.length, 0);
  assert.equal(openInput.files.length, 1);
}

// 6. Without DataTransfer the module complains loudly instead of silently failing.
{
  const zone = makeElement('div');
  const input = makeInput({ zone });
  const { alerts } = boot({ inputs: [input], withDataTransfer: false });

  zone.dispatch('drop', dragEvent(['Files'], [makeFile('dropped.jpg', 'image/jpeg')]));
  assert.equal(input.files.length, 0);
  assert.equal(alerts.length, 1);
  assert.match(alerts[0], /Choose files/);
}

// 7. File drops anywhere else are neutralised so the browser cannot navigate away.
{
  const input = makeInput({ zone: makeElement('div') });
  const { document } = boot({ inputs: [input] });

  const over = dragEvent(['Files'], []);
  document.dispatch('dragover', over);
  assert.equal(over.defaultPrevented, true);

  const drop = dragEvent(['Files'], [makeFile('lost.jpg', 'image/jpeg')]);
  document.dispatch('drop', drop);
  assert.equal(drop.defaultPrevented, true);
  assert.equal(input.files.length, 0); // the guard prevents navigation; it never stages

  const textOver = dragEvent(['text/plain'], []);
  document.dispatch('dragover', textOver);
  assert.equal(textOver.defaultPrevented, false);
}

console.log('[PASS] Drop staging, merge semantics, paste targeting, closed-dialog exclusion, DataTransfer fallback and navigation guard. Real-browser acceptance remains open.');
