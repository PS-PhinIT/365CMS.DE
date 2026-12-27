(function () {
    'use strict';

    function setFormPendingState(form, pending) {
        if (!form) {
            return;
        }

        form.dataset.submitting = pending ? '1' : '0';

        form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach(function (button) {
            button.disabled = pending;
            button.setAttribute('aria-disabled', pending ? 'true' : 'false');
        });
    }

    function parseConfig(id) {
        var element = document.getElementById(id);
        if (!element) {
            return {};
        }

        try {
            return JSON.parse(element.textContent || '{}');
        } catch (error) {
            console.error('Legal-Sites-Konfiguration konnte nicht gelesen werden.', error);
            return {};
        }
    }

    function initLegalProfileRequirements(config) {
        var entityTypeSelect = document.getElementById('legalProfileEntityType');
        var entityHint = document.getElementById('legalProfileEntityHint');
        var companyHint = config.companyHint || 'Firmenprofil aktiv.';
        var privateHint = config.privateHint || 'Privatprofil aktiv.';

        if (!entityTypeSelect) {
            return;
        }

        function updateLegalProfileRequirements() {
            var entityType = entityTypeSelect.value || 'company';
            var isCompany = entityType === 'company';

            document.querySelectorAll('[data-required-for]').forEach(function (wrapper) {
                var requiredFor = wrapper.getAttribute('data-required-for');
                var input = wrapper.querySelector('input, select, textarea');
                var indicator = wrapper.querySelector('.js-required-indicator');
                var isRequired = requiredFor === entityType;

                wrapper.classList.toggle('opacity-75', !isRequired);

                if (input) {
                    input.required = isRequired;
                }

                if (indicator) {
                    indicator.classList.toggle('d-none', !isRequired);
                }
            });

            document.querySelectorAll('[data-recommended-for="company"]').forEach(function (wrapper) {
                wrapper.classList.toggle('opacity-75', !isCompany);
            });

            if (entityHint) {
                entityHint.textContent = isCompany ? companyHint : privateHint;
            }
        }

        entityTypeSelect.addEventListener('change', updateLegalProfileRequirements);
        updateLegalProfileRequirements();
    }

    function initPrivacyFeatureDetails() {
        var featureEmptyState = document.getElementById('legalPrivacyFeatureEmptyState');

        function updatePrivacyFeatureDetails() {
            var visibleCount = 0;

            document.querySelectorAll('[data-privacy-feature]').forEach(function (block) {
                var fieldName = block.getAttribute('data-privacy-feature');
                var toggle = document.querySelector('input[name="' + fieldName + '"]');
                var isEnabled = !!(toggle && toggle.checked);

                block.classList.toggle('d-none', !isEnabled);

                if (isEnabled) {
                    visibleCount += 1;
                }
            });

            if (featureEmptyState) {
                featureEmptyState.classList.toggle('d-none', visibleCount > 0);
            }
        }

        document.querySelectorAll('input[name^="legal_profile_has_"]').forEach(function (toggle) {
            toggle.addEventListener('change', updatePrivacyFeatureDetails);
        });

        updatePrivacyFeatureDetails();
    }

    function initProfileTabs() {
        var tabButtons = Array.prototype.slice.call(document.querySelectorAll('[data-legal-profile-tab]'));
        var tabSections = Array.prototype.slice.call(document.querySelectorAll('[data-legal-profile-section]'));
        var tabSaves = Array.prototype.slice.call(document.querySelectorAll('[data-legal-profile-save]'));

        if (!tabButtons.length || !tabSections.length) {
            return;
        }

        function activateTab(tabKey) {
            tabButtons.forEach(function (button) {
                var isActive = button.getAttribute('data-legal-profile-tab') === tabKey;
                button.classList.toggle('active', isActive);
                button.setAttribute('aria-selected', isActive ? 'true' : 'false');
                // Roving tabindex (WAI-ARIA Tabs): nur der aktive Reiter liegt in der Tab-Reihenfolge.
                button.setAttribute('tabindex', isActive ? '0' : '-1');
            });

            tabSections.forEach(function (section) {
                var isVisible = section.getAttribute('data-legal-profile-section') === tabKey;
                section.classList.toggle('d-none', !isVisible);
            });

            tabSaves.forEach(function (saveBar) {
                var isVisible = saveBar.getAttribute('data-legal-profile-save') === tabKey;
                saveBar.classList.toggle('d-none', !isVisible);
            });
        }

        tabButtons.forEach(function (button, index) {
            button.addEventListener('click', function () {
                activateTab(button.getAttribute('data-legal-profile-tab') || 'profile');
            });
            // Tastatur wie bei Bootstrap-Reitern: Pfeil links/rechts wechselt, Pos1/Ende springen an den Rand (automatische Aktivierung).
            button.addEventListener('keydown', function (event) {
                var target = -1;

                switch (event.key) {
                    case 'ArrowRight':
                        target = (index + 1) % tabButtons.length;
                        break;
                    case 'ArrowLeft':
                        target = (index - 1 + tabButtons.length) % tabButtons.length;
                        break;
                    case 'Home':
                        target = 0;
                        break;
                    case 'End':
                        target = tabButtons.length - 1;
                        break;
                    default:
                        return;
                }

                event.preventDefault();
                activateTab(tabButtons[target].getAttribute('data-legal-profile-tab') || 'profile');
                tabButtons[target].focus();
            });
        });

        activateTab('profile');
    }

    // ── Rechtstexte mit EditorJS (gleiche Factory wie der Seiten-Editor: window.createCmsEditor) ────────────────
    var legalEditors = {};

    function waitForEditorRuntime(timeoutMs) {
        var startedAt = Date.now();

        return new Promise(function (resolve) {
            (function poll() {
                if (typeof window.EditorJS === 'function' && typeof window.createCmsEditor === 'function') {
                    resolve(true);
                    return;
                }
                if (Date.now() - startedAt >= timeoutMs) {
                    resolve(false);
                    return;
                }
                window.setTimeout(poll, 60);
            })();
        });
    }

    function normalizeEditorData(value) {
        if (typeof window.cmsNormalizeEditorJsData === 'function') {
            return window.cmsNormalizeEditorJsData(value);
        }

        return { blocks: [] };
    }

    function markEditorFailed(holder, config) {
        var form = holder.closest('form');
        var wrap = holder.parentElement;
        var errorBox = form ? form.querySelector('[data-legal-editor-error]') : null;

        if (wrap) {
            wrap.setAttribute('data-editor-state', 'error');
        }
        if (form) {
            form.setAttribute('data-legal-editor-failed', '1');
            form.querySelectorAll('button[type="submit"]').forEach(function (button) {
                button.disabled = true;
                button.setAttribute('aria-disabled', 'true');
            });
        }
        if (errorBox) {
            errorBox.textContent = config.editorFailedMessage || 'Der Block-Editor konnte nicht geladen werden.';
            errorBox.classList.remove('d-none');
        }
    }

    function createLegalEditor(holder, config) {
        var inputId = holder.getAttribute('data-legal-editor-input') || '';
        var input = document.getElementById(inputId);
        var readOnly = holder.getAttribute('data-legal-editor-readonly') === '1';
        var wrap = holder.parentElement;
        var entry;

        if (!input || !holder.id) {
            return;
        }

        entry = { input: input, holder: holder, editor: null, readOnly: readOnly };
        legalEditors[inputId] = entry;

        try {
            entry.editor = window.createCmsEditor(holder.id, input.value || '', config.mediaUploadUrl || '', config.csrfToken || '', {
                readOnly: readOnly,
                onReady: function () {
                    if (wrap) {
                        wrap.setAttribute('data-editor-state', 'editor');
                    }
                },
                onChange: function (data) {
                    if (!readOnly) {
                        input.value = JSON.stringify(data);
                    }
                },
                onError: function (error, context) {
                    if (context && (context.stage === 'init' || context.stage === 'ready')) {
                        markEditorFailed(holder, config);
                    }
                    if (window.console && typeof window.console.error === 'function') {
                        window.console.error('[Legal Sites] EditorJS-Fehler', context || {}, error);
                    }
                }
            });
        } catch (error) {
            markEditorFailed(holder, config);
        }
    }

    function initLegalEditors(config) {
        var holders = Array.prototype.slice.call(document.querySelectorAll('[data-legal-editor]'));
        if (!holders.length) {
            return;
        }

        waitForEditorRuntime(15000).then(function (ready) {
            holders.forEach(function (holder) {
                if (!ready) {
                    markEditorFailed(holder, config);
                    return;
                }
                createLegalEditor(holder, config);
            });
        });
    }

    function saveLegalEditor(entry) {
        if (!entry || entry.readOnly || !entry.editor || typeof entry.editor.save !== 'function') {
            return Promise.resolve();
        }

        return Promise.resolve(entry.editor.isReady).then(function () {
            return entry.editor.save();
        }).then(function (output) {
            entry.input.value = JSON.stringify(normalizeEditorData(output));
        });
    }

    function saveEditorsInForm(form) {
        var pending = [];
        Object.keys(legalEditors).forEach(function (inputId) {
            var entry = legalEditors[inputId];
            if (entry && entry.input.form === form) {
                pending.push(saveLegalEditor(entry));
            }
        });

        return Promise.all(pending);
    }

    function bindEditorForms() {
        document.querySelectorAll('form[data-legal-bulk-save-part="document"]').forEach(function (form) {
            var pendingSubmitter = null;

            form.addEventListener('click', function (event) {
                var button = event.target && event.target.closest ? event.target.closest('button[type="submit"]') : null;
                if (button && button.form === form) {
                    pendingSubmitter = button;
                }
            }, true);

            form.addEventListener('submit', function (event) {
                var submitter = event.submitter || pendingSubmitter;

                if (form.dataset.legalNativeSubmit === '1') {
                    form.dataset.legalNativeSubmit = '0';
                    return;
                }

                event.preventDefault();
                event.stopImmediatePropagation();
                if (form.getAttribute('data-legal-editor-failed') === '1' || form.dataset.submitting === '1') {
                    return;
                }

                saveEditorsInForm(form).then(function () {
                    // Erst nach dem laufenden submit-Ereignis erneut absenden: Solange der Browser das abgefangene
                    // Ereignis noch verteilt, verwirft er ein requestSubmit() ohne Meldung (HTML: „firing submission events“).
                    window.setTimeout(function () {
                        form.dataset.legalNativeSubmit = '1';
                        if (submitter && submitter.form === form && typeof form.requestSubmit === 'function') {
                            form.requestSubmit(submitter);
                        } else if (typeof form.requestSubmit === 'function') {
                            form.requestSubmit();
                        } else {
                            form.submit();
                        }
                    }, 0);
                }, function () {
                    window.alert('Der Block-Editor konnte den Inhalt nicht übernehmen. Bitte erneut versuchen.');
                });
            }, true);
        });
    }

    function confirmAction(config, onConfirm) {
        var title = config.insertTemplateTitle || 'Vorlage laden?';
        var message = config.insertTemplateMessage || 'Der Inhalt im Editor wird ersetzt.';
        var confirmText = config.insertTemplateConfirmText || 'Vorlage laden';

        if (typeof window.cmsConfirm === 'function') {
            window.cmsConfirm({ title: title, message: message, confirmText: confirmText, onConfirm: onConfirm });
            return;
        }
        if (window.confirm(message)) {
            onConfirm();
        }
    }

    // „Aus Standardwerten generieren“ lädt die Vorlage nur in den Editor; gespeichert wird erst nach der Prüfung.
    function initTemplateLoadButtons(config) {
        document.querySelectorAll('.js-legal-load-template').forEach(function (button) {
            button.addEventListener('click', function () {
                var entry = legalEditors[button.getAttribute('data-target') || ''];
                var template = button.getAttribute('data-template') || '';
                var form = entry ? entry.input.form : null;
                var reviewBox = form ? form.querySelector('[data-legal-review-checkbox]') : null;

                if (!entry || !entry.editor || !entry.editor.blocks || typeof entry.editor.blocks.render !== 'function') {
                    return;
                }

                function load() {
                    Promise.resolve(entry.editor.isReady).then(function () {
                        return entry.editor.blocks.render(normalizeEditorData(template));
                    }).then(function () {
                        return saveLegalEditor(entry);
                    }).then(function () {
                        if (reviewBox) {
                            reviewBox.checked = false;
                        }
                    });
                }

                Promise.resolve(entry.editor.isReady).then(function () {
                    return entry.editor.save();
                }).then(function (output) {
                    if (output && Array.isArray(output.blocks) && output.blocks.length > 0) {
                        confirmAction(config, load);
                        return;
                    }
                    load();
                });
            });
        });
    }

    // INFO-7: erkannte Website-Funktionen nur ins Formular übernehmen; gespeichert wird mit „Standardwerte speichern“.
    function initDetectedFeatures() {
        var button = document.querySelector('[data-legal-apply-detected]');
        if (!button) {
            return;
        }

        button.addEventListener('click', function () {
            document.querySelectorAll('input[data-detected-value]').forEach(function (toggle) {
                var detected = toggle.getAttribute('data-detected-value') === '1';
                if (toggle.checked !== detected) {
                    toggle.checked = detected;
                    toggle.dispatchEvent(new Event('change', { bubbles: true }));
                }
            });
        });
    }

    function serializeForm(form, reviewed) {
        var params = new URLSearchParams(new FormData(form));
        if (reviewed && form.getAttribute('data-legal-bulk-save-part') !== 'profile') {
            params.set('legal_reviewed', '1');
        }

        return params;
    }

    function initGlobalSaveAction(config) {
        var saveAllButton = document.getElementById('js-legal-sites-save-all');
        var reviewBox = document.getElementById('legal-review-save-all');
        var errorBox = document.getElementById('js-legal-sites-save-all-error');
        if (!saveAllButton) {
            return;
        }

        saveAllButton.addEventListener('click', function () {
            var profileForm = document.querySelector('form[data-legal-bulk-save-part="profile"]');
            var accessibilityForm = document.querySelector('form[data-legal-bulk-save-part="accessibility"][data-legal-dirty="1"]');
            var documentForms = Array.prototype.slice.call(document.querySelectorAll('form[data-legal-bulk-save-part="document"]:not([data-legal-editor-failed="1"])'));
            var createAllForm = document.querySelector('form input[name="action"][value="create_all_pages"]')
                ? document.querySelector('form input[name="action"][value="create_all_pages"]').form
                : null;
            var forms = [];

            if (!reviewBox || !reviewBox.checked) {
                if (errorBox) {
                    errorBox.textContent = config.saveAllReviewMessage || 'Bitte bestätige „Rechtstexte geprüft“.';
                    errorBox.classList.remove('d-none');
                }
                if (reviewBox) {
                    reviewBox.focus();
                }
                return;
            }
            if (errorBox) {
                errorBox.classList.add('d-none');
            }

            if (profileForm) {
                forms.push(profileForm);
            }
            if (accessibilityForm) {
                forms.push(accessibilityForm);
            }
            Array.prototype.push.apply(forms, documentForms);
            if (createAllForm) {
                forms.push(createAllForm);
            }

            if (!forms.length) {
                return;
            }

            saveAllButton.disabled = true;
            saveAllButton.textContent = 'Speichere ...';

            var chain = Promise.all(Object.keys(legalEditors).map(function (inputId) {
                return saveLegalEditor(legalEditors[inputId]);
            }));
            forms.forEach(function (form) {
                chain = chain.then(function () {
                    return fetch(window.location.href, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
                        },
                        body: serializeForm(form, true)
                    }).then(function (response) {
                        if (!response.ok) {
                            throw new Error('Speichern fehlgeschlagen');
                        }
                    });
                });
            });

            chain.then(function () {
                window.location.reload();
            }).catch(function () {
                saveAllButton.disabled = false;
                saveAllButton.textContent = 'Alle Standardwerte speichern & Dokumente aktualisieren';
                window.alert('Mindestens ein Speicherschritt ist fehlgeschlagen. Bitte erneut versuchen.');
            });
        });
    }

    // Die Barrierefreiheitserklärung ist optional: „Alle speichern“ nimmt ihr Formular nur bei Änderungen mit.
    function initAccessibilityDirtyTracking() {
        var form = document.querySelector('form[data-legal-bulk-save-part="accessibility"]');
        if (!form) {
            return;
        }

        var markDirty = function (event) {
            if (event && event.target && event.target.hasAttribute && event.target.hasAttribute('data-legal-review-checkbox')) {
                return;
            }
            form.setAttribute('data-legal-dirty', '1');
        };
        form.addEventListener('input', markDirty);
        form.addEventListener('change', markDirty);
    }

    function initSubmitGuards() {
        document.querySelectorAll('form[method="post"]').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                if (form.dataset.submitting === '1') {
                    event.preventDefault();
                    return;
                }

                // Knöpfe erst nach dem Absenden sperren: ein gesperrter Absendeknopf fehlt sonst in den Formulardaten
                // (z. B. `publish_type` von „Speichern und Seite erstellen/aktualisieren“).
                form.dataset.submitting = '1';
                window.setTimeout(function () {
                    setFormPendingState(form, true);
                }, 0);
            });
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        var config = parseConfig('legal-sites-config');

        initLegalProfileRequirements(config);
        initProfileTabs();
        initPrivacyFeatureDetails();
        initDetectedFeatures();
        bindEditorForms();
        initLegalEditors(config);
        initTemplateLoadButtons(config);
        initGlobalSaveAction(config);
        initAccessibilityDirtyTracking();
        initSubmitGuards();
    });
})();
