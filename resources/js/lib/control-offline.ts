import { router } from '@inertiajs/react';
import { toast } from 'sonner';
import {
    enqueue,
    outboxAvailable,
    type OutboxKind,
    type OutboxOperation,
} from '@/lib/outbox';

/**
 * Actions du commercial. Elles passent toutes par la file du téléphone (lib/outbox.ts), avec ou sans
 * réseau : un seul chemin, envoyé tout de suite s'il y a du réseau, plus tard sinon.
 */
type ControlKind = Extract<
    OutboxKind,
    | 'control_checkin'
    | 'control_sheet'
    | 'control_inventory'
    | 'control_checkout'
>;

export async function sendControl(op: {
    userId: number;
    kind: ControlKind;
    visit: string;
    method: 'post' | 'patch';
    url: string;
    body: Record<string, unknown>;
    blob?: Blob;
    siteName: string;
}): Promise<void> {
    if (outboxAvailable()) {
        await enqueue(op);

        return;
    }

    // Navigation privée sans stockage : envoi direct
    router[op.method](
        op.url,
        { ...op.body, ...(op.blob ? { photo: op.blob } : {}) } as never,
        {
            preserveScroll: true,
            forceFormData: Boolean(op.blob),
            // Le succès est annoncé par le message du serveur ; un refus n'aurait sinon aucun retour
            onError: (errors) =>
                toast.error('Action refusée', {
                    description:
                        Object.values(errors)[0] ??
                        'Vérifiez la saisie et réessayez.',
                }),
        },
    );
}

/** Sans réseau, l'heure du téléphone accompagne l'action. */
export const offlineTime = (field: string): Record<string, string> =>
    navigator.onLine ? {} : { [field]: new Date().toISOString() };

export type CurrentVisit = {
    uuid: string;
    site_id: number;
    checked_in: string;
    controls: { hostess_id: number; presence: string; rating: number | null }[];
    inventory?: { products: number; gaps: number } | null;
};

/** Visite en cours : celle du serveur, complétée par ce qui attend encore sur le téléphone. */
export function currentVisit(
    server: CurrentVisit | null,
    pending: OutboxOperation[],
): CurrentVisit | null {
    const left = new Set(
        pending
            .filter((op) => op.kind === 'control_checkout')
            .map((op) => op.visit),
    );
    const started = pending.filter(
        (op) => op.kind === 'control_checkin' && !left.has(op.visit),
    );
    const latest = started[started.length - 1];
    const base = latest
        ? {
              uuid: latest.visit,
              site_id: Number(latest.body.site_id),
              checked_in: new Date(latest.createdAt).toLocaleTimeString(
                  'fr-FR',
                  { hour: '2-digit', minute: '2-digit' },
              ),
              controls: [],
          }
        : server && !left.has(server.uuid)
          ? server
          : null;

    if (!base) return null;

    const controls = new Map<number, CurrentVisit['controls'][number]>(
        base.controls.map((c) => [c.hostess_id, c]),
    );
    pending
        .filter((op) => op.kind === 'control_sheet' && op.visit === base.uuid)
        .forEach((op) =>
            controls.set(Number(op.body.hostess_id), {
                hostess_id: Number(op.body.hostess_id),
                presence: String(op.body.presence),
                rating: op.body.rating ? Number(op.body.rating) : null,
            }),
        );

    return { ...base, controls: [...controls.values()] };
}

/** Position du téléphone ; null si elle est refusée ou trop longue à venir. */
export function position(): Promise<{
    latitude: number;
    longitude: number;
    accuracy: number;
} | null> {
    return new Promise((resolve) => {
        if (!('geolocation' in navigator)) return resolve(null);
        navigator.geolocation.getCurrentPosition(
            ({ coords }) =>
                resolve({
                    latitude: coords.latitude,
                    longitude: coords.longitude,
                    accuracy: coords.accuracy,
                }),
            () => resolve(null),
            { enableHighAccuracy: true, timeout: 12_000, maximumAge: 30_000 },
        );
    });
}
