// Run with node; exercise the real Home code with controlled AJAX completion.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const dom = {};
const requests = [];
function jquery(selector) {
    return {ready() {}, on() {}, click() {}, html(value) { dom[selector] = value; }};
}
jquery.ajax = function (options) {
    const callbacks = {};
    const request = {options, callbacks};
    requests.push(request);
    const chain = {};
    ['done', 'fail', 'always'].forEach(name => { chain[name] = callback => { callbacks[name] = callback; return chain; }; });
    return chain;
};
const app = { $: jquery, document: {}, _: text => text, console,
    setDetectionVisibility() {}, DetectionModel: function () {} };
vm.createContext(app);
vm.runInContext(fs.readFileSync(require('node:path').join(__dirname, '../js/home.js'), 'utf8'), app);
function response(day, hour, name) {
    return {result: true, data: [name, day + ':1', hour, 'data:image/png;base64,AAAA', name]};
}
function finish(request, data, failed = false) {
    request.callbacks[failed ? 'fail' : 'done'](data);
    request.callbacks.always();
}
function load() { const start = requests.length; app.loadLastImage(); return requests.slice(start); }
function selected(text) { assert.ok(dom['#last-image-description'].includes(text), dom['#last-image-description']); }

let batch = load();
assert.match(batch[2].options.url, /lastscheduled$/);
assert.equal(batch[2].options.timeout, 30000);
finish(batch[2], response('2026-12-14', '03:00:00', 'scheduled'));
assert.equal(dom['#last-image-description'], undefined, 'Wait for every source');
finish(batch[0], JSON.stringify(response('2026-12-14', '01:00:00', 'stack')));
finish(batch[1], response('2026-12-14', '02:00:00', 'capture'));
selected('Acquisizione schedulata');

batch = load();
finish(batch[0], response('2026-12-14', '23:59:59', 'stack'));
finish(batch[1], response('2026-12-15', '00:00:00', 'capture'));
finish(batch[2], null, true);
selected('Capture');

batch = load();
finish(batch[0], response('2026-12-14', '01:00:00', 'stack'));
finish(batch[1], response('2026-12-14', '01:00:00', 'capture'));
finish(batch[2], response('2026-12-14', '01:00:00', 'scheduled'));
selected('Stack'); // Preserve the existing priority on equal timestamps.

batch = load();
finish(batch[0], {result: false, data: response('2026-12-14', '01:00:00', 'bad').data});
finish(batch[1], 'not json');
finish(batch[2], null, true);
selected('Nessuna immagine');
assert.equal(dom['#last-image-preview'], '', 'Remove stale preview when all sources fail');
assert.equal(app.lastImageTimestamp(response('2026-02-31', '01:00:00', 'bad').data), null);
assert.equal(app.lastImageTimestamp(['file', '<script>:1', '01:00:00', 'bad']), null);

const old = load();
batch = load();
batch.forEach(request => finish(request, response('2026-12-14', '01:00:00', 'new')));
const current = dom['#last-image-description'];
old.forEach(request => finish(request, response('2026-12-16', '01:00:00', 'old')));
assert.equal(dom['#last-image-description'], current, 'Ignore old refresh responses');
console.log('PASS: all three sources, completion order, errors, dates, ties, stale preview and concurrent refreshes');
