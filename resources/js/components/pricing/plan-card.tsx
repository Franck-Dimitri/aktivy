import { Check } from 'lucide-react';
import type { ReactNode } from 'react';
import { formatNumber } from '@/lib/format';
import { cn } from '@/lib/utils';
import { priceOf, type Billing, type PricingPlan } from './types';

/** Carte d'un forfait : prix en gros, points forts, une action. */
export function PlanCard({
    plan,
    billing,
    annualMonths,
    recommended = false,
    action,
}: {
    plan: PricingPlan;
    billing: Billing;
    annualMonths: number;
    recommended?: boolean;
    action: ReactNode;
}) {
    const price = priceOf(plan.price, billing, annualMonths);
    const annual = billing === 'annual' && plan.price > 0;

    return (
        <article
            className={cn(
                'relative flex flex-col rounded-2xl bg-card p-6',
                recommended
                    ? 'border-2 border-brand xl:-translate-y-3'
                    : 'border border-border',
            )}
        >
            {recommended && (
                <span className="absolute -top-3 left-6 rounded-full bg-brand px-3 py-1 text-xs font-bold text-white">
                    Recommandé
                </span>
            )}
            <h3 className="text-lg font-bold text-foreground">{plan.short}</h3>
            <p className="mt-1 text-sm leading-relaxed text-muted-foreground xl:min-h-[5.5rem]">
                {plan.audience}
            </p>
            <p className="mt-5 flex flex-wrap items-baseline gap-x-2 text-foreground tabular-nums">
                <span className="text-4xl font-bold tracking-tight">
                    {formatNumber(price.monthly)}
                </span>
                <span className="text-sm text-muted-foreground">
                    FCFA / mois
                </span>
            </p>
            <div className="mt-1 text-sm text-muted-foreground tabular-nums xl:min-h-[3.75rem]">
                {annual && (
                    <>
                        <p>
                            <s
                                aria-label={`au lieu de ${formatNumber(plan.price)} FCFA`}
                            >
                                {formatNumber(plan.price)} FCFA
                            </s>{' '}
                            · {formatNumber(price.yearly)} FCFA par an
                        </p>
                        <p className="font-bold text-brand-text">
                            Vous économisez {formatNumber(price.savings)} FCFA
                            par an
                        </p>
                    </>
                )}
            </div>
            <ul className="mt-4 mb-6 flex flex-1 flex-col gap-2.5">
                {plan.summary.map((item) => (
                    <li
                        key={item}
                        className="flex gap-2.5 text-sm text-foreground"
                    >
                        <Check
                            aria-hidden
                            className="mt-0.5 size-4 shrink-0 text-brand-text"
                        />
                        {item}
                    </li>
                ))}
            </ul>
            {action}
        </article>
    );
}
