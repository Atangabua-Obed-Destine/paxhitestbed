{{-- The staff portal as an app: its manifest, its worker, and the "Install the app" buttons
     (App\Http\Controllers\Admin\StaffPwaController). On its own host (staff.paxhi.org) it
     installs separately from the student app.

     Any [data-app-install] element, kept hidden, is shown when this device can install the
     app: the browser has offered it (Chrome, Edge, Android), or it is an iPhone or iPad, where
     Apple gives no button and the steps are shown instead. Nothing inside the workspace's
     tabs, and nothing once the app runs in its own window. --}}
@if(config('pwa.enabled'))
    <link rel="manifest" href="{{ route('admin.pwa.manifest') }}">
    <meta name="theme-color" content="{{ config('pwa.staff_theme_color', '#1a1a1a') }}">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="{{ __(':school Staff', ['school' => config('pwa.short_name') ?: config('app.name')]) }}">
    <link rel="apple-touch-icon" href="{{ \App\Support\AppIcons::url(192) }}">
    @include('common.inc.pwa_register', ['sw' => route('admin.pwa.sw'), 'scope' => rtrim(url('admin'), '/')])
    <script>
    (function () {
        if (window.top !== window) { return; }
        if ((window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) || window.navigator.standalone === true) { return; }

        var offer = null;
        var isIos = /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
        var IOS_STEPS = @json(__('To install the app on an iPhone or iPad: open this page in Safari, tap the Share button, then "Add to Home Screen".'));
        var can = false;
        function draw() {
            [].forEach.call(document.querySelectorAll('[data-app-install]'), function (e) { e.hidden = !can; });
        }
        function set(on) { can = on; draw(); }

        // The browser may make its offer before the buttons are on the page.
        document.addEventListener('DOMContentLoaded', draw);
        window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); offer = e; set(true); });
        window.addEventListener('appinstalled', function () { offer = null; set(false); });
        if (isIos) { set(true); }

        document.addEventListener('click', function (e) {
            var button = e.target.closest ? e.target.closest('[data-app-install-btn]') : null;
            if (!button) { return; }
            e.preventDefault();
            if (offer) {
                // An offer can be used once; the browser makes another if this one is declined.
                var asked = offer;
                offer = null;
                asked.prompt();
                asked.userChoice.then(function () { if (!offer) { set(false); } }, function () {});
            } else if (isIos) {
                alert(IOS_STEPS);
            }
        });
    })();
    </script>
@endif
