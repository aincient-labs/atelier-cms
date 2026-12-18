/**
 * PostHog loader for bring-your-own analytics (DECISIONS 0550, 0588).
 *
 * PostHog's usual snippet is inline JS; Atelier renders none, so this static
 * file does what the snippet's init() does, configured only through its own
 * tag's data-api-key and data-api-host: it queues one init call on
 * window.posthog (`_i`, the queue PostHog's array.js reads on load) and loads
 * array.js from the matching assets host. The tag always ships consent-gated
 * (PostHog sets cookies by default); consent.js activates it once the visitor
 * accepts the Analytics category.
 */
(function () {
  'use strict';
  var self = document.currentScript;
  if (!self) {
    return;
  }
  var key = self.getAttribute('data-api-key') || '';
  var host = (self.getAttribute('data-api-host') || '').replace(/\/+$/, '');
  if (!/^phc_[A-Za-z0-9]{20,64}$/.test(key) || !/^https:\/\/[^\s"'<>]+$/.test(host)) {
    return;
  }
  if (window.posthog && window.posthog.__loaded) {
    return;
  }
  var queue = window.posthog = window.posthog || [];
  queue._i = queue._i || [];
  queue._i.push([key, { api_host: host }, 'posthog']);
  queue.__SV = 1;
  var s = document.createElement('script');
  s.async = true;
  // PostHog Cloud serves the library from its -assets host; a self-hosted
  // instance serves it from its own address (the snippet's own rule).
  s.src = host.replace('.i.posthog.com', '-assets.i.posthog.com') + '/static/array.js';
  document.head.appendChild(s);
})();
