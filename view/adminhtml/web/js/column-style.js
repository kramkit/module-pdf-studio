define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    function owns(value, key) {
        return Object.prototype.hasOwnProperty.call(value, key);
    }

    function map(value) {
        return value && typeof value === 'object' && !Array.isArray(value);
    }

    function get(config, key) {
        var value = map(config.column_style) && owns(config.column_style, key) ? config.column_style[key] : null;
        return map(value) ? value : {};
    }

    function set(config, key, setting) {
        var next = Object.assign({}, config.column_style);
        if (setting.label || owns(setting, 'width') || setting.align) {
            next[key] = setting;
        } else {
            delete next[key];
        }
        config.column_style = Object.keys(next).length ? next : [];
    }

    function prune(config, columns) {
        if (!map(config.column_style)) { return; }
        var active = Object.keys(config.column_style).filter(function (key) { return columns.indexOf(key) >= 0; });
        var next = {};
        active.forEach(function (key) { next[key] = config.column_style[key]; });
        config.column_style = active.length ? next : [];
    }

    function width(value) {
        if (typeof value === 'string' && /^[1-9][0-9]{0,2}$/.test(value) && value === value.trim()) {
            value = Number(value);
        }
        return Number.isInteger(value) && value >= 1 && value <= 100 ? value : null;
    }

    function fieldId(kind, key) {
        return 'kkpdf-column-' + kind + '-' + key;
    }

    function failure(field, message) {
        var error = new Error(message);
        error.field = field;
        throw error;
    }

    function validate(config, columns) {
        var raw = owns(config, 'column_style') ? config.column_style : [];
        if (Array.isArray(raw) && raw.length === 0) { return []; }
        if (!map(raw)) {
            failure('add-column', 'Check the item column headings and widths.');
        }
        var result = {}, total = 0, explicit = 0;
        Object.keys(raw).forEach(function (key) {
            var setting = raw[key];
            if (columns.indexOf(key) < 0 || (!map(setting) && !(Array.isArray(setting) && setting.length === 0)) ||
                Object.keys(setting).some(function (property) { return ['label', 'width', 'align'].indexOf(property) < 0; })) {
                failure('add-column', 'Choose an available item column for each heading and width.');
            }
            var label = owns(setting, 'label') ? setting.label : '';
            if (typeof label !== 'string' || Array.from(label).length > 100 ||
                /[\u0000-\u001f\u007f-\u009f\u2028\u2029\ud800-\udfff]/u.test(label)) {
                failure(fieldId('label', key), 'Use a single line of up to 100 characters for an item column heading.');
            }
            var normalized = {label: label.replace(/^ +| +$/g, '')};
            if (owns(setting, 'width')) {
                var value = width(setting.width);
                if (value === null) {
                    failure(fieldId('width', key), 'Enter a whole column width from 1 to 100 percent or leave it blank.');
                }
                normalized.width = value;
                total += value;
                explicit++;
            }
            if (owns(setting, 'align')) {
                if (['left', 'center', 'right'].indexOf(setting.align) < 0) {
                    failure(fieldId('align', key), 'Choose left, center or right alignment for this column.');
                }
                normalized.align = setting.align;
            }
            if (normalized.label !== '' || owns(normalized, 'width') || normalized.align) {
                result[key] = normalized;
            }
        });
        var automatic = columns.length - explicit;
        if (total + automatic > 100 || (automatic === 0 && explicit > 0 && total !== 100)) {
            failure(fieldId('width', columns[0]),
                'Column widths must total 100 percent or leave at least 1 percent for each automatic column.');
        }
        return Object.keys(result).length ? result : [];
    }

    function editor(options, columns, heading) {
        if (!columns.length) { return; }
        options.host.append(
            $('<h4>').text($t('Printed column settings')),
            $('<p class="kkpdf-help">').text($t('Leave a heading blank to use the default. Leave a width blank to let it adjust automatically.'))
        );
        columns.forEach(function (key) {
            var name = heading(key) || key;
            var grid = $('<div class="kkpdf-fields">').appendTo(options.host);
            var style = get(options.getProfile(), key);
            control('label', $t('Heading for %1'), style.label, name);
            control('width', $t('Width (%) for %1'), style.width, $t('Automatic'));

            var select = $('<select>').attr('data-focus', fieldId('align', key));
            $.each({'': 'Automatic', left: 'Left', center: 'Center', right: 'Right'}, function (value, label) {
                $('<option>').val(value).text($t(label)).appendTo(select);
            });
            select.val(style.align || '').on('change', function () {
                var value = this.value;
                options.change(function (next) {
                    var setting = Object.assign({}, get(next, key));
                    if (value) { setting.align = value; } else { delete setting.align; }
                    set(next, key, setting);
                }, false);
            });
            grid.append($('<label class="kkpdf-field">').append(
                $('<span>').text($t('Alignment for %1').replace('%1', name)), select
            ));

            function control(kind, caption, value, placeholder) {
                var id = fieldId(kind, key);
                var input = $('<input type="text" class="admin__control-text">').attr({
                    'data-focus': id, placeholder: placeholder,
                }).val(value == null ? '' : value);
                if (kind === 'width') {
                    input.attr('inputmode', 'numeric');
                }
                var label = $('<label class="kkpdf-field">').append($('<span>').text(caption.replace('%1', name)), input);
                grid.append(label);
                input.on('input', function () {
                    var current = this.value;
                    options.change(function (next) {
                        var setting = Object.assign({}, get(next, key));
                        if (current === '') {
                            delete setting[kind];
                        } else {
                            setting[kind] = kind === 'width' ? width(current) || current : current;
                        }
                        set(next, key, setting);
                    }, false, id);
                }).on('blur', options.endGroup);
            }
        });
    }

    return {get: get, set: set, width: width, prune: prune, validate: validate, editor: editor};
});
