/**
 * @file
 * Slides island — progressive enhancement for the Slides section (0567,
 * studies/hero-carousel E-01: the gallery's scroll-snap + island pattern).
 *
 * Without this script a carousel is a scroll-snap track that still swipes and
 * scrolls, and a single slide is a static band. This adds: previous / next
 * buttons, one dot per slide, arrow keys on the track, and opt-in autoplay
 * following the W3C APG carousel pattern:
 *  - the rotation button is first in the section's tab order;
 *  - rotation stops while the pointer is over the section or focus is in it,
 *    and stops for good when the visitor presses the button or moves a slide;
 *  - it never starts under prefers-reduced-motion (the button then offers
 *    "Start slide rotation");
 *  - the track is aria-live="off" while rotating, "polite" otherwise.
 *
 * Vanilla, no framework, no build step; every class it toggles is in
 * slides.twig. Works in the static export (a plain deferred script).
 */
(function () {
  'use strict';

  var INTERVAL = 6000;

  function reduceMotion() {
    return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
  }

  function ready(fn) {
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', fn);
    }
    else {
      fn();
    }
  }

  /** The slide nearest the track's left edge. */
  function currentIndex(track, slides) {
    var left = track.scrollLeft;
    var best = 0;
    var bestDistance = Infinity;
    for (var i = 0; i < slides.length; i++) {
      var distance = Math.abs(slides[i].offsetLeft - track.offsetLeft - left);
      if (distance < bestDistance) {
        bestDistance = distance;
        best = i;
      }
    }
    return best;
  }

  function initCarousel(section) {
    var track = section.querySelector('[data-slides-track]');
    var controls = section.querySelector('[data-slides-controls]');
    if (!track || !controls) {
      return null;
    }
    var slides = track.querySelectorAll('[data-slides-slide]');
    var prev = controls.querySelector('[data-slides-prev]');
    var next = controls.querySelector('[data-slides-next]');
    var dots = controls.querySelectorAll('[data-slides-dot]');
    var rotation = section.querySelector('[data-slides-rotation]');
    // The index the island last moved to; scroll events correct it when the
    // visitor swipes. Kept so a programmatic move is known before it lands.
    var index = 0;

    function show(i, user) {
      index = (i + slides.length) % slides.length;
      var target = slides[index];
      if (user) {
        stop(true);
      }
      track.scrollTo({left: target.offsetLeft - track.offsetLeft, behavior: reduceMotion() ? 'auto' : 'smooth'});
      mark(index);
    }

    function mark(i) {
      for (var d = 0; d < dots.length; d++) {
        if (d === i) {
          dots[d].setAttribute('aria-current', 'true');
        }
        else {
          dots[d].removeAttribute('aria-current');
        }
      }
      // Wrap only while rotating; a visitor stepping by hand stops at the ends.
      prev.disabled = !rotating && i === 0;
      next.disabled = !rotating && i === slides.length - 1;
    }

    // ── Autoplay (opt-in: data-slides-autoplay) ─────────────────────────────
    var wanted = section.hasAttribute('data-slides-autoplay');
    var rotating = false;
    var paused = false;
    var timer = null;

    function tick() {
      timer = window.setTimeout(function () {
        if (rotating && !paused) {
          show(index + 1, false);
        }
        tick();
      }, INTERVAL);
    }

    function setButton() {
      if (!rotation) {
        return;
      }
      rotation.setAttribute('aria-label', rotating ? 'Stop slide rotation' : 'Start slide rotation');
      var pauseIcon = rotation.querySelector('[data-slides-icon-pause]');
      var playIcon = rotation.querySelector('[data-slides-icon-play]');
      if (pauseIcon && playIcon) {
        pauseIcon.classList.toggle('hidden', !rotating);
        playIcon.classList.toggle('hidden', rotating);
      }
    }

    function start() {
      rotating = true;
      track.setAttribute('aria-live', 'off');
      if (timer === null) {
        tick();
      }
      setButton();
      mark(index);
    }

    function stop(forGood) {
      if (!rotating && !forGood) {
        return;
      }
      if (forGood) {
        rotating = false;
        if (timer !== null) {
          window.clearTimeout(timer);
          timer = null;
        }
        track.setAttribute('aria-live', 'polite');
        setButton();
        mark(index);
      }
    }

    if (wanted && rotation) {
      rotation.classList.remove('hidden');
      rotation.classList.add('inline-flex');
      rotation.addEventListener('click', function () {
        if (rotating) {
          stop(true);
        }
        else {
          paused = false;
          start();
        }
      });
      // Pause (not stop) while the pointer is over the section or focus is
      // inside it; resume when both have left.
      var hover = false;
      var focus = false;
      var sync = function () {
        paused = hover || focus;
      };
      section.addEventListener('mouseenter', function () { hover = true; sync(); });
      section.addEventListener('mouseleave', function () { hover = false; sync(); });
      section.addEventListener('focusin', function () { focus = true; sync(); });
      section.addEventListener('focusout', function (event) {
        if (!section.contains(event.relatedTarget)) {
          focus = false;
          sync();
        }
      });
      if (!reduceMotion()) {
        start();
      }
      else {
        setButton();
      }
    }

    // ── Manual controls ─────────────────────────────────────────────────────
    var pending = false;
    track.addEventListener('scroll', function () {
      if (!pending) {
        pending = true;
        window.requestAnimationFrame(function () {
          pending = false;
          index = currentIndex(track, slides);
          mark(index);
        });
      }
    }, {passive: true});
    prev.addEventListener('click', function () { show(index - 1, true); });
    next.addEventListener('click', function () { show(index + 1, true); });
    Array.prototype.forEach.call(dots, function (dot) {
      dot.addEventListener('click', function () {
        show(parseInt(dot.getAttribute('data-slides-dot'), 10) || 0, true);
      });
    });
    track.addEventListener('keydown', function (event) {
      if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
        event.preventDefault();
        var to = index + (event.key === 'ArrowRight' ? 1 : -1);
        if (to >= 0 && to < slides.length) {
          show(to, true);
        }
      }
    });
    // A touch swipe is the visitor taking over too.
    track.addEventListener('touchstart', function () { stop(true); }, {passive: true});

    controls.classList.remove('hidden');
    controls.classList.add('flex');
    // The controls replace the scrollbar (it stays for the no-JS track).
    track.setAttribute('data-enhanced', '');
    mark(index);
    return {
      show: show,
      state: function () {
        return {index: index, rotating: rotating, paused: paused};
      },
    };
  }

  ready(function () {
    Array.prototype.forEach.call(document.querySelectorAll('[data-slides="carousel"]'), function (section) {
      var api = initCarousel(section);
      if (api) {
        section.slidesIsland = api;
      }
    });
  });
})();
