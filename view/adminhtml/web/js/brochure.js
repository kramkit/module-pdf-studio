define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    return function (options, panel) {
        var profile = options.getProfile();

        function toggle(host, key, label, checked, apply) {
            var control = $('<label>', {'class': 'kkpdf-toggle'}).appendTo(host);
            $('<input>', {type: 'checkbox', 'data-focus': 'kkpdf-' + key}).prop('checked', checked).appendTo(control)
                .on('change', function () {
                    if (key === 'brochure_mode' && this.checked && (profile.label_mode || profile.source_enabled)) {
                        this.checked = false;
                        options.message($t('Turn off label mode and custom HTML before enabling brochure layout.'), true);
                        return;
                    }
                    var value = this.checked;
                    options.change(function (next) { apply(next, value); }, true);
                });
            $('<span>').text($t(label)).appendTo(control);
        }

        toggle(panel, 'brochure_mode', 'Use brochure layout', !!profile.brochure_mode, function (next, value) {
            next.brochure_mode = value;
        });
        if (!profile.brochure_mode) {
            return;
        }

        var fields = $('<div>', {'class': 'kkpdf-fields'}).appendTo(panel);
        function choice(key, label, values, fallback) {
            var field = $('<div>', {'class': 'kkpdf-field'}).appendTo(fields);
            var id = 'kkpdf-' + key;
            $('<label>', {for: id}).text($t(label)).appendTo(field);
            var select = $('<select>', {id: id, 'data-focus': id}).appendTo(field);
            $.each(values, function (value, optionLabel) {
                $('<option>').val(value).text($t(optionLabel)).appendTo(select);
            });
            select.val(profile[key] || fallback).on('change', function () {
                var value = this.value;
                options.change(function (next) { next[key] = value; }, true);
            });
        }

        choice('brochure_description', 'Product description', {short: 'Short description', full: 'Full description', none: 'None'}, 'short');
        if (profile.type === 'catalog') {
            choice('brochure_products_per_page', 'Maximum products per page', {1: '1', 2: '2', 3: '3', 4: '4'}, 1);
            toggle(fields, 'brochure_contents', 'Include a linked table of contents', !!profile.brochure_contents, function (next, value) {
                next.brochure_contents = value;
            });
            toggle(fields, 'brochure_comparison', 'Compare selected product attributes', !!profile.brochure_comparison, function (next, value) {
                next.brochure_comparison = value;
            });
        }

        toggle(fields, 'brochure_cover', 'Include a branded cover', !!profile.brochure_cover, function (next, value) {
            next.brochure_cover = value;
        });
        toggle(fields, 'brochure_image', 'Include product images', !!profile.brochure_image, function (next, value) {
            next.brochure_image = value;
        });
        if (profile.brochure_image) {
            toggle(fields, 'brochure_gallery', 'Include up to three gallery thumbnails', !!profile.brochure_gallery, function (next, value) {
                next.brochure_gallery = value;
            });
        }
        toggle(fields, 'brochure_product_qr', 'Include product links and QR codes', !!profile.brochure_product_qr, function (next, value) {
            next.brochure_product_qr = value;
        });
        $('<p>', {'class': 'kkpdf-help'}).text($t('Choose product attributes and other fields in Content. Preview a product record to check its gallery and product link.'))
            .appendTo(panel);
    };
});
