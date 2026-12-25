/*
 * Quick tasks in the activity bubble (App\Services\Activity\Tasks): a few guided steps inside the
 * panel, each ending on a check screen that is ticked before anything is saved; each saves through
 * the system's own code on the server. Modelled on PosInnova's bubble helpers.
 *
 * Config in window.PAX_ACT: tasks {key: {title, icon, url}}, TL (words), currency.
 * Needs activity-bubble.js first (window.paxActivity.panel). window.paxTasks.open(key) opens one;
 * any element with data-pax-task="key" in the panel does too.
 */
(function () {
    'use strict';
    var C = window.PAX_ACT, A = window.paxActivity;
    if (!C || !C.tasks || !A || !A.panel || !document.getElementById('pax_task_view')) { return; }

    var $ = function (id) { return document.getElementById(id); };
    var T = C.TL || {}, P = A.panel, panel = P.el;
    var view = $('pax_task_view'), body = $('pax_task_body'), stepEl = $('pax_task_step'), prog = $('pax_task_prog');
    var nav = $('pax_task_nav'), prevB = $('pax_task_prev'), nextB = $('pax_task_next');
    var esc = function (s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; };
    var fill = function (t, o) { return String(t || '').replace(/:(\w+)/g, function (m, k) { return o[k] !== undefined ? o[k] : m; }); };
    var num = function (v) { var n = parseFloat(String(v == null ? '' : v).replace(/\s/g, '').replace(',', '.')); return isNaN(n) ? 0 : n; };
    var money = function (n) {
        n = Number(n) || 0;
        var s;
        try { s = n.toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 }); } catch (e) { s = String(Math.round(n * 100) / 100); }
        return s + ' ' + (C.currency || '');
    };
    var day = function (iso) {   // 2026-12-08 -> 8 Dec 2026, as the rest of the bubble reads
        var d = new Date(String(iso) + 'T00:00:00');
        try { return isNaN(d) ? iso : d.toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }); } catch (e) { return iso; }
    };
    var ls = { get: function (k) { try { return localStorage.getItem(k); } catch (e) { return null; } }, set: function (k, v) { try { localStorage.setItem(k, v); } catch (e) { /* private mode */ } } };

    /* ---------------------------------------------------------- server */
    function http(method, url, data, done) {
        var x = new XMLHttpRequest();
        x.open(method, url);
        x.setRequestHeader('Accept', 'application/json');
        x.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        var tok = document.querySelector('meta[name="csrf-token"]');
        if (tok) { x.setRequestHeader('X-CSRF-TOKEN', tok.getAttribute('content')); }
        var isForm = typeof FormData !== 'undefined' && data instanceof FormData;
        if (data && !isForm) { x.setRequestHeader('Content-Type', 'application/json'); }
        x.timeout = 60000;
        x.onload = function () {
            var r = null;
            try { r = JSON.parse(x.responseText); } catch (e) { /* not JSON: signed out, or a page */ }
            var ok = x.status >= 200 && x.status < 300 && r, msg = null;
            if (!ok) {
                var errs = r && r.errors ? Object.keys(r.errors).map(function (k) { return r.errors[k]; }) : [];
                msg = (errs[0] && errs[0][0]) || (r && r.message) || T.network;
            }
            done(msg, r || {}, x.status);
        };
        x.onerror = x.ontimeout = function () { done(T.network, {}, 0); };
        x.send(data ? (isForm ? data : JSON.stringify(data)) : null);
    }
    var get = function (url, done) { http('GET', url, null, done); };
    var withQuery = function (url, q) {
        var parts = [];
        Object.keys(q).forEach(function (k) { parts.push(encodeURIComponent(k) + '=' + encodeURIComponent(q[k])); });
        return url + (url.indexOf('?') < 0 ? '?' : '&') + parts.join('&');
    };

    /* ---------------------------------------------------------- the frame */
    var cur = null;
    function screen(o) {
        if (!cur) { return; }
        stepEl.textContent = o.name || '';
        prog.innerHTML = '';
        if (o.of) {
            for (var i = 1; i <= o.of; i++) { var d = document.createElement('i'); if (i <= o.n) { d.className = 'on'; } prog.appendChild(d); }
            prog.setAttribute('aria-label', fill(T.step, { n: o.n, t: o.of }));
        }
        prog.hidden = !o.of;
        body.innerHTML = o.html || '';
        body.scrollTop = 0;
        body.onclick = o.click || null; body.oninput = o.input || null; body.onchange = o.change || null;
        prevB.hidden = !o.back; nextB.hidden = !o.next;
        prevB.textContent = (o.back && o.back.label) || T.back;
        prevB.className = 'pax-task-btn' + (o.back && o.back.danger ? ' danger' : '');
        nextB.textContent = (o.next && o.next.label) || T.next;
        nextB.className = 'pax-task-btn go' + (o.next && o.next.danger ? ' danger' : '');
        nextB.disabled = !!(o.next && o.next.disabled);
        prevB.onclick = o.back ? function () { o.back.fn(); } : null;
        nextB.onclick = o.next ? function () { if (!nextB.disabled) { o.next.fn(); } } : null;
        nav.hidden = !o.back && !o.next;
        P.place();
        if (o.focus) { var f = body.querySelector(o.focus); if (f) { setTimeout(function () { f.focus(); }, 30); } }
    }
    function busy(text) { screen({ name: stepEl.textContent, html: '<div class="pax-task-wait"><span class="pax-ask-dots"><i></i><i></i><i></i></span> ' + esc(text || T.loading) + '</div>' }); }
    function failed(msg, retry) {
        screen({ name: '', html: '<div class="pax-task-msg err">' + esc(msg || T.network) + '</div>', next: retry ? { label: T.again, fn: retry } : null });
    }
    var note = function (msg, kind) { return msg ? '<div class="pax-task-msg ' + (kind || 'err') + '">' + esc(msg) + '</div>' : ''; };
    function setError(msg) {
        var box = body.querySelector('.pax-task-err');
        if (box) { box.innerHTML = note(msg); if (msg) { box.scrollIntoView({ block: 'nearest' }); } }
    }

    function open(key, opts) {
        var def = DEFS[key], cfg = C.tasks[key];
        if (!def || !cfg) { return false; }
        if (A.hideAsk) { A.hideAsk(); }
        A.open();
        panel.classList.add('pax-task-on');
        view.hidden = false;
        P.title(cfg.title);
        cur = { key: key, cfg: cfg, s: {} };
        def(cur, opts || {});
        return true;
    }
    function close() {
        panel.classList.remove('pax-task-on');
        view.hidden = true; cur = null;
        P.title(null); A.refresh(); P.place();
    }
    $('pax_task_back0').addEventListener('click', close);
    panel.addEventListener('click', function (e) {
        var t = e.target.closest && e.target.closest('[data-pax-task]');
        if (t && panel.contains(t) && C.tasks[t.getAttribute('data-pax-task')]) { e.preventDefault(); open(t.getAttribute('data-pax-task')); }
    });
    window.paxTasks = { open: open, close: close };

    // a field group: label, the control, optional help
    var field = function (label, control, help, opt) {
        return '<label class="pax-f"><span>' + esc(label) + (opt ? ' <em>(' + esc(T.optional) + ')</em>' : '') + '</span>' + control + (help ? '<small>' + esc(help) + '</small>' : '') + '</label>';
    };
    var options = function (list, value, labelKey, valueKey, empty) {
        var h = empty !== undefined ? '<option value="">' + esc(empty) + '</option>' : '';
        list.forEach(function (o) { var v = String(o[valueKey]); h += '<option value="' + esc(v) + '"' + (String(value) === v ? ' selected' : '') + '>' + esc(o[labelKey]) + '</option>'; });
        return h;
    };
    // The window itself is the page's (resources/views/partials/whatsapp-send.blade.php).
    var whatsapp = function (kind, id, label) {
        return id ? '<button type="button" class="pax-task-big" data-wa="' + esc(kind) + '" data-wa-id="' + esc(id) + '"><i class="fab fa-whatsapp" aria-hidden="true"></i> ' + esc(label) + '</button>' : '';
    };
    var tick = function (id, text, on) {
        return '<label class="pax-task-tick"><input type="checkbox" id="' + id + '"' + (on ? ' checked' : '') + '><span>' + esc(text) + '</span></label>';
    };

    var DEFS = {};

    /* ======================================================== Receive a student payment */
    DEFS.payment = function (t) {
        var s = t.s, U = t.cfg.url, OF = 3, timer = null, spreadTimer = null, seq = 0;
        s.account = ls.get('pax_task_account') || '';
        s.method = ls.get('pax_task_method') || '';

        function who(q) {
            s.q = q || '';
            busy();
            get(withQuery(U.students, { q: s.q }), function (err, r) {
                if (err) { return failed(err, function () { who(s.q); }); }
                s.choices = { methods: r.methods || [], accounts: r.accounts || [], today: r.today };
                drawWho(r.students || []);
            });
        }
        function drawWho(list) {
            var rows = list.map(function (st) {
                var sub = [st.matricule, st.programme, st.owed > 0 && st.since ? fill(T.p_since, { date: st.since }) : ''].filter(Boolean).join(' · ');
                return '<button type="button" class="pax-pick" data-id="' + st.id + '"><b>' + esc(st.name) + '</b><span class="pax-pick-r' + (st.owed > 0 ? ' due' : '') + '">'
                    + esc(st.owed > 0 ? money(st.owed) : T.p_nothing) + '</span><small>' + esc(sub) + '</small></button>';
            }).join('');
            screen({
                name: T.p_who, n: 1, of: OF,
                html: '<div class="pax-search"><i class="fas fa-search" aria-hidden="true"></i><input type="search" id="pax_p_q" placeholder="' + esc(T.p_search) + '" value="' + esc(s.q) + '" autocomplete="off"></div>'
                    + '<div class="pax-task-h">' + esc(s.q ? T.p_found : T.p_most) + '</div>'
                    + (rows || '<div class="pax-task-msg">' + esc(T.p_none) + '</div>'),
                focus: '#pax_p_q',
                input: function (e) {
                    if (e.target.id !== 'pax_p_q') { return; }
                    clearTimeout(timer);
                    var v = e.target.value;
                    timer = setTimeout(function () {
                        get(withQuery(U.students, { q: v }), function (err, r) {
                            if (err || !cur || cur.key !== 'payment') { return; }
                            var keep = body.querySelector('#pax_p_q'), pos = keep ? keep.selectionStart : null;
                            s.q = v; drawWho(r.students || []);
                            var f = body.querySelector('#pax_p_q'); if (f) { f.focus(); try { f.setSelectionRange(pos, pos); } catch (x) { /* ignore */ } }
                        });
                    }, 300);
                },
                click: function (e) { var b = e.target.closest('.pax-pick'); if (b) { student(b.getAttribute('data-id')); } }
            });
        }

        function student(id) {
            busy();
            get(U.student.replace('__ID__', id), function (err, r) {
                if (err) { return failed(err, function () { student(id); }); }
                s.data = r; s.feeId = r.suggest; s.amount = ''; s.spread = null; s.leftoverOk = false;
                if (!s.choices.methods.some(function (m) { return String(m.value) === String(s.method); })) { s.method = ''; }
                if (!s.choices.accounts.some(function (a) { return String(a.id) === String(s.account); })) { s.account = ''; }
                s.date = s.choices.today; s.note = '';
                pay();
            });
        }
        var feeOf = function (id) { return (s.data.fees || []).filter(function (f) { return String(f.id) === String(id); })[0]; };

        function pay(msg) {
            var d = s.data, st = d.student;
            var head = '<div class="pax-card"><b>' + esc(st.name) + '</b><small>' + esc([st.matricule, st.programme].filter(Boolean).join(' · ')) + '</small>'
                + '<span class="pax-card-r">' + esc(fill(T.p_owed_total, { amount: money(d.owed) })) + '</span></div>';
            var payable = (d.fees || []).filter(function (f) { return !f.blocked; });
            if (!payable.length) {
                return screen({
                    name: T.p_pay, n: 2, of: OF,
                    html: head + '<div class="pax-task-msg">' + esc(T.p_nothing_owed) + '</div>' + (d.quick_url ? '<a class="pax-task-link" href="' + esc(d.quick_url) + '">' + esc(T.p_quick) + ' →</a>' : ''),
                    back: { fn: function () { drawWhoAgain(); } }
                });
            }
            var fees = (d.fees || []).map(function (f) {
                var sub = [f.year, f.overdue ? T.p_overdue : (f.due ? fill(T.p_due, { date: f.due }) : '')].filter(Boolean).join(' · ');
                if (f.blocked) {
                    return '<div class="pax-opt off"><span><b>' + esc(f.title) + '</b><small>' + esc(f.blocked) + '</small></span><span class="pax-opt-r">' + esc(money(f.outstanding)) + '</span>'
                        + (f.plan_url ? '<a class="pax-task-link" href="' + esc(f.plan_url) + '">→</a>' : '') + '</div>';
                }
                return '<label class="pax-opt' + (String(f.id) === String(s.feeId) ? ' on' : '') + (f.overdue ? ' late' : '') + '"><input type="radio" name="pax_p_fee" value="' + f.id + '"' + (String(f.id) === String(s.feeId) ? ' checked' : '') + '>'
                    + '<span><b>' + esc(f.title) + '</b><small>' + esc(sub) + (f.full_only ? ' · ' + esc(T.p_full_only) : '') + '</small></span><span class="pax-opt-r">' + esc(money(f.outstanding)) + '</span></label>';
            }).join('');
            var fee = feeOf(s.feeId);
            screen({
                name: T.p_pay, n: 2, of: OF,
                html: head
                    + '<div class="pax-task-h">' + esc(T.p_for) + '</div>' + fees
                    + '<div class="pax-row2">'
                    + field(T.p_amount, '<input type="text" inputmode="decimal" id="pax_p_amount" value="' + esc(s.amount) + '" autocomplete="off">'
                        + (fee ? '<button type="button" class="pax-chip" id="pax_p_all">' + esc(T.p_all) + ': ' + esc(money(fee.outstanding)) + '</button>' : ''))
                    + field(T.p_date, '<input type="date" id="pax_p_date" value="' + esc(s.date) + '" max="' + esc(s.choices.today) + '">')
                    + '</div>'
                    + '<div id="pax_p_spread"></div>'
                    + '<div class="pax-row2">'
                    + field(T.p_method, '<select id="pax_p_method">' + options(s.choices.methods, s.method, 'label', 'value', '—') + '</select>')
                    + field(T.p_account, '<select id="pax_p_account">' + options(s.choices.accounts, s.account, 'title', 'id', T.p_account_none) + '</select>', null, true)
                    + '</div>'
                    + field(T.p_note, '<input type="text" id="pax_p_note" maxlength="255" value="' + esc(s.note) + '">', null, true)
                    + '<div class="pax-task-err">' + note(msg) + '</div>',
                focus: s.amount ? null : '#pax_p_amount',
                back: { fn: function () { drawWhoAgain(); } },
                next: { fn: toCheck },
                change: function (e) {
                    if (e.target.name === 'pax_p_fee') { s.feeId = e.target.value; s.spread = null; s.leftoverOk = false; keepFields(); pay(); }
                    if (e.target.id === 'pax_p_lo') { s.leftoverOk = e.target.checked; }
                    keepFields();
                },
                input: function (e) {
                    keepFields();
                    if (e.target.id === 'pax_p_amount') { s.leftoverOk = false; askSpread(); }
                },
                click: function (e) {
                    if (e.target.id === 'pax_p_all' && fee) { body.querySelector('#pax_p_amount').value = String(fee.outstanding); keepFields(); askSpread(); }
                }
            });
            drawSpread();
            if (num(s.amount) > 0 && !s.spread) { askSpread(); }
        }
        function drawWhoAgain() { who(s.q); }
        function keepFields() {
            var g = function (id) { var el = body.querySelector('#' + id); return el ? el.value : null; };
            if (g('pax_p_amount') !== null) { s.amount = g('pax_p_amount'); }
            if (g('pax_p_date') !== null) { s.date = g('pax_p_date'); }
            if (g('pax_p_method') !== null) { s.method = g('pax_p_method'); }
            if (g('pax_p_account') !== null) { s.account = g('pax_p_account'); }
            if (g('pax_p_note') !== null) { s.note = g('pax_p_note'); }
        }
        function askSpread() {
            clearTimeout(spreadTimer);
            var amount = num(s.amount), my = ++seq;
            if (amount <= 0 || !s.feeId) { s.spread = null; drawSpread(); return; }
            spreadTimer = setTimeout(function () {
                get(withQuery(U.spread, { fee_id: s.feeId, amount: amount }), function (err, r) {
                    if (my !== seq || !cur || cur.key !== 'payment') { return; }
                    s.spread = err ? null : r; s.spreadErr = err;
                    drawSpread();
                });
            }, 300);
        }
        function legsHtml(sp) {
            return '<div class="pax-legs">' + (sp.legs || []).map(function (l) {
                return '<div class="pax-leg"><span><b>' + esc(l.category || '') + '</b><small>' + esc(l.remaining_after > 0.005 ? money(l.remaining_after) + ' ' + T.p_after : T.p_settled) + '</small></span><span class="pax-leg-r">' + esc(money(l.applied)) + '</span></div>';
            }).join('') + '</div>';
        }
        function drawSpread() {
            var box = body.querySelector('#pax_p_spread');
            if (!box) { return; }
            var sp = s.spread;
            if (!sp) { box.innerHTML = s.spreadErr ? note(s.spreadErr) : ''; return; }
            var h = '';
            if (sp.refusal) { h += note(sp.refusal); }
            else {
                h += '<div class="pax-task-h">' + esc(T.p_spread) + '</div>' + legsHtml(sp);
                if (sp.leftover > 0.005) {
                    h += '<div class="pax-task-msg warn">' + esc(fill(T.p_leftover, { amount: money(sp.leftover) })) + tick('pax_p_lo', T.p_leftover_tick, s.leftoverOk) + '</div>';
                }
            }
            box.innerHTML = h;
            P.place();
        }
        function toCheck() {
            keepFields();
            if (!s.feeId) { return setError(T.p_need_fee); }
            if (num(s.amount) <= 0) { return setError(T.p_need_amount); }
            if (!s.method) { return setError(T.p_need_method); }
            if (!s.spread || num(s.spread.amount) !== num(s.amount) || String(s.spread.fee_id) !== String(s.feeId)) { askSpread(); return setError(T.loading); }
            if (s.spread.refusal) { return setError(s.spread.refusal); }
            if (s.spread.leftover > 0.005 && !s.leftoverOk) { return setError(T.p_need_tick); }
            ls.set('pax_task_account', s.account || ''); ls.set('pax_task_method', s.method || '');
            check();
        }

        function check(msg) {
            var sp = s.spread, st = s.data.student;
            var method = (s.choices.methods.filter(function (m) { return String(m.value) === String(s.method); })[0] || {}).label;
            var account = (s.choices.accounts.filter(function (a) { return String(a.id) === String(s.account); })[0] || {}).title;
            var lines = [[T.p_method, method], [T.p_account, account || T.p_account_none], [T.p_date, day(s.date)], [T.p_note, s.note]].filter(function (l) { return l[1]; });
            screen({
                name: T.p_check, n: 3, of: OF,
                html: '<div class="pax-sum"><small>' + esc(st.name) + ' · ' + esc(st.matricule || '') + '</small><b>' + esc(money(sp.amount)) + '</b></div>'
                    + legsHtml(sp)
                    + (sp.leftover > 0.005 ? '<div class="pax-task-msg warn">' + esc(fill(T.p_credit, { amount: money(sp.leftover) })) + '</div>' : '')
                    + '<dl class="pax-dl">' + lines.map(function (l) { return '<dt>' + esc(l[0]) + '</dt><dd>' + esc(l[1]) + '</dd>'; }).join('') + '</dl>'
                    + tick('pax_p_ok', fill(T.p_check_tick, { amount: money(sp.amount), name: st.name }), false)
                    + '<div class="pax-task-err">' + note(msg) + '</div>',
                back: { fn: function () { pay(); } },
                next: { label: T.p_save, disabled: true, fn: save },
                change: function (e) { if (e.target.id === 'pax_p_ok') { nextB.disabled = !e.target.checked; } }
            });
        }
        function save() {
            nextB.disabled = true; nextB.textContent = T.saving;
            http('POST', U.save, {
                fee_id: s.feeId, paid_amount: num(s.amount), pay_date: s.date, payment_method: s.method,
                payment_account_id: s.account || null, note: s.note || null,
                legs: (s.spread.legs || []).map(function (l) { return { fee_id: l.fee_id, applied: l.applied }; }),
                leftover_credit: s.leftoverOk ? 1 : 0, checked: 1
            }, function (err, r) {
                if (!cur || cur.key !== 'payment') { return; }
                if (err) {
                    if (r && r.changed && r.spread) { s.spread = r.spread; s.leftoverOk = false; return pay(err); }
                    return check(err);
                }
                done(r);
            });
        }
        function done(r) {
            screen({
                name: T.p_done,
                html: '<div class="pax-done"><i class="fas fa-check-circle" aria-hidden="true"></i><b>' + esc(r.message) + '</b>'
                    + (r.applied && r.applied.length > 1 ? '<small>' + esc(r.applied.join(' · ')) + '</small>' : '')
                    + (r.credit > 0 ? '<small>' + esc(fill(T.p_credit, { amount: money(r.credit) })) + '</small>' : '')
                    + '<small>' + esc(r.owed_now > 0.005 ? fill(T.p_owes_now, { amount: money(r.owed_now) }) : T.p_owes_none) + '</small></div>'
                    + '<a class="pax-task-big" href="' + esc(r.receipt_url) + '" target="_blank" rel="noopener"><i class="fas fa-print" aria-hidden="true"></i> ' + esc(T.p_receipt) + '</a>'
                    + whatsapp('receipt', r.fee_id, T.p_whatsapp),
                back: { label: T.close, fn: close },
                next: { label: T.p_another, fn: function () { s.data = null; s.spread = null; s.amount = ''; who(''); } }
            });
        }

        who('');
    };

    /* ======================================================== Check payment receipts */
    DEFS.receipts = function (t) {
        var s = t.s, U = t.cfg.url;
        s.account = ls.get('pax_task_account') || '';
        var url = function (k, r) { return U[k].replace('__TYPE__', r.type).replace('__ID__', r.id); };

        function list() {
            busy();
            get(U.list, function (err, r) {
                if (err) { return failed(err, list); }
                s.queue = r.queue || []; s.accounts = r.accounts || [];
                if (!s.queue.length) { return allDone(T.r_none); }
                one(0);
            });
        }
        // The one just answered, not the one now on screen: so the button says who.
        function tell() { return s.tell ? whatsapp('answer-' + s.tell.type, s.tell.id, fill(T.r_tell, { name: s.tell.who })) : ''; }
        function allDone(text) {
            screen({ name: '', html: '<div class="pax-done"><i class="fas fa-check-circle" aria-hidden="true"></i><b>' + esc(text) + '</b></div>' + tell(), next: { label: T.close, fn: close } });
        }
        function one(i, msg, kind) {
            s.i = i;
            if (kind !== 'ok') { s.tell = null; }
            var q = s.queue[i];
            if (!q) { return allDone(T.r_done_all); }
            busy();
            get(url('one', q), function (err, r) {
                if (err) { return failed(err, function () { one(i); }); }
                s.r = r;
                if (!r.pending) { s.queue.splice(i, 1); return one(i, msg, kind); }
                drawOne(msg, kind);
            });
        }
        function fileHtml(f) {
            if (!f) { return '<div class="pax-task-msg">' + esc(T.r_nofile) + '</div>'; }
            if (f.missing || !f.url) { return '<div class="pax-task-msg err">' + esc(T.r_missing) + '</div>'; }
            if (f.pdf) { return '<a class="pax-task-big" href="' + esc(f.url) + '" target="_blank" rel="noopener"><i class="fas fa-file-pdf" aria-hidden="true"></i> ' + esc(T.r_open) + '</a>'; }
            return '<a class="pax-receipt-img" href="' + esc(f.url) + '" target="_blank" rel="noopener" title="' + esc(T.r_open) + '"><img src="' + esc(f.url) + '" alt="' + esc(T.r_file) + '" loading="lazy"></a>';
        }
        function drawOne(msg, kind) {
            var r = s.r, n = s.queue.length;
            var facts = [[T.r_paid_on, r.paid_on], [T.r_method, r.method], [T.r_ref, r.reference], [T.r_sent, r.sent]].filter(function (l) { return l[1]; });
            screen({
                name: fill(T.r_of, { n: s.i + 1, t: n }),
                html: (kind === 'ok' && s.tell ? note(msg, 'ok') + tell() : '') + '<div class="pax-card"><b>' + esc(r.who) + (r.applicant ? ' <span class="pax-tag">' + esc(T.r_applicant) + '</span>' : '') + '</b><small>' + esc([r.ident, r.programme].filter(Boolean).join(' · ')) + '</small></div>'
                    + '<div class="pax-sum"><small>' + esc(T.r_amount) + '</small><b>' + esc(money(r.amount)) + '</b></div>'
                    + (r.warnings || []).map(function (w) { return note(w, 'warn'); }).join('')
                    + '<dl class="pax-dl">' + facts.map(function (l) { return '<dt>' + esc(l[0]) + '</dt><dd>' + esc(l[1]) + '</dd>'; }).join('') + '</dl>'
                    + (r.note ? '<div class="pax-quote"><small>' + esc(T.r_note) + '</small>' + esc(r.note) + '</div>' : '')
                    + (r.lines && r.lines.length ? '<div class="pax-task-h">' + esc(T.r_effect) + '</div><div class="pax-legs">' + r.lines.map(function (l) {
                        return '<div class="pax-leg"><span><b>' + esc(l.title || '') + '</b><small>' + esc([l.year, fill(T.r_owes, { amount: money(l.owed) })].filter(Boolean).join(' · ')) + '</small></span><span class="pax-leg-r">' + esc(fill(T.r_then, { amount: money(Math.max(0, l.after)) })) + '</span></div>';
                    }).join('') + '</div>' : '')
                    + '<div class="pax-task-h">' + esc(T.r_file) + '</div>' + fileHtml(r.file)
                    + '<div class="pax-task-links"><button type="button" class="pax-task-link" id="pax_r_skip">' + esc(T.r_skip) + ' →</button><a class="pax-task-link" href="' + esc(r.screen) + '">' + esc(T.r_screen) + '</a></div>'
                    + '<div class="pax-task-err">' + (kind === 'ok' && s.tell ? '' : note(msg, kind)) + '</div>',
                back: { label: T.r_refuse, danger: true, fn: refuse },
                next: { label: T.r_approve, fn: approve },
                click: function (e) { if (e.target.id === 'pax_r_skip') { one(s.i + 1); } }
            });
        }
        function approve(msg) {
            var r = s.r;
            var draw = function () {
                var acc = (s.accounts.filter(function (a) { return String(a.id) === String(s.account); })[0] || {}).title;
                var box = body.querySelector('#pax_r_tickbox');
                if (box) { box.innerHTML = tick('pax_r_ok', acc ? fill(T.r_tick, { amount: money(r.amount), account: acc }) : fill(T.r_tick_noacc, { amount: money(r.amount) }), false); }
                nextB.disabled = true;
            };
            screen({
                name: T.r_confirm,
                html: '<div class="pax-sum"><small>' + esc(r.who) + '</small><b>' + esc(money(r.amount)) + '</b></div>'
                    + field(T.r_account, '<select id="pax_r_account">' + options(s.accounts, s.account, 'title', 'id', T.p_account_none) + '</select>')
                    + field(T.r_vnote, '<input type="text" id="pax_r_vnote" maxlength="1000">', null, true)
                    + '<div id="pax_r_tickbox"></div>'
                    + '<div class="pax-task-err">' + note(msg) + '</div>',
                back: { fn: function () { drawOne(); } },
                next: { label: T.r_confirm, disabled: true, fn: function () {
                    nextB.disabled = true; nextB.textContent = T.saving;
                    ls.set('pax_task_account', s.account || '');
                    http('POST', url('approve', r), { payment_account_id: s.account || null, verification_note: (body.querySelector('#pax_r_vnote') || {}).value || null, checked: 1 }, decided);
                } },
                change: function (e) {
                    if (e.target.id === 'pax_r_account') { s.account = e.target.value; draw(); }
                    if (e.target.id === 'pax_r_ok') { nextB.disabled = !e.target.checked; }
                }
            });
            draw();
        }
        function refuse(msg) {
            var r = s.r;
            screen({
                name: T.r_refuse,
                html: '<div class="pax-sum"><small>' + esc(r.who) + '</small><b>' + esc(money(r.amount)) + '</b></div>'
                    + '<div class="pax-task-h">' + esc(T.r_why) + '</div>'
                    + '<div class="pax-chips">' + (T.r_reasons || []).map(function (x) { return '<button type="button" class="pax-chip" data-reason="' + esc(x) + '">' + esc(x) + '</button>'; }).join('') + '</div>'
                    + '<textarea id="pax_r_why" rows="3" maxlength="1000"></textarea>'
                    + '<div class="pax-task-err">' + note(msg) + '</div>',
                focus: '#pax_r_why',
                back: { fn: function () { drawOne(); } },
                next: { label: T.r_refuse_go, danger: true, disabled: true, fn: function () {
                    var why = (body.querySelector('#pax_r_why').value || '').trim();
                    if (!why) { return; }
                    nextB.disabled = true; nextB.textContent = T.saving;
                    http('POST', url('reject', r), { verification_note: why }, decided);
                } },
                click: function (e) {
                    var c = e.target.closest('[data-reason]');
                    if (c) { var w = body.querySelector('#pax_r_why'); w.value = c.getAttribute('data-reason'); nextB.disabled = false; w.focus(); }
                },
                input: function (e) { if (e.target.id === 'pax_r_why') { nextB.disabled = !e.target.value.trim(); } }
            });
        }
        function decided(err, res) {
            if (!cur || cur.key !== 'receipts') { return; }
            if (err) { return drawOne(err); }
            s.tell = { type: s.r.type, id: s.r.id, who: s.r.who };
            s.queue.splice(s.i, 1);
            A.refresh();
            if (!s.queue.length) { return allDone(res.message + ' ' + T.r_done_all); }
            one(Math.min(s.i, s.queue.length - 1), res.message, 'ok');
        }

        list();
    };

    /* ======================================================== Students: send a payment receipt */
    DEFS.receipt = function (t) {
        var s = t.s, U = t.cfg.url, OF = 3, MAX = 5 * 1024 * 1024;

        function which() {
            busy();
            get(U.setup, function (err, r, status) {
                if (err || !r.fees) { return failed(status === 200 ? T.network : err, which); }
                s.setup = r;
                var fees = r.fees.map(function (f) {
                    var sub = [f.year, f.overdue ? T.p_overdue : (f.due ? fill(T.p_due, { date: f.due }) : '')].filter(Boolean).join(' · ');
                    if (f.pending) {
                        return '<div class="pax-opt off"><span><b>' + esc(f.title) + '</b><small>' + esc(T.s_pending) + '</small></span><a class="pax-task-link" href="' + esc(f.pending_url) + '">' + esc(T.s_see) + '</a></div>';
                    }
                    if (f.blocked) {
                        return '<div class="pax-opt off"><span><b>' + esc(f.title) + '</b><small>' + esc(f.blocked) + '</small></span><span class="pax-opt-r">' + esc(money(f.balance)) + '</span></div>';
                    }
                    return '<button type="button" class="pax-opt' + (f.overdue ? ' late' : '') + '" data-fee="' + f.id + '"><span><b>' + esc(f.title) + '</b><small>' + esc(sub) + '</small></span><span class="pax-opt-r">' + esc(fill(T.s_balance, { amount: money(f.balance) })) + '</span></button>';
                }).join('');
                var recent = (r.recent || []).map(function (x) {
                    return '<a class="pax-leg" href="' + esc(x.url) + '"><span><b>' + esc(x.what || '') + '</b><small>' + esc((T.s_state || {})[x.state] || x.state) + (x.note ? ': ' + esc(x.note) : '') + '</small></span><span class="pax-leg-r">' + esc(money(x.amount)) + '</span></a>';
                }).join('');
                screen({
                    name: T.s_which, n: 1, of: OF,
                    html: (fees || '<div class="pax-task-msg">' + esc(T.s_none) + '</div>')
                        + (recent ? '<div class="pax-task-h">' + esc(T.s_recent) + '</div><div class="pax-legs">' + recent + '</div>' : ''),
                    click: function (e) {
                        var b = e.target.closest('[data-fee]');
                        if (!b) { return; }
                        s.fee = r.fees.filter(function (f) { return String(f.id) === b.getAttribute('data-fee'); })[0];
                        s.amount = String(s.fee.balance); s.method = s.method || ''; s.date = r.today; s.ref = ''; s.note = ''; s.file = null;
                        how();
                    }
                });
            });
        }
        function keep() {
            var g = function (id) { var el = body.querySelector('#' + id); return el ? el.value : null; };
            ['amount', 'method', 'date', 'ref', 'note'].forEach(function (k) { var v = g('pax_s_' + k); if (v !== null) { s[k] = v; } });
        }
        function how(msg) {
            var f = s.fee;
            screen({
                name: T.s_how, n: 2, of: OF,
                html: '<div class="pax-card"><b>' + esc(f.title) + '</b><small>' + esc(f.year || '') + '</small><span class="pax-card-r">' + esc(fill(T.s_balance, { amount: money(f.balance) })) + '</span></div>'
                    + '<div class="pax-row2">'
                    + field(T.s_amount, '<input type="text" inputmode="decimal" id="pax_s_amount" value="' + esc(s.amount) + '"' + (f.full_only ? ' readonly' : '') + '>', f.full_only ? T.s_full_only : fill(T.s_max, { amount: money(f.balance) }))
                    + field(T.s_date, '<input type="date" id="pax_s_date" value="' + esc(s.date) + '" max="' + esc(s.setup.today) + '">')
                    + '</div>'
                    + field(T.s_method, '<select id="pax_s_method">' + options(s.setup.methods, s.method, 'label', 'value', '—') + '</select>')
                    + field(T.s_ref, '<input type="text" id="pax_s_ref" maxlength="255" value="' + esc(s.ref) + '" autocomplete="off">', T.s_ref_help, true)
                    + field(T.s_photo, '<input type="file" id="pax_s_file" accept="image/*,application/pdf">', T.s_photo_help)
                    + '<div id="pax_s_thumb">' + thumb() + '</div>'
                    + field(T.s_note, '<input type="text" id="pax_s_note" maxlength="1000" value="' + esc(s.note) + '">', null, true)
                    + '<div class="pax-task-err">' + note(msg) + '</div>',
                back: { fn: which },
                next: { fn: toCheck },
                input: keep,
                change: function (e) {
                    keep();
                    if (e.target.id === 'pax_s_file' && e.target.files && e.target.files[0]) {
                        setError('');
                        shrink(e.target.files[0], function (file) {
                            s.file = file;
                            var b = body.querySelector('#pax_s_thumb'); if (b) { b.innerHTML = thumb(); }
                            if (file.size > MAX) { setError(T.s_too_big); }
                        });
                    }
                }
            });
        }
        function thumb() {
            if (!s.file) { return ''; }
            if (/^image\//.test(s.file.type)) {
                try { if (s.thumbUrl) { URL.revokeObjectURL(s.thumbUrl); } s.thumbUrl = URL.createObjectURL(s.file); } catch (e) { return ''; }
                return '<img class="pax-thumb" src="' + esc(s.thumbUrl) + '" alt="">';
            }
            return '<div class="pax-task-msg"><i class="fas fa-file-pdf" aria-hidden="true"></i> ' + esc(s.file.name) + '</div>';
        }
        // A phone photo is often several MB: sent as a JPEG of at most 1600 px, it stays clear and well under the limit.
        function shrink(file, done) {
            if (!/^image\/(jpe?g|png|webp|heic|heif)$/i.test(file.type) || (file.size < 1200000 && !/png/i.test(file.type))) { return done(file); }
            var img = new Image(), u;
            try { u = URL.createObjectURL(file); } catch (e) { return done(file); }
            img.onload = function () {
                var k = Math.min(1, 1600 / Math.max(img.width, img.height)), c = document.createElement('canvas');
                c.width = Math.round(img.width * k); c.height = Math.round(img.height * k);
                var ctx = c.getContext('2d'); ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height); ctx.drawImage(img, 0, 0, c.width, c.height);
                URL.revokeObjectURL(u);
                if (!c.toBlob) { return done(file); }
                c.toBlob(function (b) {
                    if (!b || b.size >= file.size) { return done(file); }
                    var name = file.name.replace(/\.[^.]+$/, '') + '.jpg';
                    try { done(new File([b], name, { type: 'image/jpeg' })); } catch (e) { b.name = name; done(b); }
                }, 'image/jpeg', 0.85);
            };
            img.onerror = function () { URL.revokeObjectURL(u); done(file); };
            img.src = u;
        }
        function toCheck() {
            keep();
            var a = num(s.amount);
            if (a <= 0) { return setError(T.p_need_amount); }
            if (a - s.fee.balance > 0.005) { return setError(fill(T.s_max, { amount: money(s.fee.balance) })); }
            if (s.fee.full_only && s.fee.balance - a > 0.005) { return setError(T.s_full_only); }
            if (!s.method) { return setError(T.p_need_method); }
            if (!s.file) { return setError(T.s_need_file); }
            if (s.file.size > MAX) { return setError(T.s_too_big); }
            check();
        }
        function check(msg) {
            var method = (s.setup.methods.filter(function (m) { return String(m.value) === String(s.method); })[0] || {}).label;
            var lines = [[T.s_method, method], [T.s_date, day(s.date)], [T.s_ref, s.ref], [T.s_note, s.note]].filter(function (l) { return l[1]; });
            screen({
                name: T.s_check, n: 3, of: OF,
                html: '<div class="pax-sum"><small>' + esc(s.fee.title) + '</small><b>' + esc(money(num(s.amount))) + '</b></div>'
                    + '<dl class="pax-dl">' + lines.map(function (l) { return '<dt>' + esc(l[0]) + '</dt><dd>' + esc(l[1]) + '</dd>'; }).join('') + '</dl>'
                    + thumb()
                    + tick('pax_s_ok', fill(T.s_tick, { amount: money(num(s.amount)), fee: s.fee.title }), false)
                    + '<div class="pax-task-err">' + note(msg) + '</div>',
                back: { fn: function () { how(); } },
                next: { label: T.s_send, disabled: true, fn: send },
                change: function (e) { if (e.target.id === 'pax_s_ok') { nextB.disabled = !e.target.checked; } }
            });
        }
        function send() {
            nextB.disabled = true; nextB.textContent = T.saving;
            var fd = new FormData();
            fd.append('fee_id', s.fee.id); fd.append('amount', num(s.amount)); fd.append('payment_method', s.method);
            fd.append('payment_date', s.date); fd.append('payment_reference', s.ref || ''); fd.append('student_note', s.note || '');
            fd.append('checked', '1'); fd.append('receipt_file', s.file, s.file.name || 'receipt.jpg');
            http('POST', U.send, fd, function (err, r) {
                if (!cur || cur.key !== 'receipt') { return; }
                if (err) { return check(err); }
                A.refresh();
                screen({
                    name: T.s_sent,
                    html: '<div class="pax-done"><i class="fas fa-check-circle" aria-hidden="true"></i><b>' + esc(T.s_sent) + '</b><small>' + esc(T.s_sent_sub) + '</small></div>'
                        + (r.url ? '<a class="pax-task-big" href="' + esc(r.url) + '">' + esc(T.s_view) + '</a>' : ''),
                    next: { label: T.close, fn: close }
                });
            });
        }

        which();
    };
})();
