import { Head, Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Page } from '@/components/page/page';
import { BillingToggle } from '@/components/pricing/billing-toggle';
import {
    outlineButton,
    solidButton,
    type Billing,
    type PlanKey,
} from '@/components/pricing/types';
import { CONTACT } from '@/lib/contact';
import { formatNumber } from '@/lib/format';
import { pricing, dashboard } from '@/routes';
import { store } from '@/routes/company/checkout';

type Quote = {
    plan: PlanKey;
    label: string;
    kind: string;
    lines: { label: string; amount: number }[];
    credit: number;
    amount: number;
    starts_on: string | null;
    period_end: string | null;
    refusal: string | null;
};

const NOTES: Record<string, string> = {
    trial: 'Vos jours d’essai restants s’ajoutent à la période payée.',
    renewal: 'La période s’ajoute à votre date de fin actuelle.',
    upgrade: 'Le nouveau forfait démarre dès le paiement confirmé.',
    downgrade: 'Votre forfait actuel continue jusqu’à cette date.',
    new: 'Le forfait démarre dès le paiement confirmé.',
};

/** Récapitulatif avant paiement. Les montants viennent du serveur, qui les recalcule à l'envoi. */
export default function Checkout({
    quotes,
    initial,
    available,
    sandbox,
    annual_months,
}: {
    quotes: Record<Billing, Quote>;
    initial: Billing;
    available: boolean;
    sandbox: boolean;
    annual_months: number;
}) {
    const [billing, setBilling] = useState<Billing>(initial);
    const form = useForm({});
    const quote = quotes[billing];

    const pay = () => {
        form.transform(() => ({ plan: quote.plan, billing }));
        form.post(store.url());
    };

    return (
        <>
            <Head title="Payer mon abonnement" />
            <Page
                title="Payer mon abonnement"
                description="Vérifiez votre commande, puis payez par Mobile Money."
            >
                <div className="max-w-xl">
                    {available && sandbox && (
                        <p className="mb-4 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900">
                            Mode test : aucun argent réel n’est prélevé.
                        </p>
                    )}
                    <BillingToggle
                        value={billing}
                        onChange={setBilling}
                        annualMonths={annual_months}
                    />
                    <section className="mt-5 rounded-2xl border border-border bg-card p-5 sm:p-6">
                        <h2 className="text-lg font-bold text-foreground">
                            {quote.label}
                        </h2>
                        {quote.refusal || !available ? (
                            <>
                                <p className="mt-3 text-sm text-foreground">
                                    {quote.refusal ??
                                        'Le paiement en ligne n’est pas encore ouvert pour votre entreprise : écrivez-nous, nous activons votre forfait.'}
                                </p>
                                <div className="mt-5 flex flex-col gap-3 sm:flex-row">
                                    <a
                                        href={CONTACT.whatsappUrl}
                                        target="_blank"
                                        rel="noreferrer"
                                        className={solidButton}
                                    >
                                        Écrire sur WhatsApp
                                    </a>
                                    <Link
                                        href={pricing()}
                                        className={outlineButton}
                                    >
                                        Voir les forfaits
                                    </Link>
                                </div>
                            </>
                        ) : (
                            <>
                                <dl className="mt-4 text-sm tabular-nums">
                                    {quote.lines.map((l) => (
                                        <div
                                            key={l.label}
                                            className="flex justify-between gap-4 py-2"
                                        >
                                            <dt className="text-muted-foreground">
                                                {l.label}
                                            </dt>
                                            <dd className="text-foreground">
                                                {formatNumber(l.amount)} FCFA
                                            </dd>
                                        </div>
                                    ))}
                                    {quote.credit > 0 && (
                                        <div className="flex justify-between gap-4 py-2 text-brand-text">
                                            <dt>Temps non utilisé, déduit</dt>
                                            <dd>
                                                −{formatNumber(quote.credit)}{' '}
                                                FCFA
                                            </dd>
                                        </div>
                                    )}
                                    <div className="mt-2 flex items-baseline justify-between gap-4 border-t border-border pt-4">
                                        <dt className="font-bold text-foreground">
                                            Total à payer
                                        </dt>
                                        <dd className="text-2xl font-bold text-foreground">
                                            {formatNumber(quote.amount)} FCFA
                                        </dd>
                                    </div>
                                </dl>
                                <p className="mt-3 text-sm text-muted-foreground">
                                    {quote.kind === 'downgrade' &&
                                        `Démarre le ${quote.starts_on}. `}
                                    {quote.period_end &&
                                        `Actif jusqu’au ${quote.period_end}. `}
                                    {NOTES[quote.kind]}
                                </p>
                                <button
                                    type="button"
                                    onClick={pay}
                                    disabled={form.processing}
                                    className={`${solidButton} mt-5 w-full disabled:opacity-60`}
                                >
                                    {form.processing
                                        ? 'Ouverture du paiement…'
                                        : `Payer ${formatNumber(quote.amount)} FCFA`}
                                </button>
                                <p className="mt-3 text-sm text-muted-foreground">
                                    Vous choisissez votre pays et votre
                                    opérateur sur la page sécurisée de Mercy
                                    Pay. Hors franc CFA, le montant est converti
                                    dans votre monnaie.
                                </p>
                            </>
                        )}
                    </section>
                </div>
            </Page>
        </>
    );
}

Checkout.layout = {
    breadcrumbs: [
        { title: 'Tableau de bord', href: dashboard() },
        { title: 'Payer mon abonnement', href: '/abonnement/payer' },
    ],
};
