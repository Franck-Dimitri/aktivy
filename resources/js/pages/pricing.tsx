import { Link } from '@inertiajs/react';
import { useState } from 'react';
import LandingFooter from '@/components/landing/footer';
import { Logo } from '@/components/landing/primitives';
import { BillingToggle } from '@/components/pricing/billing-toggle';
import { FeatureTable } from '@/components/pricing/feature-table';
import { PlanCard } from '@/components/pricing/plan-card';
import { PlanComparator } from '@/components/pricing/plan-comparator';
import { TrustBar } from '@/components/pricing/trust-bar';
import {
    checkoutUrl,
    outlineButton,
    solidButton,
    whatsappLink,
    type Billing,
    type Pricing,
    type PricingPlan,
} from '@/components/pricing/types';
import { Seo } from '@/components/seo';
import { formatNumber } from '@/lib/format';
import { contact, home, login, register } from '@/routes';

const FAQ = [
    {
        q: 'Que se passe-t-il à la fin de l’essai ?',
        a: 'Sans paiement, votre espace repasse en Starter, le forfait gratuit. Vos données sont conservées.',
    },
    {
        q: 'Quel forfait est ouvert pendant l’essai ?',
        a: 'Toute nouvelle entreprise essaie Motriks Business pendant 1 mois, gratuitement et sans carte bancaire, quel que soit le forfait choisi ensuite.',
    },
    {
        q: 'Puis-je changer de forfait ?',
        a: 'Oui, à tout moment : écrivez-nous depuis votre espace ou sur WhatsApp.',
    },
    {
        q: 'Comment fonctionne le paiement à l’année ?',
        a: 'Vous payez 10 mois et profitez de 12 mois.',
    },
];

function PlanAction({
    plan,
    solid,
    payable,
    billing,
}: {
    plan: PricingPlan;
    solid: boolean;
    payable: boolean;
    billing: Billing;
}) {
    const className = solid ? solidButton : outlineButton;

    if (payable && plan.price > 0) {
        return (
            <Link href={checkoutUrl(plan.key, billing)} className={className}>
                Choisir {plan.short}
            </Link>
        );
    }

    if (plan.key === 'entreprise') {
        return (
            <a
                href={whatsappLink(
                    'Bonjour Motriks, je souhaite parler du forfait Entreprise.',
                )}
                target="_blank"
                rel="noreferrer"
                className={className}
            >
                Parler à l’équipe
            </a>
        );
    }

    return (
        <Link href={register()} className={className}>
            {plan.key === 'starter'
                ? 'Créer mon compte'
                : 'Essayer 1 mois gratuit'}
        </Link>
    );
}

export default function PricingPage({
    pricing,
    paymentLogos,
    payable = false,
}: {
    pricing: Pricing;
    payable?: boolean;
    paymentLogos?: { name: string; url: string }[];
}) {
    const [billing, setBilling] = useState<Billing>('monthly');

    return (
        <>
            <Seo />
            <div className="min-h-dvh bg-background font-sans text-foreground antialiased">
                <header className="border-b border-border">
                    <div className="mx-auto flex max-w-6xl items-center justify-between gap-4 px-4 py-3 sm:px-6">
                        <Logo />
                        <nav
                            aria-label="Navigation"
                            className="flex items-center gap-1 text-sm font-bold"
                        >
                            <Link
                                href={home()}
                                className="hidden min-h-11 items-center px-3 text-muted-foreground transition-colors duration-150 hover:text-foreground sm:flex"
                            >
                                Accueil
                            </Link>
                            <Link
                                href={contact()}
                                className="hidden min-h-11 items-center px-3 text-muted-foreground transition-colors duration-150 hover:text-foreground sm:flex"
                            >
                                Contact
                            </Link>
                            <Link
                                href={login()}
                                className="flex min-h-11 items-center px-3 text-foreground"
                            >
                                Connexion
                            </Link>
                        </nav>
                    </div>
                </header>

                <main className="mx-auto max-w-6xl px-4 py-14 sm:px-6 sm:py-20">
                    <div className="mx-auto max-w-2xl text-center">
                        <h1 className="text-3xl font-bold tracking-tight text-balance sm:text-5xl">
                            Des tarifs simples et transparents
                        </h1>
                        <p className="mt-4 text-base text-muted-foreground">
                            Commencez gratuitement, changez de forfait quand
                            votre équipe grandit.
                        </p>
                        <div className="mt-8">
                            <BillingToggle
                                value={billing}
                                onChange={setBilling}
                                annualMonths={pricing.annual_months}
                            />
                        </div>
                    </div>

                    <div className="mt-14 grid gap-6 sm:grid-cols-2 xl:grid-cols-4">
                        {pricing.plans.map((plan) => {
                            const recommended =
                                plan.key === pricing.recommended;

                            return (
                                <PlanCard
                                    key={plan.key}
                                    plan={plan}
                                    billing={billing}
                                    annualMonths={pricing.annual_months}
                                    recommended={recommended}
                                    action={
                                        <PlanAction
                                            payable={payable}
                                            billing={billing}
                                            plan={plan}
                                            solid={recommended}
                                        />
                                    }
                                />
                            );
                        })}
                    </div>

                    <div className="mt-12">
                        <TrustBar logos={paymentLogos} />
                        <p className="mt-6 text-center text-sm text-muted-foreground">
                            Packs d’extension : +
                            {pricing.packs.hostesses.hostesses} hôtesses et +
                            {pricing.packs.hostesses.sites} points de vente pour{' '}
                            {formatNumber(pricing.packs.hostesses.price)} FCFA
                            par mois, +{pricing.packs.supervisors.supervisors}{' '}
                            superviseur pour{' '}
                            {formatNumber(pricing.packs.supervisors.price)} FCFA
                            par mois.
                        </p>
                    </div>

                    <section className="mt-20">
                        <h2 className="text-2xl font-bold tracking-tight">
                            Comparer deux forfaits
                        </h2>
                        <div className="mt-6">
                            <PlanComparator
                                pricing={pricing}
                                billing={billing}
                                initialA="pro"
                                initialB={pricing.recommended}
                                renderAction={(plan) => (
                                    <PlanAction
                                        payable={payable}
                                        billing={billing}
                                        plan={plan}
                                        solid={plan.key === pricing.recommended}
                                    />
                                )}
                            />
                        </div>
                    </section>

                    <section className="mt-20">
                        <h2 className="text-2xl font-bold tracking-tight">
                            Toutes les fonctionnalités
                        </h2>
                        <div className="mt-6">
                            <FeatureTable pricing={pricing} />
                        </div>
                    </section>

                    <section className="mt-20">
                        <h2 className="text-2xl font-bold tracking-tight">
                            Questions fréquentes
                        </h2>
                        <div className="mt-6 divide-y divide-border rounded-2xl border border-border bg-card">
                            {FAQ.map((f) => (
                                <details key={f.q} className="group px-5">
                                    <summary className="flex min-h-14 cursor-pointer items-center text-sm font-bold focus-visible:ring-2 focus-visible:ring-brand focus-visible:outline-none">
                                        {f.q}
                                    </summary>
                                    <p className="pb-5 text-sm leading-relaxed text-muted-foreground">
                                        {f.a}
                                    </p>
                                </details>
                            ))}
                        </div>
                    </section>
                </main>

                <LandingFooter paymentLogos={paymentLogos} />
            </div>
        </>
    );
}
