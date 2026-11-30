const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync('public/navigation-feedback.js', 'utf8');
const layout = fs.readFileSync('resources/views/layouts/app.blade.php', 'utf8');
const loader = layout.match(/<div id="navigation-loading"[\s\S]*?(?=<header )/)[0];
assert.match(loader, /class="navigation-loading" hidden>/);
assert.doesNotMatch(loader, /<img|<script/);
assert.match(fs.readFileSync('public/navigation-feedback.css', 'utf8'), /\.navigation-loading\{[^}]*pointer-events:none/);

const events = {};
const pending = new Map();
const progress = { hidden: true };
let nextTimer = 0;
const document = {
  getElementById: id => id === 'navigation-loading' ? progress : null,
  body: { classList: { contains: () => false, remove: () => {} } },
  addEventListener: (name, fn) => (events[name] ??= []).push(fn),
  querySelector: () => null,
  querySelectorAll: () => [],
};
vm.runInNewContext(source, {
  document, URL, location: new URL('https://ecfhl.test/'),
  window: { addEventListener: (name, fn) => (events[name] ??= []).push(fn) },
  setTimeout: (fn, after) => { assert.equal(after, 250); pending.set(++nextTimer, fn); return nextTimer; },
  clearTimeout: id => pending.delete(id),
});
const fire = (name, e) => events[name]?.forEach(fn => fn(e));
const click = (extra = {}) => fire('click', {
  target: { closest: selector => selector === 'a[href]' ? {
    href: 'https://ecfhl.test/recap', hasAttribute: () => false, getAttribute: () => '/recap', closest: () => true,
  } : null },
  button: 0, ...extra,
});

assert.equal(progress.hidden, true, 'an arriving page starts uncovered');
assert.equal(pending.size, 0, 'arriving page does not run a reveal timer');
click({ ctrlKey: true });
click({ defaultPrevented: true });
assert.equal(pending.size, 0, 'background and handled links should not show progress');
click();
assert.equal(progress.hidden, true, 'fast transitions do not flash progress');
fire('pagehide');
assert.equal(pending.size, 0, 'navigation away cancels the outgoing timer');
click();
[...pending.values()].forEach(fn => fn());
assert.equal(progress.hidden, false, 'slow transitions show the compact status');
const blocker = () => assert.fail('the indicator must not cancel a second navigation');
click({ preventDefault: blocker, stopImmediatePropagation: blocker });
fire('pageshow', { persisted: true });
assert.equal(progress.hidden, true, 'back/forward cache restore does not show old progress');
assert.equal(pending.size, 0);
console.log('Navigation feedback passed: non-blocking arrival, delayed progress, and history restore.');
