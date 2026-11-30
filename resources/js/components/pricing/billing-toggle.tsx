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
            className="inline-flex rounded-2xl border border-border bg-card p-1"
        >
            {OPTIONS.map((o) => (
                <button
                    key={o.value}
                    type="button"
                    aria-pressed={value === o.value}
                    onClick={() => onChange(o.value)}
                    className={cn(
                        'flex min-h-11 items-center gap-2 rounded-xl px-4 text-sm font-bold transition-colors duration-150 focus-visible:ring-2 focus-visible:ring-brand focus-visible:outline-none',
                        value === o.value
                            ? 'bg-brand-soft text-brand-text'
                            : 'text-muted-foreground hover:text-foreground',
                    )}
                >
                    {o.label}
                    {o.value === 'annual' && annualMonths < 12 && (
                        <span className="rounded-full bg-brand px-2 py-0.5 text-xs text-white">
                            {12 - annualMonths} mois offerts
                        </span>
                    )}
                </button>
            ))}
        </div>
    );
}
