define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    function choice(label, items) {
        var select = $('<select>').attr('aria-label', $t(label));
        $.each(items, function (key, name) { $('<option>').val(key).text($t(name)).appendTo(select); });
        return select;
    }

    return function (o) {
        var scope, lastProfile, search, check, sample, filter;
        var box = $('<div class="kkpdf-records">').insertAfter(o.controls);
        var searchBox = $('<div class="kkpdf-find">').appendTo(box);
        var query = $('<input type="search" autocomplete="off">').appendTo(searchBox);
        var find = $('<button type="button">').text($t('Find records')).appendTo(searchBox);
        var results = $('<select>').attr('aria-label', $t('Choose a record')).appendTo(searchBox).hide();
        var note = $('<p role="status" class="kkpdf-record-status">').appendTo(box);
        var health = $('<button type="button">').text($t('Check layout')).appendTo(o.controls);
        var report = $('<div role="status" class="kkpdf-report">').insertAfter(box);
        var scenarios = $('<span class="kkpdf-scenarios">').insertAfter(o.source);
        function resetSearch() {
            var old = search;
            search = null;
            if (old) { old.abort(); }
            find.prop('disabled', false);
            note.empty();
            results.empty().hide();
        }
        function clearReport() {
            var old = check;
            check = null;
            if (old) { old.abort(); }
            health.prop('disabled', false);
            report.empty();
        }
        function configure(p) {
            var catalog = ['product', 'catalog'].indexOf(p.type) >= 0;
            var samples = {standard: 'Standard sample'};
            var filters = {recent: 'Most recent'};
            if (p.type !== 'terms') {
                samples.long = 'Long names and addresses';
                samples.international = 'International text';
                if (!catalog) {
                    samples.large = '100 items';
                    if (p.type !== 'gift') { samples.business = 'Business customer'; }
                }
            }
            if (['order', 'invoice', 'proforma', 'creditmemo'].indexOf(p.type) >= 0) { samples.discount = 'Discount'; }
            if (['invoice', 'shipment', 'creditmemo'].indexOf(p.type) >= 0) { samples.partial = 'Partial document'; }
            if (!catalog) {
                filters.business = 'Business customers';
                if (p.type !== 'terms') { filters.large = '100+ items'; }
                if (p.type !== 'shipment' && p.type !== 'terms') { filters.discount = 'With a discount'; }
                if (p.type === 'creditmemo') { filters.partial = 'Partial refunds'; }
            }
            sample = choice('Sample scenario', samples).appendTo(scenarios.empty()).on('change', function () {
                clearReport();
                o.update();
            });
            if (filter) { filter.remove(); }
            filter = choice('Record filter', filters).prependTo(searchBox).on('change', resetSearch);
            var label = catalog ? $t('Exact SKU') : $t('Exact document number');
            query.val('').attr({'aria-label': label, placeholder: label});
            o.id.val('');
            resetSearch();
        }
        function record() { return o.source.val() === 'record'; }
        function refresh() {
            var p = o.profile(), next = p.type + '/' + p.store_id;
            if (next !== scope) {
                scope = next;
                configure(p);
            }
            if (lastProfile !== p) { clearReport(); lastProfile = p; }
            box.toggle(record() && !!o.lookup);
            scenarios.toggle(!record());
            health.toggle(!record());
        }
        query.on('input', resetSearch).on('keydown', function (event) {
            if (event.key === 'Enter') { event.preventDefault(); find.trigger('click'); }
        });
        o.source.on('change', function () {
            resetSearch();
            clearReport();
            o.id.val('');
            query.val('');
            refresh();
        });
        results.on('change', function () { o.id.val(results.val()).trigger('input'); });
        o.id.on('input', function () {
            if (results.val() !== o.id.val()) { results.val(''); }
        });
        find.on('click', function () {
            if (!o.lookup || !record()) { return; }
            resetSearch();
            o.id.val('').trigger('input');
            find.prop('disabled', true);
            note.text($t('Looking up records…'));
            var p = o.profile();
            var xhr = search = o.request(o.lookup, {
                type: p.type, store_id: p.store_id, query: query.val().trim(), scenario: filter.val()
            });
            xhr.done(function (data) {
                if (search !== xhr) { return; }
                if (!Array.isArray(data.records) || !data.records.length) {
                    note.text($t('No matching records. Try a document number or another filter.'));
                    return;
                }
                note.empty();
                $('<option>').val('').text($t('Select a record…')).appendTo(results);
                data.records.forEach(function (row) { $('<option>').val(row.id).text(row.label).appendTo(results); });
                results.show().trigger('focus');
            }).fail(function (r) {
                if (search === xhr) { note.text(o.error(r, 'Could not load records.')); }
            }).always(function () {
                if (search === xhr) { search = null; find.prop('disabled', false); }
            });
        });
        health.on('click', function () {
            if (record() || !o.validate()) { return; }
            clearReport();
            health.prop('disabled', true);
            report.text($t('Checking layout…'));
            var xhr = check = o.request(o.preview, {
                config: JSON.stringify(o.profile()), format: 'health', scenario: sample.val()
            });
            xhr.done(function (data) {
                if (check !== xhr) { return; }
                report.empty().append($('<strong>').text($t('Rendered pages: %1').replace('%1', data.pages)));
                data.checks.forEach(function (item) {
                    var level = {pass: 'Pass', warn: 'Review', fail: 'Error'}[item.level] || 'Review';
                    $('<p>').attr('data-level', item.level).text($t(level) + ' · ' + item.message).appendTo(report);
                });
            }).fail(function (r) {
                if (check === xhr) { report.text(o.error(r, 'Could not check the layout.')); }
            }).always(function () {
                if (check === xhr) { check = null; health.prop('disabled', false); }
            });
        });
        return {
            box: box, report: report, refresh: refresh,
            reset: function () { scope = null; clearReport(); resetSearch(); },
            scenario: function () { return record() ? '' : sample.val(); },
            context: function () {
                if (record() && !/^[1-9]\d*$/.test(o.id.val())) { return null; }
                return {scope: scope, entity: record() ? o.id.val() : '', scenario: record() ? '' : sample.val()};
            }
        };
    };
});
