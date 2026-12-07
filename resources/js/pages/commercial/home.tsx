import { Head, usePage } from '@inertiajs/react';
import {
    Boxes,
    Camera,
    Check,
    CheckCircle2,
    ClipboardCheck,
    Clock3,
    Flag,
    ImageIcon,
    MapPin,
    Maximize2,
    MessageSquare,
    Minimize2,
    RotateCcw,
    Search,
    Star,
    Store,
    UserCheck,
    UserX,
    Users,
    X,
    type LucideIcon,
} from 'lucide-react';
import {
    useEffect,
    useMemo,
    useState,
    type FormEvent,
    type ReactNode,
} from 'react';
import { toast } from 'sonner';
import {
    InventoryForm,
    type CountProduct,
} from '@/components/commercial/inventory-form';
import { buttonClass } from '@/components/page/buttons';
import { LiveDot } from '@/components/page/dashboard-widgets';
import { EmptyState } from '@/components/page/empty-state';
import { Modal } from '@/components/page/modal';
import { ModalFooter } from '@/components/sites/show/ui';
import { TextInput } from '@/components/page/form-fields';
import { Page, Panel } from '@/components/page/page';
import { StatusBadge, type StatusTone } from '@/components/page/status-badge';
import { MetricStrip, SurfaceCard } from '@/components/page/surface';
import { compressImage } from '@/lib/compress-image';
import {
    currentVisit,
    offlineTime,
    position,
    sendControl,
    type CurrentVisit,
} from '@/lib/control-offline';
import { initials } from '@/lib/initials';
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

type Presence = 'present' | 'late' | 'absent';

type Control = CurrentVisit['controls'][number];

const PRESENCES: readonly {
    value: Presence;
    label: string;
    icon: LucideIcon;
}[] = [
    { value: 'present', label: 'Présente', icon: UserCheck },
    { value: 'late', label: 'En retard', icon: Clock3 },
    { value: 'absent', label: 'Absente', icon: UserX },
];

const YES_NO = (yes: string, no: string) =>
    [
        { value: '1', label: yes, icon: Check },
        { value: '0', label: no, icon: X },
    ] as const;

const plural = (n: number, word: string) => `${n} ${word}${n > 1 ? 's' : ''}`;

/**
 * Sans réseau, l'action attend sur le téléphone : on le dit, sinon le commercial croit qu'elle est
 * perdue. Avec réseau, le toast vient de la synchronisation une fois l'action reçue (OfflineSync).
 */
function keptOffline(what: string) {
    if (navigator.onLine) return;

    toast.info(`${what} gardée sur le téléphone`, {
        description: 'Elle partira toute seule au retour du réseau.',
    });
}

/* ───────────────────────── Petits éléments ───────────────────────── */

/** Adresse du magasin, sans répéter la ville quand l'adresse la contient déjà. */
function siteAddress(site: Pick<Site, 'address' | 'city'>): string {
    const { address, city } = site;
    if (address && city && address.toLowerCase().includes(city.toLowerCase()))
        return address;

    return [address, city].filter(Boolean).join(' · ');
}

/** « · depuis 12 min », recalculé chaque minute à partir de l'heure d'arrivée « HH:MM » du jour. */
function Elapsed({ since }: { since: string }) {
    const [now, setNow] = useState(() => new Date());
    useEffect(() => {
        const id = window.setInterval(() => setNow(new Date()), 30_000);

        return () => window.clearInterval(id);
    }, []);

    const [h, m] = since.split(':').map(Number);
    const minutes = now.getHours() * 60 + now.getMinutes() - (h * 60 + m);
    if (Number.isNaN(minutes) || minutes < 0) return null;

    const label =
        minutes < 60
            ? `${minutes} min`
            : `${Math.floor(minutes / 60)} h ${String(minutes % 60).padStart(2, '0')}`;

    return <span>· depuis {label}</span>;
}

/** Pastille aux initiales, avec un point vert si l'hôtesse a pointé. */
function Avatar({
    name,
    live,
    size = 'md',
    className,
}: {
    name: string;
    live?: boolean;
    size?: 'xs' | 'sm' | 'md' | 'lg';
    className?: string;
}) {
    return (
        <span
            className={cn(
                'relative flex shrink-0 items-center justify-center rounded-full bg-green-50 font-bold text-motriks-deep ring-1 ring-green-600/10 ring-inset',
                size === 'xs' && 'size-6 text-[9px]',
                size === 'sm' && 'size-7 text-[10px]',
                size === 'md' && 'size-10 text-xs',
                size === 'lg' && 'size-12 text-sm',
                className,
            )}
        >
            {initials(name)}
            {live && (
                <span className="absolute -right-0.5 -bottom-0.5 size-2.5 rounded-full bg-green-500 ring-2 ring-white" />
            )}
        </span>
    );
}

/** Résultat d'une fiche déjà remplie. */
function ControlBadge({ control }: { control: Control }) {
    if (control.presence === 'absent') {
        return <StatusBadge tone="danger">Absente</StatusBadge>;
    }

    const tone: StatusTone =
        (control.rating ?? 0) <= 2
            ? 'danger'
            : control.presence === 'late'
              ? 'warning'
              : 'success';

    return (
        <StatusBadge tone={tone}>
            {control.presence === 'late' ? 'En retard · ' : ''}
            {control.rating} / 5
        </StatusBadge>
    );
}

/** Dernier passage sur le magasin. */
function lastSeen(site: Site): { tone: StatusTone; label: string } {
    if (site.days_since === null)
        return { tone: 'warning', label: 'Jamais vu' };
    if (site.days_since === 0)
        return { tone: 'success', label: 'Vu aujourd’hui' };

    return {
        tone: site.overdue ? 'warning' : 'neutral',
        label: `Vu il y a ${plural(site.days_since, 'jour')}`,
    };
}

/** Choix en boutons (présence, tenue, rayon). */
function Choice<T extends string>({
    legend,
    options,
    value,
    onChange,
}: {
    legend: string;
    options: readonly { value: T; label: string; icon: LucideIcon }[];
    value: T | null;
    onChange: (value: T) => void;
}) {
    return (
        <fieldset>
            <legend className="mb-2 text-sm font-semibold text-ink">
                {legend}
            </legend>
            <div className="grid auto-cols-fr grid-flow-col gap-2">
                {options.map((o) => {
                    const active = value === o.value;
                    const Icon = o.icon;

                    return (
                        <button
                            key={o.value}
                            type="button"
                            aria-pressed={active}
                            onClick={() => onChange(o.value)}
                            className={cn(
                                'flex min-h-12 items-center justify-center gap-2 rounded-xl border px-2 text-sm font-semibold transition-all focus-visible:ring-2 focus-visible:ring-motriks focus-visible:outline-none',
                                active
                                    ? 'border-motriks bg-motriks-soft text-motriks-deep shadow-sm shadow-green-900/5'
                                    : 'border-slate-200 bg-white text-slate-600 hover:border-slate-300 hover:bg-slate-50',
                            )}
                        >
                            <Icon className="size-4 shrink-0" />
                            {o.label}
                        </button>
                    );
                })}
            </div>
        </fieldset>
    );
}

/* ───────────────────────── Fiche de contrôle ───────────────────────── */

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
    const [presence, setPresence] = useState<Presence | null>(null);
    const [outfit, setOutfit] = useState<'0' | '1' | null>(null);
    const [shelf, setShelf] = useState<'0' | '1' | null>(null);
    const [rating, setRating] = useState(0);
    const [comment, setComment] = useState('');
    const [photo, setPhoto] = useState<File | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    const absent = presence === 'absent';

    // Aperçu de la photo prise, libéré quand elle change
    const preview = useMemo(
        () => (photo ? URL.createObjectURL(photo) : null),
        [photo],
    );
    useEffect(
        () => () => {
            if (preview) URL.revokeObjectURL(preview);
        },
        [preview],
    );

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
        <Modal
            // Pas de fermeture pendant l'enregistrement : la fiche serait perdue en route
            onClose={() => !saving && onCancel()}
            title={hostess.name}
            description={`Fiche de contrôle · ${
                hostess.checked_in
                    ? `a pointé à ${hostess.checked_in}`
                    : 'n’a pas pointé aujourd’hui'
            }`}
            icon={<ClipboardCheck />}
        >
            <form onSubmit={submit} className="flex min-h-0 flex-1 flex-col">
                <div className="flex flex-1 flex-col gap-6 overflow-y-auto px-6 py-5">
                    <Choice
                        legend="Présence"
                        options={PRESENCES}
                        value={presence}
                        onChange={setPresence}
                    />

                    {presence && !absent && (
                        <>
                            <div className="grid gap-6 sm:grid-cols-2">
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
                            </div>

                            <fieldset>
                                <legend className="mb-2 text-sm font-semibold text-ink">
                                    Note
                                </legend>
                                <div className="flex items-center gap-3 rounded-xl bg-slate-50 px-3 py-2 ring-1 ring-slate-100">
                                    <div className="flex gap-0.5">
                                        {[1, 2, 3, 4, 5].map((n) => (
                                            <button
                                                key={n}
                                                type="button"
                                                aria-label={`${n} sur 5`}
                                                aria-pressed={rating === n}
                                                onClick={() => setRating(n)}
                                                className="flex size-11 items-center justify-center rounded-xl transition-transform hover:scale-110 focus-visible:ring-2 focus-visible:ring-motriks focus-visible:outline-none motion-reduce:hover:scale-100"
                                            >
                                                <Star
                                                    className={cn(
                                                        'size-7 transition-colors',
                                                        n <= rating
                                                            ? 'fill-amber-400 text-amber-400'
                                                            : 'text-slate-300',
                                                    )}
                                                />
                                            </button>
                                        ))}
                                    </div>
                                    <span className="ml-auto text-sm font-semibold text-slate-600 tabular-nums">
                                        {rating > 0 ? `${rating} / 5` : '— / 5'}
                                    </span>
                                </div>
                            </fieldset>
                        </>
                    )}

                    {presence && (
                        <>
                            <div>
                                <p className="mb-2 text-sm font-semibold text-ink">
                                    Photo du rayon
                                    {absent && (
                                        <span className="ml-1 font-normal text-slate-500">
                                            (facultatif)
                                        </span>
                                    )}
                                </p>
                                <label
                                    className={cn(
                                        'group flex cursor-pointer items-center gap-4 rounded-xl border border-dashed p-3 transition-colors focus-within:ring-2 focus-within:ring-motriks',
                                        photo
                                            ? 'border-motriks/40 bg-motriks-soft/40'
                                            : 'border-slate-300 bg-slate-50/60 hover:border-slate-400 hover:bg-slate-50',
                                    )}
                                >
                                    {preview ? (
                                        <img
                                            src={preview}
                                            alt="Aperçu du rayon"
                                            className="size-16 shrink-0 rounded-lg object-cover ring-1 ring-slate-200"
                                        />
                                    ) : (
                                        <span className="flex size-16 shrink-0 items-center justify-center rounded-lg bg-white text-slate-400 ring-1 ring-slate-200">
                                            <ImageIcon className="size-6" />
                                        </span>
                                    )}
                                    <span className="min-w-0 flex-1">
                                        <span className="flex items-center gap-1.5 text-sm font-semibold text-ink">
                                            <Camera className="size-4 text-motriks-deep" />
                                            {photo
                                                ? 'Photo prise'
                                                : 'Prendre la photo'}
                                        </span>
                                        <span className="mt-0.5 block text-xs text-slate-500">
                                            {photo
                                                ? 'Touchez pour la refaire.'
                                                : 'Le rayon tenu par l’hôtesse.'}
                                        </span>
                                    </span>
                                    <input
                                        type="file"
                                        accept="image/*"
                                        capture="environment"
                                        className="sr-only"
                                        onChange={(e) =>
                                            setPhoto(
                                                e.target.files?.[0] ?? null,
                                            )
                                        }
                                    />
                                </label>
                            </div>

                            <div>
                                <label
                                    htmlFor="comment"
                                    className="mb-2 flex items-center gap-1.5 text-sm font-semibold text-ink"
                                >
                                    <MessageSquare className="size-4 text-slate-400" />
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
                                <p className="mt-1 text-right text-xs text-slate-400 tabular-nums">
                                    {comment.length} / 500
                                </p>
                            </div>
                        </>
                    )}

                    {error && (
                        <p
                            role="alert"
                            className="rounded-xl bg-red-50 px-3 py-2.5 text-sm font-medium text-red-700 ring-1 ring-red-600/15"
                        >
                            {error}
                        </p>
                    )}
                </div>

                <ModalFooter
                    onCancel={onCancel}
                    saving={saving}
                    submitLabel="Enregistrer la fiche"
                    savingLabel="Enregistrement…"
                />
            </form>
        </Modal>
    );
}

/** Fin de visite alors que des hôtesses n'ont pas de fiche : on le confirme avant de partir. */
function FinishConfirm({
    missing,
    saving,
    onCancel,
    onConfirm,
}: {
    missing: Hostess[];
    saving: boolean;
    onCancel: () => void;
    onConfirm: () => void;
}) {
    return (
        <Modal
            onClose={() => !saving && onCancel()}
            title="Terminer la visite ?"
            description={`${plural(missing.length, 'hôtesse')} n’${missing.length > 1 ? 'ont' : 'a'} pas encore de fiche.`}
            icon={<Flag />}
        >
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    onConfirm();
                }}
                className="flex min-h-0 flex-1 flex-col"
            >
                <div className="flex-1 overflow-y-auto px-6 py-5">
                    <ul className="divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200">
                        {missing.map((h) => (
                            <li
                                key={h.id}
                                className="flex items-center gap-3 px-4 py-3"
                            >
                                <Avatar
                                    name={h.name}
                                    live={h.checked_in !== null}
                                    size="sm"
                                />
                                <span className="truncate text-sm font-medium text-ink">
                                    {h.name}
                                </span>
                            </li>
                        ))}
                    </ul>
                    <p className="mt-4 text-sm text-slate-500">
                        Une fois la visite terminée, ces fiches ne pourront plus
                        être remplies pour ce passage.
                    </p>
                </div>
                <ModalFooter
                    onCancel={onCancel}
                    saving={saving}
                    submitLabel="Terminer quand même"
                    savingLabel="Envoi…"
                />
            </form>
        </Modal>
    );
}

/* ───────────────────────── Carte d'un magasin ───────────────────────── */

function SiteCard({
    site,
    starting,
    disabled,
    onStart,
}: {
    site: Site;
    starting: boolean;
    disabled: boolean;
    onStart: () => void;
}) {
    const seen = lastSeen(site);
    const present = site.hostesses.filter((h) => h.checked_in).length;

    return (
        <SurfaceCard
            interactive
            className="h-full"
            contentClassName="flex h-full flex-col"
        >
            <div className="flex items-start gap-2.5 p-4 pb-3">
                <div
                    className={cn(
                        'flex size-9 shrink-0 items-center justify-center rounded-xl ring-1 ring-inset',
                        site.overdue
                            ? 'bg-amber-50 text-amber-700 ring-amber-600/15'
                            : 'bg-green-50 text-motriks-deep ring-green-600/10',
                    )}
                >
                    <Store className="size-4" />
                </div>
                <div className="min-w-0 flex-1">
                    <p className="truncate text-sm font-semibold text-ink">
                        {site.name}
                    </p>
                    <p className="mt-0.5 flex items-center gap-1 truncate text-xs text-slate-500">
                        <MapPin className="size-3 shrink-0 text-slate-400" />
                        <span className="truncate">
                            {siteAddress(site) || 'Adresse non renseignée'}
                        </span>
                    </p>
                    {/* Sous l'adresse : sur une carte étroite, à droite il écraserait le nom */}
                    <span className="mt-1.5 inline-flex whitespace-nowrap">
                        <StatusBadge tone={seen.tone}>{seen.label}</StatusBadge>
                    </span>
                </div>
            </div>

            <div className="mx-4 flex h-10 items-center gap-2.5 rounded-lg bg-slate-50/80 px-2.5 ring-1 ring-slate-100">
                {site.hostesses.length === 0 ? (
                    <p className="flex min-w-0 items-center gap-1.5 text-xs text-slate-500">
                        <Users className="size-3.5 shrink-0" />
                        <span className="truncate">
                            Aucune hôtesse affectée
                        </span>
                    </p>
                ) : (
                    <>
                        <div className="flex shrink-0 -space-x-2">
                            {site.hostesses.slice(0, 3).map((h) => (
                                <Avatar
                                    key={h.id}
                                    name={h.name}
                                    live={h.checked_in !== null}
                                    size="sm"
                                    className="ring-2 ring-white"
                                />
                            ))}
                            {site.hostesses.length > 3 && (
                                <span className="flex size-7 items-center justify-center rounded-full bg-slate-200 text-[10px] font-bold text-slate-600 ring-2 ring-white">
                                    +{site.hostesses.length - 3}
                                </span>
                            )}
                        </div>
                        <p className="min-w-0 truncate text-xs text-slate-600">
                            <span className="font-semibold text-ink tabular-nums">
                                {present} / {site.hostesses.length}
                            </span>{' '}
                            en poste
                        </p>
                    </>
                )}
            </div>

            <div className="mt-auto p-4 pt-3">
                <button
                    type="button"
                    disabled={disabled}
                    onClick={onStart}
                    className={cn(buttonClass('primary', 'sm'), 'h-9 w-full')}
                >
                    {starting ? (
                        <>
                            <Clock3 className="animate-pulse motion-reduce:animate-none" />
                            Recherche de la position…
                        </>
                    ) : (
                        <>
                            <MapPin />
                            Démarrer la visite
                        </>
                    )}
                </button>
            </div>
        </SurfaceCard>
    );
}

/* ─────────────────────────── Page ─────────────────────────── */

type Filter = 'all' | 'overdue' | 'ok';

const FILTERS: { value: Filter; label: string }[] = [
    { value: 'all', label: 'Tous' },
    { value: 'overdue', label: 'À revoir' },
    { value: 'ok', label: 'À jour' },
];

/** Tournée du commercial, et visite en cours. Une seule page : elle s'ouvre et fonctionne sans réseau. */
export default function CommercialHome({ sites, current, today_count }: Props) {
    const { auth } = usePage().props;
    const userId = auth.user!.id;
    const { pending } = useSyncState();
    const visit = currentVisit(current, pending);
    const site = visit ? sites.find((s) => s.id === visit.site_id) : undefined;
    const [starting, setStarting] = useState<number | null>(null);
    const [finishing, setFinishing] = useState(false);
    const [confirming, setConfirming] = useState(false);
    const [visitOpen, setVisitOpen] = useState(true);
    // Une nouvelle visite (démarrée ici ou retrouvée) s'ouvre toujours en grand
    const visitUuid = visit?.uuid;
    useEffect(() => {
        if (visitUuid) setVisitOpen(true);
    }, [visitUuid]);
    const [checking, setChecking] = useState<Hostess | null>(null);
    const [counting, setCounting] = useState(false);
    const [q, setQ] = useState('');
    const [filter, setFilter] = useState<Filter>('all');
    const overdue = sites.filter((s) => s.overdue).length;
    const present = sites.reduce(
        (n, s) => n + s.hostesses.filter((h) => h.checked_in).length,
        0,
    );
    const hostesses = sites.reduce((n, s) => n + s.hostesses.length, 0);
    const shown = sites.filter(
        (s) =>
            (filter === 'all' ||
                (filter === 'overdue' ? s.overdue : !s.overdue)) &&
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
            keptOffline('Visite');
        } catch {
            toast.error('La visite n’a pas pu démarrer. Réessayez.');
        } finally {
            setStarting(null);
        }
    };

    const finish = async (uuid: string) => {
        setFinishing(true);
        try {
            await sendControl({
                userId,
                kind: 'control_checkout',
                visit: uuid,
                method: 'patch',
                url: checkout(uuid).url,
                body: offlineTime('checked_out_at'),
                siteName: site?.name ?? '',
            });
            keptOffline('Fin de visite');
        } catch {
            toast.error('La visite n’a pas pu être terminée. Réessayez.');
        } finally {
            setFinishing(false);
        }
    };

    /* ── Visite en cours : modal flottant par-dessus la tournée ── */
    let visitLayer: ReactNode = null;
    if (visit) {
        const done = new Map(visit.controls.map((c) => [c.hostess_id, c]));
        const team = site?.hostesses ?? [];
        const checked = team.filter((h) => done.has(h.id)).length;
        const progress = team.length > 0 ? (checked / team.length) * 100 : 0;
        const missing = team.filter((h) => !done.has(h.id));
        const products = site?.products ?? [];
        const inventoryWaiting = pending.some(
            (op) => op.kind === 'control_inventory' && op.visit === visit.uuid,
        );
        const counted = Boolean(visit.inventory) || inventoryWaiting;
        const finishButton = (className?: string) => (
            <button
                type="button"
                disabled={finishing}
                onClick={() =>
                    missing.length > 0
                        ? setConfirming(true)
                        : void finish(visit.uuid)
                }
                className={cn(buttonClass('primary', 'md'), className)}
            >
                <Flag />
                {finishing ? 'Envoi…' : 'Terminer la visite'}
            </button>
        );

        visitLayer = (
            <>
                {/* La fiche et la confirmation prennent la place du modal de visite, qui revient ensuite */}
                {checking && (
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
                            keptOffline('Fiche');
                            setChecking(null);
                        }}
                    />
                )}
                {counting && (
                    <InventoryForm
                        visit={visit.uuid}
                        siteName={site?.name ?? ''}
                        products={products}
                        // Ventes du jour pas encore dans un rapport : à déduire du stock attendu
                        askSold={team.some((h) => !h.report_sent)}
                        onCancel={() => setCounting(false)}
                        onSave={async (body) => {
                            await sendControl({
                                userId,
                                kind: 'control_inventory',
                                visit: visit.uuid,
                                method: 'post',
                                url: inventory(visit.uuid).url,
                                body: { ...body, ...offlineTime('counted_at') },
                                siteName: site?.name ?? '',
                            });
                            keptOffline('Inventaire');
                            setCounting(false);
                        }}
                    />
                )}
                {confirming && (
                    <FinishConfirm
                        missing={missing}
                        saving={finishing}
                        onCancel={() => setConfirming(false)}
                        onConfirm={() =>
                            void finish(visit.uuid).then(() =>
                                setConfirming(false),
                            )
                        }
                    />
                )}

                {visitOpen && !checking && !counting && !confirming && (
                    <Modal
                        // Fermer ne termine rien : la visite se réduit en bandeau au-dessus de la tournée
                        onClose={() => setVisitOpen(false)}
                        title={site?.name ?? 'Visite en cours'}
                        description={(site && siteAddress(site)) || undefined}
                        icon={<Store />}
                        size="lg"
                    >
                        <div className="flex min-h-0 flex-1 flex-col">
                            <div className="flex-1 overflow-y-auto">
                                {/* État : en direct, heure d'arrivée, durée */}
                                <div className="flex flex-wrap items-center gap-x-3 gap-y-2 px-6 pt-2 pb-5">
                                    <span className="inline-flex items-center gap-2 rounded-full bg-green-50 px-3 py-1 text-xs font-semibold text-motriks-deep ring-1 ring-green-600/15 ring-inset">
                                        <LiveDot />
                                        Visite en cours
                                    </span>
                                    <span className="flex flex-wrap items-center gap-x-1.5 text-xs text-slate-500 tabular-nums">
                                        <Clock3 className="size-3.5 text-slate-400" />
                                        Arrivée à {visit.checked_in}
                                        <Elapsed since={visit.checked_in} />
                                    </span>
                                </div>

                                {/* Progression : seulement s'il y a des fiches à remplir */}
                                {team.length > 0 && (
                                    <div className="px-6 pb-5">
                                        <div className="mb-2 flex items-baseline justify-between text-xs">
                                            <span className="font-medium text-slate-500">
                                                Fiches remplies
                                            </span>
                                            <span className="font-semibold text-ink tabular-nums">
                                                {checked} sur {team.length}
                                            </span>
                                        </div>
                                        <div
                                            className="h-1.5 overflow-hidden rounded-full bg-slate-100"
                                            role="progressbar"
                                            aria-valuenow={Math.round(progress)}
                                            aria-valuemin={0}
                                            aria-valuemax={100}
                                            aria-label="Hôtesses contrôlées"
                                        >
                                            <div
                                                className="h-full rounded-full bg-motriks transition-[width] duration-500 motion-reduce:transition-none"
                                                style={{
                                                    width: `${progress}%`,
                                                }}
                                            />
                                        </div>
                                    </div>
                                )}

                                <div className="border-t border-slate-100">
                                    <p className="px-6 pt-4 pb-1 text-[11px] font-semibold tracking-wider text-slate-400 uppercase">
                                        Hôtesses
                                        {team.length > 0 && ` · ${team.length}`}
                                    </p>
                                    {team.length === 0 ? (
                                        <p className="mx-6 my-3 flex items-center gap-2.5 rounded-xl bg-slate-50 px-4 py-3 text-sm text-slate-500">
                                            <Users className="size-4 shrink-0 text-slate-400" />
                                            Aucune hôtesse affectée aujourd’hui.
                                            Vous pouvez terminer la visite.
                                        </p>
                                    ) : (
                                        <ul className="divide-y divide-slate-100">
                                            {team.map((h) => {
                                                const c = done.get(h.id);

                                                return (
                                                    <li
                                                        key={h.id}
                                                        className="flex items-center gap-3 px-6 py-3.5"
                                                    >
                                                        <Avatar
                                                            name={h.name}
                                                            live={
                                                                h.checked_in !==
                                                                null
                                                            }
                                                        />
                                                        <div className="min-w-0 flex-1">
                                                            <p className="truncate text-sm font-semibold text-ink">
                                                                {h.name}
                                                            </p>
                                                            <p className="mt-0.5 text-xs text-slate-500">
                                                                {h.checked_in
                                                                    ? `A pointé à ${h.checked_in}`
                                                                    : 'N’a pas pointé'}
                                                            </p>
                                                            {/* Téléphone : le résultat sous le nom, pour laisser la place au bouton */}
                                                            {c && (
                                                                <div className="mt-1.5 sm:hidden">
                                                                    <ControlBadge
                                                                        control={
                                                                            c
                                                                        }
                                                                    />
                                                                </div>
                                                            )}
                                                        </div>
                                                        {c && (
                                                            <span className="hidden shrink-0 sm:inline-flex">
                                                                <ControlBadge
                                                                    control={c}
                                                                />
                                                            </span>
                                                        )}
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                setChecking(h)
                                                            }
                                                            className={cn(
                                                                buttonClass(
                                                                    c
                                                                        ? 'secondary'
                                                                        : 'primary',
                                                                    'sm',
                                                                ),
                                                                'shrink-0',
                                                            )}
                                                        >
                                                            {c ? (
                                                                <RotateCcw />
                                                            ) : (
                                                                <CheckCircle2 />
                                                            )}
                                                            {c
                                                                ? 'Refaire'
                                                                : 'Contrôler'}
                                                        </button>
                                                    </li>
                                                );
                                            })}
                                        </ul>
                                    )}
                                </div>

                                {products.length > 0 && (
                                    <div className="flex items-center gap-3 border-t border-slate-100 px-6 py-4">
                                        <span className="flex size-10 shrink-0 items-center justify-center rounded-full bg-slate-100 text-slate-500">
                                            <Boxes className="size-5" />
                                        </span>
                                        <div className="min-w-0 flex-1">
                                            <p className="text-sm font-semibold text-ink">
                                                Inventaire
                                            </p>
                                            <p className="mt-0.5 text-xs text-slate-500">
                                                {inventoryWaiting
                                                    ? 'Compté, en attente d’envoi'
                                                    : visit.inventory
                                                      ? `${plural(visit.inventory.products, 'produit')} compté${visit.inventory.products > 1 ? 's' : ''}, ${plural(visit.inventory.gaps, 'écart')}`
                                                      : `${plural(products.length, 'produit')} à compter`}
                                            </p>
                                        </div>
                                        <button
                                            type="button"
                                            onClick={() => setCounting(true)}
                                            className={cn(
                                                buttonClass(
                                                    counted
                                                        ? 'secondary'
                                                        : 'primary',
                                                    'sm',
                                                ),
                                                'shrink-0',
                                            )}
                                        >
                                            {counted ? (
                                                <RotateCcw />
                                            ) : (
                                                <Boxes />
                                            )}
                                            {counted ? 'Recompter' : 'Compter'}
                                        </button>
                                    </div>
                                )}
                            </div>

                            {/* Pied : rappel des fiches manquantes, réduire ou terminer */}
                            <footer className="flex flex-col gap-3 border-t border-slate-100 bg-slate-50/60 px-6 py-4 sm:flex-row sm:items-center sm:justify-between">
                                <p className="text-xs text-slate-500">
                                    {checked < team.length
                                        ? `${plural(team.length - checked, 'hôtesse')} sans fiche pour cette visite.`
                                        : team.length > 0
                                          ? 'Toutes les fiches sont remplies.'
                                          : 'Terminez la visite en quittant le magasin.'}
                                </p>
                                <div className="flex gap-2">
                                    <button
                                        type="button"
                                        onClick={() => setVisitOpen(false)}
                                        className={cn(
                                            buttonClass('secondary', 'md'),
                                            'h-10 flex-1 sm:flex-none',
                                        )}
                                    >
                                        <Minimize2 />
                                        Réduire
                                    </button>
                                    {finishButton('h-10 flex-1 sm:flex-none')}
                                </div>
                            </footer>
                        </div>
                    </Modal>
                )}
            </>
        );
    }

    /* ── Tournée ── */
    return (
        <>
            <Head title="Ma tournée" />
            <Page
                title="Ma tournée"
                description="Vos magasins, les plus urgents en premier. Démarrez une visite sur place."
            >
                {visitLayer}
                <div className="flex flex-col gap-6">
                    {/* Visite réduite : toujours à portée, en haut de la tournée */}
                    {visit && !visitOpen && (
                        <SurfaceCard contentClassName="flex flex-wrap items-center gap-3 p-4">
                            <span className="relative flex size-10 shrink-0 items-center justify-center rounded-xl bg-green-50 text-motriks-deep ring-1 ring-green-600/10 ring-inset">
                                <Store className="size-4" />
                                <LiveDot className="absolute -top-0.5 -right-0.5" />
                            </span>
                            <div className="min-w-0 flex-1">
                                <p className="truncate text-sm font-semibold text-ink">
                                    Visite en cours · {site?.name}
                                </p>
                                <p className="flex flex-wrap gap-x-1.5 text-xs text-slate-500 tabular-nums">
                                    Arrivée à {visit.checked_in}
                                    <Elapsed since={visit.checked_in} />
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={() => setVisitOpen(true)}
                                className={cn(
                                    buttonClass('primary', 'sm'),
                                    'h-9 w-full sm:w-auto',
                                )}
                            >
                                <Maximize2 />
                                Reprendre la visite
                            </button>
                        </SurfaceCard>
                    )}
                    <MetricStrip
                        items={[
                            {
                                label: 'Magasins',
                                value: sites.length,
                                sub: 'dans mon portefeuille',
                            },
                            {
                                label: 'Visites aujourd’hui',
                                value: today_count + waiting,
                                sub:
                                    waiting > 0
                                        ? `dont ${waiting} en attente de réseau`
                                        : undefined,
                            },
                            {
                                label: 'À revoir',
                                value: overdue,
                                sub: 'jamais vus ou plus de 7 jours',
                            },
                            {
                                label: 'Hôtesses en poste',
                                value: `${present} / ${hostesses}`,
                                sub: 'ont pointé aujourd’hui',
                                live: present > 0,
                            },
                        ]}
                    />

                    <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
                        <div className="w-full sm:w-64 sm:shrink-0 lg:w-72">
                            <TextInput
                                icon={Search}
                                value={q}
                                onChange={(e) => setQ(e.target.value)}
                                placeholder="Rechercher un magasin ou une ville"
                                aria-label="Rechercher un magasin"
                            />
                        </div>
                        <div
                            role="group"
                            aria-label="Filtrer les magasins"
                            className="flex w-full rounded-xl bg-slate-100 p-1 sm:max-w-md"
                        >
                            {FILTERS.map((f) => {
                                const count =
                                    f.value === 'all'
                                        ? sites.length
                                        : f.value === 'overdue'
                                          ? overdue
                                          : sites.length - overdue;

                                return (
                                    <button
                                        key={f.value}
                                        type="button"
                                        onClick={() => setFilter(f.value)}
                                        aria-pressed={filter === f.value}
                                        className={cn(
                                            'flex h-9 flex-1 items-center justify-center gap-2 rounded-lg px-4 text-sm font-semibold whitespace-nowrap transition-all focus-visible:ring-2 focus-visible:ring-motriks focus-visible:outline-none',
                                            filter === f.value
                                                ? 'bg-white text-ink shadow-sm'
                                                : 'text-slate-500 hover:text-slate-800',
                                        )}
                                    >
                                        {f.label}
                                        <span className="text-slate-400 tabular-nums">
                                            {count}
                                        </span>
                                    </button>
                                );
                            })}
                        </div>
                    </div>

                    {shown.length === 0 ? (
                        <Panel>
                            <EmptyState
                                icon={MapPin}
                                title="Aucun magasin"
                                description={
                                    sites.length === 0
                                        ? 'Votre responsable doit vous affecter des points de vente.'
                                        : 'Aucun magasin ne correspond : modifiez la recherche ou le filtre.'
                                }
                            />
                        </Panel>
                    ) : (
                        <ul className="grid grid-cols-[repeat(auto-fill,minmax(14.5rem,1fr))] gap-3">
                            {shown.map((s) => (
                                <li key={s.id} className="h-full">
                                    <SiteCard
                                        site={s}
                                        starting={starting === s.id}
                                        // Une visite à la fois : la terminer avant d'en démarrer une autre
                                        disabled={
                                            starting !== null || visit !== null
                                        }
                                        onStart={() => void start(s)}
                                    />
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
