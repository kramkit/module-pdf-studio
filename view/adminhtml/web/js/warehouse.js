define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    function format(label, args) {
        return $t(label).replace(/%([1-9])/g, function (match, index) { return args[Number(index) - 1]; });
    }

    function option(value, label) {
        return $('<option>').val(value).text(label);
    }

    return function (settings, element) {
        var root = $(element), planning = root.find('[data-plan]'), packing = root.find('[data-scan]');
        var build = planning.find(':submit'), store = planning.find('[name=store_id]');
        var source = planning.find('[name=source]'), locations = planning.find('[data-location]');
        var result = root.find('[data-result]'), orders = packing.find('[name=order]');
        var scanner = packing.find('[name=code]'), scanButton = packing.find(':submit');
        var planStatus = root.find('[data-plan-status]'), scanStatus = root.find('[data-scan-status]');
        var current, generation = 0, sourceGeneration = 0, scanning = false, allocations = [];
        var units = new Intl.NumberFormat(document.documentElement.lang || undefined, {maximumFractionDigits: 4});

        function qty(value) { return units.format(value / settings.scale); }

        function api(values) {
            return $.ajax({url: settings.url, method: 'POST', dataType: 'json', data: $.extend({
                form_key: window.FORM_KEY || settings.formKey
            }, values)});
        }

        function fail(status, xhr, fallback) {
            status.text((xhr.responseJSON && xhr.responseJSON.error) || $t(fallback));
        }

        function reset() {
            current = null;
            generation++;
            result.prop('hidden', true);
            planStatus.empty();
            scanStatus.empty();
        }

        planning.on('change', 'select:not([name=store_id])', function () {
            reset();
            build.prop('disabled', !source.val());
        }).on('input', 'textarea', function () {
            reset();
            build.prop('disabled', !source.val());
        });

        store.on('change', function () {
            reset();
            var selected = store.val(), expected = ++sourceGeneration;
            build.prop('disabled', true);
            source.empty().prop('disabled', true);
            locations.empty().prop('disabled', true);
            if (!selected) { return; }
            planStatus.text($t('Finding warehouses for this store…'));
            api({mode: 'options', store_id: selected}).done(function (data) {
                if (expected !== sourceGeneration) { return; }
                if (!data.sources.length) {
                    planStatus.text($t('This website stock has no enabled warehouses.'));
                    return;
                }
                source.append(option('', $t('Choose a warehouse'))).prop('disabled', false);
                data.sources.forEach(function (warehouse) {
                    source.append(option(warehouse.code, warehouse.name + ' (' + warehouse.code + ')'));
                });
                locations.each(function () {
                    var input = $(this).append(option('', this.name === 'barcode' ? $t('Use SKU') : $t('None')))
                        .prop('disabled', false);
                    data.attributes.forEach(function (attr) {
                        input.append(option(attr.code, attr.label + ' (' + attr.code + ')'));
                    });
                });
                planStatus.empty();
            }).fail(function (xhr) {
                if (expected === sourceGeneration) { fail(planStatus, xhr, 'Warehouses could not be loaded.'); }
            });
        });

        function orderLine(order) {
            return format('#%1 · Pick %2 of %3 · Packed %4 · Left to pack %5', [
                order.number, qty(order.allocated), qty(order.required), qty(order.packed), qty(order.allocated - order.packed)
            ]);
        }

        function show(data) {
            current = data;
            var plan = data.plan;
            root.find('[data-summary]').text(format('%1 · %2 · %3 UTC', [plan.source.name, plan.store, plan.created]));
            var warnings = [], shortages = plan.rows.filter(function (row) { return row.shortage > 0; }).length;
            if (shortages) { warnings.push(format('%1 SKUs have warehouse shortages.', [shortages])); }
            if (plan.skipped.length) {
                warnings.push(format('Orders with no items available for shipping: %1.', [plan.skipped.join(', ')]));
            }
            root.find('[data-warning]').text(warnings.join(' '));
            var list = root.find('[data-picks]').empty(), lastLocation = null, orderNumbers = new Set();
            allocations = [];
            plan.rows.forEach(function (row, rowIndex) {
                var location = JSON.stringify([row.zone, row.aisle, row.bin]);
                if (location !== lastLocation) {
                    var label = [row.zone, row.aisle, row.bin].filter(Boolean).join(' / ') || $t('Location unavailable');
                    list.append($('<tr class="kkwarehouse-location">').append($('<th colspan="6" scope="rowgroup">').text(label)));
                    lastLocation = location;
                }
                var byOrder = $('<ul>');
                allocations[rowIndex] = row.orders.map(function (order) {
                    if (order.allocated > 0) { orderNumbers.add(order.number); }
                    return $('<li>').text(orderLine(order)).appendTo(byOrder);
                });
                list.append($('<tr>').toggleClass('kkwarehouse-short', row.shortage > 0).append(
                    $('<th scope="row">').text(row.sku), $('<td>').text(qty(row.required)), $('<td>').text(qty(row.available)),
                    $('<td>').text(qty(row.allocated)), $('<td>').text(qty(row.shortage)), $('<td>').append(byOrder)
                ));
            });
            orders.empty().append(option('', $t('Choose an order')));
            orderNumbers.forEach(function (number) { orders.append(option(number, '#' + number)); });
            packing.find(':input').prop('disabled', !orderNumbers.size);
            scanStatus.text(orderNumbers.size ? '' : $t('Choose a warehouse with stock to start packing.'));
            packing[0].reset();
            result.prop('hidden', false);
        }

        planning.on('submit', function (event) {
            event.preventDefault();
            var fields = planning.serializeArray(), values = {mode: 'plan'};
            fields.forEach(function (field) { values[field.name] = field.value; });
            reset();
            var expected = generation;
            build.prop('disabled', true);
            planStatus.text($t('Checking orders and warehouse stock…'));
            api(values).done(function (data) {
                if (generation === expected) { show(data); planStatus.empty(); }
            }).fail(function (xhr) {
                if (generation === expected) { fail(planStatus, xhr, 'The pick list could not be built.'); }
            }).always(function () {
                if (generation === expected) { build.prop('disabled', !source.val()); }
            });
        });

        orders.on('change', function () {
            scanStatus.empty();
            if (orders.val()) { scanner.trigger('focus'); }
        });
        packing.on('submit', function (event) {
            event.preventDefault();
            if (!current || scanning) { return; }
            var token = current.token, number = orders.val(), code = scanner.val();
            scanning = true;
            scanButton.prop('disabled', true);
            api({mode: 'scan', token: token, order: number, code: code, quantity: packing.find('[name=quantity]').val()})
                .done(function (update) {
                    if (!current || current.token !== token) { return; }
                    var row = current.plan.rows[update.row], order = row.orders[update.order];
                    order.packed = update.packed;
                    allocations[update.row][update.order].text(orderLine(order));
                    scanStatus.text(format('Verified %1 for order #%2 · %3 left to pack.', [
                        row.sku, order.number, qty(order.allocated - order.packed)
                    ]));
                    if (scanner.val() === code) { scanner.val(''); }
                }).fail(function (xhr) {
                    if (current && current.token === token) { fail(scanStatus, xhr, 'The scan could not be verified.'); }
                }).always(function () {
                    scanning = false;
                    if (current && current.token === token) { scanButton.prop('disabled', false); scanner.trigger('focus'); }
                });
        });

        root.find('[data-print]').on('click', function () {
            if (!current) { return; }
            var form = $('<form>').attr({method: 'post', action: settings.url, target: '_blank', rel: 'noopener'}).appendTo(root);
            $.each({mode: 'print', token: current.token, form_key: window.FORM_KEY || settings.formKey}, function (name, value) {
                form.append($('<input type="hidden">').attr('name', name).val(value));
            });
            form[0].submit();
            form.remove();
        });
    };
});
