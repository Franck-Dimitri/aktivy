import { Head } from '@inertiajs/react';
import { Clock3, History, MapPin } from 'lucide-react';
import { ActionLink } from '@/components/page/buttons';
import { EmptyState } from '@/components/page/empty-state';
import { Page, Panel } from '@/components/page/page';
import { Pagination, type Paginated } from '@/components/page/pagination';
import { StatusBadge, type StatusTone } from '@/components/page/status-badge';
import { MetricStrip } from '@/components/page/surface';
import { initials } from '@/lib/initials';
import { cn } from '@/lib/utils';
import { history, home } from '@/routes/commercial';
import { pdf as activityPdf } from '@/routes/commercial/activity';
import { ActivityPdfButton } from '@/components/reports/activity-pdf-button';

type Control = {
    hostess: string | null;
    presence: 'present' | 'late' | 'absent';
    rating: number | null;
};

type Visit = {
    uuid: string;
    site: string | null;
    city: string | null;
    day: string;
    month: string;
    date: string;
    from: string;
    to: string | null;
    status: 'in_progress' | 'completed' | 'incomplete';
    off_site: boolean;
    controls: Control[];
    inventory: { products: number; gaps: number } | null;
};

type Totals = {
    visits: number;
    completed: number;
    off_site: number;
    sheets: number;
    average_rating: number | null;
};

const STATUS: Record<Visit['status'], { tone: StatusTone; label: string }> = {
    in_progress: { tone: 'info', label: 'En cours' },
    completed: { tone: 'success', label: 'Terminée' },
    incomplete: { tone: 'warning', label: 'Non terminée' },
};

/** Durée entre deux heures « HH:MM » du même jour, ex. « 35 min » ou « 1 h 05 ». */
function duration(from: string, to: string | null): string | null {
    if (!to) return null;
    const [fh, fm] = from.split(':').map(Number);
    const [th, tm] = to.split(':').map(Number);
    const minutes = th * 60 + tm - (fh * 60 + fm);
    if (minutes < 0) return null;
    if (minutes < 60) return `${minutes} min`;

    return `${Math.floor(minutes / 60)} h ${String(minutes % 60).padStart(2, '0')}`;
}

/** Résultat d'une fiche, en pastille : initiales, puis note ou absence. */
function ControlChip({ control }: { control: Control }) {
    const absent = control.presence === 'absent';
    const low = !absent && (control.rating ?? 0) <= 2;

    return (
        <span
            className={cn(
                'inline-flex items-center gap-2 rounded-full py-1 pr-3 pl-1 text-xs ring-1 ring-inset',
                absent || low
                    ? 'bg-red-50 text-red-700 ring-red-600/15'
                    : control.presence === 'late'
                      ? 'bg-amber-50 text-amber-800 ring-amber-600/20'
                      : 'bg-slate-50 text-slate-700 ring-slate-200',
            )}
        >
            <span className="flex size-6 items-center justify-center rounded-full bg-white text-[10px] font-bold text-slate-600 ring-1 ring-slate-200">
                {initials(control.hostess)}
            </span>
            <span className="max-w-32 truncate font-medium">
                {control.hostess ?? '—'}
            </span>
            {absent ? (
                <span className="font-semibold">Absente</span>
            ) : (
                <span className="flex items-center font-semibold tabular-nums">
                    {control.rating} / 5
                    {control.presence === 'late' && (
                        <span className="ml-1 font-normal">· retard</span>
                    )}
                </span>
            )}
        </span>
    );
}

/** Visites passées du commercial. */
export default function CommercialVisits({
    visits,
    totals,
}: {
    visits: Paginated<Visit>;
    totals: Totals;
}) {
    return (
        <>
            <Head title="Mes visites" />
            <Page
                title="Mes visites"
                description="L’historique de vos passages en magasin et des fiches remplies."
                actions={
                    <div className="flex flex-wrap gap-2">
                        <ActivityPdfButton
                            url={(q) => activityPdf({ query: q }).url}
                            description="Vos passages en magasin, inventaires et bons de commande, en PDF."
                        />
                        <ActionLink href={home().url} icon={<MapPin />}>
                            Ma tournée
                        </ActionLink>
                    </div>
                }
            >
                <div className="flex flex-col gap-6">
                    <MetricStrip
                        items={[
                            {
                                label: 'Visites',
                                value: totals.visits,
                                sub: `${totals.completed} terminées`,
                            },
                            {
                                label: 'Fiches remplies',
                                value: totals.sheets,
                                sub: 'toutes visites confondues',
                            },
                            {
                                label: 'Note moyenne',
                                value:
                                    totals.average_rating === null ? (
                                        '—'
                                    ) : (
                                        <>
                                            {totals.average_rating
                                                .toString()
                                                .replace('.', ',')}
                                            <span className="text-sm font-medium text-slate-500">
                                                / 5
                                            </span>
                                        </>
                                    ),
                                sub: 'donnée aux hôtesses',
                            },
                            {
                                label: 'Hors site',
                                value: totals.off_site,
                                sub: 'position loin du magasin',
                            },
                        ]}
                    />

                    <Panel
                        title="Historique"
                        description="Les plus récentes en premier."
                    >
                        {visits.data.length === 0 ? (
                            <EmptyState
                                icon={History}
                                title="Aucune visite"
                                description="Démarrez une visite depuis votre tournée : elle apparaîtra ici."
                                action={
                                    <ActionLink
                                        href={home().url}
                                        icon={<MapPin />}
                                    >
                                        Ouvrir ma tournée
                                    </ActionLink>
                                }
                            />
                        ) : (
                            <ul className="divide-y divide-slate-100">
                                {visits.data.map((v) => {
                                    const length = duration(v.from, v.to);

                                    return (
                                        <li
                                            key={v.uuid}
                                            className="flex gap-4 px-5 py-4 transition-colors hover:bg-slate-50/60"
                                        >
                                            {/* Pavé date */}
                                            <div className="flex w-12 shrink-0 flex-col items-center justify-center self-start rounded-xl bg-green-50 py-1.5 ring-1 ring-green-600/10 ring-inset">
                                                <span className="text-lg leading-none font-bold text-motriks-deep tabular-nums">
                                                    {v.day}
                                                </span>
                                                <span className="mt-0.5 text-[10px] font-semibold tracking-wide text-motriks-deep/70 uppercase">
                                                    {v.month}
                                                </span>
                                            </div>

                                            <div className="min-w-0 flex-1">
                                                <div className="flex flex-wrap items-start justify-between gap-2">
                                                    <div className="min-w-0">
                                                        <p className="truncate text-sm font-semibold text-ink">
                                                            {v.site ?? '—'}
                                                        </p>
                                                        <p className="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-xs text-slate-500">
                                                            {v.city && (
                                                                <span>
                                                                    {v.city}
                                                                </span>
                                                            )}
                                                            <span className="flex items-center gap-1 tabular-nums">
                                                                <Clock3 className="size-3 text-slate-400" />
                                                                {v.from}
                                                                {v.to &&
                                                                    ` – ${v.to}`}
                                                                {length &&
                                                                    ` · ${length}`}
                                                            </span>
                                                        </p>
                                                    </div>
                                                    <span className="flex flex-wrap gap-1.5">
                                                        {v.off_site && (
                                                            <StatusBadge tone="warning">
                                                                Hors site
                                                            </StatusBadge>
                                                        )}
                                                        <StatusBadge
                                                            tone={
                                                                STATUS[v.status]
                                                                    .tone
                                                            }
                                                        >
                                                            {
                                                                STATUS[v.status]
                                                                    .label
                                                            }
                                                        </StatusBadge>
                                                    </span>
                                                </div>

                                                {v.controls.length > 0 ? (
                                                    <div className="mt-3 flex flex-wrap gap-2">
                                                        {v.controls.map(
                                                            (c, i) => (
                                                                <ControlChip
                                                                    key={i}
                                                                    control={c}
                                                                />
                                                            ),
                                                        )}
                                                    </div>
                                                ) : (
                                                    <p className="mt-2 text-xs text-slate-400">
                                                        Aucune fiche remplie
                                                    </p>
                                                )}
                                                {v.inventory && (
                                                    <p className="mt-2 text-xs text-slate-500">
                                                        Inventaire :{' '}
                                                        {v.inventory.products}{' '}
                                                        produit
                                                        {v.inventory.products >
                                                        1
                                                            ? 's'
                                                            : ''}
                                                        , {v.inventory.gaps}{' '}
                                                        écart
                                                        {v.inventory.gaps > 1
                                                            ? 's'
                                                            : ''}
                                                    </p>
                                                )}
                                            </div>
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                        <Pagination page={visits} />
                    </Panel>
                </div>
            </Page>
        </>
    );
}

CommercialVisits.layout = {
    breadcrumbs: [{ title: 'Mes visites', href: history().url }],
};
