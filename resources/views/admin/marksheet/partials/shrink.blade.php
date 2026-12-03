{{--
    Shrink to one page (?shrink=1), landscape only.

    Each transcript is scaled down just far enough for the whole of it -- the
    letterhead, every semester, the totals, the key and the signature/QR
    footer -- to fit on one sheet. A transcript that already fits is left at
    full size. It is measured in the browser rather than estimated on the
    server, because what decides the height is how the course titles wrap in
    the fonts the browser actually has.

    The sheet is zoomed, not transformed: zoom changes the layout height, so
    the printer sees a one-page document. A zoomed sheet keeps its 100% width
    (the browser resolves it before scaling), so it still spans the page, and
    its columns get relatively wider and wrap less, which is itself part of
    the saving. One page is forced: the school asked for every transcript on a
    single sheet however long it is (it first stopped at 60% and let a long
    one run onto a second sheet). The 20% floor is only a safety net for a
    page that cannot be measured; real transcripts land well above it.

    Portrait is left alone: the school asked for this on the sideways layout,
    and a shrunken portrait transcript is the one registrars query.
--}}
@php
    $tpShrink = (bool) optional($marksheet ?? null)->landscape && request()->boolean('shrink');
@endphp
@if($tpShrink)
<style type="text/css">
    /* The print sheet otherwise gets 18px more top padding than the screen,
       where the fit is measured; equal, the measurement is the printed page. */
    @media print { .tp-content { padding-top: 6px; } }
</style>
<script type="text/javascript">
(function () {
    "use strict";
    var MIN = 0.2;
    // A few pixels of slack for the printer's rounding.
    var SLACK = 6;

    function sheetHeight() {
        var probe = document.createElement('div');
        probe.style.cssText = 'position:absolute;visibility:hidden;width:1px;height:210mm;';
        document.body.appendChild(probe);
        var h = probe.getBoundingClientRect().height;
        probe.parentNode.removeChild(probe);
        return h;
    }

    function fit() {
        var target = sheetHeight() - SLACK;
        document.querySelectorAll('.tp-page').forEach(function (page) {
            var sheet = page.querySelector('.tp-sheet');
            if (!sheet) return;
            var set = function (z) {
                sheet.style.zoom = z === 1 ? '' : String(z);
            };
            var height = function () {
                return sheet.getBoundingClientRect().bottom - page.getBoundingClientRect().top;
            };
            set(1);
            if (height() <= target) { page.setAttribute('data-shrink', '1'); return; }
            set(MIN);
            if (height() > target) { page.setAttribute('data-shrink', 'min'); return; }
            // The largest scale that still fits, to within half a percent.
            var lo = MIN, hi = 1;
            while (hi - lo > 0.005) {
                var mid = (lo + hi) / 2;
                set(mid);
                if (height() <= target) lo = mid; else hi = mid;
            }
            set(lo);
            page.setAttribute('data-shrink', lo.toFixed(3));
        });
    }

    // After the letterhead's crest and the web fonts have arrived: both
    // change the height being fitted. The print views wait on this.
    window.tpShrinkReady = new Promise(function (resolve) {
        function run() {
            var fonts = document.fonts && document.fonts.ready ? document.fonts.ready : Promise.resolve();
            fonts.then(fit, fit).then(resolve, resolve);
        }
        if (document.readyState === 'complete') run();
        else window.addEventListener('load', run);
    });
})();
</script>
@endif
