/* The public website: what arrives on the screen, the window of pictures, the figures that count up.
   No library. The page is complete without it: nothing is hidden unless <html> has the class "js". */
(function () {
    'use strict';

    var calm = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;

    function all(what, inside) { return Array.prototype.slice.call((inside || document).querySelectorAll(what)); }

    // ── Things that come alive when they are seen ──

    function arrive(el) {
        el.classList.add('in');
        if (el.hasAttribute('data-count')) { count(el); }
    }

    /** A figure counts up once. The real figure is in the page from the start. */
    function count(el) {
        var to = Number(el.getAttribute('data-count')), begun = null;
        if (calm || !to) { return; }
        (function step(now) {
            begun = begun || now;
            var part = Math.min(1, (now - begun) / 1300);
            el.textContent = Math.round(to * (1 - Math.pow(1 - part, 3)));
            if (part < 1) { requestAnimationFrame(step); }
        })(performance.now());
    }

    var waiting = all('.fw-words, .fw-line, .fw-peek, .fw-wall, [data-count]');
    if (window.IntersectionObserver) {
        var watch = new IntersectionObserver(function (seen) {
            seen.forEach(function (s) { if (s.isIntersecting) { watch.unobserve(s.target); arrive(s.target); } });
        }, { threshold: .15 });
        waiting.forEach(function (el) { watch.observe(el); });
    } else {
        waiting.forEach(arrive);
    }

    // ── The window ──

    all('[data-stage]').forEach(function (stage) {
        var panes = all('.fw-pane', stage), dots = all('.fw-dot', stage), bar = stage.querySelector('.fw-steps'), play = stage.querySelector('.fw-play'),
            win = stage.querySelector('.fw-win'), at = 0, timer = null, stopped = calm, seen = true;

        if (panes.length < 2) { return; }

        function hold(i) { return Number(panes[i].getAttribute('data-hold') || 7) * 1000; }

        function show(i) {
            at = (i + panes.length) % panes.length;
            panes.forEach(function (p, n) {
                var on = n === at;
                p.classList.toggle('on', on);
                p.setAttribute('aria-hidden', on ? 'false' : 'true');
                p.inert = !on;
                if (on || n === (at + 1) % panes.length) {      // this picture and the next; the others wait until they are needed
                    all('img[data-src]', p).forEach(function (img) { img.src = img.getAttribute('data-src'); img.removeAttribute('data-src'); });
                }
            });
            dots.forEach(function (d, n) {
                d.classList.toggle('on', n === at);
                d.setAttribute('aria-current', n === at ? 'true' : 'false');
                d.style.setProperty('--hold', hold(n) / 1000 + 's');
            });
            win.style.setProperty('--edge', 'var(--c' + (at % 4 + 1) + ')');
            go();
        }

        function go() {
            clearTimeout(timer);
            bar.classList.toggle('is-paused', stopped || !seen);
            if (!stopped && seen) { timer = setTimeout(function () { show(at + 1); }, hold(at)); }
        }

        dots.forEach(function (d, n) { d.addEventListener('click', function () { show(n); }); });
        play.addEventListener('click', function () {
            stopped = !stopped;
            play.setAttribute('aria-pressed', stopped ? 'true' : 'false');
            play.setAttribute('aria-label', play.getAttribute(stopped ? 'data-go' : 'data-stop'));
            go();
        });
        play.setAttribute('aria-pressed', stopped ? 'true' : 'false');

        // A finger across the picture turns it.
        var from = null;
        win.addEventListener('touchstart', function (e) { from = e.touches[0]; }, { passive: true });
        win.addEventListener('touchend', function (e) {
            var to = e.changedTouches[0];
            if (from && Math.abs(to.clientX - from.clientX) > 50 && Math.abs(to.clientY - from.clientY) < 40) { show(at + (to.clientX < from.clientX ? 1 : -1)); }
            from = null;
        }, { passive: true });

        document.addEventListener('visibilitychange', function () { seen = !document.hidden; go(); });
        if (window.IntersectionObserver) {
            new IntersectionObserver(function (s) {
                var now = s[s.length - 1].isIntersecting;
                if (now !== seen) { seen = now; go(); }
            }, { threshold: .2 }).observe(win);
        }
        show(0);
    });

    // ── Back to the top ──

    var up = document.querySelector('.fw-up');
    if (up) {
        window.addEventListener('scroll', function () { up.classList.toggle('on', window.scrollY > 900); }, { passive: true });
        up.addEventListener('click', function () { window.scrollTo({ top: 0, behavior: calm ? 'auto' : 'smooth' }); });
    }
})();
