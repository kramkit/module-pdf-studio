define([], function () {
    'use strict';

    var defaults = {
        stationery: 'none', stationery_accent: '', stationery_weight: 0,
        header_layout: 'theme', header_background: 'none', header_inset: 0, header_rule: 'theme',
        logo_width: 32, logo_placement: 'above', logo_alignment: 'auto',
        running_header: 'none', running_style: 'rule', footer_style: 'rule', footer_alignment: 'start',
    };
    var choices = {
        stationery: { none: 'None', frame: 'Frame', rail: 'Side rail', band: 'Bottom band', top: 'Top band' },
        header_layout: { theme: 'Use layout style', split: 'Identity first', reverse: 'Document first', stacked: 'Centered stack' },
        header_background: { none: 'White', tint: 'Accent tint', solid: 'Solid accent' },
        header_rule: { theme: 'Use layout style', none: 'None', solid: 'Solid', dashed: 'Dashed', double: 'Double' },
        logo_placement: { above: 'Above the brand', below: 'Below the brand', separate: 'Own row' },
        logo_alignment: { auto: 'Follow layout', start: 'Start', center: 'Center', end: 'End' },
        running_header: { none: 'None', reference: 'Document title and number', brand: 'Brand name and number' },
        running_style: { rule: 'Thin rule', tint: 'Accent tint', band: 'Solid accent' },
        footer_style: { plain: 'Plain', rule: 'Thin rule', accent: 'Accent rule', tint: 'Accent tint', band: 'Solid accent' },
        footer_alignment: { start: 'Start', center: 'Center', end: 'End' },
    };
    var ranges = { stationery_weight: [0, 6], header_inset: [0, 8], logo_width: [12, 52] };
    var presets = {
        classic: {
            label: 'Classic frame', ink: '#28486c',
            fields: {
                stationery: 'frame', stationery_accent: '#28486c', header_layout: 'stacked',
                header_rule: 'double', logo_alignment: 'center', running_header: 'reference',
                footer_style: 'accent', footer_alignment: 'center',
            },
        },
        modern: {
            label: 'Modern band', ink: '#15675b',
            fields: {
                stationery: 'top', stationery_weight: 4, stationery_accent: '#15675b', header_layout: 'split',
                header_background: 'tint', header_inset: 3, header_rule: 'none', logo_width: 37,
                running_header: 'reference', running_style: 'tint', footer_style: 'band',
            },
        },
        contrast: {
            label: 'Bold block', ink: '#523b69',
            fields: {
                stationery_accent: '#523b69', header_layout: 'reverse', header_background: 'solid',
                header_rule: 'none', header_inset: 6, logo_width: 28, running_header: 'brand',
                running_style: 'band', footer_style: 'tint',
            },
        },
        minimal: {
            label: 'Minimal rail', ink: '#9d4f34',
            fields: {
                stationery: 'rail', stationery_accent: '#9d4f34', header_layout: 'split', header_rule: 'none',
                logo_width: 26, footer_style: 'plain',
            },
        },
    };

    function applyPreset(config, key) {
        if (key === 'original' || Object.prototype.hasOwnProperty.call(presets, key)) {
            Object.assign(config, defaults, key === 'original' ? {} : presets[key].fields);
        }
    }

    function invalidValue(field, value) {
        if (field === 'stationery_accent') {
            return typeof value !== 'string' || (value !== '' && !/^#[a-f\d]{6}$/i.test(value));
        }
        if (Object.prototype.hasOwnProperty.call(choices, field)) {
            return typeof value !== 'string' || !Object.prototype.hasOwnProperty.call(choices[field], value);
        }
        if (Object.prototype.hasOwnProperty.call(ranges, field)) {
            var range = ranges[field];
            return !/^\d+$/.test(String(value)) || Number(value) < range[0] || Number(value) > range[1];
        }
        return false;
    }

    function rgb(hex) {
        return hex.slice(1).match(/.{2}/g).map(function (part) { return parseInt(part, 16); });
    }

    function contrast(ink) {
        var channels = rgb(ink).map(function (value) {
            var channel = value / 255;
            return channel <= 0.04045 ? channel / 12.92 : Math.pow((channel + 0.055) / 1.055, 2.4);
        });
        return channels[0] * 0.2126 + channels[1] * 0.7152 + channels[2] * 0.0722 >= 0.179 ? '#000' : '#fff';
    }

    function layout(config, paper) {
        var p = Object.assign({}, defaults, config);
        var ink = p.stationery_accent && !invalidValue('stationery_accent', p.stationery_accent) ? p.stationery_accent
            : p.theme === 'mono' ? '#171717' : /^#[a-f\d]{6}$/i.test(p.accent) ? p.accent : '#15675b';
        var weight = Number(p.stationery_weight) || { frame: 0.35, rail: 1.5, band: 2, top: 2 }[p.stationery] || 0;
        var inset = Number(p.header_inset) || 0;
        var padding = {
            frame: [inset + 3, inset + 3, inset + 3, inset + 3],
            rail: [inset, inset, inset, inset + 4],
            band: [inset, inset, inset + 2, inset],
            top: [inset + 2, inset, inset, inset],
        }[p.stationery] || [inset, inset, inset, inset];
        if (p.header_background !== 'none') {
            padding = padding.map(function (value) { return Math.max(3, value); });
        }
        var available = paper.width - 2 * paper.margin;
        var inner = available - padding[1] - padding[3] -
            (p.stationery === 'frame' ? 2 * weight : p.stationery === 'rail' ? weight : 0);
        var layout = p.header_layout === 'theme' ? p.theme : p.header_layout;
        var stacked = layout === 'stacked' || layout === 'atelier';
        var logoSpace = p.logo_placement === 'separate' || stacked ? inner : inner * 0.46;
        if (layout === 'grid' && p.logo_placement !== 'separate') {
            logoSpace -= 6;
        }
        return {
            ink: ink,
            tint: 'rgb(' + rgb(ink).map(function (part) { return Math.round(part * 0.12 + 224.4); }).join(', ') + ')',
            contrast: contrast(ink),
            weight: weight, padding: padding, available: available, layout: layout,
            logoWidth: Math.max(8, Math.min(Number(p.logo_width) || 32, Math.floor(logoSpace * 10) / 10)),
        };
    }

    return {
        defaults: defaults, choices: choices, ranges: ranges, presets: presets, applyPreset: applyPreset,
        invalidValue: invalidValue, layout: layout, contrast: contrast,
    };
});
