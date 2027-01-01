define([
    'KramKit_PdfStudio/js/stationery', 'KramKit_PdfStudio/js/column-style',
], function (stationery, columnStyle) {
    'use strict';
    var kinds = {
        intro: 'Introduction', details: 'Addresses and methods', items: 'Item table', totals: 'Totals',
        notes: 'Order notes', body: 'Closing text', text: 'Text', callout: 'Callout', divider: 'Divider',
        signature: 'Signature',
    };
    var conditions = {
        always: 'Always', has_delivery: 'Has delivery address', no_delivery: 'No delivery address',
        has_tracking: 'Has tracking number', has_notes: 'Has order notes', has_discount: 'Has discount',
        has_tax: 'Has tax', multi_item: 'Multiple item lines', single_item: 'One item line',
    };
    var builtin = ['intro', 'details', 'items', 'totals', 'notes', 'body'];
    var sectionLimit = 24;
    var privateTypes = ['gift', 'terms'];
    var catalog = ['product', 'catalog'];
    var noPrice = ['gift', 'packing', 'pick', 'return', 'shipment', 'terms'];
    var receipts = { receipt58: {width: 58, margin: 8, font: 10, columns: 3}, receipt80: {width: 80, margin: 10, font: 12, columns: 4} };
    var money = ['price', 'price_incl', 'discount', 'tax', 'tax_rate', 'total', 'total_incl'];
    var nonMoney = ['position', 'check', 'image', 'name', 'sku', 'qty', 'attribute', 'barcode'];

    function copy(value) {
        if (value && typeof value === 'object' && (value.background_pdf || value.insert_pdf)) {
            var smaller = Object.assign({}, value, {background_pdf: '', insert_pdf: ''});
            var clone = JSON.parse(JSON.stringify(smaller));
            ['background_pdf', 'insert_pdf'].forEach(function (key) {
                if (Object.prototype.hasOwnProperty.call(value, key)) { clone[key] = value[key]; }
                else { delete clone[key]; }
            });
            return clone;
        }
        return JSON.parse(JSON.stringify(value));
    }
    function equal(left, right) {
        if (left === right) { return true; }
        if (!left || !right || left.background_pdf !== right.background_pdf || left.insert_pdf !== right.insert_pdf) {
            return false;
        }
        var omit = {background_pdf: '', insert_pdf: ''};
        return JSON.stringify(Object.assign({}, left, omit)) === JSON.stringify(Object.assign({}, right, omit));
    }
    function importProfile(value, defaults) {
        if (
            !value ||
            Array.isArray(value) ||
            typeof value !== 'object' ||
            typeof value.type !== 'string' ||
            !Object.prototype.hasOwnProperty.call(defaults, value.type)
        ) {
            throw new Error('Invalid profile');
        }
        var result = copy(defaults[value.type]);
        Object.keys(result).forEach(function (key) {
            if (!Object.prototype.hasOwnProperty.call(value, key)) {
                return;
            }
            var candidate = value[key],
                expected = result[key];
            if (key === 'column_style') {
                result[key] = copy(candidate);
                return;
            }
            if (Array.isArray(expected)) {
                if (
                    !Array.isArray(candidate) ||
                    candidate.some(function (item) {
                        return ['sections', 'layers', 'data_fields'].indexOf(key) >= 0
                            ? !item || Array.isArray(item) || typeof item !== 'object'
                            : typeof item !== 'string';
                    })
                ) {
                    throw new Error('Invalid profile');
                }
            } else if (candidate === null || typeof candidate === 'object') {
                throw new Error('Invalid profile');
            }
            if (stationery.invalidValue(key, candidate)) {
                throw new Error('Invalid profile');
            }
            result[key] = key === 'sections' ? candidate.map(function (section) {
                if (!Object.prototype.hasOwnProperty.call(kinds, section.kind) ||
                    !Object.prototype.hasOwnProperty.call(conditions, section.condition) ||
                    ['heading', 'text'].some(function (field) {
                        return field in section && typeof section[field] !== 'string';
                    })) {
                    throw new Error('Invalid profile');
                }
                return {
                    kind: section.kind,
                    condition: section.condition,
                    heading: section.heading || '',
                    text: section.text || '',
                };
            }) : copy(candidate);
        });
        if (Object.prototype.hasOwnProperty.call(result, 'column_style')) {
            result.column_style = columnStyle.validate(result, tableColumns(result));
        }
        return result;
    }
    function reuseBrand(target, source, includeBackground, includeLayers) {
        var keys = Object.keys(stationery.defaults).concat(['accent', 'font', 'show_logo', 'brand', 'address', 'footer', 'footer_2', 'footer_3', 'footer_4', 'show_pages']);
        if (includeBackground) {
            keys.push('background_pdf', 'background_name', 'background_scale', 'background_mode');
        }
        if (includeLayers) { keys.push('layers'); }
        keys.forEach(function (key) {
            if (Object.prototype.hasOwnProperty.call(source, key)) {
                target[key] = copy(source[key]);
            }
        });
    }

    function changeType(current, next, prior) {
        var config = copy(next);
        if (current.name && current.name !== prior.name) {
            config.name = current.name;
        }
        [
            'store_id',
            'priority',
            'address',
            'brand',
            'accent',
            'show_logo',
            'direction',
            'font',
            'size',
            'paper',
            'orientation',
            'margin',
            'width',
            'height',
            'density',
            'background_pdf', 'background_name', 'background_mode', 'background_scale',
            'layers', 'sku_barcode',
        ].concat(Object.keys(stationery.defaults)).forEach(function (key) {
            if (Object.prototype.hasOwnProperty.call(current, key)) {
                config[key] = current[key];
            }
        });
        (current.sections || []).filter(isCustom).forEach(function (section) {
            if (!insertBlock(config, section, config.sections.length)) {
                throw new Error('Section limit');
            }
        });
        return config;
    }

    function isCustom(section) {
        return !!section && Object.prototype.hasOwnProperty.call(kinds, section.kind) &&
            builtin.indexOf(section.kind) < 0;
    }

    function insertBlock(config, section, index) {
        if (!isCustom(section) || config.sections.length >= sectionLimit || index < 0 || index > config.sections.length) {
            return false;
        }
        config.sections.splice(index, 0, copy(section));
        return true;
    }

    function expandTokens(text, sample, type) {
        var known = /\{\{(number|order_number|date|store|customer_name|currency|type)\}\}/g;
        return String(text || '').replace(known, function (_, key) {
            if (key === 'customer_name' && privateTypes.indexOf(type) >= 0) {
                return '';
            }
            return sample[key] == null ? '' : String(sample[key]);
        });
    }

    function allowsDetails(type) {
        return privateTypes.indexOf(type) < 0 && catalog.indexOf(type) < 0;
    }

    function allowsTotals(type) {
        return catalog.indexOf(type) < 0 && noPrice.indexOf(type) < 0;
    }

    function columnAllowed(type, column) {
        if (catalog.indexOf(type) >= 0) {
            return ['position', 'name', 'sku', 'price', 'image', 'barcode', 'attribute'].indexOf(column) >= 0;
        }
        return nonMoney.indexOf(column) >= 0 || (noPrice.indexOf(type) < 0 && money.indexOf(column) >= 0);
    }

    function history(initial) {
        var past = [],
            future = [],
            value = copy(initial),
            group;
        return {
            update: function (change, key) {
                var next = copy(value);
                change(next);
                if (equal(value, next)) {
                    return false;
                }
                if (!key || key !== group) {
                    past.push(value);
                    if (past.length > 50) {
                        past.shift();
                    }
                }
                value = next;
                group = key;
                future = [];
                return true;
            },
            endGroup: function () {
                group = undefined;
            },
            undo: function () {
                if (past.length) {
                    future.push(value);
                    value = past.pop();
                    group = undefined;
                }
                return value;
            },
            redo: function () {
                if (future.length) {
                    past.push(value);
                    value = future.pop();
                    group = undefined;
                }
                return value;
            },
            canUndo: function () {
                return past.length > 0;
            },
            canRedo: function () {
                return future.length > 0;
            },
            value: function () {
                return value;
            },
        };
    }

    function move(list, from, to) {
        if (from !== to && from >= 0 && to >= 0 && from < list.length && to < list.length) {
            list.splice(to, 0, list.splice(from, 1)[0]);
        }
    }

    function geometry(config) {
        var formats = { A4: [210, 297], A5: [148, 210], Letter: [215.9, 279.4], Legal: [215.9, 355.6] };
        var receipt = receipts[config.paper];
        var clamp = function (value, min, max, fallback) {
            return Math.max(min, Math.min(max, Number(value) || fallback));
        };
        var size = config.paper === 'custom'
            ? [clamp(config.width, 80, 500, 210), clamp(config.height, 80, 500, 297)]
            : receipt ? [receipt.width, 200] : formats[config.paper] || formats.A4;
        var landscape = config.orientation === 'L';
        return {
            width: landscape ? Math.max.apply(null, size) : Math.min.apply(null, size),
            height: landscape ? Math.min.apply(null, size) : Math.max.apply(null, size),
            margin: clamp(config.margin, 6, 30, 15),
            fontSize: clamp(config.size, 8, 13, 10),
        };
    }

    function conditionMatches(condition, sample, config) {
        var details = allowsDetails(config.type);
        var delivery = details && !!Number(config.show_delivery) && !!sample.delivery;
        var count = (sample.items || []).length;
        var priced = allowsTotals(config.type);
        return {
            always: true,
            has_delivery: delivery,
            no_delivery: !delivery,
            has_tracking: details && !!Number(config.show_shipping) && !!sample.tracking,
            has_notes: priced && !!Number(config.show_notes) && !!sample.notes,
            has_discount: priced && !!sample.has_discount,
            has_tax: priced && !!sample.has_tax,
            multi_item: count > 1,
            single_item: count === 1,
        }[condition] === true;
    }

    function printColumns(config) {
        var mode = config.tax_display;
        if (!allowsTotals(config.type) || ['both', 'inclusive', 'exclusive'].indexOf(mode) < 0) {
            return config.columns.slice();
        }
        var result = [];
        config.columns.forEach(function (key) {
            var base = key.replace(/_incl$/, '');
            if (base === 'price' || base === 'total') {
                if (mode !== 'inclusive') { result.push(base); }
                if (mode !== 'exclusive') { result.push(base + '_incl'); }
            } else {
                result.push(key);
            }
        });
        return Array.from(new Set(result));
    }

    function tableColumns(config) {
        if (config.type === 'terms') { return []; }
        var before = Object.create(null), result = [];
        var columns = printColumns(config).filter(function (key) {
            return columnAllowed(config.type, key);
        });
        (config.data_fields || []).forEach(function (field) {
            if (field.slot !== 'column') { return; }
            var key = columns.indexOf(field.before) >= 0 ? field.before : '';
            (before[key] = before[key] || []).push('field.' + field.source + '.' + field.code);
        });
        columns.forEach(function (key) {
            result.push.apply(result, before[key] || []);
            result.push(key);
        });
        return result.concat(before[''] || []);
    }

    function fieldHeading(field, catalog) {
        var group = (catalog || []).find(function (entry) { return entry.source === field.source; });
        var option = group && group.options.find(function (entry) { return entry.code === field.code; });
        return field.label || (option && option.label) || field.code;
    }

    function columnHeading(config, key, labels, translate) {
        if (key.indexOf('field.') === 0) {
            var field = (config.data_fields || []).find(function (item) {
                return 'field.' + item.source + '.' + item.code === key;
            });
            return field ? fieldHeading(field, labels.catalog) : key;
        }
        if (key === 'attribute' && config.attribute) {
            return config.attribute.charAt(0).toUpperCase() + config.attribute.slice(1).replace(/_/g, ' ');
        }
        if (allowsTotals(config.type) && ['both', 'exclusive'].indexOf(config.tax_display) >= 0) {
            if (key === 'price') { return translate('Unit price excl. tax'); }
            if (key === 'total') { return translate('Subtotal excl. tax'); }
        }
        return labels.columns[key];
    }

    function validTokens(text, filename) {
        var known = filename
            ? /\{\{(?:number|order_number|date|store|type)\}\}/g
            : /\{\{(?:number|order_number|date|store|type|currency|customer_name)\}\}/g;
        return !/\{\{|\}\}/.test(String(text).replace(known, ''));
    }

    return {
        copy: copy,
        equal: equal,
        reuseBrand: reuseBrand,
        printColumns: printColumns,
        tableColumns: tableColumns,
        columnHeading: columnHeading,
        fieldHeading: fieldHeading,
        columnStyle: columnStyle,
        importProfile: importProfile,
        changeType: changeType,
        history: history,
        move: move,
        geometry: geometry,
        receipts: receipts,
        kinds: kinds,
        conditions: conditions,
        builtin: builtin,
        conditionMatches: conditionMatches,
        validTokens: validTokens,
        sectionLimit: sectionLimit,
        isCustom: isCustom,
        insertBlock: insertBlock,
        expandTokens: expandTokens,
        allowsDetails: allowsDetails,
        allowsTotals: allowsTotals,
        columnAllowed: columnAllowed,
    };
});
