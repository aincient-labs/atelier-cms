/**
 * Google Analytics (gtag.js) loader for bring-your-own analytics (DECISIONS
 * 0550, 0587).
 *
 * Google's usual snippet is an external script plus inline JS; Atelier renders
 * no inline JS, so the inline half lives here as a static file, configured only
 * through the data-measurement-id attribute of its own <script> tag. The tag
 * always ships consent-gated (Google Analytics sets cookies); consent.js
 * activates it, copying the data-* attributes, once the visitor accepts the
 * Analytics category.
 */
(function () {
  'use strict';
  var self = document.currentScript;
  if (!self) {
    return;
  }
  var id = self.getAttribute('data-measurement-id') || '';
  if (!/^G-[A-Z0-9]{4,16}$/.test(id)) {
    return;
  }
  window.dataLayer = window.dataLayer || [];
  window.gtag = window.gtag || function () {
    window.dataLayer.push(arguments);
  };
  window.gtag('js', new Date());
  window.gtag('config', id);
  var s = document.createElement('script');
  s.async = true;
  s.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(id);
  document.head.appendChild(s);
})();
