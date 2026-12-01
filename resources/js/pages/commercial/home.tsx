import { Head, usePage } from '@inertiajs/react';
import {
    Boxes,
    Camera,
    Check,
    Clock3,
    MapPin,
    Search,
    Star,
} from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { toast } from 'sonner';
import {
    InventoryForm,
    type CountProduct,
} from '@/components/commercial/inventory-form';
import { buttonClass } from '@/components/page/buttons';
import { TextInput } from '@/components/page/form-fields';
import { QuietEmpty } from '@/components/page/list-kit';
import { Page } from '@/components/page/page';
import { StatusBadge } from '@/components/page/status-badge';
import { MetricStrip } from '@/components/page/surface';
import { compressImage } from '@/lib/compress-image';
import {
    currentVisit,
    offlineTime,
    position,
    sendControl,
    type CurrentVisit,
} from '@/lib/control-offline';
import { newUuid } from '@/lib/outbox';
import { useSyncState } from '@/lib/sync';
import { cn } from '@/lib/utils';
import { home } from '@/routes/commercial';
import { checkout, inventory, sheet, store } from '@/routes/commercial/visits';

type Hostess = {
    id: number;
    name: string;
    checked_in: string | null;
    report_sent?: boolean;
};

type Site = {
    id: number;
    name: string;
    city: string | null;
    address: string | null;
    days_since: number | null;
    overdue: boolean;
    hostesses: Hostess[];
    products?: CountProduct[];
};

type Props = {
    sites: Site[];
    current: CurrentVisit | null;
    today_count: number;
};

const card = 'rounded-2xl border border-slate-200/80 bg-white shadow-xs';

const PRESENCES = [
    { value: 'present', label: 'Présente' },
    { value: 'late', label: 'En retard' },
    { value: 'absent', label: 'Absente' },
] as const;

function Choice<T extends string>({
    legend,
    options,
    value,
    onChange,
}: {
    legend: string;
    options: readonly { value: T; label: string }[];
    value: T | null;
    onChange: (value: T) => void;
}) {
    return (
        <fieldset>
            <legend className="mb-1.5 text-sm font-semibold text-ink">
                {legend}
            </legend>
            <div className="flex gap-2">
                {options.map((o) => (
                    <button
                        key={o.value}
                        type="button"
                        aria-pressed={value === o.value}
                        onClick={() => onChange(o.value)}
                        className={cn(
                            'min-h-11 flex-1 rounded-xl border px-2 text-sm font-semibold transition-colors',
                            value === o.value
                                ? 'border-motriks bg-motriks-soft text-motriks-deep'
                                : 'border-slate-200 bg-white text-slate-600',
                        )}
                    >
                        {o.label}
                    </button>
                ))}
            </div>
        </fieldset>
    );
}

const YES_NO = (yes: string, no: string) =>
    [
        { value: '1', label: yes },
        { value: '0', label: no },
    ] as const;

/** Fiche de contrôle d'une hôtesse. */
function Sheet({
    hostess,
    onCancel,
    onSave,
}: {
    hostess: Hostess;
    onCancel: () => void;
    onSave: (body: Record<string, unknown>, photo?: Blob) => Promise<void>;
}) {
    const [presence, setPresence] = useState<
        'present' | 'late' | 'absent' | null
    >(null);
    const [outfit, setOutfit] = useState<'0' | '1' | null>(null);
    const [shelf, setShelf] = useState<'0' | '1' | null>(null);
    const [rating, setRating] = useState(0);
    const [comment, setComment] = useState('');
    const [photo, setPhoto] = useState<File | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    const absent = presence === 'absent';

    const submit = async (e: FormEvent) => {
        e.preventDefault();
        const missing = !presence
            ? 'Indiquez si l’hôtesse est présente.'
            : absent
              ? null
              : outfit === null
                ? 'Indiquez si la tenue est correcte.'
                : shelf === null
                  ? 'Indiquez si le rayon est bien tenu.'
                  : rating === 0
                    ? 'Donnez une note sur 5.'
                    : !photo
                      ? 'Prenez une photo du rayon.'
                      : null;
        setError(missing);
        if (missing) return;

        setSaving(true);
        try {
            const blob = photo ? await compressImage(photo) : undefined;
            await onSave(
                {
                    uuid: newUuid(),
                    hostess_id: hostess.id,
                    presence,
                    ...(absent
                        ? {}
                        : { outfit_ok: outfit, shelf_ok: shelf, rating }),
                    ...(comment.trim() ? { comment: comment.trim() } : {}),
                },
                blob,
            );
        } catch {
            setError('La fiche n’a pas pu être gardée. Réessayez.');
        } finally {
            setSaving(false);
        }
    };

    return (
        <form onSubmit={submit} className={cn(card, 'flex flex-col gap-5 p-5')}>
            <div>
                <h2 className="text-lg font-semibold text-ink">
                    {hostess.name}
                </h2>
                <p className="text-sm text-slate-500">
                    {hostess.checked_in
                        ? `A pointé à ${hostess.checked_in}`
                        : 'N’a pas pointé aujourd’hui'}
                </p>
            </div>
            <Choice
                legend="Présence"
                options={PRESENCES}
                value={presence}
                onChange={setPresence}
            />
            {presence && !absent && (
                <>
                    <Choice
                        legend="Tenue"
                        options={YES_NO('Correcte', 'Non correcte')}
                        value={outfit}
                        onChange={setOutfit}
                    />
                    <Choice
                        legend="Rayon"
                        options={YES_NO('Bien tenu', 'Mal tenu')}
                        value={shelf}
                        onChange={setShelf}
                    />
                    <fieldset>
                        <legend className="mb-1.5 text-sm font-semibold text-ink">
                            Note
                        </legend>
                        <div className="flex gap-1">
                            {[1, 2, 3, 4, 5].map((n) => (
                                <button
                                    key={n}
                                    type="button"
                                    aria-label={`${n} sur 5`}
                                    aria-pressed={rating === n}
                                    onClick={() => setRating(n)}
                                    className="flex size-11 items-center justify-center rounded-xl"
                                >
                                    <Star
                                        className={cn(
                                            'size-7',
                                            n <= rating
                                                ? 'fill-amber-400 text-amber-400'
                                                : 'text-slate-300',
                                        )}
                                    />
                                </button>
                            ))}
                        </div>
                    </fieldset>
                </>
            )}
            {presence && (
                <>
                    <label
                        className={cn(
                            buttonClass('secondary', 'md'),
                            'h-11 cursor-pointer',
                        )}
                    >
                        <Camera />
                        {photo
                            ? 'Photo prise, la refaire'
                            : absent
                              ? 'Photo du rayon (facultatif)'
                              : 'Photo du rayon'}
                        <input
                            type="file"
                            accept="image/*"
                            capture="environment"
                            className="sr-only"
                            onChange={(e) =>
                                setPhoto(e.target.files?.[0] ?? null)
                            }
                        />
                    </label>
                    <div>
                        <label
                            htmlFor="comment"
                            className="mb-1.5 block text-sm font-semibold text-ink"
                        >
                            Commentaire
                        </label>
                        <textarea
                            id="comment"
                            rows={3}
                            maxLength={500}
                            value={comment}
                            onChange={(e) => setComment(e.target.value)}
                            placeholder="Pour le responsable. L’hôtesse ne le voit pas."
                            className="w-full rounded-xl border border-slate-200 p-3 text-sm focus-visible:ring-2 focus-visible:ring-motriks/40 focus-visible:outline-none"
                        />
                    </div>
                </>
            )}
            {error && (
                <p role="alert" className="text-sm text-red-600">
                    {error}
                </p>
            )}
            <div className="flex gap-3">
                <button
                    type="button"
                    onClick={onCancel}
                    className={cn(
                        buttonClass('secondary', 'md'),
                        'h-11 flex-1',
                    )}
                >
                    Annuler
                </button>
                <button
                    type="submit"
                    disabled={saving}
                    className={cn(buttonClass('primary', 'md'), 'h-11 flex-1')}
                >
                    {saving ? 'Enregistrement…' : 'Enregistrer'}
                </button>
            </div>
        </form>
    );
}

/** Tournée du commercial, et visite en cours. Une seule page : elle s'ouvre et fonctionne sans réseau. */
export default function CommercialHome({ sites, current, today_count }: Props) {
    const { auth } = usePage().props;
    const userId = auth.user!.id;
    const { pending } = useSyncState();
    const visit = currentVisit(current, pending);
    const site = visit ? sites.find((s) => s.id === visit.site_id) : undefined;
    const [starting, setStarting] = useState<number | null>(null);
    const [checking, setChecking] = useState<Hostess | null>(null);
    const [counting, setCounting] = useState(false);
    const [q, setQ] = useState('');
    const overdue = sites.filter((s) => s.overdue).length;
    const shown = sites.filter((s) =>
        `${s.name} ${s.city ?? ''}`
            .toLowerCase()
            .includes(q.trim().toLowerCase()),
    );
    const waiting = pending.filter(
        (op) => op.kind === 'control_checkin',
    ).length;

    const start = async (s: Site) => {
        setStarting(s.id);
        try {
            const uuid = newUuid();
            const time = offlineTime('checked_in_at');
            const at = await position();
            if (!at)
                toast.warning('Position introuvable', {
                    description:
                        'La visite démarre sans position : activez la localisation.',
                });
            await sendControl({
                userId,
                kind: 'control_checkin',
                visit: uuid,
                method: 'post',
                url: store().url,
                body: { uuid, site_id: s.id, ...at, ...time },
                siteName: s.name,
            });
        } catch {
            toast.error('La visite n’a pas pu démarrer. Réessayez.');
        } finally {
            setStarting(null);
        }
    };

    if (visit) {
        const products = site?.products ?? [];
        const inventoryWaiting = pending.some(
            (op) => op.kind === 'control_inventory' && op.visit === visit.uuid,
        );
        const done = new Map(visit.controls.map((c) => [c.hostess_id, c]));

        return (
            <>
                <Head title="Visite en cours" />
                <Page
                    title={site?.name ?? 'Visite en cours'}
                    description={`Visite commencée à ${visit.checked_in}`}
                >
                    <div className="mx-auto flex w-full max-w-xl flex-col gap-4">
                        {counting ? (
                            <InventoryForm
                                visit={visit.uuid}
                                products={products}
                                // Ventes du jour pas encore dans un rapport : à déduire du stock attendu
                                askSold={(site?.hostesses ?? []).some(
                                    (h) => !h.report_sent,
                                )}
                                onCancel={() => setCounting(false)}
                                onSave={async (body) => {
                                    await sendControl({
                                        userId,
                                        kind: 'control_inventory',
                                        visit: visit.uuid,
                                        method: 'post',
                                        url: inventory(visit.uuid).url,
                                        body: {
                                            ...body,
                                            ...offlineTime('counted_at'),
                                        },
                                        siteName: site?.name ?? '',
                                    });
                                    setCounting(false);
                                }}
                            />
                        ) : checking ? (
                            <Sheet
                                key={checking.id}
                                hostess={checking}
                                onCancel={() => setChecking(null)}
                                onSave={async (body, blob) => {
                                    await sendControl({
                                        userId,
                                        kind: 'control_sheet',
                                        visit: visit.uuid,
                                        method: 'post',
                                        url: sheet(visit.uuid).url,
                                        body,
                                        blob,
                                        siteName: site?.name ?? '',
                                    });
                                    setChecking(null);
                                }}
                            />
                        ) : (
                            <>
                                <ul
                                    className={cn(
                                        card,
                                        'divide-y divide-slate-100',
                                    )}
                                >
                                    {(site?.hostesses ?? []).map((h) => {
                                        const c = done.get(h.id);

                                        return (
                                            <li
                                                key={h.id}
                                                className="flex items-center gap-3 p-4"
                                            >
                                                <div className="min-w-0 flex-1">
                                                    <p className="truncate text-sm font-semibold text-ink">
                                                        {h.name}
                                                    </p>
                                                    <p className="text-xs text-slate-500">
                                                        {c
                                                            ? c.presence ===
                                                              'absent'
                                                                ? 'Contrôlée : absente'
                                                                : `Contrôlée : ${c.rating}/5`
                                                            : h.checked_in
                                                              ? `A pointé à ${h.checked_in}`
                                                              : 'N’a pas pointé'}
                                                    </p>
                                                </div>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setChecking(h)
                                                    }
                                                    className={buttonClass(
                                                        c
                                                            ? 'secondary'
                                                            : 'primary',
                                                        'sm',
                                                    )}
                                                >
                                                    {c && <Check />}
                                                    {c
                                                        ? 'Refaire'
                                                        : 'Contrôler'}
                                                </button>
                                            </li>
                                        );
                                    })}
                                    {(site?.hostesses ?? []).length === 0 && (
                                        <li className="p-5 text-sm text-slate-500">
                                            Aucune hôtesse affectée aujourd’hui.
                                        </li>
                                    )}
                                </ul>
                                {products.length > 0 && (
                                    <div
                                        className={cn(
                                            card,
                                            'flex items-center gap-3 p-4',
                                        )}
                                    >
                                        <div className="min-w-0 flex-1">
                                            <p className="text-sm font-semibold text-ink">
                                                Inventaire
                                            </p>
                                            <p className="text-xs text-slate-500">
                                                {inventoryWaiting
                                                    ? 'Compté, en attente d’envoi'
                                                    : visit.inventory
                                                      ? `${visit.inventory.products} produit${visit.inventory.products > 1 ? 's' : ''} compté${visit.inventory.products > 1 ? 's' : ''}, ${visit.inventory.gaps} écart${visit.inventory.gaps > 1 ? 's' : ''}`
                                                      : `${products.length} produit${products.length > 1 ? 's' : ''} à compter`}
                                            </p>
                                        </div>
                                        <button
                                            type="button"
                                            onClick={() => setCounting(true)}
                                            className={buttonClass(
                                                visit.inventory ||
                                                    inventoryWaiting
                                                    ? 'secondary'
                                                    : 'primary',
                                                'sm',
                                            )}
                                        >
                                            {visit.inventory ||
                                            inventoryWaiting ? (
                                                <Check />
                                            ) : (
                                                <Boxes />
                                            )}
                                            {visit.inventory || inventoryWaiting
                                                ? 'Recompter'
                                                : 'Compter'}
                                        </button>
                                    </div>
                                )}
                                <button
                                    type="button"
                                    onClick={() =>
                                        void sendControl({
                                            userId,
                                            kind: 'control_checkout',
                                            visit: visit.uuid,
                                            method: 'patch',
                                            url: checkout(visit.uuid).url,
                                            body: offlineTime('checked_out_at'),
                                            siteName: site?.name ?? '',
                                        })
                                    }
                                    className={cn(
                                        buttonClass('primary', 'md'),
                                        'h-12 w-full',
                                    )}
                                >
                                    Terminer la visite
                                </button>
                            </>
                        )}
                    </div>
                </Page>
            </>
        );
    }

    return (
        <>
            <Head title="Ma tournée" />
            <Page
                title="Ma tournée"
                description="Les magasins à voir en premier sont en haut."
            >
                <div className="flex flex-col gap-5">
                    <MetricStrip
                        items={[
                            { label: 'Magasins', value: String(sites.length) },
                            {
                                label: 'Visites aujourd’hui',
                                value: String(today_count + waiting),
                            },
                            { label: 'À revoir', value: String(overdue) },
                        ]}
                    />
                    <TextInput
                        icon={Search}
                        value={q}
                        onChange={(e) => setQ(e.target.value)}
                        placeholder="Rechercher un magasin"
                        aria-label="Rechercher un magasin"
                    />
                    {shown.length === 0 ? (
                        <div className={card}>
                            <QuietEmpty icon={MapPin} title="Aucun magasin">
                                {sites.length === 0
                                    ? 'Votre responsable doit vous affecter des points de vente.'
                                    : 'Modifiez la recherche.'}
                            </QuietEmpty>
                        </div>
                    ) : (
                        <ul className="grid gap-3 md:grid-cols-2">
                            {shown.map((s) => (
                                <li
                                    key={s.id}
                                    className={cn(
                                        card,
                                        'flex flex-col gap-3 p-4',
                                    )}
                                >
                                    <div className="flex items-start justify-between gap-3">
                                        <div className="min-w-0">
                                            <p className="text-sm font-semibold text-ink">
                                                {s.name}
                                            </p>
                                            <p className="text-xs text-slate-500">
                                                {[
                                                    s.city,
                                                    `${s.hostesses.length} hôtesse${s.hostesses.length > 1 ? 's' : ''}`,
                                                ]
                                                    .filter(Boolean)
                                                    .join(' · ')}
                                            </p>
                                        </div>
                                        <StatusBadge
                                            tone={
                                                s.overdue
                                                    ? 'warning'
                                                    : 'neutral'
                                            }
                                        >
                                            {s.days_since === null
                                                ? 'Jamais vu'
                                                : s.days_since === 0
                                                  ? 'Vu aujourd’hui'
                                                  : `Il y a ${s.days_since} j`}
                                        </StatusBadge>
                                    </div>
                                    <button
                                        type="button"
                                        disabled={starting !== null}
                                        onClick={() => void start(s)}
                                        className={cn(
                                            buttonClass('primary', 'md'),
                                            'h-11 w-full',
                                        )}
                                    >
                                        {starting === s.id ? (
                                            <>
                                                <Clock3 />
                                                Recherche de la position…
                                            </>
                                        ) : (
                                            <>
                                                <MapPin />
                                                Démarrer la visite
                                            </>
                                        )}
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            </Page>
        </>
    );
}

CommercialHome.layout = {
    breadcrumbs: [{ title: 'Ma tournée', href: home().url }],
};
