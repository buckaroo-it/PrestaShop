/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * It is available through the world-wide-web at this URL:
 * http://opensource.org/licenses/afl-3.0.php
 *
 * @author    Buckaroo.nl <plugins@buckaroo.nl>
 * @copyright Copyright (c) Buckaroo B.V.
 * @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
 */
(function () {
    /**
     * Adds the checkout error alert. The message is set as text, never as markup.
     *
     * @param {Document} doc
     * @param {*} message
     * @returns {HTMLElement|null} the alert wrapper, or null when nothing was added
     */
    function renderBuckarooError(doc, message) {
        if (typeof message !== 'string' || message === '') {
            return null;
        }

        // '.cart-grid-body' is the classic multi-step checkout column;
        // '.checkout-grid__content' covers both the Hummingbird checkout and the
        // PrestaShop 9.2 one-page checkout, which do not render '.cart-grid-body'.
        const target = doc.querySelector(
            '.cart-grid-body, .checkout-grid__content, .one-page-checkout, #content'
        );

        if (!target) {
            return null;
        }

        const wrapper = doc.createElement('div');
        wrapper.className = 'js-buckaroo-payment-error';

        const alert = doc.createElement('article');
        alert.className = 'alert alert-danger';
        alert.setAttribute('role', 'alert');
        alert.setAttribute('data-alert', 'danger');

        const list = doc.createElement('ul');
        list.id = 'buckaroo-notifications';

        const item = doc.createElement('li');
        item.textContent = message;

        list.appendChild(item);
        alert.appendChild(list);
        wrapper.appendChild(alert);
        target.prepend(wrapper);

        return wrapper;
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { renderBuckarooError };

        return;
    }

    document.addEventListener('DOMContentLoaded', () => {
        renderBuckarooError(document, window.buckaroo_error_msg);
    });
})();
