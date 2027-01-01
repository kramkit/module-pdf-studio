'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const {JSDOM} = require('jsdom');
const dom = new JSDOM('<main></main>', {url: 'https://studio.example.invalid/'});
const data = JSON.parse(fs.readFileSync(0, 'utf8'));
global.window = dom.window;
global.document = dom.window.document;
window.confirm = () => true;
window.FORM_KEY = 'test-form-key';
const $ = require('jquery');
const modules = {jquery: $, 'mage/translate': text => text};
function load(name) {
    if (!modules[name]) {
        global.define = (requires, factory) => { modules[name] = factory(...requires.map(load)); };
        require('../../view/adminhtml/web/js/' + name.split('/').pop());
    }
    return modules[name];
}

const requests = [];
const revoked = [];
global.XMLHttpRequest = class {
    open(method, url) {
        assert.equal(method, 'POST');
        assert.equal(url, data.urls.preview);
    }
    setRequestHeader() {}
    send(body) {
        this.form = new URLSearchParams(body);
        requests.push(this);
    }
    abort() { this.cancelled = true; }
    succeed() {
        this.status = 200;
        this.response = new Blob(['%PDF-1.4']);
        this.getResponseHeader = () => 'application/pdf';
        this.onload();
    }
};
URL.createObjectURL = () => 'blob:sample';
URL.revokeObjectURL = value => revoked.push(value);
const button = name => $('button').filter(function () { return this.textContent === name; }).first();
const control = id => $('[data-focus="' + id + '"]');
const tab = id => $('[data-tab="' + id + '"]').trigger('click');
const render = () => button('Render here').trigger('click');

load('KramKit_PdfStudio/js/studio')(data, $('main')[0]);
assert.equal($('main [data-tab="design"]').attr('aria-selected'), 'true');
const profileWorkspace = $('<div>').appendTo('body');
load('KramKit_PdfStudio/js/studio')({...data, profilesFirst: true}, profileWorkspace[0]);
assert.equal(profileWorkspace.find('[data-tab="profiles"]').attr('aria-selected'), 'true');
assert.equal(profileWorkspace.find('#kkpdf-import').length, 1);
profileWorkspace.remove();
$('.kkpdf-pane details').first().prop('open', true).trigger('toggle');
$('#kkpdf-recipe-query').val('brochure').trigger('input');
assert.equal($('#kkpdf-recipe-results button').length, 1);
control('recipe-product-brochure').trigger('click');
assert.equal($('#kkpdf-type').val(), 'catalog');
assert.ok(control('kkpdf-brochure_mode').prop('checked'));
render();
assert.equal(requests.length, 1);
assert.ok(!requests[0].form.has('entity_id'));
assert.equal(requests[0].form.get('form_key'), window.FORM_KEY);
assert.ok(JSON.parse(requests[0].form.get('config')).brochure_cover);
requests[0].succeed();
assert.equal($('.kkpdf-proof iframe').length, 1);
control('kkpdf-brochure_cover').trigger('click');
assert.equal($('.kkpdf-proof iframe').length, 0);
assert.deepEqual(revoked, ['blob:sample']);
button('Undo').trigger('click');
assert.ok(control('kkpdf-brochure_cover').prop('checked'));
render();
$('select[aria-label="PDF preview source"]').val('record').trigger('change');
assert.ok(requests[1].cancelled);
requests[1].succeed();
assert.equal($('.kkpdf-proof iframe').length, 0);
render();
assert.equal(requests.length, 2);
$('select[aria-label="PDF preview source"]').val('sample').trigger('change');
control('kkpdf-brochure_mode').trigger('click');
tab('content');
$('.kkpdf-row-label').filter(function () { return this.textContent === 'Item table'; }).trigger('click');
$('#kkpdf-sort').val('price').trigger('change');
$('#kkpdf-sort_direction').val('desc').trigger('change');
control('kkpdf-column-label-name').val('Item & finish').trigger('input');
control('kkpdf-column-align-name').val('center').trigger('change');
assert.equal($('.kkpdf-sheet th').first().text(), 'Item & finish');
assert.equal($('.kkpdf-sheet th').first().css('text-align'), 'center');
control('kkpdf-column-width-name').val('100').trigger('input');
render();
assert.equal(requests.length, 2);
assert.match($('.kkpdf-validation').text(), /100 percent/);
$('.kkpdf-validation button').first().trigger('click');
assert.ok($('.kkpdf-column-style').prop('open'));
control('kkpdf-column-width-name').val('40').trigger('input');
tab('stationery');
$('#kkpdf-footer_2').val('Support desk').trigger('input');
assert.match($('.kkpdf-paper-footer').text(), /Support desk/);
render();
const profile = JSON.parse(requests[2].form.get('config'));
assert.equal(profile.sort_direction, 'desc');
assert.equal(profile.sort, 'price');
assert.deepEqual(profile.column_style.name, {label: 'Item & finish', align: 'center', width: 40});
requests[2].ontimeout();
assert.match($('.kkpdf-route-result').text(), /Open PDF/);
assert.equal($('.kkpdf-proof iframe').length, 0);
// Only a current response may replace the PDF after typing, switching profiles or selecting a private record.
button('Full screen').trigger('click');
assert.ok($('main').hasClass('kkpdf-expanded'));
$('main').trigger($.Event('keydown', {key: 'Escape'}));
assert.ok(!$('main').hasClass('kkpdf-expanded'));
tab('design');
tab('collections');
assert.equal($('.kkpdf-collections button').length, 25);
$('select[aria-label="Collection family"]').val('Thermal').trigger('change');
assert.equal($('.kkpdf-collections button').length, 2);
control('collection-receipt').trigger('click');
assert.match($('.kkpdf-dimensions').text(), /80 × 220/);
button('Undo').trigger('click');
tab('brands');
assert.match($('.kkpdf-brand-kits').text(), /Save a source/);
tab('design');
const timers = new Map();
const setTimer = global.setTimeout, clearTimer = global.clearTimeout;
global.setTimeout = (fn, ms) => { timers.set(fn, ms); return fn; };
global.clearTimeout = fn => timers.delete(fn);
function tick(ms) {
    const entries = Array.from(timers).filter(entry => entry[1] === ms);
    assert.equal(entries.length, 1);
    timers.delete(entries[0][0]);
    entries[0][0]();
}
const calls = [];
$.ajax = options => {
    const task = $.Deferred();
    task.abort = () => {
        task.aborted = true;
        task.reject({});
    };
    calls.push({options, task});
    return task;
};
button('Live preview').trigger('click');
const initial = requests.at(-1);
$('#kkpdf-title').val('Updated heading').trigger('input');
$('#kkpdf-title').val('Final heading').trigger('input');
assert.ok(initial.cancelled);
initial.succeed();
assert.equal($('.kkpdf-proof iframe').length, 0);
tick(650);
const next = requests.at(-1);
assert.equal(JSON.parse(next.form.get('config')).title, 'Final heading');
next.succeed();
assert.equal($('.kkpdf-proof iframe').length, 1);
$('#kkpdf-title').val('').trigger('input').trigger('focus');
assert.equal($('.kkpdf-proof iframe').length, 0);
assert.match($('.kkpdf-validation').text(), /Document title · Enter a value/);
assert.equal(document.activeElement.id, 'kkpdf-title');
$('#kkpdf-title').val('Final heading').trigger('input');
assert.equal($('.kkpdf-validation').text(), '');
$('select[aria-label="Sample scenario"]').val('long').trigger('change');
tick(650);
assert.equal(requests.at(-1).form.get('scenario'), 'long');
requests.at(-1).succeed();
button('Check layout').trigger('click');
assert.equal(calls.at(-1).options.data.format, 'health');
calls.at(-1).task.resolve({pages: 2, checks: [{level: 'warn', message: 'Check margins'}]});
assert.match($('.kkpdf-report').text(), /Check margins/);
$('select[aria-label="PDF preview source"]').val('record').trigger('change');
assert.equal($('.kkpdf-proof iframe').length, 0);
assert.equal($('.kkpdf-report').text(), '');
$('.kkpdf-find input').val('ITEM-123').trigger('input');
button('Find records').trigger('click');
assert.equal(calls.at(-1).options.data.query, 'ITEM-123');
calls.at(-1).task.resolve({records: [{id: 27, label: 'ITEM-123'}]});
$('select[aria-label="Choose a record"]').val('27').trigger('change');
button('Live preview').trigger('click');
const privateRender = requests.at(-1);
assert.equal(privateRender.form.get('entity_id'), '27');
assert.ok(!privateRender.form.has('scenario'));
privateRender.succeed();
assert.equal($('.kkpdf-proof iframe').length, 1);
button('Check routing').trigger('click');
const oldRoute = calls.at(-1);
assert.equal(oldRoute.options.data.entity_id, '27');
$('input[aria-label="Internal entity ID"]').val('31').trigger('input');
assert.equal($('.kkpdf-proof iframe').length, 0);
assert.ok(oldRoute.task.aborted);
button('Check routing').trigger('click');
assert.equal(calls.at(-1).options.data.entity_id, '31');
calls.at(-1).task.resolve({message: 'Current record routing'});
assert.match($('.kkpdf-route-result').text(), /Current record routing/);
$('select[aria-label="PDF preview source"]').val('sample').trigger('change');
$('.kkpdf-autosave input').trigger('click');
tick(5000);
const pending = calls.at(-1);
assert.equal(pending.options.data.mode, 'draft');
$('#kkpdf-title').val('Still typing').trigger('input');
pending.task.resolve({profile: {id: 22, revision: 1, config: JSON.parse(pending.options.data.config)}});
assert.equal($('#kkpdf-title').val(), 'Still typing');
tick(5000);
assert.equal(calls.at(-1).options.data.revision, 1);
calls.at(-1).task.reject({responseJSON: {error: 'Stale revision'}});
assert.ok(!$('.kkpdf-autosave input').prop('checked'));
assert.match($('.kkpdf-feedback').text(), /Stale revision/);

// Starting a copy leaves an in-flight autosave attached to its original profile.
$('.kkpdf-autosave input').trigger('click');
tick(5000);
const originalDraft = calls.at(-1);
tab('profiles');
button('Duplicate profile').trigger('click');
originalDraft.task.reject({responseJSON: {error: 'Original profile revision conflict'}});
assert.ok($('.kkpdf-autosave input').prop('checked'));
assert.match($('.kkpdf-feedback').text(), /Copy ready as a new profile/);
tick(5000);
const copiedDraft = calls.at(-1);
assert.equal(copiedDraft.options.data.id, 0);
copiedDraft.task.resolve({profile: {id: 23, revision: 1, config: JSON.parse(copiedDraft.options.data.config)}});
$('.kkpdf-autosave input').trigger('click');

tab('design');
$('#kkpdf-type').val('invoice').trigger('change');
tab('content');
$('.kkpdf-row-label').filter(function () { return this.textContent === 'Introduction'; }).trigger('click');
$('#kkpdf-intro').val('Original introduction').trigger('input');
const profileRecord = (request, revision) => ({
    id: 23, revision, config: JSON.parse(request.options.data.config),
    history: [3, 2, 1].slice(3 - revision).map(number => ({revision: number, created_at: '2026-12-01', author: 'Test'})),
});
button('Save draft').trigger('click');
const beforeInline = profileRecord(calls.at(-1), 2);
calls.at(-1).task.resolve({profile: beforeInline});
$('.kkpdf-paper-section').filter(function () { return this.textContent.includes('Original introduction'); }).trigger('dblclick');
const inline = $('.kkpdf-inline').val('Zahájení {{number}}');
assert.equal(inline.length, 1);
const unload = new window.Event('beforeunload', {cancelable: true});
assert.equal(window.dispatchEvent(unload), false);
inline[0].dispatchEvent(new window.KeyboardEvent('keydown', {key: 'z', ctrlKey: true, bubbles: true, cancelable: true}));
assert.equal(inline.val(), 'Zahájení {{number}}');
assert.equal(document.activeElement, inline[0]);
inline[0].dispatchEvent(new window.KeyboardEvent('keydown', {key: 's', ctrlKey: true, bubbles: true, cancelable: true}));
const inlineSave = calls.at(-1);
assert.equal(inlineSave.options.data.revision, 2);
assert.equal(JSON.parse(inlineSave.options.data.config).intro, 'Zahájení {{number}}');
inlineSave.task.resolve({profile: profileRecord(inlineSave, 3)});
assert.match($('.kkpdf-status').text(), /Saved revision 3/);
assert.doesNotMatch($('.kkpdf-status').text(), /Unsaved changes/);

tab('profiles');
$('[aria-label="Load revision 2"]').trigger('click');
const olderRevision = calls.at(-1);
assert.equal(olderRevision.options.data.revision, 2);
$('[aria-label="Load revision 1"]').trigger('click');
assert.ok(olderRevision.task.aborted);
assert.equal(calls.at(-1).options.data.revision, 1);
calls.at(-1).task.resolve({config: {...beforeInline.config, intro: 'First introduction'}});
assert.match($('.kkpdf-sheet').text(), /First introduction/);
button('Undo').trigger('click');
assert.match($('.kkpdf-sheet').text(), /Zahájení/);

$('select[aria-label="PDF preview source"]').val('record').trigger('change');
$('input[aria-label="Internal entity ID"]').val('27').trigger('input');
button('Check invoice data').trigger('click');
const oldInvoice = calls.at(-1);
assert.equal(oldInvoice.options.data.format, 'preflight');
$('input[aria-label="Internal entity ID"]').val('31').trigger('input');
assert.ok(oldInvoice.task.aborted);
button('Check invoice data').trigger('click');
assert.equal(calls.at(-1).options.data.entity_id, '31');
calls.at(-1).task.resolve({currency: 'EUR', amounts: [], taxes: [], checks: []});
assert.match($('.kkpdf-review').text(), /Reconciled amounts · EUR/);

data.urls.brands = '/brands';
data.profiles.push(
    {id: 24, revision: 1, published: 1, config: {...beforeInline.config, name: 'Brand source'}},
    {id: 25, revision: 1, published: 1, config: {...beforeInline.config, name: 'Brand recipient'}},
);
tab('brands');
$('.kkpdf-brand-kits select').val('24').trigger('change');
assert.equal(calls.at(-1).options.data.mode, 'links');
calls.at(-1).task.resolve({limit: 10, links: []});
$('.kkpdf-brand-recipient input[value="25"]').trigger('click');
button('Review changes').trigger('click');
calls.at(-1).task.resolve({token: 'reviewed-kit', plan: {
    source_id: 24, source_name: 'Brand source', source_revision: 1,
    recipients: [{id: 25, name: 'Brand recipient', revision: 1, next_revision: 2, status: 'publish'}],
}});
button('Apply reviewed Brand Kit').trigger('click');
const applyKit = calls.at(-1);
assert.equal(applyKit.options.data.mode, 'publish');
assert.ok($('#kkpdf-profile').prop('disabled'));
assert.ok($('.kkpdf-pane').is('[inert]'));
tab('design');
assert.equal($('[data-tab="brands"]').attr('aria-selected'), 'true');
applyKit.task.reject({responseJSON: {error: 'Brand Kit changed'}});
assert.match($('.kkpdf-brand-kits [role="status"]').text(), /Brand Kit changed/);
assert.ok(!$('#kkpdf-profile').prop('disabled'));
assert.ok(!$('.kkpdf-pane').is('[inert]'));
global.setTimeout = setTimer;
global.clearTimeout = clearTimer;
dom.window.close();
console.log('Studio editor interactions passed');
