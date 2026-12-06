// Service worker: lets the system be installed and shows a page when offline.
const CACHE = "ctu-attendance-v1";

const FILES = [
    "index.html",
    "style.css",
    "script.js",
    "offline.html",
    "manifest.json",
    "images/icon-192.png",
    "images/icon-512.png"
];

self.addEventListener("install", event => {
    event.waitUntil(caches.open(CACHE).then(cache => cache.addAll(FILES)));
    self.skipWaiting();
});

self.addEventListener("activate", event => {
    event.waitUntil(
        caches.keys().then(keys => Promise.all(
            keys.filter(key => key !== CACHE).map(key => caches.delete(key))
        ))
    );
    self.clients.claim();
});

self.addEventListener("fetch", event => {
    const request = event.request;
    const url = new URL(request.url);

    // Never cache API data, other websites, or form submissions.
    if (
        request.method !== "GET" ||
        url.origin !== location.origin ||
        url.pathname.includes("/api/")
    ) {
        return;
    }

    // Opening a page without a connection shows the offline page.
    if (request.mode === "navigate") {
        event.respondWith(
            fetch(request).catch(() => caches.match("offline.html"))
        );
        return;
    }

    // Always try the network first so updates appear right away.
    if (FILES.some(file => url.pathname.endsWith("/" + file))) {
        event.respondWith(
            fetch(request)
                .then(response => {
                    if (response.ok) {
                        const copy = response.clone();
                        caches.open(CACHE).then(cache => cache.put(request, copy));
                    }
                    return response;
                })
                .catch(() => caches.match(request))
        );
    }
});