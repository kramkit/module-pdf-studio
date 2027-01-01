define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    var kinds = { text: 'Text', line: 'Line', box: 'Outline', fill: 'Fill', barcode: 'Code 128', qr: 'QR code' };
    var pages = { all: 'Every page', first: 'First page', continuation: 'Page 2 and later', last: 'Last page' };
    var sizes = { text: [52, 14], line: [48, 2], box: [42, 18], fill: [42, 16], barcode: [44, 13], qr: [23, 23] };
    var minimum = { text: [6, 4], line: [2, 1], box: [2, 2], fill: [2, 2], barcode: [25, 8], qr: [14, 14] };
    var formats = { A4: [210, 297], A5: [148, 210], Letter: [215.9, 279.4], Legal: [215.9, 355.6], receipt58: [58, 200], receipt80: [80, 200] };
    var lines = { horizontal: 'Horizontal', vertical: 'Vertical', down: 'Top left to bottom right', up: 'Bottom left to top right' };
    var defaults = {
        name: '', kind: 'text', x: 15, y: 15, width: 50, height: 14, pages: 'all', visible: true,
        color: '#24343D', stroke: 0.4, text: '', font_size: 11, bold: false, align: 'left', line_direction: 'horizontal',
    };
    var tokenPattern = /\{\{(number|order_number|date|store|currency|type|page|pages)\}\}/g;
    var limit = 24;
    var fields = Object.keys(defaults);
    var clipboards = new WeakMap();
    var snapshots = new WeakMap();
    var sessions = new WeakMap();

    function paper(profile) {
        var format = profile.paper === 'custom' ? [Number(profile.width) || 210, Number(profile.height) || 297]
            : formats[profile.paper] || formats.A4;
        var size = [Math.min.apply(null, format), Math.max.apply(null, format)];
        return profile.orientation === 'L' ? size.reverse() : size;
    }

    function dispatchBand(profile) {
        if (!profile.dispatch_preset || profile.dispatch_preset === 'off' || profile.label_mode) { return null; }
        var size = paper(profile), margin = Number(profile.margin);
        var height = profile.dispatch_preset === 'reference' ? 24 : 44;
        var top = size[1] - Math.max(4, margin - 5) - height;
        var paired = ['returns', 'addresses', 'shipping_gift'].indexOf(profile.dispatch_preset) >= 0 ||
            (profile.dispatch_preset === 'shipping' && !!String(profile.dispatch_return_address || '').trim());
        return {
            x: margin, y: top, width: size[0] - 2 * margin, height: height,
            fits: size[0] - 2 * margin >= (paired ? 100 : 60) && size[1] - 2 * margin - 6 - height >= 60,
            overlaps: function (layer) {
                if (!layer.visible || (profile.dispatch_pages === 'first' && layer.pages === 'continuation')) {
                    return false;
                }
                var x = Math.min(layer.x, Math.max(0, size[0] - layer.width));
                var y = Math.min(layer.y, Math.max(0, size[1] - layer.height));
                return x < size[0] - margin && x + layer.width > margin && y < top + height && y + layer.height > top;
            },
        };
    }

    function step(value) {
        return Math.round(value * 10) / 10;
    }

    function clip(value, low, high) {
        return step(Math.min(high, Math.max(low, Number(value) || 0)));
    }

    function fit(layer, size, mode) {
        var bounds = minimum[layer.kind] || minimum.text;
        if (mode === 'resize') {
            layer.width = clip(layer.width, bounds[0], size[0] - layer.x);
            layer.height = clip(layer.height, bounds[1], size[1] - layer.y);
        } else {
            layer.width = clip(layer.width, bounds[0], size[0]);
            layer.height = clip(layer.height, bounds[1], size[1]);
            layer.x = clip(layer.x, 0, size[0] - layer.width);
            layer.y = clip(layer.y, 0, size[1] - layer.height);
        }
        return layer;
    }

    function make(kind, size, offset, accent) {
        var dimension = sizes[kind];
        return fit({
            kind: kind, name: '', x: 15 + offset, y: 15 + offset, width: dimension[0], height: dimension[1],
            pages: 'all', visible: true, color: /^#[\da-f]{6}$/i.test(accent) ? accent : '#24343D',
            stroke: 0.4, bold: false, align: 'left', font_size: 11, line_direction: 'horizontal',
            text: kind === 'text' ? '{{type}} {{number}}' : /^(barcode|qr)$/.test(kind) ? '{{number}}' : '',
        }, size);
    }

    function normalize(layer, size) {
        var result = Object.assign({}, defaults);
        fields.forEach(function (field) {
            var value = layer[field];
            if (typeof defaults[field] === 'number') {
                value = Number(value);
                if (Number.isFinite(value)) {
                    result[field] = value;
                }
            } else if (typeof value === typeof defaults[field]) {
                result[field] = value;
            }
        });
        if (!Object.prototype.hasOwnProperty.call(kinds, result.kind)) {
            result.kind = defaults.kind;
        }
        if (!Object.prototype.hasOwnProperty.call(pages, result.pages)) {
            result.pages = defaults.pages;
        }
        if (!/^#[\da-f]{6}$/i.test(result.color)) {
            result.color = defaults.color;
        }
        return fit(result, size);
    }

    function shown(layer, view) {
        return layer.visible && (layer.pages === 'all' || layer.pages === view ||
            (view === 'last' && layer.pages === 'continuation'));
    }

    function expand(value, sample, view) {
        var values = Object.assign({}, sample, { page: { first: 1, continuation: 2, last: 3 }[view], pages: 3 });
        return String(value || '').replace(tokenPattern, function (_, key) {
            return values[key] == null ? '' : values[key];
        });
    }

    function changedGeometry(start, mode, delta, snap, size) {
        var layer = Object.assign({}, start);
        var round = snap ? Math.round : step;
        if (mode === 'resize') {
            layer.width = round(layer.width + delta[0]);
            layer.height = round(layer.height + delta[1]);
        } else {
            layer.x = round(layer.x + delta[0]);
            layer.y = round(layer.y + delta[1]);
        }
        return fit(layer, size, mode);
    }

    function layerBounds(layers) {
        return ['x', 'y'].map(function (axis, index) {
            var extent = index === 0 ? 'width' : 'height';
            return [
                Math.min.apply(null, layers.map(function (layer) { return layer[axis]; })),
                Math.max.apply(null, layers.map(function (layer) { return layer[axis] + layer[extent]; })),
            ];
        });
    }

    function translateLayers(layers, delta, grid, size) {
        var shift = layerBounds(layers).map(function (range, axis) {
            var desired = grid ? Math.round(range[0] + delta[axis]) - range[0] : delta[axis];
            return clip(desired, -range[0], size[axis] - range[1]);
        });
        return layers.map(function (layer) {
            return Object.assign({}, layer, { x: step(layer.x + shift[0]), y: step(layer.y + shift[1]) });
        });
    }

    function anchors(range) {
        return [range[0], (range[0] + range[1]) / 2, range[1]];
    }

    function closestAlignment(points, targets, tolerance) {
        var match = { delta: 0, target: null };
        var distance = tolerance;
        points.forEach(function (point) {
            targets.forEach(function (target) {
                var delta = target - point;
                if (Math.abs(delta) <= tolerance && (match.target === null || Math.abs(delta) < distance)) {
                    distance = Math.abs(delta);
                    match = { delta: delta, target: target };
                }
            });
        });
        return match;
    }

    function dragGeometry(layers, mode, delta, grid, size, alignment) {
        function apply(source, shift, snap) {
            return mode === 'resize' ? [changedGeometry(source[0], mode, shift, snap, size)]
                : translateLayers(source, shift, snap, size);
        }
        function points(range) {
            return mode === 'resize' ? [range[1]] : anchors(range);
        }
        var result = apply(layers, delta, grid);
        var guides = [null, null];
        if (alignment) {
            var matches = layerBounds(result).map(function (range, axis) {
                return closestAlignment(points(range), alignment.targets[axis], alignment.tolerance[axis]);
            });
            result = apply(result, matches.map(function (match) { return match.delta; }), false);
            guides = layerBounds(result).map(function (range, axis) {
                var target = matches[axis].target;
                return target !== null && points(range).some(function (point) { return Math.abs(point - target) < 0.06; })
                    ? target : null;
            });
        }
        return { layers: result, guides: guides };
    }

    function pasteLayers(source, size) {
        var bounds = layerBounds(source);
        var origin = bounds.map(function (range, axis) {
            return clip(range[0] + 4, 0, Math.max(0, size[axis] - (range[1] - range[0])));
        });
        return source.map(function (layer) {
            return normalize(Object.assign({}, layer, {
                x: origin[0] + (layer.x - bounds[0][0]), y: origin[1] + (layer.y - bounds[1][0]),
            }), size);
        });
    }

    function sameLayers(left, right) {
        return left.length === right.length && left.every(function (layer, index) {
            return fields.every(function (field) { return layer[field] === right[index][field]; });
        });
    }

    function pixelWidth(width, zoom) {
        return (width / 25.4) * 96 * (zoom / 100);
    }

    function el(tag, name, value) {
        return $('<' + tag + '>').addClass(name || '').text(value == null ? '' : value);
    }

    function mount(options) {
        var host = options.host;
        var clipboard = options.canvasClipboard || host[0];
        var profile = options.profile;
        var sample = options.sample || {};
        var size = paper(profile);
        var band = dispatchBand(profile);
        var layers = (profile.layers || []).map(function (layer) { return normalize(layer, size); });
        var session = options.canvasSession;
        var previous = sessions.get(session);
        var snapshot = snapshots.get(profile);
        if (!snapshot && previous && sameLayers(profile.layers || [], previous.profile.layers || [])) {
            snapshot = previous.snapshot;
        }
        var layerState = snapshot ? snapshot.layerState.slice() : layers.map(function () { return {}; });
        var selected = snapshot ? snapshot.selected : layers.length - 1;
        var selection = snapshot ? snapshot.selection.slice() : selected < 0 ? [] : [selected];
        var view = previous ? previous.view : selected >= 0 && layers[selected].pages !== 'all' ? layers[selected].pages : 'first';
        var zoom = previous ? previous.zoom : 'fit';
        var nextGroup = previous ? previous.nextGroup : snapshot ? snapshot.nextGroup : 1;
        var toggles = previous ? previous.toggles : { grid: true, alignment: true, guides: true };
        var drag, inlineEdit, editSequence = 0;
        var root = el('div', 'kkpdf-canvas').appendTo(host);
        var toolbar = el('div', 'kkpdf-canvas-toolbar').appendTo(root);
        var layout = el('div', 'kkpdf-canvas-layout').appendTo(root);
        var board = el('div', 'kkpdf-canvas-board').appendTo(layout);
        var sidebar = el('aside', 'kkpdf-canvas-sidebar').appendTo(layout);
        var repair = el('div', 'kkpdf-canvas-repair').attr('role', 'status').appendTo(sidebar);
        var stack = el('section', 'kkpdf-canvas-card').appendTo(sidebar);
        var inspector = el('section', 'kkpdf-canvas-card').appendTo(sidebar);
        var summary = el('p', 'kkpdf-canvas-hint').attr({ role: 'status', 'aria-live': 'polite' }).appendTo(root);
        var sheet, list, buttons, stage, guideLines;

        function button(host, label, action, css) {
            return el('button', css, $t(label)).attr('type', 'button').appendTo(host).on('click', action);
        }

        function current() {
            return layers[selected];
        }

        function remember() {
            var state = { layerState: layerState.slice(), selected: selected, selection: selection.slice(), nextGroup: nextGroup };
            snapshots.set(profile, state);
            if (session) {
                sessions.set(session, { profile: profile, snapshot: state, zoom: zoom, view: view, nextGroup: nextGroup, toggles: toggles });
            }
        }

        function commit(layersNext, group, state) {
            if (sameLayers(layersNext, layers)) {
                return false;
            }
            options.change(function (next) {
                next.layers = layersNext.map(function (layer) { return Object.assign({}, layer); });
            }, false, group || '');
            if (options.getProfile) {
                var latest = options.getProfile();
                if (latest === profile) {
                    return false;
                }
                profile = latest;
            }
            layers = layersNext;
            layerState = state || layerState;
            return true;
        }

        function replace(layer, group) {
            var next = layers.slice();
            next[selected] = layer;
            if (commit(next, group)) {
                remember();
                return true;
            }
            return false;
        }

        function label(layer) {
            return layer.name.trim() || $t(kinds[layer.kind]);
        }

        function add(kind, variable) {
            if (layers.length >= limit) {
                options.message($t('Use up to 24 canvas layers.'), true);
                return;
            }
            var offset = (layers.length % 6) * 4;
            var layer = make(kind, size, offset, profile.stationery_accent || profile.accent);
            if (variable) {
                layer.text = '{{number}}';
            }
            if (commit(layers.concat(layer), '', layerState.concat({}))) {
                select(layers.length - 1, true);
            }
        }

        function choose(index, extend) {
            var group = layerState[index] && layerState[index].group;
            var members = group ? layers.map(function (_, entry) { return entry; }).filter(function (entry) {
                return layerState[entry].group === group;
            }) : [index];
            var included = selection.indexOf(index) !== -1;
            selection = extend ? selection.filter(function (entry) { return members.indexOf(entry) === -1; }) : [];
            if (!extend || !included) {
                selection = selection.concat(members).sort(function (left, right) { return left - right; });
            }
            selected = selection.indexOf(index) !== -1 ? index : selection.length ? selection[selection.length - 1] : -1;
        }

        function select(index, restoreFocus, extend) {
            choose(index, extend);
            var layer = current();
            if (layer && !shown(layer, view) && layer.pages !== 'all') {
                view = layer.pages;
            }
            render();
            if (restoreFocus) {
                focusLayer();
            } else {
                list.find('[data-focus="canvas-stack-' + index + '"]').trigger('focus');
            }
        }

        function focusLayer() {
            var target = layerNode(selected);
            (target.length ? target : sheet).trigger('focus');
        }

        function layerNode(index) {
            return sheet.find('[data-canvas-layer="' + index + '"]');
        }

        function canEdit(indices) {
            return indices.length > 0 && indices.every(function (index) { return !layerState[index].locked; });
        }

        function bring(direction, event) {
            var to = selected + direction;
            if (selection.length !== 1 || !canEdit(selection) || to < 0 || to >= layers.length) {
                return;
            }
            var next = layers.slice();
            var state = layerState.slice();
            next.splice(to, 0, next.splice(selected, 1)[0]);
            state.splice(to, 0, state.splice(selected, 1)[0]);
            if (commit(next, '', state)) {
                choose(to);
                render();
            }
            if (event) {
                var control = buttons[direction === 1 ? 'front' : 'back'];
                if (control.prop('disabled')) {
                    list.find('[data-focus="canvas-stack-' + selected + '"]').trigger('focus');
                }
            }
        }

        function erase() {
            if (!canEdit(selection)) {
                return;
            }
            function retained(_, index) {
                return selection.indexOf(index) === -1;
            }
            if (commit(layers.filter(retained), '', layerState.filter(retained))) {
                selection = [];
                selected = -1;
                render();
                focusLayer();
            }
        }

        function copySelection() {
            if (!selection.length) {
                return null;
            }
            return selection.map(function (index) {
                return { layer: Object.assign({}, layers[index]), group: layerState[index].group || null };
            });
        }

        function copy() {
            var content = copySelection();
            if (content) {
                clipboards.set(clipboard, content);
                renderActions();
                options.message($t('Copied %1 canvas layer(s).').replace('%1', content.length));
            }
        }

        function insert(content, at) {
            if (!content || !content.length) {
                return;
            }
            if (layers.length + content.length > limit) {
                options.message($t('Use up to 24 canvas layers.'), true);
                return;
            }
            var copies = pasteLayers(content.map(function (item) { return item.layer; }), size);
            var groups = new Map();
            var state = content.map(function (item) {
                if (item.group && !groups.has(item.group)) {
                    groups.set(item.group, { number: nextGroup++ });
                }
                return { group: groups.get(item.group) };
            });
            var next = layers.slice(0, at).concat(copies, layers.slice(at));
            if (commit(next, '', layerState.slice(0, at).concat(state, layerState.slice(at)))) {
                selection = copies.map(function (_, index) { return at + index; });
                selected = selection[selection.length - 1];
                if (!shown(current(), view) && current().pages !== 'all') {
                    view = current().pages;
                }
                render();
                focusLayer();
            }
        }

        function groupSelection() {
            var group = { number: nextGroup++ };
            selection.forEach(function (index) { layerState[index].group = group; });
            render();
        }

        function ungroupSelection() {
            selection.forEach(function (index) { delete layerState[index].group; });
            render();
        }

        function setLocked(value) {
            selection.forEach(function (index) { layerState[index].locked = value; });
            render();
        }

        function position(node, layer) {
            node.toggleClass('kkpdf-canvas-overlap', !!band && band.overlaps(layer));
            var direction = layer.line_direction;
            var diagonal = direction === 'up' || direction === 'down';
            var angle = diagonal ? Math.atan2(layer.height, layer.width) * (direction === 'up' ? -1 : 1)
                : direction === 'vertical' ? Math.PI / 2 : 0;
            var lineSize = diagonal ? Math.hypot(layer.width, layer.height)
                : direction === 'vertical' ? layer.height : layer.width;
            node.css({
                left: layer.x / size[0] * 100 + '%', top: layer.y / size[1] * 100 + '%',
                width: layer.width / size[0] * 100 + '%', height: layer.height / size[1] * 100 + '%',
                '--canvas-ink': layer.color,
                '--canvas-stroke': Math.min(layer.stroke, layer.width, layer.height) / size[0] * 100 + 'cqw',
                '--canvas-type': layer.font_size * 0.352778 / size[0] * 100 + 'cqw',
                '--canvas-code-size': Math.min(layer.width, layer.height) / size[0] * 100 + 'cqw',
                '--canvas-line-size': lineSize / size[0] * 100 + 'cqw',
                '--canvas-line-angle': angle + 'rad',
            });
        }

        function hints(layer) {
            summary.text(selection.length > 1 ? $t('%1 layers selected').replace('%1', selection.length) : layer
                ? $t('%1 · X %2 mm · Y %3 mm · %4 × %5 mm').replace('%1', label(layer)).replace('%2', layer.x)
                    .replace('%3', layer.y).replace('%4', layer.width).replace('%5', layer.height) : '');
        }

        function finishInline(apply, restoreFocus) {
            if (!inlineEdit) {
                return;
            }
            var edit = inlineEdit;
            inlineEdit = null;
            var node = layerNode(edit.index);
            if (apply && selected === edit.index && !layerState[edit.index].locked) {
                var value = edit.input.val();
                if (replace(Object.assign({}, current(), { text: value }))) {
                    node.find('.kkpdf-canvas-preview-text').text(expand(value, sample, view));
                    inspector.find('#kkpdf-canvas-field-text').val(value).triggerHandler('canvas:check-text');
                }
            }
            edit.input.remove();
            node.removeClass('is-editing');
            if (restoreFocus) {
                focusLayer();
            }
        }

        function startInline(index) {
            if (drag || inlineEdit || layers[index].kind !== 'text' || layerState[index].locked) {
                return;
            }
            if (selection.indexOf(index) === -1) {
                select(index, true);
            } else if (selected !== index) {
                selected = index;
                refreshSelection();
            }
            var layer = current();
            var input = $('<textarea>', { maxlength: 400, rows: 2, spellcheck: false })
                .addClass('kkpdf-canvas-inline-text').prop('defaultValue', layer.text)
                .attr({
                    dir: profile.direction === 'rtl' ? 'rtl' : 'ltr',
                    'aria-label': $t('Text and placeholders'), 'aria-describedby': 'kkpdf-canvas-inline-help',
                }).css({ textAlign: layer.align, fontWeight: layer.bold ? 700 : 400 }).appendTo(sheet);
            position(input, layer);
            var rect = sheet[0].getBoundingClientRect();
            if (rect.width && rect.height) {
                var width = Math.min(100, Math.max(layer.width / size[0] * 100, 90 / rect.width * 100));
                var height = Math.min(100, Math.max(layer.height / size[1] * 100, 44 / rect.height * 100));
                input.css({
                    left: Math.min(layer.x / size[0] * 100, 100 - width) + '%',
                    top: Math.min(layer.y / size[1] * 100, 100 - height) + '%',
                    width: width + '%', height: height + '%',
                });
            }
            layerNode(index).addClass('is-editing');
            inlineEdit = { input: input, index: index };
            input.on('blur', function () { finishInline(true, false); }).on('keydown', function (event) {
                if (event.originalEvent && event.originalEvent.isComposing) {
                    return;
                }
                var modifier = event.metaKey || event.ctrlKey;
                var key = String(event.key || '').toLowerCase();
                if (key === 'escape' || (modifier && key === 'enter')) {
                    event.preventDefault();
                    finishInline(key === 'enter', true);
                } else if (modifier && (key === 'z' || key === 'y')) {
                    event.stopPropagation();
                } else if (modifier && key === 's') {
                    finishInline(true, true);
                }
            }).trigger('focus');
            input[0].setSelectionRange(layer.text.length, layer.text.length);
        }

        function updateLayers(indices, replacements, group) {
            var next = layers.slice();
            indices.forEach(function (index, offset) { next[index] = replacements[offset]; });
            return commit(next, group);
        }

        function key(event, index) {
            if (drag || event.metaKey || event.ctrlKey || (event.originalEvent && event.originalEvent.isComposing)) {
                return;
            }
            var offsets = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] };
            if (event.key === 'F2') {
                event.preventDefault();
                startInline(index);
                return;
            }
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                select(index, true, event.shiftKey);
                return;
            }
            if (event.key === 'Delete' || event.key === 'Backspace') {
                event.preventDefault();
                if (selection.indexOf(index) === -1) {
                    choose(index);
                }
                erase();
            } else if (offsets[event.key]) {
                event.preventDefault();
                if (selection.indexOf(index) === -1) {
                    choose(index);
                }
                if (!canEdit(selection) || (event.altKey && selection.length !== 1)) {
                    refreshSelection();
                    return;
                }
                var rate = event.shiftKey ? 5 : 1;
                var delta = offsets[event.key].map(function (value) { return value * rate; });
                var geometry = dragGeometry(selection.map(function (entry) { return layers[entry]; }),
                    event.altKey ? 'resize' : 'move', delta, false, size);
                updateLayers(selection, geometry.layers, 'canvas-key-' + selection.join('-'));
                render();
                focusLayer();
            }
        }

        function alignmentTargets() {
            var other = layers.filter(function (layer, index) {
                return selection.indexOf(index) === -1 && shown(layer, view);
            });
            return size.map(function (extent, axis) {
                var margin = Number(profile.margin) || 15;
                var targets = [0, margin, extent / 2, extent - margin, extent];
                other.forEach(function (layer) {
                    var start = axis === 0 ? layer.x : layer.y;
                    var end = start + (axis === 0 ? layer.width : layer.height);
                    targets.push.apply(targets, anchors([start, end]));
                });
                return targets;
            });
        }

        function showAlignment(positions) {
            guideLines.forEach(function (guide, axis) {
                var value = positions[axis];
                guide.prop('hidden', value === null);
                if (value !== null) {
                    guide.css(axis === 0 ? 'left' : 'top', value / size[axis] * 100 + '%');
                }
            });
        }

        function pointerDown(event, index, node) {
            var pointer = event.originalEvent;
            if (!pointer || pointer.button !== 0 || drag) {
                return;
            }
            event.preventDefault();
            node.trigger('focus');
            if (pointer.shiftKey) {
                choose(index, true);
                refreshSelection();
                return;
            }
            var included = selection.indexOf(index) !== -1;
            if (!included) {
                choose(index);
            } else {
                selected = index;
            }
            refreshSelection();
            if (!canEdit(selection)) {
                return;
            }
            var rect = sheet[0].getBoundingClientRect();
            if (!rect.width || !rect.height) {
                return;
            }
            var capture = node[0];
            drag = {
                id: pointer.pointerId, index: index, initial: selection.map(function (entry) { return layers[entry]; }),
                x: pointer.clientX - rect.left, y: pointer.clientY - rect.top,
                scale: [size[0] / rect.width, size[1] / rect.height], targets: alignmentTargets(),
                mode: $(event.target).hasClass('kkpdf-canvas-grip') ? 'resize' : 'move',
            };
            if (capture.setPointerCapture) {
                capture.setPointerCapture(pointer.pointerId);
            }
        }

        function pointerMove(event) {
            var pointer = event.originalEvent;
            if (!drag || pointer.pointerId !== drag.id) {
                return;
            }
            var rect = sheet[0].getBoundingClientRect();
            var distance = [pointer.clientX - rect.left - drag.x, pointer.clientY - rect.top - drag.y];
            if (!drag.next && Math.max(Math.abs(distance[0]), Math.abs(distance[1])) < 3) {
                return;
            }
            var delta = distance.map(function (value, axis) { return value * drag.scale[axis]; });
            var alignment = align.prop('checked') && !pointer.altKey ? {
                targets: drag.targets, tolerance: drag.scale.map(function (scale) { return 6 * scale; }),
            } : null;
            var geometry = dragGeometry(drag.initial, drag.mode, delta, snap.prop('checked') && !pointer.altKey, size, alignment);
            drag.next = geometry.layers;
            drag.next.forEach(function (layer, index) { position(layerNode(selection[index]), layer); });
            showAlignment(geometry.guides);
            hints(drag.next[selection.indexOf(selected)]);
        }

        function pointerDone(event) {
            if (!drag || event.originalEvent.pointerId !== drag.id) {
                return;
            }
            if (event.type === 'pointerup') {
                pointerMove(event);
            }
            var finished = drag;
            drag = null;
            showAlignment([null, null]);
            if (finished.next) {
                if (event.type === 'pointerup') {
                    updateLayers(selection, finished.next);
                }
                render();
                focusLayer();
            } else if (event.type === 'pointerup' && finished.mode === 'move' && selection.length > 1) {
                choose(finished.index);
                refreshSelection();
            }
        }

        function draw() {
            sheet.find('.kkpdf-canvas-block').remove();
            layers.forEach(function (layer, index) {
                var inactive = !shown(layer, view);
                if (inactive && selection.indexOf(index) === -1) {
                    return;
                }
                var block = el('button', 'kkpdf-canvas-block kkpdf-canvas-' + layer.kind)
                    .attr({ type: 'button', 'data-canvas-layer': index, 'aria-label': label(layer),
                        'data-focus': 'canvas-layer-' + index }).appendTo(sheet);
                block.toggleClass('is-ghost', inactive);
                var preview = layer.kind === 'text' ? expand(layer.text, sample, view) : '';
                if (layer.kind === 'barcode' || layer.kind === 'qr') {
                    var code = el('span', 'kkpdf-canvas-code-mark').attr('aria-hidden', 'true');
                    var value = expand(layer.text, sample, view);
                    if (value) {
                        block.append(code);
                    }
                    preview = $t(kinds[layer.kind]);
                }
                var content = el('span', 'kkpdf-canvas-preview-text', preview).appendTo(block);
                content.attr('dir', profile.direction === 'rtl' ? 'rtl' : 'ltr')
                    .css({ textAlign: layer.align, fontWeight: layer.bold ? 700 : 400 });
                block.append(el('span', 'kkpdf-canvas-grip').attr('aria-hidden', 'true'))
                    .on('keydown', function (event) { key(event, index); })
                    .on('click', function (event) {
                        if (!event.originalEvent || event.originalEvent.detail === 0) {
                            select(index, true, event.shiftKey);
                        }
                    })
                    .on('dblclick', function () { startInline(index); })
                    .on('pointerdown', function (event) { pointerDown(event, index, block); });
                position(block, layer);
            });
            paintSelection();
        }

        function paintSelection() {
            sheet.find('.kkpdf-canvas-block').each(function () {
                var block = $(this);
                var index = Number(this.dataset.canvasLayer);
                var included = selection.indexOf(index) !== -1;
                if (!included && block.hasClass('is-ghost')) {
                    block.remove();
                    return;
                }
                block.toggleClass('is-selected', included).toggleClass('is-locked', !!layerState[index].locked)
                    .toggleClass('has-resize', included && selection.length === 1 && !layerState[index].locked)
                    .attr('aria-pressed', String(included));
            });
            hints(current());
        }

        function dropdown(values, currentValue) {
            var input = $('<select>');
            Object.keys(values).forEach(function (value) {
                input.append($('<option>').val(value).text($t(values[value])));
            });
            return input.val(currentValue);
        }

        function editField(form, caption, field, input, read, rerender) {
            var id = 'kkpdf-canvas-field-' + field;
            var wrap = el('div', 'kkpdf-canvas-field').appendTo(form);
            wrap.append(el('label', '', $t(caption)).attr('for', id));
            var event = input.is('select, [type=checkbox]') ? 'change' : 'input';
            var editId;
            input.attr({ id: id, 'data-focus': id }).appendTo(wrap).on('focus', function () {
                editId = ++editSequence;
            }).on(event, function () {
                var value = read ? read(input) : input.val();
                if (value === undefined) {
                    return;
                }
                var next = Object.assign({}, current());
                next[field] = value;
                if (field === 'pages' && value !== 'all' && !shown(next, view)) {
                    view = value;
                }
                var group = event === 'input' ? 'canvas-field-' + selected + '-' + field + '-' + editId : '';
                replace(fit(next, size), group);
                draw();
                renderList();
                if (rerender) {
                    previewSelect.val(view);
                }
            }).on('change', function () {
                if (input.is('[type=number]')) {
                    input.val(current()[field]);
                    form.find('[data-number="true"]').each(function () {
                        $(this).val(current()[this.name]);
                    });
                }
            }).on('blur', options.endGroup || function () {});
            return wrap;
        }

        function renderInspector() {
            inspector.empty().append(el('h3', '', $t('Layer details')));
            var layer = current();
            if (!layer) {
                inspector.append(el('p', 'kkpdf-canvas-hint', $t('Add an element or select a layer on the page.')));
                return;
            }
            if (selection.length > 1) {
                inspector.append(el('p', 'kkpdf-canvas-hint', $t('%1 layers selected. Select one layer to edit its properties.')
                    .replace('%1', selection.length)));
                return;
            }
            var form = el('div', 'kkpdf-canvas-fields').appendTo(inspector);
            editField(form, 'Layer name', 'name', $('<input>', { type: 'text', maxlength: 60 }).val(layer.name));
            editField(form, 'Print on', 'pages', dropdown(pages, layer.pages), null, true);
            editField(form, 'Show layer', 'visible', $('<input>', { type: 'checkbox' }).prop('checked', layer.visible),
                function (input) { return input.prop('checked'); });

            function number(field, caption, min, max) {
                var input = $('<input>', { type: 'number', min: min, max: max, step: 0.1, name: field, 'data-number': 'true' })
                    .val(layer[field]);
                editField(form, caption, field, input, function (control) {
                    var value = control[0].valueAsNumber;
                    return Number.isFinite(value) ? clip(value, min, max) : undefined;
                });
            }

            number('x', 'Left (mm)', 0, size[0]);
            number('y', 'Top (mm)', 0, size[1]);
            number('width', 'Width (mm)', minimum[layer.kind][0], size[0]);
            number('height', 'Height (mm)', minimum[layer.kind][1], size[1]);
            var text = layer.kind === 'text', code = layer.kind === 'barcode' || layer.kind === 'qr';
            if (!code) {
                editField(form, 'Color', 'color', $('<input>', { type: 'color' }).val(layer.color));
            }
            if (layer.kind === 'line' || layer.kind === 'box') {
                number('stroke', 'Stroke (mm)', 0.1, 4);
            }
            if (layer.kind === 'line') {
                editField(form, 'Line direction', 'line_direction', dropdown(lines, layer.line_direction || 'horizontal'));
            }
            if (text) {
                number('font_size', 'Text size (pt)', 6, 48);
                editField(form, 'Alignment', 'align', dropdown({ left: 'Left', center: 'Center', right: 'Right' }, layer.align));
                editField(form, 'Bold', 'bold', $('<input>', { type: 'checkbox' }).prop('checked', layer.bold),
                    function (input) { return input.prop('checked'); });
            }
            if (text || code) {
                editField(form, text ? 'Text and placeholders' : 'Data to encode', 'text',
                    $('<textarea>', { rows: text ? 3 : 2, maxlength: 400 }).val(layer.text)).addClass('is-wide');
                var tokens = el('div', 'kkpdf-canvas-tokens is-wide').attr('aria-label', $t('Insert a placeholder')).appendTo(form);
                var tokenField = $('#kkpdf-canvas-field-text', form);
                var tokenStatus = el('p', 'kkpdf-canvas-hint kkpdf-canvas-warning is-wide').attr('role', 'status');
                form.append(tokenStatus);
                function checkText() {
                    var plain = tokenField.val().replace(tokenPattern, '');
                    var invalid = /\{\{|\}\}/.test(plain);
                    var payload = expand(tokenField.val(), sample, view);
                    var invalidBarcode = layer.kind === 'barcode' && !/^[\x20-\x7e]{1,64}$/.test(payload);
                    var invalidQr = layer.kind === 'qr' && (!payload || new TextEncoder().encode(payload).length > 160);
                    tokenStatus.text(invalid ? $t('Check the placeholder names.')
                        : invalidBarcode || invalidQr ? $t('The current sample has no printable code.') : '');
                }
                tokenField.on('input canvas:check-text', checkText);
                checkText();
                ['number', 'order_number', 'date', 'store', 'currency', 'type', 'page', 'pages'].forEach(function (name) {
                    button(tokens, '{{' + name + '}}', function () {
                        var input = tokenField[0];
                        var token = '{{' + name + '}}';
                        if (input.value.length - (input.selectionEnd - input.selectionStart) + token.length <= 400) {
                            input.setRangeText(token, input.selectionStart, input.selectionEnd, 'end');
                            tokenField.trigger('input').trigger('focus');
                        }
                    });
                });
                if (code) {
                    form.append(el('p', 'kkpdf-canvas-hint is-wide', layer.kind === 'barcode'
                        ? $t('Code 128 prints up to 64 standard ASCII characters. Verify scanning from the PDF.')
                        : $t('QR encodes up to 160 UTF-8 bytes. Verify scanning from the PDF.')));
                }
            }
            if (layerState[selected].locked) {
                inspector.find('input, select, textarea, button').prop('disabled', true);
                inspector.append(el('p', 'kkpdf-canvas-hint', $t('Unlock this layer to edit it.')));
            } else if (text) {
                button(inspector, 'Edit text on page', function () { startInline(selected); });
            }
        }

        function renderList() {
            list.empty();
            repair.empty().prop('hidden', true);
            var conflict = band ? layers.findIndex(band.overlaps) : -1;
            if (conflict >= 0) {
                var layer = layers[conflict];
                repair.prop('hidden', false).append(el('p', '', $t('%1 overlaps the detachable labels.').replace('%1', label(layer))));
                var y = Math.floor(band.y - layer.height - 2);
                if (y >= 0 && !layerState[conflict].locked && !layerState[conflict].group) {
                    button(repair, 'Move above labels', function () {
                        choose(conflict);
                        replace(Object.assign({}, layer, {y: y}));
                        select(conflict, true);
                    });
                }
            }
            layers.slice().reverse().forEach(function (layer, reversed) {
                var index = layers.length - 1 - reversed;
                var row = el('li', '', '').appendTo(list);
                var rowButton = button(row, label(layer), function (event) { select(index, false, event.shiftKey); });
                rowButton.attr({ 'aria-pressed': String(selection.indexOf(index) !== -1), 'data-focus': 'canvas-stack-' + index });
                rowButton.on('keydown', function (event) {
                    if (event.shiftKey && (event.key === 'Enter' || event.key === ' ')) {
                        event.preventDefault();
                        select(index, false, true);
                    } else if (event.key === 'F2') {
                        event.preventDefault();
                        startInline(index);
                    }
                });
                var detail = el('span', 'kkpdf-canvas-layer-labels').appendTo(rowButton);
                if (layerState[index].group) {
                    detail.append(el('small', '', $t('Group %1').replace('%1', layerState[index].group.number)));
                }
                if (layerState[index].locked) {
                    detail.append(el('small', 'is-locked', $t('Locked')));
                }
                detail.append(el('small', '', layer.visible ? $t(pages[layer.pages]) : $t('Hidden')));
            });
            if (!layers.length) {
                list.append(el('li', 'kkpdf-canvas-hint', $t('No layers yet.')));
            }
        }

        function renderActions() {
            var editable = canEdit(selection);
            var group = selected >= 0 ? layerState[selected].group : null;
            var oneGroup = group && selection.every(function (index) { return layerState[index].group === group; });
            var grouped = selection.some(function (index) { return layerState[index].group; });
            buttons.duplicate.prop('disabled', !selection.length || layers.length + selection.length > limit);
            buttons.delete.prop('disabled', !editable);
            buttons.front.prop('disabled', !editable || selection.length !== 1 || selected === layers.length - 1);
            buttons.back.prop('disabled', !editable || selection.length !== 1 || selected <= 0);
            buttons.group.prop('disabled', !editable || selection.length < 2 || !!oneGroup);
            buttons.ungroup.prop('disabled', !editable || !grouped);
            buttons.lock.prop('disabled', !selection.length).text($t(editable || !selection.length ? 'Lock' : 'Unlock'));
            buttons.copy.prop('disabled', !selection.length);
            buttons.paste.prop('disabled', !clipboards.has(clipboard));
        }

        function renderDetails() {
            renderList();
            renderInspector();
            renderActions();
            remember();
        }

        function refreshSelection() {
            paintSelection();
            renderDetails();
        }

        function render() {
            if (drag) {
                drag = null;
                showAlignment([null, null]);
            }
            previewSelect.val(view);
            sheet.attr('data-view', view);
            draw();
            renderDetails();
        }

        function sizeStage() {
            stage.toggleClass('is-fit', zoom === 'fit');
            stage.css('--canvas-paper-width', zoom === 'fit' ? '' : pixelWidth(size[0], Number(zoom)) + 'px');
            remember();
        }

        function ruler(axis) {
            var rail = el('div', 'kkpdf-canvas-ruler is-' + (axis === 0 ? 'horizontal' : 'vertical'))
                .attr('aria-hidden', 'true').appendTo(stage);
            var coordinate = axis === 0 ? 'left' : 'top';
            for (var mm = 0; mm < size[axis]; mm += 5) {
                var tick = el('span', 'kkpdf-canvas-tick').css(coordinate, mm / size[axis] * 100 + '%').appendTo(rail);
                if (mm % 10 === 0) {
                    var value = el('span', 'kkpdf-canvas-tick-value', mm).appendTo(tick);
                    value.toggleClass('is-twenty', mm % 20 === 0).toggleClass('is-fifty', mm % 50 === 0);
                    tick.addClass('is-major');
                }
            }
        }

        function shortcut(event) {
            if (!$(event.target).is('.kkpdf-canvas-sheet, .kkpdf-canvas-block, .kkpdf-canvas-layer-list button') ||
                (event.originalEvent && event.originalEvent.isComposing)) {
                return;
            }
            var key = String(event.key || '').toLowerCase();
            if (key === 'escape') {
                event.preventDefault();
                if (drag) {
                    render();
                    focusLayer();
                } else {
                    selection = [];
                    selected = -1;
                    refreshSelection();
                    sheet.trigger('focus');
                }
            } else if (!drag && (event.ctrlKey || event.metaKey) && !event.altKey && !event.shiftKey) {
                var content = clipboards.get(clipboard);
                if (key === 'c' && selection.length) {
                    event.preventDefault();
                    copy();
                } else if (key === 'v' && content) {
                    event.preventDefault();
                    if (!event.repeat) {
                        insert(content, layers.length);
                    }
                } else if (key === 'a') {
                    event.preventDefault();
                    selection = [];
                    layers.forEach(function (layer, index) {
                        if (shown(layer, view) && selection.indexOf(index) === -1) {
                            choose(index, true);
                        }
                    });
                    selected = selection.length ? selection[selection.length - 1] : -1;
                    render();
                    focusLayer();
                }
            }
        }

        var addGroup = el('div', 'kkpdf-canvas-tools').attr({ role: 'group', 'aria-label': $t('Add layer') }).appendTo(toolbar);
        Object.keys(kinds).forEach(function (kind) {
            button(addGroup, kinds[kind], function () { add(kind); }).attr('aria-label', $t('Add %1').replace('%1', $t(kinds[kind])));
        });
        button(addGroup, 'Variable', function () { add('text', true); }).attr('aria-label', $t('Add document variable'));
        var viewTools = el('div', 'kkpdf-canvas-view-tools').appendTo(toolbar);
        var previewSelect = dropdown({ first: 'First page', continuation: 'Continuation', last: 'Last page' }, view)
            .attr('aria-label', $t('Canvas page')).appendTo(viewTools).on('change', function () {
                view = this.value;
                render();
            });
        var zoomSelect = $('<select>', { 'aria-label': $t('Canvas zoom') }).appendTo(viewTools);
        zoomSelect.append(el('option', '', $t('Fit width')).val('fit'));
        [50, 75, 100, 125, 150, 200, 300].forEach(function (value) {
            zoomSelect.append(el('option', '', $t('%1%').replace('%1', value)).val(value));
        });
        zoomSelect.val(zoom).on('change', function () {
            zoom = this.value;
            sizeStage();
        });
        var snapLabel = el('label', '', '').appendTo(viewTools);
        var snap = $('<input>', { type: 'checkbox' }).prop('checked', toggles.grid).appendTo(snapLabel)
            .on('change', function () { toggles.grid = this.checked; });
        snapLabel.append(el('span', '', $t('Snap to 1 mm')));
        var alignLabel = el('label', '', '').appendTo(viewTools);
        var align = $('<input>', { type: 'checkbox' }).prop('checked', toggles.alignment).appendTo(alignLabel)
            .on('change', function () { toggles.alignment = this.checked; });
        alignLabel.append(el('span', '', $t('Snap to alignment guides')));
        var guides = $('<input>', { type: 'checkbox' }).prop('checked', toggles.guides);
        var guideLabel = el('label', '', '').append(guides, el('span', '', $t('Show sample guides'))).appendTo(viewTools);
        guideLabel.on('change', function () {
            toggles.guides = guides.prop('checked');
            sheet.toggleClass('has-guides', toggles.guides);
        });

        var viewport = el('div', 'kkpdf-canvas-viewport').appendTo(board);
        stage = el('div', 'kkpdf-canvas-stage').attr('dir', 'ltr').appendTo(viewport);
        el('div', 'kkpdf-canvas-ruler-unit', $t('mm')).attr('aria-hidden', 'true').appendTo(stage);
        ruler(0);
        ruler(1);
        sheet = el('div', 'kkpdf-canvas-sheet').toggleClass('has-guides', toggles.guides)
            .attr({
                role: 'group', tabindex: 0, 'aria-label': $t('Physical page'), 'aria-describedby': 'kkpdf-canvas-help',
                'data-focus': 'canvas-page', 'aria-keyshortcuts': 'Control+A Meta+A Control+V Meta+V',
            }).css({
                '--canvas-ratio': size.join(' / '), '--canvas-margin': (profile.margin || 15) / size[0] * 100 + '%',
                '--canvas-font': { dejavusans: 'Arial, sans-serif', dejavuserif: 'Georgia, serif',
                    dejavusansmono: 'monospace' }[profile.font] || 'Arial, sans-serif',
            }).appendTo(stage);
        guideLines = ['vertical', 'horizontal'].map(function (direction) {
            return el('div', 'kkpdf-canvas-snap-line is-' + direction).attr('aria-hidden', 'true').prop('hidden', true)
                .appendTo(sheet);
        });
        if (band) {
            el('div', 'kkpdf-canvas-band', $t('Reserved for detachable labels')).css({
                left: band.x / size[0] * 100 + '%', top: band.y / size[1] * 100 + '%',
                width: band.width / size[0] * 100 + '%', height: band.height / size[1] * 100 + '%',
            }).appendTo(sheet);
        }
        var paperGuide = el('div', 'kkpdf-canvas-document').attr('aria-hidden', 'true').appendTo(sheet);
        var header = el('div', 'kkpdf-canvas-document-header').appendTo(paperGuide);
        header.append(el('strong', '', expand(profile.brand, sample, view) || sample.store),
            el('strong', '', expand(profile.title, sample, view) || sample.type));
        el('div', 'kkpdf-canvas-document-rule').appendTo(paperGuide);
        el('div', 'kkpdf-canvas-document-address').appendTo(paperGuide);
        el('div', 'kkpdf-canvas-document-table').appendTo(paperGuide);
        el('div', 'kkpdf-canvas-document-footer').appendTo(paperGuide);
        sheet.on('pointermove', pointerMove).on('pointerup pointercancel lostpointercapture', pointerDone)
            .on('click', function (event) {
                if (event.target === this) {
                    selection = [];
                    selected = -1;
                    refreshSelection();
                }
            });
        root.on('keydown', shortcut);
        board.prepend(el('p', 'kkpdf-canvas-hint', $t('%1 × %2 mm')
            .replace('%1', size[0]).replace('%2', size[1])));
        stack.append(el('h3', '', $t('Layers')));
        list = el('ol', 'kkpdf-canvas-layer-list').appendTo(stack);
        var actions = el('div', 'kkpdf-canvas-layer-actions').appendTo(stack);
        buttons = {
            front: button(actions, 'Move forward', function (event) { bring(1, event); }),
            back: button(actions, 'Move backward', function (event) { bring(-1, event); }),
            duplicate: button(actions, 'Duplicate', function () {
                insert(copySelection(), selection[selection.length - 1] + 1);
            }),
            delete: button(actions, 'Remove', erase),
            group: button(actions, 'Group', function () { groupSelection(); buttons.ungroup.trigger('focus'); }),
            ungroup: button(actions, 'Ungroup', function () { ungroupSelection(); buttons.group.trigger('focus'); }),
            lock: button(actions, 'Lock', function () { setLocked(canEdit(selection)); }),
            copy: button(actions, 'Copy', copy).attr('aria-keyshortcuts', 'Control+C Meta+C'),
            paste: button(actions, 'Paste', function () { insert(clipboards.get(clipboard), layers.length); })
                .attr('aria-keyshortcuts', 'Control+V Meta+V'),
        };
        sidebar.append(
            el('p', 'kkpdf-canvas-hint', $t('Shift-click layers or use Shift+Enter to select several. Drag to move and use the corner handle to resize. Arrow keys move 1 mm. Shift moves 5 mm, and Alt resizes.'))
                .attr('id', 'kkpdf-canvas-help'),
            el('p', 'kkpdf-canvas-hint', $t('Double-click text or press F2 to edit. Use Ctrl or Command with Enter to apply, or Esc to cancel.'))
                .attr('id', 'kkpdf-canvas-inline-help'),
            el('p', 'kkpdf-canvas-hint', $t('Groups and locks apply while editing this profile. Copy and paste layers between profiles open in this Studio page.'))
        );
        sizeStage();
        render();
    }

    mount.geometry = {
        dispatchBand: dispatchBand, paper: paper, fit: fit, make: make, move: changedGeometry, shown: shown,
        expand: expand, normalize: normalize, drag: dragGeometry, paste: pasteLayers, pixelWidth: pixelWidth,
    };
    return mount;
});
