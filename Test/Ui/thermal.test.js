'use strict';

const assert = require('node:assert/strict');
let stationery, columns, model, canvas;
global.define = (_, factory) => { stationery = factory(); };
require('../../view/adminhtml/web/js/stationery');
global.define = (_, factory) => { columns = factory(); };
require('../../view/adminhtml/web/js/column-style');
global.define = (_, factory) => { model = factory(stationery, columns); };
require('../../view/adminhtml/web/js/model');
global.define = (_, factory) => { canvas = factory(); };
require('../../view/adminhtml/web/js/canvas');

['receipt58', 'receipt80'].forEach(paper => {
    const profile = { paper, orientation: 'P', margin: 7, size: 10 };
    const width = model.receipts[paper].width;
    assert.deepEqual(canvas.geometry.paper(profile), [width, 200]);
    assert.deepEqual(model.geometry(profile), { width, height: 200, margin: 7, fontSize: 10 });
    const layer = canvas.geometry.normalize({ x: 75, width: 40 }, canvas.geometry.paper(profile));
    assert.equal(layer.x, width - 40);
});
