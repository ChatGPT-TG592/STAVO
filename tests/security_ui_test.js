const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const listeners = {};
global.document = {
  addEventListener(name, callback) {
    listeners[name] = callback;
  },
};
global.HTMLFormElement = class {
  constructor(confirmText) {
    this.dataset = confirmText ? { confirm: confirmText } : {};
  }
};
global.Element = class {
  constructor(printable) {
    this.printable = printable;
  }

  closest(selector) {
    assert.equal(selector, '[data-print]');
    return this.printable ? this : null;
  }
};

let accepted = false;
let confirmation = '';
let printCount = 0;
global.window = {
  confirm(message) {
    confirmation = message;
    return accepted;
  },
  print() {
    printCount++;
  },
};

vm.runInThisContext(fs.readFileSync('assets/security-ui.js', 'utf8'));

let prevented = false;
listeners.submit({
  target: new HTMLFormElement('Eintrag löschen?'),
  preventDefault() {
    prevented = true;
  },
});
assert.equal(confirmation, 'Eintrag löschen?');
assert.equal(prevented, true);

accepted = true;
prevented = false;
listeners.submit({
  target: new HTMLFormElement('Änderung speichern?'),
  preventDefault() {
    prevented = true;
  },
});
assert.equal(prevented, false);

listeners.click({ target: new Element(true) });
assert.equal(printCount, 1);
listeners.click({ target: new Element(false) });
assert.equal(printCount, 1);

console.log('Security UI checks passed.');
