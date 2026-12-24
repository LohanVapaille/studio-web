/*
 * Service worker du back-office (PWA « Lova · Budget »), portée : admin/.
 *
 * - Pages : toujours le réseau (données privées et à jour, jamais mises en cache) ;
 *   hors connexion, une page « Pas de connexion ».
 * - Fichiers statiques (build Vite aux noms hachés, CSS, images, polices) : cache d'abord,
 *   mis à jour en arrière-plan, pour un démarrage rapide.
 * - Le reste (Livewire, API du budget, POST…) passe sans intervention.
 *
 * Changer VERSION vide les anciens caches au prochain lancement.
 */
const VERSION = "v1";
const CACHE = `lova-admin-${VERSION}`;
const OFFLINE_URL = new URL("admin-offline.html", self.location).href;
const PRECACHE = [OFFLINE_URL, new URL("img/pwa/icon-192.png", self.location).href];
const STATIC = /\/(build|css|img|fonts)\//;

self.addEventListener("install", (event) => {
    event.waitUntil(caches.open(CACHE).then((cache) => cache.addAll(PRECACHE)).then(() => self.skipWaiting()));
});

self.addEventListener("activate", (event) => {
    event.waitUntil(
        caches
            .keys()
            .then((keys) => Promise.all(keys.filter((k) => k.startsWith("lova-admin-") && k !== CACHE).map((k) => caches.delete(k))))
            .then(() => self.clients.claim()),
    );
});

self.addEventListener("fetch", (event) => {
    const { request } = event;
    if (request.method !== "GET" || new URL(request.url).origin !== self.location.origin) return;

    if (request.mode === "navigate") {
        event.respondWith(fetch(request).catch(() => caches.match(OFFLINE_URL)));
        return;
    }

    if (STATIC.test(new URL(request.url).pathname)) {
        event.respondWith(
            caches.open(CACHE).then(async (cache) => {
                const cached = await cache.match(request);
                const network = fetch(request)
                    .then((response) => {
                        if (response.ok) cache.put(request, response.clone());
                        return response;
                    })
                    .catch(() => cached);
                return cached || network;
            }),
        );
    }
});
