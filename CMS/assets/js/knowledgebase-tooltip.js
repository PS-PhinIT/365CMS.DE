(function () {
    'use strict';

    function createTooltip() {
        var tooltip = document.createElement('div');
        tooltip.className = 'cms-kb-tooltip';
        tooltip.id = 'cms-kb-tooltip';
        tooltip.setAttribute('role', 'tooltip');
        // Leer und unsichtbar nicht im Baum der Hilfsmittel: ein Tooltip ohne Text hat keinen Namen (axe `aria-tooltip-name`).
        tooltip.hidden = true;

        var title = document.createElement('span');
        title.className = 'cms-kb-tooltip__title';

        var body = document.createElement('span');
        body.className = 'cms-kb-tooltip__body';

        tooltip.append(title, body);
        document.body.appendChild(tooltip);
        return tooltip;
    }

    function positionTooltip(tooltip, target) {
        var rect = target.getBoundingClientRect();
        var tooltipRect = tooltip.getBoundingClientRect();
        // `position: fixed`: Koordinaten gelten ab dem sichtbaren Bereich, ohne Scrollversatz.
        var top = rect.top - tooltipRect.height - 14;
        var left = rect.left + (rect.width / 2) - (tooltipRect.width / 2);

        if (left < 12) {
            left = 12;
        }

        if (left + tooltipRect.width > window.innerWidth - 12) {
            left = Math.max(12, window.innerWidth - tooltipRect.width - 12);
        }

        if (top < 12) {
            top = rect.bottom + 14;
        }

        tooltip.style.top = top + 'px';
        tooltip.style.left = left + 'px';
    }

    document.addEventListener('DOMContentLoaded', function () {
        var tooltip = createTooltip();
        var titleNode = tooltip.querySelector('.cms-kb-tooltip__title');
        var bodyNode = tooltip.querySelector('.cms-kb-tooltip__body');
        var activeTarget = null;

        function hideTooltip() {
            tooltip.classList.remove('is-visible');
            tooltip.hidden = true;
            if (activeTarget) {
                activeTarget.removeAttribute('aria-describedby');
            }
            activeTarget = null;
        }

        function showTooltip(target) {
            var title = target.getAttribute('data-kb-tooltip-title') || '';
            var body = target.getAttribute('data-kb-tooltip-body') || '';
            if (!body) {
                hideTooltip();
                return;
            }

            titleNode.textContent = title;
            bodyNode.textContent = body;
            tooltip.hidden = false;
            tooltip.classList.add('is-visible');
            positionTooltip(tooltip, target);
            if (activeTarget && activeTarget !== target) {
                activeTarget.removeAttribute('aria-describedby');
            }
            target.setAttribute('aria-describedby', tooltip.id);
            activeTarget = target;
        }

        // Ausblenden ohne den Zeiger oder den Fokus zu bewegen (WCAG 1.4.13).
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && activeTarget) {
                hideTooltip();
            }
        });

        document.addEventListener('mouseover', function (event) {
            var target = event.target instanceof Element ? event.target.closest('.cms-kb-link[data-kb-tooltip-body]') : null;
            if (!target) {
                return;
            }
            showTooltip(target);
        });

        document.addEventListener('focusin', function (event) {
            var target = event.target instanceof Element ? event.target.closest('.cms-kb-link[data-kb-tooltip-body]') : null;
            if (!target) {
                return;
            }
            showTooltip(target);
        });

        document.addEventListener('mouseout', function (event) {
            if (!(event.target instanceof Element)) {
                return;
            }
            var target = event.target.closest('.cms-kb-link[data-kb-tooltip-body]');
            if (!target) {
                return;
            }
            if (event.relatedTarget instanceof Node && target.contains(event.relatedTarget)) {
                return;
            }
            hideTooltip();
        });

        document.addEventListener('focusout', function () {
            hideTooltip();
        });

        window.addEventListener('scroll', function () {
            if (activeTarget) {
                positionTooltip(tooltip, activeTarget);
            }
        }, { passive: true });

        window.addEventListener('resize', function () {
            if (activeTarget) {
                positionTooltip(tooltip, activeTarget);
            }
        });
    });
}());
