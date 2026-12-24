'use strict';
const assert = require('assert');
let stationery, columnStyle, model;
global.define = (_, factory) => { stationery = factory(); };
require('../../view/adminhtml/web/js/stationery');
global.define = (_, factory) => { columnStyle = factory(); };
require('../../view/adminhtml/web/js/column-style');
global.define = (_, factory) => { model = factory(stationery, columnStyle); };
require('../../view/adminhtml/web/js/model');
const builtin = model.builtin.map(kind => ({ kind, condition: 'always', heading: '', text: '' }));
const defaults = {
    order: { type: 'order', name: 'Order', columns: ['name', 'qty'], title: 'Order', sections: builtin },
    gift: { type: 'gift', name: 'Gift', columns: ['name'], title: 'Gift', sections: builtin },
};
const imported = model.importProfile(
    { type: 'gift', columns: ['qty'], name: 'Imported', unknown: 'ignored' },
    defaults
);
assert.deepStrictEqual(imported.columns, ['qty']);
assert.strictEqual(imported.title, 'Gift');
assert.strictEqual(imported.unknown, undefined);
assert.deepStrictEqual(defaults.gift.columns, ['name']);
assert.throws(() => model.importProfile({ type: 'order', columns: 'name' }, defaults));
assert.throws(() => model.importProfile({ type: 'missing' }, defaults));
assert.throws(() => model.importProfile([], defaults));
assert.strictEqual(model.changeType(defaults.order, defaults.gift, defaults.order).name, 'Gift');
assert.strictEqual(
    model.changeType({ ...defaults.order, name: 'Boutique' }, defaults.gift, defaults.order).name,
    'Boutique'
);
assert.throws(() => model.importProfile({ type: 'constructor' }, defaults));

const signature = { kind: 'signature', condition: 'has_delivery', heading: 'Approved by Zoë' };
const sectionImport = model.importProfile({ type: 'order', sections: [...builtin, signature] }, defaults);
assert.deepStrictEqual(sectionImport.sections[6], { ...signature, text: '' });
assert.deepStrictEqual(model.importProfile({ type: 'order' }, defaults).sections, builtin);
assert.throws(() => model.importProfile({ type: 'order', sections: [null] }, defaults));
assert.throws(() => model.importProfile({ type: 'order', sections: [{ ...signature, heading: ['Bad'] }] }, defaults));
assert.throws(() => model.importProfile({ type: 'order', sections: [{ ...signature, condition: 'constructor' }] }, defaults));

const session = model.history(sectionImport);
session.update(config => { config.name = 'Edited'; }, 'name');
session.update(config => { config.name = 'Edited title'; }, 'name');
session.endGroup();
session.update(config => { model.move(config.sections, 6, 1); });
assert.strictEqual(session.value().sections[1].kind, 'signature');
assert.strictEqual(session.undo().sections[6].kind, 'signature');
assert.strictEqual(session.undo().name, 'Order');
assert.strictEqual(session.canUndo(), false);
assert.strictEqual(session.redo().name, 'Edited title');
session.update(config => { config.title = 'Revised'; });
assert.strictEqual(session.canRedo(), false);
assert.strictEqual(sectionImport.name, 'Order');
assert.strictEqual(sectionImport.sections[6].kind, 'signature');

const reused = model.history(defaults.order);
reused.update(config => { model.insertBlock(config, sectionImport.sections[6], 1); });
assert.deepStrictEqual(reused.value().sections[1], sectionImport.sections[6]);
assert.notStrictEqual(reused.value().sections[1], sectionImport.sections[6]);
assert.strictEqual(reused.undo().sections.length, builtin.length);
assert.strictEqual(reused.redo().sections[1].heading, 'Approved by Zoë');
const atLimit = { sections: Array.from({ length: model.sectionLimit }, () => ({ ...signature })) };
assert.strictEqual(model.insertBlock(atLimit, signature, 0), false);
assert.strictEqual(model.insertBlock(reused.value(), builtin[0], 0), false);
const changedType = model.changeType(reused.value(), defaults.gift, defaults.order);
assert.strictEqual(changedType.sections.at(-1).heading, 'Approved by Zoë');
assert.notStrictEqual(changedType.sections.at(-1), reused.value().sections[1]);
assert.throws(() => model.changeType(atLimit, defaults.gift, defaults.order), /Section limit/);

const sample = { delivery: 'Berlin', tracking: '102', items: [{}, {}], has_tax: true, notes: 'Side door' };
const order = { type: 'order', show_delivery: 1, show_shipping: 1, show_notes: 1 };
assert.strictEqual(model.conditionMatches('has_delivery', sample, order), true);
assert.strictEqual(model.conditionMatches('no_delivery', sample, { ...order, show_delivery: 0 }), true);
assert.strictEqual(model.conditionMatches('has_tax', sample, { ...order, type: 'gift' }), false);
assert.strictEqual(model.conditionMatches('has_notes', sample, { ...order, type: 'catalog' }), false);
assert.strictEqual(model.conditionMatches('has_tracking', sample, { ...order, show_shipping: 0 }), false);
assert.strictEqual(model.conditionMatches('has_tracking', sample, { ...order, type: 'gift' }), false);
assert.strictEqual(model.conditionMatches('has_delivery', sample, { ...order, type: 'terms' }), false);
assert.strictEqual(model.conditionMatches('multi_item', sample, order), true);
assert.strictEqual(model.conditionMatches('single_item', sample, order), false);
assert.strictEqual(model.validTokens('Hello {{customer_name}}', false), true);
assert.strictEqual(model.validTokens('Invoice-{{customer_name}}', true), false);
assert.strictEqual(model.validTokens('{{missing}}', false), false);
assert.strictEqual(model.expandTokens('From {{customer_name}} · {{store}}',
    { customer_name: 'Zoë Müller', store: 'Studio North' }, 'gift'), 'From  · Studio North');
assert.strictEqual(model.expandTokens('{{customer_name}}', { customer_name: 'Zoë Müller' }, 'terms'), '');
assert.strictEqual(model.expandTokens('{{customer_name}}', { customer_name: 'Zoë Müller' }, 'order'), 'Zoë Müller');
assert.strictEqual(model.allowsDetails('gift'), false);
assert.strictEqual(model.allowsTotals('terms'), false);
assert.strictEqual(model.columnAllowed('gift', 'total'), false);
assert.strictEqual(model.columnAllowed('gift', 'name'), true);
assert.deepStrictEqual(model.geometry({ paper: 'Letter', orientation: 'L' }),
    { width: 279.4, height: 215.9, margin: 15, fontSize: 10 });
assert.deepStrictEqual(model.geometry({ paper: 'custom', width: 120, height: 105, orientation: 'P', margin: 8, size: 12 }),
    { width: 105, height: 120, margin: 8, fontSize: 12 });

const designDefaults = {
    order: { ...defaults.order, ...stationery.defaults },
    gift: { ...defaults.gift, ...stationery.defaults },
};
const classic = { ...designDefaults.order };
stationery.applyPreset(classic, 'classic');
assert.strictEqual(classic.header_layout, 'stacked');
assert.strictEqual(classic.stationery, 'frame');
assert.strictEqual(classic.footer_alignment, 'center');
assert.deepStrictEqual(classic.sections, builtin);
assert.strictEqual(designDefaults.order.stationery, 'none');
assert.strictEqual(model.changeType(classic, designDefaults.gift, designDefaults.order).footer_alignment, 'center');
assert.strictEqual(model.importProfile({ type: 'order', stationery: 'band' }, designDefaults).logo_width, 32);
assert.throws(() => model.importProfile({ type: 'order', stationery_accent: 'url(file:///example)' }, designDefaults));
assert.throws(() => model.importProfile({ type: 'order', logo_width: 5400 }, designDefaults));
assert.throws(() => model.importProfile({ type: 'order', footer_style: 'constructor' }, designDefaults));
const tiny = {
    ...classic, theme: 'grid', header_layout: 'theme', paper: 'custom', width: 80, height: 110, orientation: 'P',
    margin: 10, logo_width: 52, stationery_weight: 6, header_inset: 8,
};
const fitted = stationery.layout(tiny, model.geometry(tiny));
assert.strictEqual(fitted.available, 60);
assert.deepStrictEqual(fitted.padding, [11, 11, 11, 11]);
assert.strictEqual(fitted.logoWidth, 8);
assert.strictEqual(fitted.contrast, '#fff');
const undoPreset = model.history(designDefaults.order);
undoPreset.update(config => { stationery.applyPreset(config, 'modern'); });
assert.strictEqual(undoPreset.value().running_header, 'reference');
assert.strictEqual(undoPreset.undo().running_header, 'none');
assert.strictEqual(undoPreset.redo().footer_style, 'band');
stationery.applyPreset(classic, 'original');
assert.deepStrictEqual(classic, designDefaults.order);



const printColumns = {type: 'invoice', columns: ['sku', 'price_incl', 'price', 'total']};
assert.deepStrictEqual(model.printColumns({...printColumns, tax_display: 'both'}), ['sku', 'price', 'price_incl', 'total', 'total_incl']);
assert.deepStrictEqual(model.printColumns({...printColumns, tax_display: 'inclusive'}), ['sku', 'price_incl', 'total_incl']);
assert.deepStrictEqual(model.printColumns({...printColumns, tax_display: 'exclusive'}), ['sku', 'price', 'total']);
assert.deepStrictEqual(model.printColumns(printColumns), printColumns.columns);

const template = {brand: 'Shop', footer: 'Reference', layers: [{text: 'One'}], type: 'gift', background_pdf: 'A', store_id: 15, columns: ['sku']};
const target = {type: 'invoice', columns: ['name', 'total'], store_id: 7, background_pdf: 'B', layers: []};
model.reuseBrand(target, template, false, false);
assert.deepStrictEqual(target, {type: 'invoice', columns: ['name', 'total'], store_id: 7, background_pdf: 'B', layers: [], brand: 'Shop', footer: 'Reference'});
model.reuseBrand(target, template, true, true);
target.layers[0].text = 'Two';
assert.strictEqual(target.background_pdf, 'A');
assert.strictEqual(template.layers[0].text, 'One');
const position = {type: 'invoice', columns: ['sku', 'qty'], data_fields: [
    {source: 'item', code: 'weight', slot: 'column', before: 'qty'},
    {source: 'product', code: 'color', slot: 'column', before: 'qty'},
    {source: 'order', code: 'status', slot: 'details'},
    {source: 'item', code: 'qty_ordered', slot: 'column', before: 'name'},
]};
assert.deepStrictEqual(model.tableColumns(position),
    ['sku', 'field.item.weight', 'field.product.color', 'qty', 'field.item.qty_ordered']);
const styledProfile = {
    ...defaults.order, columns: ['name', 'price'], tax_display: 'both',
    data_fields: [{source: 'item', code: 'weight', slot: 'column'}], column_style: [],
};
const styledDefaults = {...defaults, order: styledProfile};
const customWidths = {
    name: {label: '  Pièce 千  ', width: '35'}, price: {width: 20},
    price_incl: {label: '0'}, 'field.item.weight': {width: 15},
};
const styled = model.importProfile({type: 'order', column_style: customWidths}, styledDefaults);
assert.deepStrictEqual(styled.column_style, {
    name: {label: 'Pièce 千', width: 35}, price: {label: '', width: 20},
    price_incl: {label: '0'}, 'field.item.weight': {label: '', width: 15},
});
assert.deepStrictEqual(model.importProfile({type: 'order', column_style: {}}, styledDefaults).column_style, []);
assert.deepStrictEqual(model.importProfile({type: 'order', column_style: []}, styledDefaults).column_style, []);
[
    null, [{width: 15}], {qty: {width: 15}}, {name: {width: '15%; color:red'}},
    {name: {label: 'line\nbreak'}}, {name: {width: 98}}, {name: {unknown: true}},
    {name: {width: 25}, price: {width: 25}, price_incl: {width: 25}, 'field.item.weight': {width: 24}},
].forEach(column_style => assert.throws(() => model.importProfile({type: 'order', column_style}, styledDefaults)));
assert.deepStrictEqual(model.columnStyle.validate({
    ...styled, column_style: {name: {width: 25}, price: {width: 25}, price_incl: {width: 25}, 'field.item.weight': {width: 25}},
}, model.tableColumns(styled)), {
    name: {label: '', width: 25}, price: {label: '', width: 25},
    price_incl: {label: '', width: 25}, 'field.item.weight': {label: '', width: 25},
});
assert.strictEqual(model.columnHeading(styled, 'price', {columns: {}}, phrase => phrase), 'Unit price excl. tax');
model.columnStyle.set(styled, 'name', {});
styled.tax_display = 'exclusive';
styled.data_fields = [];
model.columnStyle.prune(styled, model.tableColumns(styled));
assert.deepStrictEqual(styled.column_style, {price: {label: '', width: 20}});
model.columnStyle.set(styled, 'price', {});
assert.deepStrictEqual(styled.column_style, []);
const assets = {background_pdf: 'A'.repeat(690000), insert_pdf: 'B'.repeat(690000), data_fields: position.data_fields};
assert(model.equal(model.copy(assets), assets));
assert(!model.equal({...assets, insert_pdf: 'B'}, assets));
const book = model.history(assets);
book.update(next => { next.data_fields[0].before = 'sku'; });
assert(!model.equal(assets, book.value()));
book.undo();
assert(model.equal(assets, book.value()));

const centered = {type: 'order', column_style: {name: {align: 'center'}}};
assert.deepStrictEqual(model.importProfile(centered, styledDefaults).column_style, {name: {label: '', align: 'center'}});
assert.throws(() => model.importProfile({type: 'order', column_style: {name: {align: 'justify'}}}, styledDefaults));

console.log('PDF Studio model checks passed');
