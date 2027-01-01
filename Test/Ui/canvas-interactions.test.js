'use strict';

const assert = require('node:assert/strict');
const {JSDOM} = require('jsdom');
const dom = new JSDOM('<main><div></div></main>', {url: 'https://studio.example.invalid/'});
global.window = dom.window;
global.document = dom.window.document;
const $ = require('jquery');
let mount;
global.define = (_, factory) => { mount = factory($, text => text); };
require('../../view/adminhtml/web/js/canvas');

const host = $('main > div');
const layer = (name, position, text) => ({
    ...mount.geometry.make('text', [210, 297], 0, '#24343D'), name, x: position, text,
});
const source = {
    name: 'Source', paper: 'A4', orientation: 'P', margin: 15,
    layers: [layer('First', 10, 'Žanět {{number}}'), layer('Second', 75, 'Éire')],
};
const dest = {
    name: 'Destination', paper: 'custom', width: 80, height: 100, orientation: 'P', margin: 10, layers: [],
};
let profile, session, changes = [];
const messages = [];

function show() {
    host.empty();
    mount({
        host, profile, canvasSession: session, sample: {number: 'Sample 104'},
        getProfile: () => profile,
        message: text => messages.push(text),
        change: mutate => {
            const next = {...profile};
            mutate(next);
            changes.push(profile);
            profile = next;
        },
    });
    const sheet = $('.kkpdf-canvas-sheet')[0];
    sheet.getBoundingClientRect = () => ({left: 20, top: 40, width: 420, height: 594});
}

function load(newProfile) {
    profile = newProfile;
    session = {};
    changes = [];
    show();
}

function action(name) {
    return $('button').filter(function () { return this.textContent === name; }).first();
}

function row(index) {
    return $('[data-focus="canvas-stack-' + index + '"]');
}

function block(index) {
    return $('[data-canvas-layer="' + index + '"]');
}

function key(target, value, modifiers = {}) {
    const event = new window.KeyboardEvent('keydown', {key: value, bubbles: true, cancelable: true, ...modifiers});
    target[0].dispatchEvent(event);
    return event.defaultPrevented;
}

function pointer(target, type, x, y, modifiers = {}) {
    const event = new window.MouseEvent(type, {bubbles: true, cancelable: true, clientX: x, clientY: y, ...modifiers});
    Object.defineProperty(event, 'pointerId', {value: 1});
    target[0].dispatchEvent(event);
}

load(source);
const zoom = $('select[aria-label="Canvas zoom"]').val('150').trigger('change');
assert.equal(changes.length, 0);
assert.equal(parseFloat($('.kkpdf-canvas-stage')[0].style.getPropertyValue('--canvas-paper-width')),
    mount.geometry.pixelWidth(210, 150));
assert.equal($('.kkpdf-canvas-ruler-unit').text(), 'mm');
assert.equal($('.kkpdf-canvas-ruler').length, 2);
zoom.val('fit').trigger('change');
assert.ok($('.kkpdf-canvas-stage').hasClass('is-fit'));
row(0).trigger('click');
row(1).trigger($.Event('click', {shiftKey: true}));
action('Group').trigger('click');
assert.match(row(0).text(), /Group 1/);
assert.equal(changes.length, 0);
assert.ok(block(0).hasClass('is-selected'));
assert.ok(block(1).hasClass('is-selected'));

pointer(block(0), 'pointerdown', 45, 74);
pointer(block(0), 'pointermove', 57, 78, {altKey: true});
pointer(block(0), 'pointerup', 57, 78, {altKey: true});
assert.deepEqual(profile.layers.map(({x, y}) => [x, y]), [[16, 17], [81, 17]]);
assert.equal(changes.length, 1);
assert.ok(profile.layers.every(item => !('group' in item) && !('locked' in item)));
action('Lock').trigger('click');
assert.ok(block(0).hasClass('is-locked'));
assert.ok(action('Remove').prop('disabled'));
key(block(0), 'ArrowRight');
assert.equal(changes.length, 1);
show();
assert.ok(block(1).hasClass('is-locked'));
profile = {...profile, name: 'Edited elsewhere'};
show();
assert.ok(block(1).hasClass('is-locked'));
assert.match(row(0).text(), /Group 1/);
profile = changes[0];
show();
assert.deepEqual(profile.layers.map(item => item.x), [10, 75]);
assert.ok(block(0).hasClass('is-locked'));
assert.ok(key(block(0), 'c', {ctrlKey: true}));
assert.match(messages.at(-1), /Copied 2/);

load(dest);
assert.ok(key($('.kkpdf-canvas-sheet'), 'v', {metaKey: true}));
assert.equal(changes.length, 1);
assert.equal(profile.layers.length, 2);
assert.equal(profile.layers[0].text, 'Žanět {{number}}');
assert.ok(profile.layers.every(item => item.x >= 0 && item.x + item.width <= 80));
assert.ok(!block(0).hasClass('is-locked'));
assert.match(row(0).text(), /Group 1/);
action('Ungroup').trigger('click');
row(0).trigger('click');

key(block(0), 'F2');
let inline = $('.kkpdf-canvas-inline-text');
assert.equal(inline.val(), 'Žanět {{number}}');
assert.ok(!key(inline, 'c', {ctrlKey: true}));
inline.val('Discarded edit');
key(inline, 'Escape');
assert.equal(profile.layers[0].text, 'Žanět {{number}}');
assert.equal(changes.length, 1);
block(0).trigger('dblclick');
inline = $('.kkpdf-canvas-inline-text');
inline.val('会社 {{number}}\nΔοκιμή');
assert.ok(key(inline, 'Enter', {ctrlKey: true}));
assert.equal(changes.length, 2);
assert.equal(profile.layers[0].text, '会社 {{number}}\nΔοκιμή');
assert.equal(block(0).find('.kkpdf-canvas-preview-text').text(), '会社 Sample 104\nΔοκιμή');

const original = profile.layers[0];
const left = 20 + original.x * 5.25;
const top = 40 + original.y * 5.94;
pointer(block(0), 'pointerdown', left, top);
pointer(block(0), 'pointermove', left + 10, top + 10);
assert.ok($('.kkpdf-canvas-snap-line').filter(function () { return !this.hidden; }).length > 0);
pointer(block(0), 'pointercancel', left + 10, top + 10);
assert.ok($('.kkpdf-canvas-snap-line').toArray().every(guide => guide.hidden));
assert.equal(profile.layers[0], original);

pointer(block(0), 'pointerdown', left, top);
pointer(block(0), 'pointerup', left + 21, top, {altKey: true});
assert.equal(profile.layers[0].x, original.x + 4);
assert.equal(changes.length, 3);

load({...dest, layers: Array.from({length: 23}, (_, index) => layer('Layer ' + index, 15, 'Example'))});
assert.ok(key($('.kkpdf-canvas-sheet'), 'v', {ctrlKey: true}));
assert.equal(profile.layers.length, 23);
assert.equal(changes.length, 0);
assert.match(messages.at(-1), /up to 24/);
dom.window.close();
console.log('PDF Studio canvas interactions passed');
