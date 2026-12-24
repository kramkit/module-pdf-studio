define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    var kinds = { text: 'Text', line: 'Line', box: 'Outline', fill: 'Fill', barcode: 'Code 128', qr: 'QR code' };
    var pages = { all: 'Every page', first: 'First page', continuation: 'Page 2 and later', last: 'Last page' };
    var sizes = { text: [52, 14], line: [48, 2], box: [42, 18], fill: [42, 16], barcode: [44, 13], qr: [23, 23] };
    var minimum = { text: [6, 4], line: [2, 1], box: [2, 2], fill: [2, 2], barcode: [25, 8], qr: [14, 14] };
    var formats = { A4: [210, 297], A5: [148, 210], Letter: [215.9, 279.4], Legal: [215.9, 355.6] };
    var lines = { horizontal: 'Horizontal', vertical: 'Vertical', down: 'Top left to bottom right', up: 'Bottom left to top right' };
    var defaults = {
        name: '', kind: 'text', x: 15, y: 15, width: 50, height: 14, pages: 'all', visible: true,
        color: '#24343D', stroke: 0.4, text: '', font_size: 11, bold: false, align: 'left', line_direction: 'horizontal',
    };
    var tokenPattern = /\{\{(number|order_number|date|store|currency|type|page|pages)\}\}/g;
    var limit = 24;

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
        var result = Object.assign({}, defaults, layer);
        Object.keys(defaults).forEach(function (field) {
            if (typeof defaults[field] === 'number') {
                var value = Number(result[field]);
                result[field] = Number.isFinite(value) ? value : defaults[field];
            } else if (typeof result[field] !== typeof defaults[field]) {
                result[field] = defaults[field];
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

    function el(tag, name, value) {
        return $('<' + tag + '>').addClass(name || '').text(value == null ? '' : value);
    }

    function mount(options) {
        var host = options.host;
        var profile = options.profile;
        var sample = options.sample || {};
        var size = paper(profile);
        var band = dispatchBand(profile);
        var layers = (profile.layers || []).map(function (layer) { return normalize(layer, size); });
        var selected = layers.length ? layers.length - 1 : -1;
        var view = selected >= 0 && layers[selected].pages !== 'all' ? layers[selected].pages : 'first';
        var drag, editSequence = 0;
        var root = el('div', 'kkpdf-canvas').appendTo(host);
        var toolbar = el('div', 'kkpdf-canvas-toolbar').appendTo(root);
        var layout = el('div', 'kkpdf-canvas-layout').appendTo(root);
        var board = el('div', 'kkpdf-canvas-board').appendTo(layout);
        var sidebar = el('aside', 'kkpdf-canvas-sidebar').appendTo(layout);
        var stack = el('section', 'kkpdf-canvas-card').appendTo(sidebar);
        var inspector = el('section', 'kkpdf-canvas-card').appendTo(sidebar);
        var summary = el('p', 'kkpdf-canvas-hint').attr({ role: 'status', 'aria-live': 'polite' }).appendTo(root);
        var sheet, list, buttons;

        function button(host, label, action, css) {
            return el('button', css, $t(label)).attr('type', 'button').appendTo(host).on('click', action);
        }

        function current() {
            return layers[selected];
        }

        function commit(layersNext, group) {
            layers = layersNext;
            options.change(function (next) {
                next.layers = layersNext.map(function (layer) { return Object.assign({}, layer); });
            }, false, group || '');
            if (options.getProfile) {
                profile = options.getProfile();
            }
        }

        function replace(layer, group) {
            var next = layers.slice();
            next[selected] = layer;
            commit(next, group);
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
            commit(layers.concat(layer));
            selected = layers.length - 1;
            render();
            focusLayer();
        }

        function select(index, restoreFocus) {
            selected = index;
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
            sheet.find('[data-canvas-layer="' + selected + '"]').trigger('focus');
        }

        function bring(direction, event) {
            var to = selected + direction;
            if (selected < 0 || to < 0 || to >= layers.length) {
                return;
            }
            var next = layers.slice();
            next.splice(to, 0, next.splice(selected, 1)[0]);
            selected = to;
            commit(next);
            render();
            if (event) {
                buttons[direction === 1 ? 'front' : 'back'].trigger('focus');
            }
        }

        function erase() {
            if (!current()) {
                return;
            }
            var next = layers.slice();
            next.splice(selected, 1);
            selected = Math.min(selected, next.length - 1);
            commit(next);
            render();
            if (current()) {
                focusLayer();
            } else {
                toolbar.find('button').first().trigger('focus');
            }
        }

        function duplicate() {
            if (!current() || layers.length >= limit) {
                return;
            }
            var copy = Object.assign({}, current(), { x: current().x + 4, y: current().y + 4 });
            var next = layers.slice();
            next.splice(++selected, 0, fit(copy, size));
            commit(next);
            render();
            focusLayer();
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
            summary.text(layer
                ? $t('%1 · X %2 mm · Y %3 mm · %4 × %5 mm').replace('%1', label(layer)).replace('%2', layer.x)
                    .replace('%3', layer.y).replace('%4', layer.width).replace('%5', layer.height) : '');
        }

        function key(event, index) {
            var offsets = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] };
            if (event.key === 'Delete' || event.key === 'Backspace') {
                event.preventDefault();
                selected = index;
                erase();
            } else if (offsets[event.key]) {
                event.preventDefault();
                selected = index;
                var rate = event.shiftKey ? 5 : 1;
                var delta = offsets[event.key].map(function (value) { return value * rate; });
                replace(changedGeometry(current(), event.altKey ? 'resize' : 'move', delta, false, size), 'canvas-key-' + index);
                render();
                focusLayer();
            } else if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                select(index, true);
            }
        }

        function pointerDown(event, index, node) {
            var pointer = event.originalEvent;
            if (pointer.button !== 0 || drag) {
                return;
            }
            event.preventDefault();
            selected = index;
            node.trigger('focus');
            sheet.find('.kkpdf-canvas-block').removeClass('is-selected');
            node.addClass('is-selected');
            var bounds = sheet[0].getBoundingClientRect();
            drag = {
                id: pointer.pointerId, node: node, x: pointer.clientX, y: pointer.clientY, layer: current(),
                scale: [size[0] / bounds.width, size[1] / bounds.height],
                mode: $(event.target).hasClass('kkpdf-canvas-grip') ? 'resize' : 'move',
            };
            node[0].setPointerCapture(pointer.pointerId);
        }

        function pointerMove(event) {
            var pointer = event.originalEvent;
            if (!drag || pointer.pointerId !== drag.id) {
                return;
            }
            var delta = [(pointer.clientX - drag.x) * drag.scale[0], (pointer.clientY - drag.y) * drag.scale[1]];
            if (!drag.next && Math.max(Math.abs(delta[0]), Math.abs(delta[1])) < 0.5) {
                return;
            }
            drag.next = changedGeometry(drag.layer, drag.mode, delta, snap.prop('checked') && !pointer.altKey, size);
            position(drag.node, drag.next);
            hints(drag.next);
        }

        function pointerDone(event) {
            if (!drag || event.originalEvent.pointerId !== drag.id) {
                return;
            }
            var next = drag.next;
            drag = null;
            if (event.type === 'pointerup' && next) {
                replace(next);
            }
            render();
            focusLayer();
        }

        function draw() {
            sheet.find('.kkpdf-canvas-block').remove();
            layers.forEach(function (layer, index) {
                var inactive = !shown(layer, view);
                if (inactive && index !== selected) {
                    return;
                }
                var block = el('button', 'kkpdf-canvas-block kkpdf-canvas-' + layer.kind)
                    .attr({ type: 'button', 'data-canvas-layer': index, 'aria-label': label(layer),
                        'aria-pressed': String(index === selected) }).appendTo(sheet);
                block.toggleClass('is-selected', index === selected).toggleClass('is-ghost', inactive);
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
                            select(index, true);
                        }
                    })
                    .on('pointerdown', function (event) { pointerDown(event, index, block); });
                position(block, layer);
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
                tokenField.on('input', checkText);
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
        }

        function renderList() {
            list.empty();
            repair.empty().prop('hidden', true);
            var conflict = band ? layers.findIndex(band.overlaps) : -1;
            if (conflict >= 0) {
                var layer = layers[conflict];
                repair.prop('hidden', false).append(el('p', '', $t('%1 overlaps the detachable labels.').replace('%1', label(layer))));
                var y = Math.floor(band.y - layer.height - 2);
                if (y >= 0) {
                    button(repair, 'Move above labels', function () {
                        selected = conflict;
                        replace(Object.assign({}, layer, {y: y}));
                        select(conflict, true);
                    });
                }
            }
            layers.slice().reverse().forEach(function (layer, reversed) {
                var index = layers.length - 1 - reversed;
                var row = el('li', '', '').appendTo(list);
                var rowButton = button(row, label(layer), function () { select(index, false); });
                rowButton.attr({ 'aria-pressed': String(selected === index), 'data-focus': 'canvas-stack-' + index });
                rowButton.append(el('small', '', layer.visible ? $t(pages[layer.pages]) : $t('Hidden')));
            });
            if (!layers.length) {
                list.append(el('li', 'kkpdf-canvas-hint', $t('No layers yet.')));
            }
        }

        function render() {
            previewSelect.val(view);
            sheet.attr('data-view', view);
            draw();
            renderList();
            renderInspector();
            buttons.duplicate.prop('disabled', selected < 0 || layers.length >= limit);
            buttons.delete.prop('disabled', selected < 0);
            buttons.front.prop('disabled', selected < 0 || selected === layers.length - 1);
            buttons.back.prop('disabled', selected <= 0);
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
        var snapLabel = el('label', '', '').appendTo(viewTools);
        var snap = $('<input>', { type: 'checkbox', checked: true }).appendTo(snapLabel);
        snapLabel.append(el('span', '', $t('Snap to 1 mm')));
        var guides = $('<input>', { type: 'checkbox', checked: true });
        var guideLabel = el('label', '', '').append(guides, el('span', '', $t('Show guides'))).appendTo(viewTools);
        guideLabel.on('change', function () { sheet.toggleClass('has-guides', guides.prop('checked')); });

        sheet = el('div', 'kkpdf-canvas-sheet has-guides').attr({ role: 'group', 'aria-label': $t('Physical page') })
            .css({ '--canvas-ratio': size.join(' / '), '--canvas-margin': (profile.margin || 15) / size[0] * 100 + '%',
                '--canvas-font': { dejavusans: 'Arial, sans-serif', dejavuserif: 'Georgia, serif',
                    dejavusansmono: 'monospace' }[profile.font] || 'Arial, sans-serif',
                '--canvas-max': size[0] > size[1] ? '1060px' : '680px' }).appendTo(board);
        var repair = el('div', 'kkpdf-canvas-repair').attr('role', 'status').prependTo(sidebar);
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
        sheet.on('pointermove', pointerMove).on('pointerup pointercancel', pointerDone);
        board.prepend(el('p', 'kkpdf-canvas-hint', $t('%1 × %2 mm · Sample document guides')
            .replace('%1', size[0]).replace('%2', size[1])));
        stack.append(el('h3', '', $t('Layers')));
        list = el('ol', 'kkpdf-canvas-layer-list').appendTo(stack);
        var actions = el('div', 'kkpdf-canvas-layer-actions').appendTo(stack);
        buttons = {
            front: button(actions, 'Move forward', function (event) { bring(1, event); }),
            back: button(actions, 'Move backward', function (event) { bring(-1, event); }),
            duplicate: button(actions, 'Duplicate', duplicate),
            delete: button(actions, 'Remove', erase),
        };
        sidebar.append(el('p', 'kkpdf-canvas-hint', $t('Drag to move. Use the corner handle to resize. Arrow keys move 1 mm, Shift moves 5 mm, and Alt resizes. Layers print over the document.')));
        render();
    }

    mount.geometry = {
        dispatchBand: dispatchBand, paper: paper, fit: fit, make: make, move: changedGeometry, shown: shown, expand: expand, normalize: normalize,
    };
    return mount;
});
