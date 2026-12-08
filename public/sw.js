/*
 * Service Worker Motriks : l'application s'ouvre et reste utilisable sans réseau, pour chaque rôle
 * de l'entreprise (cf. App\Support\OfflineAccess).
 *
 * - Fichiers de l'application (/build) : servis depuis le cache, ils portent une empreinte.
 * - Pages /terrain (hôtesse) et /commercial : réseau d'abord, dernière version connue si le réseau manque ;
 *   leurs actions sans réseau attendent dans la file de l'application (lib/outbox.ts).
 * - Pages des responsables (gérant, superviseur, comptable) : de même, en consultation seule. Gardées
 *   seulement quand l'application l'a permis (message « offline-scope ») : jamais pour le super
 *   administrateur, ni pendant une connexion « en tant que ».
 * - Le reste (espace admin, paramètres, abonnement, connexion, envois) reste en direct.
 *
 * Les pages contiennent des données personnelles : l'application demande leur effacement
 * à la déconnexion ou au changement de compte (message « clear-pages »).
 */
const ASSETS = 'motriks-assets-v1';
const PAGES = 'motriks-pages-v1';
const META = 'motriks-meta-v1';
const KNOWN = [ASSETS, PAGES, META];
const OFFLINE_PAGE = '/offline.html';
/** Logo et icônes de l'en-tête : sans eux, l'application hors ligne s'ouvre sans son logo. */
const BRAND = [
    '/images/logos/motriks-logo.svg',
    '/favicon.svg?v=2',
    '/icon-192.png',
];
/** Réglage hors ligne du compte connecté, gardé d'un démarrage à l'autre du Service Worker. */
const SCOPE_KEY = '/__motriks/hors-ligne';

/** Au-delà de ce délai sur un réseau faible, on sert la dernière version connue. */
const NETWORK_TIMEOUT_MS = 5000;
/** Pages des responsables, plus lourdes (tableaux, chiffres) : on attend un peu plus le réseau. */
const MANAGER_TIMEOUT_MS = 8000;

/** Écrans des responsables consultables sans réseau. */
const MANAGER_PAGES =
    /^\/(dashboard|rapports|rapports-journaliers|personnel|sites|products|affectations|events|controles|plans-action|activite|stock|bons-de-commande|tickets|entreprise|notifications|aide)(\/|$)/;
/** Réponses JSON de la cloche : jamais gardées. */
const NEVER_KEPT = /^\/notifications\/(apercu|pouls)(\/|$)/;

/** { enabled, home } : lu une fois, puis gardé en mémoire tant que le Service Worker vit. */
let scope = null;

async function readScope() {
    if (scope) {
        return scope;
    }
    const kept = await (await caches.open(META)).match(SCOPE_KEY);
    scope = kept ? await kept.json() : { enabled: false, home: null };

    return scope;
}

async function writeScope(next) {
    scope = { enabled: Boolean(next.enabled), home: next.home || null };
    await (
        await caches.open(META)
    ).put(
        SCOPE_KEY,
        new Response(JSON.stringify(scope), {
            headers: { 'Content-Type': 'application/json' },
        }),
    );
    // Déconnecté, super administrateur, connexion « en tant que » : rien ne reste sur l'appareil
    if (!scope.enabled) {
        await caches.delete(PAGES);
    }
}

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches
            .open(ASSETS)
            // Toujours la dernière version de la page « hors ligne » (pas celle du cache HTTP du navigateur)
            .then((cache) =>
                Promise.all([
                    cache.add(new Request(OFFLINE_PAGE, { cache: 'reload' })),
                    // Le logo n'empêche pas l'installation s'il manque
                    ...BRAND.map((path) =>
                        cache
                            .add(new Request(path, { cache: 'reload' }))
                            .catch(() => {}),
                    ),
                ]),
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
    if (event.data?.type === 'offline-scope') {
        event.waitUntil(writeScope(event.data));
    }
    if (event.data?.type === 'warm-pages') {
        event.waitUntil(warmPages(event.data));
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

    // Logo et icônes : tout de suite depuis l'appareil, remis à jour en arrière-plan
    if (BRAND.includes(`${url.pathname}${url.search}`)) {
        event.respondWith(fromCacheThenRefresh(event, request));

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
    const isManager =
        MANAGER_PAGES.test(url.pathname) && !NEVER_KEPT.test(url.pathname);

    // Rechargement partiel : réponse incomplète, à ne pas garder comme page
    if (
        (isTerrain || isManager) &&
        (request.mode === 'navigate' ||
            (isInertia && !request.headers.has('X-Inertia-Partial-Component')))
    ) {
        event.respondWith(networkFirst(event, url, isInertia, isManager));

        return;
    }

    // Ouverture de l'application installée (/app, ou / pour les anciennes installations)
    if (
        request.mode === 'navigate' &&
        (url.pathname === '/app' || url.pathname === '/')
    ) {
        event.respondWith(launch(event));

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
async function launch(event) {
    const { request } = event;
    const kept = await keptHome();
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

        if (first !== 'timeout') {
            return first;
        }
    } catch {
        // pas de réseau : l'accueil gardé
    }
    tellServedFromCache(event);

    return kept;
}

/**
 * Accueil du compte gardé sur l'appareil : celui du rôle (tableau de bord du responsable),
 * sinon l'espace hôtesse ou commercial. Les pages sont effacées au changement de compte :
 * il n'y en a qu'un.
 */
async function keptHome() {
    const pages = await caches.open(PAGES);
    const { home } = await readScope();

    return (
        (home ? await pages.match(home) : undefined) ??
        (await pages.match('/terrain')) ??
        (await pages.match('/commercial'))
    );
}

/** Clé d'une page dans le cache : une même adresse existe en page complète et en réponse Inertia. */
function pageKey(url, isInertia) {
    return isInertia
        ? `${url.pathname}${url.search}#inertia`.replace(
              '#',
              url.search ? '&_i=' : '?_i=',
          )
        : `${url.pathname}${url.search}`;
}

/**
 * Prévient l'écran que la page vient du cache (pas de réseau, ou réseau trop lent) : il affiche
 * « hors ligne » et l'heure des données. Pour une page complète, l'écran naît après la réponse :
 * le message attend dans sa file jusqu'à ce qu'il écoute (lib/connection.ts).
 */
async function tellServedFromCache(event) {
    const id = event.clientId || event.resultingClientId;
    if (!id) {
        return;
    }

    for (let attempt = 0; attempt < 20; attempt++) {
        const client = await self.clients.get(id);
        if (client) {
            client.postMessage({ type: 'served-from-cache' });

            return;
        }
        await new Promise((resolve) => setTimeout(resolve, 250));
    }
}

/**
 * Pages principales des responsables, téléchargées d'avance quand il y a du réseau (au plus tous les
 * quarts d'heure, cf. lib/offline.ts) : en page complète (lancement, rechargement, lien de notification)
 * et en réponse Inertia (navigation dans l'application).
 */
async function warmPages({ home, urls, version }) {
    if (!(await readScope()).enabled) {
        return;
    }

    // Pages complètes : le lancement, un rechargement ou un lien de notification sans réseau
    await Promise.allSettled(
        [...new Set([home, ...(urls ?? [])].filter(Boolean))].map((path) =>
            cachePage(path),
        ),
    );

    const cache = await caches.open(PAGES);
    const components = [];
    await Promise.allSettled(
        (urls ?? []).map(async (path) => {
            const url = new URL(path, self.location.origin);
            if (url.origin !== self.location.origin) {
                return;
            }
            const response = await fetch(url, {
                credentials: 'same-origin',
                headers: {
                    Accept: 'text/html, application/xhtml+xml',
                    'X-Inertia': 'true',
                    'X-Inertia-Version': version ?? '',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });
            if (
                response.ok &&
                !response.redirected &&
                response.headers.has('X-Inertia')
            ) {
                await cache.put(pageKey(url, true), response.clone());
                const page = await response.json().catch(() => null);
                if (typeof page?.component === 'string') {
                    components.push(page.component);
                }
            }
        }),
    );

    await cachePageAssets(components);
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

async function fromCacheThenRefresh(event, request) {
    const cache = await caches.open(ASSETS);
    const refresh = fetch(request).then((response) => {
        if (response.ok) {
            cache.put(request, response.clone());
        }

        return response;
    });
    const cached = await cache.match(request);

    if (cached) {
        event.waitUntil(refresh.catch(() => {}));

        return cached;
    }

    return refresh;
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

async function networkFirst(event, url, isInertia, isManager) {
    const { request } = event;
    const cache = await caches.open(PAGES);
    const key = pageKey(url, isInertia);
    // Pages des responsables : seulement si le compte connecté y a droit
    const keep = !isManager || (await readScope()).enabled;

    const network = fetch(request)
        .then(forgetIfSignedOut)
        .then((response) => {
            // Une redirection (session expirée vers la connexion) n'est pas la page demandée
            if (
                keep &&
                response.ok &&
                !response.redirected &&
                response.type === 'basic'
            ) {
                cache.put(key, response.clone());
            }

            return response;
        });

    const fromCache = (response) => {
        tellServedFromCache(event);

        return response;
    };

    try {
        const first = await Promise.race([
            network,
            new Promise((resolve) =>
                setTimeout(
                    resolve,
                    isManager ? MANAGER_TIMEOUT_MS : NETWORK_TIMEOUT_MS,
                    'timeout',
                ),
            ),
        ]);

        if (first !== 'timeout') {
            return first;
        }

        network.catch(() => {});

        const cached = await cache.match(key);

        return cached ? fromCache(cached) : await network;
    } catch (error) {
        const cached = await cache.match(key);

        if (cached) {
            return fromCache(cached);
        }

        if (request.mode === 'navigate') {
            // Page jamais ouverte avec du réseau (ex. rapport d'une prise de service faite hors ligne) :
            // l'accueil du compte gardé sur l'appareil (l'hôtesse y reprend la journée gardée sur le téléphone)
            const home = await keptHome();

            return home ? fromCache(home) : caches.match(OFFLINE_PAGE);
        }

        throw error;
    }
}

/**
 * Met en cache d'avance ce qu'il faut pour ouvrir l'espace hôtesse hors ligne, et retire
 * les fichiers des versions précédentes. La liste vient du manifeste de la compilation.
 */
/** Met en cache les fichiers de ces entrées du manifeste de compilation, et ceux qu'elles importent. */
async function cacheAssets(manifest, keys) {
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
    keys.forEach(collect);

    const cache = await caches.open(ASSETS);
    await Promise.allSettled(
        [...wanted].map(async (path) => {
            if (!(await cache.match(path))) {
                await cache.add(path);
            }
        }),
    );
}

/**
 * Code des écrans téléchargés d'avance (« reports/objectives »…) : sans lui, une page gardée
 * s'ouvrirait blanche hors ligne si la personne ne l'a jamais affichée.
 */
async function cachePageAssets(components) {
    if (components.length === 0) {
        return;
    }
    const response = await fetch('/build/manifest.json', { cache: 'no-cache' });
    if (!response.ok) {
        return;
    }
    const manifest = await response.json();
    const wanted = new Set(
        components.flatMap((name) =>
            ['tsx', 'jsx', 'ts', 'js'].map(
                (ext) => `resources/js/pages/${name}.${ext}`,
            ),
        ),
    );

    await cacheAssets(
        manifest,
        Object.keys(manifest).filter((key) => wanted.has(key)),
    );
}

async function syncAssets() {
    const response = await fetch('/build/manifest.json', { cache: 'reload' });

    if (!response.ok) {
        return;
    }

    const manifest = await response.json();

    await cacheAssets(
        manifest,
        Object.keys(manifest).filter(
            (key) =>
                manifest[key].isEntry ||
                key.includes('/pages/terrain/') ||
                key.includes('/pages/commercial/'),
        ),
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
