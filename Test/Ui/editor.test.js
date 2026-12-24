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
dom.window.close();
console.log('Studio editor interactions passed');
