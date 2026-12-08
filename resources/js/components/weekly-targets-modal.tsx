import { router } from '@inertiajs/react';
import {
    CalendarRange,
    Coffee,
    Eraser,
    Repeat,
    Target,
    Users,
} from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { toast } from 'sonner';
import { ActionButton } from '@/components/page/buttons';
import { Segmented } from '@/components/page/list-kit';
import { Modal } from '@/components/page/modal';
import { toastFormError } from '@/lib/form-toast';
import { cn } from '@/lib/utils';
import {
    show as weeklyShow,
    store as weeklyStore,
} from '@/routes/weekly-targets';
import { initials } from '@/lib/initials';
import { formatAmount } from '@/lib/format';

type Week = 'current' | 'next';

type Row = {
    user_id: number;
    name: string;
    sites: string[];
    target: number | null;
    actual: number;
    /** Semaine depuis laquelle l'objectif est reconduit (null s'il a été fixé pour cette semaine). */
    since: string | null;
    last_target: number | null;
    last_actual: number;
    /** Jours de repos, 1 = lundi … 7 = dimanche. */
    rest_days: number[];
};

type Payload = {
    week: Week;
    week_start: string;
    week_end: string;
    days_elapsed: number;
    currency: string;
    hostesses: Row[];
};

// Espaces ordinaires : le montant est aussi la valeur des champs de saisie, que l'on modifie au clavier
const fmt = (n: number) => formatAmount(n).replace(/\u00a0/g, ' ');
const unit = (c: string) => (c === 'XAF' || c === 'XOF' ? 'FCFA' : c);

const DAYS = [
    { n: 1, short: 'L', long: 'lundi' },
    { n: 2, short: 'M', long: 'mardi' },
    { n: 3, short: 'M', long: 'mercredi' },
    { n: 4, short: 'J', long: 'jeudi' },
    { n: 5, short: 'V', long: 'vendredi' },
    { n: 6, short: 'S', long: 'samedi' },
    { n: 7, short: 'D', long: 'dimanche' },
];

const sameDays = (a: number[], b: number[]) =>
    a.length === b.length && a.every((d) => b.includes(d));

/** Sept pastilles L M M J V S D : les jours allumés sont des jours de repos. */
function RestDayPicker({
    value,
    onToggle,
    label,
    mixed = [],
}: {
    value: number[];
    onToggle: (day: number) => void;
    label: string;
    /** Jours de repos d'une partie seulement des hôtesses (choix groupé). */
    mixed?: number[];
}) {
    return (
        <div role="group" aria-label={label} className="flex gap-1">
            {DAYS.map((d) => {
                const on = value.includes(d.n);
                const some = !on && mixed.includes(d.n);
                return (
                    <button
                        key={d.n}
                        type="button"
                        aria-pressed={on}
                        title={`Repos le ${d.long}`}
                        onClick={() => onToggle(d.n)}
                        className={cn(
                            'flex size-8 items-center justify-center rounded-md text-[11px] font-semibold transition-colors sm:size-6 sm:text-[10px]',
                            on
                                ? 'bg-sky-600 text-white'
                                : some
                                  ? 'bg-sky-50 text-sky-700 ring-1 ring-sky-200 ring-inset'
                                  : 'text-slate-400 ring-1 ring-slate-200 ring-inset hover:bg-slate-50 hover:text-slate-600',
                        )}
                    >
                        {d.short}
                    </button>
                );
            })}
        </div>
    );
}

function dayMonth(iso: string, withMonth = true) {
    return new Date(`${iso}T00:00:00`).toLocaleDateString(
        'fr-FR',
        withMonth ? { day: 'numeric', month: 'long' } : { day: 'numeric' },
    );
}

/** Saisie des objectifs de la semaine, facultatifs. À monter uniquement quand il est ouvert. */
export function WeeklyTargetsModal({
    onClose,
    initialWeek = 'current',
}: {
    onClose: () => void;
    initialWeek?: Week;
}) {
    const [week, setWeek] = useState<Week>(initialWeek);
    const [data, setData] = useState<Payload | null>(null);
    const [failed, setFailed] = useState(false);
    const [amounts, setAmounts] = useState<Record<number, string>>({});
    const [rest, setRest] = useState<Record<number, number[]>>({});
    const [bulk, setBulk] = useState('');
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        let alive = true;
        setData(null);
        setFailed(false);
        fetch(`${weeklyShow().url}?week=${week}`, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        })
            .then((r) =>
                r.ok
                    ? (r.json() as Promise<Payload>)
                    : Promise.reject(r.status),
            )
            .then((json) => {
                if (!alive) return;
                setData(json);
                setAmounts(
                    Object.fromEntries(
                        json.hostesses.map((h) => [
                            h.user_id,
                            h.target ? String(h.target) : '',
                        ]),
                    ),
                );
                setRest(
                    Object.fromEntries(
                        json.hostesses.map((h) => [h.user_id, h.rest_days]),
                    ),
                );
            })
            .catch(() => alive && setFailed(true));
        return () => {
            alive = false;
        };
    }, [week]);

    const close = useCallback(() => {
        if (!saving) onClose();
    }, [saving, onClose]);

    const rows = data?.hostesses ?? [];
    const filled = rows.filter((h) => Number(amounts[h.user_id]) > 0).length;
    const total = rows.reduce(
        (s, h) => s + (Number(amounts[h.user_id]) || 0),
        0,
    );
    const restOf = useCallback(
        (h: Row) => rest[h.user_id] ?? h.rest_days,
        [rest],
    );
    const restDirty = useMemo(
        () => rows.filter((h) => !sameDays(restOf(h), h.rest_days)),
        [rows, restOf],
    );
    const targetsDirty = useMemo(
        () =>
            rows.some(
                (h) => (Number(amounts[h.user_id]) || 0) !== (h.target ?? 0),
            ),
        [rows, amounts],
    );
    const dirty = targetsDirty || restDirty.length > 0;

    const toggleRest = (id: number, day: number) =>
        setRest((r) => {
            const days = r[id] ?? [];
            return {
                ...r,
                [id]: days.includes(day)
                    ? days.filter((d) => d !== day)
                    : [...days, day].sort(),
            };
        });
    // Choix groupé : un jour allumé chez toutes s'éteint partout, sinon il s'allume partout
    const restForAll = DAYS.filter((d) =>
        rows.every((h) => restOf(h).includes(d.n)),
    ).map((d) => d.n);
    const restForSome = DAYS.filter((d) =>
        rows.some((h) => restOf(h).includes(d.n)),
    ).map((d) => d.n);
    const toggleRestForAll = (day: number) => {
        const off = restForAll.includes(day);
        setRest(
            Object.fromEntries(
                rows.map((h) => {
                    const days = restOf(h).filter((d) => d !== day);
                    return [h.user_id, off ? days : [...days, day].sort()];
                }),
            ),
        );
    };
    const cur = unit(data?.currency ?? 'XAF');

    const set = (id: number, v: string) =>
        setAmounts((a) => ({ ...a, [id]: v.replace(/[^\d]/g, '') }));

    const applyToAll = () =>
        Number(bulk) > 0 &&
        setAmounts(Object.fromEntries(rows.map((h) => [h.user_id, bulk])));
    const clearAll = () =>
        setAmounts(Object.fromEntries(rows.map((h) => [h.user_id, ''])));

    const save = () => {
        if (!data) return;
        router.post(
            weeklyStore().url,
            {
                week_start: data.week_start,
                targets: rows.map((h) => ({
                    user_id: h.user_id,
                    amount: Number(amounts[h.user_id]) || null,
                    // Jours de repos envoyés seulement s'ils changent
                    ...(restDirty.includes(h) ? { rest_days: restOf(h) } : {}),
                })),
            },
            {
                preserveScroll: true,
                onStart: () => setSaving(true),
                onSuccess: () => {
                    if (!targetsDirty) {
                        toast.success('Jours de repos enregistrés', {
                            description:
                                'Un jour de repos travaillé en début de semaine compte pour la semaine qui s’achève.',
                        });
                    } else {
                        toast.success('Objectifs enregistrés', {
                            description: filled
                                ? 'Ils restent en place les semaines suivantes. Les hôtesses concernées par un changement sont prévenues.'
                                : 'Plus aucun objectif à partir de cette semaine.',
                        });
                    }
                    onClose();
                },
                onError: toastFormError,
                onFinish: () => setSaving(false),
            },
        );
    };

    const period = data
        ? `Du lundi ${dayMonth(data.week_start, false)} au dimanche ${dayMonth(data.week_end)}`
        : 'Chargement…';

    return (
        <Modal
            onClose={close}
            title="Objectifs de la semaine"
            description={`${period} · facultatif`}
            size="lg"
            icon={<Target />}
        >
            <div className="flex min-h-0 flex-1 flex-col">
                <div className="flex flex-col gap-3 border-b border-slate-100 px-6 pb-4 sm:flex-row sm:items-center sm:justify-between">
                    <Segmented
                        label="Semaine"
                        value={week}
                        onChange={(w) => !saving && setWeek(w)}
                        options={[
                            { value: 'current', label: 'Cette semaine' },
                            { value: 'next', label: 'Semaine prochaine' },
                        ]}
                    />
                    {rows.length > 0 && (
                        <div className="flex items-center gap-1.5">
                            <div className="relative flex-1 sm:flex-none">
                                <input
                                    value={bulk ? fmt(Number(bulk)) : ''}
                                    onChange={(e) =>
                                        setBulk(
                                            e.target.value.replace(
                                                /[^\d]/g,
                                                '',
                                            ),
                                        )
                                    }
                                    onKeyDown={(e) =>
                                        e.key === 'Enter' &&
                                        (e.preventDefault(), applyToAll())
                                    }
                                    inputMode="numeric"
                                    placeholder="Même montant"
                                    aria-label="Montant à appliquer à toutes les hôtesses"
                                    className="h-11 w-full rounded-lg border border-slate-200 bg-white pr-2 pl-2.5 text-base text-ink tabular-nums outline-none placeholder:text-slate-400 focus:border-motriks focus:ring-4 focus:ring-motriks/10 sm:h-8 sm:w-32 sm:text-xs"
                                />
                            </div>
                            <ActionButton
                                variant="secondary"
                                size="sm"
                                icon={<Users />}
                                disabled={!(Number(bulk) > 0)}
                                onClick={applyToAll}
                            >
                                À toutes
                            </ActionButton>
                        </div>
                    )}
                </div>

                <div className="flex-1 overflow-y-auto">
                    {failed ? (
                        <p className="px-6 py-12 text-center text-sm text-slate-500">
                            Impossible de charger les hôtesses. Vérifiez la
                            connexion et réessayez.
                        </p>
                    ) : !data ? (
                        <ul aria-busy className="divide-y divide-slate-100">
                            {[0, 1, 2].map((i) => (
                                <li
                                    key={i}
                                    className="flex items-center gap-3 px-6 py-4"
                                >
                                    <span className="size-9 animate-pulse rounded-full bg-slate-100" />
                                    <span className="h-3 flex-1 animate-pulse rounded bg-slate-100" />
                                    <span className="h-9 w-36 animate-pulse rounded-xl bg-slate-100" />
                                </li>
                            ))}
                        </ul>
                    ) : rows.length === 0 ? (
                        <div className="flex flex-col items-center px-6 py-12 text-center">
                            <span className="flex size-12 items-center justify-center rounded-2xl bg-slate-100 text-slate-500">
                                <Users className="size-5" />
                            </span>
                            <p className="mt-4 text-sm font-semibold text-ink">
                                Aucune hôtesse affectée
                            </p>
                            <p className="mt-1 max-w-xs text-xs text-slate-500">
                                Affectez des hôtesses à vos points de vente pour
                                pouvoir leur fixer un objectif.
                            </p>
                        </div>
                    ) : (
                        <>
                            <div className="flex items-start gap-2.5 border-b border-slate-100 bg-slate-50/60 px-6 py-3">
                                <Repeat className="mt-0.5 size-3.5 shrink-0 text-motriks" />
                                <p className="min-w-0 flex-1 text-xs leading-relaxed text-slate-500">
                                    <span className="font-semibold text-slate-700">
                                        Fixés une fois, les objectifs restent en
                                        place chaque semaine.
                                    </span>{' '}
                                    Changez un montant, ou videz-le pour le
                                    retirer, à partir de{' '}
                                    {data.week === 'next'
                                        ? 'la semaine prochaine'
                                        : 'cette semaine'}
                                    .
                                </p>
                                {filled > 0 && (
                                    <button
                                        type="button"
                                        onClick={clearAll}
                                        className="-my-1 inline-flex shrink-0 items-center gap-1.5 rounded-md px-1.5 py-1 text-xs font-medium text-slate-500 transition-colors hover:bg-slate-100 hover:text-ink"
                                    >
                                        <Eraser className="size-3.5" />
                                        Tout retirer
                                    </button>
                                )}
                            </div>
                            <div className="flex flex-col gap-2 border-b border-slate-100 bg-sky-50/40 px-6 py-3 sm:flex-row sm:items-center sm:justify-between">
                                <p className="flex min-w-0 items-start gap-2.5 text-xs leading-relaxed text-slate-500">
                                    <Coffee className="mt-0.5 size-3.5 shrink-0 text-sky-600" />
                                    <span>
                                        <span className="font-semibold text-slate-700">
                                            Jours de repos.
                                        </span>{' '}
                                        Une hôtesse qui travaille un jour de
                                        repos en début de semaine (le lundi…)
                                        rattrape la semaine qui s’achève : ses
                                        ventes y comptent.
                                    </span>
                                </p>
                                {rows.length > 1 && (
                                    <div className="flex shrink-0 items-center gap-2">
                                        <span className="text-[11px] font-medium text-slate-500">
                                            Pour toutes
                                        </span>
                                        <RestDayPicker
                                            label="Jours de repos de toutes les hôtesses"
                                            value={restForAll}
                                            mixed={restForSome}
                                            onToggle={toggleRestForAll}
                                        />
                                    </div>
                                )}
                            </div>
                            <ul className="divide-y divide-slate-100">
                                {rows.map((h) => {
                                    const value = amounts[h.user_id] ?? '';
                                    const amount = Number(value) || 0;
                                    const pct =
                                        data.week === 'current' && amount > 0
                                            ? Math.min(
                                                  100,
                                                  (h.actual / amount) * 100,
                                              )
                                            : 0;
                                    const reached =
                                        amount > 0 && h.actual >= amount;

                                    return (
                                        <li
                                            key={h.user_id}
                                            className="grid grid-cols-[auto_minmax(0,1fr)] items-center gap-x-3 gap-y-2.5 px-6 py-3.5 sm:grid-cols-[auto_minmax(0,1fr)_176px]"
                                        >
                                            <span
                                                className={cn(
                                                    'flex size-9 items-center justify-center rounded-full text-[11px] font-bold',
                                                    amount > 0
                                                        ? 'bg-motriks-soft text-motriks-deep'
                                                        : 'bg-slate-100 text-slate-500',
                                                )}
                                            >
                                                {initials(h.name)}
                                            </span>

                                            <div className="min-w-0">
                                                <p className="flex min-w-0 items-center gap-2">
                                                    <span className="truncate text-sm font-semibold text-ink">
                                                        {h.name}
                                                    </span>
                                                    {h.since &&
                                                        h.target === amount &&
                                                        amount > 0 && (
                                                            <span
                                                                className="inline-flex shrink-0 items-center gap-1 rounded-md bg-motriks-soft px-1.5 py-0.5 text-[10px] font-semibold text-motriks-deep"
                                                                title={`Objectif fixé à partir de la semaine du ${dayMonth(h.since)}`}
                                                            >
                                                                <Repeat className="size-3" />
                                                                depuis le{' '}
                                                                {dayMonth(
                                                                    h.since,
                                                                )}
                                                            </span>
                                                        )}
                                                    {h.target !== null &&
                                                        amount !== h.target && (
                                                            <span className="shrink-0 rounded-md bg-amber-50 px-1.5 py-0.5 text-[10px] font-semibold text-amber-700">
                                                                {amount > 0
                                                                    ? 'modifié'
                                                                    : 'retiré'}
                                                            </span>
                                                        )}
                                                </p>
                                                <p className="truncate text-[11px] text-slate-500">
                                                    {h.sites.length
                                                        ? h.sites.join(', ')
                                                        : 'Sans point de vente'}
                                                    {' · '}sem. dernière{' '}
                                                    {fmt(h.last_actual)} {cur}
                                                    {h.last_target
                                                        ? ` / ${fmt(h.last_target)}`
                                                        : ''}
                                                </p>
                                                {data.week === 'current' &&
                                                    amount > 0 && (
                                                        <div className="mt-1.5 flex items-center gap-2">
                                                            <div className="h-1 flex-1 overflow-hidden rounded-full bg-slate-100">
                                                                <div
                                                                    className={cn(
                                                                        'h-full rounded-full',
                                                                        reached
                                                                            ? 'bg-motriks'
                                                                            : 'bg-motriks/70',
                                                                    )}
                                                                    style={{
                                                                        width: `${Math.max(pct, 2)}%`,
                                                                    }}
                                                                />
                                                            </div>
                                                            <span
                                                                className={cn(
                                                                    'shrink-0 text-[10px] font-semibold tabular-nums',
                                                                    reached
                                                                        ? 'text-motriks-deep'
                                                                        : 'text-slate-500',
                                                                )}
                                                            >
                                                                {fmt(h.actual)}{' '}
                                                                vendus
                                                            </span>
                                                        </div>
                                                    )}
                                                <div className="mt-2 flex items-center gap-2">
                                                    <span className="inline-flex items-center gap-1 text-[10px] font-semibold tracking-wide text-slate-500 uppercase">
                                                        <Coffee className="size-3.5 sm:size-3" />
                                                        {/* Sur téléphone, l'icône seule : les 7 jours tiennent sur la ligne */}
                                                        <span className="max-sm:sr-only">
                                                            Repos
                                                        </span>
                                                    </span>
                                                    <RestDayPicker
                                                        label={`Jours de repos de ${h.name}`}
                                                        value={restOf(h)}
                                                        onToggle={(d) =>
                                                            toggleRest(
                                                                h.user_id,
                                                                d,
                                                            )
                                                        }
                                                    />
                                                    {restDirty.includes(h) && (
                                                        <span className="rounded-md bg-amber-50 px-1.5 py-0.5 text-[10px] font-semibold text-amber-700">
                                                            modifié
                                                        </span>
                                                    )}
                                                </div>
                                            </div>

                                            <div className="relative col-span-2 sm:col-span-1">
                                                <input
                                                    value={
                                                        value ? fmt(amount) : ''
                                                    }
                                                    onChange={(e) =>
                                                        set(
                                                            h.user_id,
                                                            e.target.value,
                                                        )
                                                    }
                                                    inputMode="numeric"
                                                    placeholder="Aucun objectif"
                                                    aria-label={`Objectif de ${h.name}`}
                                                    className={cn(
                                                        'h-10 w-full rounded-xl border bg-white pr-14 pl-3.5 text-right text-sm font-semibold text-ink tabular-nums transition-[border-color,box-shadow] outline-none placeholder:font-normal placeholder:text-slate-300 focus:border-motriks focus:ring-4 focus:ring-motriks/10',
                                                        amount > 0
                                                            ? 'border-motriks/30'
                                                            : 'border-slate-200',
                                                    )}
                                                />
                                                <span className="pointer-events-none absolute top-1/2 right-3.5 -translate-y-1/2 text-[11px] font-medium text-slate-500">
                                                    {cur}
                                                </span>
                                            </div>
                                        </li>
                                    );
                                })}
                            </ul>
                        </>
                    )}
                </div>

                <footer className="flex flex-col gap-3 border-t border-slate-100 bg-white px-6 py-4 sm:flex-row sm:items-center sm:justify-between">
                    <p className="flex items-center gap-2 text-xs text-slate-500">
                        <CalendarRange className="size-3.5 shrink-0 text-slate-400" />
                        {rows.length ? (
                            <span>
                                <span className="font-semibold text-ink tabular-nums">
                                    {filled}
                                </span>{' '}
                                objectif{filled > 1 ? 's' : ''} sur{' '}
                                {rows.length} hôtesse
                                {rows.length > 1 ? 's' : ''}
                                {total > 0 && (
                                    <>
                                        {' · '}total{' '}
                                        <span className="font-semibold text-ink tabular-nums">
                                            {fmt(total)} {cur}
                                        </span>
                                    </>
                                )}
                            </span>
                        ) : (
                            'Laissez vide pour ne pas fixer d’objectif.'
                        )}
                    </p>
                    <div className="flex justify-end gap-3 max-sm:[&>button]:flex-1">
                        <ActionButton
                            variant="secondary"
                            onClick={close}
                            disabled={saving}
                        >
                            {dirty ? 'Annuler' : 'Fermer'}
                        </ActionButton>
                        <ActionButton
                            icon={<Target />}
                            loading={saving}
                            disabled={!data || !rows.length || !dirty}
                            onClick={save}
                        >
                            Enregistrer
                        </ActionButton>
                    </div>
                </footer>
            </div>
        </Modal>
    );
}
