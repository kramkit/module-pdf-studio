define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    var types = ['order', 'invoice', 'shipment', 'creditmemo', 'proforma', 'packing', 'pick', 'gift', 'return'];
    var presets = {
        off: 'Off',
        shipping: 'Shipping address and optional return address',
        billing: 'Billing address',
        addresses: 'Shipping and billing addresses',
        shipping_gift: 'Shipping address and order gift message',
        returns: 'Return address and reference',
        packing: 'Packing reference and delivery address',
        reference: 'Document reference'
    };
    var pages = {first: 'First page', last: 'Last page', all: 'Every page'};

    function select(fields, options, key, title, choices, value, rerender) {
        var id = 'kkpdf-' + key;
        var field = $('<div>', {'class': 'kkpdf-field'}).appendTo(fields);
        $('<label>', {'for': id}).text($t(title)).appendTo(field);
        var input = $('<select>', {id: id, 'data-focus': id}).appendTo(field);
        Object.keys(choices).forEach(function (name) {
            $('<option>', {value: name}).text($t(choices[name])).appendTo(input);
        });
        input.val(value).on('change', function () {
            var selected = this.value;
            options.change(function (next) { next[key] = selected; }, rerender);
        });
    }

    return function (options) {
        var p = options.getProfile();
        if (types.indexOf(p.type) === -1) {
            return;
        }
        var panel = $('<section>', {'class': 'kkpdf-card'}).appendTo(options.host);
        $('<h3>').text($t('Detachable labels')).appendTo(panel);
        var fields = $('<div>', {'class': 'kkpdf-fields'}).appendTo(panel);
        var preset = p.dispatch_preset || 'off';
        var choices = Object.assign({}, presets);
        if (['order', 'shipment', 'packing'].indexOf(p.type) < 0) { delete choices.shipping_gift; }
        if (p.type === 'gift') { delete choices.billing; delete choices.addresses; }
        select(fields, options, 'dispatch_preset', 'Label layout', choices, preset, true);
        if (preset !== 'off') {
            select(fields, options, 'dispatch_pages', 'Print labels on', pages, p.dispatch_pages || 'first', false);
        }
        if (preset === 'shipping' || preset === 'returns') {
            var address = $('<div>', {'class': 'kkpdf-field kkpdf-wide'}).appendTo(fields);
            var id = 'kkpdf-dispatch_return_address';
            $('<label>', {'for': id}).text($t(preset === 'returns' ? 'Return postal address' : 'Return postal address (optional)'))
                .appendTo(address);
            $('<textarea>', {id: id, rows: 4, maxlength: 400, 'data-focus': id, 'aria-describedby': id + '-help'})
                .val(p.dispatch_return_address || '').appendTo(address).on('input', function () {
                    var value = this.value;
                    options.change(function (next) { next.dispatch_return_address = value; }, false, id);
                }).on('blur', options.endGroup);
            $('<p>', {id: id + '-help', 'class': 'kkpdf-help'})
                .text($t('Use up to seven lines for the merchant’s postal address.')).appendTo(address);
        }
        if (preset !== 'off') {
            $('<p>', {'class': 'kkpdf-help'}).text($t(p.label_mode
                ? 'Turn off item label sheets to print detachable labels on the document.'
                : 'Leave room for the label area at the bottom of each page. Use the PDF preview to check the cut lines.'))
                .appendTo(panel);
        }
        if (['billing', 'addresses'].indexOf(preset) >= 0 && !p.show_billing) {
            $('<p>', {'class': 'kkpdf-help'}).text($t('In Content, enable Show billing address in Addresses and methods.')).appendTo(panel);
        }
        if (preset === 'shipping_gift') {
            $('<p>', {'class': 'kkpdf-help'}).text($t('Enable order and item gift messages in Design. The second label uses the order message only. Check long messages at print size.')).appendTo(panel);
        }
        if (['shipping', 'packing', 'addresses', 'shipping_gift'].indexOf(preset) >= 0 && !p.show_delivery) {
            $('<p>', {'class': 'kkpdf-help'}).text($t('Enable Show delivery address to include the recipient on a label.'))
                .appendTo(panel);
        }
        var toggle = $('<label>', {'class': 'kkpdf-toggle'}).appendTo(panel);
        $('<input>', {type: 'checkbox', 'data-focus': 'hide_same_delivery'}).prop('checked', !!Number(p.hide_same_delivery))
            .appendTo(toggle).on('change', function () {
                var checked = this.checked;
                options.change(function (next) { next.hide_same_delivery = checked; }, false);
            });
        $('<span>').text($t('Hide duplicate delivery address in the document body')).appendTo(toggle);
    };
});
