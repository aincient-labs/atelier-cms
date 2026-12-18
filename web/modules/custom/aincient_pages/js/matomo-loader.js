/**
 * Matomo loader for bring-your-own analytics (DECISIONS 0550).
 *
 * Atelier renders no inline JS, so Matomo's usual snippet lives here as a
 * static file, configured only through the data-* attributes of its own
 * <script> tag: data-matomo-url (the tracker base, https) and data-site-id.
 * The tag ships consent-gated; consent.js activates it, copying the data-*
 * attributes, once the visitor accepts the Analytics category.
 */
(function () {
  'use strict';
  var self = document.currentScript;
  if (!self) {
    return;
  }
  var base = self.getAttribute('data-matomo-url') || '';
  var siteId = self.getAttribute('data-site-id') || '';
  if (!/^https:\/\//.test(base) || !/^[1-9][0-9]*$/.test(siteId)) {
    return;
  }
  if (base.charAt(base.length - 1) !== '/') {
    base += '/';
  }
  var _paq = (window._paq = window._paq || []);
  _paq.push(['setTrackerUrl', base + 'matomo.php']);
  _paq.push(['setSiteId', siteId]);
  _paq.push(['trackPageView']);
  _paq.push(['enableLinkTracking']);
  var s = document.createElement('script');
  s.async = true;
  s.src = base + 'matomo.js';
  document.head.appendChild(s);
})();
