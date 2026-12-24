const assert = require('node:assert/strict');

let recipes;
global.define = (_, factory) => { recipes = factory(null, value => value); };
require('../../view/adminhtml/web/js/recipes');
delete global.define;

const types = {
    order: 'Order confirmation', invoice: 'Invoice', shipment: 'Packing slip',
    creditmemo: 'Credit memo', proforma: 'Pro forma invoice', packing: 'Pre-shipment slip',
    pick: 'Picking list', gift: 'Gift receipt', return: 'Return form',
    terms: 'Terms and conditions', product: 'Product sheet', catalog: 'Product catalog',
};
const defaults = Object.fromEntries(Object.entries(types).map(([type, name]) => [type, {
    type, name, title: name, sections: [{kind: 'items'}], columns: ['name'],
}]));

const list = (query, catalog = types) => recipes.list(catalog, query).flatMap(group => group.recipes);
const original = list('');
assert.equal(recipes.presets.length, 11);
assert.equal(original.length, 23);
assert.equal(new Set(original.map(recipe => recipe.id)).size, original.length);
assert.equal(new Set(recipes.presets.map(recipe => recipe.art)).size, recipes.presets.length);
assert.deepEqual(list('recorded tÁx').map(recipe => recipe.id), ['tax-invoice']);
assert.deepEqual(list('shipment checklist').map(recipe => recipe.id), ['packing-checklist']);
assert.deepEqual(list('picking').map(recipe => recipe.id), ['standard-pick']);
assert.deepEqual(list('standard document types').map(recipe => recipe.type), Object.keys(types));
assert.deepEqual(list('missing content'), []);
assert.deepEqual(list('', {terms: types.terms}).map(recipe => recipe.id), ['standard-terms']);

for (const recipe of original) {
    const profile = recipes.profile(recipe.id, defaults);
    assert.equal(profile.type, recipe.type);
    assert.equal(profile.name, recipe.label);
    profile.sections[0].kind = 'changed';
    profile.columns.push('changed');
    assert.deepEqual(defaults[recipe.type].sections, [{kind: 'items'}]);
    assert.deepEqual(defaults[recipe.type].columns, ['name']);
    assert.equal(recipes.profile(recipe.id, defaults).columns.includes('changed'), false);
}
assert.equal(recipes.profile('product-brochure', defaults).brochure_mode, true);
assert.equal(recipes.profile('tax-invoice', defaults).tax_display, 'both');
assert.equal(recipes.profile('net-invoice', defaults).tax_display, 'exclusive');
assert.equal(recipes.profile('detachable-dispatch', defaults).dispatch_preset, 'shipping');
assert.equal(recipes.profile('sku-labels', defaults).label_mode, true);
assert.equal(recipes.profile('standard-invalid', defaults), null);
assert.equal(recipes.profile('standard-__proto__', defaults), null);
assert.deepEqual(recipes.profile('standard-order', defaults), defaults.order);

console.log('Recipe tests passed');
