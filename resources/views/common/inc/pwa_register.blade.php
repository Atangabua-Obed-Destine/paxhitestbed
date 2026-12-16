{{-- Registers a portal's service worker for the whole portal, its front page included.
     $sw: the worker's address; $scope: the portal's address without a closing slash,
     because the dashboard lives at /admin (or /student) itself, and a scope of
     "/admin/" leaves it outside its own app. The registration with the older,
     narrower scope is removed. --}}
<script>
    if ('serviceWorker' in navigator && window.top === window) {
        window.addEventListener('load', function () {
            var sw = @json($sw), scope = @json($scope);
            navigator.serviceWorker.register(sw, { scope: scope }).then(function () {
                return navigator.serviceWorker.getRegistrations();
            }).then(function (all) {
                all.forEach(function (r) { if (r.scope === scope + '/') { r.unregister(); } });
            }).catch(function () { /* never block a page over this */ });
        });
    }
</script>
