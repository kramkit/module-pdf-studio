define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    // Only the current request may update the viewer. Never cache record content in browser storage.
    return function (host, button, status, options) {
        var url, pending, timer, snapshot, context, live = false, epoch = 0;
        var panel = $('<div class="kkpdf-proof">').hide().appendTo(host);
        var frame = $('<div>').appendTo(panel);
        var toggle = $('<button type="button" class="kkpdf-live" aria-pressed="false">')
            .text($t('Live preview')).insertBefore(button).on('click', function () {
                if (live) { close(); return; }
                if (!options.validate()) { return; }
                live = true;
                toggle.attr('aria-pressed', 'true');
                render();
            });
        var closeButton = $('<button type="button" class="kkpdf-quiet">').text($t('Close preview'))
            .on('click', function () { close(); toggle.trigger('focus'); }).prependTo(panel);

        function cancel() {
            ++epoch;
            clearTimeout(timer);
            var xhr = pending;
            pending = null;
            if (xhr) { xhr.abort(); }
        }

        function release() {
            frame.empty();
            if (url) { URL.revokeObjectURL(url); url = null; }
        }

        function close() {
            cancel();
            release();
            live = false;
            snapshot = null;
            panel.hide().removeClass('is-refreshing');
            button.add(toggle).attr('aria-pressed', 'false');
            host.removeClass('kkpdf-show-proof');
            status.empty();
            options.visibility(false);
        }

        function failure(text) {
            close();
            status.text(text || $t('The preview could not be displayed. Use Open PDF to view it separately.'));
        }

        function render() {
            cancel();
            if (navigator.pdfViewerEnabled === false) { failure(); return; }
            snapshot = options.profile();
            context = options.context();
            var current = epoch, xhr = pending = new XMLHttpRequest();
            var values = {form_key: window.FORM_KEY || options.formKey, format: 'pdf', config: JSON.stringify(snapshot)};
            if (context.entity) { values.entity_id = context.entity; }
            else { values.scenario = context.scenario; }
            button.attr('aria-pressed', String(!live));
            status.text($t('Rendering PDF…'));
            options.visibility(true);
            host.addClass('kkpdf-show-proof');
            panel.show().addClass('is-refreshing');
            xhr.open('POST', options.url);
            xhr.responseType = 'blob';
            xhr.timeout = 45000;
            xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
            function failed(text) { if (current === epoch) { failure(text); } }
            xhr.onload = function () {
                if (current !== epoch) { return; }
                var mime = xhr.getResponseHeader('Content-Type') || '';
                if (xhr.status === 200 && /^application\/pdf\b/i.test(mime) && xhr.response && xhr.response.size) {
                    pending = null;
                    release();
                    url = URL.createObjectURL(xhr.response);
                    $('<iframe>').attr({title: $t('Rendered PDF'), src: url + '#view=FitH&pagemode=thumbs'}).appendTo(frame);
                    panel.removeClass('is-refreshing');
                    status.text(context.entity ? $t('Private record preview') : $t('Sample PDF'));
                    if (!live) { closeButton.trigger('focus'); }
                } else if (/\bjson\b/i.test(mime) && xhr.response && xhr.response.text) {
                    xhr.response.text().then(JSON.parse).then(function (result) { failed(result.error); })
                        .catch(function () { failed(); });
                } else { failed(); }
            };
            xhr.onerror = xhr.ontimeout = function () { failed(); };
            xhr.send($.param(values));
        }

        button.on('click', function () {
            if (snapshot && !live) { close(); return; }
            if (options.validate()) {
                live = false;
                toggle.attr('aria-pressed', 'false');
                render();
            }
        });
        $(document).on('securitypolicyviolation.kkpdf', function (event) {
            var rule = event.originalEvent;
            if (url && rule.disposition === 'enforce' && rule.effectiveDirective === 'frame-src' &&
                (rule.blockedURI === 'blob' || rule.blockedURI === url)) { failure(); }
        });
        $(window).on('pagehide.kkpdf', close);
        function update() {
            var next = options.context();
            toggle.add(button).prop('disabled', !next);
            if (!snapshot) { return; }
            if (!next || context.scope !== next.scope || context.entity !== next.entity) {
                close();
                return;
            }
            if (snapshot === options.profile() && context.scenario === next.scenario) { return; }
            if (!live) { close(); return; }
            cancel();
            snapshot = options.profile();
            context = next;
            panel.addClass('is-refreshing');
            if (!options.valid()) {
                release();
                status.text($t('Correct the highlighted settings to resume live preview.'));
                return;
            }
            status.text($t('Updating preview…'));
            timer = setTimeout(render, 650);
        }
        update.close = close;
        return update;
    };
});
