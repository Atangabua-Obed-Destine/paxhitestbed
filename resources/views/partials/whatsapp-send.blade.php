{{--
    The "Send on WhatsApp" window: one for the page, opened by any button with
    data-wa (partials/whatsapp-button).

    It shows who the message is for, their number, and every word of it. The
    person reading may change the words, then opens WhatsApp with the message
    ready and presses Send there: nothing leaves from here by itself.

    It leans on nothing (no jQuery, no Bootstrap, no icon font), because the
    printed fee receipt, which has none of them, carries it too.
--}}
@once
@auth('web')
<style>
.wa-ico{vertical-align:-.125em}
.btn-icon[data-wa]{color:#0f7a41}
.btn-icon[data-wa] .wa-ico{font-size:1.2em}
.wa-back{position:fixed;inset:0;z-index:2000;background:rgba(15,23,42,.5);display:flex;align-items:center;justify-content:center;padding:16px}
.wa-back[hidden]{display:none}
.wa-win{background:#fff;color:#1f2a44;width:100%;max-width:480px;max-height:calc(100vh - 32px);max-height:calc(100dvh - 32px);border-radius:12px;display:flex;flex-direction:column;box-shadow:0 18px 50px rgba(15,23,42,.3);font:14px/1.5 'Segoe UI',Roboto,Arial,sans-serif;text-align:left;white-space:normal}
.wa-win *{box-sizing:border-box}
.wa-head{display:flex;align-items:center;gap:10px;padding:14px 16px;border-bottom:1px solid #e5eaf1}
.wa-head .wa-ico{color:#128c4b;font-size:22px;flex:none}
.wa-head h2{font-size:16px;font-weight:600;margin:0;flex:1;color:inherit}
.wa-x{border:0;background:none;font-size:24px;line-height:1;width:40px;height:40px;margin:-8px -8px -8px 0;color:#5b6780;cursor:pointer;border-radius:8px}
.wa-body{padding:14px 16px;overflow:auto}
.wa-body>*+*{margin-top:12px}
.wa-to{display:flex;flex-wrap:wrap;gap:2px 10px;align-items:baseline}
.wa-to b{font-weight:600;font-size:15px}
.wa-to select{font:inherit;padding:6px 8px;border:1px solid #c5cedb;border-radius:8px;background:#fff;color:inherit;max-width:100%}
.wa-lab{display:block;font-weight:600;margin-bottom:4px}
.wa-text{display:block;width:100%;min-height:220px;font:inherit;padding:10px 12px;border:1px solid #c5cedb;border-radius:8px;background:#f3faf5;color:inherit;resize:vertical}
.wa-hint{color:#5b6780;font-size:13px;margin-top:4px}
.wa-note{padding:9px 12px;border-radius:8px;background:#eef2f8}
.wa-note.warn{background:#fff4dc;color:#6b4700}
.wa-note.bad{background:#fdeaea;color:#8f1d1d}
.wa-note.ok{background:#e5f6ec;color:#0c5b32}
.wa-note a{color:inherit;text-decoration:underline;font-weight:600}
.wa-foot{display:flex;flex-wrap:wrap;gap:8px;justify-content:flex-end;padding:12px 16px;border-top:1px solid #e5eaf1}
.wa-foot:empty{display:none}
.wa-b{display:inline-flex;align-items:center;justify-content:center;gap:7px;min-height:42px;padding:8px 16px;border-radius:8px;border:1px solid #c5cedb;background:#fff;color:#1f2a44;font:inherit;font-weight:600;text-decoration:none;cursor:pointer}
.wa-b:hover{color:#1f2a44;background:#f3f6fa}
.wa-b.go,.wa-b.go:hover{background:#0f7a41;border-color:#0f7a41;color:#fff}
.wa-offer{display:flex;flex-wrap:wrap;align-items:center;gap:8px 14px;margin-bottom:14px;padding:10px 14px;border:1px solid #a9dcbf;border-radius:10px;background:#e5f6ec;color:#0c4a2a;font-weight:600}
.wa-offer>span{flex:1 1 220px}
.wa-offer .wa-x{margin:0;color:#0c4a2a}
.wa-win :focus-visible,.wa-offer :focus-visible{outline:3px solid #7db7ff;outline-offset:1px}
@media (max-width:575px){.wa-back{align-items:flex-end;padding:0}.wa-win{max-width:none;border-radius:14px 14px 0 0;max-height:92vh;max-height:92dvh}.wa-foot .wa-b{flex:1}.wa-text{font-size:16px;min-height:200px}}
@media print{.wa-back,.wa-offer{display:none!important}}
</style>
<svg width="0" height="0" style="position:absolute" aria-hidden="true"><symbol id="waIco" viewBox="0 0 448 512"><path d="M380.9 97.1C339 55.1 283.2 32 223.9 32c-122.4 0-222 99.6-222 222 0 39.1 10.2 77.3 29.6 111L0 480l117.7-30.9c32.4 17.7 68.9 27 106.1 27h.1c122.3 0 224.1-99.6 224.1-222 0-59.3-25.2-115-67.1-157zm-157 341.6c-33.2 0-65.7-8.9-94-25.7l-6.7-4-69.8 18.3L72 359.2l-4.4-7c-18.5-29.4-28.2-63.3-28.2-98.2 0-101.7 82.8-184.5 184.6-184.5 49.3 0 95.6 19.2 130.4 54.1 34.8 34.9 56.2 81.2 56.1 130.5 0 101.8-84.9 184.6-186.6 184.6zm101.2-138.2c-5.5-2.8-32.8-16.2-37.9-18-5.1-1.9-8.8-2.8-12.5 2.8-3.7 5.6-14.3 18-17.6 21.8-3.2 3.7-6.5 4.2-12 1.4-32.6-16.3-54-29.1-75.5-66-5.7-9.8 5.7-9.1 16.3-30.3 1.8-3.7.9-6.9-.5-9.7-1.4-2.8-12.5-30.1-17.1-41.2-4.5-10.8-9.1-9.3-12.5-9.5-3.2-.2-6.9-.2-10.6-.2-3.7 0-9.7 1.4-14.8 6.9-5.1 5.6-19.4 19-19.4 46.3 0 27.3 19.9 53.7 22.6 57.4 2.8 3.7 39.1 59.7 94.8 83.8 35.2 15.2 49 16.5 66.6 13.9 10.7-1.6 32.8-13.4 37.4-26.4 4.6-13 4.6-24.1 3.2-26.4-1.3-2.5-5-3.9-10.5-6.6z"/></symbol></svg>
<div class="wa-back" id="waBack" hidden>
    <div class="wa-win" role="dialog" aria-modal="true" aria-labelledby="waTitle" data-no-loading>
        <div class="wa-head">@include('partials.whatsapp-icon')<h2 id="waTitle">{{ __('Send on WhatsApp') }}</h2><button type="button" class="wa-x" aria-label="{{ __('Close') }}">&times;</button></div>
        <div class="wa-body" aria-live="polite"></div>
        <div class="wa-foot"></div>
    </div>
</div>
<script>
(function () {
    var BASE = {!! json_encode(url('admin/whatsapp'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}, TOKEN = {!! json_encode(csrf_token()) !!};
    var T = {!! json_encode([
        'loading' => __('Writing the message…'),
        'to' => __('To'),
        'message' => __('Message'),
        'hint' => __('Read it before you send it. You can change the words here.'),
        'open' => __('Open WhatsApp'),
        'copy' => __('Copy the message'),
        'copied' => __('Copied'),
        'close' => __('Close'),
        'again' => __('Try again'),
        'nonumber' => __('There is no mobile number on this record that WhatsApp can use.'),
        'typed' => __('The record says: :number'),
        'correct' => __('Correct the number'),
        'done' => __('WhatsApp has opened with the message ready. Press Send there: it is not sent until you do.'),
        'training' => __('Training copy: the numbers here are made up. WhatsApp opens without a number, so you can send the message to yourself.'),
        'network' => __('The message could not be loaded. Check your connection and try again.'),
        'signedout' => __('You have been signed out. Sign in again, then press the button once more.'),
        'denied' => __('You do not have the right to send this message.'),
        'empty' => __('The message is empty.'),
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!};
    var back = document.getElementById('waBack'), win = back.querySelector('.wa-win'), body = back.querySelector('.wa-body'), foot = back.querySelector('.wa-foot');
    var from = null, turn = 0;

    function el(tag, cls, text) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (text != null) { e.textContent = text; } return e; }
    function clear() { body.textContent = ''; foot.textContent = ''; }
    function note(text, kind) { var n = el('div', 'wa-note' + (kind ? ' ' + kind : ''), text); body.appendChild(n); return n; }
    function button(text, fn, go) { var b = el('button', 'wa-b' + (go ? ' go' : ''), text); b.type = 'button'; b.onclick = fn; foot.appendChild(b); return b; }

    function close() {
        turn++;
        back.hidden = true;
        clear();
        if (from && document.contains(from)) { from.focus(); }
        from = null;
    }

    function open(kind, id) {
        var mine = ++turn;
        back.hidden = false;
        clear();
        note(T.loading);
        back.querySelector('.wa-x').focus();
        fetch(BASE + '/' + kind + '/' + id, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
            .then(function (r) {
                if (r.ok) { return r.json(); }
                throw r.status === 401 || r.status === 419 ? T.signedout : (r.status === 403 ? T.denied : T.network);
            })
            .then(function (d) { if (mine === turn) { draw(kind, id, d); } })
            .catch(function (e) {
                if (mine !== turn) { return; }
                clear();
                note(typeof e === 'string' ? e : T.network, 'bad');
                button(T.close, close);
                button(T.again, function () { open(kind, id); }, true);
            });
    }

    function draw(kind, id, d) {
        clear();
        var to = el('div', 'wa-to'), pick = null;
        to.appendChild(el('span', '', T.to));
        to.appendChild(el('b', '', d.name || '—'));
        if (d.numbers.length > 1) {
            pick = el('select');
            pick.setAttribute('aria-label', T.to);
            d.numbers.forEach(function (n) { var o = el('option', '', n.label); o.value = n.value; pick.appendChild(o); });
            to.appendChild(pick);
        } else if (d.numbers.length) {
            to.appendChild(el('span', '', d.numbers[0].label));
        }
        body.appendChild(to);
        (d.warnings || []).forEach(function (w) { note(w, 'warn'); });

        if (!d.text) {
            note(d.why || T.network);
            button(T.close, close, true).focus();
            return;
        }
        if (d.before) { note(d.before); }
        if (d.training) { note(T.training, 'warn'); }
        if (!d.numbers.length) {
            var n = note(T.nonumber + (d.typed ? ' ' + T.typed.replace(':number', d.typed) : '') + ' ', 'bad');
            if (d.edit_url) { var a = el('a', '', T.correct); a.href = d.edit_url; n.appendChild(a); }
        }

        var wrap = el('div'), lab = el('label', 'wa-lab', T.message), text = el('textarea', 'wa-text');
        text.id = 'waText'; lab.htmlFor = 'waText';
        text.value = d.text; text.maxLength = 4000;
        wrap.appendChild(lab); wrap.appendChild(text); wrap.appendChild(el('div', 'wa-hint', T.hint));
        body.appendChild(wrap);
        text.style.height = Math.min(text.scrollHeight + 4, 380) + 'px';

        var copy = button(T.copy, function () {
            var said = function () { copy.textContent = T.copied; setTimeout(function () { copy.textContent = T.copy; }, 2000); };
            var byHand = function () { text.focus(); text.select(); try { document.execCommand('copy') && said(); } catch (e) {} };
            if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(text.value).then(said, byHand); } else { byHand(); }
        });

        if (!d.numbers.length) { return; }

        // A real link, so no browser takes it for a pop-up.
        var go = el('a', 'wa-b go', T.open), number = function () { return pick ? pick.value : d.numbers[0].value; };
        var aim = function () { go.href = 'https://wa.me/' + (d.training ? '' : number()) + '?text=' + encodeURIComponent(text.value.trim()); };
        go.target = '_blank'; go.rel = 'noopener noreferrer';
        text.addEventListener('input', aim);
        if (pick) { pick.addEventListener('change', aim); }
        aim();
        go.addEventListener('click', function (e) {
            if (!text.value.trim()) { e.preventDefault(); text.focus(); text.placeholder = T.empty; return; }
            aim();
            // Kept for the next person who looks; failing to keep it must not stop the message.
            try {
                fetch(BASE + '/' + kind + '/' + id, {
                    method: 'POST', keepalive: true, credentials: 'same-origin',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': TOKEN, 'X-Requested-With': 'XMLHttpRequest' },
                    body: JSON.stringify({ number: number(), text: text.value.trim() })
                }).catch(function () {});
            } catch (x) {}
            setTimeout(function () {
                if (back.hidden || body.querySelector('.wa-note.ok')) { return; }
                var ok = el('div', 'wa-note ok', T.done);
                body.insertBefore(ok, body.children[1] || null);
                body.scrollTop = 0;
            }, 300);
        });
        foot.appendChild(go);
        go.focus();
    }

    document.addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('[data-wa]') : null;
        if (b) { e.preventDefault(); from = b; open(b.getAttribute('data-wa'), b.getAttribute('data-wa-id')); return; }
        var gone = e.target.closest ? e.target.closest('[data-wa-dismiss]') : null;
        if (gone) { gone.parentNode.remove(); return; }
        if (e.target === back || (e.target.closest && e.target.closest('.wa-x'))) { close(); }
    });
    document.addEventListener('keydown', function (e) {
        if (back.hidden) { return; }
        if (e.key === 'Escape') { e.stopPropagation(); close(); return; }
        if (e.key === 'Tab') {
            var all = Array.prototype.filter.call(win.querySelectorAll('button,a[href],select,textarea'), function (x) { return x.offsetParent !== null; });
            if (!all.length) { return; }
            var first = all[0], last = all[all.length - 1];
            if (!win.contains(document.activeElement)) { e.preventDefault(); first.focus(); }
            else if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
            else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
        }
    }, true);
})();
</script>
@endauth
@endonce
