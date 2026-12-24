define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    var groups = [
        {
            label: 'Sales and finance',
            recipes: [
                {
                    id: 'tax-invoice', type: 'invoice', label: 'Tax invoice', art: 'tax',
                    description: 'Show prices before and after tax and include the recorded tax breakdown.',
                    settings: {
                        tax_display: 'both', tax_breakdown: true, tax_seller_vat: true, tax_customer_vat: true,
                        columns: ['name', 'qty', 'price', 'price_incl', 'tax_rate', 'tax', 'total', 'total_incl'],
                        density: 'compact', running_header: 'reference',
                    },
                },
                {
                    id: 'net-invoice', type: 'invoice', label: 'Net-price invoice', art: 'net',
                    description: 'Show net line prices and put the tax breakdown with the totals.',
                    settings: {
                        tax_display: 'exclusive', tax_breakdown: true, tax_seller_vat: true,
                        columns: ['name', 'sku', 'qty', 'price', 'tax_rate', 'total'], footer_style: 'accent',
                    },
                },
                {
                    id: 'branded-order', type: 'order', label: 'Branded order confirmation', art: 'order',
                    description: 'Give the store identity, order reference and totals a prominent place.',
                    settings: {
                        accent: '#285B5A', stationery: 'top', header_layout: 'split', header_background: 'tint',
                        header_inset: 4, hide_same_delivery: true, running_header: 'brand', footer_style: 'accent',
                    },
                },
                {
                    id: 'credit-note', type: 'creditmemo', label: 'Credit note', art: 'credit',
                    description: 'Show credited items, the refunded amounts and the tax breakdown.',
                    title: 'Credit note',
                    settings: {
                        accent: '#6A3F4A', tax_breakdown: true, running_header: 'reference',
                        columns: ['name', 'sku', 'qty', 'price', 'tax', 'total_incl'],
                    },
                },
            ],
        },
        {
            label: 'Warehouse and fulfillment',
            recipes: [
                {
                    id: 'detachable-dispatch', type: 'shipment', label: 'Detachable dispatch label', art: 'dispatch',
                    description: 'Put a detachable ship-to address on the first packing-slip page.',
                    settings: {dispatch_preset: 'shipping', dispatch_pages: 'first', show_delivery: true, density: 'compact'},
                },
                {
                    id: 'packing-checklist', type: 'packing', label: 'Packing checklist', art: 'packing',
                    description: 'Print a SKU-sorted packing list with a check box for each item.',
                    title: 'Packing checklist',
                    settings: {
                        theme: 'mono', columns: ['check', 'sku', 'name', 'qty'], sort: 'sku', density: 'compact',
                        running_header: 'reference',
                    },
                },
                {
                    id: 'return-form', type: 'return', label: 'Return form with reference', art: 'return',
                    description: 'Leave room for the reason, resolution and signature, with a detachable order reference.',
                    settings: {dispatch_preset: 'reference', dispatch_pages: 'last', accent: '#594F7A', footer_style: 'plain'},
                },
            ],
        },
        {
            label: 'Products and gifts',
            recipes: [
                {
                    id: 'product-brochure', type: 'catalog', label: 'Product brochure', art: 'brochure',
                    description: 'Add a cover and give each product a new page with an image, description and SKU.',
                    title: 'Collection',
                    settings: {
                        brochure_mode: true, brochure_cover: true, brochure_description: 'short', brochure_image: true,
                        columns: ['name', 'sku', 'price', 'barcode'], sku_barcode: 'C128B', accent: '#285B5A',
                    },
                },
                {
                    id: 'sku-labels', type: 'catalog', label: 'SKU label sheet', art: 'labels',
                    description: 'Fit 14 product labels with Code 128 barcodes on A4 paper.',
                    settings: {label_mode: true, label_rows: 7, label_columns: 2, label_barcode: 'C128B'},
                },
                {
                    id: 'product-sheet', type: 'product', label: 'Compact product sheet', art: 'product',
                    description: 'Use an A5 sheet with the product image, SKU and QR code.',
                    settings: {
                        paper: 'A5', margin: 12, accent: '#346153', columns: ['image', 'name', 'sku', 'barcode'],
                        sku_barcode: 'QR', header_layout: 'stacked', stationery: 'band',
                    },
                },
                {
                    id: 'gift-receipt', type: 'gift', label: 'Compact gift receipt', art: 'gift',
                    description: 'Use a framed A5 receipt with prices and customer addresses hidden.',
                    settings: {
                        paper: 'A5', margin: 14, accent: '#936041', stationery: 'frame', header_layout: 'stacked',
                        header_rule: 'double', logo_alignment: 'center', footer_style: 'plain', show_options: false,
                    },
                },
            ],
        },
    ];
    var presets = groups.flatMap(function (group) { return group.recipes; });

    function searchText(value) {
        return value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase();
    }

    function list(types, query) {
        var standard = Object.keys(types).map(function (type) {
            return {id: 'standard-' + type, type: type, label: types[type]};
        });
        var words = searchText(query || '').trim().split(/\s+/).filter(Boolean);
        return groups.concat({label: 'Standard document types', recipes: standard}).map(function (group) {
            var label = $t(group.label);
            return {
                label: label,
                recipes: group.recipes.filter(function (recipe) {
                    var type = types[recipe.type];
                    if (!type) { return false; }
                    var text = searchText([label, type, recipe.art ? $t(recipe.label) : recipe.label,
                        recipe.description ? $t(recipe.description) : ''].join(' '));
                    return words.every(function (word) { return text.indexOf(word) >= 0; });
                }),
            };
        }).filter(function (group) { return group.recipes.length > 0; });
    }

    function profile(id, defaultsByType) {
        var recipe = presets.find(function (item) { return item.id === id; });
        var type = recipe ? recipe.type : id.indexOf('standard-') === 0 ? id.slice(9) : '';
        if (!Object.prototype.hasOwnProperty.call(defaultsByType, type)) { return null; }
        var draft = JSON.parse(JSON.stringify(defaultsByType[type]));
        if (!recipe) { return draft; }
        var settings = JSON.parse(JSON.stringify(recipe.settings));
        return Object.assign(draft, settings, {name: $t(recipe.label), title: recipe.title ? $t(recipe.title) : draft.title});
    }

    function thumbnail(art) {
        var thumb = $('<span>', {'class': 'kkpdf-recipe-art', 'aria-hidden': 'true', 'data-art': art});
        var paper = $('<span>', {'class': 'kkpdf-recipe-paper'}).appendTo(thumb);
        ['head', 'details', 'rows', 'foot'].forEach(function (name) {
            paper.append($('<span>', {'class': 'kkpdf-recipe-' + name}));
        });
        return thumb;
    }

    function editor(o, panel) {
        var searchId = 'kkpdf-recipe-query';
        var search = $('<input>', {id: searchId, type: 'search', 'aria-controls': 'kkpdf-recipe-results', 'data-focus': searchId});
        var results = $('<div>', {id: 'kkpdf-recipe-results', 'class': 'kkpdf-recipe-results'});
        var status = $('<p>', {'class': 'kkpdf-help', role: 'status'});
        $('<div>', {'class': 'kkpdf-recipes'}).append(
            $('<div>', {'class': 'kkpdf-field kkpdf-recipe-search'}).append(
                $('<label>', {'for': searchId}).text($t('Search recipes and document types')), search
            ),
            status, results
        ).appendTo(panel);

        function render() {
            var query = search.val();
            var matches = list(o.types, query);
            var count = matches.reduce(function (total, group) { return total + group.recipes.length; }, 0);
            status.text(!count ? $t('No recipes match your search.')
                : query.trim() ? $t('%1 found').replace('%1', count) : '');
            results.empty();
            matches.forEach(function (group) {
                var heading = $('<h4>').text(group.label);
                var strip = $('<ul>', {'class': group.recipes[0].art ? 'kkpdf-recipe-grid' : 'kkpdf-recipe-standard'});
                group.recipes.forEach(function (recipe) {
                    var label = recipe.art ? $t(recipe.label) : recipe.label;
                    var button = $('<button>', {
                        type: 'button', 'data-focus': 'recipe-' + recipe.id, 'aria-label': label,
                    }).on('click', function () {
                        var started = profile(recipe.id, o.defaultsByType);
                        if (started) { o.start(started); }
                    });
                    if (recipe.art) {
                        var id = 'kkpdf-recipe-' + recipe.id + '-description';
                        button.attr('aria-describedby', id).append(thumbnail(recipe.art));
                        button.append($('<span>', {'class': 'kkpdf-recipe-name'}).text(label),
                            $('<span>', {id: id, 'class': 'kkpdf-recipe-description'}).text($t(recipe.description)));
                    } else {
                        button.text(label);
                    }
                    strip.append($('<li>').append(button));
                });
                results.append(heading, strip);
            });
        }

        search.on('input', render).on('keydown', function (event) {
            if (event.key === 'Enter') { event.preventDefault(); }
        });
        render();
    }

    return {editor: editor, list: list, presets: presets, profile: profile};
});
