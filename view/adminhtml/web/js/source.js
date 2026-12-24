define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    function el(name, text, cls) {
        return $('<' + name + '>').text(text || '').addClass(cls || '');
    }

    function button(label, fn, cls) {
        return el('button', $t(label), cls).attr('type', 'button').on('click', fn);
    }

    function editor(o) {
        var p = o.getProfile(), host = el('div', '', 'kkpdf-code').appendTo(o.host);
        var tools = el('div', '', 'kkpdf-code-bar').appendTo(host);
        var enabled = $('<input>', {type: 'checkbox', id: 'kkpdf-source-enabled'}).prop('checked', p.source_enabled);
        tools.append(el('label').append(enabled, el('strong', $t('Use custom HTML and CSS'))));
        var state = el('span', '', 'kkpdf-code-status').attr('role', 'status');
        var check = button('Check layout', function () {
            var profile = o.getProfile();
            check.prop('disabled', true);
            state.text($t('Checking…'));
            o.check(Object.assign({}, profile, {source_enabled: true})).done(function () {
                if (o.getProfile() === profile) {
                    state.removeClass('is-error').text($t('Valid layout'));
                }
            }).fail(function (xhr) {
                if (o.getProfile() === profile) {
                    state.addClass('is-error').text(o.error(xhr, 'Review the layout and try again.'));
                }
            }).always(function () { check.prop('disabled', false); });
        });
        tools.append(check, state);
        enabled.on('change', function () {
            var value = this.checked;
            o.change(function (next) { next.source_enabled = value; }, true);
        });
        host.append(el('p', p.source_enabled
            ? $t('These templates control regular PDF output. Use Open PDF to inspect unsaved edits.')
            : $t('Your code is stored with this profile. Turn on custom HTML and CSS to apply it to regular PDFs.')));
        var container = el('div', '', 'kkpdf-code-grid').appendTo(host);
        var main = el('div', '', 'kkpdf-code-main').appendTo(container);
        var rail = el('aside', '', 'kkpdf-code-rail').appendTo(container);
        var editors = {};
        function area(key, heading, rows) {
            var line = el('div', '', 'kkpdf-code-heading').appendTo(main);
            var position = el('span');
            line.append(el('label', heading).attr('for', 'kkpdf-' + key), position);
            var box = $('<textarea>', {
                id: 'kkpdf-' + key, rows: rows, spellcheck: false, autocapitalize: 'off',
                'data-focus': 'kkpdf-' + key, dir: 'ltr',
            }).val(p[key]).appendTo(main);
            function updatePosition() {
                var before = box.val().slice(0, box[0].selectionStart);
                position.text($t('Line %1 · %2 bytes').replace('%1', before.split('\n').length)
                    .replace('%2', new Blob([box.val()]).size));
            }
            box.on('keyup click select', updatePosition).on('input', function () {
                var value = this.value;
                state.empty();
                o.change(function (next) { next[key] = value; }, false, key);
                updatePosition();
            }).on('blur', o.endGroup);
            updatePosition();
            editors[key] = box[0];
        }
        area('source_html', $t('HTML layout'), 15);
        area('source_css', $t('Print CSS'), 8);
        function insert(key, snippet) {
            var input = editors[key];
            input.focus();
            input.setRangeText(snippet, input.selectionStart, input.selectionEnd, 'end');
            $(input).trigger('input');
            o.endGroup();
        }

        rail.append(el('h3', $t('Starting layouts')));
        var layouts = {
            standard: ['{{letterhead}}\n{{barcode}}\n{{content}}', ''],
            band: [
                '<div class="reference">{{store}} &amp; {{type}} / {{number}}</div>\n{{letterhead}}\n{{barcode}}\n{{content}}',
                '.reference { background-color: #145451; color: white; padding: 3mm; text-align: right; margin-bottom: 5mm; }\n' +
                    '.lines th { background-color: #145451; color: #ffffff; }',
            ],
        };
        if (p.type !== 'terms') {
            var keys = o.printColumns;
            var titles = Object.assign({}, o.columns);
            (p.data_fields || []).forEach(function (field) {
                titles['field.' + field.source + '.' + field.code] = field.label || field.code;
            });
            var optionsEnabled = p.show_options && p.type !== 'gift';
            layouts.rows = [
                '{{letterhead}}\n{{barcode}}\n{{intro}}\n{{details}}\n<table class="detail" width="100%">\n<thead><tr>' +
                o.tableColumns.map(function (key) { return '<th>' + $('<span>').text(titles[key]).html() + '</th>'; }).join('') +
                '</tr></thead>\n<tbody>\n<tr repeat="items">\n' +
                o.tableColumns.map(function (key) {
                    var more = key === 'name' && optionsEnabled ? '<br/><small>{{item.options}}</small>' : '';
                    return '  <td>{{item.' + key + '}}' + more + '</td>';
                }).join('\n') +
                '\n</tr>\n</tbody>\n</table>\n{{totals}}\n{{notes}}\n{{blocks}}\n{{body}}',
                '.detail { margin-top: 5mm; border-collapse: collapse; }\n.detail th { background-color: #173c52; color: white; padding: 2mm; }\n' +
                    '.detail td { padding: 2mm; border-bottom: 0.3mm solid #d5e0e7; }',
            ];
        }
        var preset = el('div', '', 'kkpdf-code-chips').appendTo(rail);
        Object.keys(layouts).forEach(function (key) {
            var labels = {standard: 'Standard flow', band: 'Reference band', rows: 'Item rows'};
            preset.append(button(labels[key], function () {
                o.change(function (next) {
                    next.source_html = layouts[key][0];
                    next.source_css = layouts[key][1];
                    next.source_enabled = true;
                }, true);
            }));
        });
        function chips(title, items) {
            rail.append(el('h3', $t(title)));
            var area = el('div', '', 'kkpdf-code-chips').appendTo(rail);
            items.forEach(function (key) {
                area.append(button('{{' + key + '}}', function () { insert('source_html', '{{' + key + '}}'); }));
            });
        }
        if (p.data_fields && p.data_fields.length) {
            chips('Selected fields', p.data_fields.map(function (field) {
                return (['column', 'item'].indexOf(field.slot) >= 0 ? 'item.' : '') + 'field.' + field.source + '.' + field.code;
            }));
        }
        chips('Insert a section', ['letterhead', 'barcode', 'content', 'intro', 'details', 'items', 'totals', 'notes', 'blocks', 'body']);
        chips('Insert a value', ['number', 'order_number', 'date', 'store', 'currency', 'type'].concat(
            ['gift', 'terms'].indexOf(p.type) === -1 ? ['customer_name'] : []));
        if (p.type !== 'terms') {
            var tokens = new Set(['position'].concat(keys, optionsEnabled ? ['options'] : []));
            chips('In a repeating row', Array.from(tokens, function (key) { return 'item.' + key; }));
        }
        rail.append(el('h3', $t('Print styles')));
        rail.append(button('Insert heading style', function () {
            insert('source_css', '\nh2 { color: #11635a; font-size: 15pt; margin-top: 4mm; }\n');
        }));
        rail.append(el('p', $t('Use closed tags and quoted attributes. Use {{content}} for the complete flow or arrange sections individually. Only selected columns print inside item rows.')));
        rail.append(el('p', $t('Text, tables, lists and simple class styles are supported. Scripts, remote resources, PHP and page rules are blocked.')));
    }

    function backdrop(o, panel) {
        var p = o.getProfile();
        var input = $('<input>', {type: 'file', id: 'kkpdf-bg-file', accept: '.pdf,application/pdf'});
        panel.append(el('label', $t('Background PDF · 512 KiB maximum')).attr('for', input.attr('id')), input);
        var status = el('p', '', 'kkpdf-help').attr('role', 'status').appendTo(panel);
        status.text(p.background_pdf ? $t('In this revision · %1').replace('%1', p.background_name || $t('Background PDF'))
            : $t('Choose a flat PDF 1.4 with one or two pages. Files stay inside the versioned profile and exported JSON.'));
        input.on('change', function () {
            var file = this.files[0], token = o.getProfile();
            this.value = '';
            if (!file) { return; }
            if (!file.size || file.size > 524288 || !/\.pdf$/i.test(file.name)) {
                o.message($t('Choose a PDF file up to 512 KiB.'), true);
                return;
            }
            var reader = new FileReader();
            reader.onerror = function () { o.message($t('The PDF could not be read.'), true); };
            reader.onload = function () {
                if (token !== o.getProfile() || !input[0].isConnected) { return; }
                var upload = {
                    background_pdf: reader.result.split(',')[1],
                    background_name: file.name.replace(/[\\/<>\x00-\x1f]/g, '_').slice(0, 120),
                    background_mode: 'all',
                };
                status.text($t('Checking PDF pages…'));
                input.prop('disabled', true);
                o.check(Object.assign({}, o.defaults, upload)).done(function (response) {
                    if (token !== o.getProfile() || !input[0].isConnected) { return; }
                    if (response.pages.length === 2) { upload.background_mode = 'pair'; }
                    o.change(function (next) { Object.assign(next, upload); }, true);
                    o.message($t('Background added. Dimensions in mm · %1').replace('%1',
                        response.pages.map(function (page) { return page.join(' × '); }).join(' / ')));
                }).fail(function (xhr) {
                    status.text(o.error(xhr, 'Check the PDF format.'));
                }).always(function () { input.prop('disabled', false); });
            };
            reader.readAsDataURL(file);
        });
        if (p.background_pdf) {
            function select(key, title, choices) {
                var select = $('<select>').attr('data-focus', key);
                $.each(choices, function (value, label) { select.append(el('option', $t(label)).val(value)); });
                select.val(p[key]).on('change', function () {
                    var value = this.value;
                    o.change(function (next) { next[key] = value; });
                });
                panel.append(el('label', '', 'kkpdf-field').append(el('span', $t(title)), select));
            }
            select('background_mode', 'Apply background to', {
                all: 'All pages', first: 'First page only', continuation: 'Continuation pages only',
                pair: 'First page, then repeat page two', off: 'Keep file without printing',
            });
            select('background_scale', 'Page fit', {fit: 'Fit and center', stretch: 'Fill the entire page'});
            panel.append(button('Remove background', function () {
                o.change(function (next) {
                    next.background_name = next.background_pdf = '';
                    next.background_mode = 'all';
                }, true);
            }));
        }
    }

    return {editor: editor, backdrop: backdrop};
});
