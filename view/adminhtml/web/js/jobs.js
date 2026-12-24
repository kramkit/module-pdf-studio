define(['jquery', 'Magento_Ui/js/modal/confirm', 'mage/translate'], function ($, confirm, $t) {
    'use strict';

    return function (config, root) {
        var list = root.querySelector('[data-print-list]'),
            link = root.querySelector('[data-refresh]'),
            until = Date.now() + 900000;

        $(root).on('submit', '[data-confirm-action]', function (event) {
            var form = this;
            event.preventDefault();
            confirm({
                title: $t('Print jobs'),
                content: form.getAttribute('data-confirm-action'),
                actions: {confirm: function () { form.submit(); }}
            });
        });

        function schedule() {
            if (list.querySelector('[data-active]') && Date.now() < until && root.isConnected) {
                window.setTimeout(refresh, 12000);
            }
        }

        function refresh() {
            if (!root.isConnected) {
                return;
            }
            if (document.hidden || list.contains(document.activeElement)) {
                schedule();
                return;
            }
            $.ajax({url: link.href, dataType: 'html', global: false, timeout: 15000}).done(function (html) {
                var page = new DOMParser().parseFromString(html, 'text/html');
                if (!page.querySelector('[data-print-list]')) {
                    link.textContent = $t('Refresh to reconnect');
                    return;
                }
                ['[data-print-list]', '[data-print-events]'].forEach(function (selector) {
                    var current = root.querySelector(selector), next = page.querySelector(selector);
                    if (next && !current.contains(document.activeElement) && current.innerHTML !== next.innerHTML) {
                        current.replaceChildren.apply(current, Array.from(next.childNodes));
                    }
                });
                schedule();
            }).fail(function () {
                link.textContent = $t('Refresh to reconnect');
            });
        }

        schedule();
    };
});
