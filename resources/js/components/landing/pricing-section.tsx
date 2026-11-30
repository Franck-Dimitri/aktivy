import { Link } from '@inertiajs/react';
import { useState } from 'react';
import { SectionTitle } from '@/components/landing/primitives';
import { BillingToggle } from '@/components/pricing/billing-toggle';
import { PlanAction } from '@/components/pricing/plan-action';
import { PlanCard } from '@/components/pricing/plan-card';
import { TrustBar } from '@/components/pricing/trust-bar';
import {
    outlineButton,
    type Billing,
    type Pricing,
} from '@/components/pricing/types';
import { pricing as pricingPage } from '@/routes';

/* Tarifs : les mêmes cartes que la page /tarifs, qui porte la comparaison complète */
export function PricingSection({
    pricing,
    payable,
}: {
    pricing: Pricing;
    payable: boolean;
}) {
    const [billing, setBilling] = useState<Billing>('monthly');

    return (
        <section
            id="tarifs"
            className="theme-light scroll-mt-24 bg-slate-50 py-20"
        >
            <div className="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                <SectionTitle
                    eyebrow="Tarifs"
                    title="Des tarifs simples et transparents"
                    text="Commencez gratuitement, changez de forfait quand votre équipe grandit."
                />

                <div className="mt-10 flex justify-center">
                    <BillingToggle
                        value={billing}
                        onChange={setBilling}
                        annualMonths={pricing.annual_months}
                    />
                </div>

                <div className="mt-12 grid gap-6 sm:grid-cols-2 xl:grid-cols-4">
                    {pricing.plans.map((plan) => {
                        const recommended = plan.key === pricing.recommended;

                        return (
                            <PlanCard
                                key={plan.key}
                                plan={plan}
                                billing={billing}
                                annualMonths={pricing.annual_months}
                                recommended={recommended}
                                action={
                                    <PlanAction
                                        plan={plan}
                                        solid={recommended}
                                        payable={payable}
                                        billing={billing}
                                    />
                                }
                            />
                        );
                    })}
                </div>

                <div className="mt-10 flex flex-col items-center gap-3 text-center">
                    <p className="text-sm text-slate-600">
                        Hôtesses, points de vente, stocks, rapports : voyez ce
                        que comprend chaque forfait, ligne par ligne.
                    </p>
                    <Link
                        href={`${pricingPage().url}#comparer`}
                        className={outlineButton}
                    >
                        Comparer les forfaits
                    </Link>
                </div>

                <div className="mt-12">
                    <TrustBar
                        operators={pricing.operators}
                        countries={pricing.countries}
                    />
                </div>
            </div>
        </section>
    );
}
