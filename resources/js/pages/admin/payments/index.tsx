import { Head, Link, router, useForm } from '@inertiajs/react';
import { CreditCard, RefreshCw, Search, Webhook } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { buttonClass } from '@/components/page/buttons';
import { SelectInput, TextInput } from '@/components/page/form-fields';
import { QuietEmpty, Segmented } from '@/components/page/list-kit';
import { Page } from '@/components/page/page';
import { Pagination, type Paginated } from '@/components/page/pagination';
import { StatusBadge, type StatusTone } from '@/components/page/status-badge';
import { MetricStrip } from '@/components/page/surface';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { number } from '@/lib/format';
import { dashboard } from '@/routes/admin';
import { show as companyShow } from '@/routes/admin/companies';
import {
    index as paymentsIndex,
    replay,
    resolve,
    verify,
} from '@/routes/admin/payments';
import { invoice as invoiceDownload } from '@/routes/admin/subscriptions';

type Order = {
    uuid: string;
    company: string | null;
    company_uuid: string | null;
    plan: string;
    billing: string;
    amount: number;
    status: string;
    status_label: string;
    live: boolean;
    reference: string | null;
    failure: string | null;
    provider: string | null;
    charged: { amount: number; currency: string } | null;
    resolution: { note: string; by: string; at: string } | null;
    invoice: string | null;
    invoice_uuid: string | null;
    created_at: string;
    paid_at: string | null;
    can_verify: boolean;
    can_resolve: boolean;
};

type Event = {
    id: number;
    event_id: string;
    type: string;
    live: boolean;
    status: string;
    note: string | null;
    object: string | null;
    received_at: string;
};

type View = 'commandes' | 'evenements';

type Props = {
    view: View;
    filters: { q: string; statut: string | null };
    statuses: { key: string; label: string }[];
    gateway: { open: boolean; live: boolean };
    summary: {
        paid_month: number;
        paid_count: number;
        pending: number;
        review: number;
        failed_events: number;
    };
    orders: Paginated<Order> | null;
    events: Paginated<Event> | null;
};

const TONES: Record<string, StatusTone> = {
    paid: 'success',
    pending: 'info',
    review: 'warning',
    failed: 'danger',
    expired: 'neutral',
    resolved: 'neutral',
};

const EVENT: Record<string, [string, StatusTone]> = {
    processed: ['Traité', 'success'],
    ignored: ['Sans suite', 'neutral'],
    received: ['En cours', 'info'],
    failed: ['En échec', 'danger'],
};

const card =
    'overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-xs';

function Test() {
    return <StatusBadge tone="neutral">Test</StatusBadge>;
}

/** Paiements Mobile Money : commandes, événements reçus de Mercy Pay, vérification. */
export default function AdminPayments({
    view,
    filters,
    statuses,
    gateway,
    summary,
    orders,
    events,
}: Props) {
    const [q, setQ] = useState(filters.q);
    const [resolving, setResolving] = useState<Order | null>(null);
    const [checking, setChecking] = useState<string | null>(null);
    const form = useForm({ note: '' });
    const first = useRef(true);

    const apply = (next: {
        q?: string;
        statut?: string | null;
        vue?: View;
    }) => {
        const merged = { vue: view, ...filters, q, ...next };
        router.get(
            paymentsIndex().url,
            Object.fromEntries(
                Object.entries(merged).filter(
                    ([, v]) => v !== null && v !== '',
                ),
            ),
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    useEffect(() => {
        if (first.current) {
            first.current = false;

            return;
        }
        const timer = setTimeout(() => apply({ q }), 300);

        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [q]);

    return (
        <>
            <Head title="Paiements en ligne" />
            <Page
                title="Paiements en ligne"
                description={
                    gateway.open
                        ? `Paiement ouvert, ${gateway.live ? 'argent réel' : 'mode test'}.`
                        : 'Paiement fermé : les clients vous écrivent sur WhatsApp.'
                }
            >
                <div className="flex flex-col gap-6">
                    <MetricStrip
                        items={[
                            {
                                label: 'Encaissé en ligne ce mois-ci',
                                value: `${number.format(summary.paid_month)} FCFA`,
                            },
                            {
                                label: 'Paiements réussis',
                                value: number.format(summary.paid_count),
                            },
                            {
                                label: 'En attente',
                                value: number.format(summary.pending),
                            },
                            {
                                label: 'À vérifier',
                                value: number.format(summary.review),
                                sub: summary.failed_events
                                    ? `${summary.failed_events} événement${summary.failed_events > 1 ? 's' : ''} en échec`
                                    : undefined,
                            },
                        ]}
                    />

                    <section className={card}>
                        <div className="flex flex-col gap-3 border-b border-slate-100 p-4 lg:flex-row lg:items-center">
                            <Segmented<View>
                                label="Affichage"
                                value={view}
                                onChange={(vue) => apply({ vue })}
                                options={[
                                    { value: 'commandes', label: 'Commandes' },
                                    {
                                        value: 'evenements',
                                        label: 'Événements',
                                    },
                                ]}
                            />
                            {view === 'commandes' && (
                                <>
                                    <div className="lg:flex-1">
                                        <TextInput
                                            icon={Search}
                                            value={q}
                                            onChange={(e) =>
                                                setQ(e.target.value)
                                            }
                                            placeholder="Entreprise ou référence"
                                            aria-label="Rechercher un paiement"
                                            className="h-10"
                                        />
                                    </div>
                                    <SelectInput
                                        aria-label="Statut"
                                        value={filters.statut ?? ''}
                                        onChange={(e) =>
                                            apply({
                                                statut: e.target.value || null,
                                            })
                                        }
                                        className="h-10 lg:w-48"
                                    >
                                        <option value="">
                                            Tous les statuts
                                        </option>
                                        {statuses.map((s) => (
                                            <option key={s.key} value={s.key}>
                                                {s.label}
                                            </option>
                                        ))}
                                    </SelectInput>
                                </>
                            )}
                        </div>

                        {orders && orders.data.length === 0 && (
                            <QuietEmpty
                                icon={CreditCard}
                                title="Aucun paiement à afficher"
                            >
                                Les commandes payées en ligne apparaissent ici.
                            </QuietEmpty>
                        )}
                        {orders && orders.data.length > 0 && (
                            <ul className="divide-y divide-slate-100">
                                {orders.data.map((o) => (
                                    <li
                                        key={o.uuid}
                                        className="grid gap-3 px-5 py-4 lg:grid-cols-[1.4fr_1fr_1.2fr_15rem] lg:items-center lg:gap-4 lg:px-6"
                                    >
                                        <div className="min-w-0">
                                            {o.company_uuid ? (
                                                <Link
                                                    href={
                                                        companyShow(
                                                            o.company_uuid,
                                                        ).url
                                                    }
                                                    className="block truncate text-sm font-semibold text-ink hover:underline"
                                                >
                                                    {o.company}
                                                </Link>
                                            ) : (
                                                <p className="text-sm font-semibold text-ink">
                                                    Entreprise supprimée
                                                </p>
                                            )}
                                            <p className="text-xs text-slate-500 tabular-nums">
                                                {o.plan}, {o.billing} ·{' '}
                                                {o.created_at}
                                            </p>
                                        </div>
                                        <div>
                                            <p className="text-sm font-semibold text-ink tabular-nums">
                                                {number.format(o.amount)} FCFA
                                            </p>
                                            <p className="text-xs text-slate-500">
                                                {o.provider ?? '—'}
                                                {o.charged &&
                                                o.charged.currency !== 'XAF'
                                                    ? ` · payé en ${o.charged.currency}`
                                                    : ''}
                                            </p>
                                        </div>
                                        <div className="min-w-0 text-xs text-slate-500">
                                            <p className="flex flex-wrap items-center gap-1.5">
                                                <StatusBadge
                                                    tone={
                                                        TONES[o.status] ??
                                                        'neutral'
                                                    }
                                                >
                                                    {o.status_label}
                                                </StatusBadge>
                                                {!o.live && <Test />}
                                            </p>
                                            <p className="mt-1 break-all">
                                                {o.resolution
                                                    ? `${o.resolution.note} (${o.resolution.by}, ${o.resolution.at})`
                                                    : (o.failure ??
                                                      o.reference ??
                                                      '')}
                                            </p>
                                        </div>
                                        <div className="flex flex-wrap gap-2 lg:justify-end">
                                            {o.can_verify && (
                                                <button
                                                    type="button"
                                                    disabled={
                                                        checking === o.uuid
                                                    }
                                                    onClick={() =>
                                                        router.post(
                                                            verify(o.uuid).url,
                                                            {},
                                                            {
                                                                preserveScroll: true,
                                                                onStart: () =>
                                                                    setChecking(
                                                                        o.uuid,
                                                                    ),
                                                                onFinish: () =>
                                                                    setChecking(
                                                                        null,
                                                                    ),
                                                            },
                                                        )
                                                    }
                                                    className={buttonClass(
                                                        'secondary',
                                                        'sm',
                                                    )}
                                                >
                                                    <RefreshCw />
                                                    Vérifier
                                                </button>
                                            )}
                                            {o.can_resolve && (
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        form.reset();
                                                        form.clearErrors();
                                                        setResolving(o);
                                                    }}
                                                    className={buttonClass(
                                                        'primary',
                                                        'sm',
                                                    )}
                                                >
                                                    Marquer traité
                                                </button>
                                            )}
                                            {o.invoice_uuid && (
                                                <a
                                                    href={
                                                        invoiceDownload(
                                                            o.invoice_uuid,
                                                        ).url
                                                    }
                                                    download
                                                    className={buttonClass(
                                                        'ghost',
                                                        'sm',
                                                    )}
                                                >
                                                    {o.invoice}
                                                </a>
                                            )}
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        )}

                        {events && events.data.length === 0 && (
                            <QuietEmpty
                                icon={Webhook}
                                title="Aucun événement reçu"
                            >
                                Les messages de Mercy Pay apparaissent ici.
                            </QuietEmpty>
                        )}
                        {events && events.data.length > 0 && (
                            <ul className="divide-y divide-slate-100">
                                {events.data.map((e) => {
                                    const [label, tone] = EVENT[e.status] ?? [
                                        e.status,
                                        'neutral' as StatusTone,
                                    ];

                                    return (
                                        <li
                                            key={e.id}
                                            className="grid gap-2 px-5 py-3.5 lg:grid-cols-[1.2fr_1.6fr_1.2fr_7rem] lg:items-center lg:gap-4 lg:px-6"
                                        >
                                            <div className="min-w-0">
                                                <p className="text-sm font-semibold break-all text-ink">
                                                    {e.type}
                                                </p>
                                                <p className="text-xs text-slate-500 tabular-nums">
                                                    {e.received_at}
                                                </p>
                                            </div>
                                            <p className="text-xs break-all text-slate-500">
                                                {e.object ?? e.event_id}
                                            </p>
                                            <div className="text-xs text-slate-500">
                                                <p className="flex flex-wrap gap-1.5">
                                                    <StatusBadge tone={tone}>
                                                        {label}
                                                    </StatusBadge>
                                                    {!e.live && <Test />}
                                                </p>
                                                {e.note && (
                                                    <p className="mt-1">
                                                        {e.note}
                                                    </p>
                                                )}
                                            </div>
                                            <div>
                                                {e.status === 'failed' && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            router.post(
                                                                replay(e.id)
                                                                    .url,
                                                                {},
                                                                {
                                                                    preserveScroll: true,
                                                                },
                                                            )
                                                        }
                                                        className={buttonClass(
                                                            'secondary',
                                                            'sm',
                                                        )}
                                                    >
                                                        Reprendre
                                                    </button>
                                                )}
                                            </div>
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                        {orders && <Pagination page={orders} />}
                        {events && <Pagination page={events} />}
                    </section>
                </div>
            </Page>

            <Dialog
                open={resolving !== null}
                onOpenChange={(open) => !open && setResolving(null)}
            >
                <DialogContent>
                    <DialogTitle>Marquer comme traité</DialogTitle>
                    <DialogDescription>
                        Cela n’active aucun forfait et ne rembourse rien :
                        indiquez ce que vous avez fait.
                    </DialogDescription>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (!resolving) return;
                            form.post(resolve(resolving.uuid).url, {
                                preserveScroll: true,
                                onSuccess: () => setResolving(null),
                            });
                        }}
                        className="flex flex-col gap-3"
                    >
                        <label
                            htmlFor="note"
                            className="text-sm font-semibold text-ink"
                        >
                            Ce qui a été fait
                        </label>
                        <textarea
                            id="note"
                            rows={3}
                            maxLength={300}
                            value={form.data.note}
                            onChange={(e) =>
                                form.setData('note', e.target.value)
                            }
                            className="rounded-xl border border-slate-200 p-3 text-sm focus-visible:ring-2 focus-visible:ring-motriks/40 focus-visible:outline-none"
                        />
                        {form.errors.note && (
                            <p className="text-sm text-red-600">
                                {form.errors.note}
                            </p>
                        )}
                        <button
                            type="submit"
                            disabled={form.processing}
                            className={buttonClass('primary')}
                        >
                            Enregistrer
                        </button>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}

AdminPayments.layout = {
    breadcrumbs: [
        { title: 'Administration', href: dashboard().url },
        { title: 'Paiements en ligne', href: paymentsIndex().url },
    ],
};
