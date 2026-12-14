const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const nodes = {};
const calls = [];
const buttons = ['import', 'edit', 'save', 'undo'].map(key => '#monthly-astrometry-' + key);
const keys = ['camera_code', 'month_start', 'model', 'star_count', 'residual_az', 'residual_zd', 'fits_rotate',
    'a0', 'xo', 'yo', 'xz', 'yz', 'v', 's', 'd', 'j', 'phi'];
const inputs = keys.map(key => '#astrometry-' + key);
const fixture = {camera_code: 'ITLO11', month_start: '2026-11-01', model: 'proj_rotz_exp1_asym',
    fits_rotate: 6, star_count: 11270, residual_az: 25.81, residual_zd: 42.56,
    parameters: {a0: 5.87009, xo: 467, yo: 643, xz: 467, yz: 643, v: 0.0028, s: 0.0034, d: 0.0086, j: 0.0006, phi: 4.4}};
let confirmImport = true;
let confirmMessage = '';
let mode = 'success';
const historyFixture = {...fixture, history: [
    {...fixture, month_start: '2026-09-01', solution_reference: 'ITLO11_202609', solution_date: '2026-09-01'},
    {...fixture, solution_reference: 'ITLO11_202611', solution_date: '2026-11-01'}
]};
class AjaxPromise {
    constructor(promise) { this.promise = promise; }
    then(success, failure) { return new AjaxPromise(this.promise.then(success, failure)); }
    done(callback) { this.promise = this.promise.then(callback); return this; }
    fail(callback) { this.promise = this.promise.catch(callback); return this; }
    always(callback) { this.promise = this.promise.finally(callback); return this; }
}
function jquery(selector) {
    if (typeof selector === 'function') { selector(); return; }
    const ids = Array.isArray(selector) ? selector : [selector];
    ids.forEach(id => { nodes[id] ||= {disabled: inputs.includes(id), value: '', handlers: {}}; });
    const control = {
        0: {checkValidity: () => true, reportValidity() {}}, length: ids.length,
        prop(key, value) {
            if (arguments.length === 1) return nodes[ids[0]][key];
            ids.forEach(id => { nodes[id][key] = value; }); return control;
        },
        val(value) {
            if (arguments.length === 0) return nodes[ids[0]].value;
            ids.forEach(id => { nodes[id].value = value == null ? '' : String(value); }); return control;
        },
        text(value) { ids.forEach(id => { nodes[id].text = value; }); return control; },
        toggle(value) { ids.forEach(id => { nodes[id].visible = value; }); return control; },
        toggleClass() { return control; },
        first() { return jquery(ids[0]); },
        find(kind) { return jquery(kind === 'input' ? inputs : kind === 'button' ? buttons : [...buttons, ...inputs]); },
        on(event, handler) { ids.forEach(id => { nodes[id].handlers[event] = handler; }); return control; }
    };
    return control;
}
jquery.ajax = options => {
    calls.push(options);
    let response;
    if (options.url.endsWith('/monthly')) response = {result: true, data: fixture};
    else if (options.url.endsWith('/csfr')) {
        if (mode === 'csrf') return new AjaxPromise(Promise.reject({responseJSON: {message: 'CSRF failed'}}));
        response = {result: true, data: {token: 'test-token'}};
    } else if (options.type === 'POST') {
        if (mode === 'network') return new AjaxPromise(Promise.reject({responseJSON: {message: 'Grafana unreachable'}}));
        response = {result: true, data: mode === 'history' ? historyFixture : fixture};
    } else response = {result: true, data: {camera_code: 'ITLO11'}};
    return new AjaxPromise(Promise.resolve(response));
};
const app = {$: jquery, _: text => text, window: {confirm: text => { confirmMessage = text; return confirmImport; }}};
vm.createContext(app);
vm.runInContext(fs.readFileSync(require('node:path').join(__dirname, '../js/stationAstrometry.js'), 'utf8'), app);
const settle = () => new Promise(resolve => setImmediate(resolve));
const click = key => nodes['#monthly-astrometry-' + key].handlers.click();
(async () => {
    await settle();
    confirmImport = false;
    click('import');
    await settle();
    assert.equal(calls.filter(call => call.type === 'POST').length, 0, 'Cancel must not import');
    assert.match(confirmMessage, /ITLO11/);
    assert.match(confirmMessage, /sovrascritti/);
    assert.equal(nodes['#monthly-astrometry-import'].disabled, false);

    confirmImport = true;
    nodes['#astrometry-camera_code'].value = 'ITLO06';
    click('import');
    assert.equal(nodes['#monthly-astrometry-import'].disabled, true, 'Disable duplicate click');
    await settle();
    const post = calls.find(call => call.type === 'POST');
    assert.deepEqual(JSON.parse(post.data), {token: 'test-token', data: {confirmed: true, camera_code: 'ITLO11'}}, 'Use code from server, not manual field');
    assert.equal(nodes['#astrometry-camera_code'].value, 'ITLO11');
    assert.equal(nodes['#astrometry-month_start'].value, '2026-11');
    assert.equal(nodes['#astrometry-fits_rotate'].value, '6');
    assert.equal(nodes['#astrometry-a0'].disabled, true, 'Import leaves saved fields read-only');

    for (mode of ['network', 'csrf']) {
        calls.length = 0;
        click('edit');
        nodes['#astrometry-a0'].value = '123';
        click('import');
        await settle();
        assert.equal(nodes['#astrometry-a0'].value, '123', 'Failure preserves unsaved input');
        assert.equal(nodes['#astrometry-a0'].disabled, false, 'Failure restores editing');
        assert.equal(nodes['#monthly-astrometry-import'].disabled, false);
        if (mode === 'csrf') assert.equal(calls.filter(call => call.type === 'POST').length, 0);
    }
    mode = 'success';
    calls.length = 0;
    nodes['#monthly-astrometry-form'].handlers.submit({preventDefault() {}});
    await settle();
    const manual = calls.find(call => call.type === 'PUT');
    assert.equal(JSON.parse(manual.data).data.parameters.a0, '123', 'Manual override still saves');
    calls.length = 0;
    jquery('#astrometry-solution-reference').val('/archive/ITLO11_202510/');
    nodes['#detection-astrometry-import'].handlers.click();
    await settle();
    const detectionPost = calls.find(call => call.type === 'POST');
    assert.deepEqual(JSON.parse(detectionPost.data), {token: 'test-token', data: {
        confirmed: true, camera_code: 'ITLO11', solution_reference: '/archive/ITLO11_202510/'
    }}, 'Exact detection reference with station identity from server');
    assert.match(confirmMessage, /Se assente/);
    assert.equal(nodes['#detection-astrometry-import'].disabled, false, 'Detection import control restored');
    mode = 'history';
    calls.length = 0;
    click('import');
    await settle();
    assert.match(confirmMessage, /tutte le soluzioni indicizzate/);
    assert.match(confirmMessage, /indice e vuoto/);
    assert.match(nodes['#astrometry-history-summary'].text, /2 soluzioni salvate/);
    assert.match(nodes['#astrometry-history-list'].text, /ITLO11_202609/);
    assert.match(nodes['#astrometry-history-list'].text, /ITLO11_202611/);
    assert.equal(calls.filter(call => call.type === 'POST').length, 1, 'One sync button request downloads whole archive server-side');
    // Cancelling a manual override must preserve the local history.
    calls.length = 0; confirmImport = false;
    nodes['#monthly-astrometry-form'].handlers.submit({preventDefault() {}});
    await settle();
    assert.match(confirmMessage, /sostituira lo storico/);
    assert.equal(calls.filter(call => call.type === 'PUT').length, 0, 'Manual override requires confirmation before replacing archive');
    confirmImport = true;
    nodes['#monthly-astrometry-form'].handlers.submit({preventDefault() {}});
    await settle();
    const manualArchiveOverride = calls.find(call => call.type === 'PUT');
    assert.ok(manualArchiveOverride && !('history' in JSON.parse(manualArchiveOverride.data).data), 'Manual override explicitly returns to single-calibration mode');
    assert.ok(!JSON.stringify(calls).includes('prisma:prisma'), 'Browser receives no Grafana credentials');
    console.log('PASS: monthly/detection import confirmation, explicit fallback, station identity, CSRF/network errors and manual override');
})().catch(error => { console.error(error); process.exitCode = 1; });
