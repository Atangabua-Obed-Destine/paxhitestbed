{{--
    The TESTBED bar and the mark on printouts, put into every page of the
    training copy by App\Testbed\MarkPages. Never drawn on a real install.

    The bar takes the place of the portals' and website's notice bar: it uses
    the same class and the same --notice-h, so the header, the sidebar and the
    desktop workspace already move down under it.
--}}
<div id="testbedBar" class="site-announcement" role="note">
    <strong>TESTBED</strong><span class="tb-long"> &nbsp;&middot;&nbsp; {{ __('For training only. Nothing here is real, and no email, SMS or payment is sent.') }}</span><span class="tb-short"> &middot; {{ __('training only') }}</span>
</div>
<div id="testbedPrint" aria-hidden="true">TESTBED &ndash; NOT VALID</div>
<div id="testbedPrintTop" aria-hidden="true">TESTBED &ndash; NOT VALID &ndash; {{ __('printed from the training system') }}</div>
<style>
    :root { --notice-h: 28px !important; }
    #testbedBar {
        position: fixed; top: 0; left: 0; right: 0; height: 28px; z-index: 100000;
        display: flex; align-items: center; justify-content: center; box-sizing: border-box; padding: 0 12px;
        background: #b91c1c; color: #fff; white-space: pre; overflow: hidden;
        font: 600 13px/1 'Segoe UI', system-ui, Arial, sans-serif; text-align: center;
    }
    #testbedBar strong { letter-spacing: .12em; font-weight: 800; }
    #testbedBar .tb-short { display: none; }
    @media (max-width: 700px) { #testbedBar .tb-long { display: none; } #testbedBar .tb-short { display: inline; } }
    .site-announcement:not(#testbedBar), #announcement-ticker { display: none !important; }

    /* The portals start under the bar, as they do under the notice bar. */
    .pcoded-header { top: var(--notice-h) !important; }
    .pcoded-navbar { top: var(--notice-h) !important; }
    .pcoded-main-container { margin-top: calc(56px + var(--notice-h)) !important; }
    /* Pages without a fixed header of their own: logins, forms, previews. */
    body:not(:has(.pcoded-header)) { padding-top: 28px; }

    html.testbed-inner #testbedBar { display: none !important; }
    html.testbed-inner { --notice-h: 0px !important; }
    html.testbed-inner body { padding-top: 0; }

    #testbedPrint, #testbedPrintTop { display: none; }
    @media print {
        #testbedBar { display: none !important; }
        body { padding-top: 0 !important; }
        /* A short receipt can end above the diagonal mark. */
        #testbedPrintTop {
            display: block !important; visibility: visible !important; position: static;
            text-align: center; font: 700 11px/14px Arial, sans-serif; color: #b91c1c;
            -webkit-print-color-adjust: exact; print-color-adjust: exact;
        }
        #testbedPrint {
            display: block !important; visibility: visible !important; position: fixed; top: 42%; left: 0; right: 0; z-index: 100000;
            transform: rotate(-32deg); text-align: center; white-space: nowrap;
            font: 800 64px/1 Arial, sans-serif; color: rgba(185, 28, 28, .28);
            -webkit-print-color-adjust: exact; print-color-adjust: exact;
        }
    }
</style>
<script>if (window.self !== window.top) document.documentElement.classList.add('testbed-inner');</script>
