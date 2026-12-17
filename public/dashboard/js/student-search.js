/* The portal's search: screens from the page, the rest from the server. */
(function () {
    var box = document.getElementById('stuSearch');
    if (!box) { return; }

    var input = box.querySelector('input'),
        screens = [].slice.call(box.querySelectorAll('[data-screens]')),
        more = box.querySelector('.stu-find-more'),
        none = box.querySelector('.stu-find-none'),
        wait, turn = 0, home = screens.map(function (s) { return s; });

    function plain(text) {
        return (text || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/g, ' ').trim();
    }

    var all = [].slice.call(box.querySelectorAll('[data-screens] a')).map(function (a) {
        return { a: a, name: plain(a.textContent), words: plain(a.textContent + ' ' + a.getAttribute('data-words') + ' ' + a.parentNode.querySelector('h6').textContent) };
    });

    // "where do I see my marks" is a search for marks.
    var small = ' a an the my i me to of for in on and do how where can what is see check view open find de du des le la les un une mes mon ma je et ou voir comment ';
    function words(said) {
        var every = plain(said).split(' ').filter(Boolean),
            telling = every.filter(function (w) { return small.indexOf(' ' + w + ' ') < 0; });
        return telling.length ? telling : (every.length ? every : (said ? ['?'] : []));   // only signs: nothing is called that
    }

    // One letter wrong, missing or too many, in words long enough to tell.
    function near(typed, word) {
        if (typed.length < 5 || Math.abs(typed.length - word.length) > 1) { return false; }
        var i = 0, a = typed.length, b = word.length;
        while (i < a && i < b && typed[i] === word[i]) { i++; }
        var s = typed.slice(i), w = word.slice(i);
        return s.slice(1) === w.slice(1) || s.slice(1) === w || s === w.slice(1)
            || (s[0] === w[1] && s[1] === w[0] && s.slice(2) === w.slice(2));
    }

    // 0: not this one. Higher is better: the name itself before its other names.
    function score(entry, typed) {
        var words = entry.words.split(' '), total = 0;
        for (var i = 0; i < typed.length; i++) {
            var t = typed[i], best = 0;
            for (var j = 0; j < words.length; j++) {
                if (words[j].indexOf(t) === 0) { best = Math.max(best, words[j] === t ? 6 : 3); } else if (near(t, words[j])) { best = Math.max(best, 1); }
            }
            if (!best) { return 0; }
            total += best;
        }
        var whole = typed.join(' ');
        return total + (entry.name.indexOf(whole) === 0 ? 2 : (' ' + entry.name).indexOf(' ' + whole) >= 0 ? 1 : 0);
    }

    function mark() {
        box.querySelectorAll('.is-first').forEach(function (a) { a.classList.remove('is-first'); });
        if (!input.value.trim()) { return; }
        var first = visible()[0];
        if (first) { first.classList.add('is-first'); }
    }
    function visible() {
        return [].slice.call(box.querySelectorAll('.stu-find-list a')).filter(function (a) { return a.offsetParent !== null; });
    }

    function say(asking) {
        var empty = !!input.value.trim() && !asking && !visible().length;
        none.hidden = !empty;
        if (empty) { none.querySelector('b').textContent = input.value.trim(); }
        mark();
    }

    function screensFor(typed) {
        var list = box.querySelector('.stu-find-list');
        all.forEach(function (e) { e.s = typed.length ? score(e, typed) : 1; e.a.hidden = !e.s; });
        screens.forEach(function (s) {
            var here = all.filter(function (e) { return e.a.parentNode === s; });
            s.hidden = !here.some(function (e) { return e.s; });
            s._best = Math.max.apply(null, here.map(function (e) { return e.s; }));
            // The best first, and back to the usual order when the box is empty.
            here.slice().sort(function (x, y) { return typed.length ? y.s - x.s : 0; }).forEach(function (e) { s.appendChild(e.a); });
        });
        (typed.length ? screens.slice().sort(function (x, y) { return y._best - x._best; }) : home).forEach(function (s) { list.insertBefore(s, more); });
    }

    function draw(groups) {
        more.textContent = '';
        groups.forEach(function (g) {
            var s = document.createElement('section'), h = document.createElement('h6');
            h.textContent = g.label; s.appendChild(h);
            g.items.forEach(function (item) {
                var a = document.createElement('a'), i = document.createElement('i'), t = document.createElement('span');
                a.href = item.url; i.className = item.icon; i.setAttribute('aria-hidden', 'true'); t.textContent = item.label;
                if (item.note) { var n = document.createElement('small'); n.textContent = item.note; t.appendChild(n); }
                a.appendChild(i); a.appendChild(t); s.appendChild(a);
            });
            more.appendChild(s);
        });
    }

    function look() {
        var said = input.value.trim(), mine = ++turn, typed = words(said);
        clearTimeout(wait);
        screensFor(typed);
        box.querySelector('.stu-find-list').scrollTop = 0;
        if (said.length < 2) { draw([]); say(false); return; }
        say(true);
        wait = setTimeout(function () {
            fetch(box.getAttribute('data-url') + '?q=' + encodeURIComponent(said), { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
                .then(function (r) { return r.ok ? r.json() : { groups: [] }; })
                .catch(function () { return { groups: [] }; })
                .then(function (data) { if (mine === turn) { draw(data.groups || []); say(false); } });
        }, 250);
    }

    function open() {
        if (box.open) { return; }
        var sheet = document.querySelector('.modal.show');
        if (sheet && window.bootstrap) { bootstrap.Modal.getOrCreateInstance(sheet).hide(); }
        input.value = ''; look();
        if (box.showModal) { box.showModal(); } else { box.setAttribute('open', ''); }
        input.focus();
    }
    function close() { if (box.close) { box.close(); } else { box.removeAttribute('open'); } }

    document.addEventListener('click', function (e) {
        var by = e.target.closest('[data-stu-search]');
        if (by) { e.preventDefault(); open(); }
    });
    box.querySelector('.stu-find-close').addEventListener('click', close);
    box.addEventListener('click', function (e) { if (e.target === box) { close(); } });   // beside the dialog
    input.addEventListener('input', look);

    box.querySelector('form').addEventListener('submit', function (e) {
        e.preventDefault();
        var first = box.querySelector('a.is-first');
        if (first) { window.location.href = first.href; }
    });
    box.addEventListener('keydown', function (e) {
        if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') { return; }
        e.preventDefault();
        var links = visible(), at = links.indexOf(document.activeElement);
        // From the box, the first is already the one Enter opens.
        if (at < 0 && e.key === 'ArrowDown') { at = input.value.trim() ? 0 : -1; }
        var next = at + (e.key === 'ArrowDown' ? 1 : -1);
        if (next < 0) { input.focus(); } else if (links[next]) { links[next].focus(); }
    });
    document.addEventListener('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && !e.shiftKey && !e.altKey && e.key.toLowerCase() === 'k') { e.preventDefault(); open(); }
    });
    window.addEventListener('pageshow', function (e) { if (e.persisted && box.open) { close(); } });
})();
