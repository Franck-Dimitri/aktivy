import { cn } from '@/lib/utils';
import type { Billing } from './types';

const OPTIONS: { value: Billing; label: string }[] = [
    { value: 'monthly', label: 'Mensuel' },
    { value: 'annual', label: 'Annuel' },
];

/** Choix du paiement au mois ou à l'année. */
export function BillingToggle({
    value,
    onChange,
    annualMonths,
}: {
    value: Billing;
    onChange: (value: Billing) => void;
    annualMonths: number;
}) {
    return (
        <div
            role="group"
            aria-label="Période de paiement"
            className="flex w-full rounded-2xl border border-border bg-card p-1 sm:inline-flex sm:w-auto"
        >
            {OPTIONS.map((o) => (
                <button
                    key={o.value}
                    type="button"
                    aria-pressed={value === o.value}
                    onClick={() => onChange(o.value)}
                    className={cn(
                        'flex min-h-11 flex-1 flex-wrap items-center justify-center gap-x-2 gap-y-1 rounded-xl px-3 py-1.5 text-sm font-bold transition-colors duration-150 focus-visible:ring-2 focus-visible:ring-brand focus-visible:outline-none sm:flex-none sm:flex-nowrap sm:px-4 sm:py-0',
                        value === o.value
                            ? 'bg-brand-soft text-brand-text'
                            : 'text-muted-foreground hover:text-foreground',
                    )}
                >
                    {o.label}
                    {o.value === 'annual' && annualMonths < 12 && (
                        <span className="rounded-full bg-brand px-2 py-0.5 text-xs whitespace-nowrap text-white">
                            {12 - annualMonths} mois offerts
                        </span>
                    )}
                </button>
            ))}
        </div>
    );
}
