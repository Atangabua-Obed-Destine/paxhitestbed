/* How a search finds a screen by what people call it. Used by the student
   portal's search (student-search.js) and the staff one (workspace.js). */
(function () {
    function plain(text) {
        return (text || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[^a-z0-9]+/g, ' ').trim();
    }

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
    // entry: {name, words, far}, all plain(). far, when there is one, is the
    // menu the screen sits in: it helps, but less than what the screen is called.
    function score(entry, typed) {
        var close = entry.words.split(' '), far = entry.far ? entry.far.split(' ') : [], total = 0;
        for (var i = 0; i < typed.length; i++) {
            var t = typed[i], best = 0, j;
            for (j = 0; j < close.length; j++) {
                if (close[j].indexOf(t) === 0) { best = Math.max(best, close[j] === t ? 6 : 3); } else if (near(t, close[j])) { best = Math.max(best, 1); }
            }
            for (j = 0; j < far.length; j++) { if (far[j].indexOf(t) === 0) { best = Math.max(best, 2); } }
            if (!best) { return 0; }
            total += best;
        }
        var whole = typed.join(' ');
        return total + (entry.name.indexOf(whole) === 0 ? 2 : (' ' + entry.name).indexOf(' ' + whole) >= 0 ? 1 : 0);
    }

    window.PaxMatch = { plain: plain, words: words, score: score };
})();
