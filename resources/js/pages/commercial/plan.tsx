import { Head, useForm } from '@inertiajs/react';
import { CalendarCheck, Check, History, Send, Store } from 'lucide-react';
import { buttonClass } from '@/components/page/buttons';
import { EmptyState } from '@/components/page/empty-state';
import { Page, Panel } from '@/components/page/page';
import { StatusBadge } from '@/components/page/status-badge';
import { SurfaceCard } from '@/components/page/surface';
import { cn } from '@/lib/utils';
import { plan as planRoute } from '@/routes/commercial';
import { store } from '@/routes/commercial/plan';

type DayKey = 'mon' | 'tue' | 'wed' | 'thu' | 'fri' | 'sat';

type DayPlan = { site_ids: number[]; note: string | null };

type Plan = {
    uuid: string;
    week_start: string;
    week_label: string;
    days: Record<DayKey, DayPlan>;
    objectives: string | null;
    submitted_at: string | null;
    editable: boolean;
    visits: number;
};

type Props = {
    week: {
        start: string;
        label: string;
        days: { key: DayKey; label: string; date: string }[];
    };
    sites: { id: number; name: string; city: string | null }[];
    plan: Plan | null;
    history: Plan[];
};

const plural = (n: number, word: string) => `${n} ${word}${n > 1 ? 's' : ''}`;

/** Plan d'action de la semaine suivante : magasins prévus chaque jour et objectifs. */
export default function CommercialPlan({ week, sites, plan, history }: Props) {
    const initialDays = Object.fromEntries(
        week.days.map((d) => [
            d.key,
            {
                site_ids: plan?.days?.[d.key]?.site_ids ?? [],
                note: plan?.days?.[d.key]?.note ?? '',
            },
        ]),
    ) as Record<DayKey, { site_ids: number[]; note: string }>;

    const form = useForm({
        days: initialDays,
        objectives: plan?.objectives ?? '',
    });
    const locked = plan !== null && !plan.editable;
    const siteName = (id: number) => sites.find((s) => s.id === id)?.name;
    const visits = Object.values(form.data.days).reduce(
        (n, d) => n + d.site_ids.length,
        0,
    );

    const toggle = (day: DayKey, id: number) => {
        const current = form.data.days[day].site_ids;
        form.setData('days', {
            ...form.data.days,
            [day]: {
                ...form.data.days[day],
                site_ids: current.includes(id)
                    ? current.filter((s) => s !== id)
                    : [...current, id],
            },
        });
    };

    const setNote = (day: DayKey, note: string) =>
        form.setData('days', {
            ...form.data.days,
            [day]: { ...form.data.days[day], note },
        });

    return (
        <>
            <Head title="Plan d’action" />
            <Page
                title="Plan d’action"
                description={`${week.label}. Prévoyez vos passages et envoyez le plan à votre responsable, de préférence le samedi.`}
            >
                <div className="flex flex-col gap-6">
                    {/* État du plan */}
                    <SurfaceCard contentClassName="flex flex-wrap items-center gap-3 p-4 sm:p-5">
                        <span
                            className={cn(
                                'flex size-10 shrink-0 items-center justify-center rounded-xl ring-1 ring-inset',
                                plan?.submitted_at
                                    ? 'bg-green-50 text-motriks-deep ring-green-600/10'
                                    : 'bg-amber-50 text-amber-700 ring-amber-600/15',
                            )}
                        >
                            <CalendarCheck className="size-5" />
                        </span>
                        <div className="min-w-0 flex-1">
                            <p className="text-sm font-semibold text-ink">
                                {plan?.submitted_at
                                    ? 'Plan envoyé'
                                    : 'Plan pas encore envoyé'}
                            </p>
                            <p className="text-xs text-slate-500">
                                {plan?.submitted_at
                                    ? `Le ${plan.submitted_at}. Vous pouvez le modifier jusqu’au début de la semaine.`
                                    : 'Votre responsable le reçoit dès l’envoi.'}
                            </p>
                        </div>
                        <StatusBadge tone={visits > 0 ? 'info' : 'neutral'}>
                            {plural(visits, 'passage')} prévu
                            {visits > 1 ? 's' : ''}
                        </StatusBadge>
                    </SurfaceCard>

                    {sites.length === 0 ? (
                        <Panel>
                            <EmptyState
                                icon={Store}
                                title="Aucun magasin"
                                description="Votre responsable doit vous affecter des points de vente avant de planifier vos passages."
                            />
                        </Panel>
                    ) : (
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                form.post(store().url, {
                                    preserveScroll: true,
                                });
                            }}
                            className="flex flex-col gap-6"
                        >
                            {/* Jours de la semaine */}
                            <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                                {week.days.map((d) => {
                                    const day = form.data.days[d.key];

                                    return (
                                        <SurfaceCard
                                            key={d.key}
                                            contentClassName="flex h-full flex-col gap-3 p-4"
                                        >
                                            <div className="flex items-baseline justify-between gap-2">
                                                <p className="text-sm font-semibold text-ink">
                                                    {d.label}
                                                </p>
                                                <p className="text-xs text-slate-500 tabular-nums">
                                                    {d.date}
                                                </p>
                                            </div>
                                            <div className="flex flex-wrap gap-1.5">
                                                {sites.map((s) => {
                                                    const on =
                                                        day.site_ids.includes(
                                                            s.id,
                                                        );

                                                    return (
                                                        <button
                                                            key={s.id}
                                                            type="button"
                                                            disabled={locked}
                                                            aria-pressed={on}
                                                            onClick={() =>
                                                                toggle(
                                                                    d.key,
                                                                    s.id,
                                                                )
                                                            }
                                                            className={cn(
                                                                'inline-flex min-h-9 max-w-full items-center gap-1.5 rounded-full border px-3 text-xs font-semibold transition-colors focus-visible:ring-2 focus-visible:ring-motriks focus-visible:outline-none disabled:opacity-60',
                                                                on
                                                                    ? 'border-motriks bg-motriks-soft text-motriks-deep'
                                                                    : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50',
                                                            )}
                                                        >
                                                            {on && (
                                                                <Check className="size-3.5 shrink-0" />
                                                            )}
                                                            <span className="truncate">
                                                                {s.name}
                                                            </span>
                                                        </button>
                                                    );
                                                })}
                                            </div>
                                            <input
                                                type="text"
                                                value={day.note}
                                                disabled={locked}
                                                maxLength={300}
                                                onChange={(e) =>
                                                    setNote(
                                                        d.key,
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder="Note (facultatif) : réunion, formation, livraison…"
                                                aria-label={`Note du ${d.label}`}
                                                className="mt-auto h-10 w-full rounded-xl border border-slate-200 px-3 text-base focus-visible:ring-2 focus-visible:ring-motriks/40 focus-visible:outline-none disabled:bg-slate-50 sm:text-sm"
                                            />
                                        </SurfaceCard>
                                    );
                                })}
                            </div>

                            <Panel
                                title="Objectifs de la semaine"
                                description="Ce que vous voulez obtenir : ventes, présence des hôtesses, mise en rayon…"
                            >
                                <div className="flex flex-col gap-4 p-4 sm:p-5">
                                    <textarea
                                        rows={4}
                                        maxLength={2000}
                                        value={form.data.objectives}
                                        disabled={locked}
                                        onChange={(e) =>
                                            form.setData(
                                                'objectives',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="Ex. : relancer le rayon savons à Bonapriso, contrôler les deux hôtesses d’Akwa…"
                                        className="w-full rounded-xl border border-slate-200 p-3 text-base focus-visible:ring-2 focus-visible:ring-motriks/40 focus-visible:outline-none disabled:bg-slate-50 sm:text-sm"
                                    />
                                    {(form.errors as Record<string, string>)
                                        .days && (
                                        <p
                                            role="alert"
                                            className="rounded-xl bg-red-50 px-3 py-2.5 text-sm font-medium text-red-700 ring-1 ring-red-600/15"
                                        >
                                            {
                                                (
                                                    form.errors as Record<
                                                        string,
                                                        string
                                                    >
                                                ).days
                                            }
                                        </p>
                                    )}
                                    <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                        <p className="text-xs text-slate-500">
                                            {locked
                                                ? 'Cette semaine a commencé : le plan ne peut plus être modifié.'
                                                : `${plural(visits, 'passage')} prévu${visits > 1 ? 's' : ''} sur la semaine.`}
                                        </p>
                                        <button
                                            type="submit"
                                            disabled={form.processing || locked}
                                            className={cn(
                                                buttonClass('primary', 'md'),
                                                'h-11 w-full sm:w-auto',
                                            )}
                                        >
                                            <Send />
                                            {form.processing
                                                ? 'Envoi…'
                                                : plan?.submitted_at
                                                  ? 'Renvoyer le plan modifié'
                                                  : 'Envoyer le plan'}
                                        </button>
                                    </div>
                                </div>
                            </Panel>
                        </form>
                    )}

                    {/* Plans précédents */}
                    {history.length > 0 && (
                        <Panel
                            title="Plans précédents"
                            description="Les 8 dernières semaines."
                        >
                            <ul className="divide-y divide-slate-100">
                                {history.map((h) => (
                                    <li
                                        key={h.uuid}
                                        className="flex flex-col gap-1.5 px-4 py-3.5 sm:px-5"
                                    >
                                        <div className="flex items-center gap-2">
                                            <History className="size-4 shrink-0 text-slate-400" />
                                            <p className="min-w-0 flex-1 truncate text-sm font-semibold text-ink">
                                                {h.week_label}
                                            </p>
                                            <StatusBadge tone="neutral">
                                                {plural(h.visits, 'passage')}
                                            </StatusBadge>
                                        </div>
                                        <p className="text-xs text-slate-500">
                                            {week.days
                                                .filter(
                                                    (d) =>
                                                        (
                                                            h.days[d.key]
                                                                ?.site_ids ?? []
                                                        ).length > 0,
                                                )
                                                .map(
                                                    (d) =>
                                                        `${d.label} : ${h.days[
                                                            d.key
                                                        ].site_ids
                                                            .map(siteName)
                                                            .filter(Boolean)
                                                            .join(', ')}`,
                                                )
                                                .join(' · ') ||
                                                'Aucun magasin prévu'}
                                        </p>
                                    </li>
                                ))}
                            </ul>
                        </Panel>
                    )}
                </div>
            </Page>
        </>
    );
}

CommercialPlan.layout = {
    breadcrumbs: [{ title: 'Plan d’action', href: planRoute().url }],
};
