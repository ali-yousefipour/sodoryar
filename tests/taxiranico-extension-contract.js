'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.join(__dirname, '..', 'extension', 'taxiranico');
const manifest = JSON.parse(fs.readFileSync(path.join(root, 'manifest.json'), 'utf8'));

test('extension is MV3 and reads the unknown source domain only after an action click', () => {
  assert.equal(manifest.manifest_version, 3);
  assert.deepEqual(manifest.host_permissions, ['https://taxiranico.ir/*']);
  assert.deepEqual(manifest.content_scripts[0].matches, ['https://taxiranico.ir/*']);
  assert.deepEqual([...manifest.permissions].sort(), ['activeTab', 'scripting', 'sidePanel', 'storage']);
  assert.equal(manifest.minimum_chrome_version, '116');
});

test('driver data is read from the current selection only after the toolbar action', () => {
  const content = fs.readFileSync(path.join(root, 'service-worker.js'), 'utf8');
  assert.match(content, /chrome\.action\.onClicked/);
  assert.match(content, /chrome\.scripting\.executeScript/);
  assert.match(content, /window\.getSelection\(\)/);
  assert.doesNotMatch(content, /fetch\s*\(|XMLHttpRequest|chrome\.cookies/);
});

test('extension does not submit invoice requests or read cookies, and stores transfers only in session memory', () => {
  for (const file of ['invoice-receiver.js', 'service-worker.js', 'panel.js']) {
    const source = fs.readFileSync(path.join(root, file), 'utf8');
    assert.doesNotMatch(source, /fetch\s*\(|XMLHttpRequest|chrome\.cookies|storage\.(local|sync)/);
  }
  const receiver = fs.readFileSync(path.join(root, 'invoice-receiver.js'), 'utf8');
  assert.match(receiver, /invoiceWizardOpen/);
  assert.match(receiver, /driver_national_code/);
  assert.doesNotMatch(receiver, /\.submit\s*\(|form\.requestSubmit/);
});

test('receiver opens the existing wizard and fills only the national-code field', async () => {
  const source = fs.readFileSync(path.join(root, 'invoice-receiver.js'), 'utf8');
  const calls = [];
  const input = {
    value: '',
    closest: () => ({ append: () => calls.push('show-source-name') }),
    focus: () => calls.push('focus'),
    scrollIntoView: () => calls.push('scroll'),
    dispatchEvent: event => calls.push(event.type)
  };
  const status = { textContent: '' };
  const context = {
    chrome: { runtime: { sendMessage: async message => {
      calls.push(message.type);
      return message.type === 'GET_INVOICE_FLOW' ? { nationalCode: '1000000001', driverName: 'ساختگی' } : undefined;
    } } },
    document: {
      getElementById: id => id === 'invoiceWizardOpen' ? { click: () => calls.push('open-wizard') }
        : id === 'invoiceDriverStatus' ? status : null,
      createElement: () => ({ setAttribute: () => {}, textContent: '', className: '' }),
      querySelector: selector => selector === '#invoiceCreateForm input[name="driver_national_code"]' ? input : null
    },
    Event: class { constructor(type) { this.type = type; this.bubbles = true; } }
  };
  vm.runInNewContext(source, context);
  await new Promise(resolve => setImmediate(resolve));
  assert.equal(input.value, '1000000001');
  assert.equal(calls.includes('open-wizard'), true);
  assert.equal(calls.includes('show-source-name'), true);
  assert.equal(calls.includes('input'), true);
  assert.equal(calls.includes('submit'), false);
  assert.match(status.textContent, /بررسی کنید/);
});
