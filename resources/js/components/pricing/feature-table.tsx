import { Check } from 'lucide-react';
import { featureText, type Pricing } from './types';

/** Toutes les fonctions, forfait par forfait. Défile dans son propre cadre sur petit écran. */
export function FeatureTable({ pricing }: { pricing: Pricing }) {
    return (
        <div
            role="region"
            aria-label="Tableau comparatif des forfaits"
            tabIndex={0}
            className="relative overflow-x-auto rounded-2xl border border-border bg-card focus-visible:ring-2 focus-visible:ring-brand focus-visible:outline-none"
        >
            <table className="w-full min-w-[640px] border-collapse text-left text-sm">
                <thead>
                    <tr className="border-b border-border">
                        <th
                            scope="col"
                            className="sticky left-0 w-40 bg-card px-4 py-4 font-bold text-foreground sm:w-64"
                        >
                            Fonctionnalités
                        </th>
                        {pricing.plans.map((p) => (
                            <th
                                key={p.key}
                                scope="col"
                                className="px-4 py-4 font-bold text-foreground"
                            >
                                {p.short}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {pricing.features.map((f) => (
                        <tr
                            key={f.key}
                            className="border-b border-border last:border-b-0"
                        >
                            <th
                                scope="row"
                                className="sticky left-0 bg-card px-4 py-3 font-normal text-muted-foreground"
                            >
                                {f.label}
                            </th>
                            {pricing.plans.map((p) => {
                                const value = f.values[p.key];
                                const text = featureText(value, f.unit);

                                return (
                                    <td
                                        key={p.key}
                                        className="px-4 py-3 text-foreground tabular-nums"
                                    >
                                        {value === true ? (
                                            <>
                                                <Check
                                                    aria-hidden
                                                    className="size-4 text-brand-text"
                                                />
                                                <span className="sr-only">
                                                    Compris
                                                </span>
                                            </>
                                        ) : (
                                            (text ?? (
                                                <span aria-label="Non compris">
                                                    –
                                                </span>
                                            ))
                                        )}
                                    </td>
                                );
                            })}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
