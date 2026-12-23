/*
 * Shows that something asked for is being done, without leaving the page.
 *
 * Filling a list, saving attendance, a quick task: these talk to the server in
 * the background, and many screens said nothing while they did. This covers
 * all of them at once. While the server works on something a person asked for,
 * a thin bar runs along the top, and the button they pressed turns into a
 * spinner and takes no second press until the answer is back.
 *
 * Only what follows a person's own action counts: the checks the pages make by
 * themselves (new messages, the session clock) pass unseen. Anything inside
 * [data-no-progress] is left alone.
 *
 * Loaded by partials/loading-screen, which holds the styles and handles the
 * other case, going to another page. Without this file nothing breaks.
 */
(function () {
    'use strict';

    var BAR_MS = 250;           // quick answers never flash the bar
    var SLOW_MS = 10000;
    var ACTION_MS = 1000;       // a request this soon after an action belongs to it
    var PRESS_MS = 500;

    var acting = false, pressed = null, actingTimer = null, pressTimer = null;
    var running = 0, barTimer = null, slowTimer = null;

    var bar = document.createElement('div');
    bar.className = 'app-progress';
    bar.hidden = true;
    bar.setAttribute('aria-hidden', 'true');
    bar.appendChild(document.createElement('span'));

    var slow = document.createElement('div');
    slow.className = 'app-progress-slow';
    slow.hidden = true;
    slow.setAttribute('role', 'status');
    var script = document.currentScript;
    slow.textContent = (script && script.getAttribute('data-slow')) || 'Still working. Your connection seems slow.';

    document.body.appendChild(bar);
    document.body.appendChild(slow);

    /** The button to hold, if this is one that can be held. */
    function holdable(el) {
        var b = el && el.closest ? el.closest('button, a.btn, a.dropdown-item, input[type="button"], input[type="submit"]') : null;
        if (!b || b.closest('[data-no-progress]')) return null;
        // What opens and closes things must stay free to close them again.
        var s = '[data-bs-toggle], [data-toggle], [data-bs-dismiss], [data-dismiss], .btn-close, .close';
        return b.matches(s) ? null : b;
    }

    function act(button) {
        acting = true;
        clearTimeout(actingTimer);
        actingTimer = setTimeout(function () { acting = false; }, ACTION_MS);
        if (button) {
            pressed = button;
            clearTimeout(pressTimer);
            pressTimer = setTimeout(function () { pressed = null; }, PRESS_MS);
        }
    }

    window.addEventListener('click', function (e) {
        var b = holdable(e.target);
        if (b && b.classList.contains('is-working')) {
            e.preventDefault();
            e.stopImmediatePropagation();
            return;
        }
        if (e.target.closest && e.target.closest('[data-no-progress]')) return;
        // Enter in a text box "clicks" the form's button too. A scan desk sends
        // one card after another that way, so only a real press holds a button.
        var real = e.detail > 0 || (b && document.activeElement === b);
        act(real ? b : null);
    }, true);

    ['mousedown', 'mouseup', 'change', 'input', 'keydown', 'submit', 'drop'].forEach(function (type) {
        window.addEventListener(type, function (e) {
            if (e.target.closest && e.target.closest('[data-no-progress]')) return;
            act(null);
        }, true);
    });

    function hold(b) {
        b.appWorking = (b.appWorking || 0) + 1;
        if (b.appWorking > 1) return;
        if (window.getComputedStyle(b).position === 'static') b.classList.add('is-working-anchor');
        b.classList.add('is-working');
        b.setAttribute('aria-busy', 'true');
    }

    function free(b) {
        b.appWorking = Math.max(0, (b.appWorking || 1) - 1);
        if (b.appWorking) return;
        b.classList.remove('is-working', 'is-working-anchor');
        b.removeAttribute('aria-busy');
    }

    /** A request is leaving. Gives back what to call when it is over, or null. */
    function begin() {
        if (!acting) return null;
        var b = pressed, over = false;
        if (b) hold(b);
        if (++running === 1) {
            barTimer = setTimeout(function () { bar.hidden = false; }, BAR_MS);
            slowTimer = setTimeout(function () { slow.hidden = false; }, SLOW_MS);
        }
        return function () {
            if (over) return;
            over = true;
            if (b) free(b);
            if (--running === 0) {
                clearTimeout(barTimer);
                clearTimeout(slowTimer);
                bar.hidden = true;
                slow.hidden = true;
            }
        };
    }

    // jQuery, axios and the pages' own requests all end in one of these two.
    var send = XMLHttpRequest.prototype.send;
    XMLHttpRequest.prototype.send = function () {
        var end = begin();
        if (!end) return send.apply(this, arguments);
        this.addEventListener('loadend', end);
        try {
            return send.apply(this, arguments);
        } catch (err) {
            end();
            throw err;
        }
    };

    if (window.fetch) {
        var plainFetch = window.fetch;
        window.fetch = function () {
            var end = begin();
            var answer = plainFetch.apply(this, arguments);
            if (end) answer.then(end, end);
            return answer;
        };
    }
})();
