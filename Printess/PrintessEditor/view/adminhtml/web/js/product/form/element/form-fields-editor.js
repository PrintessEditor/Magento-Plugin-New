define([
    'Magento_Ui/js/form/element/abstract',
    'ko',
    'mage/translate'
], function (Abstract, ko, $t) {
    'use strict';

    function proxyPost(url, payload) {
        var formKey = (typeof window !== 'undefined' && window.FORM_KEY) ? window.FORM_KEY : '';
        var sep = url.indexOf('?') >= 0 ? '&' : '?';
        var fullUrl = url + sep + 'isAjax=1' + (formKey ? '&form_key=' + encodeURIComponent(formKey) : '');
        return fetch(fullUrl, {
            method: 'POST',
            headers: {'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
            credentials: 'same-origin',
            body: JSON.stringify(payload || {})
        }).then(function (r) {
            var status = r.status;
            return r.text().then(function (text) {
                var parsed;
                try { parsed = JSON.parse(text); } catch (e) {
                    return {ok: false, data: null, error: $t('Non-JSON response (HTTP %1)').replace('%1', status)};
                }
                if (parsed && parsed.error === true && typeof parsed.message === 'string') {
                    return {ok: false, data: null, error: parsed.message};
                }
                if (!r.ok) {
                    return {ok: false, data: parsed, error: (parsed && parsed.error) || 'HTTP ' + status};
                }
                return {ok: true, data: parsed, error: null};
            });
        }, function (err) {
            return {ok: false, data: null, error: $t('Network error: %1').replace('%1', err.message)};
        });
    }

    return Abstract.extend({
        defaults: {
            template: 'ui/form/field',
            elementTmpl: 'Printess_PrintessEditor/product/form/element/form-fields-editor',
            endpointFormFields: '',
            endpointGenerateOptions: '',
            currentTemplateName: '',
            imports: {
                currentTemplateName: '${ $.provider }:data.product.printess_template'
            },
            listens: {
                currentTemplateName: 'onTemplateChange'
            }
        },

        // initObservable runs before initLinks, so all observables exist when
        // imports fires and listens calls onTemplateChange for the first time.
        initObservable: function () {
            this._super();
            this._lastLoadedTemplate = '';
            this.availableFields = ko.observableArray([]);
            this.loadingFields = ko.observable(false);
            this.fieldsLoadComplete = ko.observable(false);
            this.fieldsError = ko.observable('');
            this.baseTemplate = ko.observable('');
            this.baseTemplateError = ko.observable('');
            this.hasTemplate = ko.observable(false);
            this.rows = ko.observableArray([]);
            this.availableFieldOptions = ko.computed(function () {
                return [{value: '', label: '-- Select field --'}].concat(
                    this.availableFields().map(function (f) {
                        return {value: f.name, label: f.display || f.name};
                    })
                );
            }, this);
            this.hasWarnings = ko.computed(function () {
                if (!this.fieldsLoadComplete()) { return false; }
                return this.rows().some(function (r) { return r.warning && r.warning() !== null; });
            }, this);
            return this;
        },

        initialize: function () {
            this._super();

            // Populate rows from stored value (after _super so initValue has run)
            var initial = this.value();
            if (Array.isArray(initial) && initial.length) {
                this._initRows(initial);
            }

            // Keep value in sync with rows
            var self = this;
            ko.computed(function () {
                var data = self.rows().map(function (r) {
                    return {fieldName: r.fieldName(), fieldValue: r.fieldValue()};
                }).filter(function (r) { return r.fieldName !== ''; });
                self.value(data);
            }).extend({rateLimit: 100});

            return this;
        },

        onTemplateChange: function (templateName) {
            if (templateName === this._lastLoadedTemplate) { return; }
            var hadTemplate = !!this._lastLoadedTemplate;
            this._lastLoadedTemplate = templateName;
            // Template removed: predefined values belong to the old template.
            if (hadTemplate && !templateName) {
                this.clearRows();
            }
            this.hasTemplate(!!templateName);
            this.availableFields([]);
            this.fieldsError('');
            this.fieldsLoadComplete(false);
            this.baseTemplate('');
            this.baseTemplateError('');
            if (templateName) {
                this._loadFormFields(templateName);
            }
        },

        checkConfig: function () {
            if (!this._lastLoadedTemplate || this.loadingFields()) { return; }
            this.availableFields([]);
            this.fieldsError('');
            this.fieldsLoadComplete(false);
            this.baseTemplate('');
            this.baseTemplateError('');
            this._loadFormFields(this._lastLoadedTemplate);
        },

        _loadFormFields: function (templateName) {
            if (!this.endpointFormFields) { return; }
            var self = this;
            self.loadingFields(true);
            proxyPost(self.endpointFormFields, {templateName: templateName}).then(function (res) {
                self.loadingFields(false);
                if (res.ok && res.data && Array.isArray(res.data.formFields)) {
                    self.availableFields(res.data.formFields);
                    // PMD-19: base-template fields are already merged in by the server.
                    self.baseTemplate(typeof res.data.baseTemplate === 'string' ? res.data.baseTemplate : '');
                    self.baseTemplateError(typeof res.data.baseTemplateError === 'string' ? res.data.baseTemplateError : '');
                } else {
                    self.fieldsError(
                        (typeof res.error === 'string' ? res.error : null) || $t('Could not load form fields.')
                    );
                }
                self.fieldsLoadComplete(true);
            });
        },

        _initRows: function (data) {
            var self = this;
            this.rows(data.map(function (r) {
                return self._makeRow(r.fieldName || '', r.fieldValue || '');
            }));
        },

        _makeRow: function (name, val) {
            var self = this;
            var fieldName = ko.observable(name);
            var fieldValue = ko.observable(val);

            var generating = ko.observable(false);

            var fieldDisplay = ko.computed(function () {
                var n = fieldName();
                if (!n) { return ''; }
                var fields = self.availableFields();
                for (var i = 0; i < fields.length; i++) {
                    if (fields[i].name === n) { return fields[i].display || n; }
                }
                return n;
            });

            var entries = ko.computed(function () {
                var n = fieldName();
                if (!n) { return []; }
                var fields = self.availableFields();
                for (var i = 0; i < fields.length; i++) {
                    if (fields[i].name === n) {
                        var raw = fields[i].entries;
                        if (Array.isArray(raw) && raw.length) {
                            return raw.map(function (e) {
                                return {key: e.key, displayLabel: e.label || e.key};
                            });
                        }
                        return [];
                    }
                }
                return [];
            });

            // warning is only evaluated once the field list has fully loaded.
            // type 'missing'      → field name no longer exists in the template
            // type 'priceRelevant'→ field is marked price-relevant; admin should
            //                       ensure custom pricing is configured accordingly
            var warning = ko.computed(function () {
                if (!self.fieldsLoadComplete()) { return null; }
                var n = fieldName();
                if (!n) { return null; }
                var fields = self.availableFields();
                for (var i = 0; i < fields.length; i++) {
                    if (fields[i].name === n) {
                        return fields[i].priceRelevant
                            ? {type: 'priceRelevant', text: $t('This field is price-relevant in the Printess template. Ensure custom pricing is configured.')}
                            : null;
                    }
                }
                return {type: 'missing', text: $t('Field "%1" was not found in the current template. It may have been renamed or removed.').replace('%1', n)};
            });

            entries.subscribe(function (newEntries) {
                if (newEntries.length) {
                    var current = fieldValue();
                    var valid = newEntries.some(function (e) { return e.key === current; });
                    if (!valid) { fieldValue(''); }
                }
            });

            return {fieldName: fieldName, fieldValue: fieldValue, fieldDisplay: fieldDisplay, entries: entries, warning: warning, generating: generating};
        },

        generateCustomisableOptions: function (row) {
            var self = this;
            var entries = row.entries();
            if (!entries.length || row.generating()) { return; }

            var productId = parseInt((window.location.pathname.match(/\/id\/(\d+)/) || [])[1] || '0', 10);
            if (!productId) {
                alert($t('Please save the product first before generating Customisable Options.'));
                return;
            }

            var title = row.fieldDisplay() || row.fieldName();
            if (!confirm(
                $t('This will create a "Drop-down" Customisable Option titled "%1" with %2 value(s).')
                    .replace('%1', title).replace('%2', entries.length) + '\n\n' +
                $t('The page will reload after creation. Any unsaved changes will be lost.') + '\n\n' +
                $t('Continue?')
            )) { return; }

            row.generating(true);
            proxyPost(self.endpointGenerateOptions, {
                productId: productId,
                title: title,
                entries: entries.map(function (e) { return {key: e.key, label: e.displayLabel}; })
            }).then(function (res) {
                row.generating(false);
                if (res.ok && res.data && res.data.success) {
                    window.location.reload();
                } else {
                    alert($t('Could not generate Customisable Options: %1').replace('%1', res.error || $t('Unknown error')));
                }
            });
        },

        clearRows: function () {
            this.rows([]);
            this.value([]);
        },

        addRow: function () {
            this.rows.push(this._makeRow('', ''));
        },

        removeRow: function (index) {
            this.rows.splice(index, 1);
        }
    });
});
