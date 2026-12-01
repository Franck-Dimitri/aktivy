import { Head } from '@inertiajs/react';
import { History } from 'lucide-react';
import { QuietEmpty } from '@/components/page/list-kit';
import { Page } from '@/components/page/page';
import { Pagination, type Paginated } from '@/components/page/pagination';
import { StatusBadge } from '@/components/page/status-badge';
import { history } from '@/routes/commercial';

type Visit = {
    uuid: string;
    site: string | null;
    date: string;
    from: string;
    to: string | null;
    status: 'in_progress' | 'completed' | 'incomplete';
    off_site: boolean;
    controls: {
        hostess: string | null;
        presence: 'present' | 'late' | 'absent';
        rating: number | null;
    }[];
    inventory: { products: number; gaps: number } | null;
};

/** Visites passées du commercial. */
export default function CommercialVisits({
    visits,
}: {
    visits: Paginated<Visit>;
}) {
    return (
        <>
            <Head title="Mes visites" />
            <Page title="Mes visites" description="Vos passages en magasin.">
                <section className="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-xs">
                    {visits.data.length === 0 ? (
                        <QuietEmpty icon={History} title="Aucune visite">
                            Vos visites apparaîtront ici.
                        </QuietEmpty>
                    ) : (
                        <ul className="divide-y divide-slate-100">
                            {visits.data.map((v) => (
                                <li key={v.uuid} className="p-4 sm:px-6">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <p className="text-sm font-semibold text-ink">
                                            {v.site}
                                        </p>
                                        <span className="flex gap-1.5">
                                            {v.off_site && (
                                                <StatusBadge tone="warning">
                                                    Hors site
                                                </StatusBadge>
                                            )}
                                            {v.status !== 'completed' && (
                                                <StatusBadge tone="neutral">
                                                    {v.status === 'in_progress'
                                                        ? 'En cours'
                                                        : 'Non terminée'}
                                                </StatusBadge>
                                            )}
                                        </span>
                                    </div>
                                    <p className="text-xs text-slate-500 tabular-nums">
                                        {v.date}, {v.from}
                                        {v.to ? ` à ${v.to}` : ''}
                                    </p>
                                    {v.controls.length > 0 && (
                                        <p className="mt-1.5 text-sm text-slate-600">
                                            {v.controls
                                                .map(
                                                    (c) =>
                                                        `${c.hostess} : ${c.presence === 'absent' ? 'absente' : `${c.rating}/5${c.presence === 'late' ? ', en retard' : ''}`}`,
                                                )
                                                .join(' · ')}
                                        </p>
                                    )}
                                    {v.inventory && (
                                        <p className="mt-1.5 text-sm text-slate-600">
                                            Inventaire : {v.inventory.products}{' '}
                                            produit
                                            {v.inventory.products > 1
                                                ? 's'
                                                : ''}
                                            , {v.inventory.gaps} écart
                                            {v.inventory.gaps > 1 ? 's' : ''}
                                        </p>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                    <Pagination page={visits} />
                </section>
            </Page>
        </>
    );
}

CommercialVisits.layout = {
    breadcrumbs: [{ title: 'Mes visites', href: history().url }],
};
