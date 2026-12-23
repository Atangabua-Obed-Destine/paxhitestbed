{{--
    The loading screen, shown when a click really takes you somewhere.

    People double-click a slow page because nothing says the first click landed,
    and a double-clicked "Received" records a payment twice. So this does two
    jobs: it says the click landed, and it stops the same form being sent again
    while it is on its way.

    The hard part is knowing when NOT to show it. A download, a new tab or a
    print popup leaves the current page exactly where it is, so a screen shown on
    those clicks would stay up for ever — worse than showing nothing. Everything
    of that kind is listed below. A file sent by the application says so itself
    (App\Http\Middleware\MarkFileDownload) and closes the screen. It never closes
    on a timer: on a slow line it says it is still waiting, and offers to stop.

    Work done without leaving the page (a list filling, a save in the
    background) is public/dashboard/js/progress.js, loaded at the end.

    Included once by the admin and student layouts. Remove the include and the
    app behaves exactly as it did before.
--}}

@php
    // The same logo, found the same way, as the header above it
    // (admin/layouts/master.blade.php:130).
    $loadingLogo = optional(\App\Models\Setting::first())->logo_path;
@endphp

<div id="app-loading" class="app-loading" aria-hidden="true" role="status" aria-live="polite">
    <div class="app-loading__panel">
        @if ($loadingLogo && upload_exists('setting/' . $loadingLogo))
            <img class="app-loading__logo" src="{{ upload_asset('setting/' . $loadingLogo) }}" alt="">
        @endif

        <div class="app-loading__brand">EduTrust</div>
        <div class="app-loading__school">{{ institution_name() }}</div>

        <div class="app-loading__track"><span class="app-loading__fill"></span></div>

        <div class="app-loading__word">{{ __('Loading') }}<span class="app-loading__dots"><i>.</i><i>.</i><i>.</i></span></div>

        <div class="app-loading__slow" hidden
             data-page-slow="{{ __('Still loading. Your connection seems slow.') }}"
             data-page-long="{{ __('Still no answer. Check your connection, or stop and try again.') }}"
             data-page-failed="{{ __('No answer came back. Check your connection and try again.') }}"
             data-form-slow="{{ __('Still sending. Your connection seems slow. Please do not send it again.') }}"
             data-form-long="{{ __('Still no answer. It may already have been saved: check before you send it again.') }}"
             data-form-stopped="{{ __('You stopped waiting. What you sent may already have been saved: check before you send it again.') }}"
             data-form-failed="{{ __('No answer came back. What you typed is still here, but it may already have been saved: check before you send it again.') }}"
             data-offline="{{ __('There is no network at the moment. Still waiting.') }}">
            <p></p>
            <button type="button">{{ __('Stop waiting') }}</button>
        </div>
    </div>
</div>
<div id="app-loading-note" class="app-loading-note" role="alert" hidden></div>

<style>
    .app-loading {
        position: fixed;
        inset: 0;
        z-index: 2000;
        display: none;
        align-items: center;
        justify-content: center;
        background: rgba(255, 255, 255, 0.92);
        backdrop-filter: blur(2px);
    }
    .app-loading.is-visible { display: flex; }

    .app-loading__panel {
        text-align: center;
        padding: 28px 34px;
        /* Held back a moment: a page that answers quickly should never flash
           this up, which reads as a glitch rather than as progress. */
        opacity: 0;
        transform: translateY(6px);
        animation: app-loading-in .35s ease-out .25s forwards;
    }
    @keyframes app-loading-in { to { opacity: 1; transform: none; } }

    .app-loading__logo { max-height: 62px; max-width: 200px; margin-bottom: 14px; }

    .app-loading__brand {
        font-size: 22px;
        font-weight: 800;
        letter-spacing: 3px;
        text-transform: uppercase;
        /* Solid first: where gradient text is not honoured, the name must still
           be readable rather than transparent. The theme's own gradient
           (public/dashboard/css/style.css) is applied only where it works. */
        color: #16b1d9;
    }
    @supports ((-webkit-background-clip: text) or (background-clip: text)) {
        .app-loading__brand {
            background: linear-gradient(-135deg, #1de9b6 0%, #1dc4e9 100%);
            -webkit-background-clip: text;
            background-clip: text;
            color: transparent;
        }
    }
    .app-loading__school {
        margin-top: 2px;
        font-size: 11px;
        letter-spacing: 1.4px;
        text-transform: uppercase;
        color: #6c757d;
    }

    .app-loading__track {
        position: relative;
        width: 210px;
        height: 3px;
        margin: 18px auto 10px;
        overflow: hidden;
        border-radius: 3px;
        background: rgba(29, 196, 233, 0.16);
    }
    .app-loading__fill {
        position: absolute;
        top: 0;
        left: 0;
        height: 100%;
        width: 40%;
        border-radius: 3px;
        background: linear-gradient(-135deg, #1de9b6 0%, #1dc4e9 100%);
        animation: app-loading-slide 1.1s ease-in-out infinite;
    }
    @keyframes app-loading-slide {
        0% { left: -40%; width: 40%; }
        50% { width: 55%; }
        100% { left: 100%; width: 40%; }
    }

    .app-loading__word { font-size: 12px; color: #6c757d; letter-spacing: .6px; }
    .app-loading__dots i { font-style: normal; animation: app-loading-dot 1.2s infinite; }
    .app-loading__dots i:nth-child(2) { animation-delay: .2s; }
    .app-loading__dots i:nth-child(3) { animation-delay: .4s; }
    @keyframes app-loading-dot { 0%, 60%, 100% { opacity: .25; } 30% { opacity: 1; } }

    .app-loading__slow { margin-top: 16px; max-width: 320px; }
    .app-loading__slow[hidden], .app-loading-note[hidden] { display: none; }
    .app-loading__slow p { margin: 0 0 12px; font-size: 14px; line-height: 1.5; color: #334155; }
    .app-loading__slow button {
        min-height: 38px;
        padding: 7px 18px;
        border: 1px solid #94a3b8;
        border-radius: 6px;
        background: #fff;
        color: #1e293b;
        font-size: 14px;
        cursor: pointer;
    }
    .app-loading__slow button:hover { background: #f1f5f9; }
    .app-loading__slow button:focus-visible { outline: 3px solid #1dc4e9; outline-offset: 2px; }

    .app-loading-note {
        position: fixed;
        left: 50%;
        bottom: 34px;
        z-index: 2001;
        width: max-content;
        max-width: min(520px, calc(100vw - 32px));
        padding: 12px 18px;
        transform: translateX(-50%);
        border-radius: 8px;
        background: #1e293b;
        color: #fff;
        font-size: 14px;
        line-height: 1.5;
        box-shadow: 0 8px 24px rgba(15, 23, 42, .3);
    }

    /* Work going on without leaving the page (public/dashboard/js/progress.js). */
    .app-progress { position: fixed; top: 0; left: 0; right: 0; height: 3px; z-index: 2100; overflow: hidden; pointer-events: none; background: rgba(14, 165, 233, .18); }
    .app-progress[hidden] { display: none; }
    .app-progress span { position: absolute; top: 0; left: 0; width: 40%; height: 100%; background: #0ea5e9; animation: app-loading-slide 1.1s ease-in-out infinite; }
    .app-progress-slow {
        position: fixed; top: 10px; left: 50%; z-index: 2100; transform: translateX(-50%); pointer-events: none;
        padding: 6px 14px; border-radius: 999px; background: #1e293b; color: #fff; font-size: 13px;
    }
    .app-progress-slow[hidden] { display: none; }
    .is-working { cursor: progress !important; }
    button.is-working, a.is-working { color: transparent !important; text-shadow: none !important; }
    button.is-working > *, a.is-working > * { visibility: hidden; }
    .is-working-anchor { position: relative; }
    button.is-working::after, a.is-working::after {
        content: ""; position: absolute; top: 50%; left: 50%; width: 16px; height: 16px; margin: -8px 0 0 -8px;
        border: 2px solid #fff; border-top-color: #0f172a; border-radius: 50%; box-shadow: 0 0 0 1px rgba(15, 23, 42, .25); animation: app-working .8s linear infinite;
    }
    @keyframes app-working { to { transform: rotate(360deg); } }

    /* Nothing moves for anyone who asked for that; the screen still appears. */
    @media (prefers-reduced-motion: reduce) {
        .app-loading__panel { animation: none; opacity: 1; transform: none; }
        .app-loading__fill { animation: none; width: 100%; left: 0; }
        .app-loading__dots i { animation: none; opacity: 1; }
        .app-progress span { animation: none; width: 100%; }
        button.is-working::after, a.is-working::after { animation-duration: 3s; }
    }

    @media print { .app-loading, .app-loading-note, .app-progress, .app-progress-slow { display: none !important; } }
</style>

<script>
(function () {
    'use strict';

    var screenEl = document.getElementById('app-loading');

    if (!screenEl) {
        return;
    }

    var SLOW_MS = 10000;        // after this, say so and offer a way out
    var VERY_SLOW_MS = 60000;
    var FILE_MARK = 'file_sent'; // the cookie App\Http\Middleware\MarkFileDownload leaves with a file

    var slowEl = screenEl.querySelector('.app-loading__slow');
    var slowText = slowEl.querySelector('p');
    var noteEl = document.getElementById('app-loading-note');
    var timers = [];
    var fileTimer = null;
    var noteTimer = null;
    var kind = 'page';          // 'page': going somewhere; 'form': sending something
    var quietUntil = 0;         // a click known to leave the page where it is

    function visible() {
        return screenEl.classList.contains('is-visible');
    }

    function say(name) {
        return slowEl.getAttribute('data-' + kind + '-' + name) || slowEl.getAttribute('data-page-' + name);
    }

    function clearFileMark() {
        document.cookie = FILE_MARK + '=; Max-Age=0; path=/';
    }

    function show(what) {
        if (visible()) {
            // Sending outranks going: its warnings are the ones that matter.
            if (what === 'form') { kind = 'form'; }
            return;
        }

        kind = what === 'form' ? 'form' : 'page';
        slowEl.hidden = true;
        noteEl.hidden = true;
        screenEl.classList.add('is-visible');
        screenEl.setAttribute('aria-hidden', 'false');

        // It stays until the page answers. It used to close by itself after 15
        // seconds, which on a slow line looked like nothing was happening and
        // freed the button to be pressed, and sent, a second time.
        timers.forEach(clearTimeout);
        timers = [
            setTimeout(function () { slow('slow'); }, navigator.onLine === false ? 600 : SLOW_MS),
            setTimeout(function () { slow('long'); }, VERY_SLOW_MS)
        ];

        // A file arriving leaves this page in place: that is the end of the wait.
        clearInterval(fileTimer);
        clearFileMark();
        fileTimer = setInterval(function () {
            if (document.cookie.indexOf(FILE_MARK + '=') !== -1) {
                clearFileMark();
                close('file');
            }
        }, 300);
    }

    function slow(name) {
        slowText.textContent = navigator.onLine === false ? slowEl.getAttribute('data-offline') : say(name);
        slowEl.hidden = false;
    }

    function hide() {
        screenEl.classList.remove('is-visible');
        screenEl.setAttribute('aria-hidden', 'true');
        timers.forEach(clearTimeout);
        timers = [];
        clearInterval(fileTimer);

        // Nothing is on its way any more, so let the page be used again.
        Array.prototype.forEach.call(document.querySelectorAll('form[data-sending]'), function (form) {
            form.removeAttribute('data-sending');
            releaseButtons(form);
        });
    }

    /** Close it, and tell the desktop workspace why. */
    function close(why) {
        var was = kind;
        hide();
        document.dispatchEvent(new CustomEvent('app-loading', { detail: { why: why, kind: was } }));
    }

    function note(text) {
        noteEl.textContent = text;
        noteEl.hidden = false;
        clearTimeout(noteTimer);
        noteTimer = setTimeout(function () { noteEl.hidden = true; }, 15000);
    }

    /** The person chose to stop waiting. */
    function stop() {
        if (!visible()) {
            return;
        }

        var sending = kind === 'form';

        // What was sent cannot be called back, so its answer is still let in.
        if (!sending) {
            window.stop();
        }

        close('stopped');

        if (sending) {
            note(slowEl.getAttribute('data-form-stopped'));
        }
    }

    /** No answer came, and the page that asked is still here. */
    function failed(what) {
        hide();
        note(slowEl.getAttribute(what === 'form' ? 'data-form-failed' : 'data-page-failed'));
    }

    // ── Forms ──

    function submitButtons(form) {
        return Array.prototype.filter.call(form.elements, function (el) {
            return el.type === 'submit' || el.type === 'image';
        });
    }

    function lock(form) {
        form.setAttribute('data-sending', '1');

        submitButtons(form).forEach(function (button) {
            if (button.disabled) {
                return;
            }

            // Fixed width first, so a disabled button does not resize and shift
            // the buttons beside it.
            if (button.offsetWidth) {
                button.style.minWidth = button.offsetWidth + 'px';
            }

            button.disabled = true;
            button.setAttribute('data-loading-locked', '1');
        });
    }

    function releaseButtons(form) {
        submitButtons(form).forEach(function (button) {
            if (button.hasAttribute('data-loading-locked')) {
                button.disabled = false;
                button.removeAttribute('data-loading-locked');
            }
        });
    }

    function kindOf(form) {
        return (form.getAttribute('method') || 'get').toLowerCase() === 'get' ? 'page' : 'form';
    }

    function opensNew(target) {
        return /^_+blank$/i.test(target || '');
    }

    // ── Links ──

    /** A click that opens something elsewhere leaves this page where it is. */
    function opensElsewhere(event, link) {
        return event.ctrlKey || event.metaKey || event.shiftKey || event.altKey
            || event.button === 1
            || (link.target && link.target !== '' && link.target !== '_self');
    }

    /** A download streams a file; the page never navigates, so nothing to show. */
    function isDownload(link) {
        if (link.hasAttribute('download')) {
            return true;
        }

        var href = (link.getAttribute('href') || '').toLowerCase();

        return /\/[a-z0-9_-]*(download|export|print|invoice|receipt)[a-z0-9_-]*(\/|\?|$)/.test(href)
            || /\.(pdf|xlsx?|csv|docx?|zip|png|jpe?g)(\?|$)/.test(href);
    }

    /** A link that does something on this page rather than going anywhere. */
    function staysHere(link) {
        var href = link.getAttribute('href');

        if (!href || href === '#' || href.charAt(0) === '#' || /^(javascript|mailto|tel):/i.test(href)) {
            return true;
        }

        return link.hasAttribute('data-bs-toggle')      // modal, dropdown, tab, collapse
            || link.hasAttribute('data-toggle')
            || link.getAttribute('role') === 'button'
            || link.hasAttribute('data-dismiss')
            || link.hasAttribute('data-bs-dismiss');
    }

    /** Anything can opt out, itself or through an ancestor. */
    function optedOut(el) {
        return !!el.closest('.js-no-loading, [data-no-loading]');
    }

    document.addEventListener('click', function (event) {
        var link = event.target.closest ? event.target.closest('a') : null;

        if (!link || event.defaultPrevented) {
            return;
        }

        if (staysHere(link) || isDownload(link) || opensElsewhere(event, link) || optedOut(link)) {
            quietUntil = Date.now() + 1000;
            return;
        }

        // Asked again once every other handler has had its say: a "Are you
        // sure?" answered No, or a link that opens something here, goes nowhere.
        setTimeout(function () {
            if (!event.defaultPrevented) {
                show('page');
            }
        }, 0);
    }, true);

    var onItsWay = null;        // the submit event being judged right now

    document.addEventListener('submit', function (event) {
        var form = event.target;

        if (form.hasAttribute('data-sending')
            || (onItsWay && onItsWay.target === form && onItsWay !== event && !onItsWay.defaultPrevented)) {
            event.preventDefault();     // the second click of a double-click
            return;
        }

        // Blocked by the page's own validation, or by anything else: the page is
        // staying, so no screen and nothing locked.
        if (event.defaultPrevented) {
            return;
        }

        var pressed = event.submitter;

        if (optedOut(form) || opensNew(pressed && pressed.getAttribute('formtarget')) || opensNew(form.getAttribute('target'))) {
            quietUntil = Date.now() + 1000;
            return;
        }

        // The browser's own validation has already run by this point; if it
        // failed, submit never fires. This covers a form asked to skip it.
        if (form.noValidate === false && typeof form.checkValidity === 'function' && !form.checkValidity()) {
            return;
        }

        // Locked a moment later: by then the form's values, the pressed button's
        // among them, have been taken, and a page that handles the form itself
        // has said so.
        onItsWay = event;
        setTimeout(function () {
            if (onItsWay === event) {
                onItsWay = null;
            }

            if (event.defaultPrevented) {
                return;
            }

            lock(form);
            show(kindOf(form));
        }, 0);
    });

    // A form sent by a script (a filter that applies itself, a confirm dialog's
    // Yes) fires no submit event, and deserves the same.
    var plainSubmit = HTMLFormElement.prototype.submit;

    HTMLFormElement.prototype.submit = function () {
        if (this.hasAttribute('data-sending')) {
            return;
        }

        plainSubmit.call(this);

        if (optedOut(this) || opensNew(this.getAttribute('target'))) {
            quietUntil = Date.now() + 1000;
            return;
        }

        lock(this);
        show(kindOf(this));
    };

    // Everything else that leaves the page: a script that sends it somewhere.
    window.addEventListener('beforeunload', function (event) {
        if (Date.now() < quietUntil) {
            return;
        }

        setTimeout(function () {
            // The page asked "leave without saving?". Whatever was answered, a
            // page still here must not sit behind this screen.
            if (event.defaultPrevented || (typeof event.returnValue === 'string' && event.returnValue)) {
                close('stayed');
                return;
            }

            show('page');
        }, 0);
    });

    // Coming back with the Back button restores the page as it was — including
    // a screen that was up when it left.
    window.addEventListener('pageshow', hide);
    window.addEventListener('pagehide', hide);

    window.addEventListener('offline', function () {
        if (visible()) {
            slow('slow');
        }
    });

    slowEl.querySelector('button').addEventListener('click', stop);

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            stop();
        }
    });

    // Anything on the page can ask for it: window.appLoading.show() / .hide().
    // quiet(): the last click was a download or the like, which shows nothing.
    window.appLoading = {
        show: show, hide: hide, stop: stop, failed: failed,
        quiet: function () { return Date.now() < quietUntil; },
        // The workspace is about to ask the page whether it may be left.
        hush: function () { quietUntil = Math.max(quietUntil, Date.now() + 1); }
    };
})();
</script>
<script src="{{ asset('dashboard/js/progress.js') }}?v={{ @filemtime(public_path('dashboard/js/progress.js')) }}" data-slow="{{ __('Still working. Your connection seems slow.') }}"></script>
