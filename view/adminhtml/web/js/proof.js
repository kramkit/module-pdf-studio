define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    // Only synthetic documents are eligible for the embedded preview.
    return function (host, button, status, options) {
        var url, pending, snapshot, active = false;
        var panel = $('<div class="kkpdf-proof">').hide().appendTo(host);
        var frame = $('<div>').appendTo(panel);
        var close = $('<button type="button" class="kkpdf-quiet">').text($t('Close rendered sample'))
            .on('click', function () { clear(); button.trigger('focus'); }).prependTo(panel);

        function clear() {
            if (!active) { return; }
            active = false;
            snapshot = null;
            var xhr = pending;
            pending = null;
            if (xhr) { xhr.abort(); }
            frame.empty();
            if (url) { URL.revokeObjectURL(url); url = null; }
            panel.hide();
            button.attr('aria-pressed', 'false');
            host.removeClass('kkpdf-show-proof');
            status.empty();
        }

        function failure(text) {
            clear();
            status.text(text || $t('The sample could not be displayed here. Use Open PDF to view it separately.'));
        }

        button.attr('aria-pressed', 'false').on('click', function () {
            if (active) { clear(); return; }
            if (!options.available() || !options.validate()) { return; }
            if (navigator.pdfViewerEnabled === false) { failure(); return; }
            snapshot = options.profile();
            active = true;
            button.attr('aria-pressed', 'true');
            status.text($t('Rendering the current draft with sample data…'));
            var xhr = pending = new XMLHttpRequest();
            xhr.open('POST', options.url);
            xhr.responseType = 'blob';
            xhr.timeout = 45000;
            xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
            xhr.onload = function () {
                if (pending !== xhr) { return; }
                var mime = xhr.getResponseHeader('Content-Type') || '';
                if (xhr.status === 200 && /^application\/pdf\b/i.test(mime) && xhr.response && xhr.response.size) {
                    pending = null;
                    url = URL.createObjectURL(xhr.response);
                    host.addClass('kkpdf-show-proof');
                    $('<iframe>').attr({title: $t('Rendered sample PDF'), src: url}).appendTo(frame);
                    panel.show();
                    close.trigger('focus');
                    status.text($t('Rendered sample. Editing the draft closes this view.'));
                } else if (/\bjson\b/i.test(mime) && xhr.response && xhr.response.text) {
                    xhr.response.text().then(JSON.parse).then(function (result) {
                        if (pending === xhr) { failure(result.error); }
                    }).catch(function () { if (pending === xhr) { failure(); } });
                } else {
                    failure();
                }
            };
            xhr.onerror = xhr.ontimeout = function () { if (pending === xhr) { failure(); } };
            xhr.send($.param({form_key: window.FORM_KEY || options.formKey, format: 'pdf', config: JSON.stringify(snapshot)}));
        });
        $(document).on('securitypolicyviolation.kkpdf', function (event) {
            var rule = event.originalEvent;
            if (url && rule.disposition === 'enforce' && rule.effectiveDirective === 'frame-src' &&
                (rule.blockedURI === 'blob' || rule.blockedURI === url)) {
                failure();
            }
        });
        $(window).on('pagehide.kkpdf', clear);
        return function () {
            var enabled = options.available();
            if (!enabled || snapshot !== options.profile()) { clear(); }
            button.toggle(enabled);
        };
    };
});
