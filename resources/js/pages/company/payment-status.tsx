import { Head, Link, router, usePoll } from '@inertiajs/react';
import { CheckCircle2, Clock3, XCircle } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Page } from '@/components/page/page';
import {
    checkoutUrl,
    outlineButton,
    solidButton,
    type PlanKey,
} from '@/components/pricing/types';
import { CONTACT } from '@/lib/contact';
import { formatNumber } from '@/lib/format';
import { dashboard } from '@/routes';
import { verify } from '@/routes/company/checkout';
import { download } from '@/routes/company/invoices';

type Order = {
    uuid: string;
    status: 'pending' | 'paid' | 'failed' | 'expired' | 'review' | 'resolved';
    label: string;
    plan: PlanKey;
    amount: number;
    failure_code: string | null;
    resume_url: string | null;
    period_start: string | null;
    scheduled: boolean;
    period_end: string | null;
    invoice: string | null;
};

const FAILURES: Record<string, string> = {
    insufficient_balance: 'Solde insuffisant sur le compte Mobile Money.',
    payment_not_approved: 'Le paiement n’a pas été approuvé sur le téléphone.',
    payer_not_found: 'Ce numéro n’a pas de compte Mobile Money.',
    payer_limit_reached: 'La limite du compte Mobile Money est atteinte.',
    transaction_expired: 'Le délai pour approuver le paiement est dépassé.',
    invalid_phone_number: 'Le numéro de téléphone n’est pas valide.',
    amount_out_of_bounds: 'Ce montant n’est pas accepté par l’opérateur.',
    provider_temporarily_unavailable:
        'L’opérateur est momentanément indisponible.',
};

/** Retour de Mercy Pay. Cette page n'active rien : elle attend la confirmation du serveur. */
export default function PaymentStatus({
    order,
    canceled,
}: {
    order: Order;
    canceled: boolean;
}) {
    const pending = order.status === 'pending';
    const [checking, setChecking] = useState(false);
    const { stop } = usePoll(4000, { only: ['order'] });
    useEffect(() => {
        if (!pending) stop();
    }, [pending, stop]);

    const failure =
        order.failure_code &&
        (FAILURES[order.failure_code] ?? 'Le paiement a été refusé.');
    const [Icon, tone, title, text] =
        order.status === 'paid'
            ? ([
                  CheckCircle2,
                  'text-brand-text',
                  order.scheduled
                      ? `${order.label} est payé`
                      : `${order.label} est actif`,
                  `${order.scheduled ? `Il démarre le ${order.period_start}. ` : ''}Jusqu’au ${order.period_end}. Votre facture est prête.`,
              ] as const)
            : order.status === 'resolved'
              ? ([
                    CheckCircle2,
                    'text-brand-text',
                    'Paiement traité',
                    'Notre équipe a traité votre paiement. Écrivez-nous pour toute question.',
                ] as const)
              : order.status === 'review'
                ? ([
                      Clock3,
                      'text-amber-600',
                      'Paiement reçu, vérification en cours',
                      'Notre équipe doit confirmer votre paiement. Ne payez pas une seconde fois.',
                  ] as const)
                : pending && !canceled && !failure
                  ? ([
                        Clock3,
                        'text-amber-600',
                        'Paiement en cours de confirmation',
                        'Approuvez le paiement sur votre téléphone si ce n’est pas fait. Cette page se met à jour toute seule.',
                    ] as const)
                  : ([
                        XCircle,
                        'text-red-600',
                        pending
                            ? 'Paiement non terminé'
                            : 'Paiement non abouti',
                        failure ??
                            'Aucun paiement n’a été confirmé. Vous pouvez recommencer.',
                    ] as const);

    return (
        <>
            <Head title="Paiement" />
            <Page title="Paiement">
                <section
                    role="status"
                    className="max-w-xl rounded-2xl border border-border bg-card p-5 sm:p-6"
                >
                    <Icon aria-hidden className={`size-8 ${tone}`} />
                    <h2 className="mt-3 text-xl font-bold text-foreground">
                        {title}
                    </h2>
                    <p className="mt-1 text-sm text-muted-foreground">{text}</p>
                    <p className="mt-4 text-sm text-foreground tabular-nums">
                        {order.label} · {formatNumber(order.amount)} FCFA
                    </p>
                    <div className="mt-5 flex flex-col gap-3 sm:flex-row sm:flex-wrap">
                        {order.status === 'paid' && (
                            <>
                                <Link
                                    href={dashboard()}
                                    className={solidButton}
                                >
                                    Mon tableau de bord
                                </Link>
                                {order.invoice && (
                                    <a
                                        href={download(order.invoice).url}
                                        download
                                        className={outlineButton}
                                    >
                                        Télécharger la facture
                                    </a>
                                )}
                            </>
                        )}
                        {pending && (
                            <button
                                type="button"
                                disabled={checking}
                                onClick={() =>
                                    router.post(
                                        verify(order.uuid).url,
                                        {},
                                        {
                                            preserveScroll: true,
                                            onStart: () => setChecking(true),
                                            onFinish: () => setChecking(false),
                                        },
                                    )
                                }
                                className={`${solidButton} disabled:opacity-60`}
                            >
                                {checking
                                    ? 'Vérification…'
                                    : 'J’ai payé, vérifier'}
                            </button>
                        )}
                        {order.resume_url && (
                            <a
                                href={order.resume_url}
                                className={outlineButton}
                            >
                                Reprendre le paiement
                            </a>
                        )}
                        {(order.status === 'failed' ||
                            order.status === 'expired') && (
                            <Link
                                href={checkoutUrl(order.plan)}
                                className={solidButton}
                            >
                                Réessayer
                            </Link>
                        )}
                        {order.status !== 'paid' && (
                            <a
                                href={CONTACT.whatsappUrl}
                                target="_blank"
                                rel="noreferrer"
                                className={outlineButton}
                            >
                                Aide sur WhatsApp
                            </a>
                        )}
                    </div>
                </section>
            </Page>
        </>
    );
}

PaymentStatus.layout = {
    breadcrumbs: [{ title: 'Tableau de bord', href: dashboard() }],
};
