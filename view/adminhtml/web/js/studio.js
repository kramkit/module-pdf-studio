define([
    'jquery',
    'mage/translate',
    'KramKit_PdfStudio/js/model',
    'KramKit_PdfStudio/js/preview',
    'KramKit_PdfStudio/js/stationery',
    'KramKit_PdfStudio/js/canvas',
    'KramKit_PdfStudio/js/fields',
    'KramKit_PdfStudio/js/labels',
    'KramKit_PdfStudio/js/source',
    'KramKit_PdfStudio/js/dispatch',
    'KramKit_PdfStudio/js/inserts',
    'KramKit_PdfStudio/js/recipes',
    'KramKit_PdfStudio/js/brochure',
    'KramKit_PdfStudio/js/proof',
    'KramKit_PdfStudio/js/records',
    'KramKit_PdfStudio/js/brands',
], function ($, $t, model, drawPaper, stationery, canvas, fieldsEditor, labelsEditor, layouts, dispatch, inserts, recipes, brochure, proof, records, brands) {
    'use strict';

    return function (data, element) {
        var root = $(element).empty().removeAttr('aria-busy');
        var current = null, config, history, saved, canvasSession, saveTimer, saving = false;
        var pendingRoute, pendingInvoice, pendingRevision, previewVersion = 0;
        var active = data.profilesFirst ? 'profiles' : 'design';
        var selected = 'identity', busy = false, previewBusy = false, showHidden = false;
        var types = data.types, themes = data.themes, columns = data.columns;
        var catalogTypes = ['product', 'catalog'];
        var noMoney = ['gift', 'packing', 'pick', 'return', 'shipment', 'terms'];
        var tabs = {
            design: 'Design', collections: 'Collections', brands: 'Brand Kits', stationery: 'Stationery', canvas: 'Canvas', content: 'Content',
            fields: 'Data & tax', labels: 'Labels', source: 'HTML / CSS', routing: 'Routing', profiles: 'Profiles',
        };
        var previewPage = 'first';
        var limits = {
            name: 100, title: 100, brand: 120, address: 500, intro: 1000, body: 20000,
            watermark: 40, footer: 180, footer_2: 180, footer_3: 180, footer_4: 180,
            filename: 110, country: 2, payment_method: 80, attribute: 60,
            heading: 120, text: 2000,
        };
        var ranges = Object.assign(
            { width: [80, 500], height: [80, 500], margin: [6, 30], size: [8, 13], priority: [0, 999] },
            stationery.ranges
        );
        var stationeryLabels = {
            stationery: 'Edge treatment', stationery_accent: 'Stationery color',
            stationery_weight: 'Edge thickness (mm)', header_layout: 'Header arrangement',
            header_background: 'Header background', header_inset: 'Header inset (mm)', header_rule: 'Header divider',
            logo_width: 'Maximum logo width (mm)', logo_placement: 'Logo placement', logo_alignment: 'Logo alignment',
            running_header: 'Continuation heading', running_style: 'Heading treatment',
            footer_style: 'Footer treatment', footer_alignment: 'Footer text alignment',
        };
        var textFields = {
            name: ['Profile name', 'design'],
            title: ['Document title', 'design'],
            filename: ['Filename', 'design'],
            brand: ['Brand name', 'design'],
            address: ['Business address', 'design'],
            footer: ['Footer', 'stationery'],
            footer_2: ['Footer block 2', 'stationery'],
            footer_3: ['Footer block 3', 'stationery'],
            footer_4: ['Footer block 4', 'stationery'],
            watermark: ['Watermark', 'design'],
            intro: ['Introduction', 'content'],
            body: ['Closing text', 'content'],
        };

        function el(tag, text, cls) {
            return $('<' + tag + '>').text(text == null ? '' : text).addClass(cls || '');
        }

        function button(label, fn, cls) {
            return el('button', $t(label), cls).attr('type', 'button').on('click', fn);
        }

        function options(values) {
            var select = $('<select>');
            $.each(values, function (key, label) {
                select.append($('<option>').val(key).text(label));
            });
            return select;
        }

        function dictionary(values) {
            var output = {};
            $.each(values, function (key, label) {
                output[key] = $t(label);
            });
            return output;
        }

        function focus(key) {
            var target = root.find('[data-focus]').filter(function () {
                return this.dataset.focus === String(key);
            }).first();
            if (target.length && !target.prop('disabled')) {
                target.trigger('focus');
                return true;
            }
            return false;
        }

        function message(text, error) {
            feedback.toggleClass('is-error', !!error).text(text);
        }

        function dirty() {
            return !model.equal(config, saved);
        }

        function inlineFields() {
            return root.find('.kkpdf-inline, .kkpdf-canvas-inline-text');
        }

        function cancelRevision() {
            var xhr = pendingRevision;
            pendingRevision = null;
            if (xhr) { xhr.abort(); }
        }

        function state() {
            var label = current
                ? $t('Saved revision %1').replace('%1', current.revision) +
                    (current.published
                        ? ' · ' + $t('Published revision %1').replace('%1', current.published)
                        : ' · ' + $t('Draft only'))
                : $t('New profile');
            status.text(label + (dirty() ? ' · ' + $t('Unsaved changes') : ''));
            undo.prop('disabled', busy || !history.canUndo());
            redo.prop('disabled', busy || !history.canRedo());
            saveDraft.prop('disabled', busy || saving);
            clearTimeout(saveTimer);
            if (automatic.prop('checked') && !busy && !saving && dirty()) {
                saveTimer = setTimeout(autosave, 5000);
            }
            publish.prop('disabled', busy || saving || !data.canPublish);
            unpublish.prop('disabled', busy || saving || !data.canPublish || !current || !current.published);
            picker.prop('disabled', busy || saving);
        }

        function lockEditor(locked) {
            busy = locked;
            pane.add(tablist).attr('inert', locked ? '' : null);
            state();
        }

        function changed(change, rerender, group) {
            if (busy || !history.update(function (next) {
                change(next);
                model.columnStyle.prune(next, model.tableColumns(next));
            }, group)) {
                return;
            }
            config = history.value();
            message('');
            validation.empty();
            clearPreviewResults();
            rerender ? render() : updatePreview();
            state();
        }

        function step(direction) {
            if (busy) {
                return;
            }
            var control = document.activeElement && document.activeElement.dataset.focus;
            config = history[direction]();
            message('');
            validation.empty();
            clearPreviewResults();
            clampSelection();
            render();
            state();
            if (control && !focus(control)) {
                focus(direction === 'undo' ? 'redo' : 'undo');
            }
        }

        var hero = el('header', '', 'kkpdf-hero').appendTo(root);
        var heading = el('div', '', 'kkpdf-heading').appendTo(hero);
        heading.append(el('h1', $t('PDF Studio')));
        var status = el('p', '', 'kkpdf-status').appendTo(heading);
        if (data.urls.jobs) {
            heading.append(el('a', $t('Print jobs & history'), 'kkpdf-jobs-link').attr('href', data.urls.jobs));
        }
        var actions = el('div', '', 'kkpdf-actions').appendTo(hero);
        var expand = button('Full screen', function () {
            var expanded = !root.hasClass('kkpdf-expanded');
            root.toggleClass('kkpdf-expanded', expanded);
            expand.attr('aria-pressed', String(expanded)).text(expanded ? $t('Exit full screen') : $t('Full screen'));
            root.scrollTop(0);
        }, 'kkpdf-quiet').attr('aria-pressed', 'false').appendTo(actions);
        var automatic = $('<input type="checkbox">').on('change', state);
        el('label', '', 'kkpdf-autosave').append(automatic, $t('Auto-save drafts')).appendTo(actions);
        var undo = button('Undo', function () { step('undo'); }, 'kkpdf-quiet')
            .attr({ 'data-focus': 'undo', 'aria-keyshortcuts': 'Control+Z Meta+Z' }).appendTo(actions);
        var redo = button('Redo', function () { step('redo'); }, 'kkpdf-quiet')
            .attr({ 'data-focus': 'redo', 'aria-keyshortcuts': 'Control+Shift+Z Meta+Shift+Z Control+Y' }).appendTo(actions);
        var saveDraft = button('Save draft', function () { save('draft'); })
            .attr('aria-keyshortcuts', 'Control+S Meta+S').appendTo(actions);
        var publish = button('Publish', function () { save('publish'); }, 'kkpdf-primary').appendTo(actions);
        var feedback = el('div', '', 'kkpdf-feedback').attr('role', 'status').appendTo(root);
        var validation = el('div', '', 'kkpdf-validation').attr('role', 'alert').appendTo(root);
        var workspace = el('div', '', 'kkpdf-workspace').appendTo(root);
        var editor = el('section', '', 'kkpdf-editor').attr('aria-label', $t('Profile editor')).appendTo(workspace);
        var profileBar = el('div', '', 'kkpdf-profile-bar').appendTo(editor);
        profileBar.append(el('label', $t('Document profile')).attr('for', 'kkpdf-profile'));
        var picker = $('<select>').attr('id', 'kkpdf-profile').appendTo(profileBar);
        var tablist = el('div', '', 'kkpdf-tabs').attr({ role: 'tablist', 'aria-label': $t('Editor workspaces') })
            .attr('aria-orientation', 'vertical').prependTo(workspace);
        var quick = el('div', '', 'kkpdf-quick').appendTo(editor);
        var pane = el('div', '', 'kkpdf-pane').attr({ role: 'tabpanel', id: 'kkpdf-pane', tabindex: 0 })
            .appendTo(editor);
        $.each(tabs, function (id, label) {
            button(label, function () { openTab(id); })
                .attr({ role: 'tab', id: 'kkpdf-tab-' + id, 'aria-controls': 'kkpdf-pane', 'data-tab': id })
                .appendTo(tablist);
        });
        tablist.on('keydown', '[role=tab]', function (event) {
            var keys = Object.keys(tabs).filter(allowedTab);
            var i = keys.indexOf(this.dataset.tab);
            var next = { ArrowLeft: (i + keys.length - 1) % keys.length, ArrowRight: (i + 1) % keys.length,
                ArrowUp: (i + keys.length - 1) % keys.length, ArrowDown: (i + 1) % keys.length,
                Home: 0, End: keys.length - 1 }[event.key];
            if (next != null) {
                event.preventDefault();
                openTab(keys[next]);
                tablist.find('[data-tab=' + keys[next] + ']').trigger('focus');
            }
        });
        var unpublish = button('Unpublish', function () { save('disable'); });
        var preview = el('section', '', 'kkpdf-preview').attr('aria-labelledby', 'kkpdf-preview-title')
            .appendTo(workspace);
        var previewHead = el('div', '', 'kkpdf-preview-head').appendTo(preview);
        var previewHeading = el('div').appendTo(previewHead);
        previewHeading.append(el('h2', $t('Page preview')).attr('id', 'kkpdf-preview-title'));
        var dimensions = el('p', '', 'kkpdf-dimensions').appendTo(previewHeading);
        var pdfButton = button('Open PDF', function () { openDocument('pdf'); }, 'kkpdf-primary').appendTo(previewHead);
        var previewControls = el('div', '', 'kkpdf-preview-controls').appendTo(preview);
        var source = options(dictionary({ sample: 'Sample data', record: 'Specific record' }))
            .attr('aria-label', $t('PDF preview source')).appendTo(previewControls);
        var entityId = $('<input>', { type: 'number', min: 1, step: 1, placeholder: $t('Internal entity ID') })
            .attr('aria-label', $t('Internal entity ID')).hide().appendTo(previewControls);
        var routeButton = button('Check routing', inspect).hide().appendTo(previewControls);
        var hiddenButton = button('Show hidden sections', function () {
            showHidden = !showHidden;
            hiddenButton.attr('aria-pressed', String(showHidden));
            updatePreview();
        }, 'kkpdf-quiet').attr('aria-pressed', 'false').appendTo(previewControls);
        var pagePicker = el('div', '', 'kkpdf-preview-pages')
            .attr({ role: 'group', 'aria-label': $t('Page to preview') }).appendTo(previewControls);
        $.each({ first: 'First page', continuation: 'Continuation' }, function (page, label) {
            button(label, function () {
                previewPage = page;
                updatePreview();
            }).attr('data-page', page).appendTo(pagePicker);
        });
        var routeResult = el('p', '', 'kkpdf-route-result').attr('role', 'status').appendTo(preview);
        var exportResult = el('p', '', 'kkpdf-route-result').attr('role', 'status').appendTo(preview);
        var paperNotice = el('p', '', 'kkpdf-proof-hint').appendTo(preview);
        var invoiceActions = el('details', '', 'kkpdf-invoice-actions').appendTo(preview);
        var invoiceSummary = el('summary', $t('E-invoice previews')).appendTo(invoiceActions);
        var invoiceBody = el('div').appendTo(invoiceActions);
        var invoiceHelp = el('p').appendTo(invoiceBody);
        var invoiceButtons = el('div', '', 'kkpdf-actions').appendTo(invoiceBody);
        var reviewButton = button('Check invoice data', checkInvoice, 'kkpdf-primary').appendTo(invoiceButtons);
        [
            ['xrechnung', 'Download XRechnung XML'],
            ['facturx', 'Open Factur-X PDF'],
            ['facturx_xml', 'Download Factur-X XML'],
        ].forEach(function (format) {
            button(format[1], function () { openDocument(format[0]); }).appendTo(invoiceButtons);
        });
        var peppol = el('div', '', 'kkpdf-actions').appendTo(invoiceBody);
        if (data.peppol && data.canInvoice) {
            if (data.peppol.preview) {
                button('Preview Peppol UBL', function () {
                    var id = readEntity();
                    if (!id) { return; }
                    var post = $('<form method="post">').attr('action', data.peppol.preview).appendTo(root);
                    $.each({kind: config.type, entity_id: id, operation: 'preview', form_key: window.FORM_KEY || data.formKey},
                        function (key, value) { $('<input type="hidden">').attr('name', key).val(value).appendTo(post); });
                    post[0].submit();
                    post.remove();
                }).appendTo(peppol);
            }
            if (data.peppol.queue) {
                button('Review Peppol status', function () {
                    var id = readEntity();
                    if (!id) { return; }
                    var url = new URL(data.peppol.queue, window.location.href);
                    url.searchParams.set('kind', config.type);
                    url.searchParams.set('source_id', id);
                    window.open(url.href, '_blank', 'noopener,noreferrer');
                }).appendTo(peppol);
            }
        }
        var invoiceReview = el('div', '', 'kkpdf-review').attr('role', 'status').appendTo(invoiceBody);
        invoiceBody.append(el('p', $t('Factur-X locks the seller identity, required buyer and payment details, tax columns, and totals to the embedded XML. The watermark appears as footer text. Custom source, canvas layers, detachable labels, backgrounds and inserts are excluded from the hybrid document.')));
        invoiceBody.append(el('a', $t('E-invoice settings')).attr('href', data.urls.settings));
        var sheet = el('div', '', 'kkpdf-sheet').appendTo(el('div', '', 'kkpdf-stage').appendTo(preview));
        preview.append(el('p', $t('The page below uses sample data. Open PDF to verify the rendered document.'),
            'kkpdf-preview-note').insertBefore(sheet.parent()));

        var sampleButton = el('button', $t('Render here'), 'kkpdf-render').attr('type', 'button').insertAfter(source);
        var sampleStatus = el('p', '', 'kkpdf-route-result').attr('role', 'status').insertAfter(exportResult);
        var recordTools = records({
            source: source, id: entityId, controls: previewControls, lookup: data.urls.lookup, preview: data.urls.preview,
            request: request, error: errorText, profile: function () { return config; },
            update: function () { updateProof(); }, validate: function () { return validate('preview'); },
        });
        var updateProof = proof(preview, sampleButton, sampleStatus, {
            url: data.urls.preview, formKey: data.formKey, context: recordTools.context,
            profile: function () { return config; },
            validate: function () { return !!recordTools.context() && validate('preview'); },
            valid: function () { return validate('preview', false); },
            visibility: function (visible) {
                workspace.toggleClass('kkpdf-proof-open', visible);
                preview.toggle(visible || !workspace.hasClass('kkpdf-wide'));
            },
        });

        var heldSection;
        sheet.on('dragstart', '[data-region]', function (event) {
            heldSection = Number(this.dataset.region);
            event.originalEvent.dataTransfer.setData('text/plain', String(heldSection));
        }).on('dragover', '[data-region]', function (event) {
            if (heldSection === undefined) { return; }
            event.preventDefault();
            $(this).addClass('is-target');
        }).on('dragleave', '[data-region]', function () {
            $(this).removeClass('is-target');
        }).on('drop', '[data-region]', function (event) {
            if (heldSection === undefined) { return; }
            event.preventDefault();
            var from = heldSection, to = Number(this.dataset.region);
            heldSection = undefined;
            $(this).removeClass('is-target');
            if (from === to) { return; }
            selected = to;
            changed(function (next) { model.move(next.sections, from, to); }, true);
        }).on('dragend', function () {
            heldSection = undefined;
            sheet.find('.is-target').removeClass('is-target');
        });
        sheet.on('dblclick', '[data-region]', function (event) {
            var index = Number(this.dataset.region), section = config.sections[index];
            var field = ['intro', 'body'].indexOf(section.kind) >= 0 ? section.kind : '';
            if (busy || !field && !model.isCustom(section) || section.kind === 'divider' || $(event.target).is('textarea')) { return; }
            var key = field || ($(event.target).is('strong') ? 'heading' : 'text');
            var old = field ? config[key] : section[key], cancelled = false;
            var input = $('<textarea class="kkpdf-inline">').attr({'aria-label': $t('Edit text'), maxlength: limits[key]})
                .prop('defaultValue', old).on('keydown', function (e) {
                    if (e.originalEvent && e.originalEvent.isComposing) { return; }
                    if (e.key === 'Escape' || (e.key === 'Enter' && (e.ctrlKey || e.metaKey))) {
                        e.preventDefault();
                        e.stopPropagation();
                        cancelled = e.key === 'Escape';
                        this.blur();
                    } else if ((e.ctrlKey || e.metaKey) && /^[zy]$/i.test(e.key)) {
                        e.stopPropagation();
                    }
                }).one('blur', function () {
                    var value = this.value;
                    if (cancelled || value === old) { updatePreview(); return; }
                    selected = index;
                    changed(function (next) { (field ? next : next.sections[index])[key] = value; }, true);
                });
            $(this).empty().attr('draggable', 'false').append(input);
            input.trigger('focus').trigger('select');
        });

        function setPreviewSource() {
            recordTools.refresh();
            updateProof();
            var record = source.val() === 'record';
            var credit = config.type === 'creditmemo';
            entityId.toggle(record);
            peppol.toggle(record && !!data.peppol && data.canInvoice);
            routeButton.toggle(record);
            invoiceButtons.find('button').prop('disabled', previewBusy || (record && !data.canInvoice));
            invoiceSummary.text(credit ? $t('Electronic credit memo previews') : $t('E-invoice previews'));
            reviewButton.text(credit ? $t('Check credit memo data') : $t('Check invoice data'));
            invoiceHelp.text(record
                ? data.canInvoice
                    ? credit
                        ? $t('Preview a specific credit memo. Configure the seller details and buyer reference in delivery settings.')
                        : $t('Preview a specific invoice. Configure the seller details and buyer reference in delivery settings.')
                    : $t('Your role can preview sample electronic documents. Specific records require e-invoice access.')
                : credit ? $t('Preview with synthetic credit memo data. No document is published or sent.')
                    : $t('Preview with synthetic invoice data. No document is published or sent.'));
        }

        source.on('change', function () {
            clearPreviewResults();
            setPreviewSource();
        });
        entityId.on('input', function () {
            clearPreviewResults();
            setPreviewSource();
        });

        function clearPreviewResults() {
            previewVersion++;
            var route = pendingRoute, invoice = pendingInvoice;
            pendingRoute = pendingInvoice = null;
            if (route) { route.abort(); }
            if (invoice) { previewBusy = false; invoice.abort(); }
            routeButton.prop('disabled', false);
            routeResult.empty();
            invoiceReview.empty();
            exportResult.empty();
        }

        function request(url, values) {
            return $.ajax({
                url: url,
                method: 'POST',
                dataType: 'json',
                data: $.extend({ form_key: window.FORM_KEY || data.formKey }, values),
            });
        }

        function errorText(xhr, fallback) {
            return (xhr.responseJSON && xhr.responseJSON.error) || $t(fallback);
        }

        function refreshPicker() {
            picker.empty().append($('<option>').val('new').text($t('New profile')));
            data.profiles.forEach(function (profile) {
                picker.append($('<option>').val(profile.id)
                    .text(profile.config.name + ' · ' + $t(profile.published ? 'Published' : 'Draft')));
            });
            picker.val(current ? String(current.id) : 'new');
        }

        function load(profile, next, unsaved) {
            cancelRevision();
            updateProof.close();
            recordTools.reset();
            clearPreviewResults();
            canvasSession = {};
            current = profile;
            history = model.history(next || (current ? current.config : data.defaults.order));
            config = history.value();
            saved = unsaved ? null : model.copy(config);
            selected = 'identity';
            previewPage = 'first';
            source.val('sample');
            entityId.val('');
            validation.empty();
            message('');
            invoiceActions.prop('open', false);
            refreshPicker();
            render();
            state();
        }

        picker.on('change', function () {
            if (busy || saving) { refreshPicker(); return; }
            if (dirty() && !window.confirm($t('Discard unsaved changes?'))) {
                refreshPicker();
                return;
            }
            var id = this.value;
            var profile = data.profiles.find(function (p) { return String(p.id) === id; }) || null;
            if (!profile || !profile.loadRevision) {
                load(profile);
                return;
            }
            cancelRevision();
            lockEditor(true);
            request(data.urls.history, {id: profile.id, revision: profile.revision}).done(function (result) {
                profile.config = result.config;
                profile.loadRevision = false;
                load(profile);
            }).fail(function (xhr) {
                refreshPicker();
                message(errorText(xhr, 'The revision could not be loaded.'), true);
            }).always(function () {
                lockEditor(false);
            });
        });

        function readEntity() {
            if (source.val() !== 'record') {
                return '';
            }
            var id = entityId.val();
            if (!/^\d+$/.test(id) || Number(id) < 1) {
                exportResult.text($t('Enter a valid internal entity ID.'));
                entityId.trigger('focus');
                return null;
            }
            return id;
        }

        function inspect() {
            var id = readEntity();
            if (!id || pendingRoute || !validate('preview')) {
                return;
            }
            routeButton.prop('disabled', true);
            var xhr = pendingRoute = request(data.urls.preview, {
                config: JSON.stringify(config), id: current ? current.id : 0, entity_id: id, inspect: 1,
            });
            xhr.done(function (response) {
                if (pendingRoute === xhr) { routeResult.text(response.message || response.error); }
            }).fail(function (result) {
                if (pendingRoute === xhr) { routeResult.text(errorText(result, 'Could not check the record.')); }
            }).always(function () {
                if (pendingRoute === xhr) {
                    pendingRoute = null;
                    routeButton.prop('disabled', false);
                }
            });
        }

        function checkInvoice() {
            if (previewBusy || !validate('preview')) {
                return;
            }
            var id = readEntity();
            if (id === null) {
                return;
            }
            previewBusy = true;
            setPreviewSource();
            invoiceReview.text(config.type === 'creditmemo'
                ? $t('Checking credit memo fields and amounts…') : $t('Checking invoice fields and amounts…'));
            var xhr = pendingInvoice = request(data.urls.preview, {
                config: JSON.stringify(config), entity_id: id, format: 'preflight',
            });
            xhr.done(function (result) {
                if (pendingInvoice !== xhr) {
                    return;
                }
                invoiceReview.empty().append(el('strong', $t('Reconciled amounts') + ' · ' + result.currency));
                var amounts = el('div', '', 'kkpdf-review-amounts').appendTo(invoiceReview);
                result.amounts.forEach(function (item) {
                    el('div').append(el('span', item.label), el('strong', item.value)).appendTo(amounts);
                });
                result.taxes.forEach(function (line) { invoiceReview.append(el('div', line)); });
                result.checks.forEach(function (entry) {
                    el('div', '', 'kkpdf-check').attr('data-state', entry.status)
                        .append(el('strong', entry.format), el('span', entry.message)).appendTo(invoiceReview);
                });
                if (result.warning) {
                    invoiceReview.append(el('div', result.warning, 'kkpdf-review-warning'));
                }
                invoiceReview.append(el('small', $t('Local data check only. Verify the generated files with your recipient’s validator.')));
            }).fail(function (result) {
                if (pendingInvoice === xhr) {
                    invoiceReview.text(errorText(result, 'Could not check the record.'));
                }
            }).always(function () {
                if (pendingInvoice === xhr) {
                    pendingInvoice = null;
                    previewBusy = false;
                    setPreviewSource();
                }
            });
        }

        function openDocument(format) {
            if (previewBusy || !validate('preview')) {
                return;
            }
            var entity = readEntity();
            if (entity === null) {
                return;
            }
            var download = format === 'xrechnung' || format === 'facturx_xml';
            var tab = download ? null : window.open('', '_blank');
            if (!download && !tab) {
                exportResult.text($t('Allow pop-ups to open the PDF preview.'));
                return;
            }
            if (tab) {
                tab.opener = null;
            }
            previewBusy = true;
            pdfButton.prop('disabled', true);
            setPreviewSource();
            exportResult.text($t('Generating preview…'));
            var version = previewVersion;
            function showResult(text) {
                if (previewVersion === version) { exportResult.text(text); }
            }
            var xhr = new XMLHttpRequest();
            xhr.open('POST', data.urls.preview);
            xhr.responseType = 'blob';
            xhr.timeout = 45000;
            xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
            function done() {
                previewBusy = false;
                pdfButton.prop('disabled', false);
                setPreviewSource();
            }
            function failed() {
                if (tab) {
                    tab.close();
                }
                showResult($t('Could not generate the preview.'));
                done();
            }
            xhr.onload = function () {
                var contentType = xhr.getResponseHeader('Content-Type') || '';
                if (xhr.status >= 200 && xhr.status < 300 &&
                    (download ? /(?:\/|\+)xml\b/i.test(contentType) : /application\/pdf\b/i.test(contentType))) {
                    var url = URL.createObjectURL(xhr.response);
                    if (download) {
                        var link = $('<a>').attr({
                            href: url, download: format === 'xrechnung' ? 'xrechnung.xml' : 'factur-x.xml',
                        }).appendTo(root);
                        link[0].click();
                        link.remove();
                    } else {
                        tab.location.href = url;
                    }
                    setTimeout(function () { URL.revokeObjectURL(url); }, 300000);
                    showResult(download ? $t('XML preview downloaded.') : $t('PDF preview opened.'));
                    done();
                } else {
                    failed();
                    if (contentType.indexOf('json') >= 0 && xhr.response) {
                        xhr.response.text().then(function (value) {
                            try {
                                var response = JSON.parse(value);
                                if (response.error) {
                                    showResult(response.error);
                                }
                            } catch (ignore) {
                                // Keep the preview error already displayed above.
                            }
                        });
                    }
                }
            };
            xhr.onerror = xhr.ontimeout = failed;
            xhr.send($.param({
                form_key: window.FORM_KEY || data.formKey,
                config: JSON.stringify(config), entity_id: entity, format: format,
                scenario: format === 'pdf' ? recordTools.scenario() : '',
            }));
        }

        // A draft write can finish while the operator keeps editing. Preserve newer local edits.
        function autosave() {
            if (busy || saving || !automatic.prop('checked') || !dirty() || issues('draft').length) { return; }
            var session = canvasSession, snapshot = config;
            saving = true;
            state();
            request(data.urls.save, {
                id: current ? current.id : 0, revision: current ? current.revision : 0,
                config: JSON.stringify(snapshot), mode: 'draft',
            }).done(function (response) {
                var profile = response.profile;
                if (!profile) {
                    if (session === canvasSession) {
                        automatic.prop('checked', false);
                        message(response.error || $t('Auto-save paused. Save the draft manually.'), true);
                    }
                    return;
                }
                data.profiles = data.profiles.filter(function (p) { return p.id !== profile.id; });
                data.profiles.unshift(profile);
                if (session === canvasSession) {
                    current = profile;
                    saved = model.copy(snapshot);
                    message($t('Draft saved automatically.'));
                }
                refreshPicker();
            }).fail(function (xhr) {
                if (session === canvasSession) {
                    automatic.prop('checked', false);
                    message(errorText(xhr, 'Auto-save paused. Save the draft manually.'), true);
                }
            }).always(function () {
                saving = false;
                state();
            });
        }

        function save(mode) {
            if (busy || saving || (mode !== 'draft' && !data.canPublish)) {
                return;
            }
            inlineFields().filter(':focus').trigger('blur');
            if (!validate(mode)) {
                return;
            }
            cancelRevision();
            lockEditor(true);
            message('');
            request(data.urls.save, {
                id: current ? current.id : 0, revision: current ? current.revision : 0,
                config: JSON.stringify(config), mode: mode,
            }).done(function (response) {
                if (!response.profile) {
                    message(response.error || $t('The profile could not be saved.'), true);
                    return;
                }
                current = response.profile;
                data.profiles = data.profiles.filter(function (profile) { return profile.id !== current.id; });
                data.profiles.unshift(current);
                config = history.value();
                history.update(function (next) {
                    Object.keys(next).forEach(function (key) { delete next[key]; });
                    $.extend(next, model.copy(current.config));
                });
                config = history.value();
                saved = model.copy(config);
                clearPreviewResults();
                refreshPicker();
                render();
                message(mode === 'publish' ? $t('Profile published.')
                    : mode === 'disable' ? $t('Profile unpublished.') : $t('Draft saved.'));
            }).fail(function (xhr) {
                message(errorText(xhr, 'The profile could not be saved.'), true);
            }).always(function () {
                lockEditor(false);
            });
        }

        function card(title, description) {
            var panel = el('section', '', 'kkpdf-card').appendTo(pane);
            panel.append(el('h3', $t(title)));
            if (description) {
                panel.append(el('p', $t(description), 'kkpdf-help'));
            }
            return panel;
        }

        function grid(panel) {
            return el('div', '', 'kkpdf-fields').appendTo(panel);
        }

        function field(container, key, label, values, kind, section) {
            var id = 'kkpdf-' + (section ? 'section-' : '') + key;
            var wrapper = el('div', '', 'kkpdf-field').appendTo(container);
            wrapper.toggleClass('kkpdf-wide', kind === 'textarea');
            wrapper.append(el('label', $t(label)).attr('for', id));
            var input = values ? options(values) : kind === 'textarea'
                ? $('<textarea>', { rows: key === 'body' || key === 'text' ? 4 : 2 })
                : $('<input>', { type: kind || 'text' });
            var value = (section || config)[key];
            input.attr({ id: id, 'data-focus': id }).val(value).appendTo(wrapper);
            if (limits[key]) {
                input.attr('maxlength', limits[key]);
            }
            if (ranges[key]) {
                input.attr({ min: ranges[key][0], max: ranges[key][1], step: 1 });
            }
            input.on(values ? 'change' : 'input', function () {
                var value = this.value;
                var type = key === 'type';
                var index = selected;
                if (type) {
                    if (value === config.type || !data.defaults[value]) {
                        return;
                    }
                    var blockCount = config.sections.filter(model.isCustom).length;
                    if (blockCount + data.defaults[value].sections.length > model.sectionLimit) {
                        message($t('Remove a custom block before switching to this document type.'), true);
                        input.val(config.type);
                        return;
                    }
                    if (dirty() && !window.confirm($t('Changing document type resets type-specific settings. Use Undo to restore this draft. Change type?'))) {
                        input.val(config.type);
                        return;
                    }
                    selected = 'identity';
                }
                changed(function (next) {
                    if (type) {
                        $.extend(next, model.changeType(next, data.defaults[value], data.defaults[next.type]));
                    } else {
                        (section ? next.sections[index] : next)[key] = value;
                        var receipt = key === 'paper' && model.receipts[value];
                        if (receipt) {
                            next.orientation = 'P';
                            next.margin = Math.min(Number(next.margin) || receipt.margin, receipt.margin);
                            next.size = Math.min(Number(next.size) || receipt.font, receipt.font);
                            next.duplex = false;
                        }
                    }
                }, type || ['paper', 'condition', 'sort', 'running_header', 'item_code_source'].indexOf(key) >= 0, values ? null : id);
            }).on('blur', function () {
                history.endGroup();
            });
            return input;
        }

        function toggle(container, key, label) {
            var wrap = el('label', '', 'kkpdf-toggle').appendTo(container);
            $('<input>', { type: 'checkbox' }).prop('checked', !!Number(config[key])).attr('data-focus', key)
                .appendTo(wrap).on('change', function () {
                    var checked = this.checked;
                    changed(function (next) { next[key] = checked; }, key === 'show_logo');
                });
            wrap.append(el('span', $t(label)));
        }

        function choice(container, key, value, label, cls) {
            return button(label, function () {
                changed(function (next) { next[key] = value; }, true);
            }, cls).attr({ 'aria-pressed': String(config[key] === value), 'data-focus': key + '-' + value })
                .appendTo(container);
        }

        var family = '', releaseBrands;
        function renderCollections() {
            var panel = card('Design collections', 'Choose a look for this document. Invoice thumbnails show the typography and page layout. Your content and routing stay in place.');
            var groups = {'': $t('All collections')};
            $.each(data.collections, function (slug, entry) { groups[entry.family] = entry.family; });
            var filter = options(groups).attr('aria-label', $t('Collection family')).val(family).appendTo(panel);
            var gallery = el('div', '', 'kkpdf-collections').appendTo(panel);
            function populate() {
                family = filter.val();
                gallery.empty();
                $.each(data.collections, function (slug, entry) {
                    if (family && family !== entry.family) { return; }
                    var match = Object.keys(entry.settings).every(function (key) {
                        return String(config[key]) === String(entry.settings[key]);
                    });
                    var item = button('', function () {
                        changed(function (next) { $.extend(next, entry.settings); }, true);
                        message($t('Collection applied. Check the paper size and artwork before publishing.'));
                    }).attr({'data-focus': 'collection-' + slug, 'aria-pressed': String(match)});
                    item.append($('<img>', {src: entry.image, alt: '', loading: 'lazy'}),
                        el('strong', entry.name), el('span', entry.family + ' · ' +
                            (entry.settings.paper === 'custom' ? '80 × 220 mm' : entry.settings.paper))).appendTo(gallery);
                });
            }
            filter.on('change', populate);
            populate();
        }

        function renderDesign() {
            var gallery = el('details', '', 'kkpdf-card kkpdf-tokens').appendTo(pane);
            gallery.append(el('summary', $t('Start from a recipe')));
            gallery.one('toggle', function () {
                recipes.editor({
                    types: types,
                    defaultsByType: data.defaults,
                    start: function (profile) {
                        if (busy || (dirty() && !window.confirm($t('Discard unsaved changes and start a new draft?')))) { return; }
                        load(null, profile, true);
                        message($t('Recipe applied to a new draft. Review the sample before saving.'));
                        pane.find('#kkpdf-name').trigger('focus');
                    },
                }, gallery);
            });
            var panel = card('Letterhead');
            var fields = grid(panel);
            field(fields, 'name', 'Profile name');
            field(fields, 'type', 'Document type', types);
            field(fields, 'title', 'Document title');
            field(fields, 'brand', 'Brand name');
            field(fields, 'address', 'Business address', null, 'textarea');
            if (catalogTypes.indexOf(config.type) >= 0) {
                brochure(editorOptions(), card('Product brochure', 'Arrange product cards and specifications on the printed pages.'));
            }
            panel = card('Layout style');
            var themeGrid = el('div', '', 'kkpdf-gallery').attr('aria-label', $t('Layout style')).appendTo(panel);
            $.each(themes, function (key, label) {
                choice(themeGrid, 'theme', key, label).prepend(
                    el('span', '', 'kkpdf-theme-thumb kkpdf-theme-' + key).attr('aria-hidden', 'true')
                );
            });
            fields = grid(panel);
            field(fields, 'density', 'Spacing', dictionary({ compact: 'Compact', regular: 'Regular', airy: 'Airy' }));
            field(fields, 'accent', 'Accent color', null, 'color');
            var swatches = el('div', '', 'kkpdf-swatches').attr('aria-label', $t('Accent presets')).appendTo(fields);
            ['#136c65', '#28486c', '#9d4f34', '#523b69', '#282c35', '#96763c'].forEach(function (color) {
                choice(swatches, 'accent', color, '', 'kkpdf-swatch')
                    .attr('aria-label', $t('Accent color %1').replace('%1', color)).css('background-color', color);
            });
            panel = card('Paper and type');
            fields = grid(panel);
            var receipt = model.receipts[config.paper];
            field(fields, 'paper', 'Paper size', dictionary({ A4: 'A4', A5: 'A5', Letter: 'Letter', Legal: 'Legal',
                receipt58: '58 mm receipt', receipt80: '80 mm receipt', custom: 'Custom' }));
            field(fields, 'orientation', 'Orientation', dictionary({ P: 'Portrait', L: 'Landscape' })).prop('disabled', !!receipt);
            if (receipt) {
                el('p', $t('Each receipt page is 200 mm long. Use up to %1 item columns on this paper.')
                    .replace('%1', receipt.columns), 'kkpdf-help').appendTo(panel);
                if (!config.label_mode && config.type !== 'terms') {
                    button('Use compact receipt columns', function () {
                        changed(function (next) {
                            var order = model.allowsTotals(next.type)
                                ? ['name', 'qty', 'total_incl', 'total', 'sku', 'price', 'tax']
                                : ['name', 'sku', 'qty', 'price', 'check', 'attribute'];
                            var current = next.columns;
                            next.columns = [];
                            order.filter(function (key) { return current.indexOf(key) >= 0; }).forEach(function (key) {
                                next.columns.push(key);
                                if (model.printColumns(next).length > receipt.columns) { next.columns.pop(); }
                            });
                            if (!next.columns.some(function (key) { return key === 'name' || key === 'sku'; })) {
                                next.columns = ['name'];
                            }
                            next.column_style = {};
                            (next.data_fields || []).forEach(function (field) {
                                if (field.slot === 'column') {
                                    field.slot = 'item';
                                    delete field.before;
                                }
                            });
                        }, true);
                    }).appendTo(panel);
                }
            }
            if (config.paper === 'custom') {
                field(fields, 'width', 'Custom width (mm)', null, 'number');
                field(fields, 'height', 'Custom height (mm)', null, 'number');
            }
            field(fields, 'margin', 'Margin (mm)', null, 'number');
            field(fields, 'size', 'Font size (pt)', null, 'number');
            var fonts = Object.assign({}, data.fonts);
            if (!fonts[config.font]) {
                fonts[config.font] = $t('Missing font · %1').replace('%1', config.font);
            }
            field(fields, 'font', 'Font', fonts);
            field(fields, 'direction', 'Text direction', dictionary({ ltr: 'Left to right', rtl: 'Right to left' }));
            panel = card('Output');
            fields = grid(panel);
            field(fields, 'watermark', 'Watermark');
            field(fields, 'filename', 'Filename');
            if (!receipt) {
                toggle(fields, 'duplex', 'Keep documents on separate sheets in two-sided PDF bundles');
            }
            field(fields, 'barcode', 'Document barcode', data.barcodes);
            if (['shipment', 'invoice', 'creditmemo'].indexOf(config.type) >= 0) {
                var origins = {number: 'Document number', order_number: 'Order number'};
                if (config.type === 'shipment') { origins.tracking = 'First tracking number'; }
                field(fields, 'document_code_source', 'Document code value', dictionary(origins));
            }
            if (config.type !== 'terms') {
                field(fields, 'sku_barcode', 'Item barcode', data.barcodes);
                field(fields, 'item_code_source', 'Item code value', dictionary({sku: 'SKU', attribute: 'Product attribute'}));
                if (config.item_code_source === 'attribute') {
                    field(fields, 'attribute', 'Product attribute code');
                }
            }
            if (['gift', 'packing', 'shipment', 'order'].indexOf(config.type) >= 0) {
                toggle(fields, 'show_gift_message', 'Include order and item gift messages');
            }
            tokens(panel);
        }

        function savedBrand(panel) {
            if (!data.profiles.length) { return; }
            var reuse = el('details', '', 'kkpdf-tokens kkpdf-brand').appendTo(panel);
            reuse.append(el('summary', $t('Reuse a saved brand')));
            reuse.append(el('p', $t('Copy the identity, colors, font, stationery and footer. Paper, routing and sales content stay unchanged.')));
            var savedEditions = $('<select>').attr('aria-label', $t('Brand profile and revision')).appendTo(reuse);
            data.profiles.forEach(function (profile) {
                var group = $('<optgroup>').attr('label', profile.config.name).appendTo(savedEditions);
                var editions = profile.history.length ? profile.history : [profile];
                editions.forEach(function (entry) {
                    var title = profile.config.name + ' · ' + $t('Revision %1').replace('%1', entry.revision);
                    if (entry.revision === profile.published) { title += ' · ' + $t('Published'); }
                    group.append(el('option', title).val(profile.id + '/' + entry.revision));
                });
            });
            var extras = el('div', '', 'kkpdf-actions').appendTo(reuse);
            var background = $('<input>', {type: 'checkbox'}), layers = $('<input>', {type: 'checkbox'});
            extras.append(el('label').append(background, el('span', $t('Replace background'))),
                el('label').append(layers, el('span', $t('Replace Canvas layers'))));
            var apply = button('Copy brand', function () {
                var before = config, entry = savedEditions.val().split('/');
                var art = background.prop('checked'), overlay = layers.prop('checked');
                apply.add(savedEditions).add(background).add(layers).prop('disabled', true);
                request(data.urls.history, {id: entry[0], revision: entry[1]}).done(function (result) {
                    if (config !== before || busy || !apply[0].isConnected) { return; }
                    changed(function (next) { model.reuseBrand(next, result.config, art, overlay); }, true);
                    message($t('Brand copied. Check the artwork on your paper size before publishing.'));
                }).fail(function (xhr) {
                    if (config === before) { message(errorText(xhr, 'The revision could not be loaded.'), true); }
                }).always(function () {
                    apply.add(savedEditions).add(background).add(layers).prop('disabled', false);
                });
            });
            reuse.append(apply);
        }

        function renderStationery() {
            var panel = card('Stationery presets', 'Apply a letterhead and footer design to this profile.');
            var presets = el('div', '', 'kkpdf-gallery kkpdf-stationery-gallery').appendTo(panel);
            $.each(stationery.presets, function (id, preset) {
                var art = el('span', '', 'kkpdf-stationery-thumb kkpdf-stationery-thumb-' + id)
                    .css('--thumb-accent', preset.ink).attr('aria-hidden', 'true');
                button(preset.label, function () {
                    previewPage = 'first';
                    changed(function (next) { stationery.applyPreset(next, id); }, true);
                }).attr('data-focus', 'preset-' + id).prepend(art).appendTo(presets);
            });
            button('Reset stationery', function () {
                previewPage = 'first';
                changed(function (next) { stationery.applyPreset(next, 'original'); }, true);
            }, 'kkpdf-quiet kkpdf-reset-stationery').attr('data-focus', 'reset-stationery').appendTo(panel);

            function select(fields, key) {
                return field(fields, key, stationeryLabels[key], dictionary(stationery.choices[key]));
            }

            savedBrand(panel);
            layouts.backdrop(editorOptions(), card('PDF background', 'Use a company letterhead behind ordinary printed pages.'));
            inserts.editor(editorOptions(), card('PDF inserts', 'Bind a static cover, terms or a returns form to the ordinary PDF.'));
            dispatch(editorOptions());
            panel = card('First-page letterhead');
            var fields = grid(panel);
            select(fields, 'header_layout');
            select(fields, 'stationery');
            select(fields, 'header_background');
            select(fields, 'header_rule');
            field(fields, 'stationery_weight', stationeryLabels.stationery_weight, null, 'number')
                .attr('aria-describedby', 'kkpdf-stationery-geometry-help');
            field(fields, 'header_inset', stationeryLabels.header_inset, null, 'number');
            var hex = field(fields, 'stationery_accent', stationeryLabels.stationery_accent)
                .attr({ maxlength: 7, placeholder: $t('Use document accent'), 'aria-describedby': 'kkpdf-stationery-color-help' });
            var paintWrap = el('div', '', 'kkpdf-field').appendTo(fields);
            paintWrap.append(el('label', $t('Choose stationery color')).attr('for', 'kkpdf-stationery-picker'));
            $('<input>', { type: 'color', id: 'kkpdf-stationery-picker' })
                .val(stationery.layout(config, model.geometry(config)).ink).appendTo(paintWrap).on('input', function () {
                    hex.val(this.value).trigger('input');
                }).on('blur', function () { history.endGroup(); });
            panel.append(
                el('p', $t('Set thickness to 0 for the edge treatment’s default weight.'), 'kkpdf-help')
                    .attr('id', 'kkpdf-stationery-geometry-help'),
                el('p', $t('Enter a hex color such as #28486C or leave the field blank to use the document accent.'),
                    'kkpdf-help').attr('id', 'kkpdf-stationery-color-help')
            );

            panel = card('Store logo', 'The document uses the logo configured for its store view.');
            fields = grid(panel);
            toggle(fields, 'show_logo', 'Use the store logo');
            field(fields, 'logo_width', stationeryLabels.logo_width, null, 'number').prop('disabled', !Number(config.show_logo));
            select(fields, 'logo_placement').prop('disabled', !Number(config.show_logo));
            select(fields, 'logo_alignment').prop('disabled', !Number(config.show_logo));

            panel = card('Running pages', 'Continuation headings appear from the second page. The footer repeats on every page.');
            fields = grid(panel);
            select(fields, 'running_header');
            select(fields, 'running_style').prop('disabled', config.running_header === 'none');
            select(fields, 'footer_style');
            select(fields, 'footer_alignment');
            field(fields, 'footer', 'Footer', null, 'textarea');
            var extra = el('details', '', 'kkpdf-tokens').prop('open', !!(config.footer_2 || config.footer_3 || config.footer_4)).appendTo(panel);
            extra.append(el('summary', $t('Additional footer blocks')));
            extra.append(el('p', $t('Use separate blocks for contact, payment or registration details. Empty blocks are skipped.')));
            var extraFields = grid(extra);
            ['footer_2', 'footer_3', 'footer_4'].forEach(function (key) {
                field(extraFields, key, textFields[key][0], null, 'textarea');
            });
            toggle(fields, 'show_pages', 'Show page numbers');
            tokens(panel);
        }

        function tokens(panel) {
            var disclosure = el('details', '', 'kkpdf-tokens').appendTo(panel);
            disclosure.append(
                el('summary', $t('Document placeholders')),
                el('p', $t('Use these placeholders in text. Gift receipts and terms omit the customer name. Filenames omit both customer name and currency.')),
                el('code', '{{number}}  {{order_number}}  {{date}}  {{store}}  {{type}}  {{customer_name}}  {{currency}}')
            );
        }

        function activeSections() {
            return (config.sections || []).map(function (section, index) {
                return { section: section, index: index };
            }).filter(function (entry) {
                return config.type !== 'terms' || ['items', 'totals'].indexOf(entry.section.kind) < 0;
            });
        }

        function clampSelection() {
            if (typeof selected === 'number' && !(config.sections || [])[selected]) {
                selected = 'identity';
            }
        }

        function sortable(host, label, entries, rowLabel, moveItem, writeRow) {
            var list = el('ol', '', 'kkpdf-sort-list').attr('aria-label', $t(label)).appendTo(host);
            var held = null;
            entries.forEach(function (entry, position) {
                var row = el('li', '', 'kkpdf-sort-row').appendTo(list);
                var name = rowLabel(entry);
                var controls = el('div', '', 'kkpdf-row-controls');
                var handle = el('span', '⠿', 'kkpdf-grip').attr({ draggable: 'true', 'aria-hidden': 'true' });
                var key = label + '-' + entry.index;
                row.append(handle);
                writeRow(row, entry, controls);
                row.append(controls);
                [['↓', 1, 'Move %1 down'], ['↑', -1, 'Move %1 up']].forEach(function (direction) {
                    var target = entries[position + direction[1]];
                    button(direction[0], function () {
                        moveItem(entry.index, target.index);
                        if (!focus(label + '-' + target.index + '-' + direction[1])) {
                            focus(label + '-' + target.index + '-' + (-direction[1]));
                        }
                    }, 'kkpdf-arrow').attr({
                        'aria-label': $t(direction[2]).replace('%1', name),
                        'data-focus': key + '-' + direction[1],
                    }).prop('disabled', !target).prependTo(controls);
                });
                handle.on('dragstart', function (event) {
                    held = entry.index;
                    var transfer = event.originalEvent.dataTransfer;
                    transfer.effectAllowed = 'move';
                    transfer.setData('text/plain', name);
                    row.addClass('is-dragging');
                }).on('dragend', function () {
                    held = null;
                    list.find('.is-over,.is-dragging').removeClass('is-over is-dragging');
                });
                row.on('dragover', function (event) {
                    if (held !== null) {
                        event.preventDefault();
                        row.addClass('is-over');
                    }
                }).on('dragleave', function () {
                    row.removeClass('is-over');
                }).on('drop', function (event) {
                    if (held !== null) {
                        event.preventDefault();
                        var from = held;
                        held = null;
                        row.removeClass('is-over');
                        moveItem(from, entry.index);
                    }
                });
            });
        }

        function renderContent() {
            var panel = card('Document sections', 'Arrange sections in reading order. Select a section to edit its content or visibility.');
            var list = activeSections();
            var labels = dictionary(model.kinds);
            sortable(panel, 'section', list, function (entry) {
                return labels[entry.section.kind];
            }, function (from, to) {
                selected = to;
                changed(function (next) { model.move(next.sections, from, to); }, true);
            }, function (row, entry) {
                var section = entry.section;
                var isActive = selected === entry.index;
                row.toggleClass('is-active', isActive);
                var open = button(section.heading || labels[section.kind], function () {
                    editRegion(entry.index);
                }, 'kkpdf-row-label').attr({
                    'aria-pressed': String(isActive),
                    'aria-controls': 'kkpdf-section-inspector',
                    'data-focus': 'section-' + entry.index,
                });
                row.append(open);
                if (section.condition !== 'always') {
                    row.append(el('span', $t(model.conditions[section.condition]), 'kkpdf-condition'));
                }
            });
            var addRow = el('div', '', 'kkpdf-add-row').appendTo(panel);
            var choices = { '': $t('Choose a block…') };
            $.extend(choices, dictionary({
                text: 'Text', callout: 'Callout', divider: 'Divider', signature: 'Signature',
                'delivery-note': 'Delivery instructions', 'approval-line': 'Approval signature',
            }));
            var add = options(choices).attr('aria-label', $t('Block type')).appendTo(addRow);
            var full = config.sections.length >= model.sectionLimit;
            add.prop('disabled', full);
            var addButton = button('Add block', function () {
                var chosen = add.val();
                if (!chosen || full) {
                    return;
                }
                var section = { kind: chosen, condition: 'always', heading: '', text: '' };
                if (chosen === 'delivery-note') {
                    section = {
                        kind: 'callout', condition: 'has_delivery', heading: $t('Delivery instructions'),
                        text: '',
                    };
                } else if (chosen === 'approval-line') {
                    section = { kind: 'signature', condition: 'always', heading: $t('Approved by'), text: '' };
                }
                insertBlock(section, config.sections.length);
            }).prop('disabled', true).appendTo(addRow);
            add.on('change', function () { addButton.prop('disabled', full || !this.value); });
            renderSavedBlocks(panel, labels, full);
            if (full) {
                panel.append(el('p', $t('This profile has reached the 24-section limit.'), 'kkpdf-help'));
            }
            var section = config.sections[selected];
            if (typeof selected !== 'number' || !section) {
                el('div').attr('id', 'kkpdf-section-inspector').hide().appendTo(pane);
                return;
            }
            var key = section.kind;
            var custom = model.isCustom(section);
            panel = card(model.kinds[key]).attr('id', 'kkpdf-section-inspector');
            panel.find('h3').attr({ 'data-focus': 'section-inspector', tabindex: -1 });
            var fields = grid(panel);
            if (key !== 'items' && key !== 'totals') {
                field(fields, 'condition', 'Print when', dictionary(model.conditions), null, section);
            }
            if (key !== 'items' && key !== 'totals' && section.condition !== 'always') {
                panel.append(el('p', '', 'kkpdf-help kkpdf-condition-result').attr('role', 'status'));
            }
            if (key === 'intro' || key === 'body') {
                field(fields, key, textFields[key][0], null, 'textarea');
                tokens(panel);
            } else if (key === 'details') {
                if (!model.allowsDetails(config.type)) {
                    panel.append(el('p', $t('Addresses and methods are unavailable for this document type.'), 'kkpdf-help'));
                } else {
                    toggle(fields, 'show_billing', 'Show billing address');
                    toggle(fields, 'show_delivery', 'Show delivery address');
                    if (noMoney.indexOf(config.type) < 0) {
                        toggle(fields, 'show_payment', 'Show payment method');
                    }
                    toggle(fields, 'show_shipping', 'Show shipping method and tracking');
                }
            } else if (key === 'items') {
                renderColumns(panel, fields);
            } else if (key === 'totals' || key === 'notes') {
                if (!model.allowsTotals(config.type)) {
                    panel.append(el('p', $t('This section is unavailable for this document type.'), 'kkpdf-help'));
                } else {
                    toggle(fields, 'show_' + key, key === 'totals' ? 'Show totals' : 'Show order notes');
                }
            } else if (custom && key !== 'divider') {
                field(fields, 'heading', 'Heading', null, 'text', section);
                field(fields, 'text', 'Text', null, 'textarea', section);
                if (key === 'signature') {
                    panel.append(el('p', $t('A signature line appears below the text.'), 'kkpdf-help'));
                }
                tokens(panel);
            }
            if (custom) {
                var blockActions = el('div', '', 'kkpdf-actions').appendTo(panel);
                button('Duplicate block', function () {
                    insertBlock(section, selected + 1);
                }).prop('disabled', full).appendTo(blockActions);
                button('Remove block', function () {
                    var index = selected;
                    var adjacent = list.find(function (entry) { return entry.index > index; });
                    var previous = list.filter(function (entry) { return entry.index < index; }).pop();
                    selected = adjacent ? adjacent.index - 1 : previous ? previous.index : 'identity';
                    changed(function (next) { next.sections.splice(index, 1); }, true);
                    focus('section-' + selected);
                }, 'kkpdf-danger').appendTo(blockActions);
            }
        }

        function insertBlock(section, index) {
            if (busy || config.sections.length >= model.sectionLimit || !model.isCustom(section)) {
                return;
            }
            selected = index;
            changed(function (next) { model.insertBlock(next, section, index); }, true);
            focus('section-inspector');
        }

        function renderSavedBlocks(panel, labels, full) {
            var disclosure = el('details', '', 'kkpdf-tokens').appendTo(panel);
            disclosure.append(el('summary', $t('Copy from a saved profile')));
            var blocks = [];
            var select = $('<select>').attr('aria-label', $t('Saved block')).prop('disabled', full);
            select.append($('<option>').val('').text($t('Choose a saved block…')));
            data.profiles.forEach(function (profile) {
                var source = profile.config;
                var savedBlocks = (source.sections || []).filter(model.isCustom);
                if (!savedBlocks.length) {
                    return;
                }
                var group = $('<optgroup>').attr('label', source.name + ' · ' + (types[source.type] || source.type));
                savedBlocks.forEach(function (block, index) {
                    var label = block.heading ? labels[block.kind] + ' · ' + block.heading : labels[block.kind];
                    group.append($('<option>').val(blocks.length).text((index + 1) + '. ' + label));
                    blocks.push(block);
                });
                select.append(group);
            });
            if (!blocks.length) {
                disclosure.append(el('p', $t('Saved profiles with custom blocks will appear here.')));
                return;
            }
            var row = el('div', '', 'kkpdf-add-row kkpdf-saved-blocks').appendTo(disclosure);
            var add = button('Insert copy', function () {
                if (select.val() !== '') {
                    insertBlock(blocks[Number(select.val())], config.sections.length);
                }
            }).prop('disabled', true);
            row.append(select, add);
            select.on('change', function () { add.prop('disabled', full || this.value === ''); });
        }

        function renderColumns(panel, fields) {
            var sorting = dictionary({original: 'Original order', sku: 'SKU', name: 'Product name', attribute: 'Attribute'});
            ['qty', 'price', 'price_incl', 'discount', 'tax', 'tax_rate', 'total', 'total_incl'].forEach(function (key) {
                if (model.columnAllowed(config.type, key)) {
                    sorting[key] = columns[key];
                }
            });
            field(fields, 'sort', 'Item sorting', sorting);
            field(fields, 'sort_direction', 'Sort direction', dictionary({asc: 'Ascending', desc: 'Descending'}))
                .prop('disabled', config.sort === 'original');
            field(fields, 'attribute', 'Product attribute code');
            if (config.type !== 'gift') {
                toggle(fields, 'show_options', 'Show item options');
            }
            var choices = { '': $t('Choose a column…') };
            Object.keys(columns).filter(function (key) {
                if (config.columns.indexOf(key) >= 0) {
                    return false;
                }
                return model.columnAllowed(config.type, key);
            }).forEach(function (key) { choices[key] = columns[key]; });
            panel.append(el('h4', $t('Columns')));
            var entries = config.columns.map(function (key, index) { return { key: key, index: index }; });
            sortable(panel, 'column', entries, function (entry) { return columns[entry.key]; }, function (from, to) {
                changed(function (next) { model.move(next.columns, from, to); }, true);
            }, function (row, entry, controls) {
                row.append(el('span', columns[entry.key] || entry.key, 'kkpdf-column-name'));
                var onlyIdentity = ['name', 'sku'].indexOf(entry.key) >= 0 &&
                    config.columns.filter(function (key) { return ['name', 'sku'].indexOf(key) >= 0; }).length === 1;
                button('Remove', function () {
                    changed(function (next) { next.columns.splice(entry.index, 1); }, true);
                    focus('add-column');
                }, 'kkpdf-quiet').attr('aria-label', $t('Remove %1').replace('%1', columns[entry.key]))
                    .prop('disabled', onlyIdentity).appendTo(controls);
            });
            var addRow = el('div', '', 'kkpdf-add-row').appendTo(panel);
            var select = options(choices).attr({ 'aria-label': $t('Add a column'), 'data-focus': 'add-column' }).appendTo(addRow);
            var add = button('Add column', function () {
                var key = select.val();
                if (key) {
                    changed(function (next) { next.columns.push(key); }, true);
                    focus('add-column');
                }
            }).prop('disabled', true).appendTo(addRow);
            select.on('change', function () { add.prop('disabled', !this.value); });
            var styles = el('details', '', 'kkpdf-tokens kkpdf-column-style').appendTo(panel);
            styles.append(el('summary', $t('Column headings, widths and alignment')));
            model.columnStyle.editor(editorOptions(styles), model.tableColumns(config), function (key) {
                return model.columnHeading(config, key, {columns: columns, catalog: data.catalog}, $t);
            });
        }

        function renderRouting() {
            var panel = card('Profile matching', 'Leave a condition empty to match any value. The highest priority matching published profile is used.');
            var fields = grid(panel);
            field(fields, 'store_id', 'Store view', data.stores);
            field(fields, 'priority', 'Priority', null, 'number');
            if (catalogTypes.indexOf(config.type) < 0) {
                field(fields, 'group_id', 'Customer group', data.groups);
                field(fields, 'country', 'Two-letter country code');
                field(fields, 'payment_method', 'Payment method code');
            }
            panel.append(button('Test a record', function () {
                source.val('record').trigger('change');
                entityId.trigger('focus');
            }));
        }

        function renderProfiles() {
            var panel = card('Transfer', 'Importing or duplicating opens a new profile.');
            var tools = el('div', '', 'kkpdf-actions').appendTo(panel);
            tools.append(button('Duplicate profile', function () {
                var copy = model.copy(config);
                copy.name = $t('%1 (copy)').replace('%1', copy.name);
                load(null, copy, true);
                message($t('Copy ready as a new profile.'));
            }), button('Export JSON', function () {
                var url = URL.createObjectURL(new Blob([JSON.stringify(config, null, 2)], { type: 'application/json' }));
                var link = $('<a>').attr({ href: url, download: 'pdf-profile.json' }).appendTo(root);
                link[0].click();
                link.remove();
                setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
            }));
            var input = $('<input>', { type: 'file', accept: 'application/json,.json', id: 'kkpdf-import' });
            panel.append(el('label', $t('Import profile JSON')).attr('for', 'kkpdf-import').addClass('kkpdf-import-label'), input);
            input.on('change', function () {
                var file = this.files[0];
                if (!file) {
                    return;
                }
                this.value = '';
                if (file.size > 2000000) {
                    message($t('Profile files must be under 2 MB.'), true);
                    return;
                }
                if (dirty() && !window.confirm($t('Discard unsaved changes?'))) {
                    return;
                }
                var token = config;
                file.text().then(function (value) {
                    if (config !== token || busy) {
                        return;
                    }
                    var imported = model.importProfile(JSON.parse(value), data.defaults);
                    checkProfile(imported).done(function (result) {
                        if (config === token && !busy) {
                            load(null, result.config, true);
                            message($t('Profile imported as an unsaved draft.'));
                        }
                    }).fail(function (xhr) {
                        message(errorText(xhr, 'This file is not a valid profile.'), true);
                    });
                }).catch(function () {
                    message($t('This file is not a valid profile.'), true);
                });
            });
            panel = card('Revision history', 'Load a previous revision into the editor to review or restore it.');
            if (current && current.history && current.history.length) {
                var list = el('ul', '', 'kkpdf-revisions').appendTo(panel);
                current.history.forEach(function (item) {
                    var row = el('li').appendTo(list);
                    row.append(el('div').append(
                        el('strong', $t('Revision %1').replace('%1', item.revision)),
                        el('small', item.created_at + ' · ' + item.author)
                    ));
                    var loadButton = button('Load revision', function () {
                        if (busy) { return; }
                        cancelRevision();
                        var id = current.id;
                        var token = config;
                        function isCurrent() { return pendingRevision === xhr && config === token && !busy; }
                        loadButton.prop('disabled', true);
                        var xhr = pendingRevision = request(data.urls.history, { id: id, revision: item.revision });
                        xhr.done(function (result) {
                            if (!isCurrent()) { return; }
                            if (result.error) {
                                message(result.error, true);
                                return;
                            }
                            selected = 'identity';
                            changed(function (next) { $.extend(next, model.copy(result.config)); }, true);
                            message($t('Revision loaded into the editor.'));
                        }).fail(function (result) {
                            if (isCurrent()) { message(errorText(result, 'The revision could not be loaded.'), true); }
                        }).always(function () {
                            if (pendingRevision === xhr) { pendingRevision = null; }
                            loadButton.prop('disabled', false);
                        });
                    }).attr('aria-label', $t('Load revision %1').replace('%1', item.revision)).appendTo(row);
                });
            } else {
                panel.append(el('p', $t('No saved revisions yet.'), 'kkpdf-help'));
            }
            panel = card('Delivery', data.enabled ? null : 'Print and delivery are currently off.');
            panel.append(el('a', $t('Delivery settings')).attr('href', data.urls.settings));
            if (current && current.published && data.canPublish) {
                panel.append(unpublish);
            }
        }

        function checkProfile(profile) {
            return request(data.urls.preview, {format: 'layout_check', config: JSON.stringify(profile)});
        }

        function allowedTab(tab) {
            if (tab === 'labels') {
                return data.labelTypes.indexOf(config.type) >= 0;
            }
            return tab !== 'fields' || config.type !== 'terms';
        }

        function editorOptions(host) {
            return {
                host: host || pane, canvasSession: canvasSession, profile: config, getProfile: function () { return config; },
                sample: data.samples[config.type], defaults: data.defaults[config.type],
                change: changed, message: message, catalog: data.catalog, barcodes: data.barcodes, columns: columns,
                printColumns: model.printColumns(config), tableColumns: model.tableColumns(config),
                check: checkProfile, error: errorText, endGroup: function () { history.endGroup(); },
            };
        }

        function renderLabels() {
            var panel = card('Label sheets', 'Each sheet uses the selected paper size. Label mode replaces the regular document for this profile.');
            var shortcuts = el('div', '', 'kkpdf-actions').appendTo(panel);
            function preset(label, values) {
                shortcuts.append(button(label, function () {
                    changed(function (next) {
                        Object.assign(next, {
                            paper: 'A4', orientation: 'P', label_start: 1, label_rows: 7, label_columns: 2,
                            label_width: 95, label_height: 37, label_margin_left: 8, label_margin_right: 8,
                            label_margin_top: 10, label_margin_bottom: 10, label_gap_x: 2, label_gap_y: 2,
                        }, values);
                    }, true);
                }));
            }
            preset('A4 · 14 labels', {});
            preset('A4 · 24 labels', {label_rows: 8, label_columns: 3, label_width: 63, label_height: 33,
                label_margin_top: 9, label_margin_bottom: 9});
            preset('100 × 150 mm · single', {paper: 'custom', width: 100, height: 150,
                label_rows: 1, label_columns: 1, label_width: 96, label_height: 146,
                label_margin_left: 2, label_margin_right: 2, label_margin_top: 2, label_margin_bottom: 2});
            labelsEditor(editorOptions(el('div', '', 'kkpdf-labels').appendTo(panel)));
        }

        function openTab(tab) {
            if (busy) { return; }
            active = tab;
            render();
        }

        function editRegion(key) {
            if (busy) {
                return;
            }
            selected = key;
            active = typeof key === 'number' ? 'content'
                : ['identity', 'barcode'].indexOf(key) >= 0 ? 'design' : 'stationery';
            render();
            var fields = {
                identity: 'kkpdf-title', barcode: 'kkpdf-barcode', output: 'kkpdf-footer',
                running: 'kkpdf-running_header', stationery: 'kkpdf-header_layout',
            };
            focus(fields[key] || 'section-inspector');
        }

        function updatePreview() {
            var paper = model.geometry(config);
            dimensions.text((config.paper === 'custom' ? $t('Custom') : config.paper) + ' · ' +
                $t('%1 × %2 mm').replace('%1', paper.width).replace('%2', paper.height));
            invoiceActions.toggle(config.type === 'invoice' || config.type === 'creditmemo');
            var specialized = config.brochure_mode || config.insert_pdf || config.dispatch_preset !== 'off' || config.label_mode || config.source_enabled || config.layers.length ||
                (config.background_pdf && config.background_mode !== 'off') || config.data_fields.length ||
                config.tax_display !== 'profile' || config.tax_note || config.tax_breakdown || config.tax_customer_vat || config.tax_seller_vat;
            paperNotice.text(config.brochure_mode ? $t('Use Live preview to check the brochure pages and product images.')
                : config.label_mode ? $t('Label mode replaces regular output. Open PDF to check the sheet.')
                : $t('The illustration shows the base design. Open PDF to check all custom fields, artwork and styles.')).toggle(!!specialized);
            sheet.parent().toggle(!config.label_mode && !config.brochure_mode);
            preview.find('.kkpdf-preview-note').toggle(!config.label_mode && !config.brochure_mode);
            tablist.find('[data-tab=labels]').toggleClass('kkpdf-active-mode', !!config.label_mode);
            setPreviewSource();
            var running = config.running_header !== 'none';
            if (!running) {
                previewPage = 'first';
            }
            var basePreview = !workspace.hasClass('kkpdf-wide') && !config.label_mode && !config.brochure_mode;
            hiddenButton.toggle(basePreview);
            pagePicker.toggle(running && basePreview).children().each(function () {
                $(this).attr('aria-pressed', String(this.dataset.page === previewPage));
            });
            pane.find('#kkpdf-stationery-picker').val(stationery.layout(config, paper).ink);
            var sample = data.samples[config.type];
            var section = config.sections[selected];
            if (section) {
                pane.find('.kkpdf-condition-result').text(model.conditionMatches(section.condition, sample, config)
                    ? $t('The sample matches this visibility rule.')
                    : $t('The sample does not match this visibility rule.'));
            }
            pane.find('.kkpdf-swatch').each(function () {
                $(this).attr('aria-pressed', String(this.dataset.focus === 'accent-' + config.accent));
            });
            if (workspace.hasClass('kkpdf-wide') || config.label_mode || config.brochure_mode) {
                return;
            }
            drawPaper(sheet, config, sample, { columns: columns, sections: dictionary(model.kinds), catalog: data.catalog },
                editRegion, selected, showHidden, previewPage, active);
        }

        function render() {
            var focusKey = document.activeElement && document.activeElement.dataset.focus;
            if (!allowedTab(active)) {
                active = 'design';
            }
            var wide = ['source', 'canvas', 'labels', 'brands'].indexOf(active) >= 0;
            workspace.toggleClass('kkpdf-wide', wide);
            preview.toggle(!wide || workspace.hasClass('kkpdf-proof-open'));
            if (wide) {
                quick.append(previewHead, previewControls, recordTools.box, recordTools.report, routeResult, exportResult, sampleStatus, paperNotice).show();
            } else {
                preview.prepend(previewHead, previewControls, recordTools.box, recordTools.report, routeResult, exportResult, sampleStatus, paperNotice);
                quick.hide();
            }
            if (releaseBrands) { releaseBrands(); releaseBrands = null; }
            unpublish.detach();
            pane.empty().attr('aria-labelledby', 'kkpdf-tab-' + active);
            tablist.find('[role=tab]').each(function () {
                $(this).toggle(allowedTab(this.dataset.tab));
                var on = this.dataset.tab === active;
                $(this).attr({ 'aria-selected': String(on), tabindex: on ? 0 : -1 });
            });
            ({
                design: renderDesign, collections: renderCollections, stationery: renderStationery, content: renderContent,
                brands: function () {
                    releaseBrands = brands({
                        host: pane, url: data.urls.brands, preview: data.urls.preview, formKey: data.formKey,
                        profiles: data.profiles, request: request, error: errorText, canPublish: data.canPublish,
                        saving: function () { return saving || busy; }, lock: lockEditor,
                        dirty: dirty, refresh: function () { window.location.reload(); },
                    });
                },
                canvas: function () { canvas(editorOptions()); },
                fields: function () { fieldsEditor(editorOptions()); },
                source: function () { layouts.editor(editorOptions()); },
                labels: renderLabels, routing: renderRouting, profiles: renderProfiles,
            })[active]();
            updatePreview();
            if (focusKey) {
                focus(focusKey);
            }
        }

        function issues(mode) {
            var found = [];
            function add(tab, control, label, error, index) {
                found.push({ tab: tab, control: control, label: $t(label), error: error, index: index });
            }
            ['name', 'title', 'filename'].forEach(function (field) {
                if (!String(config[field] || '').trim()) {
                    add('design', 'kkpdf-' + field, textFields[field][0], $t('Enter a value.'));
                }
            });
            if (!data.fonts[config.font]) {
                add('design', 'kkpdf-font', 'Font', $t('Choose an installed font or restore the brand font on this server.'));
            }
            Object.keys(textFields).forEach(function (field) {
                var type = textFields[field];
                var value = config[field];
                var kind = model.builtin.indexOf(field);
                var index = kind < 0 ? undefined : config.sections.findIndex(function (section) {
                    return section.kind === field;
                });
                if (typeof value !== 'string' || Array.from(value).length > limits[field]) {
                    add(type[1], 'kkpdf-' + field, type[0], $t('Use up to %1 characters.').replace('%1', limits[field]), index);
                } else if (field !== 'name' && !model.validTokens(value, field === 'filename')) {
                    add(type[1], 'kkpdf-' + field, type[0], $t('Check the document placeholders.'), index);
                }
            });
            $.each(ranges, function (field, range) {
                if (['width', 'height'].indexOf(field) >= 0 && config.paper !== 'custom') {
                    return;
                }
                var value = String(config[field]);
                if (!/^\d+$/.test(value) || Number(value) < range[0] || Number(value) > range[1]) {
                    var names = {
                        margin: 'Margin', size: 'Font size', width: 'Custom width', height: 'Custom height', priority: 'Priority',
                    };
                    add(stationeryLabels[field] ? 'stationery' : field === 'priority' ? 'routing' : 'design',
                        'kkpdf-' + field, stationeryLabels[field] || names[field],
                        $t('Enter a whole number from %1 to %2.').replace('%1', range[0]).replace('%2', range[1]));
                }
            });
            if (stationery.invalidValue('stationery_accent', config.stationery_accent)) {
                add('stationery', 'kkpdf-stationery_accent', stationeryLabels.stationery_accent,
                    $t('Choose a valid six-digit hex color or leave this field blank.'));
            }
            if (config.paper === 'custom' && Math.min(config.width, config.height) - 2 * config.margin < 60) {
                add('design', 'kkpdf-margin', 'Margin', $t('Leave at least 60 mm of printable space in both directions.'));
            }
            var receipt = model.receipts[config.paper];
            if (receipt) {
                if (config.orientation !== 'P' || Number(config.duplex)) {
                    add('design', 'kkpdf-paper', 'Paper size', $t('Use portrait orientation and turn off duplex for receipt paper.'));
                }
                if (Number(config.margin) > receipt.margin || Number(config.size) > receipt.font) {
                    add('design', 'kkpdf-margin', 'Margin', $t('For this receipt width, use margins up to %1 mm and font size up to %2 pt.')
                        .replace('%1', receipt.margin).replace('%2', receipt.font));
                }
                if (config.brochure_mode || config.insert_pdf) {
                    add('design', 'kkpdf-paper', 'Paper size', $t('Choose standard paper for product brochures or PDF insert pages.'));
                }
                var receiptColumns = model.tableColumns(config);
                if (!config.label_mode && (receiptColumns.length > receipt.columns || receiptColumns.some(function (column) {
                    return column === 'image' || column === 'barcode';
                }))) {
                    add('content', 'add-column', 'Columns', $t('Choose up to %1 receipt columns without item images or barcodes.')
                        .replace('%1', receipt.columns), config.sections.findIndex(function (s) { return s.kind === 'items'; }));
                }
            }
            if (!/^#[a-f\d]{6}$/i.test(config.accent)) {
                add('design', 'kkpdf-accent', 'Accent color', $t('Choose a valid six-digit hex color.'));
            }
            if (!/^(?:[a-z]{2})?$/i.test(config.country)) {
                add('routing', 'kkpdf-country', 'Country code', $t('Enter two letters, such as DE or US.'));
            }
            if (!/^[\w-]*$/.test(config.payment_method)) {
                add('routing', 'kkpdf-payment_method', 'Payment method code', $t('Use letters, numbers, underscores or hyphens.'));
            }
            if (config.type !== 'terms') {
                var itemIndex = config.sections.findIndex(function (s) { return s.kind === 'items'; });
                try {
                    model.columnStyle.validate(config, model.tableColumns(config));
                } catch (error) {
                    add('content', error.field, 'Column headings, widths and alignment', error.message, itemIndex);
                }
                if (!config.columns.some(function (key) { return key === 'name' || key === 'sku'; }) ||
                    new Set(config.columns).size !== config.columns.length) {
                    add('content', 'add-column', 'Columns', $t('Choose distinct columns and include Product or SKU.'), itemIndex);
                }
                if (!/^(?:[a-z][a-z0-9_]*)?$/.test(config.attribute) ||
                    (!config.attribute && (config.item_code_source === 'attribute' || config.sort === 'attribute' || config.columns.indexOf('attribute') >= 0))) {
                    add('content', 'kkpdf-attribute', 'Product attribute code', $t('Enter a lowercase attribute code, such as material.'), itemIndex);
                }
            }
            if (config.brochure_mode && (config.label_mode || config.source_enabled)) {
                add('design', 'kkpdf-brochure_mode', 'Product brochure',
                    $t('Turn off label mode and custom HTML before enabling brochure layout.'));
            }
            var band = canvas.geometry.dispatchBand(config);
            var detailIndex = config.sections.findIndex(function (s) { return s.kind === 'details'; });
            if (['billing', 'addresses'].indexOf(config.dispatch_preset) >= 0 && !config.show_billing) {
                add('content', 'show_billing', 'Billing label', $t('Enable the billing address before printing a billing label.'), detailIndex);
            }
            if (['addresses', 'shipping_gift'].indexOf(config.dispatch_preset) >= 0 && !config.show_delivery) {
                add('content', 'show_delivery', 'Shipping label', $t('Enable the delivery address before printing paired shipping labels.'), detailIndex);
            }
            if (config.dispatch_preset === 'shipping_gift' && !config.show_gift_message) {
                add('design', 'show_gift_message', 'Gift label', $t('Enable order and item gift messages before printing a gift label.'));
            }
            if (config.dispatch_preset === 'returns' && !config.dispatch_return_address.trim()) {
                add('stationery', 'kkpdf-dispatch_return_address', 'Return postal address', $t('Enter the return address.'));
            }
            if (band) {
                if (!band.fits) {
                    add('design', 'kkpdf-margin', 'Margin (mm)', $t('Allow more space for the document and its detachable labels.'));
                }
                config.layers.forEach(function (layer, index) {
                    if (band.overlaps(layer)) {
                        add('canvas', 'canvas-stack-' + index, 'Detachable labels',
                            $t('Move layer %1 above the reserved area.').replace('%1', index + 1));
                    }
                });
            }
            if (config.sections.length > model.sectionLimit) {
                add('content', 'section-inspector', 'Document sections', $t('Use up to 24 sections.'), config.sections.length - 1);
            }
            config.sections.forEach(function (section, index) {
                if (model.builtin.indexOf(section.kind) >= 0 || section.kind === 'divider') {
                    return;
                }
                ['heading', 'text'].forEach(function (field) {
                    if (Array.from(section[field]).length > limits[field]) {
                        add('content', 'kkpdf-section-' + field, model.kinds[section.kind],
                            $t('Use up to %1 characters.').replace('%1', limits[field]), index);
                    } else if (!model.validTokens(section[field], false)) {
                        add('content', 'kkpdf-section-' + field, model.kinds[section.kind],
                            $t('Check the document placeholders.'), index);
                    }
                });
            });
            if (mode === 'publish' && config.type === 'terms' && !String(config.body || '').trim()) {
                add('content', 'kkpdf-body', 'Terms and conditions', $t('Enter your terms before publishing.'),
                    config.sections.findIndex(function (s) { return s.kind === 'body'; }));
            }
            return found;
        }

        function validate(mode, focusErrors) {
            var errors = issues(mode);
            validation.empty();
            if (!errors.length) {
                return true;
            }
            validation.append(el('strong', $t('Review these settings')));
            var list = el('ul').appendTo(validation);
            errors.forEach(function (issue) {
                var label = issue.label + ' · ' + issue.error;
                button(label, function () {
                    if (issue.index >= 0) {
                        selected = issue.index;
                    }
                    openTab(issue.tab);
                    pane.find('[data-focus]').filter(function () { return this.dataset.focus === issue.control; })
                        .parents('details').prop('open', true);
                    if (!focus(issue.control)) {
                        pane.trigger('focus');
                    }
                }, 'kkpdf-validation-link').appendTo(el('li').appendTo(list));
            });
            if (focusErrors !== false) { validation.find('button').first().trigger('focus'); }
            return false;
        }

        root.on('keydown', function (event) {
            if (event.key === 'Escape' && root.hasClass('kkpdf-expanded') && !event.defaultPrevented) {
                expand.trigger('click').trigger('focus');
                return;
            }
            if (!(event.metaKey || event.ctrlKey) || event.altKey || (event.originalEvent && event.originalEvent.isComposing)) {
                return;
            }
            var key = event.key.toLowerCase();
            if (key === 's') {
                event.preventDefault();
                save('draft');
            } else if (key === 'z' || key === 'y') {
                event.preventDefault();
                step(key === 'y' || event.shiftKey ? 'redo' : 'undo');
            }
        });
        window.addEventListener('beforeunload', function (event) {
            if (root[0].isConnected && (dirty() || inlineFields().is(function () { return this.value !== this.defaultValue; }))) {
                event.preventDefault();
                event.returnValue = '';
            }
        });
        load(null);
    };
});
