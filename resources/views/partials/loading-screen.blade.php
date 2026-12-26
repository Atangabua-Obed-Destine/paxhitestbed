{{--
    The loading screen: something is happening. It looks and speaks like the one
    in EduTrust (edutrustshsm, partials/going), at the user's request.

    The moment a link, a button or a form is pressed, a bar runs along the top,
    what was pressed gets a small turning ring, and a card with the school's
    badge comes over the page until the next one is there. It says more when it
    takes long, and a second press does nothing: a double-clicked "Received"
    records a payment twice.

    First thing in <body>, and written here in full, so that it works while the
    rest of the page is still arriving.

    The hard part is knowing when NOT to show it. A new tab, a print popup or a
    dialog leaves the page exactly where it is, so a screen shown on those
    clicks would stay up for ever. A file leaves the page in place too, but says
    when it has come (App\Http\Middleware\MarkFileDownload), and that closes the
    screen. What was sent is never given up on a timer: it says it is still
    waiting, and offers to stop.

    In the desktop workspace (public/dashboard/js/workspace.js) it covers the tab
    that is loading and nothing else; the menus and the other tabs stay usable.

    Work done without leaving the page (a list filling, a save in the
    background) is public/dashboard/js/progress.js, loaded at the end.
--}}
@php $loadingBadge = \App\Support\AppIcons::url(192); @endphp
<div id="app-loading-bar" class="app-loading-bar is-here" aria-hidden="true"></div>
<div id="app-loading" class="app-loading" aria-hidden="true" role="status" aria-live="polite">
    <div class="app-loading__panel">
        <span class="app-loading__ring">@if ($loadingBadge)<img src="{{ $loadingBadge }}" alt="" width="34" height="34">@endif</span>
        <p><b class="app-loading__word">{{ __('One moment') }}</b><span class="app-loading__more"></span></p>
        <div class="app-loading__slow" hidden>
            <button type="button" class="app-loading__again" hidden>{{ __('Try again') }}</button>
            <button type="button" class="app-loading__stop">{{ __('Stop waiting') }}</button>
        </div>
    </div>
</div>
<div id="app-loading-note" class="app-loading-note" role="alert" hidden></div>

<style>
    .app-loading-bar, .app-progress span {
        height: 4px; transform: scaleX(0); transform-origin: 0 50%; opacity: 0;
        background: linear-gradient(90deg, #0f766e, #14b8a6 60%, #fbbf24);
    }
    .app-loading-bar { position: fixed; z-index: 100003; top: env(safe-area-inset-top, 0px); left: 0; width: 100%; pointer-events: none; }
    .app-loading-bar.is-here { animation: app-bar-here 12s .2s cubic-bezier(.1, .7, .3, 1) both; }
    .app-loading-bar.is-go { animation: app-bar-go 20s cubic-bezier(.08, .7, .25, 1) both; }
    .app-loading-bar.is-end { transform: scaleX(1); transition: transform .18s ease-out, opacity .25s .16s; }
    @keyframes app-bar-go { 0% { transform: scaleX(.02); opacity: 1; } 100% { transform: scaleX(.93); opacity: 1; } }
    @keyframes app-bar-here { 0% { transform: scaleX(.6); opacity: 1; } 100% { transform: scaleX(.96); opacity: 1; } }
    .loader-bg { display: none !important; }    /* the template's own bar, which this one replaces */

    .app-loading {
        position: fixed; inset: 0; z-index: 100001; display: none; place-items: center; padding: 24px; box-sizing: border-box;
        background: rgba(238, 240, 243, .82); cursor: progress;
    }
    /* Started in CSS, so it comes even while the browser is busy; a page that is there within a blink never shows it. */
    .app-loading.is-visible { display: grid; animation: app-loading-in .12s .04s ease-out both; }
    .app-loading.is-tab { z-index: 1015; }      /* over one tab, under the menus */
    .app-loading__panel {
        display: grid; justify-items: center; gap: 12px; box-sizing: border-box; width: 284px; max-width: 100%; padding: 22px 20px 20px;
        border: 1px solid #d6dbe1; border-radius: 14px; background: #fff; color: #0f172a; box-shadow: 0 24px 70px rgba(15, 23, 42, .25);
        font: 14.5px/1.45 "Segoe UI", system-ui, -apple-system, Roboto, Arial, sans-serif; text-align: center;
    }
    .app-loading__panel p { margin: 0; color: inherit; font: inherit; }
    .app-loading__panel .app-loading__word { display: block; color: #0f172a; font-size: 16px; font-weight: 600; }
    .app-loading__word::after { content: ''; display: inline-block; width: 1.2em; margin-right: -1.2em; text-align: left; animation: app-loading-dots 1.2s steps(1) infinite; }
    .app-loading__panel .app-loading__more:not(:empty) { display: block; margin-top: 4px; color: #475569; font-size: 14.5px; }
    .app-loading__ring { position: relative; display: grid; place-items: center; width: 60px; height: 60px; }
    .app-loading__ring::before { content: ''; position: absolute; inset: 0; box-sizing: border-box; border: 4px solid #d6dbe1; border-top-color: #14b8a6; border-radius: 50%; animation: app-turn .8s linear infinite; }
    .app-loading__ring img { display: block; width: 34px; height: 34px; border-radius: 6px; object-fit: contain; }
    .app-loading.is-still .app-loading__word::after { display: none; }
    .app-loading.is-still .app-loading__ring::before { animation: none; border-top-color: #d6dbe1; }
    .app-loading__slow { display: flex; flex-wrap: wrap; justify-content: center; gap: 8px; }
    .app-loading__slow[hidden], .app-loading__slow button[hidden], .app-loading-note[hidden], .app-progress[hidden], .app-progress-slow[hidden] { display: none; }
    .app-loading__slow button { min-height: 40px; margin: 0; padding: 0 15px; border: 1px solid #94a3b8; border-radius: 8px; background: #fff; color: #1e293b; font: inherit; font-size: 14.5px; font-weight: 600; cursor: pointer; }
    .app-loading__slow button:hover { background: #f1f5f9; }
    .app-loading__slow .app-loading__again { border-color: #1e293b; background: #1e293b; color: #fff; }
    .app-loading__slow .app-loading__again:hover { background: #334155; }
    .app-loading__slow button:focus-visible { outline: 3px solid #14b8a6; outline-offset: 2px; }
    @keyframes app-loading-in { from { opacity: 0; } }
    @keyframes app-loading-dots { 0% { content: ''; } 25% { content: '.'; } 50% { content: '..'; } 75% { content: '...'; } }
    @keyframes app-turn { to { transform: rotate(1turn); } }

    .app-loading-note {
        position: fixed; left: 50%; bottom: 34px; z-index: 100002; width: max-content; max-width: min(520px, calc(100vw - 32px)); padding: 12px 18px;
        transform: translateX(-50%); border-radius: 8px; background: #1e293b; color: #fff; font-size: 14px; line-height: 1.5; box-shadow: 0 8px 24px rgba(15, 23, 42, .3);
    }

    /* What was pressed: a ring beside its words, which stay readable; over it when it is only a picture. */
    [data-going] { cursor: progress !important; opacity: .7; transition: opacity .2s; }
    [data-going=ring]::after, [data-going=over]::after {
        content: ''; display: inline-block; box-sizing: border-box; width: 13px; height: 13px; margin: 0 0 0 7px; flex: none; vertical-align: -2px;
        border: 2px solid currentColor; border-right-color: transparent; border-radius: 50%; animation: app-turn .7s linear infinite;
    }
    [data-going=over]:not(.app-placed) { position: relative; }
    [data-going=over] > * { visibility: hidden; }
    [data-going=over]::after { position: absolute; top: 50%; left: 50%; margin: -6.5px 0 0 -6.5px; }

    /* Work going on without leaving the page (public/dashboard/js/progress.js). */
    .app-progress { position: fixed; top: 0; left: 0; right: 0; height: 4px; z-index: 100003; pointer-events: none; }
    .app-progress span { display: block; animation: app-bar-go 20s cubic-bezier(.08, .7, .25, 1) both; }
    .app-progress-slow { position: fixed; top: 10px; left: 50%; z-index: 100003; transform: translateX(-50%); pointer-events: none; padding: 6px 14px; border-radius: 999px; background: #1e293b; color: #fff; font-size: 13px; }

    @media (prefers-reduced-motion: reduce) {
        .app-loading-bar.is-here, .app-loading-bar.is-go, .app-progress span { animation-duration: .01s; }
        .app-loading__ring::before, [data-going]::after { animation-duration: 2.4s; }
    }
    @media print { .app-loading, .app-loading-bar, .app-loading-note, .app-progress, .app-progress-slow { display: none !important; } }
</style>

<script>
(function () {
    'use strict';

    if (window.appLoading) {
        return;
    }

    var T = {{ \Illuminate\Support\Js::from([
        'moment' => __('One moment'),
        'near' => __('Nearly there'), 'near_more' => __('The connection is slow right now. The page is on its way.'),
        'long' => __('This takes long'), 'long_more' => __('Wait a little more, or try again.'),
        'none_more' => __('Still no answer. Check your connection, or stop and try again.'),
        'still' => __('Still working on it'), 'still_more' => __('Keep this page open.'),
        'send_more' => __('Keep this page open. Please do not send it again.'),
        'unsure' => __('Still no answer'), 'unsure_more' => __('It may already have been saved: check before you send it again.'),
        'files' => __('Sending your files'), 'files_more' => __('Big files take a while. Keep this page open.'),
        'files_long' => __('Still sending your files'), 'files_long_more' => __('Keep this page open. Please do not send them again.'),
        'file' => __('Preparing your file'), 'file_more' => __('It opens or downloads by itself when it is ready.'),
        'off' => __('You are offline'), 'off_more' => __('Check your internet. Still waiting.'),
        'stopped' => __('You stopped waiting. What you sent may already have been saved: check before you send it again.'),
        'failed_form' => __('No answer came back. What you typed is still here, but it may already have been saved: check before you send it again.'),
        'failed_page' => __('No answer came back. Check your connection and try again.'),
    ]) }};

    var FILE_MARK = 'file_sent';    // the cookie App\Http\Middleware\MarkFileDownload leaves with a file
    var SOON = 3500, LONG = 12000, VERY_LONG = 60000, FILE_MAX = 120000;
    var HELD = 2500;                // one press opens one window

    var screenEl = document.getElementById('app-loading');
    var bar = document.getElementById('app-loading-bar');
    var slowEl = screenEl.querySelector('.app-loading__slow');
    var againEl = screenEl.querySelector('.app-loading__again');
    var badge = screenEl.querySelector('img');
    var noteEl = document.getElementById('app-loading-note');

    var kind = 'page';              // 'page': going somewhere; 'file': the same, to what looks like a file; 'form': sending something
    var files = false;              // and there are files in what is sent
    var href = null;                // where it leads, for "Try again"
    var area = null, owner = null;  // the part of the window it covers, and for which tab
    var stage = 0, timers = [], fileTimer = null, noteTimer = null, barTimer = null;
    var what = null;                // the thing that was pressed
    var lately = null;              // the link pressed last: { el, href, at }
    var held = null, heldAt = 0;    // what opened a window of its own a moment ago
    var quietUntil = 0;             // a click known to leave the page where it is

    var inTab = false;
    try { inTab = window.parent !== window && !!window.parent.WS_SHELL; } catch (e) { /* not ours */ }

    if (badge) {
        badge.addEventListener('error', function () { badge.remove(); });
    }

    // ── What it shows ──

    function visible() {
        return screenEl.classList.contains('is-visible');
    }

    /** @param {string} state is-here: this page is still arriving; is-go; is-end; or '' */
    function run(state) {
        clearTimeout(barTimer);
        bar.className = 'app-loading-bar' + (state ? ' ' + state : '');
        if (state === 'is-end') {
            barTimer = setTimeout(function () { run(''); }, 500);
        }
    }

    function ring(el) {
        if (!el || el.hasAttribute('data-going')) {
            return;
        }
        var style = getComputedStyle(el), like = 'ring';
        if (!el.textContent.trim() && el.firstElementChild) {
            like = 'over';
            el.classList.toggle('app-placed', style.position !== 'static');
        } else if (el.tagName !== 'BUTTON' && /^(rgba\(0, 0, 0, 0\)|transparent)$/.test(style.backgroundColor)) {
            like = '';              // a link in a line of text only fades
        }
        el.setAttribute('data-going', like);
    }

    function unring(el) {
        if (el) {
            el.removeAttribute('data-going');
            el.classList.remove('app-placed');
        }
    }

    function words(title, more, choices, still) {
        screenEl.querySelector('.app-loading__word').textContent = title;
        screenEl.querySelector('.app-loading__more').textContent = more || '';
        slowEl.hidden = !choices;
        againEl.hidden = !(choices && kind === 'page' && href);
        screenEl.classList.toggle('is-still', !!still);
    }

    /** What it says, by how long it has been: stage 0 at once, 1 soon, 2 long, 3 very long. */
    function tell() {
        if (navigator.onLine === false) {
            words(T.off, T.off_more, true, true);
        } else if (kind === 'form' && files) {
            stage < 2 ? words(T.files, T.files_more) : words(T.files_long, T.files_long_more, true);
        } else if (kind === 'file') {
            stage < 2 ? words(T.file, T.file_more) : words(T.long, T.file_more, true);
        } else if (stage === 0) {
            words(T.moment);
        } else if (kind === 'form') {
            stage === 1 ? words(T.still, T.still_more) : stage === 2 ? words(T.still, T.send_more, true) : words(T.unsure, T.unsure_more, true);
        } else {
            stage === 1 ? words(T.near, T.near_more) : words(T.long, stage === 2 ? T.long_more : T.none_more, true);
        }
    }

    function place() {
        // With a pop-up open the whole window is waiting on it, and is covered.
        var r = area && !document.body.classList.contains('modal-open') && area.getBoundingClientRect();
        screenEl.style.cssText = r && r.width ? 'inset:auto;left:' + r.left + 'px;top:' + r.top + 'px;width:' + r.width + 'px;height:' + r.height + 'px' : '';
        screenEl.classList.toggle('is-tab', !!(r && r.width));
    }

    function clearFileMark() {
        document.cookie = FILE_MARK + '=; Max-Age=0; path=/';
    }

    /**
     * @param {string} which 'page' or 'form'
     * @param {object} [more] href: where it leads; el: what was pressed; files: there are files in it;
     *                        area: the only part of the window to cover; owner: for whom (the workspace's tab)
     */
    function show(which, more) {
        more = more || {};
        var sending = which === 'form';
        var other = visible() && more.owner !== undefined && more.owner !== owner;

        if (visible() && !other) {
            // Sending outranks going: its warnings are the ones that matter.
            if (!sending || (kind === 'form' && !(more.files && !files))) {
                if (!what && more.el) { ring(what = more.el); }
                return;
            }
        } else {
            area = more.area || null;
            owner = more.owner === undefined ? null : more.owner;
        }
        if (other) {
            unring(what);
            what = null;
        }

        // A link the desktop workspace has taken over: it says only where to.
        if (!sending && !more.el && lately && Date.now() - lately.at < 1000) {
            more = { el: lately.el, href: more.href || lately.href };
        }

        files = !!more.files;
        href = more.href || null;
        kind = sending ? 'form' : (href && isFile(href) ? 'file' : 'page');
        if (more.el && more.el !== what) {
            unring(what);
            ring(what = more.el);
        }

        noteEl.hidden = true;
        stage = 0;
        tell();
        place();
        screenEl.classList.add('is-visible');
        screenEl.setAttribute('aria-hidden', 'false');
        run('is-go');

        // What was sent stays until its answer comes. It used to close by itself
        // after 15 seconds, which on a slow line looked like nothing was
        // happening and freed the button to be pressed, and sent, a second time.
        timers.forEach(clearTimeout);
        timers = [[1, SOON], [2, LONG], [3, VERY_LONG]].map(function (s) {
            return setTimeout(function () { stage = s[0]; tell(); }, s[1]);
        });
        if (kind === 'file') {
            timers.push(setTimeout(function () { close('file'); }, FILE_MAX));
        }

        // A file arriving leaves this page in place: that is the end of the wait.
        clearInterval(fileTimer);
        clearFileMark();
        fileTimer = setInterval(function () {
            if (document.cookie.indexOf(FILE_MARK + '=') !== -1) {
                clearFileMark();
                close('file');
            }
        }, 150);
    }

    function hide() {
        if (visible()) {
            run('is-end');
        }
        screenEl.classList.remove('is-visible');
        screenEl.setAttribute('aria-hidden', 'true');
        timers.forEach(clearTimeout);
        timers = [];
        clearInterval(fileTimer);
        unring(what);
        what = lately = area = owner = null;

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
        document.dispatchEvent(new CustomEvent('app-loading', { detail: { why: why, kind: was === 'form' ? 'form' : 'page' } }));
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
        // Over one tab, the workspace stops that tab, and not the others.
        if (!sending && !area) {
            window.stop();
        }

        close('stopped');

        if (sending) {
            note(T.stopped);
        }
    }

    /** Asked for once more. */
    function again() {
        var to = href;
        if (!visible() || !to || kind === 'form') {
            return;
        }
        if (area) {
            close('again');         // the workspace asks for it
            return;
        }
        hide();
        if (inTab) {
            window.parent.WS_SHELL.load(window, to, false);
            return;
        }
        show('page', { href: to });
        location.href = to;
    }

    /** No answer came, and the page that asked is still here. */
    function failed(which) {
        hide();
        note(which === 'form' ? T.failed_form : T.failed_page);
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
        return (form.getAttribute('method') || 'get').toLowerCase() === 'post' ? 'form' : 'page';
    }

    /** Where a search or a filter leads. Nothing for a form that saves. */
    function address(form, by) {
        if (kindOf(form) === 'form') {
            return null;
        }
        try {
            var to = new URL(form.getAttribute('action') || location.href, location.href), q = new URLSearchParams();
            new FormData(form).forEach(function (value, name) {
                if (typeof value === 'string') { q.append(name, value); }
            });
            if (by && by.name) { q.append(by.name, by.value); }
            to.search = q;
            return to.href;
        } catch (e) {
            return null;
        }
    }

    /** What show() needs to know of a form. */
    function about(form, by) {
        return {
            el: by || null,
            href: address(form, by),
            files: Array.prototype.some.call(form.elements, function (el) { return el.type === 'file' && el.files && el.files.length; })
        };
    }

    function opensNew(target) {
        return /^_+blank$/i.test(target || '');
    }

    /** Opened in a window of its own: a ring for a moment, so that one press opens one window. */
    function hold(key, el) {
        held = key;
        heldAt = Date.now();
        if (el && !el.hasAttribute('data-going')) {
            ring(el);
            setTimeout(function () { if (el !== what) { unring(el); } }, HELD);
        }
    }

    function isHeld(key) {
        return key === held && Date.now() - heldAt < HELD;
    }

    // ── Links ──

    /** A click that opens something elsewhere leaves this page where it is. */
    function opensElsewhere(event, link) {
        return event.ctrlKey || event.metaKey || event.shiftKey || event.altKey
            || event.button === 1
            || (link.target && link.target !== '' && link.target !== '_self');
    }

    /** Looks like a file by its address. It only chooses the words: what closes the screen is the file coming. */
    function isFile(url) {
        try { url = new URL(url, location.href); } catch (e) { return false; }
        return /(export|download|template|bank-file|\bcsv\b|\bexcel\b|\bpdf\b|\.(pdf|xlsx?|csv|docx?|zip)$)/i.test(url.pathname)
            || /[?&](download|export)=/i.test(url.search);
    }

    /** A stored file, which the web server hands out by itself: it is saved, and nothing says when it has come. */
    function isSaved(link) {
        return link.hasAttribute('download') || /\.(xlsx?|csv|docx?|pptx?|zip|rar)$/i.test(link.pathname || '');
    }

    /** A link that does something on this page rather than going anywhere. */
    function staysHere(link) {
        var raw = link.getAttribute('href');

        if (!raw || raw === '#' || raw.charAt(0) === '#' || /^(javascript|mailto|tel|blob|data):/i.test(raw)) {
            return true;
        }

        return link.hasAttribute('data-bs-toggle')      // modal, dropdown, tab, collapse
            || link.hasAttribute('data-toggle')
            || link.hasAttribute('data-lightbox')
            || link.getAttribute('role') === 'button'
            || link.hasAttribute('data-dismiss')
            || link.hasAttribute('data-bs-dismiss')
            || (!!link.hash && link.href.split('#')[0] === location.href.split('#')[0]);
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

        var plain = !event.button && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey;

        // Pressed again while it is on its way.
        if (plain && ((visible() && link === what) || isHeld(link))) {
            event.preventDefault();
            event.stopImmediatePropagation();
            return;
        }

        lately = null;

        if (staysHere(link) || isSaved(link) || opensElsewhere(event, link) || optedOut(link)) {
            quietUntil = Date.now() + 1000;
            if (plain && !staysHere(link) && !link.hasAttribute('download') && !optedOut(link)) {
                // (In a tab of the workspace, the window has taken a stored file over by then.)
                setTimeout(function () { if (!event.defaultPrevented || inTab) { hold(link, link); } }, 0);
            }
            return;
        }

        quietUntil = 0;
        lately = { el: link, href: link.href, at: Date.now() };

        // Asked again once every other handler has had its say: a "Are you
        // sure?" answered No, or a link that opens something here, goes nowhere.
        setTimeout(function () {
            if (!event.defaultPrevented) {
                show('page', { el: link, href: link.href });
            }
        }, 0);
    }, true);

    var onItsWay = null;        // the submit event being judged right now

    document.addEventListener('submit', function (event) {
        var form = event.target;

        if (form.hasAttribute('data-sending') || isHeld(form)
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
            if (!optedOut(form)) {
                setTimeout(function () { if (!event.defaultPrevented) { hold(form, pressed); } }, 0);
            }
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
            show(kindOf(form), about(form, pressed));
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
        show(kindOf(this), about(this, null));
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
    // a screen that was up when it left. (Not when a page first arrives: a link
    // may have been pressed on it already.)
    window.addEventListener('pageshow', function (event) { if (event.persisted) { hide(); run(''); } });
    window.addEventListener('pagehide', hide);

    ['offline', 'online'].forEach(function (name) {
        window.addEventListener(name, function () { if (visible()) { tell(); } });
    });
    window.addEventListener('resize', function () { if (visible()) { place(); } });

    screenEl.querySelector('.app-loading__stop').addEventListener('click', stop);
    againEl.addEventListener('click', again);

    document.addEventListener('keydown', function (event) {
        // Escape in an open menu or dialog closes that, and nothing else.
        if (event.key === 'Escape' && !event.defaultPrevented && !(area && document.querySelector('dialog[open]'))) {
            stop();
        }
    });

    // This page is still arriving. In a tab of the workspace the window says so.
    if (inTab) {
        run('');
    }
    document.addEventListener('DOMContentLoaded', function () {
        if (bar.classList.contains('is-here')) {
            run('is-end');
        }
    });

    // Anything on the page can ask for it: window.appLoading.show() / .hide().
    window.appLoading = {
        show: show, hide: hide, stop: stop, failed: failed, ring: ring, unring: unring, address: address,
        // The last click opened something elsewhere, which shows nothing.
        quiet: function () { return Date.now() < quietUntil; },
        // The workspace is about to ask the page whether it may be left.
        hush: function () { quietUntil = Math.max(quietUntil, Date.now() + 1); }
    };
})();
</script>
<script defer src="{{ asset('dashboard/js/progress.js') }}?v={{ @filemtime(public_path('dashboard/js/progress.js')) }}" data-slow="{{ __('Still working. Your connection seems slow.') }}"></script>
