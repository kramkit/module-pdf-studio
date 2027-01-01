'use strict';
const assert = require('assert');
let editor;
global.define = (_, factory) => { editor = factory(); };
require('../../view/adminhtml/web/js/canvas');
const geometry = editor.geometry;
assert.deepStrictEqual(geometry.paper({ paper: 'Letter', orientation: 'L' }), [279.4, 215.9]);
assert.deepStrictEqual(geometry.paper({ paper: 'custom', width: 140, height: 85, orientation: 'P' }), [85, 140]);
const layer = geometry.make('text', [80, 120], 0, '#28486c');
assert.strictEqual(layer.text, '{{type}} {{number}}');
assert.strictEqual(layer.width, 52);
assert.strictEqual(geometry.move(layer, 'move', [15.32, 4.12], true, [80, 120]).x, 28);
assert.strictEqual(geometry.move(layer, 'move', [0.32, 4.12], false, [80, 120]).y, 19.1);
assert.strictEqual(geometry.move(layer, 'resize', [0, -20], true, [80, 120]).height, 4);
assert.strictEqual(geometry.move(layer, 'resize', [60, 110], true, [80, 120]).width, 65);
assert.strictEqual(layer.x, 15);
assert.strictEqual(geometry.normalize({}, [80, 120]).width, 50);
assert.strictEqual(geometry.normalize({ locked: true }, [80, 120]).locked, undefined);
assert.strictEqual(geometry.normalize({ kind: 'constructor', color: 'url(file)' }, [80, 120]).kind, 'text');
assert.strictEqual(geometry.normalize({ color: 'url(file)' }, [80, 120]).color, '#24343D');
assert.strictEqual(geometry.shown({ visible: true, pages: 'last' }, 'first'), false);
assert.strictEqual(geometry.shown({ visible: true, pages: 'continuation' }, 'last'), true);
assert.strictEqual(geometry.shown({ visible: false, pages: 'all' }, 'first'), false);
assert.strictEqual(geometry.expand('Page {{page}} / {{pages}} · {{number}}', { number: '104' }, 'last'),
    'Page 3 / 3 · 104');
const sheet = {paper: 'A4', margin: 15, dispatch_preset: 'reference', dispatch_pages: 'first'};
const band = geometry.dispatchBand(sheet);
assert.strictEqual(band.height, 24);
assert(band.fits);
const mark = {x: 164, y: 242, width: 26, height: 26, pages: 'first', visible: true};
assert(band.overlaps(mark));
assert(!band.overlaps({...mark, pages: 'continuation'}));
assert(!band.overlaps({...mark, visible: false}));
assert(!band.overlaps({...mark, y: 210}));
assert.strictEqual(geometry.dispatchBand({...sheet, label_mode: true}), null);
['returns', 'addresses', 'shipping_gift'].forEach(dispatch_preset => {
    assert(!geometry.dispatchBand({...sheet, paper: 'custom', width: 110, height: 135, dispatch_preset}).fits);
});
assert.strictEqual(geometry.pixelWidth(25.4, 100), 96);
assert.strictEqual(geometry.pixelWidth(25.4, 150), 144);
const left = {...layer, x: 10, y: 20, width: 20, height: 10};
const right = {...layer, x: 50, y: 10, width: 15, height: 10};
let drag = geometry.drag([left, right], 'move', [33, -20], false, [80, 120]);
assert.deepStrictEqual(drag.layers.map(({x, y}) => [x, y]), [[25, 10], [65, 0]]);
drag = geometry.drag([left], 'move', [10.37, 3.4], true, [80, 120], {
    targets: [[40.5], [23.2]], tolerance: [1, 1],
});
assert.deepStrictEqual(drag.guides, [40.5, 23.2]);
assert.deepStrictEqual([drag.layers[0].x, drag.layers[0].y], [20.5, 23.2]);
drag = geometry.drag([right], 'resize', [14, -24], false, [80, 120], {
    targets: [[80], [13.5]], tolerance: [2, 2],
});
assert.deepStrictEqual(drag.guides, [80, null]);
assert.strictEqual(drag.layers[0].height, 4);
assert.deepStrictEqual(geometry.paste([left, right], [80, 120]).map(({x, y}) => [x, y]), [[14, 24], [54, 14]]);
assert.deepStrictEqual(geometry.paste([left, {...right, x: 78}], [80, 120]).map(({x, width}) => [x, width]),
    [[0, 20], [65, 15]]);
console.log('PDF Studio canvas geometry checks passed');
