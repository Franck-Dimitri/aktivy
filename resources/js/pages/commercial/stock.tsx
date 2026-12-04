import { Head, router } from '@inertiajs/react';
import { Boxes, PackagePlus, Search, Store } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { buttonClass } from '@/components/page/buttons';
import { EmptyState } from '@/components/page/empty-state';
import { TextInput } from '@/components/page/form-fields';
import { Page, Panel } from '@/components/page/page';
import { StatusBadge, type StatusTone } from '@/components/page/status-badge';
import { MetricStrip } from '@/components/page/surface';
import { cn } from '@/lib/utils';
import { stock } from '@/routes/commercial';
import { restock } from '@/routes/commercial/stock';

type Product = {
    uuid: string;
    name: string;
    unit: string | null;
    stock: number;
    status: 'normal' | 'warning' | 'critical';
};

type Site = {
    id: number;
    name: string;
    city: string | null;
    type: string | null;
    products: Product[];
};

const STATUS: Record<Product['status'], { tone: StatusTone; label: string }> = {
    critical: { tone: 'danger', label: 'Critique' },
    warning: { tone: 'warning', label: 'Bas' },
    normal: { tone: 'success', label: 'Correct' },
};

/** Une ligne produit : stock actuel et réassort en une saisie. */
function ProductRow({ product }: { product: Product }) {
    const [quantity, setQuantity] = useState('');
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const status = STATUS[product.status];

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const qty = Number(quantity);
        if (!Number.isInteger(qty) || qty < 1) {
            setError('Indiquez au moins une unité.');
            return;
        }
        setError(null);
        router.post(
            restock(product.uuid).url,
            { quantity: qty },
            {
                preserveScroll: true,
                onStart: () => setSaving(true),
                onFinish: () => setSaving(false),
                onSuccess: () => setQuantity(''),
                onError: (errors) =>
                    setError(
                        errors.quantity ??
                            Object.values(errors)[0] ??
                            'Réassort refusé.',
                    ),
            },
        );
    };

    return (
        <li className="flex flex-col gap-3 px-4 py-3.5 sm:flex-row sm:items-center sm:px-5">
            <div className="flex min-w-0 flex-1 items-center gap-3">
                <div className="min-w-0 flex-1">
                    <p className="truncate text-sm font-semibold text-ink">
                        {product.name}
                    </p>
                    <p className="mt-0.5 text-xs text-slate-500 tabular-nums">
                        En stock :{' '}
                        <span className="font-semibold text-ink">
                            {product.stock}
                        </span>{' '}
                        {product.unit}
                    </p>
                </div>
                <StatusBadge tone={status.tone}>{status.label}</StatusBadge>
            </div>

            <form
                onSubmit={submit}
                className="flex flex-col gap-1 sm:w-64 sm:shrink-0"
            >
                <div className="flex gap-2">
                    <input
                        type="number"
                        inputMode="numeric"
                        min={1}
                        step={1}
                        value={quantity}
                        onChange={(e) => setQuantity(e.target.value)}
                        placeholder="Quantité"
                        aria-label={`Quantité livrée de ${product.name}`}
                        className="h-10 min-w-0 flex-1 rounded-xl border border-slate-200 px-3 text-base tabular-nums focus-visible:ring-2 focus-visible:ring-motriks/40 focus-visible:outline-none sm:text-sm"
                    />
                    <button
                        type="submit"
                        disabled={saving}
                        className={cn(
                            buttonClass('primary', 'sm'),
                            'h-10 shrink-0 px-3.5',
                        )}
                    >
                        <PackagePlus />
                        {saving ? 'Envoi…' : 'Ajouter'}
                    </button>
                </div>
                {error && (
                    <p role="alert" className="text-xs text-red-600">
                        {error}
                    </p>
                )}
            </form>
        </li>
    );
}

/** Stock des magasins du portefeuille du commercial, et réassort. */
export default function CommercialStock({ sites }: { sites: Site[] }) {
    const [siteId, setSiteId] = useState<number | null>(sites[0]?.id ?? null);
    const [q, setQ] = useState('');
    const site = sites.find((s) => s.id === siteId) ?? sites[0];
    const all = sites.flatMap((s) => s.products);
    const low = (list: Product[]) =>
        list.filter((p) => p.status !== 'normal').length;
    const shown = (site?.products ?? []).filter((p) =>
        p.name.toLowerCase().includes(q.trim().toLowerCase()),
    );

    return (
        <>
            <Head title="Stock" />
            <Page
                title="Stock des magasins"
                description="Le stock de vos points de vente. Ajoutez ce que vous livrez : les hôtesses du magasin sont prévenues."
            >
                <div className="flex flex-col gap-6">
                    <MetricStrip
                        items={[
                            {
                                label: 'Magasins',
                                value: sites.length,
                                sub: 'dans mon portefeuille',
                            },
                            {
                                label: 'Produits suivis',
                                value: all.length,
                                sub: 'tous magasins',
                            },
                            {
                                label: 'Stocks bas',
                                value: all.filter((p) => p.status === 'warning')
                                    .length,
                                sub: 'sous le seuil d’alerte',
                            },
                            {
                                label: 'Critiques',
                                value: all.filter(
                                    (p) => p.status === 'critical',
                                ).length,
                                sub: 'à réapprovisionner vite',
                            },
                        ]}
                    />

                    {sites.length === 0 ? (
                        <Panel>
                            <EmptyState
                                icon={Store}
                                title="Aucun magasin"
                                description="Votre responsable doit vous affecter des points de vente."
                            />
                        </Panel>
                    ) : (
                        <>
                            {/* Choix du magasin : une ligne qui défile sur téléphone */}
                            <div
                                role="tablist"
                                aria-label="Magasin"
                                className="-mx-4 flex [scrollbar-width:none] gap-2 overflow-x-auto px-4 sm:mx-0 sm:flex-wrap sm:px-0 [&::-webkit-scrollbar]:hidden"
                            >
                                {sites.map((s) => {
                                    const active = s.id === site?.id;
                                    const alerts = low(s.products);

                                    return (
                                        <button
                                            key={s.id}
                                            type="button"
                                            role="tab"
                                            aria-selected={active}
                                            onClick={() => setSiteId(s.id)}
                                            className={cn(
                                                'inline-flex h-10 shrink-0 items-center gap-2 rounded-full border px-4 text-sm font-semibold whitespace-nowrap transition-colors focus-visible:ring-2 focus-visible:ring-motriks focus-visible:outline-none',
                                                active
                                                    ? 'border-motriks bg-motriks-soft text-motriks-deep'
                                                    : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50',
                                            )}
                                        >
                                            <Store className="size-4" />
                                            {s.name}
                                            {alerts > 0 && (
                                                <span className="rounded-full bg-red-100 px-1.5 text-xs text-red-700 tabular-nums">
                                                    {alerts}
                                                </span>
                                            )}
                                        </button>
                                    );
                                })}
                            </div>

                            {site && (
                                <Panel
                                    title={site.name}
                                    description={
                                        [site.type, site.city]
                                            .filter(Boolean)
                                            .join(' · ') || undefined
                                    }
                                >
                                    {site.products.length > 6 && (
                                        <div className="border-b border-slate-100 px-4 py-3 sm:px-5">
                                            <TextInput
                                                icon={Search}
                                                value={q}
                                                onChange={(e) =>
                                                    setQ(e.target.value)
                                                }
                                                placeholder="Rechercher un produit"
                                                aria-label="Rechercher un produit"
                                            />
                                        </div>
                                    )}
                                    {site.products.length === 0 ? (
                                        <EmptyState
                                            icon={Boxes}
                                            title="Aucun produit"
                                            description="Ce magasin n’a pas encore de produits en stock. Votre gérant les ajoute depuis la fiche du site."
                                        />
                                    ) : shown.length === 0 ? (
                                        <p className="px-5 py-6 text-center text-sm text-slate-500">
                                            Aucun produit ne correspond.
                                        </p>
                                    ) : (
                                        <ul className="divide-y divide-slate-100">
                                            {shown.map((p) => (
                                                <ProductRow
                                                    key={p.uuid}
                                                    product={p}
                                                />
                                            ))}
                                        </ul>
                                    )}
                                </Panel>
                            )}
                        </>
                    )}
                </div>
            </Page>
        </>
    );
}

CommercialStock.layout = {
    breadcrumbs: [{ title: 'Stock', href: stock().url }],
};
