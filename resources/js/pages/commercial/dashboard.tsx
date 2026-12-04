import { Head, Link, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowUpRight,
    ClipboardCheck,
    MapPin,
    Star,
    Store,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { ActionLink } from '@/components/page/buttons';
import {
    Compare,
    LiveDot,
    RingGauge,
    TrendChart,
    type TrendPoint,
} from '@/components/page/dashboard-widgets';
import { EmptyState } from '@/components/page/empty-state';
import { Page, Panel } from '@/components/page/page';
import { StatusBadge, type StatusTone } from '@/components/page/status-badge';
import { MetricStrip, SurfaceCard } from '@/components/page/surface';
import { cn } from '@/lib/utils';
import { dashboard, history, home } from '@/routes/commercial';

type Stats = {
    sites_total: number;
    sites_overdue: number;
    sites_seen_week: number;
    hostesses_total: number;
    hostesses_checked_in: number;
    visits_today: number;
    visits_week: number;
    visits_month: number;
    sheets_month: number;
    average_rating: number | null;
    absences_month: number;
    late_month: number;
    outfit_ok_rate: number | null;
    shelf_ok_rate: number | null;
};

type PrioritySite = {
    id: number;
    name: string;
    city: string | null;
    days_since: number | null;
};

type RecentVisit = {
    uuid: string;
    site: string | null;
    date: string;
    from: string;
    to: string | null;
    status: 'in_progress' | 'completed' | 'incomplete';
    sheets: number;
};

type Alert = {
    uuid: string;
    hostess: string | null;
    site: string | null;
    date: string;
    presence: 'present' | 'late' | 'absent';
    rating: number | null;
};

type Props = {
    stats: Stats;
    trend: TrendPoint[];
    current: { site: string | null; checked_in: string; sheets: number } | null;
    priority_sites: PrioritySite[];
    recent_visits: RecentVisit[];
    alerts: Alert[];
};

const visitStatus: Record<
    RecentVisit['status'],
    { tone: StatusTone; label: string }
> = {
    in_progress: { tone: 'info', label: 'En cours' },
    completed: { tone: 'success', label: 'Terminée' },
    incomplete: { tone: 'warning', label: 'Non terminée' },
};

const plural = (n: number, word: string) => `${n} ${word}${n > 1 ? 's' : ''}`;

const decimal = (n: number) =>
    Number.isInteger(n) ? n.toString() : n.toFixed(1).replace('.', ',');

function SeeAll({ href, children }: { href: string; children: ReactNode }) {
    return (
        <Link
            href={href}
            className="inline-flex items-center gap-1 rounded-full bg-motriks-soft px-3 py-1 text-xs font-semibold text-motriks-deep transition-colors hover:bg-green-100 focus-visible:ring-2 focus-visible:ring-motriks focus-visible:outline-none"
        >
            {children}
            <ArrowUpRight className="size-3" />
        </Link>
    );
}

/** Ligne « libellé … valeur » du bloc qualité. */
function QualityRow({
    label,
    value,
    tone = 'neutral',
}: {
    label: string;
    value: string;
    tone?: 'neutral' | 'good' | 'bad';
}) {
    return (
        <li className="flex items-center justify-between gap-3 px-5 py-3.5">
            <span className="text-sm text-slate-600">{label}</span>
            <span
                className={cn(
                    'text-sm font-semibold tabular-nums',
                    tone === 'good' && 'text-motriks-deep',
                    tone === 'bad' && 'text-red-600',
                    tone === 'neutral' && 'text-ink',
                )}
            >
                {value}
            </span>
        </li>
    );
}

/** Tableau de bord du commercial : son portefeuille, ses passages et ce que ses fiches ont relevé. */
export default function CommercialDashboard({
    stats,
    trend,
    current,
    priority_sites,
    recent_visits,
    alerts,
}: Props) {
    const { auth } = usePage().props;
    const firstName = auth.user?.name?.split(' ')[0] ?? '';
    const todayRaw = new Date().toLocaleDateString('fr-FR', {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
    });
    const description = [
        firstName ? `Bonjour ${firstName}` : 'Bonjour',
        auth.company?.name,
        todayRaw.charAt(0).toUpperCase() + todayRaw.slice(1),
    ]
        .filter(Boolean)
        .join(' · ');

    const percent = (part: number, total: number) =>
        total > 0 ? (part / total) * 100 : 0;
    const rate = (r: number | null) => (r === null ? '—' : `${r} %`);

    return (
        <>
            <Head title="Tableau de bord" />

            <Page
                title="Tableau de bord"
                description={description}
                actions={
                    <div className="flex flex-wrap items-center gap-2">
                        <ActionLink
                            href={history().url}
                            variant="secondary"
                            icon={<ClipboardCheck />}
                        >
                            Mes visites
                        </ActionLink>
                        <ActionLink href={home().url} icon={<MapPin />}>
                            {current ? 'Reprendre la visite' : 'Ma tournée'}
                        </ActionLink>
                    </div>
                }
            >
                <div className="flex flex-col gap-6">
                    {/* Visite en cours : le raccourci le plus utile de la journée */}
                    {current && (
                        <SurfaceCard contentClassName="flex flex-wrap items-center gap-4 p-5">
                            <div className="relative flex size-10 shrink-0 items-center justify-center rounded-xl bg-green-50 text-motriks-deep ring-1 ring-green-600/10 ring-inset">
                                <Store className="size-4" />
                                <LiveDot className="absolute -top-0.5 -right-0.5" />
                            </div>
                            <div className="min-w-0 flex-1">
                                <p className="truncate text-sm font-semibold text-ink">
                                    Visite en cours · {current.site}
                                </p>
                                <p className="text-xs text-slate-500">
                                    Arrivée à {current.checked_in} ·{' '}
                                    {plural(current.sheets, 'fiche')}{' '}
                                    {current.sheets > 1
                                        ? 'remplies'
                                        : 'remplie'}
                                </p>
                            </div>
                            <ActionLink href={home().url} icon={<MapPin />}>
                                Continuer
                            </ActionLink>
                        </SurfaceCard>
                    )}

                    {/* Chiffres clés */}
                    <MetricStrip
                        items={[
                            {
                                label: "Visites aujourd'hui",
                                value: stats.visits_today,
                                sub: `${stats.visits_week} cette semaine`,
                                live: current !== null,
                            },
                            {
                                label: 'Visites du mois',
                                value: stats.visits_month,
                                sub: plural(stats.sheets_month, 'fiche'),
                            },
                            {
                                label: 'Note moyenne',
                                value:
                                    stats.average_rating === null ? (
                                        '—'
                                    ) : (
                                        <>
                                            {decimal(stats.average_rating)}
                                            <span className="text-sm font-medium text-slate-500">
                                                / 5
                                            </span>
                                        </>
                                    ),
                                sub: 'donnée ce mois',
                            },
                            {
                                label: 'Magasins à visiter',
                                value: stats.sites_overdue,
                                sub: `sur ${plural(stats.sites_total, 'magasin')}`,
                            },
                        ]}
                    />

                    {/* Passages + portefeuille */}
                    <div className="grid gap-6 lg:grid-cols-3">
                        <SurfaceCard
                            className="h-full lg:col-span-2"
                            contentClassName="flex h-full flex-col p-5 sm:p-6"
                        >
                            <div>
                                <h3 className="text-base font-semibold text-ink">
                                    Mes passages
                                </h3>
                                <p className="mt-0.5 text-sm text-slate-500">
                                    Visites de contrôle des 7 derniers jours.
                                </p>
                            </div>

                            {trend.length > 1 && <TrendChart data={trend} />}

                            <div className="mt-6 border-t border-slate-100 pt-6">
                                <Compare
                                    label="Visites aujourd'hui"
                                    today={stats.visits_today}
                                    average={
                                        trend.reduce(
                                            (sum, d) => sum + d.visits,
                                            0,
                                        ) / 7
                                    }
                                    format={decimal}
                                />
                            </div>
                        </SurfaceCard>

                        <SurfaceCard
                            className="h-full"
                            contentClassName="flex h-full flex-col p-5 sm:p-6"
                        >
                            <div>
                                <h3 className="text-base font-semibold text-ink">
                                    Mon portefeuille
                                </h3>
                                <p className="mt-0.5 text-sm text-slate-500">
                                    Mes magasins et leurs hôtesses.
                                </p>
                            </div>

                            <div className="my-auto grid grid-cols-2 gap-4 py-6">
                                <RingGauge
                                    value={percent(
                                        stats.sites_seen_week,
                                        stats.sites_total,
                                    )}
                                    label="Magasins vus"
                                    caption={`${stats.sites_seen_week} sur ${stats.sites_total} en 7 j`}
                                />
                                <RingGauge
                                    value={percent(
                                        stats.hostesses_checked_in,
                                        stats.hostesses_total,
                                    )}
                                    label="En poste"
                                    caption={`${stats.hostesses_checked_in} sur ${plural(stats.hostesses_total, 'hôtesse')}`}
                                    live={stats.hostesses_checked_in > 0}
                                />
                            </div>
                        </SurfaceCard>
                    </div>

                    {/* À visiter + qualité */}
                    <div className="grid gap-6 lg:grid-cols-3">
                        <div className="lg:col-span-2">
                            <Panel
                                title="Magasins à visiter en priorité"
                                description="Jamais vus, ou pas de passage depuis plus de 7 jours."
                                actions={
                                    <SeeAll href={home().url}>
                                        Ma tournée
                                    </SeeAll>
                                }
                            >
                                {priority_sites.length === 0 ? (
                                    <EmptyState
                                        icon={Store}
                                        title={
                                            stats.sites_total === 0
                                                ? 'Aucun magasin'
                                                : 'Tout est à jour'
                                        }
                                        description={
                                            stats.sites_total === 0
                                                ? 'Votre responsable ne vous a encore affecté aucun point de vente.'
                                                : 'Chaque magasin de votre portefeuille a été vu cette semaine.'
                                        }
                                    />
                                ) : (
                                    <ul className="divide-y divide-slate-100">
                                        {priority_sites.map((s) => (
                                            <li
                                                key={s.id}
                                                className="flex items-center gap-4 px-5 py-3.5"
                                            >
                                                <div className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-amber-50 text-amber-700 ring-1 ring-amber-600/15 ring-inset">
                                                    <Store className="size-4" />
                                                </div>
                                                <div className="min-w-0 flex-1">
                                                    <p className="truncate text-sm font-semibold text-ink">
                                                        {s.name}
                                                    </p>
                                                    {s.city && (
                                                        <p className="truncate text-xs text-slate-500">
                                                            {s.city}
                                                        </p>
                                                    )}
                                                </div>
                                                <StatusBadge tone="warning">
                                                    {s.days_since === null
                                                        ? 'Jamais vu'
                                                        : `Il y a ${plural(s.days_since, 'jour')}`}
                                                </StatusBadge>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </Panel>
                        </div>

                        <Panel
                            title="Ce que j'ai relevé"
                            description="Fiches remplies ce mois-ci."
                        >
                            <ul className="divide-y divide-slate-100">
                                <QualityRow
                                    label="Fiches remplies"
                                    value={stats.sheets_month.toString()}
                                />
                                <QualityRow
                                    label="Tenue conforme"
                                    value={rate(stats.outfit_ok_rate)}
                                    tone={
                                        stats.outfit_ok_rate === null
                                            ? 'neutral'
                                            : stats.outfit_ok_rate >= 80
                                              ? 'good'
                                              : 'bad'
                                    }
                                />
                                <QualityRow
                                    label="Rayon conforme"
                                    value={rate(stats.shelf_ok_rate)}
                                    tone={
                                        stats.shelf_ok_rate === null
                                            ? 'neutral'
                                            : stats.shelf_ok_rate >= 80
                                              ? 'good'
                                              : 'bad'
                                    }
                                />
                                <QualityRow
                                    label="Retards"
                                    value={stats.late_month.toString()}
                                    tone={
                                        stats.late_month > 0 ? 'bad' : 'neutral'
                                    }
                                />
                                <QualityRow
                                    label="Absences"
                                    value={stats.absences_month.toString()}
                                    tone={
                                        stats.absences_month > 0
                                            ? 'bad'
                                            : 'neutral'
                                    }
                                />
                            </ul>
                        </Panel>
                    </div>

                    {/* Dernières visites + alertes */}
                    <div className="grid gap-6 lg:grid-cols-3">
                        <div className="lg:col-span-2">
                            <Panel
                                title="Mes dernières visites"
                                actions={
                                    <SeeAll href={history().url}>
                                        Voir tout
                                    </SeeAll>
                                }
                            >
                                {recent_visits.length === 0 ? (
                                    <EmptyState
                                        icon={ClipboardCheck}
                                        title="Aucune visite"
                                        description="Démarrez une visite depuis votre tournée : elle apparaîtra ici."
                                    />
                                ) : (
                                    <ul className="divide-y divide-slate-100">
                                        {recent_visits.map((v) => (
                                            <li
                                                key={v.uuid}
                                                className="flex items-center gap-4 px-5 py-3.5"
                                            >
                                                <div className="relative flex size-10 shrink-0 items-center justify-center rounded-xl bg-green-50 text-motriks-deep ring-1 ring-green-600/10 ring-inset">
                                                    <ClipboardCheck className="size-4" />
                                                    {v.status ===
                                                        'in_progress' && (
                                                        <LiveDot className="absolute -top-0.5 -right-0.5" />
                                                    )}
                                                </div>
                                                <div className="min-w-0 flex-1">
                                                    <p className="truncate text-sm font-semibold text-ink">
                                                        {v.site ?? '—'}
                                                    </p>
                                                    <p className="text-xs text-slate-500">
                                                        {v.date} · {v.from}
                                                        {v.to &&
                                                            ` – ${v.to}`} ·{' '}
                                                        {plural(
                                                            v.sheets,
                                                            'fiche',
                                                        )}
                                                    </p>
                                                </div>
                                                <StatusBadge
                                                    tone={
                                                        visitStatus[v.status]
                                                            .tone
                                                    }
                                                >
                                                    {
                                                        visitStatus[v.status]
                                                            .label
                                                    }
                                                </StatusBadge>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </Panel>
                        </div>

                        <Panel
                            title="Alertes"
                            description="Absences et notes basses, 30 derniers jours."
                        >
                            {alerts.length === 0 ? (
                                <EmptyState
                                    icon={Star}
                                    title="Aucune alerte"
                                    description="Pas d'absence ni de note basse relevée."
                                />
                            ) : (
                                <ul className="divide-y divide-slate-100">
                                    {alerts.map((a) => (
                                        <li
                                            key={a.uuid}
                                            className="flex items-center gap-3 px-5 py-3.5"
                                        >
                                            <AlertTriangle className="size-4 shrink-0 text-red-500" />
                                            <div className="min-w-0 flex-1">
                                                <p className="truncate text-sm font-semibold text-ink">
                                                    {a.hostess ?? '—'}
                                                </p>
                                                <p className="truncate text-xs text-slate-500">
                                                    {a.site} · {a.date}
                                                </p>
                                            </div>
                                            <StatusBadge tone="danger">
                                                {a.presence === 'absent'
                                                    ? 'Absente'
                                                    : `${a.rating} / 5`}
                                            </StatusBadge>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Panel>
                    </div>
                </div>
            </Page>
        </>
    );
}

CommercialDashboard.layout = {
    breadcrumbs: [{ title: 'Tableau de bord', href: dashboard().url }],
};
