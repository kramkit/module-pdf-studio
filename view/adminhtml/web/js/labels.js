define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    var fields = [
        ['label_width', 'Label width (mm)', 35, 250], ['label_height', 'Label height (mm)', 20, 200],
        ['label_margin_top', 'Top margin (mm)', 0, 100], ['label_margin_right', 'Right margin (mm)', 0, 100],
        ['label_margin_bottom', 'Bottom margin (mm)', 0, 100], ['label_margin_left', 'Left margin (mm)', 0, 100],
        ['label_gap_x', 'Horizontal gap (mm)', 0, 50], ['label_gap_y', 'Vertical gap (mm)', 0, 50],
        ['label_rows', 'Rows', 1, 20], ['label_columns', 'Columns', 1, 10],
        ['label_start', 'Starting slot', 1, 200], ['label_copies', 'Copies per item', 1, 50]
    ];
    var sizes = { A4: [210, 297], A5: [148, 210], Letter: [215.9, 279.4], Legal: [215.9, 355.6], receipt58: [58, 200], receipt80: [80, 200] };

    function dimensions(p) {
        var size = p.paper === 'custom' ? [Math.min(+p.width, +p.height), Math.max(+p.width, +p.height)] : sizes[p.paper];
        if (!size) { return null; }
        return p.orientation === 'L' ? [size[1], size[0]] : size;
    }

    function renderDiagram(panel, p, sample) {
        panel.empty();
        var sheet = dimensions(p), rows = +p.label_rows, cols = +p.label_columns;
        var numeric = fields.every(function (field) {
            var value = p[field[0]];
            return /^\d+$/.test(String(value)) && +value >= field[2] && +value <= field[3];
        });
        if (!sheet || !numeric || +p.label_start > rows * cols ||
            +p.label_margin_left + +p.label_margin_right + cols * +p.label_width + (cols - 1) * +p.label_gap_x > sheet[0] ||
            +p.label_margin_top + +p.label_margin_bottom + rows * +p.label_height + (rows - 1) * +p.label_gap_y > sheet[1]) {
            panel.append($('<p>', { role: 'status' }).text($t('Adjust the grid, margins or start slot to fit the selected paper.')));
            return;
        }
        var preview = $('<div>', { role: 'img', 'aria-label': $t('Label sheet preview') }).css({
            position: 'relative', width: '100%', maxWidth: '360px', aspectRatio: sheet[0] + ' / ' + sheet[1],
            background: '#fff', border: '1px solid #aeb9b8', boxSizing: 'border-box', overflow: 'hidden'
        }).appendTo(panel);
        var items = sample && Array.isArray(sample.items) ? sample.items : [];
        for (var index = 0; index < rows * cols; index++) {
            var col = index % cols, row = Math.floor(index / cols), active = index >= +p.label_start - 1;
            var left = (+p.label_margin_left + col * (+p.label_width + +p.label_gap_x)) / sheet[0] * 100;
            var top = (+p.label_margin_top + row * (+p.label_height + +p.label_gap_y)) / sheet[1] * 100;
            var cell = $('<div>').css({ position: 'absolute', boxSizing: 'border-box', overflow: 'hidden',
                left: left + '%', top: top + '%', width: (+p.label_width / sheet[0] * 100) + '%',
                height: (+p.label_height / sheet[1] * 100) + '%', border: '1px dashed #829894',
                background: active ? '#f0f8f6' : '#f0f0f0', padding: '2px', fontSize: '9px', lineHeight: '1.1' }).appendTo(preview);
            var itemIndex = Math.floor((index - (+p.label_start - 1)) / +p.label_copies);
            if (active && itemIndex < items.length) {
                var item = items[itemIndex];
                $('<strong>').text(item.name || '').appendTo(cell);
                $('<div>').text(item.sku || '').appendTo(cell);
                if (item.qty != null && item.qty !== '') { $('<div>').text($t('Qty') + ': ' + item.qty).appendTo(cell); }
                if (p.label_barcode !== 'none') { $('<div>').text($t('Barcode')).appendTo(cell); }
            }
        }
        panel.append($('<p>').text($t('Illustration only. Open the PDF to verify the printed sheet.')));
    }

    return function (options) {
        var host = options.host, p = options.getProfile ? options.getProfile() : options.profile;
        var wrapper = $('<div>').appendTo(host), controls = $('<div>').css({display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(160px, 1fr))', gap: '12px'}).appendTo(wrapper);
        var toggle = $('<label>').css({display: 'block', marginBottom: '12px'}).appendTo(host);
        var check = $('<input>', {type: 'checkbox'}).prop('checked', !!p.label_mode).prependTo(toggle);
        toggle.append(document.createTextNode(' ' + $t('Print item labels on a sheet'))).prependTo(host);
        check.on('change', function () { var value = this.checked; options.change(function (next) { next.label_mode = value; }, true); });
        fields.forEach(function (field) {
            var id = 'kkpdf-' + field[0], wrap = $('<div>').appendTo(controls);
            $('<label>', {for: id}).text($t(field[1])).appendTo(wrap);
            $('<input>', {id: id, type: 'number', min: field[2], max: field[3], step: 1, 'data-focus': id})
                .css({display: 'block', width: '100%', boxSizing: 'border-box'}).val(p[field[0]]).appendTo(wrap)
                .on('change', function () {
                    var value = this.value;
                    if (!/^\d+$/.test(value) || +value < field[2] || +value > field[3]) {
                        options.message($t('Enter a whole number within the displayed limits.'), true); return;
                    }
                    options.change(function (next) { next[field[0]] = +value; }, true);
                });
        });
        var wrap = $('<div>').appendTo(controls), select = $('<select>', {id: 'kkpdf-label-barcode'});
        $('<label>', {for: 'kkpdf-label-barcode'}).text($t('Label barcode')).appendTo(wrap);
        $.each(options.barcodes, function (key, label) { $('<option>').val(key).text($t(label)).appendTo(select); });
        select.val(p.label_barcode).css({display: 'block', width: '100%'}).appendTo(wrap).on('change', function () {
            var value = this.value; options.change(function (next) { next.label_barcode = value; }, true);
        });
        var panel = $('<div>').css({marginTop: '20px'}).appendTo(wrapper);
        $('<h3>').text($t('Sheet preview')).appendTo(panel);
        var diagram = $('<div>').appendTo(panel);
        renderDiagram(diagram, p, options.sample);
    };
});
