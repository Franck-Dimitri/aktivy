import type { Auth } from '@/types/auth';

/** Ce que l'appareil peut garder pour une consultation sans réseau. */
export type OfflineAccess = {
    enabled: boolean;
    /** Écran d'accueil du rôle, ouvert au lancement sans réseau. */
    home: string | null;
    /** Pages principales téléchargées d'avance (responsables). */
    warm: string[];
    /** Heure de la page sur le serveur, en millisecondes. */
    saved_at: number;
};

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            sidebarOpen: boolean;
            /** Mode hors ligne de l'application installée (App\Support\OfflineAccess). */
            offline?: OfflineAccess;
            [key: string]: unknown;
        };
    }
}
