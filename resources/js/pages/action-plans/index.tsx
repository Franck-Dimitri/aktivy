import { Head, Link } from '@inertiajs/react';
import {
    CalendarRange,
    ChevronLeft,
    ChevronRight,
    Store,
    Users,
} from 'lucide-react';
import { buttonClass } from '@/components/page/buttons';
import { EmptyState } from '@/components/page/empty-state';
import { Page, Panel } from '@/components/page/page';
import { StatusBadge } from '@/components/page/status-badge';
import { MetricStrip } from '@/components/page/surface';
import { initials } from '@/lib/initials';
import { cn } from '@/lib/utils';
import { index } from '@/routes/action-plans';

type DayKey = 'mon' | 'tue' | 'wed' | 'thu' | 'fri' | 'sat';

type Commercial = {
    id: number;
    name: string;
    plan: {
        submitted_at: string | null;
        objectives: string | null;
        visits: number;
        days: Record<DayKey, { sites: string[]; note: string | null }>;
    } | null;
};

type Props = {
    week: {
        start: string;
        label: string;
        previous: string;
        next: string | null;
        is_upcoming: boolean;
    };
    days: { key: DayKey; label: string }[];
    commercials: Commercial[];
};

const plural = (n: number, word: string) => `${n} ${word}${n > 1 ? 's' : ''}`;

/** Plans d'action hebdomadaires des commerciaux, pour le gérant et les superviseurs. */
export default function ActionPlans({ week, days, commercials }: Props) {
    const sent = commercials.filter((c) => c.plan !== null);
    const visits = sent.reduce((n, c) => n + (c.plan?.visits ?? 0), 0);
    const weekUrl = (start: string) => index({ query: { semaine: start } }).url;

    return (
        <>
            <Head title="Plans d’action" />
            <Page
                title="Plans d’action"
                description="Les passages prévus par vos commerciaux, semaine par semaine. Ils les envoient de préférence le samedi."
            >
                <div className="flex flex-col gap-6">
                    {/* Semaine affichée */}
                    <div className="flex items-center gap-2">
                        <Link
                            href={weekUrl(week.previous)}
                            preserveScroll
                            aria-label="Semaine précédente"
                            className={cn(
                                buttonClass('secondary', 'sm'),
                                'size-10 shrink-0 px-0',
                            )}
                        >
                            <ChevronLeft />
                        </Link>
                        <p className="flex min-w-0 flex-1 items-center justify-center gap-2 text-center text-sm font-semibold text-ink">
                            <CalendarRange className="size-4 shrink-0 text-slate-400" />
                            <span className="truncate">{week.label}</span>
                            {week.is_upcoming && (
                                <StatusBadge tone="info">À venir</StatusBadge>
                            )}
                        </p>
                        {week.next ? (
                            <Link
                                href={weekUrl(week.next)}
                                preserveScroll
                                aria-label="Semaine suivante"
                                className={cn(
                                    buttonClass('secondary', 'sm'),
                                    'size-10 shrink-0 px-0',
                                )}
                            >
                                <ChevronRight />
                            </Link>
                        ) : (
                            <span className="size-10 shrink-0" />
                        )}
                    </div>

                    <MetricStrip
                        items={[
                            {
                                label: 'Plans reçus',
                                value: `${sent.length} / ${commercials.length}`,
                                sub: 'commerciaux',
                            },
                            {
                                label: 'Passages prévus',
                                value: visits,
                                sub: 'sur la semaine',
                            },
                            {
                                label: 'En attente',
                                value: commercials.length - sent.length,
                                sub: 'plan pas encore envoyé',
                            },
                        ]}
                    />

                    {commercials.length === 0 ? (
                        <Panel>
                            <EmptyState
                                icon={Users}
                                title="Aucun commercial"
                                description="Les plans d’action de vos commerciaux apparaîtront ici."
                            />
                        </Panel>
                    ) : (
                        commercials.map((c) => (
                            <Panel key={c.id}>
                                <div className="flex flex-wrap items-center gap-3 border-b border-slate-100 px-4 py-3.5 sm:px-5">
                                    <span className="flex size-10 shrink-0 items-center justify-center rounded-full bg-amber-50 text-xs font-bold text-amber-800 ring-1 ring-amber-600/15 ring-inset">
                                        {initials(c.name)}
                                    </span>
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-sm font-semibold text-ink">
                                            {c.name}
                                        </p>
                                        <p className="text-xs text-slate-500">
                                            {c.plan
                                                ? `Envoyé ${c.plan.submitted_at ? `le ${c.plan.submitted_at}` : ''}`
                                                : 'Pas encore envoyé'}
                                        </p>
                                    </div>
                                    <StatusBadge
                                        tone={c.plan ? 'success' : 'warning'}
                                    >
                                        {c.plan
                                            ? plural(c.plan.visits, 'passage')
                                            : 'En attente'}
                                    </StatusBadge>
                                </div>

                                {c.plan && (
                                    <>
                                        <ul className="divide-y divide-slate-100">
                                            {days.map((d) => {
                                                const day = c.plan!.days[d.key];
                                                const empty =
                                                    day.sites.length === 0 &&
                                                    !day.note;

                                                return (
                                                    <li
                                                        key={d.key}
                                                        className="flex flex-col gap-1.5 px-4 py-3 sm:flex-row sm:gap-4 sm:px-5"
                                                    >
                                                        <p className="w-24 shrink-0 text-xs font-semibold tracking-wide text-slate-500 uppercase sm:pt-1">
                                                            {d.label}
                                                        </p>
                                                        <div className="flex min-w-0 flex-1 flex-col gap-1.5">
                                                            {empty ? (
                                                                <p className="text-sm text-slate-400">
                                                                    Rien de
                                                                    prévu
                                                                </p>
                                                            ) : (
                                                                <div className="flex flex-wrap gap-1.5">
                                                                    {day.sites.map(
                                                                        (s) => (
                                                                            <span
                                                                                key={
                                                                                    s
                                                                                }
                                                                                className="inline-flex max-w-full items-center gap-1 rounded-full bg-slate-50 px-2.5 py-1 text-xs font-medium text-slate-700 ring-1 ring-slate-200 ring-inset"
                                                                            >
                                                                                <Store className="size-3 shrink-0 text-slate-400" />
                                                                                <span className="truncate">
                                                                                    {
                                                                                        s
                                                                                    }
                                                                                </span>
                                                                            </span>
                                                                        ),
                                                                    )}
                                                                </div>
                                                            )}
                                                            {day.note && (
                                                                <p className="text-xs [overflow-wrap:anywhere] text-slate-500">
                                                                    {day.note}
                                                                </p>
                                                            )}
                                                        </div>
                                                    </li>
                                                );
                                            })}
                                        </ul>
                                        {c.plan.objectives && (
                                            <div className="border-t border-slate-100 bg-slate-50/60 px-4 py-3.5 sm:px-5">
                                                <p className="text-xs font-semibold tracking-wide text-slate-500 uppercase">
                                                    Objectifs
                                                </p>
                                                <p className="mt-1 text-sm [overflow-wrap:anywhere] whitespace-pre-line text-slate-700">
                                                    {c.plan.objectives}
                                                </p>
                                            </div>
                                        )}
                                    </>
                                )}
                            </Panel>
                        ))
                    )}
                </div>
            </Page>
        </>
    );
}

ActionPlans.layout = {
    breadcrumbs: [{ title: 'Plans d’action', href: index().url }],
};
