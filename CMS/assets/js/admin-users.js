(function () {
    'use strict';

    function submitWithTemporarySubmitter(form) {
        if (!form) {
            return false;
        }

        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit();
            return true;
        }

        var submitter = document.createElement('button');
        submitter.type = 'submit';
        submitter.hidden = true;
        submitter.tabIndex = -1;
        submitter.setAttribute('aria-hidden', 'true');
        form.appendChild(submitter);
        submitter.click();
        submitter.remove();

        return true;
    }

    function submitFormAfterConfirmation(form) {
        if (!form) {
            return;
        }

        // Verzögert: window.confirm antwortet noch im submit-Ereignis, und darin ignoriert der Browser ein weiteres Absenden.
        window.setTimeout(function () {
            form.dataset.confirmedSubmit = '1';
            submitWithTemporarySubmitter(form);
        }, 0);
    }

    function setSubmittingState(form, isSubmitting) {
        if (!form) {
            return;
        }

        form.dataset.submitting = isSubmitting ? '1' : '0';

        var submitButton = form.querySelector('button[type="submit"]');
        if (submitButton) {
            submitButton.disabled = isSubmitting;
            submitButton.setAttribute('aria-disabled', isSubmitting ? 'true' : 'false');
        }
    }

    function openModal(modalId) {
        var modalElement = document.getElementById(modalId);
        if (!modalElement || typeof bootstrap === 'undefined' || !bootstrap.Modal) {
            return null;
        }

        return bootstrap.Modal.getOrCreateInstance(modalElement);
    }

    function ensureDeleteConfirmationModal() {
        var existingModal = document.getElementById('adminDeleteConfirmModal');
        if (existingModal) {
            return existingModal;
        }

        var wrapper = document.createElement('div');
        wrapper.innerHTML = ''
            + '<div class="modal modal-blur fade" id="adminDeleteConfirmModal" tabindex="-1" aria-hidden="true">'
            + '  <div class="modal-dialog modal-dialog-centered">'
            + '    <div class="modal-content">'
            + '      <div class="modal-header">'
            + '        <h5 class="modal-title">Wirklich löschen?</h5>'
            + '        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Schließen"></button>'
            + '      </div>'
            + '      <div class="modal-body">'
            + '        <p class="mb-2"><strong id="adminDeleteConfirmEntity"></strong></p>'
            + '        <p class="text-secondary mb-0">Diese Aktion kann nicht rückgängig gemacht werden.</p>'
            + '      </div>'
            + '      <div class="modal-footer">'
            + '        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Abbrechen</button>'
            + '        <button type="button" class="btn btn-danger" id="adminDeleteConfirmAccept">Löschen</button>'
            + '      </div>'
            + '    </div>'
            + '  </div>'
            + '</div>';

        document.body.appendChild(wrapper.firstElementChild);
        return document.getElementById('adminDeleteConfirmModal');
    }

    function requestDeleteConfirmation(entityLabel, onConfirm) {
        var modalElement = ensureDeleteConfirmationModal();
        var entityElement = document.getElementById('adminDeleteConfirmEntity');
        var acceptButton = document.getElementById('adminDeleteConfirmAccept');
        if (typeof onConfirm !== 'function') {
            return;
        }

        if (!modalElement || !entityElement || !acceptButton) {
            if (window.confirm('Wirklich löschen?\n\n' + (entityLabel || 'Ausgewählter Eintrag') + '\n\nDiese Aktion kann nicht rückgängig gemacht werden.')) {
                onConfirm();
            }
            return;
        }

        entityElement.textContent = entityLabel || 'Ausgewählter Eintrag';
        var modal = openModal('adminDeleteConfirmModal');
        if (!modal) {
            if (window.confirm('Wirklich löschen?\n\n' + (entityLabel || 'Ausgewählter Eintrag') + '\n\nDiese Aktion kann nicht rückgängig gemacht werden.')) {
                onConfirm();
            }
            return;
        }

        var handleConfirm = function () {
            acceptButton.removeEventListener('click', handleConfirm);
            modal.hide();
            onConfirm();
        };

        acceptButton.addEventListener('click', handleConfirm);
        modal.show();
    }

    function initUsersFilters() {
        var roleSelect = document.querySelector('.js-users-filter-role');
        var statusSelect = document.querySelector('.js-users-filter-status');
        var searchForm = document.querySelector('.js-users-search-form');

        if (!roleSelect || !statusSelect || !searchForm) {
            return;
        }

        function submitFilters() {
            var baseUrl = roleSelect.getAttribute('data-users-base-url') || statusSelect.getAttribute('data-users-base-url') || searchForm.getAttribute('data-users-base-url') || '';
            var searchInput = searchForm.querySelector('.js-users-search-input');
            var searchValue = searchInput ? searchInput.value.trim() : '';
            var query = new URLSearchParams();

            if (roleSelect.value !== '') {
                query.set('role', roleSelect.value);
            }
            if (statusSelect.value !== '') {
                query.set('status', statusSelect.value);
            }
            if (searchValue !== '') {
                query.set('q', searchValue);
            }

            window.location.href = baseUrl + (query.toString() !== '' ? '?' + query.toString() : '');
        }

        roleSelect.addEventListener('change', submitFilters);
        statusSelect.addEventListener('change', submitFilters);
    }

    function initUsersBulkActions() {
        var root = document.getElementById('usersListRoot');
        var bulkBar = document.getElementById('bulkBarUsers');
        var bulkForm = document.getElementById('bulkFormUsers');
        var countElement = document.getElementById('selectedCountUsers');
        var bulkActionSelect = bulkForm ? bulkForm.querySelector('[name="bulk_action"]') : null;
        var bulkSubmitButton = bulkForm ? bulkForm.querySelector('button[type="submit"]') : null;
        var confirmedField = bulkForm ? bulkForm.querySelector('input[name="bulk_confirmed"]') : null;
        var selectedIds = new Set();

        var bulkActionLabels = {
            activate: 'Benutzer aktivieren',
            deactivate: 'Benutzer deaktivieren',
            revoke_sessions: 'Sitzungen beenden',
            hard_delete: 'Benutzer löschen'
        };

        if (!root || !bulkBar || !bulkForm || !countElement || !bulkActionSelect || !bulkSubmitButton) {
            return;
        }

        setSubmittingState(bulkForm, false);

        function syncCheckboxes() {
            root.querySelectorAll('.bulk-row-check').forEach(function (checkbox) {
                checkbox.checked = selectedIds.has(String(checkbox.value));
            });

            var rowCheckboxes = Array.prototype.slice.call(root.querySelectorAll('.bulk-row-check'));
            var allSelected = rowCheckboxes.length > 0 && rowCheckboxes.every(function (checkbox) {
                return checkbox.checked;
            });

            root.querySelectorAll('.bulk-select-all').forEach(function (checkbox) {
                checkbox.checked = allSelected;
            });
        }

        function updateState() {
            countElement.textContent = String(selectedIds.size);
            bulkBar.classList.toggle('d-none', selectedIds.size === 0);
            var canSubmit = selectedIds.size > 0 && bulkActionSelect.value !== '';
            bulkSubmitButton.disabled = !canSubmit;
            bulkSubmitButton.setAttribute('aria-disabled', canSubmit ? 'false' : 'true');
            bulkSubmitButton.textContent = bulkActionLabels[bulkActionSelect.value] || 'Aktion wählen…';
            syncCheckboxes();
        }

        root.addEventListener('change', function (event) {
            var target = event.target;
            if (!(target instanceof HTMLInputElement)) {
                return;
            }

            if (target.classList.contains('bulk-row-check')) {
                if (target.checked) {
                    selectedIds.add(String(target.value));
                } else {
                    selectedIds.delete(String(target.value));
                }
                updateState();
                return;
            }

            if (target.classList.contains('bulk-select-all')) {
                root.querySelectorAll('.bulk-row-check').forEach(function (checkbox) {
                    checkbox.checked = target.checked;
                    if (target.checked) {
                        selectedIds.add(String(checkbox.value));
                    } else {
                        selectedIds.delete(String(checkbox.value));
                    }
                });
                updateState();
            }
        });

        bulkActionSelect.addEventListener('change', updateState);

        // Ohne „bulk_confirmed“ fragt der Server auf einer eigenen Seite nach.
        function setConfirmed(confirmed) {
            if (confirmedField) {
                confirmedField.value = confirmed ? '1' : '';
            }
        }

        bulkForm.addEventListener('submit', function (event) {
            // Vor der Sperre prüfen: Sie ist nach der Rückfrage schon gesetzt und hielte sonst das bestätigte Absenden auf.
            if (bulkForm.dataset.confirmedSubmit === '1') {
                bulkForm.dataset.confirmedSubmit = '0';
                return;
            }

            if (bulkForm.dataset.submitting === '1') {
                event.preventDefault();
                return;
            }

            setConfirmed(false);

            if (selectedIds.size === 0) {
                event.preventDefault();
                setSubmittingState(bulkForm, false);
                return;
            }

            if (bulkActionSelect.value === '') {
                event.preventDefault();
                setSubmittingState(bulkForm, false);
                bulkActionSelect.focus();
                return;
            }

            if (bulkActionSelect.value === 'hard_delete') {
                event.preventDefault();
                requestDeleteConfirmation('Ausgewählte Benutzer (' + selectedIds.size + ')', function () {
                    setConfirmed(true);
                    setSubmittingState(bulkForm, true);
                    submitFormAfterConfirmation(bulkForm);
                });
                return;
            }

            setSubmittingState(bulkForm, true);
        });

        // Zurück-Taste: Der Browser zeigt die Seite so, wie sie beim Absenden war.
        window.addEventListener('pageshow', function (event) {
            if (event.persisted) {
                setConfirmed(false);
                setSubmittingState(bulkForm, false);
                updateState();
            }
        });

        updateState();
    }

    function initRolesUi() {
        document.querySelectorAll('.cap-checkbox').forEach(function (checkbox) {
            function updateToggleLabel() {
                var toggle = checkbox.closest('.roles-permission-toggle');
                var label = toggle ? toggle.querySelector('.roles-permission-toggle__text') : null;
                if (label) {
                    label.textContent = checkbox.checked ? 'Erlaubt' : 'Nicht erlaubt';
                }
            }

            checkbox.addEventListener('change', updateToggleLabel);
            updateToggleLabel();
        });

        document.querySelectorAll('.toggle-group').forEach(function (button) {
            button.addEventListener('click', function () {
                var group = button.getAttribute('data-group') || '';
                var checkboxes = document.querySelectorAll('.cap-checkbox[data-group="' + group + '"]');
                var allChecked = Array.from(checkboxes).every(function (checkbox) {
                    return checkbox.checked;
                });
                checkboxes.forEach(function (checkbox) {
                    checkbox.checked = !allChecked;
                    checkbox.dispatchEvent(new Event('change'));
                });
            });
        });

        document.querySelectorAll('.js-edit-role').forEach(function (button) {
            button.addEventListener('click', function () {
                var role = button.getAttribute('data-role') || '';
                var currentInput = document.getElementById('edit_role_current');
                var slugInput = document.getElementById('edit_role_slug');
                if (currentInput) {
                    currentInput.value = role;
                }
                if (slugInput) {
                    slugInput.value = role;
                }
                var modal = openModal('editRoleModal');
                if (modal) {
                    modal.show();
                }
            });
        });

        document.querySelectorAll('.js-delete-role').forEach(function (button) {
            button.addEventListener('click', function () {
                var input = document.getElementById('delete_role_slug');
                if (input) {
                    input.value = button.getAttribute('data-role') || '';
                }
                var modal = openModal('deleteRoleModal');
                if (modal) {
                    modal.show();
                }
            });
        });

        document.querySelectorAll('.js-edit-capability').forEach(function (button) {
            button.addEventListener('click', function () {
                var capability = button.getAttribute('data-capability') || '';
                var currentInput = document.getElementById('edit_capability_current');
                var slugInput = document.getElementById('edit_capability_slug');
                if (currentInput) {
                    currentInput.value = capability;
                }
                if (slugInput) {
                    slugInput.value = capability;
                }
                var modal = openModal('editCapabilityModal');
                if (modal) {
                    modal.show();
                }
            });
        });

        document.querySelectorAll('.js-delete-capability').forEach(function (button) {
            button.addEventListener('click', function () {
                var input = document.getElementById('delete_capability_slug');
                if (input) {
                    input.value = button.getAttribute('data-capability') || '';
                }
                var modal = openModal('deleteCapabilityModal');
                if (modal) {
                    modal.show();
                }
            });
        });

        document.querySelectorAll('.js-delete-role-form').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                if (form.dataset.confirmedSubmit === '1') {
                    form.dataset.confirmedSubmit = '0';
                    return;
                }

                if (form.dataset.submitting === '1') {
                    event.preventDefault();
                    return;
                }

                var roleLabel = form.getAttribute('data-role-label') || 'Rolle';

                var confirmDelete = function () {
                    setSubmittingState(form, true);
                    submitFormAfterConfirmation(form);
                };

                event.preventDefault();

                requestDeleteConfirmation(roleLabel, confirmDelete);
            });
        });

        document.querySelectorAll('.js-delete-capability-form').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                if (form.dataset.confirmedSubmit === '1') {
                    form.dataset.confirmedSubmit = '0';
                    return;
                }

                if (form.dataset.submitting === '1') {
                    event.preventDefault();
                    return;
                }

                var capabilityLabel = form.getAttribute('data-capability-label') || 'Recht';

                var confirmDelete = function () {
                    setSubmittingState(form, true);
                    submitFormAfterConfirmation(form);
                };

                event.preventDefault();

                requestDeleteConfirmation(capabilityLabel, confirmDelete);
            });
        });
    }

    function initInlineToggleLists() {
        document.querySelectorAll('.js-inline-toggle-list').forEach(function (container) {
            var textElement = container.querySelector('.js-inline-toggle-list-text');
            var toggleButton = container.querySelector('.js-inline-toggle-list-button');
            if (!textElement || !toggleButton) {
                return;
            }

            toggleButton.addEventListener('click', function () {
                var isExpanded = toggleButton.getAttribute('aria-expanded') === 'true';
                var collapsedText = container.getAttribute('data-collapsed') || '';
                var expandedText = container.getAttribute('data-expanded') || '';
                var expandLabel = toggleButton.getAttribute('data-expand-label') || 'Alle anzeigen';
                var collapseLabel = toggleButton.getAttribute('data-collapse-label') || 'Weniger anzeigen';

                if (isExpanded) {
                    textElement.textContent = collapsedText;
                    toggleButton.textContent = expandLabel;
                    toggleButton.setAttribute('aria-expanded', 'false');
                    return;
                }

                textElement.textContent = expandedText;
                toggleButton.textContent = collapseLabel;
                toggleButton.setAttribute('aria-expanded', 'true');
            });
        });
    }

    function initUserDeleteActions() {
        var deleteButton = document.querySelector('[data-user-delete-id]');
        var deleteForm = document.getElementById('deleteUserForm');

        if (!deleteButton || !deleteForm) {
            return;
        }

        deleteButton.addEventListener('click', function () {
            if (deleteForm.dataset.submitting === '1') {
                return;
            }

            var userName = deleteButton.getAttribute('data-user-delete-name') || 'Benutzer';

            var confirmDelete = function () {
                deleteForm.dataset.submitting = '1';
                submitWithTemporarySubmitter(deleteForm);
            };

            requestDeleteConfirmation(userName, confirmDelete);
        });
    }

    function initUserRoleImpactPreview() {
        var dataElement = document.getElementById('userRoleImpactPreviewData');
        var roleSelect = document.getElementById('role');

        if (!dataElement || !roleSelect) {
            return;
        }

        var previewData;
        try {
            previewData = JSON.parse(dataElement.textContent || '{}');
        } catch (error) {
            return;
        }

        if (!previewData || !previewData.available || !previewData.roles) {
            return;
        }

        function byId(id) {
            return document.getElementById(id);
        }

        function setText(id, value) {
            var element = byId(id);
            if (element) {
                element.textContent = value || '–';
            }
        }

        function fillBadges(id, items, className, emptyText) {
            var container = byId(id);
            if (!container) {
                return;
            }

            container.textContent = '';
            if (!Array.isArray(items) || items.length === 0) {
                var empty = document.createElement('span');
                empty.className = 'text-secondary small';
                empty.textContent = emptyText || 'Keine Änderungen.';
                container.appendChild(empty);
                return;
            }

            items.forEach(function (item) {
                var badge = document.createElement('span');
                badge.className = className;
                badge.textContent = String(item || '');
                container.appendChild(badge);
            });
        }

        function formatDiff(added, removed, addedLabel, removedLabel) {
            var parts = [];
            if (Array.isArray(added) && added.length > 0) {
                parts.push(addedLabel + ': ' + added.join(', '));
            }
            if (Array.isArray(removed) && removed.length > 0) {
                parts.push(removedLabel + ': ' + removed.join(', '));
            }
            return parts.length > 0 ? parts.join(' · ') : 'Keine Änderung gegenüber der aktuellen Rolle.';
        }

        function setPackageBox(summary) {
            summary = summary || {};
            var box = byId('roleImpactPackageBox');
            if (box) {
                var severity = String(summary.severity || 'secondary');
                if (['info', 'warning', 'danger', 'success', 'secondary'].indexOf(severity) === -1) {
                    severity = 'secondary';
                }
                box.className = 'alert alert-' + severity + ' mb-0 py-2 px-3';
            }

            setText('roleImpactPackageTitle', String(summary.title || 'Paketwirkung'));
            setText('roleImpactPackageMessage', String(summary.message || 'Keine automatische Paketänderung.'));

            var current = String(summary.current_package || '–');
            if (Array.isArray(summary.group_packages) && summary.group_packages.length > 0) {
                current += ' · Gruppen: ' + summary.group_packages.join(', ');
            }
            setText('roleImpactPackageCurrent', 'Aktuell: ' + current);
        }

        function render() {
            var selectedRole = roleSelect.value || previewData.current_role || '';
            var role = previewData.roles[selectedRole] || previewData.roles[previewData.current_role] || null;
            if (!role) {
                return;
            }

            setText('roleImpactTargetLabel', String(role.label || selectedRole));
            setText('roleImpactGainedCount', String(role.gained_count || 0));
            setText('roleImpactLostCount', String(role.lost_count || 0));

            fillBadges('roleImpactMemberAreas', role.member_areas, 'badge bg-secondary-lt text-secondary', 'Keine Member-Bereiche sichtbar.');
            fillBadges('roleImpactPluginWidgets', role.plugin_widgets, 'badge bg-indigo-lt text-indigo', 'Keine Plugin-Widgets sichtbar oder registriert.');
            fillBadges('roleImpactGainedCaps', role.gained_capabilities, 'badge bg-success-lt text-success', 'Keine neuen Rechte.');
            fillBadges('roleImpactLostCaps', role.lost_capabilities, 'badge bg-warning-lt text-warning', 'Keine entfallenden Rechte.');

            setText('roleImpactMemberDiff', formatDiff(role.added_member_areas, role.removed_member_areas, 'Neu sichtbar', 'Nicht mehr sichtbar'));
            setText('roleImpactPluginDiff', formatDiff(role.added_plugin_widgets, role.removed_plugin_widgets, 'Neu sichtbar', 'Nicht mehr sichtbar'));
            setPackageBox(role.package_summary);
        }

        roleSelect.addEventListener('change', render);
        render();
    }

    document.addEventListener('DOMContentLoaded', function () {
        initUsersFilters();
        initUsersBulkActions();
        initUserDeleteActions();
        initUserRoleImpactPreview();
        initRolesUi();
        initInlineToggleLists();
    });
})();