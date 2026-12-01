import { Head, router } from '@inertiajs/react';
import { Boxes } from 'lucide-react';
import { ControlTabs } from '@/components/controls/control-tabs';
import { SelectInput, TextInput } from '@/components/page/form-fields';
import { QuietEmpty } from '@/components/page/list-kit';
import { Page } from '@/components/page/page';
import { Pagination, type Paginated } from '@/components/page/pagination';
import { StatusBadge } from '@/components/page/status-badge';
import { MetricStrip } from '@/components/page/surface';
import { formatNumber } from '@/lib/format';
import { cn } from '@/lib/utils';
import { index, inventories } from '@/routes/controls';

type Line = {
    id: number;
    product: string;
    unit: string | null;
    expected: number;
    counted: number;
    gap: number;
    applied: boolean;
    alarming: boolean;
};

type Count = {
    uuid: string;
    site: string | null;
    commercial: string | null;
    date: string;
    lines: Line[];
};

type Filters = {
    du: string;
    au: string;
    site: number | null;
    commercial: number | null;
    produit: string | null;
};

type Option = { id: number; name: string };

type Props = {
    counts: Paginated<Count>;
    filters: Filters;
    summary: {
        counts: number;
        lines: number;
        gaps: number;
        missing: number;
        missing_value: number;
    };
    by_product: { name: string; total: number; gap: number; amount: number }[];
    options: { sites: Option[]; commercials: Option[] };
};

const card =
    'overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-xs';

const signed = (n: number) =>
    n === 0 ? '0' : `${n > 0 ? '+' : '−'}${formatNumber(Math.abs(n))}`;

const gapColor = (n: number) =>
    n < 0 ? 'text-red-600' : n > 0 ? 'text-amber-700' : 'text-slate-500';

/** Inventaires des commerciaux : écarts par magasin et par produit. */
export default function Inventories({
    counts,
    filters,
    summary,
    by_product,
    options,
}: Props) {
    const apply = (next: Partial<Filters>) =>
        router.get(
            inventories().url,
            Object.fromEntries(
                Object.entries({ ...filters, ...next }).filter(
                    ([, v]) => v !== null && v !== '',
                ),
            ) as Record<string, string>,
            { preserveState: true, preserveScroll: true, replace: true },
        );
    const select = (
        key: 'site' | 'commercial',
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
            <Head title="Inventaires" />
            <Page
                title="Contrôles terrain"
                description="Ce que vos commerciaux ont compté en magasin. Le stock est corrigé automatiquement."
            >
                <div className="flex flex-col gap-6">
                    <ControlTabs />
                    <MetricStrip
                        items={[
                            {
                                label: 'Inventaires',
                                value: formatNumber(summary.counts),
                            },
                            {
                                label: 'Produits comptés',
                                value: formatNumber(summary.lines),
                            },
                            {
                                label: 'Unités manquantes',
                                value: formatNumber(summary.missing),
                            },
                            {
                                label: 'Valeur manquante',
                                value: `${formatNumber(summary.missing_value)} FCFA`,
                            },
                        ]}
                    />
                    <div className="grid gap-6 xl:grid-cols-[1fr_20rem] xl:items-start">
                        <section className={card}>
                            <div className="grid grid-cols-2 gap-3 border-b border-slate-100 p-4 max-sm:[&>*:nth-child(n+3)]:col-span-2">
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
                                    'commercial',
                                    'Tous les commerciaux',
                                    options.commercials,
                                )}
                            </div>
                            {counts.data.length === 0 ? (
                                <QuietEmpty
                                    icon={Boxes}
                                    title="Aucun inventaire"
                                >
                                    Aucun inventaire ne correspond à ces
                                    filtres.
                                </QuietEmpty>
                            ) : (
                                <ul className="divide-y divide-slate-100">
                                    {counts.data.map((c) => (
                                        <li
                                            key={c.uuid}
                                            className="p-4 sm:px-6"
                                        >
                                            <p className="text-sm font-semibold text-ink">
                                                {c.site}
                                            </p>
                                            <p className="text-xs text-slate-500">
                                                {c.date} · par {c.commercial}
                                            </p>
                                            <table className="mt-3 w-full text-sm tabular-nums">
                                                <thead>
                                                    <tr className="text-xs text-slate-500">
                                                        <th className="pb-1 text-left font-medium">
                                                            Produit
                                                        </th>
                                                        <th className="w-16 pb-1 text-right font-medium">
                                                            Attendu
                                                        </th>
                                                        <th className="w-16 pb-1 text-right font-medium">
                                                            Compté
                                                        </th>
                                                        <th className="w-14 pb-1 text-right font-medium">
                                                            Écart
                                                        </th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    {c.lines.map((l) => (
                                                        <tr
                                                            key={l.id}
                                                            className="border-t border-slate-100"
                                                        >
                                                            <td className="py-2 pr-2 break-words text-ink">
                                                                {l.product}
                                                                {!l.applied && (
                                                                    <span className="ml-2 inline-block">
                                                                        <StatusBadge tone="neutral">
                                                                            Recompté
                                                                            depuis
                                                                        </StatusBadge>
                                                                    </span>
                                                                )}
                                                            </td>
                                                            <td className="py-2 text-right text-slate-600">
                                                                {formatNumber(
                                                                    l.expected,
                                                                )}
                                                            </td>
                                                            <td className="py-2 text-right text-slate-600">
                                                                {formatNumber(
                                                                    l.counted,
                                                                )}
                                                            </td>
                                                            <td
                                                                className={cn(
                                                                    'py-2 text-right',
                                                                    gapColor(
                                                                        l.gap,
                                                                    ),
                                                                    l.alarming &&
                                                                        'font-semibold',
                                                                )}
                                                            >
                                                                {signed(l.gap)}
                                                            </td>
                                                        </tr>
                                                    ))}
                                                </tbody>
                                            </table>
                                        </li>
                                    ))}
                                </ul>
                            )}
                            <Pagination page={counts} />
                        </section>

                        <section className={card}>
                            <h2 className="border-b border-slate-100 px-5 py-4 text-sm font-semibold text-ink">
                                Par produit
                            </h2>
                            {by_product.length === 0 ? (
                                <p className="p-5 text-sm text-slate-500">
                                    Aucun produit compté sur la période.
                                </p>
                            ) : (
                                <ul className="max-h-[32rem] divide-y divide-slate-100 overflow-y-auto">
                                    {by_product.map((p) => (
                                        <li key={p.name}>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    apply({
                                                        produit:
                                                            filters.produit ===
                                                            p.name
                                                                ? null
                                                                : p.name,
                                                    })
                                                }
                                                aria-pressed={
                                                    filters.produit === p.name
                                                }
                                                className="flex w-full items-center justify-between gap-3 px-5 py-3 text-left hover:bg-slate-50 aria-pressed:bg-motriks-soft"
                                            >
                                                <span className="min-w-0">
                                                    <span className="block truncate text-sm font-medium text-ink">
                                                        {p.name}
                                                    </span>
                                                    <span className="text-xs text-slate-500 tabular-nums">
                                                        {p.total} comptage
                                                        {p.total > 1 ? 's' : ''}
                                                        {p.amount !== 0 &&
                                                            ` · ${signed(Math.round(p.amount))} FCFA`}
                                                    </span>
                                                </span>
                                                <span
                                                    className={cn(
                                                        'text-sm font-semibold tabular-nums',
                                                        gapColor(p.gap),
                                                    )}
                                                >
                                                    {signed(p.gap)}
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
        </>
    );
}

Inventories.layout = {
    breadcrumbs: [
        { title: 'Contrôles terrain', href: index().url },
        { title: 'Inventaires', href: inventories().url },
    ],
};
