import { Head, router } from '@inertiajs/react';
import {
    ClipboardCheck,
    Clock,
    Download,
    PackageCheck,
    Truck,
    X,
} from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { ActionButton, buttonClass } from '@/components/page/buttons';
import { ConfirmDialog } from '@/components/page/confirm-dialog';
import { EmptyState } from '@/components/page/empty-state';
import { TextInput } from '@/components/page/form-fields';
import { MetricRow, Segmented } from '@/components/page/list-kit';
import { Modal } from '@/components/page/modal';
import { Page } from '@/components/page/page';
import { StatusBadge, type StatusTone } from '@/components/page/status-badge';
import { toastFormError } from '@/lib/form-toast';
import { cancel, deliver, index, pdf } from '@/routes/purchase-orders';

type Line = {
    id: number;
    name: string;
    unit: string | null;
    stock: number;
    suggested: number;
    quantity: number;
    delivered: number | null;
};

type Order = {
    id: string;
    number: string | null;
    site: string;
    agent: string | null;
    status: 'pending' | 'sent' | 'delivered' | 'cancelled';
    is_automatic: boolean;
    is_paper: boolean;
    photos: string[];
    late: boolean;
    auto_send_at: string | null;
    sent_at: string | null;
    due_on: string | null;
    notes: string | null;
    lines: Line[];
};

type Filter = 'sent' | 'pending' | 'closed';

function orderState(o: Order): [StatusTone, string] {
    if (o.status === 'pending') return ['warning', 'Attend l’hôtesse'];
    if (o.status === 'delivered') return ['success', 'Livré'];
    if (o.status === 'cancelled') return ['neutral', 'Annulé'];
    return o.late ? ['danger', 'En retard'] : ['info', 'À livrer'];
}

/** Livraison : quantités reçues, préremplies avec les quantités commandées. */
function DeliverModal({
    order,
    onClose,
}: {
    order: Order;
    onClose: () => void;
}) {
    const [quantities, setQuantities] = useState<Record<string, string>>(
        Object.fromEntries(order.lines.map((l) => [l.id, String(l.quantity)])),
    );
    const [saving, setSaving] = useState(false);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        router.post(
            deliver(order.id).url,
            {
                delivered: Object.fromEntries(
                    Object.entries(quantities).map(([id, q]) => [
                        id,
                        Number(q) || 0,
                    ]),
                ),
            },
            {
                preserveScroll: true,
                onStart: () => setSaving(true),
                onSuccess: onClose,
                onError: toastFormError,
                onFinish: () => setSaving(false),
            },
        );
    };

    return (
        <Modal
            onClose={onClose}
            icon={<Truck />}
            title={`Livraison ${order.number}`}
            description={`${order.site} · les quantités reçues s’ajoutent au stock.`}
        >
            <form
                onSubmit={submit}
                className="grid gap-4 overflow-y-auto px-6 pt-3 pb-6"
            >
                {order.lines.map((l) => (
                    <label
                        key={l.id}
                        className="flex items-center justify-between gap-4 text-sm"
                    >
                        <span className="min-w-0 flex-1">
                            <span className="font-semibold text-ink">
                                {l.name}
                            </span>
                            <span className="block text-xs text-slate-500">
                                {order.is_paper
                                    ? 'Quantité : voir la photo'
                                    : `Commandé : ${l.quantity} ${l.unit ?? ''}`}
                            </span>
                        </span>
                        <TextInput
                            type="number"
                            min={0}
                            inputMode="numeric"
                            value={quantities[l.id]}
                            onChange={(e) =>
                                setQuantities({
                                    ...quantities,
                                    [l.id]: e.target.value,
                                })
                            }
                            className="w-28 text-right"
                        />
                    </label>
                ))}
                <ActionButton
                    type="submit"
                    icon={<PackageCheck />}
                    loading={saving}
                >
                    Enregistrer la livraison
                </ActionButton>
            </form>
        </Modal>
    );
}

export default function PurchaseOrdersIndex({ orders }: { orders: Order[] }) {
    const [filter, setFilter] = useState<Filter>('sent');
    const [delivering, setDelivering] = useState<Order | null>(null);
    const [cancelling, setCancelling] = useState<Order | null>(null);
    const [saving, setSaving] = useState(false);

    const groups: Record<Filter, Order[]> = {
        sent: orders.filter((o) => o.status === 'sent'),
        pending: orders.filter((o) => o.status === 'pending'),
        closed: orders.filter(
            (o) => o.status === 'delivered' || o.status === 'cancelled',
        ),
    };
    const shown = groups[filter];

    return (
        <>
            <Head title="Bons de commande" />
            <Page
                title="Bons de commande"
                description="Demandes de réassort des points de vente, à livrer sous une semaine."
            >
                <MetricRow
                    items={[
                        {
                            label: 'À livrer',
                            value: groups.sent.length,
                            icon: Truck,
                            tone: 'blue',
                        },
                        {
                            label: 'En retard',
                            value: groups.sent.filter((o) => o.late).length,
                            icon: Clock,
                            tone: 'red',
                        },
                        {
                            label: 'Attendent l’hôtesse',
                            value: groups.pending.length,
                            icon: ClipboardCheck,
                            tone: 'amber',
                        },
                    ]}
                />
                <Segmented
                    label="Filtrer les bons"
                    value={filter}
                    onChange={setFilter}
                    options={[
                        {
                            value: 'sent',
                            label: 'À livrer',
                            count: groups.sent.length,
                        },
                        {
                            value: 'pending',
                            label: 'En attente',
                            count: groups.pending.length,
                        },
                        {
                            value: 'closed',
                            label: 'Clôturés',
                            count: groups.closed.length,
                        },
                    ]}
                />

                {shown.length === 0 ? (
                    <div className="rounded-2xl border border-slate-200/80 bg-white">
                        <EmptyState
                            icon={ClipboardCheck}
                            title="Aucun bon ici"
                            description="Un bon est demandé à l’hôtesse dès qu’un produit passe sous son seuil d’alerte, si vous avez activé les bons de commande dans les paramètres de l’entreprise."
                        />
                    </div>
                ) : (
                    <div className="grid gap-4 lg:grid-cols-2">
                        {shown.map((o) => {
                            const [tone, label] = orderState(o);
                            return (
                                <article
                                    key={o.id}
                                    className="flex flex-col rounded-2xl border border-slate-200/80 bg-white"
                                >
                                    <header className="border-b border-slate-100 px-4 py-4 sm:px-5">
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <h2 className="min-w-0 text-[15px] font-semibold wrap-anywhere text-ink">
                                                {o.site}
                                            </h2>
                                            <StatusBadge tone={tone}>
                                                {label}
                                            </StatusBadge>
                                        </div>
                                        <p className="mt-1 text-xs text-slate-500">
                                            {o.status === 'pending'
                                                ? `Envoi automatique le ${o.auto_send_at}`
                                                : `${o.number} · ${o.is_automatic ? 'bon automatique' : (o.agent ?? 'hôtesse') + (o.is_paper ? ' (bon papier)' : '')} · ${o.sent_at} · à livrer avant le ${o.due_on}`}
                                        </p>
                                    </header>
                                    {o.photos.length > 0 && (
                                        <div className="flex flex-wrap gap-2 px-4 pt-4 sm:px-5">
                                            {o.photos.map((src, i) => (
                                                <a
                                                    key={src}
                                                    href={src}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                >
                                                    <img
                                                        src={src}
                                                        alt={`Photo ${i + 1} du bon papier ${o.number ?? ''}`}
                                                        loading="lazy"
                                                        className="h-36 max-w-full rounded-xl border border-slate-200 object-cover"
                                                    />
                                                </a>
                                            ))}
                                        </div>
                                    )}
                                    {o.is_paper && o.status === 'sent' && (
                                        <p className="px-4 pt-3 text-sm text-slate-600 sm:px-5">
                                            Les quantités commandées sont sur la
                                            photo.
                                        </p>
                                    )}
                                    <ul className="flex-1 divide-y divide-slate-100 px-4 sm:px-5">
                                        {(o.is_paper && o.status === 'sent'
                                            ? []
                                            : o.lines
                                        ).map((l) => (
                                            <li
                                                key={l.id}
                                                className="flex items-baseline justify-between gap-3 py-2.5 text-sm"
                                            >
                                                <span className="min-w-0">
                                                    <span className="font-medium text-ink">
                                                        {l.name}
                                                    </span>
                                                    <span className="ml-2 text-xs text-slate-500">
                                                        stock {l.stock}
                                                    </span>
                                                </span>
                                                <span className="shrink-0 font-semibold text-ink tabular-nums">
                                                    {o.status === 'pending'
                                                        ? `${l.suggested} proposé${l.suggested > 1 ? 's' : ''}`
                                                        : l.delivered !== null
                                                          ? o.is_paper
                                                              ? l.delivered
                                                              : `${l.delivered} / ${l.quantity}`
                                                          : l.quantity}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                    {o.notes && (
                                        <p className="mx-4 mb-3 rounded-xl bg-slate-50 px-3 py-2 text-sm wrap-anywhere text-slate-600 sm:mx-5">
                                            {o.notes}
                                        </p>
                                    )}
                                    <footer className="flex flex-wrap gap-2 border-t border-slate-100 px-4 py-3 sm:px-5">
                                        {o.status !== 'pending' && (
                                            <a
                                                href={pdf(o.id).url}
                                                className={buttonClass(
                                                    'secondary',
                                                    'sm',
                                                )}
                                            >
                                                <Download /> PDF
                                            </a>
                                        )}
                                        {o.status === 'sent' && (
                                            <ActionButton
                                                size="sm"
                                                icon={<Truck />}
                                                onClick={() => setDelivering(o)}
                                            >
                                                Livré
                                            </ActionButton>
                                        )}
                                        {(o.status === 'sent' ||
                                            o.status === 'pending') && (
                                            <ActionButton
                                                size="sm"
                                                variant="ghost"
                                                icon={<X />}
                                                onClick={() => setCancelling(o)}
                                            >
                                                Annuler
                                            </ActionButton>
                                        )}
                                    </footer>
                                </article>
                            );
                        })}
                    </div>
                )}
            </Page>

            {delivering && (
                <DeliverModal
                    order={delivering}
                    onClose={() => setDelivering(null)}
                />
            )}
            <ConfirmDialog
                open={cancelling !== null}
                onOpenChange={(open) => !open && setCancelling(null)}
                title="Annuler ce bon ?"
                description={`${cancelling?.site ?? ''} : ses produits ne seront pas redemandés pendant 3 jours.`}
                confirmLabel="Annuler le bon"
                tone="danger"
                loading={saving}
                onConfirm={() =>
                    cancelling &&
                    router.post(
                        cancel(cancelling.id).url,
                        {},
                        {
                            preserveScroll: true,
                            onStart: () => setSaving(true),
                            onFinish: () => {
                                setSaving(false);
                                setCancelling(null);
                            },
                        },
                    )
                }
            />
        </>
    );
}

PurchaseOrdersIndex.layout = {
    breadcrumbs: [{ title: 'Bons de commande', href: index().url }],
};
