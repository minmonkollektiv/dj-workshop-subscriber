import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

// Slider value display in assets/app.js (admin: live visuals microphone sensitivity).
const listeners = {};
const input = { value: '100', addEventListener: (type, fn) => { listeners[type] = fn; } };
const output = { dataset: { rangeOutput: 'visuals_gain' }, textContent: '100 %' };
let printClick = null;
let printed = 0;
const printButton = { addEventListener: (type, fn) => { if (type === 'click') printClick = fn; } };
const smtpFields = [{ disabled: false }, { disabled: false }];
let methodChange = null;
const methodSelect = {
  value: 'mail',
  form: { querySelectorAll: (selector) => (selector === '[data-smtp-only]' ? smtpFields : []) },
  addEventListener: (type, fn) => { if (type === 'change') methodChange = fn; },
};
const document = {
  querySelectorAll: (selector) => ({ 'output[data-range-output]': [output], '[data-print]': [printButton], 'select[data-mail-method]': [methodSelect] }[selector] ?? []),
  getElementById: (id) => (id === 'visuals_gain' ? input : null),
};
vm.runInNewContext(readFileSync(new URL('../assets/app.js', import.meta.url), 'utf8'), { document, window: { print: () => { printed++; } } });

input.value = '250';
listeners.input();
assert.equal(output.textContent, '250 %', 'slider value is shown with its unit while dragging');
input.value = '10';
listeners.input();
assert.equal(output.textContent, '10 %', 'the unit is kept on later changes');

// Print button on the running order page (print.php).
printClick();
assert.equal(printed, 1, 'the print button opens the print dialog');

// Mail settings: SMTP fields are disabled while PHP mail() is selected.
assert.ok(smtpFields.every((field) => field.disabled), 'SMTP fields start disabled when mail() is stored');
methodSelect.value = 'smtp';
methodChange();
assert.ok(smtpFields.every((field) => !field.disabled), 'choosing SMTP enables the SMTP fields');
methodSelect.value = 'mail';
methodChange();
assert.ok(smtpFields.every((field) => field.disabled), 'choosing mail() disables them again');

console.log('App script tests passed.');
