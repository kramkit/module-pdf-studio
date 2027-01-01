define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    function text(tag, value, className) {
        return $('<' + tag + '>').text(value).addClass(className || '');
    }

    function format(message, values) {
        return $t(message).replace(/%([1-9])/g, function (mark, index) { return values[Number(index) - 1]; });
    }

    function scope(store) {
        return store ? format('Store %1', [store]) : $t('All store views');
    }

    return function (options) {
        var panel = $('<section class="kkpdf-card kkpdf-brand-kits">').appendTo(options.host);
        panel.append(text('h3', $t('Brand Kits')));
        if (!options.canPublish) {
            panel.append(text('p', $t('You need permission to publish profiles to manage Brand Kits.')));
            return function () {};
        }
        if (!options.profiles.length) {
            panel.append(text('p', $t('Save a source profile and publish recipient profiles to create a Brand Kit.')));
            return function () {};
        }
        panel.append(text('p', $t('Use a saved profile’s brand, stationery and footer across profiles in its store scope.'), 'kkpdf-help'));
        var profiles = new Map(options.profiles.map(function (profile) { return [String(profile.id), profile]; }));
        var source = $('<select>').append($('<option>').val('').text($t('Select a profile')));
        panel.append($('<label>').append(text('span', $t('Source profile')), source));
        profiles.forEach(function (profile) {
            source.append($('<option>').val(profile.id).text(format('%1 · Revision %2 · %3', [
                profile.config.name, profile.revision, scope(profile.config.store_id)
            ])));
        });
        var recipientList = $('<fieldset class="kkpdf-brand-recipients">').hide().appendTo(panel);
        recipientList.append(text('legend', $t('Recipient profiles')));
        var recipients = $('<div>').appendTo(recipientList);
        var assets = $('<div class="kkpdf-actions">').hide().appendTo(panel);
        var background = $('<input type="checkbox">'), layers = $('<input type="checkbox">');
        assets.append($('<label>').append(background, text('span', $t('Replace PDF background'))),
            $('<label>').append(layers, text('span', $t('Replace Canvas layers'))));
        var reviewButton = $('<button type="button">').text($t('Review changes')).prop('disabled', true).appendTo(panel);
        var status = $('<p class="kkpdf-help" role="status">').appendTo(panel);
        var review = $('<div class="kkpdf-brand-review">').appendTo(panel);
        var proof = $('<div class="kkpdf-brand-proof">').appendTo(panel);
        var generation = 0, proofRequest, proofUrls = [], publishing = false, limit = 0;

        function releaseProof() {
            if (proofRequest) { proofRequest.abort(); proofRequest = null; }
            proof.empty();
            proofUrls.forEach(function (url) { URL.revokeObjectURL(url); });
            proofUrls = [];
        }

        function invalidate() {
            generation++;
            review.empty();
            status.empty();
            releaseProof();
        }

        function isCurrent(expected) {
            return generation === expected && panel[0].isConnected;
        }

        function selected() {
            return recipients.find('input:checked').map(function () { return Number(this.value); }).get();
        }

        function updateReviewButton() {
            var count = selected().length;
            reviewButton.prop('disabled', count === 0 || count > limit);
            if (count > limit) { status.text(format('Select up to %1 recipient profiles.', [limit])); }
        }

        source.on('change', function () {
            invalidate();
            recipients.empty();
            recipientList.hide();
            assets.hide();
            reviewButton.prop('disabled', true);
            var profile = profiles.get(this.value);
            if (!profile) { return; }
            var expected = generation;
            options.request(options.url, {mode: 'links', source_id: profile.id}).done(function (result) {
                if (!isCurrent(expected)) { return; }
                limit = result.limit;
                var links = new Map(result.links.map(function (link) { return [link.recipient_profile_id, link]; }));
                profiles.forEach(function (candidate) {
                    if (candidate.id === profile.id || candidate.config.store_id !== profile.config.store_id) { return; }
                    var link = links.get(candidate.id);
                    var draft = candidate.revision !== candidate.published;
                    var label = format('%1 · Revision %2', [candidate.config.name, candidate.revision]);
                    if (link) { label += ' · ' + format('Linked to source revision %1', [link.source_revision]); }
                    if (draft) { label += ' · ' + $t(candidate.published ? 'Pending draft' : 'Awaiting publication'); }
                    var checkbox = $('<input type="checkbox">').val(candidate.id)
                        .prop('checked', !!link && !draft).prop('disabled', draft);
                    recipients.append($('<label class="kkpdf-brand-recipient">').append(checkbox, text('span', label)));
                });
                if (!recipients.children().length) {
                    status.text($t('Publish a recipient profile in this store scope to use this Brand Kit.'));
                    return;
                }
                background.prop('checked', result.links.length > 0 && result.links.every(function (link) {
                    return link.include_background === 1;
                }));
                layers.prop('checked', result.links.length > 0 && result.links.every(function (link) {
                    return link.include_layers === 1;
                }));
                recipientList.show();
                assets.show();
                updateReviewButton();
            }).fail(function (xhr) {
                if (isCurrent(expected)) { status.text(options.error(xhr, 'Brand Kit recipients could not be loaded.')); }
            });
        });

        recipientList.add(assets).on('change', 'input', function () {
            invalidate();
            updateReviewButton();
        });

        function pdf(config, signal) {
            return fetch(options.preview, {
                method: 'POST', credentials: 'same-origin', signal: signal,
                headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
                body: $.param({form_key: window.FORM_KEY || options.formKey, format: 'pdf', config: JSON.stringify(config)})
            }).then(function (response) {
                var mime = response.headers.get('Content-Type') || '';
                if (response.ok && /^application\/pdf\b/i.test(mime)) { return response.blob(); }
                if (/\bjson\b/i.test(mime)) {
                    return response.json().then(function (result) {
                        throw new Error(result.error || $t('Could not generate the preview.'));
                    });
                }
                throw new Error($t('Could not generate the preview.'));
            });
        }

        function compare(token, recipient, expected) {
            releaseProof();
            var controller = proofRequest = new AbortController();
            proof.append(text('h4', recipient.name), text('p', $t('Rendering sample PDFs…'), 'kkpdf-help'));
            options.request(options.url, {mode: 'proof', token: token, recipient_id: recipient.id}).done(function (result) {
                if (controller.signal.aborted || !isCurrent(expected)) { return; }
                Promise.all([pdf(result.before, controller.signal), pdf(result.after, controller.signal)])
                    .then(function (blobs) {
                        if (controller.signal.aborted || !isCurrent(expected)) { return; }
                        proof.empty().append(text('h4', recipient.name));
                        var comparison = $('<div class="kkpdf-brand-comparison">').appendTo(proof);
                        blobs.forEach(function (blob, index) {
                            var name = index === 0 ? $t('Before') : $t('After');
                            var url = URL.createObjectURL(blob);
                            proofUrls.push(url);
                            comparison.append($('<div>').append(text('h5', name), $('<iframe>').attr({title: name, src: url})));
                        });
                        proof.append($('<button type="button" class="kkpdf-quiet">').text($t('Close comparison'))
                            .on('click', releaseProof));
                    }).catch(function (error) {
                        if (!controller.signal.aborted && isCurrent(expected)) { proof.text(error.message); }
                    });
            }).fail(function (xhr) {
                if (!controller.signal.aborted && isCurrent(expected)) {
                    proof.text(options.error(xhr, 'The comparison could not be loaded.'));
                }
            });
        }

        function showReview(result, expected) {
            var plan = result.plan;
            review.empty().append(text('h4', format('Review %1 · Source revision %2', [plan.source_name, plan.source_revision])));
            var list = $('<ul>').appendTo(review);
            var counts = {publish: 0, link: 0, unchanged: 0};
            plan.recipients.forEach(function (recipient) {
                counts[recipient.status]++;
                var detail = recipient.status === 'publish'
                    ? format('Publish revision %1 → %2', [recipient.revision, recipient.next_revision])
                    : format(recipient.status === 'link' ? 'Update link at revision %1' : 'Already linked at revision %1',
                        [recipient.revision]);
                var row = $('<li>').append(text('strong', recipient.name), text('span', ' · ' + detail)).appendTo(list);
                if (recipient.previous_link && recipient.previous_link.source_profile_id !== plan.source_id) {
                    var previous = profiles.get(String(recipient.previous_link.source_profile_id));
                    row.append(text('span', ' · ' + format('Replaces link to %1 · Revision %2', [
                        previous ? previous.config.name : recipient.previous_link.source_profile_id,
                        recipient.previous_link.source_revision
                    ])));
                }
                if (recipient.status === 'publish') {
                    row.append($('<button type="button" class="kkpdf-quiet">').text($t('Compare PDFs'))
                        .on('click', function () { compare(result.token, recipient, expected); }));
                }
            });
            if (!counts.publish && !counts.link) { return; }
            $('<button type="button" class="action-primary">').text($t('Apply reviewed Brand Kit')).appendTo(review)
                .on('click', function () {
                    if (publishing) { return; }
                    if (options.saving()) {
                        status.text($t('Wait for the current profile save to finish before applying the Brand Kit.'));
                        return;
                    }
                    if (options.dirty()) {
                        status.text($t('Save or discard the open profile changes before applying the Brand Kit.'));
                        return;
                    }
                    if (!window.confirm(format('Publish changes to %1 profiles and update %2 links?', [
                        counts.publish, counts.publish + counts.link
                    ]))) { return; }
                    publishing = true;
                    var controls = panel.find(':input:enabled').prop('disabled', true);
                    status.text($t('Applying reviewed Brand Kit…'));
                    options.lock(true);
                    options.request(options.url, {mode: 'publish', token: result.token, confirmed: '1'}).done(function () {
                        options.refresh();
                    }).fail(function (xhr) {
                        invalidate();
                        status.text(options.error(xhr, 'Brand Kit changes could not be applied. Review them again.'));
                    }).always(function () {
                        publishing = false;
                        controls.prop('disabled', false);
                        options.lock(false);
                    });
                });
        }

        reviewButton.on('click', function () {
            invalidate();
            var profile = profiles.get(source.val()), expected = generation;
            if (!profile) { return; }
            reviewButton.prop('disabled', true);
            options.request(options.url, {
                mode: 'review', source_id: profile.id, source_revision: profile.revision,
                recipients: JSON.stringify(selected()), include_background: Number(background.prop('checked')),
                include_layers: Number(layers.prop('checked'))
            }).done(function (result) {
                if (isCurrent(expected)) { showReview(result, expected); }
            }).fail(function (xhr) {
                if (isCurrent(expected)) { status.text(options.error(xhr, 'Brand Kit changes could not be reviewed.')); }
            }).always(function () {
                if (isCurrent(expected)) { updateReviewButton(); }
            });
        });

        return invalidate;
    };
});
