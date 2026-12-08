import { router } from '@inertiajs/react';
import { toast } from 'sonner';
import { connection } from '@/lib/connection';
import type { OfflineAccess } from '@/types/global';

const USER_KEY = 'motriks:utilisateur';
/** Dernier téléchargement d'avance des pages principales (« id:horodatage »). */
const WARM_KEY = 'motriks:prechargement';
/** Pages principales des responsables : téléchargées de nouveau au plus tous les quarts d'heure. */
const WARM_EVERY_MS = 15 * 60 * 1000;

// Les actions faites sans réseau attendent dans lib/outbox.ts et partent avec lib/sync.ts

/**
 * Active le Service Worker et efface les pages gardées dès que le compte change :
 * sur un téléphone partagé, l'hôtesse suivante ne doit pas voir les données de la précédente.
 */
export function setupOffline() {
    if (
        typeof window === 'undefined' ||
        !('serviceWorker' in navigator) ||
        !import.meta.env.PROD
    ) {
        return;
    }

    // Message au service worker, sans attendre : il le recevra dès qu'il sera prêt
    const post = (message: { type: string; [key: string]: unknown }) => {
        void navigator.serviceWorker.ready.then((sw) =>
            sw.active?.postMessage(message),
        );
    };

    window.addEventListener('load', () => {
        navigator.serviceWorker
            .register('/sw.js')
            .then(() => post({ type: 'sync-assets' }))
            .catch(() => {
                // sans Service Worker, l'application fonctionne simplement en ligne
            });
    });

    /*
     * Mise à jour en arrière-plan : une application installée reste souvent ouverte des jours sans être
     * rechargée. À chaque retour au premier plan (au plus une fois par heure), on vérifie s'il existe une
     * nouvelle version du Service Worker (installée et activée d'elle-même, cf. skipWaiting dans sw.js).
     * Rien n'est affiché : l'écran passe sur la nouvelle version au prochain changement de page (version
     * Inertia), et c'est ce rechargement qui met à jour le cache hors-ligne. Le cache n'est pas resynchronisé
     * ici : les pages gardées hors-ligne pointent encore vers les fichiers de l'ancienne version.
     */
    let lastCheck = Date.now();
    document.addEventListener('visibilitychange', () => {
        if (
            document.visibilityState !== 'visible' ||
            !navigator.onLine ||
            Date.now() - lastCheck < 60 * 60 * 1000
        ) {
            return;
        }
        lastCheck = Date.now();

        navigator.serviceWorker
            .getRegistration()
            .then((registration) => registration?.update())
            .catch(() => {
                // réseau coupé entre-temps : nouvel essai au prochain retour
            });
    });

    // Réglage hors ligne déjà transmis au Service Worker (« oui:/dashboard »), pour ne pas le répéter
    let sentScope = '';
    // Rôle du compte : hôtesse et commercial travaillent sans réseau (file d'attente), les autres consultent
    let worksOffline = false;

    /*
     * Gérant, superviseur, comptable : sans réseau, la consultation seule. Un envoi (enregistrer, valider,
     * supprimer…) est arrêté avant de partir, avec un message clair, au lieu d'une erreur réseau.
     */
    router.on('before', (event) => {
        if (
            worksOffline ||
            event.detail.visit.method === 'get' ||
            connection().status !== 'offline'
        ) {
            return;
        }
        toast.info('Vous êtes hors ligne', {
            id: 'hors-ligne-action',
            description:
                'Vous pouvez consulter vos pages. Cette action sera possible au retour du réseau.',
        });

        return false;
    });

    router.on('navigate', (event) => {
        const page = event.detail.page;
        const props = page.props as {
            auth?: { user?: { id: number; role?: string } | null };
            offline?: OfflineAccess;
        };
        const userId = String(props.auth?.user?.id ?? '');
        const role = props.auth?.user?.role;
        worksOffline = role === 'field_agent' || role === 'commercial';
        const { pathname, search } = new URL(
            event.detail.page.url,
            window.location.origin,
        );

        try {
            if (window.localStorage.getItem(USER_KEY) !== userId) {
                window.localStorage.setItem(USER_KEY, userId);
                post({ type: 'clear-pages' });
            }
        } catch {
            post({ type: 'clear-pages' });
        }

        // Ce que le Service Worker peut garder pour ce compte (rien sans compte ni pour le super administrateur)
        const offline = props.offline;
        if (offline) {
            const next = `${offline.enabled ? 'oui' : 'non'}:${offline.home ?? ''}`;
            if (next !== sentScope) {
                sentScope = next;
                post({
                    type: 'offline-scope',
                    enabled: offline.enabled,
                    home: offline.home,
                });
            }
        }

        if (
            navigator.onLine &&
            /^\/(terrain|commercial)(\/|$)/.test(pathname)
        ) {
            post({ type: 'cache-page', url: `${pathname}${search}` });
        }

        // Responsables : pages principales prêtes pour la prochaine coupure
        if (
            offline?.enabled &&
            offline.warm.length > 0 &&
            navigator.onLine &&
            connection().status === 'online'
        ) {
            warm(userId, offline, page.version ?? null, post);
        }
    });
}

/** Télécharge d'avance les pages principales du responsable, au plus tous les quarts d'heure. */
function warm(
    userId: string,
    offline: OfflineAccess,
    version: string | null,
    post: (message: { type: string; [key: string]: unknown }) => void,
): void {
    try {
        const [lastUser, lastAt] = (
            window.localStorage.getItem(WARM_KEY) ?? ''
        ).split(':');
        if (
            lastUser === userId &&
            Date.now() - Number(lastAt) < WARM_EVERY_MS
        ) {
            return;
        }
        window.localStorage.setItem(WARM_KEY, `${userId}:${Date.now()}`);
    } catch {
        // stockage indisponible (navigation privée) : on télécharge quand même
    }

    post({
        type: 'warm-pages',
        home: offline.home,
        urls: offline.warm,
        version,
    });
}
