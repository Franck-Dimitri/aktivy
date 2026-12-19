import { Head } from '@inertiajs/react';
import { Boxes, Search, Store } from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@/components/page/empty-state';
import { TextInput } from '@/components/page/form-fields';
import { Page, Panel } from '@/components/page/page';
import { StatusBadge, type StatusTone } from '@/components/page/status-badge';
import { MetricStrip } from '@/components/page/surface';
import {
    AddProductButton,
    StockItemActions,
    type CatalogueProduct,
    type StockEndpoints,
} from '@/components/stock/field-stock';
import { cn } from '@/lib/utils';
import { stock } from '@/routes/commercial';
import { destroy, restock, store, update } from '@/routes/commercial/stock';

type Product = {
    uuid: string;
    product_id: number;
    name: string;
    unit: string | null;
    price: number;
    stock: number;
    unsent: number | null;
    alert_threshold: number;
    critical_threshold: number;
    status: 'normal' | 'warning' | 'critical';
};

type Site = {
    id: number;
    uuid: string;
    name: string;
    city: string | null;
    type: string | null;
    products: Product[];
};

const endpoints: StockEndpoints = {
    update: (item) => update(item).url,
    destroy: (item) => destroy(item).url,
    restock: (item) => restock(item).url,
};

const STATUS: Record<Product['status'], { tone: StatusTone; label: string }> = {
    critical: { tone: 'danger', label: 'Critique' },
    warning: { tone: 'warning', label: 'Bas' },
    normal: { tone: 'success', label: 'Correct' },
};

/** Une ligne produit : stock actuel, niveau et menu de gestion. */
function ProductRow({
    product,
    canRestock,
}: {
    product: Product;
    canRestock: boolean;
}) {
    const status = STATUS[product.status];

    return (
        <li className="flex items-center gap-3 px-4 py-3.5 sm:px-5">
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
                    <span className="text-slate-300"> · </span>
                    alerte sous {product.alert_threshold}
                </p>
            </div>
            <StatusBadge tone={status.tone}>{status.label}</StatusBadge>
            <StockItemActions
                item={product}
                endpoints={endpoints}
                canRestock={canRestock}
            />
        </li>
    );
}

/** Stock des magasins du portefeuille du commercial : consultation et gestion. */
export default function CommercialStock({
    sites,
    catalogue,
    can_restock,
}: {
    sites: Site[];
    catalogue: CatalogueProduct[];
    can_restock: boolean;
}) {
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
                description="Le stock de vos points de vente : ajoutez un produit, corrigez une quantité, enregistrez un réassort. Les hôtesses du magasin le voient aussitôt."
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
                                    actions={
                                        <AddProductButton
                                            siteUuid={site.uuid}
                                            siteName={site.name}
                                            catalogue={catalogue}
                                            present={site.products.map(
                                                (p) => p.product_id,
                                            )}
                                            storeUrl={(site) => store(site).url}
                                        />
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
                                            description="Ce magasin n’a pas encore de produits en stock. Ajoutez-en avec « Ajouter un produit »."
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
                                                    canRestock={can_restock}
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
