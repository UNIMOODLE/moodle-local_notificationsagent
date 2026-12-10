// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Module javascript to place new conditions.
 *
 * @module    notification_tabs
 * @category  Classes - autoloading
 * @copyright 2023, ISYC
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const TAB_PANE_IDS = ['nav-conditions', 'nav-exceptions', 'nav-actions'];

/**
 * Find a form control by partial id or name (Moodle quickform prefixes ids).
 *
 * @param {String} fragment Field name fragment
 * @returns {HTMLElement|null}
 */
const findFormControl = (fragment) => {
    return document.querySelector('[id*="' + fragment + '"], [name="' + fragment + '"]');
};

/**
 * Show the tab pane linked from a tab trigger (BS4/BS5 fallback when only one toggle attribute is active).
 *
 * @param {HTMLElement} trigger Tab link
 */
const activateTabPane = (trigger) => {
    const href = trigger.getAttribute('href');
    if (!href || !href.startsWith('#')) {
        return;
    }
    const pane = document.querySelector(href);
    if (!pane) {
        return;
    }

    const nav = document.getElementById('nav-tab');
    if (nav) {
        nav.querySelectorAll('[role="tab"]').forEach((link) => {
            link.classList.remove('active');
            link.setAttribute('aria-selected', 'false');
        });
    }

    trigger.classList.add('active');
    trigger.setAttribute('aria-selected', 'true');

    TAB_PANE_IDS.forEach((id) => {
        const tabPane = document.getElementById(id);
        if (tabPane) {
            tabPane.classList.remove('show', 'active');
        }
    });
    pane.classList.add('show', 'active');
};

/**
 * @param {String} idButton The button ID.
 * @param {String} idSelect The select ID.
 */
export const init = (idButton, idSelect) => {
    const button = findFormControl(idButton);
    const select = findFormControl(idSelect);
    if (!button || !select) {
        return;
    }

    button.addEventListener('click', function(ev) {
        if (select.selectedIndex < 0) {
            return;
        }

        // If select option is AC
        const selectDataset = select.options[select.selectedIndex].dataset;
        if (selectDataset.type) {
            ev.preventDefault();
            const selectValue = select.options[select.selectedIndex].value;
            const acTrigger = document.getElementById(selectValue);
            if (acTrigger) {
                acTrigger.click();
            }
        }
    });
};

/**
 * Keep the selected tab in the tab-target field so it is restored when the form is reloaded.
 */
export const initTabTarget = () => {
    const nav = document.getElementById('nav-tab');
    const tabtarget = document.querySelector('input[name="tab-target"]');
    if (!nav || !tabtarget) {
        return;
    }
    nav.addEventListener('click', (e) => {
        const tab = e.target.closest('[role="tab"]');
        if (!tab || !tab.id) {
            return;
        }
        e.preventDefault();
        tabtarget.value = tab.id;
        // Ensure pane visibility if Bootstrap tab API did not run (e.g. BS4 vs BS5 attribute mismatch).
        activateTabPane(tab);
    });
};

/**
 * Remove initialisation.
 * @param {String} removeSpan The span selector.
 * @param {String} submitRemove The button name.
 * @method init
 */
export const initRemove = (removeSpan, submitRemove) => {
    document.querySelectorAll('.' + removeSpan).forEach(function(link) {
        link.addEventListener('click', function(e) {
            const selector = document.querySelector('input[name="' + submitRemove + '"]');
            if (!selector) {
                return;
            }
            selector.value = e.target.id;
            selector.click();
        });
    });
};
