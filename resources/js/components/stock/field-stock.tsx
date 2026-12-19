import { router } from '@inertiajs/react';
import {
    MoreHorizontal,
    PackageMinus,
    PackagePlus,
    PencilLine,
    Plus,
    Trash2,
} from 'lucide-react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { toast } from 'sonner';
import { buttonClass } from '@/components/page/buttons';
import { useDeleteDialog } from '@/components/page/confirm-dialog';
import { Modal } from '@/components/page/modal';
import { ModalFooter } from '@/components/sites/show/ui';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useStockCount } from '@/components/stock/use-stock-count';
import { cn } from '@/lib/utils';

/*
 * Gestion du stock depuis le terrain : corriger une quantité et réassort (hôtesse, commercial) ; ajouter un
 * produit du catalogue ou un nouveau, retirer (commercial). Les adresses viennent de la page (routes terrain ou commercial) ;
 * le serveur vérifie les droits et prévient les hôtesses du site, dont l'écran se met à jour aussitôt.
 */

export type StockEndpoints = {
    update: (inventoryUuid: string) => string;
    /** Absent : pas de retrait possible (hôtesse). */
    destroy?: (inventoryUuid: string) => string;
    restock: (inventoryUuid: string) => string;
};

export type StockItem = {
    uuid: string;
    product_id: number;
    name: string;
    unit: string | null;
    stock: number;
    /** Ventes du jour pas encore envoyées ; null si aucun rapport n'est ouvert pour ce produit. */
    unsent: number | null;
};

export type CatalogueProduct = {
    id: number;
    name: string;
    unit: string | null;
    price: number;
};

const UNITS = [
    'pièce',
    'carton',
    'paquet',
    'bouteille',
    'boîte',
    'sachet',
    'tube',
    'kg',
    'litre',
];

const fieldClass =
    'h-11 w-full rounded-xl border border-slate-200 bg-white px-3 text-base tabular-nums focus-visible:ring-2 focus-visible:ring-motriks/40 focus-visible:outline-none sm:text-sm';

function Field({
    label,
    hint,
    error,
    children,
}: {
    label: string;
    hint?: string;
    error?: string;
    children: ReactNode;
}) {
    return (
        <label className="block">
            <span className="mb-1.5 block text-sm font-semibold text-ink">
                {label}
                {hint && (
                    <span className="ml-1 font-normal text-slate-500">
                        {hint}
                    </span>
                )}
            </span>
            {children}
            {error && (
                <span role="alert" className="mt-1 block text-xs text-red-600">
                    {error}
                </span>
            )}
        </label>
    );
}

/** Envoie au serveur avec les retours habituels (toast d'erreur, fermeture si succès). */
function send(
    method: 'post' | 'patch',
    url: string,
    data: Record<string, unknown>,
    setSaving: (v: boolean) => void,
    setErrors: (e: Record<string, string>) => void,
    onDone: () => void,
) {
    router[method](url, data as never, {
        preserveScroll: true,
        onStart: () => setSaving(true),
        onFinish: () => setSaving(false),
        onSuccess: () => onDone(),
        onError: (errors) => setErrors(errors as Record<string, string>),
    });
}

/* ───────────────────────── Ajouter un produit ───────────────────────── */

function AddProductModal({
    siteUuid,
    siteName,
    catalogue,
    present,
    storeUrl,
    onClose,
}: {
    siteUuid: string;
    siteName: string;
    catalogue: CatalogueProduct[];
    present: number[];
    storeUrl: (siteUuid: string) => string;
    onClose: () => void;
}) {
    const available = catalogue.filter((p) => !present.includes(p.id));
    const [mode, setMode] = useState<'existing' | 'new'>(
        available.length > 0 ? 'existing' : 'new',
    );
    const [productId, setProductId] = useState('');
    const [name, setName] = useState('');
    const [unit, setUnit] = useState('pièce');
    const [price, setPrice] = useState('');
    const [stock, setStock] = useState('');
    const [saving, setSaving] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const submit = (e: FormEvent) => {
        e.preventDefault();
        send(
            'post',
            storeUrl(siteUuid),
            {
                mode,
                product_id: mode === 'existing' ? productId : null,
                name: mode === 'new' ? name : null,
                unit: mode === 'new' ? unit : null,
                price: mode === 'new' && price !== '' ? price : null,
                current_stock: stock === '' ? 0 : stock,
            },
            setSaving,
            setErrors,
            onClose,
        );
    };

    return (
        <Modal
            onClose={() => !saving && onClose()}
            title="Ajouter un produit"
            description={`Au stock de ${siteName}.`}
            icon={<PackagePlus />}
        >
            <form onSubmit={submit} className="flex min-h-0 flex-1 flex-col">
                <div className="flex flex-1 flex-col gap-5 overflow-y-auto px-6 py-5">
                    <div
                        role="group"
                        aria-label="Type de produit"
                        className="grid grid-cols-2 rounded-xl bg-slate-100 p-1"
                    >
                        {(
                            [
                                ['existing', 'Du catalogue'],
                                ['new', 'Nouveau produit'],
                            ] as const
                        ).map(([value, label]) => (
                            <button
                                key={value}
                                type="button"
                                aria-pressed={mode === value}
                                onClick={() => setMode(value)}
                                className={cn(
                                    'h-9 rounded-lg text-sm font-semibold transition-all focus-visible:ring-2 focus-visible:ring-motriks focus-visible:outline-none',
                                    mode === value
                                        ? 'bg-white text-ink shadow-sm'
                                        : 'text-slate-500 hover:text-slate-800',
                                )}
                            >
                                {label}
                            </button>
                        ))}
                    </div>

                    {mode === 'existing' ? (
                        available.length === 0 ? (
                            <p className="rounded-xl bg-slate-50 px-4 py-3 text-sm text-slate-500">
                                Tous les produits du catalogue sont déjà dans ce
                                magasin. Créez un nouveau produit.
                            </p>
                        ) : (
                            <Field label="Produit" error={errors.product_id}>
                                <select
                                    value={productId}
                                    onChange={(e) =>
                                        setProductId(e.target.value)
                                    }
                                    className={fieldClass}
                                    required
                                >
                                    <option value="">
                                        Choisir un produit…
                                    </option>
                                    {available.map((p) => (
                                        <option key={p.id} value={p.id}>
                                            {p.name}
                                            {p.unit ? ` · ${p.unit}` : ''}
                                        </option>
                                    ))}
                                </select>
                            </Field>
                        )
                    ) : (
                        <>
                            <Field label="Nom du produit" error={errors.name}>
                                <input
                                    value={name}
                                    onChange={(e) => setName(e.target.value)}
                                    maxLength={255}
                                    placeholder="Ex. : Savon Lux 90 g"
                                    className={fieldClass}
                                    required
                                />
                            </Field>
                            <div className="grid grid-cols-1 gap-4 min-[380px]:grid-cols-2">
                                <Field label="Unité" error={errors.unit}>
                                    <select
                                        value={unit}
                                        onChange={(e) =>
                                            setUnit(e.target.value)
                                        }
                                        className={fieldClass}
                                    >
                                        {UNITS.map((u) => (
                                            <option key={u} value={u}>
                                                {u}
                                            </option>
                                        ))}
                                    </select>
                                </Field>
                                <Field
                                    label="Prix"
                                    hint="(FCFA, facultatif)"
                                    error={errors.price}
                                >
                                    <input
                                        type="number"
                                        inputMode="numeric"
                                        min={0}
                                        value={price}
                                        onChange={(e) =>
                                            setPrice(e.target.value)
                                        }
                                        className={fieldClass}
                                    />
                                </Field>
                            </div>
                        </>
                    )}

                    <Field
                        label="Stock de départ"
                        hint="(unités présentes en magasin)"
                        error={errors.current_stock}
                    >
                        <input
                            type="number"
                            inputMode="numeric"
                            min={0}
                            value={stock}
                            onChange={(e) => setStock(e.target.value)}
                            placeholder="0"
                            className={fieldClass}
                        />
                    </Field>
                </div>
                <ModalFooter
                    onCancel={onClose}
                    saving={saving}
                    submitLabel="Ajouter au stock"
                    savingLabel="Ajout…"
                />
            </form>
        </Modal>
    );
}

/** Bouton « Ajouter un produit » et sa fenêtre. */
export function AddProductButton({
    siteUuid,
    siteName,
    catalogue,
    present,
    storeUrl,
    className,
}: {
    siteUuid: string;
    siteName: string;
    catalogue: CatalogueProduct[];
    present: number[];
    storeUrl: (siteUuid: string) => string;
    className?: string;
}) {
    const [open, setOpen] = useState(false);

    return (
        <>
            <button
                type="button"
                onClick={() => setOpen(true)}
                className={cn(buttonClass('primary', 'sm'), 'h-10', className)}
            >
                <Plus />
                Ajouter un produit
            </button>
            {open && (
                <AddProductModal
                    siteUuid={siteUuid}
                    siteName={siteName}
                    catalogue={catalogue}
                    present={present}
                    storeUrl={storeUrl}
                    onClose={() => setOpen(false)}
                />
            )}
        </>
    );
}

/* ───────────────────────── Corriger / réassort ───────────────────────── */

function QuantityModal({
    item,
    kind,
    endpoints,
    onClose,
}: {
    item: StockItem;
    kind: 'adjust' | 'restock';
    endpoints: StockEndpoints;
    onClose: () => void;
}) {
    const restock = kind === 'restock';
    const [quantity, setQuantity] = useState('');
    const stockCount = useStockCount(item.stock, item.unsent);
    const value = restock ? quantity : stockCount.count;
    const setValue = restock ? setQuantity : stockCount.setCount;
    const [notes, setNotes] = useState('');
    const [saving, setSaving] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const n = Number(value);
    const after = restock
        ? item.stock + (Number.isFinite(n) ? n : 0)
        : stockCount.total;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        send(
            restock ? 'post' : 'patch',
            restock
                ? endpoints.restock(item.uuid)
                : endpoints.update(item.uuid),
            restock
                ? { quantity: value, notes: notes || null }
                : {
                      current_stock: value,
                      unsent_units: stockCount.soldUnits,
                      notes: notes || null,
                  },
            setSaving,
            setErrors,
            () => {
                toast.success(
                    restock ? 'Réassort enregistré' : 'Stock corrigé',
                );
                onClose();
            },
        );
    };

    return (
        <Modal
            onClose={() => !saving && onClose()}
            title={restock ? 'Réassort' : 'Corriger le stock'}
            description={`${item.name} · en stock : ${item.stock} ${item.unit ?? ''}`}
            icon={restock ? <PackagePlus /> : <PencilLine />}
        >
            <form onSubmit={submit} className="flex min-h-0 flex-1 flex-col">
                <div className="flex flex-1 flex-col gap-5 overflow-y-auto px-6 py-5">
                    <Field
                        label={
                            restock
                                ? 'Quantité reçue'
                                : 'Quantité comptée en rayon'
                        }
                        error={errors.quantity ?? errors.current_stock}
                    >
                        <input
                            type="number"
                            inputMode="numeric"
                            min={restock ? 1 : 0}
                            value={value}
                            onChange={(e) => setValue(e.target.value)}
                            autoFocus
                            className={fieldClass}
                            required
                        />
                    </Field>
                    {!restock && stockCount.onShift && (
                        <>
                            <Field
                                label="Déjà vendu aujourd’hui"
                                hint="(rapport pas encore envoyé, packs compris)"
                                error={errors.unsent_units}
                            >
                                <input
                                    type="number"
                                    inputMode="numeric"
                                    min={0}
                                    value={stockCount.sold}
                                    onChange={(e) =>
                                        stockCount.setSold(e.target.value)
                                    }
                                    className={fieldClass}
                                    required
                                />
                            </Field>
                            <p className="rounded-xl bg-amber-50 px-4 py-3 text-xs leading-relaxed text-amber-800 ring-1 ring-amber-600/15">
                                Vérifiez ce nombre : ces ventes sortiront du
                                stock à l’envoi du rapport. Si vous en oubliez,
                                elles seront comptées deux fois.
                            </p>
                        </>
                    )}
                    {value !== '' && Number.isFinite(after) && (
                        <p className="rounded-xl bg-slate-50 px-4 py-3 text-sm text-slate-600 ring-1 ring-slate-100">
                            Stock après {restock ? 'réassort' : 'correction'} :{' '}
                            <span className="font-semibold text-ink tabular-nums">
                                {after} {item.unit}
                            </span>
                            {!restock && stockCount.soldUnits > 0 && (
                                <>, puis {value} à l’envoi du rapport</>
                            )}
                        </p>
                    )}
                    <Field
                        label="Note"
                        hint="(facultatif)"
                        error={errors.notes}
                    >
                        <input
                            value={notes}
                            onChange={(e) => setNotes(e.target.value)}
                            maxLength={500}
                            placeholder={
                                restock
                                    ? 'Ex. : livraison du dépôt'
                                    : 'Ex. : produits abîmés, recomptage'
                            }
                            className={fieldClass}
                        />
                    </Field>
                </div>
                <ModalFooter
                    onCancel={onClose}
                    saving={saving}
                    submitLabel={restock ? 'Ajouter au stock' : 'Corriger'}
                    savingLabel="Enregistrement…"
                />
            </form>
        </Modal>
    );
}

/** Menu « ⋯ » d'un produit : réassort, correction, retrait. */
export function StockItemActions({
    item,
    endpoints,
    canRestock,
}: {
    item: StockItem;
    endpoints: StockEndpoints;
    canRestock: boolean;
}) {
    const [modal, setModal] = useState<'adjust' | 'restock' | null>(null);
    const { ask, dialog } = useDeleteDialog<StockItem>({
        getUrl: (i) => endpoints.destroy?.(i.uuid) ?? '',
        getTitle: (i) => `Retirer ${i.name} ?`,
        getDescription: () =>
            'Le produit quitte le stock de ce magasin. Impossible s’il figure déjà dans un rapport (en cours ou envoyé) : mettez alors son stock à 0.',
        getSuccessMessage: (i) => `${i.name} retiré du stock.`,
        confirmLabel: 'Retirer',
        icon: PackageMinus,
    });

    return (
        <>
            <DropdownMenu modal={false}>
                <DropdownMenuTrigger asChild>
                    <button
                        type="button"
                        aria-label={`Gérer ${item.name}`}
                        className="flex size-10 shrink-0 items-center justify-center rounded-xl text-slate-500 transition-colors hover:bg-slate-100 hover:text-ink focus-visible:ring-2 focus-visible:ring-motriks focus-visible:outline-none"
                    >
                        <MoreHorizontal className="size-5" />
                    </button>
                </DropdownMenuTrigger>
                <DropdownMenuContent
                    align="end"
                    className="w-56 rounded-xl p-1.5"
                >
                    {canRestock && (
                        <DropdownMenuItem
                            className="cursor-pointer rounded-lg"
                            onSelect={() => setModal('restock')}
                        >
                            <PackagePlus className="mr-2 size-4" />
                            Réassort
                        </DropdownMenuItem>
                    )}
                    <DropdownMenuItem
                        className="cursor-pointer rounded-lg"
                        onSelect={() => setModal('adjust')}
                    >
                        <PencilLine className="mr-2 size-4" />
                        Corriger la quantité
                    </DropdownMenuItem>
                    {endpoints.destroy && (
                        <>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem
                                className="cursor-pointer rounded-lg text-red-600 focus:bg-red-50 focus:text-red-600"
                                onSelect={() => ask(item)}
                            >
                                <Trash2 className="mr-2 size-4" />
                                Retirer du magasin
                            </DropdownMenuItem>
                        </>
                    )}
                </DropdownMenuContent>
            </DropdownMenu>
            {modal && (
                <QuantityModal
                    item={item}
                    kind={modal}
                    endpoints={endpoints}
                    onClose={() => setModal(null)}
                />
            )}
            {dialog}
        </>
    );
}
