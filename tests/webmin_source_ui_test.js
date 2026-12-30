const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const nodes = {};
const calls = [];
let confirmed = true;
let mode = 'success';
class AjaxPromise {
    constructor(promise) { this.promise = promise; }
    then(callback, failure) { return new AjaxPromise(this.promise.then(callback, failure)); }
    done(callback) { this.promise = this.promise.then(callback); return this; }
    fail(callback) { this.promise = this.promise.catch(callback); return this; }
    always(callback) { this.promise = this.promise.finally(callback); return this; }
}
function jquery(selector) {
    const node = selector === '<div>' ? {} : (nodes[selector] ||= {});
    const control = {
        ready() {},
        prop(key, value) { if (arguments.length === 1) return node[key]; node[key] = value; return control; },
        hide() { node.visible = false; return control; },
        show() { node.visible = true; return control; },
        empty() { node.text = ''; return control; },
        text(value) { node.text = value; return control; },
        html(value) {
            if (arguments.length === 0) return String(node.text || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
            node.html = value; return control;
        }
    };
    return control;
}
jquery.ajax = options => {
    calls.push(options);
    if (options.url.endsWith('/csfr')) return new AjaxPromise(mode === 'csrf' ? Promise.reject({}) : Promise.resolve({result: true, data: {token: 'token'}}));
    if (mode === 'network') return new AjaxPromise(Promise.reject({responseJSON: {message: '<failed>', data: {output: '<raw output>'}}}));
    return new AjaxPromise(Promise.resolve(mode === 'server' ? {result: false, message: '<failed>', data: {output: 'git failed'}} : {result: true, data: {output: 'updated'}}));
};
const app = {$: jquery, document: {}, _: text => text, confirm: () => confirmed};
vm.createContext(app);
vm.runInContext(fs.readFileSync(require('node:path').join(__dirname, '../js/manutenzione.js'), 'utf8'), app);
const settle = () => new Promise(resolve => setImmediate(resolve));
(async () => {
    confirmed = false;
    app.updateWebminSource();
    assert.equal(calls.length, 0, 'Cancel must not request CSRF or update');
    confirmed = true;
    app.updateWebminSource();
    app.updateWebminSource();
    assert.equal(nodes['#btn-update-source'].disabled, true, 'Disable duplicate clicks');
    await settle();
    const posts = calls.filter(call => call.method === 'POST');
    assert.equal(posts.length, 1);
    assert.deepEqual(JSON.parse(posts[0].data), {token: 'token', confirmed: true});
    assert.equal(nodes['#btn-update-source'].disabled, false);
    assert.equal(nodes['#btn-reload-after-update'].visible, true);
    assert.equal(nodes['#source-update-output'].text, 'updated');
    for (mode of ['server', 'network', 'csrf']) {
        calls.length = 0;
        app.updateWebminSource();
        await settle();
        assert.equal(nodes['#btn-update-source'].disabled, false);
        assert.equal(nodes['#btn-reload-after-update'].visible, false);
        assert.match(nodes['#source-update-status'].html, /alert-danger/);
        assert.ok(!nodes['#source-update-status'].html.includes('<failed>'), 'Escape server error HTML');
        if (mode === 'csrf') assert.equal(calls.filter(call => call.method === 'POST').length, 0);
    }
    calls.length = 0;
    mode = 'success';
    app.generateFreetureMetrics();
    app.generateFreetureMetrics();
    assert.equal(nodes['#btn-freeture-metrics'].disabled, true);
    await settle();
    const metricPosts = calls.filter(call => call.method === 'POST');
    assert.equal(metricPosts.length, 1, 'Metrics generation prevents duplicate clicks');
    assert.equal(metricPosts[0].url, '/lib/manutenzione/V2/manutenzione/freeture/metrics');
    assert.deepEqual(JSON.parse(metricPosts[0].data), {token: 'token'});
    assert.match(nodes['#freeture-metrics-status'].text, /freeture_config\.prom/);
    assert.equal(nodes['#btn-freeture-metrics'].disabled, false);
    for (mode of ['server', 'network', 'csrf']) {
        calls.length = 0;
        app.generateFreetureMetrics();
        await settle();
        assert.equal(nodes['#btn-freeture-metrics'].disabled, false);
        assert.ok(nodes['#freeture-metrics-status'].text);
        assert.equal(nodes['#freeture-metrics-status'].html, undefined, 'Metrics messages use text, never server HTML');
        if (mode === 'csrf') assert.equal(calls.filter(call => call.method === 'POST').length, 0);
    }
    console.log('PASS: source update and metrics generation, duplicate clicks, CSRF, payloads, success and errors');
})().catch(error => { console.error(error); process.exitCode = 1; });
