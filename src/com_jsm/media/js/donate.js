/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

// Donation form conveniences; the server validates everything again.
(() => {
    'use strict';

    document.querySelectorAll('[data-jsm-donate]').forEach((form) => {
        const amount = form.querySelector('[name="amount"]');
        const country = form.querySelector('[name="country"]');
        const tax = form.querySelector('[data-jsm-tax]');
        const taxInput = tax.querySelector('input');
        const presets = form.querySelectorAll('[data-jsm-amount]');

        const mark = () => presets.forEach((button) => {
            const chosen = amount.value !== '' && Number(amount.value) === Number(button.dataset.jsmAmount);
            button.classList.toggle('active', chosen);
            button.setAttribute('aria-pressed', chosen ? 'true' : 'false');
        });

        // Only Thai donors give a tax ID.
        const toggleTax = () => {
            const thai = country.value === 'TH';
            tax.hidden = !thai;
            taxInput.required = thai;
        };

        presets.forEach((button) => button.addEventListener('click', () => {
            amount.value = button.dataset.jsmAmount;
            mark();
        }));
        amount.addEventListener('input', mark);
        country.addEventListener('change', toggleTax);
        mark();
        toggleTax();
    });
})();
