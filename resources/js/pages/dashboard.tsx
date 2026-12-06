import { Head, Link, usePage } from '@inertiajs/react';
import { Activity, ArrowUpRight, Plus, Store, Users } from 'lucide-react';
import { ActionLink } from '@/components/page/buttons';
import { EmptyState } from '@/components/page/empty-state';
import { Page, Panel } from '@/components/page/page';
import { StatusBadge, type StatusTone } from '@/components/page/status-badge';
import { SurfaceCard, MetricStrip } from '@/components/page/surface';
import {
    SubscriptionCard,
    type Subscription,
} from '@/components/pricing/subscription-card';
import { SetupChecklist, type SetupState } from '@/components/setup-checklist';
import { cn } from '@/lib/utils';
import { dashboard } from '@/routes';
import { create as personnelCreate } from '@/routes/personnel';
import {
    index as sitesIndex,
    create as siteCreate,
    show as siteShow,
} from '@/routes/sites';
import {
    WeeklyTargetsPrompt,
    type WeeklyTargetsSummary,
} from '@/components/weekly-targets-prompt';
import { initials } from '@/lib/initials';
import { compactAmount } from '@/lib/format';
import {
    Compare,
    LiveDot,
    RingGauge,
    TrendChart,
    type TrendPoint,
} from '@/components/page/dashboard-widgets';

type Stats = {
    sites_total: number;
    sites_active: number;
    staff_total: number;
    staff_on_site: number;
    visits_today: number;
    visits_week: number;
    revenue_today: number;
    revenue_week: number;
    units_sold_today: number;
    reports_today: number;
};

type RecentVisit = {
    id: number;
    agent_name: string;
    site_name: string;
    checked_in_at: string;
    status: string;
    status_label: string;
};

type RecentSite = {
    id: number;
    uuid: string;
    name: string;
    type_label: string;
    city: string;
    status: string;
    status_label: string;
    last_visit_at: string;
    affectations: number;
};

type Props = {
    setup?: SetupState | null;
    /** Gérant uniquement. */
    subscription?: Subscription | null;
    stats: Stats | null;
    recent_visits: RecentVisit[];
    recent_sites: RecentSite[];
    trend?: TrendPoint[];
    auth: { user: { name: string; role: string }; company?: { name: string } };
    /** Gérant et superviseur seulement. */
    weekly_targets?: WeeklyTargetsSummary | null;
};

const visitStatusTone: Record<string, StatusTone> = {
    in_progress: 'info',
    completed: 'success',
    incomplete: 'warning',
    flagged: 'danger',
    active: 'success',
};

/* ─────────────────────────── Page ─────────────────────────── */

export default function Dashboard({
    stats,
    recent_visits,
    recent_sites,
    trend,
    auth,
    setup,
    subscription,
    weekly_targets,
}: Props) {
    const firstName = auth?.user?.name?.split(' ')[0] ?? '';
    const companyName = auth?.company?.name;
    // Le comptable consulte seulement
    const { manageTeam } = usePage().props.auth.can;
    const todayRaw = new Date().toLocaleDateString('fr-FR', {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
    });
    const today = todayRaw.charAt(0).toUpperCase() + todayRaw.slice(1);

    const description = [
        firstName ? `Bonjour ${firstName}` : 'Bonjour',
        companyName,
        today,
    ]
        .filter(Boolean)
        .join(' · ');

    const presence =
        stats && stats.staff_total > 0
            ? (stats.staff_on_site / stats.staff_total) * 100
            : 0;
    const sitesRate =
        stats && stats.sites_total > 0
            ? (stats.sites_active / stats.sites_total) * 100
            : 0;

    const content = (
        <>
            {setup && (
                <div className="mb-6">
                    <SetupChecklist setup={setup} />
                </div>
            )}
            {stats === null ? (
                <Panel>
                    <EmptyState
                        icon={Activity}
                        title="Aucune donnée pour le moment"
                        description="Votre tableau de bord se remplira dès les premières activités de votre équipe."
                    />
                </Panel>
            ) : (
                <div className="flex flex-col gap-6">
                    {/* Objectifs de la semaine : proposés, jamais imposés */}
                    <WeeklyTargetsPrompt summary={weekly_targets} />

                    {/* Chiffres clés */}
                    <MetricStrip
                        items={[
                            {
                                label: "Chiffre d'affaires",
                                value: (
                                    <>
                                        {compactAmount(stats.revenue_today)}
                                        <span className="text-sm font-medium text-slate-500">
                                            FCFA
                                        </span>
                                    </>
                                ),
                                sub: `${compactAmount(stats.revenue_week)} FCFA cette semaine`,
                            },
                            {
                                label: "Visites aujourd'hui",
                                value: stats.visits_today,
                                sub: `${stats.visits_week} cette semaine`,
                            },
                            {
                                label: 'Unités vendues',
                                value: stats.units_sold_today,
                                sub: "aujourd'hui",
                            },
                            {
                                label: 'Rapports soumis',
                                value: stats.reports_today,
                                sub: "aujourd'hui",
                            },
                        ]}
                    />

                    {/* Performance + présence */}
                    <div className="grid gap-6 lg:grid-cols-3">
                        <SurfaceCard
                            className="h-full lg:col-span-2"
                            contentClassName="flex h-full flex-col p-5 sm:p-6"
                        >
                            <div>
                                <h3 className="text-base font-semibold text-ink">
                                    Performance du jour
                                </h3>
                                <p className="mt-0.5 text-sm text-slate-500">
                                    Comparée à la moyenne quotidienne de la
                                    semaine.
                                </p>
                            </div>

                            {trend && trend.length > 1 && (
                                <TrendChart data={trend} />
                            )}

                            <div
                                className={cn(
                                    'grid gap-4 sm:grid-cols-2',
                                    trend && trend.length > 1
                                        ? 'mt-6 border-t border-slate-100 pt-6'
                                        : 'mt-6',
                                )}
                            >
                                <Compare
                                    label="Visites"
                                    today={stats.visits_today}
                                    average={stats.visits_week / 7}
                                    format={(n) =>
                                        Number.isInteger(n)
                                            ? n.toString()
                                            : n.toFixed(1).replace('.', ',')
                                    }
                                />
                                <Compare
                                    label="Chiffre d'affaires"
                                    today={stats.revenue_today}
                                    average={stats.revenue_week / 7}
                                    format={compactAmount}
                                    unit="FCFA"
                                />
                            </div>
                        </SurfaceCard>

                        <SurfaceCard
                            className="h-full"
                            contentClassName="flex h-full flex-col p-5 sm:p-6"
                        >
                            <div>
                                <h3 className="text-base font-semibold text-ink">
                                    Équipe et sites
                                </h3>
                                <p className="mt-0.5 text-sm text-slate-500">
                                    État du terrain en ce moment.
                                </p>
                            </div>

                            <div className="my-auto grid grid-cols-2 gap-3 py-6 sm:gap-4">
                                <RingGauge
                                    value={presence}
                                    label="En poste"
                                    caption={`${stats.staff_on_site} sur ${stats.staff_total}`}
                                    live={stats.staff_on_site > 0}
                                />
                                <RingGauge
                                    value={sitesRate}
                                    label="Sites actifs"
                                    caption={`${stats.sites_active} sur ${stats.sites_total}`}
                                />
                            </div>
                        </SurfaceCard>
                    </div>

                    {/* Activité récente + sites */}
                    <div className="grid gap-6 lg:grid-cols-3">
                        <div className="lg:col-span-2">
                            <Panel
                                title="Activité récente"
                                description="Les dernières prises de poste enregistrées."
                            >
                                {recent_visits.length === 0 ? (
                                    <EmptyState
                                        icon={Activity}
                                        title="Aucune activité"
                                        description="Les prises de poste de vos hôtesses apparaîtront ici."
                                    />
                                ) : (
                                    <ul className="divide-y divide-slate-100">
                                        {recent_visits.map((v) => (
                                            <li
                                                key={v.id}
                                                className="flex items-center gap-3 px-5 py-3.5 transition-colors hover:bg-green-50/40 sm:gap-4"
                                            >
                                                <div className="relative flex size-10 shrink-0 items-center justify-center rounded-xl bg-green-50 text-xs font-bold text-motriks-deep ring-1 ring-green-600/10 ring-inset">
                                                    {initials(v.agent_name)}
                                                    {v.status ===
                                                        'in_progress' && (
                                                        <LiveDot className="absolute -top-0.5 -right-0.5 [&>span:last-child]:ring-2 [&>span:last-child]:ring-white" />
                                                    )}
                                                </div>

                                                <div className="min-w-0 flex-1">
                                                    <p className="truncate text-sm font-semibold text-ink">
                                                        {v.agent_name}
                                                    </p>
                                                    {/* Téléphone : le temps passe sous le magasin plutôt que de le réduire à une lettre */}
                                                    <p className="mt-0.5 flex flex-wrap items-center gap-x-1.5 text-xs text-slate-500">
                                                        <span className="flex max-w-full min-w-0 items-center gap-1.5">
                                                            <Store className="size-3 shrink-0 text-slate-400" />
                                                            <span className="truncate">
                                                                {v.site_name}
                                                            </span>
                                                        </span>
                                                        <span className="text-slate-300 max-sm:hidden">
                                                            ·
                                                        </span>
                                                        <span className="shrink-0">
                                                            {v.checked_in_at}
                                                        </span>
                                                    </p>
                                                </div>

                                                <span className="shrink-0">
                                                    <StatusBadge
                                                        tone={
                                                            visitStatusTone[
                                                                v.status
                                                            ] ?? 'neutral'
                                                        }
                                                    >
                                                        {v.status_label}
                                                    </StatusBadge>
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </Panel>
                        </div>

                        <Panel
                            title="Sites"
                            actions={
                                <Link
                                    href={sitesIndex().url}
                                    className="inline-flex items-center gap-1 rounded-full bg-motriks-soft px-3 py-1 text-xs font-semibold text-motriks-deep transition-colors hover:bg-green-100 focus-visible:ring-2 focus-visible:ring-motriks focus-visible:outline-none"
                                >
                                    Voir tout
                                    <ArrowUpRight className="size-3" />
                                </Link>
                            }
                        >
                            {recent_sites.length === 0 ? (
                                <EmptyState
                                    icon={Store}
                                    title="Aucun site"
                                    description="Créez votre premier point de vente."
                                    action={
                                        manageTeam ? (
                                            <ActionLink
                                                href={siteCreate().url}
                                                icon={<Plus />}
                                            >
                                                Créer un site
                                            </ActionLink>
                                        ) : undefined
                                    }
                                />
                            ) : (
                                <ul className="divide-y divide-slate-100">
                                    {recent_sites.map((s) => (
                                        <li key={s.id}>
                                            <Link
                                                href={siteShow(s.uuid).url}
                                                className="group flex items-center gap-3 px-5 py-3.5 transition-colors hover:bg-green-50/40 focus-visible:ring-2 focus-visible:ring-motriks focus-visible:outline-none focus-visible:ring-inset"
                                            >
                                                <div className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-green-50 text-motriks-deep ring-1 ring-green-600/10 transition-colors ring-inset group-hover:bg-motriks group-hover:text-white group-hover:ring-0">
                                                    <Store className="size-4" />
                                                </div>
                                                <div className="min-w-0 flex-1">
                                                    <p className="truncate text-sm font-semibold text-ink transition-colors group-hover:text-motriks-deep">
                                                        {s.name}
                                                    </p>
                                                    <p className="truncate text-xs text-slate-500">
                                                        {s.city} ·{' '}
                                                        {s.type_label}
                                                    </p>
                                                </div>
                                                <span className="shrink-0">
                                                    <StatusBadge
                                                        tone={
                                                            s.status ===
                                                            'active'
                                                                ? 'success'
                                                                : 'neutral'
                                                        }
                                                    >
                                                        {s.status_label}
                                                    </StatusBadge>
                                                </span>
                                            </Link>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Panel>
                    </div>
                </div>
            )}
        </>
    );

    return (
        <>
            <Head title="Tableau de bord" />

            <Page
                title="Tableau de bord"
                description={description}
                actions={
                    <div className="flex flex-wrap items-center gap-2">
                        {manageTeam && (
                            <ActionLink
                                href={personnelCreate().url}
                                variant="secondary"
                                icon={<Users />}
                            >
                                Nouveau membre
                            </ActionLink>
                        )}
                        {manageTeam && (
                            <ActionLink href={siteCreate().url} icon={<Plus />}>
                                Nouveau site
                            </ActionLink>
                        )}
                    </div>
                }
            >
                {subscription ? (
                    <SubscriptionCard
                        subscription={subscription}
                        company={companyName ?? ''}
                    >
                        {content}
                    </SubscriptionCard>
                ) : (
                    content
                )}
            </Page>
        </>
    );
}

Dashboard.layout = {
    breadcrumbs: [
        {
            title: 'Tableau de bord',
            href: dashboard(),
        },
    ],
};
