/*
 * Service Worker Motriks : l'espace hôtesse s'ouvre et reste utilisable sans réseau.
 *
 * - Fichiers de l'application (/build) : servis depuis le cache, ils portent une empreinte.
 * - Pages /terrain (hôtesse) et /commercial : réseau d'abord, dernière version connue si le réseau manque.
 * - Rien d'autre n'est conservé : les pages responsable et les envois restent en direct.
 *
 * Les pages contiennent des données personnelles : l'application demande leur effacement
 * à la déconnexion ou au changement de compte (message « clear-pages »).
 */
const ASSETS = 'motriks-assets-v1';
const PAGES = 'motriks-pages-v1';
const KNOWN = [ASSETS, PAGES];
const OFFLINE_PAGE = '/offline.html';

/** Au-delà de ce délai sur un réseau faible, on sert la dernière version connue. */
const NETWORK_TIMEOUT_MS = 5000;

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches
            .open(ASSETS)
            // Toujours la dernière version de la page « hors ligne » (pas celle du cache HTTP du navigateur)
            .then((cache) =>
                cache.add(new Request(OFFLINE_PAGE, { cache: 'reload' })),
            )
            .then(() => self.skipWaiting()),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches
            .keys()
            .then((keys) =>
                Promise.all(
                    keys
                        .filter((key) => !KNOWN.includes(key))
                        .map((key) => caches.delete(key)),
                ),
            )
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('message', (event) => {
    if (event.data?.type === 'clear-pages') {
        event.waitUntil(caches.delete(PAGES));
    }
    if (event.data?.type === 'cache-page') {
        event.waitUntil(cachePage(event.data.url));
    }
    if (event.data?.type === 'sync-assets') {
        event.waitUntil(syncAssets());
    }
});

/*
 * Notifications push (WebPush) : chaque notification porte un titre, un texte court et l'adresse
 * de la page concernée. Un toucher ouvre cette page, dans la fenêtre Motriks déjà ouverte s'il y en a une.
 */
self.addEventListener('push', (event) => {
    let payload = {};
    try {
        payload = event.data ? event.data.json() : {};
    } catch {
        payload = { title: 'Motriks', body: event.data?.text() ?? '' };
    }

    const title = payload.title || 'Motriks';
    event.waitUntil(
        Promise.all([
            self.registration.showNotification(title, {
                body: payload.body || '',
                icon: payload.icon || '/icon-192.png',
                badge: payload.badge || '/badge-96.png',
                lang: payload.lang || 'fr',
                tag: payload.tag,
                renotify: Boolean(payload.tag),
                data: { url: payload.data?.url || '/app' },
            }),
            // Fenêtres Motriks ouvertes : elles mettent leurs données à jour (cf. resources/js/lib/live-refresh.ts)
            self.clients
                .matchAll({ type: 'window' })
                .then((windows) =>
                    windows.forEach((w) =>
                        w.postMessage({ type: 'push-received' }),
                    ),
                ),
            updateBadge(),
        ]),
    );
});

/*
 * Abonnement renouvelé par le navigateur (il expire de lui-même) : sans cela, le serveur garde l'ancienne
 * adresse, la supprime au premier envoi refusé, et les notifications s'arrêtent sans prévenir.
 * Réabonnement avec la même clé ; les fenêtres ouvertes envoient le nouvel abonnement au serveur
 * (lib/pwa.ts, setupPushSync). Application fermée : il part à la prochaine ouverture (adresse changée).
 */
self.addEventListener('pushsubscriptionchange', (event) => {
    event.waitUntil(
        (async () => {
            const key = event.oldSubscription?.options?.applicationServerKey;
            if (
                key &&
                !(await self.registration.pushManager.getSubscription())
            ) {
                await self.registration.pushManager
                    .subscribe({
                        userVisibleOnly: true,
                        applicationServerKey: key,
                    })
                    .catch(() => {});
            }
            const windows = await self.clients.matchAll({ type: 'window' });
            windows.forEach((w) =>
                w.postMessage({ type: 'push-resubscribed' }),
            );
        })(),
    );
});

/*
 * Pastille sur l'icône de l'application installée (nombre de non lues), même application fermée.
 * La notification est peut-être encore en cours d'enregistrement : le nombre est relevé un instant après.
 * Sans réponse du serveur, un simple point signale qu'il y a du nouveau.
 */
async function updateBadge() {
    if (!('setAppBadge' in self.navigator)) {
        return;
    }

    await new Promise((resolve) => setTimeout(resolve, 2500));

    try {
        const response = await fetch('/notifications/pouls', {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { Accept: 'application/json' },
        });
        if (!response.ok || response.redirected) {
            throw new Error(String(response.status));
        }
        const { unread } = await response.json();
        await (unread > 0
            ? self.navigator.setAppBadge(unread)
            : self.navigator.clearAppBadge());
    } catch {
        await self.navigator.setAppBadge().catch(() => {});
    }
}

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    // Jamais vers un autre site : une adresse d'un autre domaine ouvre l'application
    const asked = new URL(
        event.notification.data?.url || '/app',
        self.location.origin,
    );
    const target =
        asked.origin === self.location.origin
            ? asked.href
            : new URL('/app', self.location.origin).href;

    event.waitUntil(
        self.clients
            .matchAll({ type: 'window', includeUncontrolled: true })
            .then((windows) => {
                const open = windows.find(
                    (w) => new URL(w.url).origin === self.location.origin,
                );
                if (open) {
                    return open
                        .focus()
                        .then((w) =>
                            w && 'navigate' in w
                                ? w.navigate(target)
                                : undefined,
                        );
                }
                return self.clients.openWindow(target);
            }),
    );
});

self.addEventListener('fetch', (event) => {
    const { request } = event;
    const url = new URL(request.url);

    if (request.method !== 'GET' || url.origin !== self.location.origin) {
        return;
    }

    if (url.pathname.startsWith('/build/')) {
        event.respondWith(cacheFirst(request));

        return;
    }

    // Fichiers (PDF, exports Excel, photos…) : directement au réseau, sans passer par le Service Worker.
    // Traités comme une page, un PDF un peu long à produire dépassait le délai réseau et le téléchargement
    // recevait à la place l'accueil gardé en mémoire : rien ne s'enregistrait sur PC ni sur Android
    // (Safari sur iPhone ne fait pas passer ces téléchargements par ici, d'où « ça ne marche que sur iPhone »).
    if (isFileDownload(url)) {
        return;
    }

    const isInertia = request.headers.has('X-Inertia');
    const isTerrain = /^\/(terrain|commercial)(\/|$)/.test(url.pathname);

    // Rechargement partiel : réponse incomplète, à ne pas garder comme page
    if (
        isTerrain &&
        (request.mode === 'navigate' ||
            (isInertia && !request.headers.has('X-Inertia-Partial-Component')))
    ) {
        event.respondWith(networkFirst(request, url, isInertia));

        return;
    }

    // Ouverture de l'application installée (/app, ou / pour les anciennes installations)
    if (
        request.mode === 'navigate' &&
        (url.pathname === '/app' || url.pathname === '/')
    ) {
        event.respondWith(launch(request));

        return;
    }

    if (request.mode === 'navigate') {
        event.respondWith(
            fetch(request).catch(() => caches.match(OFFLINE_PAGE)),
        );
    }
});

/** Un fichier à télécharger plutôt qu'une page, reconnu à son adresse (…/pdf, …/photos/…, .xlsx…). */
function isFileDownload(url) {
    return (
        /\/(pdf|excel|export|exports|modele|telecharger|download)(\/|$)/i.test(
            url.pathname,
        ) ||
        /\/photos?\//i.test(url.pathname) ||
        /\.(pdf|xlsx|xls|csv|zip|jpe?g|png|webp)$/i.test(url.pathname)
    );
}

/**
 * Démarrage de l'application : en ligne, le serveur dirige vers l'espace de l'utilisateur. Sans réseau
 * (ou réseau trop lent), l'espace hôtesse gardé en mémoire s'ouvre, comme une application mobile.
 */
async function launch(request) {
    const pages = await caches.open(PAGES);
    // Les pages gardées sont effacées au changement de compte : une seule des deux existe
    const kept =
        (await pages.match('/terrain')) ?? (await pages.match('/commercial'));
    const network = fetch(request).then(forgetIfSignedOut);

    if (!kept) {
        return network.catch(() => caches.match(OFFLINE_PAGE));
    }

    network.catch(() => {});

    try {
        const first = await Promise.race([
            network,
            new Promise((resolve) =>
                setTimeout(resolve, NETWORK_TIMEOUT_MS, 'timeout'),
            ),
        ]);

        return first === 'timeout' ? kept : first;
    } catch {
        return kept;
    }
}

/**
 * Le serveur renvoie vers la connexion (session expirée, compte suspendu) : les pages gardées hors ligne
 * ne doivent plus s'ouvrir sans lui, surtout sur un téléphone partagé où quelqu'un d'autre va se connecter.
 */
function forgetIfSignedOut(response) {
    if (response.redirected && new URL(response.url).pathname === '/login') {
        caches.delete(PAGES);
    }

    return response;
}

/**
 * Garde la page complète : une navigation dans l'application ne charge que ses données,
 * or c'est la page complète qu'il faut pour rouvrir l'application sans réseau.
 */
async function cachePage(path) {
    const response = await fetch(path, {
        credentials: 'same-origin',
        headers: { Accept: 'text/html' },
    });

    if (response.ok && !response.redirected) {
        const cache = await caches.open(PAGES);
        await cache.put(path, response);
    }
}

async function cacheFirst(request) {
    const cached = await caches.match(request);

    if (cached) {
        return cached;
    }

    const response = await fetch(request);

    if (response.ok) {
        const cache = await caches.open(ASSETS);
        await cache.put(request, response.clone());
    }

    return response;
}

async function networkFirst(request, url, isInertia) {
    const cache = await caches.open(PAGES);
    // Une même adresse existe en page complète et en réponse Inertia : deux entrées distinctes
    const key = isInertia
        ? `${url.pathname}${url.search}#inertia`.replace(
              '#',
              url.search ? '&_i=' : '?_i=',
          )
        : `${url.pathname}${url.search}`;

    const network = fetch(request)
        .then(forgetIfSignedOut)
        .then((response) => {
            // Une redirection (session expirée vers la connexion) n'est pas la page demandée
            if (
                response.ok &&
                !response.redirected &&
                response.type === 'basic'
            ) {
                cache.put(key, response.clone());
            }

            return response;
        });

    try {
        const first = await Promise.race([
            network,
            new Promise((resolve) =>
                setTimeout(resolve, NETWORK_TIMEOUT_MS, 'timeout'),
            ),
        ]);

        if (first !== 'timeout') {
            return first;
        }

        network.catch(() => {});

        return (await cache.match(key)) ?? (await network);
    } catch (error) {
        const cached = await cache.match(key);

        if (cached) {
            return cached;
        }

        if (request.mode === 'navigate') {
            // Page jamais ouverte avec du réseau (ex. rapport d'une prise de service faite hors ligne) :
            // l'accueil de l'hôtesse, qui reprend la journée gardée sur le téléphone
            return (
                (await cache.match('/terrain')) ??
                (await cache.match('/commercial')) ??
                caches.match(OFFLINE_PAGE)
            );
        }

        throw error;
    }
}

/**
 * Met en cache d'avance ce qu'il faut pour ouvrir l'espace hôtesse hors ligne, et retire
 * les fichiers des versions précédentes. La liste vient du manifeste de la compilation.
 */
async function syncAssets() {
    const response = await fetch('/build/manifest.json', { cache: 'reload' });

    if (!response.ok) {
        return;
    }

    const manifest = await response.json();
    const wanted = new Set();
    const collect = (key) => {
        const entry = manifest[key];

        if (!entry || wanted.has(`/build/${entry.file}`)) {
            return;
        }

        wanted.add(`/build/${entry.file}`);
        (entry.css ?? []).forEach((file) => wanted.add(`/build/${file}`));
        (entry.assets ?? []).forEach((file) => wanted.add(`/build/${file}`));
        (entry.imports ?? []).forEach(collect);
    };

    Object.keys(manifest)
        .filter(
            (key) =>
                manifest[key].isEntry ||
                key.includes('/pages/terrain/') ||
                key.includes('/pages/commercial/'),
        )
        .forEach(collect);

    const cache = await caches.open(ASSETS);
    await Promise.allSettled(
        [...wanted].map(async (path) => {
            if (!(await cache.match(path))) {
                await cache.add(path);
            }
        }),
    );

    const current = new Set(
        Object.values(manifest)
            .flatMap((e) => [e.file, ...(e.css ?? []), ...(e.assets ?? [])])
            .map((file) => `/build/${file}`),
    );

    for (const request of await cache.keys()) {
        const path = new URL(request.url).pathname;

        if (path.startsWith('/build/') && !current.has(path)) {
            await cache.delete(request);
        }
    }
}
