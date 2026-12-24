define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    var slots = {column: 'Separate item column', item: 'Below the item name', details: 'With document details', totals: 'Below the totals'};
    var priced = ['order', 'invoice', 'creditmemo', 'proforma'];

    function element(tag, text, css) {
        var node = $('<' + tag + '>');
        if (text) {
            node.text($t(text));
        }
        return css ? node.addClass(css) : node;
    }

    function button(label, action) {
        return element('button', label, 'action-secondary').attr('type', 'button').on('click', action);
    }

    function selector(choices, current) {
        var select = $('<select>').addClass('admin__control-select');
        Object.keys(choices).forEach(function (value) {
            select.append($('<option>').val(value).text($t(choices[value])));
        });
        return select.val(current);
    }

    function label(name, control) {
        return element('label', '', 'kkpdf-field').append(element('span', name), control);
    }

    return function (options) {
        var host = options.host;
        var current = options.getProfile || function () { return options.profile; };
        var type = current().type;
        var accounting = priced.indexOf(type) !== -1;
        var productOnly = ['gift', 'product', 'catalog'].indexOf(type) !== -1;
        var groups = (options.catalog || []).filter(function (group) {
            return (!productOnly || group.source === 'product') &&
                (accounting || ['customer', 'custom_order', 'custom_item'].indexOf(group.source) === -1);
        });
        var groupBySource = {};
        groups.forEach(function (group) { groupBySource[group.source] = group; });

        if (type !== 'terms') {
            var fields = element('section', '', 'kkpdf-card');
            var list = element('ol', '', 'kkpdf-data-selected');
            var search = $('<input type="search">').addClass('admin__control-text')
                .attr('placeholder', $t('Search names or attribute codes'));
            var available = $('<select>').addClass('admin__control-select');
            var add = button('Add attribute', addField);
            fields.append(
                element('h3', 'Document attributes'),
                element('p', 'Select attributes and set their order, label, and placement.', 'kkpdf-help'),
                label('Search attributes', search),
                label('Available attributes', available), add, list
            );
            host.append(fields);
            search.on('input', renderAvailable);
            available.on('change', updateAddButton);
            renderFields();
        }

        if (accounting) {
            var tax = element('section', '', 'kkpdf-card');
            var profile = current();
            tax.append(element('h3', 'Tax display'),
                label('Price and subtotal display', selector({
                    profile: 'Use document columns and Magento totals',
                    exclusive: 'Exclude tax',
                    inclusive: 'Include tax',
                    both: 'Show prices with and without tax'
                }, profile.tax_display || 'profile').on('change', function () {
                    set('tax_display', $(this).val());
                })),
                toggle('Show recorded tax by rate when available', 'tax_breakdown'),
                toggle('Show the seller VAT ID from store information', 'tax_seller_vat'),
                toggle('Show the customer VAT ID from the order', 'tax_customer_vat'),
                label('Tax note', $('<textarea rows="3" maxlength="500">').addClass('admin__control-textarea')
                    .val(profile.tax_note || '').on('input', function () { set('tax_note', $(this).val()); })),
                label('Show tax note', selector({
                    always: 'Always', taxable: 'When tax was charged', untaxed: 'When no tax was charged'
                }, profile.tax_note_when || 'always').on('change', function () {
                    set('tax_note_when', $(this).val());
                }))
            );
            host.append(tax);
        }

        function set(key, value) {
            options.change(function (next) { next[key] = value; }, false, key);
        }

        function toggle(text, key) {
            var checkbox = $('<input type="checkbox">').prop('checked', Boolean(current()[key]));
            return element('label', '', 'kkpdf-data-toggle').append(checkbox, element('span', text))
                .on('change', function () { set(key, checkbox.prop('checked')); });
        }

        function selection() {
            return current().data_fields || [];
        }

        function key(field) {
            return field.source + '.' + field.code;
        }

        function placements(group) {
            return (group ? group.slots : ['item', 'column', 'details', 'totals']).filter(function (slot) {
                return slot !== 'totals' || accounting;
            });
        }

        function renderAvailable() {
            var term = String(search.val() || '').trim().toLocaleLowerCase();
            var chosen = new Set(selection().map(key));
            available.empty().append($('<option>').val('').text($t('Choose an attribute')));
            groups.forEach(function (group) {
                var optgroup = $('<optgroup>').attr('label', group.label);
                group.options.forEach(function (entry) {
                    if (!accounting && group.source === 'order' && ['coupon', 'purchase_order'].indexOf(entry.code) >= 0) {
                        return;
                    }
                    var value = group.source + '.' + entry.code;
                    var text = entry.label + ' (' + entry.code + ')';
                    if (!chosen.has(value) && (group.label + ' ' + text).toLocaleLowerCase().indexOf(term) !== -1) {
                        optgroup.append($('<option>').val(value).text(text));
                    }
                });
                if (optgroup.children().length) {
                    available.append(optgroup);
                }
            });
            updateAddButton();
        }

        function updateAddButton() {
            add.prop('disabled', !available.val() || selection().length >= 20);
        }

        function addField() {
            var value = available.val();
            if (!value || selection().length >= 20) {
                return;
            }
            var parts = value.split('.');
            var source = parts[0];
            apply(function (rows) {
                rows.push({source: source, code: parts[1], label: '', slot: placements(groupBySource[source])[0]});
            });
        }

        function apply(mutate) {
            options.change(function (next) {
                next.data_fields = next.data_fields || [];
                mutate(next.data_fields);
            }, false);
            renderFields();
        }

        function renderFields() {
            list.empty();
            var rows = selection();
            if (!rows.length) {
                list.append(element('li', 'No extra attributes selected.', 'kkpdf-help'));
            }
            rows.forEach(function (field, index) {
                var group = groupBySource[field.source];
                var option = group && group.options.find(function (entry) { return entry.code === field.code; });
                var name = option ? option.label : field.code;
                var row = element('li', '', 'kkpdf-data-field');
                var editor = $('<input type="text" maxlength="100">').addClass('admin__control-text')
                    .val(field.label || '').attr('placeholder', name);
                editor.on('input', function () {
                    var value = $(this).val();
                    options.change(function (next) {
                        next.data_fields[index].label = value;
                    }, false, 'data_field_label_' + index);
                });
                var choices = {};
                placements(group).forEach(function (slot) { choices[slot] = slots[slot]; });
                var place = selector(choices, field.slot).on('change', function () {
                    var value = $(this).val();
                    apply(function (fields) {
                        fields[index].slot = value;
                        delete fields[index].before;
                    });
                });
                row.append(
                    $('<strong>').text(name),
                    $('<small>').text(group ? group.label + ' / ' + field.code : field.code),
                    label('Label override', editor), label('Placement', place)
                );
                if (field.slot === 'column') {
                    var positions = {'': $t('Last column')};
                    options.printColumns.forEach(function (column) {
                        positions[column] = $t('Before %1').replace('%1', options.columns[column]);
                    });
                    var anchor = selector(positions, positions[field.before] ? field.before : '').on('change', function () {
                        var before = $(this).val();
                        options.change(function (next) {
                            if (before) { next.data_fields[index].before = before; }
                            else { delete next.data_fields[index].before; }
                        }, false);
                    });
                    row.append(label('Column position', anchor));
                }
                var actions = element('div', '', 'kkpdf-data-actions');
                [-1, 1].forEach(function (direction) {
                    var destination = index + direction;
                    actions.append(button(direction < 0 ? 'Move up' : 'Move down', function () {
                        apply(function (fields) {
                            fields.splice(destination, 0, fields.splice(index, 1)[0]);
                        });
                    }).prop('disabled', destination < 0 || destination >= rows.length));
                });
                actions.append(button('Remove', function () {
                    apply(function (fields) { fields.splice(index, 1); });
                }));
                list.append(row.append(actions));
            });
            renderAvailable();
        }
    };
});
