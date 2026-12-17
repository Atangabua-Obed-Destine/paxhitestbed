/*
 * What the phone stylesheet (public/dashboard/css/student-phone.css) cannot do
 * alone. Nothing here changes a page on a laptop: the classes it adds only
 * mean something in that stylesheet, which a laptop never loads.
 *
 * Tables become cards. Each cell is given its column's heading, the column
 * that names the row becomes the card's title, buttons go along the bottom and
 * empty cells are left out. A heading can say more with data-ph:
 *     title    this column names the row
 *     hide     leave it out on a phone (it repeats something, or is a number)
 *     nonzero  only when it is not zero
 *     full     a line to itself
 *     status   beside the title, without its heading
 *     above1   only when it is more than one
 * and on the table itself, data-ph="off" keeps it a table, "compact" makes a
 * list of short rows instead of cards.
 */
(function () {
    'use strict';

    var phone = window.matchMedia('(max-width: 767px)');
    var text = function (el) { return (el.innerText !== undefined && el.offsetParent !== null ? el.innerText : el.textContent || '').replace(/\s+/g, ' ').trim(); };

    /* ------------------------------------------------------------ tables */

    var NAMES = [/^(course|subject|module)( title| name)?s?$/i, /title$/i, /^(fees?|payment) type$/i, /^fee( ?\/.*)?$/i, /book/i, /^leave subject/i, /installment/i, /name$/i, /^payment id$/i];

    function columns(table) {
        var head = table.tHead;
        if (!head || head.rows.length !== 1) { return null; }
        var cols = [], cells = head.rows[0].cells;
        for (var i = 0; i < cells.length; i++) {
            if (cells[i].colSpan > 1) { return null; }
            cols.push({ label: (cells[i].getAttribute('data-ph-label') || cells[i].textContent || '').replace(/\s+/g, ' ').trim(), as: cells[i].getAttribute('data-ph') || '' });
        }
        return cols;
    }

    function pickTitle(cols) {
        var i, n;
        for (i = 0; i < cols.length; i++) { if (cols[i].as === 'title') { return i; } }
        for (n = 0; n < NAMES.length; n++) {
            for (i = 0; i < cols.length; i++) { if (!cols[i].as && NAMES[n].test(cols[i].label)) { return i; } }
        }
        for (i = 0; i < cols.length; i++) { if (!cols[i].as && cols[i].label && !/^(#|no\.?|sl)$/i.test(cols[i].label)) { return i; } }
        return 0;
    }

    function dressRow(row, cols, title, foot) {
        var at = 0;
        Array.prototype.forEach.call(row.cells, function (cell) {
            var span = cell.colSpan || 1, col = cols[at] || { label: '', as: '' }, here = at;
            at += span;
            cell.classList.remove('ph-title', 'ph-full', 'ph-mid', 'ph-hide', 'ph-acts', 'ph-check', 'ph-status');

            var words = (cell.textContent || '').replace(/\s+/g, ' ').trim();
            var tools = cell.querySelector('a.btn, button, form, input:not([type=hidden]), select');
            var tick = cell.querySelector('input[type=checkbox], input[type=radio]');
            var other = cell.querySelector('img, svg, i, .progress, canvas');

            if (span > 1) {
                cell.removeAttribute('data-label');
                cell.classList.add(words || tools || other ? 'ph-full' : 'ph-hide');
                return;
            }
            if (!foot && tick && words.length < 3) { cell.classList.add('ph-check'); return; }
            if (!words && !tools && !other) { cell.classList.add('ph-hide'); return; }
            if (col.as === 'hide' || (!col.as && /^(#|no\.?|sl)$/i.test(col.label))) { cell.classList.add('ph-hide'); return; }
            if (col.as === 'nonzero' && !/[1-9]/.test(words)) { cell.classList.add('ph-hide'); return; }
            if (col.as === 'above1' && !(parseFloat(words) > 1)) { cell.classList.add('ph-hide'); return; }
            if (!foot && here === title) { cell.classList.add('ph-title'); return; }
            if (!col.as && (words === '-' || words === '—' || words === 'N/A')) { cell.classList.add('ph-hide'); return; }
            if (!foot && (tools || (!col.as && /^actions?$/i.test(col.label)))) { cell.classList.add('ph-acts'); return; }
            if (!foot && (col.as === 'status' || (!col.as && /^((workflow )?status|result|remark)$/i.test(col.label)))) {
                cell.classList.add('ph-status');
                row.classList.add('ph-has-status');
                return;
            }

            if (col.label) { cell.setAttribute('data-label', col.label); }
            var long = Math.max(words.length, col.label.length * 0.8);
            if (col.as === 'full' || long > 26 || cell.querySelector('.progress')) { cell.classList.add('ph-full'); }
            else if (long > 12) { cell.classList.add('ph-mid'); }
        });
    }

    function dress(table) {
        var cols = table._phCols;
        ['tBodies', 'tFoot'].forEach(function (part) {
            var boxes = part === 'tFoot' ? (table.tFoot ? [table.tFoot] : []) : table.tBodies;
            Array.prototype.forEach.call(boxes, function (box) {
                Array.prototype.forEach.call(box.rows, function (row) { dressRow(row, cols, table._phTitle, part === 'tFoot'); });
            });
        });
    }

    function stack(table) {
        if (table._phCols || table.getAttribute('data-ph') === 'off' || table.classList.contains('table-attendance') || table.querySelector('table')) { return; }
        var cols = columns(table);
        if (!cols || cols.length < 3) { return; }
        // Three or four short columns fit a phone as they are.
        if (cols.length < 5 && table.getAttribute('data-ph') !== 'cards') {
            var box = table.parentElement;
            if (table.offsetWidth && table.offsetWidth <= box.clientWidth + 1) { return; }
        }
        table._phCols = cols;
        table._phTitle = pickTitle(cols);
        table.classList.add('ph-stack');
        if (table.getAttribute('data-ph') === 'compact') { table.classList.add('ph-compact'); }
        dress(table);
        // Searching, paging and pages that add their own rows.
        Array.prototype.forEach.call(table.tBodies, function (body) {
            new MutationObserver(function () { dress(table); }).observe(body, { childList: true });
        });
    }

    /* The search box and the pages under a table, when they have work to do. */
    function tools(table) {
        var none = table.querySelector('td.dataTables_empty');
        if (none && /No data available/.test(none.textContent)) { none.textContent = 'Nothing here yet.'; }
        var wrap = table.closest('.dataTables_wrapper');
        if (!wrap || !window.jQuery || !jQuery.fn.dataTable || !jQuery.fn.dataTable.isDataTable(table)) { return; }
        var box = wrap.querySelector('.dataTables_filter input');
        if (box && !box.placeholder) { box.placeholder = (box.closest('label').textContent || '').replace(/[:\s]+$/, '').trim() || 'Search'; }
        var say = function () {
            var info = jQuery(table).DataTable().page.info();
            wrap.classList.toggle('ph-none', info.recordsTotal === 0);
            wrap.classList.toggle('ph-one', info.pages < 2);
        };
        say();
        if (!table._phTools) { table._phTools = true; jQuery(table).on('draw.dt', say); }
    }

    /* ----------------------------------------------------------- filters */

    function summary(form) {
        var said = [];
        Array.prototype.forEach.call(form.elements, function (el) {
            if (el.type === 'hidden' || el.type === 'submit' || !el.name || !el.value) { return; }
            var value = el.tagName === 'SELECT' ? (el.selectedIndex >= 0 ? el.options[el.selectedIndex].text : '') : (el.type === 'checkbox' || el.type === 'radio' ? '' : el.value);
            value = value.replace(/\s+/g, ' ').trim();
            if (value && value !== '0' && !/^(all|select|--)/i.test(value)) { said.push(value); }
        });
        return said.join(' · ');
    }

    function fold(form) {
        if (form._phFold || form.getAttribute('data-ph') === 'open') { return; }
        var fields = Array.prototype.filter.call(form.elements, function (el) { return /^(SELECT|INPUT)$/.test(el.tagName) && el.type !== 'hidden' && el.type !== 'submit'; });
        if (fields.length < 2) { return; }
        form._phFold = true;

        var btn = document.createElement('button'), open = form.getAttribute('data-ph') === 'start-open';
        btn.type = 'button';
        btn.className = 'ph-filter-btn ph-only';
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        btn.innerHTML = '<i class="fas fa-sliders-h" aria-hidden="true"></i><span></span><span class="ph-filter-now"></span><i class="fas fa-chevron-down chev" aria-hidden="true"></i>';
        btn.children[1].textContent = document.body.getAttribute('data-ph-filter') || 'Filter';
        btn.children[2].textContent = summary(form);
        form.parentNode.insertBefore(btn, form);
        form.classList.toggle('ph-folded', !open);
        btn.addEventListener('click', function () {
            var closed = form.classList.toggle('ph-folded');
            btn.setAttribute('aria-expanded', closed ? 'false' : 'true');
        });
    }

    /* -------------------------------------------------------------- start */

    // One dialog at a time: the sheet closes, then the next one opens.
    function fromSheet(id, target) {
        var link = document.getElementById(id), sheet = document.getElementById('appMore'), next = document.querySelector(target);
        if (!link || !sheet || !next || !window.bootstrap) { return; }
        link.addEventListener('click', function () {
            sheet.addEventListener('hidden.bs.modal', function () { bootstrap.Modal.getOrCreateInstance(next).show(); }, { once: true });
            bootstrap.Modal.getOrCreateInstance(sheet).hide();
        });
    }
    fromSheet('appMoreProgression', '#manualProgressionModal');

    function start() {
        if (!phone.matches) { return; }
        document.querySelectorAll('.pcoded-content table, .modal table').forEach(stack);
        document.querySelectorAll('.pcoded-content form[method=get], .pcoded-content form[method=GET]').forEach(fold);
        // Every semester closed, so the list is one screen and not ten.
        document.querySelectorAll('.et-dash details.et-semester[open]').forEach(function (d) { d.open = false; });
        var on = document.querySelector('.app-chip.is-on');
        if (on) { on.parentNode.scrollLeft = on.offsetLeft - (on.parentNode.clientWidth - on.offsetWidth) / 2; }
    }

    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
    if (phone.addEventListener) { phone.addEventListener('change', start); }
    // The page's own scripts turn its tables into searchable ones after this has run.
    if (window.jQuery) {
        jQuery(document).on('init.dt', function (event) { if (phone.matches) { tools(event.target); } });
        jQuery(function () { if (phone.matches) { document.querySelectorAll('.dataTables_wrapper table').forEach(tools); } });
    }
    // For pages that draw a table after loading.
    window.studentPhone = { refresh: start };
})();
