import { useState, type ReactNode } from 'react';
import { formatNumber } from '@/lib/format';
import { cn } from '@/lib/utils';
import {
    bestOf,
    featureText,
    priceOf,
    type Billing,
    type PlanKey,
    type Pricing,
    type PricingPlan,
} from './types';

function PlanSelect({
    id,
    label,
    value,
    plans,
    onChange,
}: {
    id: string;
    label: string;
    value: PlanKey;
    plans: PricingPlan[];
    onChange: (key: PlanKey) => void;
}) {
    return (
        <div className="min-w-0">
            <label
                htmlFor={id}
                className="mb-1.5 block text-sm text-muted-foreground"
            >
                {label}
            </label>
            <select
                id={id}
                value={value}
                onChange={(e) => onChange(e.target.value as PlanKey)}
                className="h-11 w-full rounded-xl border border-border bg-card px-3 text-base font-bold text-foreground focus-visible:ring-2 focus-visible:ring-brand focus-visible:outline-none"
            >
                {plans.map((p) => (
                    <option key={p.key} value={p.key}>
                        {p.short}
                    </option>
                ))}
            </select>
        </div>
    );
}

/** Compare deux forfaits ligne par ligne ; la meilleure valeur est en vert. */
export function PlanComparator({
    pricing,
    billing = 'monthly',
    initialA,
    initialB,
    renderAction,
}: {
    pricing: Pricing;
    billing?: Billing;
    initialA: PlanKey;
    initialB: PlanKey;
    renderAction: (plan: PricingPlan) => ReactNode;
}) {
    const [a, setA] = useState(initialA);
    const [b, setB] = useState(initialB);
    const [onlyDiff, setOnlyDiff] = useState(false);
    const plan = (key: PlanKey) =>
        pricing.plans.find((p) => p.key === key) ?? pricing.plans[0];
    const amount = (key: PlanKey) =>
        priceOf(plan(key).price, billing, pricing.annual_months).monthly;

    const rows = [
        {
            key: 'price',
            label: 'Prix par mois',
            texts: [a, b].map((k) => `${formatNumber(amount(k))} FCFA`),
            differs: amount(a) !== amount(b),
            // Pour le prix, le moins cher l'emporte
            best: bestOf(amount(b), amount(a)),
        },
        ...pricing.features.map((f) => ({
            key: f.key,
            label: f.label,
            texts: [a, b].map((k) => featureText(f.values[k], f.unit)),
            differs: f.values[a] !== f.values[b],
            best: bestOf(f.values[a], f.values[b]),
        })),
    ].filter((r) => !onlyDiff || r.differs);

    return (
        <div>
            <div className="grid grid-cols-2 gap-3 sm:gap-4 md:ml-[34%]">
                <PlanSelect
                    id="compare-a"
                    label="Forfait A"
                    value={a}
                    plans={pricing.plans}
                    onChange={setA}
                />
                <PlanSelect
                    id="compare-b"
                    label="Forfait B"
                    value={b}
                    plans={pricing.plans}
                    onChange={setB}
                />
            </div>
            <label className="mt-2 flex min-h-11 w-fit cursor-pointer items-center gap-3 text-sm text-foreground">
                <input
                    type="checkbox"
                    checked={onlyDiff}
                    onChange={(e) => setOnlyDiff(e.target.checked)}
                    className="size-5 accent-brand"
                />
                Voir seulement les différences
            </label>

            <dl className="mt-2 overflow-hidden rounded-2xl border border-border bg-card">
                {rows.length === 0 && (
                    <p className="p-5 text-sm text-muted-foreground">
                        Ces deux forfaits sont identiques.
                    </p>
                )}
                {rows.map((r) => (
                    <div
                        key={r.key}
                        className={cn(
                            'grid grid-cols-2 border-b border-border last:border-b-0 md:grid-cols-[34%_1fr_1fr]',
                            r.differs && 'bg-muted',
                        )}
                    >
                        <dt
                            className={cn(
                                'col-span-2 px-4 pt-3 text-sm md:col-span-1 md:py-3',
                                r.differs
                                    ? 'text-foreground'
                                    : 'text-muted-foreground',
                            )}
                        >
                            {r.label}
                        </dt>
                        {r.texts.map((text, i) => {
                            const best = r.best === (i === 0 ? 'a' : 'b');

                            return (
                                <dd
                                    key={i}
                                    className={cn(
                                        'px-4 pt-1 pb-3 text-sm tabular-nums md:py-3',
                                        best
                                            ? 'font-bold text-brand-text'
                                            : 'text-foreground',
                                    )}
                                >
                                    {text ?? (
                                        <span aria-label="Non compris">–</span>
                                    )}
                                    {best && (
                                        <span className="sr-only">
                                            {' '}
                                            (meilleure valeur)
                                        </span>
                                    )}
                                </dd>
                            );
                        })}
                    </div>
                ))}
            </dl>
            <div className="mt-4 grid grid-cols-2 gap-3 *:w-full sm:gap-4 md:ml-[34%]">
                <div className="grid">{renderAction(plan(a))}</div>
                <div className="grid">{renderAction(plan(b))}</div>
            </div>
        </div>
    );
}
