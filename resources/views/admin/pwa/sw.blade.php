{{-- The staff portal's service worker, served from admin/sw.js so its scope
     is the staff portal only.

     It never caches a page: staff screens carry money, marks and personal
     records, and a stale one is worse than none. It keeps static files and
     one offline page, shown when there is no connection at all. --}}
const VERSION = @json($version);
const OFFLINE_URL = @json($offlineUrl);
const PRECACHE = @json($precache);
const STATIC_CACHE = 'pax-staff-static-v' + VERSION;
const SHELL_CACHE = 'pax-staff-shell-v' + VERSION;

@if(!$enabled)
@verbatim
// The kill switch (PWA_ENABLED=false): clear every cache and unregister.
self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (event) {
  event.waitUntil(
    caches.keys()
      .then(function (names) { return Promise.all(names.map(function (n) { return caches.delete(n); })); })
      .then(function () { return self.registration.unregister(); })
  );
});
@endverbatim
@else
@verbatim
function isStaticAsset(url) {
  // May be a signature or stamp (App\Support\PrivatePictures): never kept on the device.
  if (/\/uploads\/editor\//.test(url.pathname)) { return false; }
  return /\/dashboard\//.test(url.pathname)
      || /\/pwa\//.test(url.pathname)
      || /\/uploads\/setting\//.test(url.pathname)
      || /\.(css|js|woff2?|ttf|eot|svg|png|jpe?g|gif|ico)$/i.test(url.pathname);
}

self.addEventListener('install', function (event) {
  event.waitUntil(
    caches.open(SHELL_CACHE)
      .then(function (cache) { return cache.addAll(PRECACHE); })
      .then(function () { return self.skipWaiting(); })
  );
});

self.addEventListener('activate', function (event) {
  event.waitUntil(
    caches.keys().then(function (names) {
      return Promise.all(names.map(function (name) {
        if (name !== STATIC_CACHE && name !== SHELL_CACHE) { return caches.delete(name); }
        return null;
      }));
    }).then(function () { return self.clients.claim(); })
  );
});

self.addEventListener('fetch', function (event) {
  var request = event.request;
  if (request.method !== 'GET') { return; }
  var url = new URL(request.url);
  if (url.origin !== self.location.origin) { return; }

  // Pages: always live. Only with no connection at all, the offline page.
  if (request.mode === 'navigate') {
    event.respondWith(
      fetch(request).catch(function () { return caches.match(OFFLINE_URL); })
    );
    return;
  }

  // Static files: from the network, kept as a fallback.
  if (isStaticAsset(url)) {
    event.respondWith(
      fetch(request).then(function (response) {
        if (response && response.ok) {
          var copy = response.clone();
          caches.open(STATIC_CACHE).then(function (cache) { cache.put(request, copy); });
        }
        return response;
      }).catch(function () { return caches.match(request); })
    );
  }
});
@endverbatim
@endif
