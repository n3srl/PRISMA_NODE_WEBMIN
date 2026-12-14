const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const ids = ['compass', 'equatorial-grid', 'star-names', 'deep-sky-names', 'constellations', 'meteor-radiants', 'solar-system'];
const keys = ['previewCompass', 'previewEquatorialGrid', 'previewStarNames', 'previewDeepSkyNames', 'previewConstellations', 'previewMeteorRadiants', 'previewSolarSystem'];
const nodes = {};
const calls = [];
let fail = false;
class Ajax {
    constructor(promise) { this.promise = promise; }
    then(success, failure) { return new Ajax(this.promise.then(success, failure)); }
    done(callback) { this.promise = this.promise.then(callback); return this; }
    fail(callback) { this.promise = this.promise.catch(callback); return this; }
    always(callback) { this.promise = this.promise.finally(callback); return this; }
}
function jquery(selector) {
    if (typeof selector === 'function') { selector(); return; }
    const selected = typeof selector === 'string' ? selector.split(',').map(s => s.trim()) : ['document'];
    selected.forEach(id => { nodes[id] ||= {disabled: true, checked: false}; });
    const element = {
        length: selected.length, ready() {},
        prop(key, value) { if (arguments.length === 1) return nodes[selected[0]][key]; selected.forEach(id => { nodes[id][key] = value; }); return element; },
        is() { return nodes[selected[0]].checked; },
        on(event, handler) { selected.forEach(id => { nodes[id][event] = handler; }); return element; },
        text(value) { selected.forEach(id => { nodes[id].text = value; }); return element; },
        addClass() { return element; }, removeClass() { return element; }
    };
    return element;
}
jquery.ajax = options => {
    calls.push(options);
    if (options.url.endsWith('/csfr')) return new Ajax(Promise.resolve({data: {token: 'test'}}));
    if (options.type === 'PUT' && fail) return new Ajax(Promise.reject({responseJSON: {message: 'write denied'}}));
    const data = options.type === 'PUT' ? JSON.parse(options.data).data : Object.fromEntries(keys.map(key => [key, false]));
    return new Ajax(Promise.resolve({result: true, data}));
};
const app = {$: jquery, document: {}, _: text => text};
vm.createContext(app);
vm.runInContext(fs.readFileSync(require('node:path').join(__dirname, '../js/settings.js'), 'utf8'), app);
const settle = () => new Promise(resolve => setImmediate(resolve));
(async () => {
    await settle();
    for (let i = 0; i < ids.length; i++) {
        const selected = '#enable-preview-' + ids[i];
        nodes[selected].checked = true;
        nodes[selected].change();
        assert.equal(nodes[selected].disabled, true, 'Disable while saving');
        await settle();
        const put = calls.filter(call => call.type === 'PUT').at(-1);
        assert.deepEqual(JSON.parse(put.data), {token: 'test', data: Object.fromEntries(keys.map((key, j) => [key, j <= i]))});
        assert.equal(nodes[selected].disabled, false, 'Restore controls');
    }
    fail = true;
    nodes['#enable-preview-star-names'].checked = false;
    nodes['#enable-preview-star-names'].change();
    await settle();
    assert.equal(nodes['#enable-preview-star-names'].checked, true, 'Failed save restores persisted state');
    assert.equal(nodes['#preview-overlays-status'].text, 'write denied');
    console.log('PASS: seven independent controls, CSRF payload, pending state and failed-save recovery');
})().catch(error => { console.error(error); process.exitCode = 1; });
