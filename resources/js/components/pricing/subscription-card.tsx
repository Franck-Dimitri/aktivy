import { Link } from '@inertiajs/react';
import { Download } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import type { InvoiceItem } from '@/components/invoices/invoice-preview';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { formatDate, formatNumber } from '@/lib/format';
import { cn } from '@/lib/utils';
import { checkoutUrl } from './types';
import { download } from '@/routes/company/invoices';
import { PaymentHistory } from './payment-history';
import { PlanBanner } from './plan-banner';
import { PlanComparator } from './plan-comparator';
import { isQuotaHigh, QuotaBar } from './quota-bar';
import {
    outlineButton,
    solidButton,
    whatsappLink,
    type PlanKey,
    type Pricing,
    type SubscriptionState,
    type SubscriptionStatus,
} from './types';

const STATUS: Record<SubscriptionStatus, { label: string; badge: string }> = {
    trial: { label: 'Essai gratuit', badge: 'bg-brand-soft text-brand-text' },
    active: { label: 'Actif', badge: 'bg-brand-soft text-brand-text' },
    expiring: {
        label: 'Expire bientôt',
        badge: 'bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-200',
    },
    expired: { label: 'Expiré', badge: 'bg-muted text-foreground' },
};

const QUOTAS: { key: keyof SubscriptionState['usage']; label: string }[] = [
    { key: 'hostesses', label: 'Hôtesses' },
    { key: 'sites', label: 'Points de vente' },
    { key: 'supervisors', label: 'Superviseurs' },
    { key: 'commercials', label: 'Commerciaux' },
    { key: 'events_per_month', label: 'Événements ce mois-ci' },
    { key: 'packs_per_month', label: 'Packs ce mois-ci' },
];

const plural = (n: number, word: string) => `${n} ${word}${n > 1 ? 's' : ''}`;

export type Subscription = {
    plan: SubscriptionState;
    pricing: Pricing;
    payments: InvoiceItem[];
    /** Paiement en ligne ouvert pour cette entreprise ; sinon, WhatsApp. */
    payable: boolean;
};

/**
 * Bloc « Mon abonnement ». Tout l'affichage découle de plan.status (trial, active, expiring, expired).
 * `children` : le reste du tableau de bord, placé entre le rappel et le bloc quand rien ne presse.
 */
export function SubscriptionCard({
    subscription: { plan, pricing, payments, payable },
    company,
    children,
}: {
    subscription: Subscription;
    company: string;
    children?: ReactNode;
}) {
    const [comparing, setComparing] = useState<[PlanKey, PlanKey] | null>(null);
    const { status } = plan;
    const urgent = status !== 'active';
    const soon = plan.days_left !== null && plan.days_left <= 7;
    const settled = Boolean(plan.next);
    const current = plan.key as PlanKey;
    const recommended = pricing.recommended;
    const next = (key: PlanKey): PlanKey => {
        const i = pricing.plans.findIndex((p) => p.key === key);

        return (pricing.plans[i + 1] ?? pricing.plans[i - 1]).key;
    };
    const compare = () => {
        if (status === 'trial') setComparing([recommended, next(recommended)]);
        else if (status === 'expired') {
            const a = plan.over?.fit ?? (plan.subscribed_key as PlanKey);
            setComparing([a, next(a)]);
        } else setComparing([current, next(current)]);
    };
    const short = (key: PlanKey) =>
        pricing.plans.find((p) => p.key === key)?.short ?? key;
    const paid = current !== 'starter' && status !== 'trial';
    const ends = plan.ends_on_iso ? formatDate(plan.ends_on_iso) : null;
    const high = QUOTAS.filter(({ key }) =>
        isQuotaHigh(plan.usage[key], plan.limits[key] ?? null),
    );
    const suggestPack =
        paid && high.some(({ key }) => key === 'hostesses' || key === 'sites');
    const askPayment = whatsappLink(
        paid
            ? `Bonjour Motriks, je souhaite payer par Mobile Money le forfait ${plan.label} de ${company} (${formatNumber(plan.monthly_price)} FCFA par mois).`
            : `Bonjour Motriks, je souhaite payer par Mobile Money un forfait pour ${company}.`,
    );

    const card = (
        <section
            aria-label="Mon abonnement"
            className="rounded-2xl border border-border bg-card p-5 sm:p-6"
        >
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h2 className="text-base font-bold text-foreground">
                    Mon abonnement
                </h2>
                <span
                    className={cn(
                        'rounded-full px-3 py-1 text-xs font-bold',
                        STATUS[status].badge,
                    )}
                >
                    {STATUS[status].label}
                </span>
            </div>

            <div className="mt-5 grid gap-8 lg:grid-cols-2">
                <div>
                    {status === 'trial' && (
                        <>
                            <p className="text-2xl font-bold tracking-tight text-foreground">
                                {plan.days_left === 0
                                    ? 'Dernier jour d’essai'
                                    : `Il vous reste ${plural(plan.days_left ?? 0, 'jour')} d’essai`}
                            </p>
                            <p className="mt-1 text-sm text-muted-foreground">
                                Vous testez {plan.label}. Fin de l’essai le{' '}
                                {ends}.
                            </p>
                        </>
                    )}
                    {status === 'expired' && (
                        <>
                            <p className="text-2xl font-bold tracking-tight text-foreground">
                                Reprendre un forfait
                            </p>
                            <p className="mt-1 text-sm text-muted-foreground">
                                {plan.subscribed_label} a pris fin le {ends}.
                                Votre espace repasse en Starter, vos données
                                sont conservées.
                            </p>
                        </>
                    )}
                    {(status === 'active' || status === 'expiring') && (
                        <>
                            <p className="text-2xl font-bold tracking-tight text-foreground">
                                {plan.label}
                            </p>
                            <p className="mt-1 text-sm text-muted-foreground tabular-nums">
                                {formatNumber(plan.monthly_price)} FCFA / mois
                            </p>
                            <p className="mt-4 text-lg font-bold text-foreground">
                                {plan.grace_until
                                    ? `Échéance dépassée le ${ends}`
                                    : plan.next
                                      ? `Jusqu’au ${ends}`
                                      : ends
                                        ? `${status === 'expiring' ? 'Échéance' : 'Prochain renouvellement'} le ${ends}`
                                        : 'Sans date d’échéance'}
                            </p>
                            {plan.grace_until && (
                                <p className="mt-1 text-sm text-foreground">
                                    Votre forfait reste ouvert jusqu’au{' '}
                                    {plan.grace_until}, puis votre espace passe
                                    en Starter.
                                </p>
                            )}
                            {plan.next && (
                                <p className="mt-1 text-sm text-foreground">
                                    Ensuite : {plan.next.label}, déjà payé.
                                </p>
                            )}
                        </>
                    )}

                    {plan.period &&
                        status !== 'expired' &&
                        !plan.grace_until && (
                            <div className="mt-4">
                                <div
                                    role="progressbar"
                                    aria-label="Avancement de la période"
                                    aria-valuenow={plan.period.day}
                                    aria-valuemin={0}
                                    aria-valuemax={plan.period.total}
                                    className="h-2 overflow-hidden rounded-full bg-muted"
                                >
                                    <div
                                        className={cn(
                                            'h-full rounded-full transition-[width] duration-200',
                                            soon ? 'bg-amber-500' : 'bg-brand',
                                        )}
                                        style={{
                                            width: `${(plan.period.day / plan.period.total) * 100}%`,
                                        }}
                                    />
                                </div>
                                <p className="mt-2 flex justify-between gap-3 text-sm text-muted-foreground tabular-nums">
                                    <span>
                                        Jour {plan.period.day} sur{' '}
                                        {plan.period.total}
                                    </span>
                                    <span>
                                        {plural(plan.days_left ?? 0, 'jour')}{' '}
                                        {(plan.days_left ?? 0) > 1
                                            ? 'restants'
                                            : 'restant'}
                                    </span>
                                </p>
                            </div>
                        )}

                    {plan.over && (
                        <p className="mt-4 rounded-xl border border-border bg-muted p-4 text-sm text-foreground">
                            Vous utilisez plus que ce que comprend {plan.label}.
                            Rien n’est supprimé. Le forfait{' '}
                            <b>{short(plan.over.fit)}</b> correspond à votre
                            réseau.
                        </p>
                    )}

                    <div className="mt-5 flex flex-col gap-3 sm:flex-row sm:flex-wrap">
                        <button
                            type="button"
                            onClick={compare}
                            className={solidButton}
                        >
                            {status === 'trial'
                                ? 'Choisir mon forfait'
                                : status === 'expired'
                                  ? 'Reprendre un forfait'
                                  : 'Changer de forfait'}
                        </button>
                        {settled ? null : payable && paid ? (
                            <Link
                                href={checkoutUrl(current)}
                                className={outlineButton}
                            >
                                Payer par Mobile Money
                            </Link>
                        ) : payable ? (
                            <button
                                type="button"
                                onClick={compare}
                                className={outlineButton}
                            >
                                Payer par Mobile Money
                            </button>
                        ) : (
                            <a
                                href={askPayment}
                                target="_blank"
                                rel="noreferrer"
                                className={outlineButton}
                            >
                                Payer par Mobile Money
                            </a>
                        )}
                        {payments[0] && (
                            <a
                                href={download(payments[0].uuid).url}
                                download
                                className={outlineButton}
                            >
                                <Download aria-hidden className="size-4" />
                                Télécharger la facture
                            </a>
                        )}
                    </div>
                    {status === 'trial' && (
                        <p className="mt-3 text-sm text-muted-foreground">
                            Sans engagement, vos données sont conservées.
                        </p>
                    )}
                </div>

                <div className="flex flex-col gap-6">
                    <div className="flex flex-col gap-4">
                        {QUOTAS.map(({ key, label }) => (
                            <QuotaBar
                                key={key}
                                label={label}
                                used={plan.usage[key]}
                                limit={plan.limits[key] ?? null}
                            />
                        ))}
                        {high.length > 0 && !plan.over && (
                            <p className="text-sm text-foreground">
                                Vous approchez de vos limites.{' '}
                                {suggestPack && (
                                    <>
                                        Pack de{' '}
                                        {pricing.packs.hostesses.hostesses}{' '}
                                        hôtesses et{' '}
                                        {pricing.packs.hostesses.sites} points
                                        de vente :{' '}
                                        <b>
                                            {formatNumber(
                                                pricing.packs.hostesses.price,
                                            )}{' '}
                                            FCFA / mois
                                        </b>
                                        .{' '}
                                    </>
                                )}
                                {current !== 'entreprise' && (
                                    <>
                                        Forfait supérieur :{' '}
                                        <b>{short(next(current))}</b>.
                                    </>
                                )}
                            </p>
                        )}
                    </div>
                    <div className="border-t border-border pt-4">
                        <h3 className="mb-1 text-sm font-bold text-foreground">
                            Historique des paiements
                        </h3>
                        <PaymentHistory payments={payments} />
                    </div>
                </div>
            </div>
        </section>
    );

    return (
        <>
            <PlanBanner plan={plan} onChoose={compare} />
            {urgent && <div className="mb-6">{card}</div>}
            {children}
            {!urgent && <div className="mt-6">{card}</div>}

            <Dialog
                open={comparing !== null}
                onOpenChange={(open) => !open && setComparing(null)}
            >
                <DialogContent className="max-h-dvh overflow-y-auto rounded-none p-5 max-sm:h-dvh max-sm:max-w-none sm:max-h-[90dvh] sm:max-w-2xl sm:rounded-2xl">
                    <DialogTitle>Comparer les forfaits</DialogTitle>
                    <DialogDescription>
                        {payable
                            ? 'Choisissez un forfait, puis payez par Mobile Money.'
                            : 'Votre choix est transmis à notre équipe sur WhatsApp, qui active le forfait après paiement.'}
                    </DialogDescription>
                    {comparing && (
                        <PlanComparator
                            key={comparing.join()}
                            pricing={pricing}
                            initialA={comparing[0]}
                            initialB={comparing[1]}
                            renderAction={(p) =>
                                p.key === current && paid ? (
                                    <span className="flex min-h-11 items-center justify-center text-center text-sm text-muted-foreground">
                                        Forfait actuel
                                    </span>
                                ) : payable && p.price > 0 ? (
                                    <Link
                                        href={checkoutUrl(p.key)}
                                        className={solidButton}
                                    >
                                        Choisir {p.short}
                                    </Link>
                                ) : (
                                    <a
                                        href={whatsappLink(
                                            `Bonjour Motriks, je souhaite passer ${company} au forfait ${p.label}.`,
                                        )}
                                        target="_blank"
                                        rel="noreferrer"
                                        className={solidButton}
                                    >
                                        Choisir {p.short}
                                    </a>
                                )
                            }
                        />
                    )}
                </DialogContent>
            </Dialog>
        </>
    );
}
