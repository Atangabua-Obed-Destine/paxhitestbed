/*
 * The activity bubble (resources/views/components/activity-bubble.blade.php, styles:
 * public/dashboard/css/activity-bubble.css). Modelled on PosInnova's activity widget.
 * Config in window.PAX_ACT: {portal, list, ask, data, left, L}.
 *
 * Inside a workspace tab (an iframe) it does not run: the top window shows it.
 * On each render it sends `pax:activity` {needs, total} so the staff workspace's
 * status bar can show the count; window.paxActivity.{open, toggle, refresh, ask}.
 */
(function () {
    'use strict';
    var C = window.PAX_ACT;
    var root = document.getElementById('pax_act');
    if (!C || !root) { return; }
    var panel = document.getElementById('pax_act_panel'), back = document.getElementById('pax_act_back');
    try { if (window.self !== window.top) { root.remove(); panel.remove(); back.remove(); return; } } catch (e) { root.remove(); return; }

    var L = C.L, PORTAL = C.portal;
    var REMIND_MS = 180000, BOX = 68, PEEK_MS = 6000;
    var $ = function (id) { return document.getElementById(id); };
    var btn = $('pax_act_btn'), badge = $('pax_act_badge'), list = $('pax_act_list'), peek = $('pax_act_peek');
    var esc = function (s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; };
    var fill = function (t, o) { return String(t).replace(/:(\w+)/g, function (m, k) { return o[k] !== undefined ? o[k] : m; }); };
    var ls = { get: function (k) { try { return localStorage.getItem(k); } catch (e) { return null; } }, set: function (k, v) { try { localStorage.setItem(k, v); } catch (e) { /* private mode */ } } };
    var ss = { get: function (k, d) { try { var v = sessionStorage.getItem(k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } },
               set: function (k, v) { try { sessionStorage.setItem(k, JSON.stringify(v)); } catch (e) { /* private mode */ } } };
    var K = function (k) { return 'pax_act_' + PORTAL + '_' + k; };

    /* ---------------------------------------------------------- sound */
    var muted = function () { return ls.get('pax_act_mute') === '1'; };
    var audio = null, lastChime = ss.get(K('chime'), 0);
    function chime() {
        lastChime = Date.now(); ss.set(K('chime'), lastChime);
        if (muted()) { return; }
        try {
            audio = audio || new (window.AudioContext || window.webkitAudioContext)();
            if (audio.state === 'suspended') { audio.resume(); }
            [0, 0.35].forEach(function (at, i) {
                var o = audio.createOscillator(), g = audio.createGain(), t = audio.currentTime + at;
                o.type = 'sine'; o.frequency.value = i % 2 ? 660 : 880;
                g.gain.setValueAtTime(0.0001, t); g.gain.exponentialRampToValueAtTime(0.5, t + 0.02); g.gain.exponentialRampToValueAtTime(0.0001, t + 0.3);
                o.connect(g); g.connect(audio.destination); o.start(t); o.stop(t + 0.32);
            });
        } catch (e) { /* no sound on this browser */ }
        try { if (navigator.vibrate && (!navigator.userActivation || navigator.userActivation.hasBeenActive)) { navigator.vibrate([200, 100, 200]); } } catch (e) { /* ignore */ }
    }
    ['click', 'keydown', 'touchstart'].forEach(function (ev) {
        document.addEventListener(ev, function () {
            try { audio = audio || new (window.AudioContext || window.webkitAudioContext)(); if (audio.state === 'suspended') { audio.resume(); } } catch (e) { /* ignore */ }
        }, { once: true, passive: true });
    });
    function muteLabel() { $('pax_act_mute').textContent = muted() ? L.sound_off : L.sound_on; }
    $('pax_act_mute').addEventListener('click', function () { ls.set('pax_act_mute', muted() ? '0' : '1'); muteLabel(); if (!muted()) { chime(); } });

    var baseTitle = document.title, flash = null, flashN = 0;
    function titleFlash(n) {
        if (n === flashN) { return; }
        flashN = n; clearInterval(flash); flash = null; document.title = baseTitle;
        if (!n) { return; }
        var on = false, t = fill(L.flash, { n: n });
        flash = setInterval(function () { on = !on; document.title = on ? t : baseTitle; }, 1000);
    }

    /* ---------------------------------------------------------- where it sits (drag, snap, remembered) */
    var pos = { right: ls.get(K('right')) !== '0', y: parseFloat(ls.get(K('y'))) };
    if (!(pos.y >= 0 && pos.y <= 0.95)) { pos.y = 0.72; }
    // offsetParent is null for fixed elements (the tab bar is one), so ask the layout instead
    var visible = function (el) {
        if (!el || getComputedStyle(el).display === 'none' || getComputedStyle(el).visibility === 'hidden') { return 0; }
        var r = el.getBoundingClientRect();
        return r.height && r.top < window.innerHeight ? Math.max(0, window.innerHeight - r.top) : 0;
    };
    function bounds() {
        // clear of the student phone tab bar and the staff workspace status bar
        return { top: 8, bottom: Math.max(8, window.innerHeight - BOX - 8 - below()) };
    }
    var clamp = function (v, a, b) { return Math.min(Math.max(v, a), b); };
    function place() {
        var b = bounds();
        root.style.top = clamp(pos.y * window.innerHeight, b.top, b.bottom) + 'px';
        var edge = window.innerWidth < 768 ? 4 : 18;
        root.style.left = (pos.right ? window.innerWidth - BOX - edge : edge) + 'px';
        root.style.right = 'auto';
        root.classList.toggle('pax-act-left', !pos.right);
        if (!panel.hidden) { placePanel(); }
    }
    window.addEventListener('resize', place);

    var drag = null, dragged = false;
    btn.addEventListener('pointerdown', function (e) {
        if (e.button) { return; }
        drag = { x: e.clientX, y: e.clientY, l: root.offsetLeft, t: root.offsetTop, moved: false };
        try { btn.setPointerCapture(e.pointerId); } catch (er) { /* ignore */ }
    });
    btn.addEventListener('pointermove', function (e) {
        if (!drag) { return; }
        var dx = e.clientX - drag.x, dy = e.clientY - drag.y;
        if (!drag.moved && Math.sqrt(dx * dx + dy * dy) < 6) { return; }
        drag.moved = true; root.classList.add('pax-act-drag'); hidePeek();
        var b = bounds();
        root.style.left = clamp(drag.l + dx, 0, window.innerWidth - BOX) + 'px';
        root.style.top = clamp(drag.t + dy, b.top, b.bottom) + 'px';
    });
    function endDrag() {
        if (!drag) { return; }
        if (drag.moved) {
            pos.right = root.offsetLeft + BOX / 2 > window.innerWidth / 2;
            pos.y = clamp(root.offsetTop / window.innerHeight, 0, 0.95);
            ls.set(K('right'), pos.right ? '1' : '0'); ls.set(K('y'), pos.y.toFixed(4));
            dragged = true; root.classList.remove('pax-act-drag'); place();
        }
        drag = null;
    }
    btn.addEventListener('pointerup', endDrag);
    btn.addEventListener('pointercancel', endDrag);
    btn.addEventListener('click', function () {
        if (dragged) { dragged = false; return; }
        if (panel.hidden) { openPanel(); } else { closePanel(); }
    });

    /* ---------------------------------------------------------- the panel */
    var phone = function () { return window.innerWidth < 768; };
    // what sits along the bottom of the screen: the student phone tab bar, the staff workspace status bar
    var below = function () { return visible(document.querySelector('.app-nav')) + visible($('ws-status')); };
    function placePanel() {
        if (phone()) {   // a sheet from the bottom, standing on the tab bar
            panel.style.left = panel.style.right = panel.style.top = panel.style.bottom = '';
            panel.style.setProperty('--pax-act-below', below() + 'px');
            return;
        }
        var w = Math.min(panel.offsetWidth || 380, window.innerWidth - 24), h = panel.offsetHeight || 420, floor = window.innerHeight - below();
        var anchor = root.hidden ? null : root.getBoundingClientRect();
        var left, top;
        if (anchor && anchor.width) {
            left = pos.right ? anchor.left - w - 6 : anchor.right + 6;
            top = anchor.top + anchor.height / 2 - h / 2;
        } else {   // opened from the workspace status bar with no bubble showing
            left = window.innerWidth - w - 18; top = floor - h - 12;
        }
        panel.style.left = clamp(left, 12, window.innerWidth - w - 12) + 'px';
        panel.style.top = clamp(top, 12, floor - h - 12) + 'px';
        panel.style.right = 'auto'; panel.style.bottom = 'auto';
    }
    function openPanel() {
        hidePeek();
        panel.hidden = false; back.hidden = !phone();
        btn.setAttribute('aria-expanded', 'true');
        muteLabel(); placePanel();
        setTimeout(function () { var f = panel.querySelector('.pax-act-go') || $('pax_act_close'); if (f) { f.focus(); } }, 30);
        poll(true);
    }
    function closePanel(focusBack) {
        if (panel.hidden) { return; }
        panel.hidden = true; back.hidden = true;
        btn.setAttribute('aria-expanded', 'false');
        if (focusBack !== false && !root.hidden) { btn.focus(); }
    }
    $('pax_act_close').addEventListener('click', function () { closePanel(); });
    back.addEventListener('click', function () { closePanel(false); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !panel.hidden) { closePanel(); } });
    document.addEventListener('pointerdown', function (e) {
        if (panel.hidden || panel.contains(e.target) || root.contains(e.target)) { return; }
        if (e.target.closest && e.target.closest('[data-pax-act-toggle]')) { return; }
        closePanel(false);
    }, true);

    /* ---------------------------------------------------------- the list */
    var GROUPS = ['now', 'unfinished', 'progress', 'remind'];
    var items = [], lastData = null;
    var today = function () { var d = new Date(); return d.getFullYear() + '-' + (d.getMonth() + 1) + '-' + d.getDate(); };
    var snoozed = function () { try { var m = JSON.parse(ls.get(K('later')) || '{}'); return m && typeof m === 'object' ? m : {}; } catch (e) { return {}; } };

    function rowHtml(it) {
        var act = it.url ? '<a class="pax-act-go" href="' + esc(it.url) + '">' + esc(it.label || '›') + '</a>' : '';
        // a line with a quick task on this page opens it in the bubble (activity-tasks.js); the link stays the way there otherwise
        if (it.task && C.tasks && C.tasks[it.task]) {
            act = '<a class="pax-act-go" href="' + esc(it.url || '#') + '" data-pax-task="' + esc(it.task) + '">' + esc(it.label || '›') + '</a>';
        }
        if (it.snooze) {
            act = '<span class="pax-act-acts">' + act + '<button type="button" class="pax-act-later" data-later="' + esc(it.key) + '" title="' + esc(L.later_title) + '">' + esc(L.later) + '</button></span>';
        }
        return '<div class="pax-act-row pax-g-' + esc(it.group) + '" data-key="' + esc(it.key) + '">'
            + '<span class="pax-act-ic" style="background:' + esc(it.color) + '22;color:' + esc(it.color) + '"><i class="fas ' + esc(it.icon) + '" aria-hidden="true"></i></span>'
            + '<span class="pax-act-tx"><b>' + esc(it.title) + '</b><small>' + esc(it.sub) + '</small></span>'
            + act + '</div>';
    }
    list.addEventListener('click', function (e) {
        var l = e.target.closest('button.pax-act-later');
        if (!l) { return; }
        var m = snoozed(), t = today();
        Object.keys(m).forEach(function (k) { if (m[k] !== t) { delete m[k]; } });
        m[l.getAttribute('data-later')] = t;
        ls.set(K('later'), JSON.stringify(m));
        render(lastData);
    });

    // what needs the person was seen at which count: something new, or a count that grew, chimes
    var seen = ss.get(K('seen'), null), peekTimer = null;
    function hidePeek() { clearTimeout(peekTimer); peek.hidden = true; }
    function showPeek(it) {
        if (!panel.hidden || root.hidden) { return; }
        peek.querySelector('b').textContent = it.peek || L.peek;
        peek.querySelector('span').textContent = it.title;
        peek.hidden = false;
        clearTimeout(peekTimer); peekTimer = setTimeout(hidePeek, PEEK_MS);
    }
    peek.addEventListener('click', function () { hidePeek(); openPanel(); });

    function render(d) {
        if (!d || d.on === false) { return; }
        if (d.pending) { root.hidden = false; return; }   // the list is on its way: nothing to say yet, and nothing counts as seen
        lastData = d;
        var later = snoozed(), t = today();
        items = (d.items || []).filter(function (it) { return !(it.snooze && later[it.key] === t); });
        var now = items.filter(function (it) { return it.group === 'now'; });
        var n = now.length, total = items.length;
        root.hidden = false;
        root.classList.toggle('pax-act-hot', n > 0);
        badge.hidden = total === 0;
        badge.textContent = n > 0 ? n : total;
        badge.classList.toggle('hot', n > 0);
        root.setAttribute('data-needs', String(n)); root.setAttribute('data-total', String(total));
        btn.setAttribute('aria-label', L.btn + (n > 0 ? ' · ' + fill(L.btn_needs, { n: n }) : (total ? ' · ' + fill(L.btn_total, { n: total }) : '')));

        if (!total) {
            list.innerHTML = '<div class="pax-act-empty"><i class="fas fa-check-circle" aria-hidden="true"></i>' + esc(L.empty) + '</div>';
        } else {
            var html = '';
            GROUPS.forEach(function (g) {
                var rows = '';
                items.forEach(function (it) { if (it.group === g) { rows += rowHtml(it); } });
                if (rows) { html += '<div class="pax-act-g pax-g-' + g + '">' + esc(L['g_' + g]) + '</div>' + rows; }
            });
            list.innerHTML = html;
        }
        if (!panel.hidden) { placePanel(); }

        var marks = {};
        now.forEach(function (it) { marks[it.key] = it.n || 1; });
        if (seen !== null) {   // the first look of this tab only notes what is there
            var fresh = now.filter(function (it) { return seen[it.key] === undefined || (it.n || 1) > seen[it.key]; });
            if (fresh.length) { chime(); showPeek(fresh[0]); }
            else if (n && Date.now() - lastChime > REMIND_MS) { chime(); }
        }
        seen = marks; ss.set(K('seen'), marks);
        titleFlash(n);
        try { document.dispatchEvent(new CustomEvent('pax:activity', { detail: { needs: n, total: total } })); } catch (e) { /* old browser */ }
    }

    // the server says how often; a failed or stalled request waits longer each time (up to two minutes)
    var inflight = false, lastPoll = Date.now(), every = Math.max(10000, ((C.data && C.data.poll) || 30) * 1000), fails = 0;
    function gap() { return fails ? Math.min(every * Math.pow(2, fails), 120000) : every; }
    function poll(force) {
        if (document.hidden || inflight) { return; }
        if (!force && Date.now() - lastPoll < gap()) { return; }
        inflight = true; lastPoll = Date.now();
        var x = new XMLHttpRequest();
        x.open('GET', C.list);
        x.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        x.setRequestHeader('Accept', 'application/json');
        x.timeout = 20000;
        x.onload = function () {
            inflight = false;
            if (x.status !== 200) { fails++; return; }
            try {
                var data = JSON.parse(x.responseText);
                fails = 0;
                if (data && data.poll) { every = Math.max(10000, data.poll * 1000); }
                render(data);
            } catch (e) { fails++; /* not JSON: signed out */ }
        };
        x.onerror = x.ontimeout = function () { inflight = false; fails++; };
        x.send();
    }

    window.paxActivity = {
        open: function () { if (panel.hidden) { openPanel(); } },
        toggle: function () { if (panel.hidden) { openPanel(); } else { closePanel(false); } },
        refresh: function () { poll(true); },
        ask: function (q) { if (window.paxAsk) { window.paxAsk(q); } },
        // for the quick tasks (activity-tasks.js): the panel, its placing and its title (null puts it back)
        panel: {
            el: panel,
            place: function () { if (!panel.hidden) { placePanel(); } },
            title: function (t) { $('pax_act_title').textContent = t || L.title; }
        }
    };

    place();
    render(C.data);
    if (C.data && C.data.pending) { setTimeout(function () { poll(true); }, 50); }   // not in the cache: fetch it now
    setInterval(poll, 1000);   // checks every second; asks only when gap() has passed
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { poll(true); } });

    /* ---------------------------------------------------------- Ask */
    if (!C.ask || !$('pax_ask_view')) { return; }
    var view = $('pax_ask_view'), msgs = $('pax_ask_msgs'), form = $('pax_ask_form'), q = $('pax_ask_q'), send = $('pax_ask_send');
    var title = $('pax_act_title'), title0 = title.textContent;
    var CHAT = K('ask'), busy = false, chat = ss.get(CHAT, []) || [];
    var save = function () { ss.set(CHAT, chat.slice(-20)); };
    var scroll = function () { msgs.scrollTop = msgs.scrollHeight; };
    function setLeft(n) { if (typeof n === 'number') { $('pax_ask_left').textContent = fill(L.left, { n: n }); } }
    setLeft(C.left);
    function bubble(m) {
        var el = document.createElement('div');
        el.className = 'pax-ask-m ' + m.role + (m.err ? ' err' : '');
        if (m.role === 'me' || m.err) { el.textContent = m.text; } else { el.innerHTML = m.html; }   // html: escaped on the server
        if (m.links && m.links.length) {
            var ln = document.createElement('div'); ln.className = 'pax-ask-links';
            m.links.forEach(function (l) { var a = document.createElement('a'); a.href = l[1]; a.textContent = l[0] + ' →'; ln.appendChild(a); });
            el.appendChild(ln);
        }
        msgs.appendChild(el);
        if (m.follow && m.follow.length) {
            var f = document.createElement('div'); f.className = 'pax-ask-sugg pax-ask-follow';
            m.follow.forEach(function (t) { var b = document.createElement('button'); b.type = 'button'; b.className = 'pax-ask-chip'; b.textContent = t; f.appendChild(b); });
            msgs.appendChild(f);
        }
    }
    function draw() {
        [].slice.call(msgs.querySelectorAll('.pax-ask-m, .pax-ask-follow')).forEach(function (x) { x.remove(); });
        $('pax_ask_sugg').hidden = chat.length > 0;
        msgs.querySelector('.pax-ask-intro').hidden = chat.length > 0;
        chat.forEach(bubble);
        scroll();
    }
    function show() { panel.classList.add('pax-ask-on'); view.hidden = false; title.textContent = L.ask_title; draw(); placePanel(); setTimeout(function () { q.focus(); }, 30); }
    function hide() { panel.classList.remove('pax-ask-on'); view.hidden = true; title.textContent = title0; placePanel(); }
    function ask(text) {
        text = (text || '').trim();
        if (!text || busy) { return; }
        busy = true; send.disabled = true;
        chat.push({ role: 'me', text: text }); save(); draw();
        var wait = document.createElement('div'); wait.className = 'pax-ask-m ai';
        wait.innerHTML = '<span class="pax-ask-dots"><i></i><i></i><i></i></span> ' + esc(L.thinking);
        msgs.appendChild(wait); scroll();
        var history = [];
        for (var k = 0; k < chat.length - 1; k++) {
            if (chat[k].role === 'me' && chat[k + 1] && chat[k + 1].role === 'ai' && !chat[k + 1].err) { history.push({ q: chat[k].text, a: chat[k + 1].text }); }
        }
        var x = new XMLHttpRequest();
        x.open('POST', C.ask);
        x.setRequestHeader('Content-Type', 'application/json');
        x.setRequestHeader('Accept', 'application/json');
        x.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        var tok = document.querySelector('meta[name="csrf-token"]');
        if (tok) { x.setRequestHeader('X-CSRF-TOKEN', tok.getAttribute('content')); }
        x.timeout = 60000;
        var done = function (r) {
            busy = false; send.disabled = false;
            if (wait.parentNode) { wait.remove(); }
            if (r && r.ok) { chat.push({ role: 'ai', html: r.html, text: r.text, links: r.links || [], follow: r.follow_up || [] }); }
            else { chat.push({ role: 'ai', err: true, text: (r && r.message) || L.network }); }
            if (r) { setLeft(r.left); }
            save(); draw();
        };
        x.onload = function () { var r = null; try { r = JSON.parse(x.responseText); } catch (e) { /* not JSON */ } done(r); };
        x.onerror = x.ontimeout = function () { done(null); };
        x.send(JSON.stringify({ question: text, page: document.title, history: history.slice(-3) }));
    }
    $('pax_ask_open').addEventListener('click', show);
    $('pax_ask_back').addEventListener('click', hide);
    $('pax_ask_new').addEventListener('click', function () { chat = []; save(); draw(); q.focus(); });
    form.addEventListener('submit', function (e) { e.preventDefault(); var t = q.value; q.value = ''; ask(t); });
    q.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); form.dispatchEvent(new Event('submit', { cancelable: true })); } });
    msgs.addEventListener('click', function (e) { var c = e.target.closest && e.target.closest('.pax-ask-chip'); if (c) { ask(c.textContent); } });
    window.paxAsk = function (text) { if (panel.hidden) { openPanel(); } if (window.paxTasks) { window.paxTasks.close(); } show(); if (text) { ask(text); } };
    window.paxActivity.hideAsk = function () { if (!view.hidden) { hide(); } };
})();
