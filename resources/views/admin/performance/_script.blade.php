<script>
(function () {
    // Tables that sort by a click on the heading.
    document.querySelectorAll('.eq table[data-sortable]').forEach(function (table) {
        table.querySelectorAll('thead button.sort').forEach(function (button) {
            button.addEventListener('click', function () {
                var th = button.closest('th'), at = Array.prototype.indexOf.call(th.parentNode.children, th);
                var was = th.getAttribute('aria-sort'), number = th.classList.contains('r');
                var up = was ? was === 'descending' : !number; // figures start with the highest
                table.querySelectorAll('thead th').forEach(function (h) { h.removeAttribute('aria-sort'); });
                th.setAttribute('aria-sort', up ? 'ascending' : 'descending');
                var value = function (row) { var c = row.children[at]; return c.dataset.v !== undefined ? c.dataset.v : c.textContent.trim(); };
                var figure = /^-?\d+(\.\d+)?$/;
                Array.prototype.slice.call(table.tBodies[0].rows).sort(function (a, b) {
                    var x = value(a), y = value(b);
                    var d = figure.test(x) && figure.test(y) ? parseFloat(x) - parseFloat(y) : x.localeCompare(y, undefined, { numeric: true });
                    return up ? d : -d;
                }).forEach(function (row) { table.tBodies[0].appendChild(row); });
            });
        });
    });

    // The courses of one kind only.
    document.querySelectorAll('.eq [data-show-group]').forEach(function (bar) {
        var rows = bar.parentNode.querySelectorAll('tr[data-in]');
        bar.addEventListener('click', function (e) {
            var b = e.target.closest('button');
            if (!b) { return; }
            bar.querySelectorAll('button').forEach(function (o) { o.setAttribute('aria-pressed', o === b ? 'true' : 'false'); });
            rows.forEach(function (r) { r.hidden = b.dataset.group !== '' && r.dataset.in !== b.dataset.group; });
        });
    });

    var dialog = document.getElementById('pfAct'), data = document.getElementById('pfActData');
    if (!dialog || !data) { return; }
    data = JSON.parse(data.textContent);
    var form = dialog.querySelector('form'), q = function (s) { return form.querySelector(s); };
    var pick = q('[name=action]'), tell = q('[name=tell]'), subject = q('[name=subject]'), body = q('[name=body]'), about = '';
    var last = ['', ''];

    function text() {
        var t = (data.texts[about] || {})[pick.value] || ['', ''];
        // what somebody has typed is never replaced
        if (subject.value === last[0] && body.value === last[1]) { subject.value = t[0]; body.value = t[1]; last = t; }
    }
    function say() {
        q('[data-say]').hidden = !tell.checked;
        subject.required = body.required = tell.checked;
        q('[data-go]').textContent = data.go[tell.checked ? 1 : 0];
    }
    function open(kind, people) {
        about = kind;
        q('[name=about]').value = kind;
        q('[data-tell]').textContent = data.tell[kind];
        pick.innerHTML = '';
        Object.keys(data.actions[kind]).forEach(function (k) { pick.add(new Option(data.actions[kind][k], k)); });
        q('[data-ids]').innerHTML = '';
        people.forEach(function (p) {
            var i = document.createElement('input');
            i.type = 'hidden'; i.name = 'ids[]'; i.value = p.id;
            q('[data-ids]').appendChild(i);
        });
        var names = people.slice(0, 5).map(function (p) { return p.name; }).join(', ');
        q('[data-who]').textContent = people.length > 5 ? names + ' ' + data.more.replace(':n', people.length - 5) : names;
        tell.checked = false;
        text(); say();
        dialog.showModal();
    }
    pick.addEventListener('change', text);
    tell.addEventListener('change', say);
    q('[data-close]').addEventListener('click', function () { dialog.close(); });

    document.querySelectorAll('.eq form[data-pick]').forEach(function (list) {
        var boxes = list.querySelectorAll('[name="ids[]"]'), all = list.querySelector('[data-all]'), go = list.querySelector('[data-act]'), count = list.querySelector('[data-count]');
        var empty = count ? count.textContent : '';
        function ticked() { return Array.prototype.filter.call(boxes, function (b) { return b.checked; }); }
        function show() {
            var n = ticked().length;
            if (go) { go.disabled = n === 0; }
            if (count) { count.textContent = n ? {{ \Illuminate\Support\Js::from(__(':n ticked')) }}.replace(':n', n) : empty; }
            if (all) { all.checked = n > 0 && n === boxes.length; all.indeterminate = n > 0 && n < boxes.length; }
        }
        boxes.forEach(function (b) { b.addEventListener('change', show); });
        if (all) { all.addEventListener('change', function () { boxes.forEach(function (b) { b.checked = all.checked; }); show(); }); }
        if (go) { go.addEventListener('click', function () { open(list.dataset.pick, ticked().map(function (b) { return { id: b.value, name: b.dataset.name }; })); }); }
        list.addEventListener('submit', function (e) { e.preventDefault(); });
        show();
    });
    document.querySelectorAll('.eq [data-act-one]').forEach(function (b) {
        b.addEventListener('click', function () { open(b.dataset.actOne, [{ id: b.dataset.id, name: b.dataset.name }]); });
    });
})();
</script>
