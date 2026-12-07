import { Boxes, Search } from 'lucide-react';
import { useEffect, useState, type FormEvent } from 'react';
import { TextInput } from '@/components/page/form-fields';
import { Modal } from '@/components/page/modal';
import { ModalFooter } from '@/components/sites/show/ui';
import { newUuid } from '@/lib/outbox';

export type CountProduct = {
    id: number;
    name: string;
    unit: string | null;
    /** Déjà vendu aujourd'hui, saisi dans un rapport pas encore envoyé */
    sold: number;
};

type Entry = { counted?: string; sold?: string };

const keyOf = (visit: string) => `motriks:inventaire:${visit}`;

/** Saisie gardée sur le téléphone : un comptage interrompu se reprend où il en était. */
function readDraft(visit: string): Record<number, Entry> {
    try {
        return JSON.parse(localStorage.getItem(keyOf(visit)) ?? '{}');
    } catch {
        return {};
    }
}

/** Quantités comptées en magasin. Le stock de l'application n'est pas montré : on compte sans le connaître. */
export function InventoryForm({
    visit,
    siteName,
    products,
    askSold,
    onCancel,
    onSave,
}: {
    visit: string;
    siteName: string;
    products: CountProduct[];
    askSold: boolean;
    onCancel: () => void;
    onSave: (body: Record<string, unknown>) => Promise<void>;
}) {
    const [entries, setEntries] = useState(() => readDraft(visit));
    const [restock, setRestock] = useState(false);
    const [q, setQ] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        try {
            localStorage.setItem(keyOf(visit), JSON.stringify(entries));
        } catch {
            // stockage indisponible : la saisie reste à l'écran
        }
    }, [visit, entries]);

    const set = (id: number, field: keyof Entry, value: string) =>
        setEntries((all) => ({
            ...all,
            [id]: { ...all[id], [field]: value.replace(/\D/g, '').slice(0, 6) },
        }));
    const counted = products.filter(
        (p) => (entries[p.id]?.counted ?? '') !== '',
    );
    const shown = products.filter((p) =>
        p.name.toLowerCase().includes(q.trim().toLowerCase()),
    );

    const submit = async (e: FormEvent) => {
        e.preventDefault();
        if (counted.length === 0) {
            setError('Comptez au moins un produit.');

            return;
        }
        setError(null);
        setSaving(true);
        try {
            await onSave({
                uuid: newUuid(),
                restock,
                lines: counted.map((p) => ({
                    id: p.id,
                    counted: Number(entries[p.id].counted),
                    sold: askSold
                        ? Number(entries[p.id].sold ?? p.sold) || 0
                        : 0,
                })),
            });
            try {
                localStorage.removeItem(keyOf(visit));
            } catch {
                // rien à effacer
            }
        } catch {
            setError('L’inventaire n’a pas pu être gardé. Réessayez.');
            setSaving(false);
        }
    };

    return (
        <Modal
            // Pas de fermeture pendant l'enregistrement ; la saisie reste gardée sur le téléphone
            onClose={() => !saving && onCancel()}
            title="Inventaire"
            description={`${siteName} · comptez rayon et réserve`}
            icon={<Boxes />}
            size="lg"
        >
            <form onSubmit={submit} className="flex min-h-0 flex-1 flex-col">
                <div className="flex flex-1 flex-col gap-4 overflow-y-auto px-6 py-5">
                    <p className="text-sm text-slate-500">
                        Laissez vide un produit non compté.
                        {askSold &&
                            ' « Vendu » : ce que l’hôtesse a vendu aujourd’hui et n’a pas encore envoyé dans son rapport. Demandez-lui.'}
                    </p>
                    {products.length > 8 && (
                        <TextInput
                            icon={Search}
                            value={q}
                            onChange={(e) => setQ(e.target.value)}
                            placeholder="Rechercher un produit"
                            aria-label="Rechercher un produit"
                        />
                    )}
                    <ul className="divide-y divide-slate-100">
                        {shown.map((p) => (
                            <li key={p.id} className="flex flex-col gap-2 py-3">
                                <p className="text-sm font-semibold break-words text-ink">
                                    {p.name}
                                </p>
                                <div className="flex gap-3">
                                    <label className="flex-1 text-xs text-slate-500">
                                        Compté{p.unit ? ` (${p.unit})` : ''}
                                        <TextInput
                                            inputMode="numeric"
                                            value={entries[p.id]?.counted ?? ''}
                                            onChange={(e) =>
                                                set(
                                                    p.id,
                                                    'counted',
                                                    e.target.value,
                                                )
                                            }
                                            className="mt-1 h-11 tabular-nums"
                                        />
                                    </label>
                                    {askSold && (
                                        <label className="w-28 text-xs text-slate-500">
                                            Vendu
                                            <TextInput
                                                inputMode="numeric"
                                                value={
                                                    entries[p.id]?.sold ??
                                                    String(p.sold)
                                                }
                                                onFocus={(e) =>
                                                    e.target.select()
                                                }
                                                onChange={(e) =>
                                                    set(
                                                        p.id,
                                                        'sold',
                                                        e.target.value,
                                                    )
                                                }
                                                className="mt-1 h-11 tabular-nums"
                                            />
                                        </label>
                                    )}
                                </div>
                            </li>
                        ))}
                        {shown.length === 0 && (
                            <li className="py-4 text-sm text-slate-500">
                                Aucun produit trouvé.
                            </li>
                        )}
                    </ul>
                    <label className="flex min-h-11 cursor-pointer items-center gap-3 text-sm text-ink">
                        <input
                            type="checkbox"
                            checked={restock}
                            onChange={(e) => setRestock(e.target.checked)}
                            className="size-5 shrink-0 accent-motriks"
                        />
                        Envoyer un bon de commande pour les produits dont le
                        stock est bas
                    </label>
                    {error && (
                        <p
                            role="alert"
                            className="rounded-xl bg-red-50 px-3 py-2.5 text-sm font-medium text-red-700 ring-1 ring-red-600/15"
                        >
                            {error}
                        </p>
                    )}
                </div>
                <ModalFooter
                    onCancel={onCancel}
                    saving={saving}
                    submitLabel={`Enregistrer (${counted.length}/${products.length})`}
                    savingLabel="Enregistrement…"
                />
            </form>
        </Modal>
    );
}
