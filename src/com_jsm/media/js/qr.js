/**
 * JSM - renders PromptPay QR codes from data-jsm-qr attributes with Joomla's bundled qrcode-generator.
 * The payload is generated on the server; this script only draws it.
 *
 * @license GNU General Public License version 2 or later
 */
((document, qrcode) => {
  'use strict';

  document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-jsm-qr]').forEach((target) => {
      const qr = qrcode(0, 'M');
      qr.addData(target.getAttribute('data-jsm-qr'));
      qr.make();
      target.innerHTML = qr.createSvgTag(6, 4, target.getAttribute('data-jsm-qr-alt') || '');
      const svg = target.querySelector('svg');
      if (svg) {
        svg.setAttribute('role', 'img');
        svg.style.maxWidth = '100%';
        svg.style.height = 'auto';
      }
    });
  });
})(document, window.qrcode);
