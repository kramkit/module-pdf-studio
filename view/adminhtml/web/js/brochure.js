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
        var description = $('<div>', {'class': 'kkpdf-field'}).appendTo(fields);
        var id = 'kkpdf-brochure_description';
        $('<label>', {for: id}).text($t('Product description')).appendTo(description);
        var select = $('<select>', {id: id, 'data-focus': id}).appendTo(description);
        $.each({short: 'Short description', full: 'Full description', none: 'None'}, function (value, label) {
            $('<option>').val(value).text($t(label)).appendTo(select);
        });
        select.val(profile.brochure_description).on('change', function () {
            var value = this.value;
            options.change(function (next) { next.brochure_description = value; }, true);
        });

        toggle(fields, 'brochure_cover', 'Include a branded cover', !!profile.brochure_cover, function (next, value) {
            next.brochure_cover = value;
        });
        toggle(fields, 'brochure_image', 'Include product images', !!profile.brochure_image, function (next, value) {
            next.brochure_image = value;
        });
        $('<p>', {'class': 'kkpdf-help'}).text($t('Choose SKU, item barcode, price and other product fields in Content. Open the sample PDF to check the brochure.'))
            .appendTo(panel);
    };
});
