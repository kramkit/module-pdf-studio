define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    function editor(o, panel) {
        var profile = o.getProfile();
        var input = $('<input>', {
            type: 'file', id: 'kkpdf-insert-file', accept: '.pdf,application/pdf', 'data-focus': 'insert_pdf',
        });
        var status = $('<p>', {'class': 'kkpdf-help', role: 'status'});
        panel.append($('<label>', {'for': 'kkpdf-insert-file'}).text($t('Insert PDF · 512 KiB maximum')), input, status);
        status.text(profile.insert_pdf
            ? $t('In this revision · %1').replace('%1', profile.insert_name || $t('Insert PDF'))
            : $t('Choose a flat PDF 1.4 with up to 10 pages. The insert is saved with the profile revision.'));
        input.on('change', function () {
            var file = this.files[0];
            var startingProfile = o.getProfile();
            this.value = '';
            if (!file) { return; }
            if (!file.size || file.size > 524288 || !/\.pdf$/i.test(file.name)) {
                o.message($t('Choose a PDF file up to 512 KiB.'), true);
                return;
            }
            function isCurrent() {
                return o.getProfile() === startingProfile && input[0].isConnected;
            }
            var reader = new FileReader();
            input.prop('disabled', true);
            reader.onerror = function () {
                if (isCurrent()) { o.message($t('The PDF could not be read.'), true); }
                input.prop('disabled', false);
            };
            reader.onload = function () {
                if (!isCurrent()) {
                    input.prop('disabled', false);
                    return;
                }
                var name = file.name.replace(/[\\/<>\x00-\x1f\x7f-\x9f]/g, '_');
                var upload = {
                    insert_pdf: reader.result.split(',')[1],
                    insert_name: Array.from(name).slice(0, 120).join(''),
                    insert_position: startingProfile.insert_position || 'append',
                };
                status.text($t('Checking PDF pages…'));
                o.check(Object.assign({}, o.defaults, upload)).done(function (response) {
                    if (!isCurrent()) { return; }
                    o.change(function (next) { Object.assign(next, upload); }, true);
                    o.message($t('PDF insert added. Dimensions in mm · %1').replace('%1',
                        response.insertPages.map(function (page) { return page.join(' × '); }).join(' / ')));
                }).fail(function (xhr) {
                    if (isCurrent()) { status.text(o.error(xhr, 'Check the PDF format.')); }
                }).always(function () { input.prop('disabled', false); });
            };
            reader.readAsDataURL(file);
        });
        if (profile.insert_pdf) {
            var position = $('<select>', {id: 'kkpdf-insert_position', 'data-focus': 'insert_position'}).append(
                $('<option>', {value: 'prepend'}).text($t('Before the document')),
                $('<option>', {value: 'append'}).text($t('After the document'))
            ).val(profile.insert_position).on('change', function () {
                var value = this.value;
                o.change(function (next) { next.insert_position = value; });
            });
            panel.append(
                $('<label>', {'class': 'kkpdf-field'}).append($('<span>').text($t('Insert position')), position),
                $('<button>', {type: 'button', 'data-focus': 'remove-insert'}).text($t('Remove PDF insert')).on('click', function () {
                    o.change(function (next) {
                        next.insert_pdf = next.insert_name = '';
                        next.insert_position = 'append';
                    }, true);
                })
            );
        }
    }

    return {editor: editor};
});
