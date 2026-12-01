import { Head } from '@inertiajs/react';
import { Star } from 'lucide-react';
import { QuietEmpty } from '@/components/page/list-kit';
import { Page } from '@/components/page/page';
import { Pagination, type Paginated } from '@/components/page/pagination';
import { StatusBadge } from '@/components/page/status-badge';
import { Stars } from '@/components/stars';
import { controls as controlsRoute } from '@/routes/terrain';

type Control = {
    uuid: string;
    date: string;
    site: string | null;
    commercial: string | null;
    presence: 'present' | 'late' | 'absent';
    rating: number | null;
};

/** Notes de contrôle de l'hôtesse. */
export default function MyControls({
    average,
    controls,
}: {
    average: number | null;
    controls: Paginated<Control>;
}) {
    return (
        <>
            <Head title="Mes contrôles" />
            <Page
                title="Mes contrôles"
                description={
                    average !== null
                        ? `Votre note moyenne : ${average.toLocaleString('fr-FR')} sur 5.`
                        : 'Vos notes après le passage d’un commercial.'
                }
            >
                <section className="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-xs">
                    {controls.data.length === 0 ? (
                        <QuietEmpty icon={Star} title="Aucun contrôle">
                            Vos notes apparaîtront ici.
                        </QuietEmpty>
                    ) : (
                        <ul className="divide-y divide-slate-100">
                            {controls.data.map((c) => (
                                <li
                                    key={c.uuid}
                                    className="flex items-center justify-between gap-3 p-4 sm:px-6"
                                >
                                    <div className="min-w-0">
                                        <p className="truncate text-sm font-semibold text-ink">
                                            {c.site}
                                        </p>
                                        <p className="text-xs text-slate-500">
                                            {[c.date, c.commercial]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </p>
                                    </div>
                                    <div className="flex shrink-0 flex-col items-end gap-1">
                                        {c.rating !== null && (
                                            <Stars value={c.rating} />
                                        )}
                                        {c.presence !== 'present' && (
                                            <StatusBadge
                                                tone={
                                                    c.presence === 'absent'
                                                        ? 'danger'
                                                        : 'warning'
                                                }
                                            >
                                                {c.presence === 'absent'
                                                    ? 'Absente'
                                                    : 'En retard'}
                                            </StatusBadge>
                                        )}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                    <Pagination page={controls} />
                </section>
            </Page>
        </>
    );
}

MyControls.layout = {
    breadcrumbs: [{ title: 'Mes contrôles', href: controlsRoute().url }],
};
