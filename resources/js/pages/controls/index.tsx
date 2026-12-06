import { Head, router } from '@inertiajs/react';
import { Camera, ClipboardCheck } from 'lucide-react';
import { useState } from 'react';
import { ControlTabs } from '@/components/controls/control-tabs';
import { buttonClass } from '@/components/page/buttons';
import { SelectInput, TextInput } from '@/components/page/form-fields';
import { QuietEmpty } from '@/components/page/list-kit';
import { Page } from '@/components/page/page';
import { Pagination, type Paginated } from '@/components/page/pagination';
import { StatusBadge } from '@/components/page/status-badge';
import { MetricStrip } from '@/components/page/surface';
import { Stars } from '@/components/stars';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { index } from '@/routes/controls';

type Control = {
    uuid: string;
    hostess: string | null;
    site: string | null;
    commercial: string | null;
    date: string;
    presence: 'present' | 'late' | 'absent';
    outfit_ok: boolean | null;
    shelf_ok: boolean | null;
    rating: number | null;
    comment: string | null;
    photo: string | null;
    off_site: boolean;
};

type Filters = {
    du: string;
    au: string;
    site: number | null;
    hotesse: number | null;
    commercial: number | null;
    constat: string | null;
};

type Option = { id: number; name: string };

type Props = {
    controls: Paginated<Control>;
    filters: Filters;
    summary: {
        visits: number;
        controls: number;
        rating: number | null;
        absent: number;
        late: number;
    };
    by_hostess: {
        id: number;
        name: string;
        total: number;
        rating: number | null;
        absent: number;
    }[];
    options: { sites: Option[]; hostesses: Option[]; commercials: Option[] };
};

const card =
    'overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-xs';
const decimal = (n: number) => n.toLocaleString('fr-FR');

/** Contrôles des commerciaux : notes, absences, photos. */
export default function Controls({
    controls,
    filters,
    summary,
    by_hostess,
    options,
}: Props) {
    const [photo, setPhoto] = useState<Control | null>(null);
    const apply = (next: Partial<Filters>) =>
        router.get(
            index().url,
            Object.fromEntries(
                Object.entries({ ...filters, ...next }).filter(
                    ([, v]) => v !== null && v !== '',
                ),
            ) as Record<string, string>,
            { preserveState: true, preserveScroll: true, replace: true },
        );
    const select = (
        key: 'site' | 'hotesse' | 'commercial',
        label: string,
        list: Option[],
    ) => (
        <SelectInput
            aria-label={label}
            value={filters[key] ?? ''}
            onChange={(e) =>
                apply({ [key]: e.target.value ? Number(e.target.value) : null })
            }
            className="h-10"
        >
            <option value="">{label}</option>
            {list.map((o) => (
                <option key={o.id} value={o.id}>
                    {o.name}
                </option>
            ))}
        </SelectInput>
    );

    return (
        <>
            <Head title="Contrôles terrain" />
            <Page
                title="Contrôles terrain"
                description="Ce que vos commerciaux ont constaté en magasin."
            >
                <div className="flex flex-col gap-6">
                    <ControlTabs />
                    <MetricStrip
                        items={[
                            { label: 'Visites', value: String(summary.visits) },
                            {
                                label: 'Note moyenne',
                                value:
                                    summary.rating !== null
                                        ? `${decimal(summary.rating)} / 5`
                                        : '—',
                            },
                            {
                                label: 'Absences constatées',
                                value: String(summary.absent),
                            },
                            { label: 'Retards', value: String(summary.late) },
                        ]}
                    />
                    <div className="grid gap-6 xl:grid-cols-[1fr_20rem] xl:items-start">
                        <section className={card}>
                            <div className="grid grid-cols-2 gap-3 border-b border-slate-100 p-4 lg:grid-cols-3 max-sm:[&>*:nth-child(n+3)]:col-span-2">
                                <TextInput
                                    type="date"
                                    aria-label="Du"
                                    value={filters.du}
                                    max={filters.au}
                                    onChange={(e) =>
                                        apply({ du: e.target.value })
                                    }
                                    className="h-10"
                                />
                                <TextInput
                                    type="date"
                                    aria-label="Au"
                                    value={filters.au}
                                    min={filters.du}
                                    onChange={(e) =>
                                        apply({ au: e.target.value })
                                    }
                                    className="h-10"
                                />
                                {select(
                                    'site',
                                    'Tous les magasins',
                                    options.sites,
                                )}
                                {select(
                                    'hotesse',
                                    'Toutes les hôtesses',
                                    options.hostesses,
                                )}
                                {select(
                                    'commercial',
                                    'Tous les commerciaux',
                                    options.commercials,
                                )}
                                <SelectInput
                                    aria-label="Constat"
                                    value={filters.constat ?? ''}
                                    onChange={(e) =>
                                        apply({
                                            constat: e.target.value || null,
                                        })
                                    }
                                    className="h-10"
                                >
                                    <option value="">Tous les constats</option>
                                    <option value="absent">Absentes</option>
                                    <option value="late">En retard</option>
                                    <option value="low">Notes basses</option>
                                </SelectInput>
                            </div>
                            {controls.data.length === 0 ? (
                                <QuietEmpty
                                    icon={ClipboardCheck}
                                    title="Aucun contrôle"
                                >
                                    Aucune fiche ne correspond à ces filtres.
                                </QuietEmpty>
                            ) : (
                                <ul className="divide-y divide-slate-100">
                                    {controls.data.map((c) => (
                                        <li
                                            key={c.uuid}
                                            className="flex flex-col gap-2 p-4 sm:px-6"
                                        >
                                            <div className="flex flex-wrap items-center justify-between gap-2">
                                                <p className="min-w-0 text-sm font-semibold break-words text-ink">
                                                    {c.hostess}
                                                </p>
                                                <span className="flex flex-wrap items-center gap-1.5">
                                                    {c.off_site && (
                                                        <StatusBadge tone="warning">
                                                            Commercial hors site
                                                        </StatusBadge>
                                                    )}
                                                    {c.presence !==
                                                        'present' && (
                                                        <StatusBadge
                                                            tone={
                                                                c.presence ===
                                                                'absent'
                                                                    ? 'danger'
                                                                    : 'warning'
                                                            }
                                                        >
                                                            {c.presence ===
                                                            'absent'
                                                                ? 'Absente'
                                                                : 'En retard'}
                                                        </StatusBadge>
                                                    )}
                                                    {c.rating !== null && (
                                                        <Stars
                                                            value={c.rating}
                                                        />
                                                    )}
                                                </span>
                                            </div>
                                            <p className="text-xs break-words text-slate-500">
                                                {c.site} · {c.date} · par{' '}
                                                {c.commercial}
                                            </p>
                                            {c.presence !== 'absent' && (
                                                <p className="text-sm text-slate-600">
                                                    Tenue{' '}
                                                    {c.outfit_ok
                                                        ? 'correcte'
                                                        : 'non correcte'}
                                                    , rayon{' '}
                                                    {c.shelf_ok
                                                        ? 'bien tenu'
                                                        : 'mal tenu'}
                                                    .
                                                </p>
                                            )}
                                            {c.comment && (
                                                <p className="text-sm break-words text-ink">
                                                    {c.comment}
                                                </p>
                                            )}
                                            {c.photo && (
                                                <button
                                                    type="button"
                                                    onClick={() => setPhoto(c)}
                                                    className={`${buttonClass('secondary', 'sm')} self-start`}
                                                >
                                                    <Camera />
                                                    Voir la photo
                                                </button>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            )}
                            <Pagination page={controls} />
                        </section>

                        <section className={card}>
                            <h2 className="border-b border-slate-100 px-5 py-4 text-sm font-semibold text-ink">
                                Par hôtesse
                            </h2>
                            {by_hostess.length === 0 ? (
                                <p className="p-5 text-sm text-slate-500">
                                    Aucune note sur la période.
                                </p>
                            ) : (
                                <ul className="max-h-[32rem] divide-y divide-slate-100 overflow-y-auto">
                                    {by_hostess.map((h) => (
                                        <li key={h.id}>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    apply({
                                                        hotesse:
                                                            filters.hotesse ===
                                                            h.id
                                                                ? null
                                                                : h.id,
                                                    })
                                                }
                                                aria-pressed={
                                                    filters.hotesse === h.id
                                                }
                                                className="flex w-full items-center justify-between gap-3 px-5 py-3 text-left hover:bg-slate-50 aria-pressed:bg-motriks-soft"
                                            >
                                                <span className="min-w-0">
                                                    <span className="block truncate text-sm font-medium text-ink">
                                                        {h.name}
                                                    </span>
                                                    <span className="text-xs text-slate-500">
                                                        {h.total} contrôle
                                                        {h.total > 1 ? 's' : ''}
                                                        {h.absent > 0
                                                            ? ` · ${h.absent} absence${h.absent > 1 ? 's' : ''}`
                                                            : ''}
                                                    </span>
                                                </span>
                                                <span className="shrink-0 text-sm font-semibold text-ink tabular-nums">
                                                    {h.rating !== null
                                                        ? `${decimal(h.rating)} / 5`
                                                        : '—'}
                                                </span>
                                            </button>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </section>
                    </div>
                </div>
            </Page>

            <Dialog
                open={photo !== null}
                onOpenChange={(open) => !open && setPhoto(null)}
            >
                <DialogContent className="sm:max-w-2xl">
                    <DialogTitle>{photo?.site}</DialogTitle>
                    <DialogDescription>
                        {photo?.hostess}, {photo?.date}
                    </DialogDescription>
                    {photo?.photo && (
                        <img
                            src={photo.photo}
                            alt={`Rayon de ${photo.site}`}
                            className="max-h-[70dvh] w-full rounded-xl object-contain"
                        />
                    )}
                </DialogContent>
            </Dialog>
        </>
    );
}

Controls.layout = {
    breadcrumbs: [{ title: 'Contrôles terrain', href: index().url }],
};
