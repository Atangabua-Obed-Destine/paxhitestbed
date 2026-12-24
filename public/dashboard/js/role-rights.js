/* The rights of one role (resources/views/admin/role/form.blade.php).
   The ticks are drawn by the server. This keeps the set of rights they stand
   for, says what changed, and sends it as one field. */
(function () {
    var form = document.getElementById('roleForm');
    if (!form) { return; }

    var T = window.ROLE_TEXT, M = window.PaxMatch, mode = form.dataset.mode,
        had = read(form.dataset.has),
        field = form.querySelector('[name=rights]'), have = read(field.value), nameBox = document.getElementById('roleName'),
        firstName = form.dataset.name,
        search = document.getElementById('rightSearch'), nothing = form.querySelector('.rl-nothing'),
        sections = [].slice.call(form.querySelectorAll('section[data-area]')),
        tabs = [].slice.call(form.querySelectorAll('.rl-areas button')),
        area = tabs[0] ? tabs[0].dataset.area : '', show = 'area', saving = false;

    function read(text) { return new Set((text || '').split(',').filter(Boolean).map(Number)); }
    function say(text, v) { return text.replace(/:(\w+)/g, function (m, k) { return v[k] != null ? v[k] : m; }); }

    var ticks = [].slice.call(form.querySelectorAll('input[data-ids]')).map(function (box) {
        var row = box.closest('tr'), section = box.closest('section');
        return {
            box: box, ids: Array.from(read(box.dataset.ids)), col: box.dataset.col || '', row: row, section: section,
            label: row.querySelector('th').textContent.trim() + ': ' + box.parentNode.querySelector('span').textContent.trim()
        };
    });
    var rows = [].slice.call(form.querySelectorAll('tbody tr')).map(function (tr) {
        var section = tr.closest('section');
        return {
            tr: tr, section: section, ticks: ticks.filter(function (t) { return t.row === tr; }),
            entry: {
                name: M.plain(tr.querySelector('th').textContent),
                words: M.plain(tr.querySelector('th').textContent + ' ' + [].map.call(tr.querySelectorAll('td.a span'), function (s) { return s.textContent; }).join(' ')),
                far: M.plain(section.getAttribute('aria-label'))
            }
        };
    });

    function held(set, tick) { return tick.ids.filter(function (id) { return set.has(id); }).length; }
    function draw(tick) {
        var n = held(have, tick);
        tick.box.checked = n === tick.ids.length;
        tick.box.indeterminate = n > 0 && n < tick.ids.length;
    }
    // A greyed box is a right this person may not add ("Everything" and "See only" pass it by).
    function set(tick, on) { if (on && tick.box.disabled) { return; } tick.ids.forEach(function (id) { if (on) { have.add(id); } else { have.delete(id); } }); draw(tick); }

    // ── What changed ──
    function changes() {
        var c = { added: [], removed: [] };
        ticks.forEach(function (t) {
            var was = held(had, t), is = held(have, t);
            if (is > was) { c.added.push(t); } else if (is < was) { c.removed.push(t); }
        });
        c.renamed = nameBox && mode === 'edit' && nameBox.value.trim() !== firstName.trim();
        c.any = c.added.length || c.removed.length || c.renamed;
        return c;
    }
    function count() {
        sections.forEach(function (s) {
            var mine = ticks.filter(function (t) { return t.section === s; }), n = mine.filter(function (t) { return held(have, t); }).length,
                tab = tabs.filter(function (b) { return b.dataset.area === s.dataset.area; })[0];
            s.querySelector('[data-count]').textContent = say(T.of, { n: n, of: mine.length });
            tab.querySelector('[data-count]').textContent = n;
            tab.classList.toggle('is-empty', !n);
        });
        var total = ticks.filter(function (t) { return held(have, t); }).length, box = form.querySelector('[data-total]');
        if (box) { box.textContent = total; }

        var bar = document.getElementById('roleBar');
        if (!bar) { return; }
        var c = changes(), state = bar.querySelector('[data-state]');
        if (mode === 'create') { state.textContent = say(T.chosen, { n: total }); return; }
        var parts = [];
        if (c.added.length || c.removed.length) { parts.push(say(T.changed, { added: c.added.length, removed: c.removed.length })); }
        if (c.renamed) { parts.push(T.renamed); }
        state.textContent = parts.join(', ') || T.none;
        bar.classList.toggle('is-dirty', !!c.any);
        bar.querySelector('[data-review]').disabled = bar.querySelector('[data-undo]').disabled = !c.any;
    }

    // ── What is on screen: one area, what the search finds, or what is ticked ──
    function look() {
        var said = search.value.trim(), typed = M.words(said), any = false;
        rows.forEach(function (r) {
            var ok = said ? M.score(r.entry, typed) > 0 : show === 'has' ? r.ticks.some(function (t) { return held(have, t) || held(had, t); }) : r.section.dataset.area === area;
            r.tr.hidden = !ok; any = any || ok;
        });
        sections.forEach(function (s) { s.hidden = !rows.some(function (r) { return r.section === s && !r.tr.hidden; }); });
        form.classList.toggle('is-wide', !!said || show === 'has');
        tabs.forEach(function (b) {
            var on = !said && show === 'area' && b.dataset.area === area;
            b.classList.toggle('is-on', on); b.setAttribute('aria-pressed', on);
        });
        form.querySelectorAll('[data-show]').forEach(function (b) {
            var on = b.dataset.show === show; b.classList.toggle('is-on', on); b.setAttribute('aria-pressed', on);
        });
        nothing.hidden = any;
        nothing.textContent = said ? say(T.nothing, { said: said }) : T.empty;
    }

    form.addEventListener('change', function (e) {
        var tick = ticks.filter(function (t) { return t.box === e.target; })[0];
        if (!tick) { return; }
        set(tick, tick.box.checked);
        // Adding, changing or deleting means seeing it first; and what cannot be seen cannot be changed.
        var row = ticks.filter(function (t) { return t.row === tick.row && t.col; });
        if (tick.col && tick.col !== 'see' && tick.box.checked) { row.forEach(function (t) { if (t.col === 'see') { set(t, true); } }); }
        if (tick.col === 'see' && !tick.box.checked) { row.forEach(function (t) { set(t, false); }); }
        count();
    });

    form.addEventListener('click', function (e) {
        var b = e.target.closest('button'); if (!b) { return; }
        if (b.dataset.area) { area = b.dataset.area; show = 'area'; search.value = ''; look(); b.scrollIntoView({ block: 'nearest', inline: 'center' }); }
        if (b.dataset.show) { show = b.dataset.show; search.value = ''; look(); }
        if (b.dataset.quick) {
            // Only the rows on screen: with a search on, the rest of the area is not touched unseen.
            ticks.filter(function (t) { return t.section === b.closest('section') && !t.row.hidden; }).forEach(function (t) {
                set(t, b.dataset.quick === 'all' || (b.dataset.quick === 'see' && t.col === 'see'));
            });
            count();
        }
        if (b.hasAttribute('data-undo')) { have = new Set(had); nameBox.value = firstName; ticks.forEach(draw); count(); look(); }
        if (b.hasAttribute('data-review')) { if (form.reportValidity()) { review(); } }
    });
    search.addEventListener('input', look);
    search.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); } });
    if (nameBox) {
        nameBox.addEventListener('input', count);
        // Enter in the name is not a way round the review.
        nameBox.addEventListener('keydown', function (e) { if (e.key === 'Enter' && mode === 'edit') { e.preventDefault(); } });
    }
    var from = document.getElementById('roleFrom');
    if (from) {
        from.addEventListener('change', function () {
            saving = true;
            location.href = from.dataset.url + (from.value ? '?from=' + from.value : '');
        });
    }

    // ── Review, then save ──
    var dialog = document.getElementById('roleReview');
    function review() {
        var c = changes(), box = dialog.querySelector('.rl-changes');
        box.textContent = '';
        function part(title, cls, list) {
            if (!list.length) { return; }
            var h = document.createElement('h6'); h.textContent = title + ' (' + list.length + ')'; h.className = cls; box.appendChild(h);
            sections.forEach(function (s) {
                var mine = list.filter(function (t) { return t.section === s; }); if (!mine.length) { return; }
                var p = document.createElement('div'), b = document.createElement('b'), ul = document.createElement('ul');
                b.textContent = s.getAttribute('aria-label'); p.appendChild(b);
                mine.forEach(function (t) { var li = document.createElement('li'); li.textContent = t.label; ul.appendChild(li); });
                p.appendChild(ul); box.appendChild(p);
            });
        }
        if (c.renamed) { var n = document.createElement('p'); n.textContent = T.name + ': ' + nameBox.value.trim(); box.appendChild(n); }
        part(T.removed, 'is-off', c.removed);
        part(T.added, 'is-on', c.added);
        dialog.showModal();
    }
    if (dialog) {
        dialog.addEventListener('click', function (e) {
            if (e.target === dialog || e.target.closest('[data-close]')) { dialog.close(); }
            if (e.target.closest('[data-save]')) { dialog.close(); form.requestSubmit(); }
        });
    }
    form.addEventListener('submit', function () { field.value = Array.from(have).join(','); saving = true; });
    window.addEventListener('beforeunload', function (e) {
        if (saving || mode === 'show' || (mode === 'create' ? !nameBox.value && have.size === had.size : !changes().any)) { return; }
        e.preventDefault(); e.returnValue = T.leave;
    });

    ticks.forEach(draw); count(); look();
})();
