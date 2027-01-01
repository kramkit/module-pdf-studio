define([
    'jquery', 'mage/translate', 'KramKit_PdfStudio/js/model', 'KramKit_PdfStudio/js/stationery',
], function ($, $t, model, stationery) {
    'use strict';

    function el(tag, text, className) {
        return $('<' + tag + '>').text(text == null ? '' : text).addClass(className || '');
    }

    return function (sheet, config, sample, labels, edit, selected, showHidden, page, tab) {
        config = Object.assign({}, stationery.defaults, config);
        var paper = model.geometry(config);
        var design = stationery.layout(config, paper);
        var continuation = page === 'continuation';
        var mm = function (length) { return 100 * length / paper.width + 'cqw'; };
        var accent = /^#[a-f\d]{6}$/i.test(config.accent) && config.theme !== 'mono'
            ? config.accent
            : config.theme === 'mono' ? '#171717' : '#15675B';
        var headingColor = 'kkpdf-paper-' + config.theme;
        sheet.empty()
            .attr('class', ['kkpdf-sheet', headingColor, continuation ? 'kkpdf-paper-continuation' : '',
                'kkpdf-density-' + (config.density || 'regular')].join(' '))
            .toggleClass('kkpdf-paper-landscape', config.orientation === 'L')
            .attr('dir', config.direction === 'rtl' ? 'rtl' : 'ltr')
            .css({
                '--paper-accent': accent,
                '--paper-contrast': stationery.contrast(accent),
                '--paper-ratio': paper.width + ' / ' + paper.height,
                '--paper-margin': 100 * paper.margin / paper.width + '%',
                '--paper-header-margin': 100 * Math.max(3, paper.margin - 5) / paper.width + '%',
                '--paper-footer-margin': 100 * Math.max(4, paper.margin - 5) / paper.width + '%',
                '--paper-font-size': 100 * paper.fontSize * 0.352778 / paper.width + 'cqw',
                '--paper-max': paper.width >= paper.height ? '740px' : '550px',
                '--stationery-ink': design.ink,
                '--stationery-contrast': design.contrast,
                '--stationery-tint': design.tint,
                '--stationery-weight': mm(design.weight),
                '--letterhead-padding': design.padding.map(mm).join(' '),
                '--stationery-logo-width': mm(design.logoWidth),
                '--stationery-logo-height': mm(18),
                '--stationery-unit': mm(1),
                '--stationery-type': mm(8 * 0.352778),
                'font-family': {
                    dejavusans: 'Arial, sans-serif',
                    dejavuserif: 'Georgia, serif',
                    dejavusansmono: 'monospace',
                }[config.theme === 'atelier' ? 'dejavuserif' : config.theme === 'mono' ? 'dejavusansmono' : config.font],
            });

        function token(text) {
            return model.expandTokens(text, sample, config.type);
        }

        function editable(block, label, key) {
            block.addClass('kkpdf-paper-region').toggleClass('is-selected', selected === key);
            $('<button>', {
                type: 'button',
                class: 'kkpdf-edit-region',
                text: $t('Edit %1').replace('%1', label),
            }).on('click', function () {
                edit(key);
            }).appendTo(block);
            return block;
        }

        if (config.watermark) {
            sheet.append(el('div', token(config.watermark), 'kkpdf-watermark').attr('aria-hidden', 'true'));
        }

        var content = el('div', '', 'kkpdf-paper-content').appendTo(sheet);
        if (continuation) {
            var runningText = config.running_header === 'brand' ? token(config.brand) || sample.store : token(config.title);
            var running = editable(el('header', '', 'kkpdf-running-preview kkpdf-furniture-' + config.running_style),
                $t('continuation heading'), 'running');
            running.append(el('strong', runningText.replace(/\s+/g, ' ')), el('span', '#' + sample.number))
                .appendTo(content);
        } else {
            var letterhead = editable(el('header', '', 'kkpdf-paper-letterhead'), $t('letterhead'),
                tab === 'stationery' ? 'stationery' : 'identity').appendTo(content);
            letterhead.addClass('kkpdf-paper-edge-' + config.stationery + ' kkpdf-paper-fill-' + config.header_background);
            var header = el('div', '', 'kkpdf-paper-header kkpdf-letterhead-' + design.layout)
                .toggleClass('kkpdf-theme-rule', config.header_rule === 'theme');
            if (design.layout === 'horizon') {
                header.append(el('h3', token(config.title), 'kkpdf-paper-banner'));
            }
            var identity = el('div', '', 'kkpdf-paper-identity').append(
                el('strong', token(config.brand) || sample.store)
            );
            if (config.address) {
                identity.append(el('p', token(config.address), 'kkpdf-paper-muted'));
            }
            if (Number(config.show_logo) && /^data:image\/(?:png|jpeg);base64,[A-Za-z0-9+/=]+$/.test(sample.logo)) {
                var logo = el('div', '', 'kkpdf-paper-logo').attr('data-align', config.logo_alignment).append(
                    $('<img>', { src: sample.logo, alt: $t('Sample store logo') })
                );
                if (config.logo_placement === 'separate') {
                    letterhead.append(logo.addClass('kkpdf-paper-logo-row'));
                } else if (config.logo_placement === 'below') {
                    identity.append(logo);
                } else {
                    identity.prepend(logo);
                }
            }
            var reference = el('div', '', 'kkpdf-paper-reference');
            if (design.layout !== 'horizon') {
                reference.append(el('h3', token(config.title)));
            }
            reference.append(el('strong', '#' + sample.number), el('p', sample.date, 'kkpdf-paper-muted'));
            if (['invoice', 'creditmemo', 'shipment'].indexOf(config.type) >= 0 && sample.order_number) {
                reference.append(el('p', $t('Order #%1').replace('%1', sample.order_number), 'kkpdf-paper-order'));
            }
            letterhead.append(header.append(identity, reference));
            if (['solid', 'dashed', 'double'].indexOf(config.header_rule) >= 0) {
                letterhead.append(el('div', '', 'kkpdf-letterhead-rule kkpdf-letterhead-rule-' + config.header_rule)
                    .attr('aria-hidden', 'true'));
            }
            if (config.barcode !== 'none') {
                editable(el('p', config.barcode + ' · ' + (config.document_code_source === 'tracking' ? sample.tracking_number : sample[config.document_code_source] || sample.number), 'kkpdf-paper-code'),
                    $t('barcode'), 'barcode').appendTo(content);
            }
        }

        var extra = {column: {}, item: [], details: [], totals: []};
        (config.data_fields || []).forEach(function (field) {
            var id = field.source + '.' + field.code;
            var label = model.fieldHeading(field, labels.catalog);
            var value = (sample.examples || {})[id] || $t('Sample value');
            if (field.slot === 'column') {
                extra.column['field.' + id] = value;
            } else if (extra[field.slot]) {
                extra[field.slot].push(label + ': ' + value);
            }
        });
        if (model.allowsTotals(config.type)) {
            if (config.tax_seller_vat) { extra.details.push($t('Seller VAT ID') + ': ' + sample.seller_vat); }
            if (config.tax_customer_vat) { extra.details.push($t('Customer VAT ID') + ': ' + sample.customer_vat); }
            if (config.tax_note && (config.tax_note_when === 'always' ||
                (config.tax_note_when === 'taxable') === !!sample.has_tax)) {
                extra.totals.push(config.tax_note);
            }
        }
        function withExtra(section, lines) {
            if (!lines.length) { return section; }
            var group = $('<div>');
            if (section) { group.append(section); }
            return group.append(el('p', lines.join('\n'), 'kkpdf-paper-prose kkpdf-paper-muted'));
        }

        function sectionBody(section) {
            var key = section.kind;
            if (key === 'intro' || key === 'body') {
                var prose = config[key] ? token(config[key]) : '';
                if (key === 'intro' && config.show_gift_message) {
                    prose += '\n' + [$t('To Alex'), $t('Enjoy your new studio.'), $t('From Sam')].join('\n');
                }
                return prose ? el('p', prose.trim(), 'kkpdf-paper-prose') : null;
            }
            if (key === 'details') {
                if (!model.allowsDetails(config.type)) {
                    return null;
                }
                var details = el('div', '', 'kkpdf-paper-details');
                [
                    ['billing', 'Bill to'],
                    ['delivery', 'Deliver to'],
                    ['payment', 'Payment'],
                    ['shipping', 'Shipping'],
                ].forEach(function (bit) {
                    var value = sample[bit[0]] || '';
                    if (bit[0] === 'shipping' && sample.tracking) {
                        value += '\n' + sample.tracking;
                    }
                    if (value && Number(config['show_' + bit[0]])) {
                        details.append(el('div').append(el('strong', $t(bit[1])), el('p', value)));
                    }
                });
                return withExtra(details.children().length ? details : null, extra.details);
            }
            if (key === 'items') {
                if (config.type === 'terms') {
                    return null;
                }
                var table = el('table', '', 'kkpdf-paper-items');
                var head = $('<tr>').appendTo($('<thead>').appendTo(table));
                var displayed = model.tableColumns(config);
                displayed.forEach(function (column) {
                    var style = model.columnStyle.get(config, column);
                    var name = style.label || model.columnHeading(config, column, labels, $t);
                    var cell = el('th', name).attr('scope', 'col').appendTo(head);
                    if (style.align) { cell.css('text-align', style.align); }
                    var width = model.columnStyle.width(style.width);
                    if (width !== null) { cell.css('width', width + '%'); }
                });
                var rows = $('<tbody>').appendTo(table);
                var items = (sample.items || []).slice();
                var sort = config.sort;
                var numericSort = ['qty', 'price', 'price_incl', 'discount', 'tax', 'tax_rate', 'total', 'total_incl'].indexOf(sort) >= 0;
                if (numericSort || ['sku', 'name', 'attribute'].indexOf(sort) >= 0) {
                    var direction = config.sort_direction === 'desc' ? -1 : 1;
                    var sortValue = function (item) {
                        var value = String(item[sort] == null ? '' : item[sort]).trim();
                        if (!numericSort) { return value === '' ? null : value; }
                        // Sample money uses a euro prefix and dot decimals. Production uses raw amounts.
                        var amount = value.replace(/^€|%$/g, '').replace(/,/g, '');
                        return amount !== '' && Number.isFinite(Number(amount)) ? Number(amount) : null;
                    };
                    items.sort(function (a, b) {
                        var left = sortValue(a), right = sortValue(b);
                        if (left === null || right === null) {
                            return Number(left === null) - Number(right === null);
                        }
                        return direction * (numericSort ? left - right :
                            left.localeCompare(right, undefined, {numeric: true, sensitivity: 'accent'}));
                    });
                }
                items.forEach(function (item, i) {
                    var row = $('<tr>').appendTo(rows);
                    displayed.forEach(function (column) {
                        var align = model.columnStyle.get(config, column).align || '';
                        if (extra.column[column]) {
                            row.append(el('td', extra.column[column]).css('text-align', align));
                            return;
                        }
                        var special = { check: '□', position: String(i + 1), barcode: item[config.item_code_source || 'sku'], image: '' };
                        var cell = el('td', special[column] != null ? special[column] : item[column]);
                        if (column === 'name' && Number(config.show_options) && item.options && config.type !== 'gift') {
                            cell.append(el('small', item.options, 'kkpdf-paper-muted'));
                        }
                        if (column === 'name' || (column === 'sku' && displayed.indexOf('name') < 0)) {
                            extra.item.forEach(function (line) { cell.append(el('small', line, 'kkpdf-paper-muted')); });
                        }
                        row.append(cell.css('text-align', align));
                    });
                });
                return table;
            }
            if (key === 'totals') {
                if (!model.allowsTotals(config.type) || !Number(config.show_totals) || !(sample.totals || []).length) {
                    return withExtra(null, extra.totals);
                }
                var totals = el('dl', '', 'kkpdf-paper-totals');
                var modes = (sample.tax_examples || {})[config.tax_display];
                var values = modes ? modes[Number(config.tax_breakdown)] : sample.totals;
                values.forEach(function (total) {
                    totals.append(el('div', '', total.strong ? 'is-strong' : '').append(
                        el('dt', total.label), el('dd', total.value)
                    ));
                });
                return withExtra(totals, extra.totals);
            }
            if (key === 'notes') {
                return model.allowsTotals(config.type) && Number(config.show_notes) && sample.notes
                    ? el('div').append(el('strong', $t('Notes')), el('p', sample.notes, 'kkpdf-paper-prose'))
                    : null;
            }
            if (key === 'divider') {
                return el('hr', '', 'kkpdf-paper-divider');
            }
            var block = el('div', '', 'kkpdf-paper-' + key);
            if (section.heading) {
                block.append(el('strong', token(section.heading)));
            }
            if (section.text) {
                block.append(el('p', token(section.text), 'kkpdf-paper-prose'));
            }
            if (key === 'signature') {
                block.append(el('div', '', 'kkpdf-paper-signature-line'));
            }
            return block;
        }

        (config.sections || []).forEach(function (section, index) {
            if (continuation && ['intro', 'details'].indexOf(section.kind) >= 0) {
                return;
            }
            if (config.type === 'terms' && ['items', 'totals'].indexOf(section.kind) >= 0) {
                return;
            }
            var name = section.heading || labels.sections[section.kind];
            var visible = model.conditionMatches(section.condition, sample, config);
            var view = visible ? sectionBody(section) : null;
            if (view) {
                editable(el('div', '', 'kkpdf-paper-section').append(view), name, index)
                    .attr({draggable: 'true', 'data-region': index}).appendTo(content);
            } else if (showHidden) {
                editable(el('div', $t('%1 · Hidden in this sample').replace('%1', name), 'kkpdf-paper-hidden'),
                    name, index).appendTo(content);
            }
        });
        var footerBlocks = [config.footer, config.footer_2, config.footer_3, config.footer_4].filter(Boolean);
        if (footerBlocks.length || Number(config.show_pages)) {
            var footer = editable(el('footer', '', 'kkpdf-paper-footer kkpdf-furniture-' + config.footer_style),
                $t('footer'), 'output').appendTo(content);
            var blocks = el('div', '', 'kkpdf-footer-blocks').appendTo(footer);
            blocks.toggleClass('kkpdf-stack', (paper.width - paper.margin * 2) < footerBlocks.length * 36);
            footerBlocks.forEach(function (value) {
                var lines = token(value).split(/\r\n|[\n\r]/).map(function (line) { return line.trim(); }).filter(Boolean);
                var text = lines.length > 4 ? lines.slice(0, 3).concat(lines.slice(3).join(' ')).join('\n') : lines.join('\n');
                blocks.append(el('span', text).css('text-align', config.footer_alignment));
            });
            if (Number(config.show_pages)) {
                footer.append(el('span', config.running_header === 'none' ? '1 / 1' : continuation ? '2 / 2' : '1 / 2',
                    'kkpdf-preview-page-number'));
            }
        }
    };
});
