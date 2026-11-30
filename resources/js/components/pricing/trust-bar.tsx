import { CalendarX2, CreditCard, ShieldCheck } from 'lucide-react';

const ITEMS = [
    { icon: ShieldCheck, text: 'Paiement sécurisé' },
    { icon: CalendarX2, text: 'Sans engagement' },
    { icon: CreditCard, text: 'Essai sans carte bancaire' },
];

/** Réassurance sous les forfaits : des faits, aucun chiffre inventé. */
export function TrustBar({
    operators,
    countries,
}: {
    operators: string[];
    countries: number;
}) {
    return (
        <div className="flex flex-col items-center gap-6">
            <ul className="flex flex-wrap justify-center gap-x-8 gap-y-3">
                {ITEMS.map(({ icon: Icon, text }) => (
                    <li
                        key={text}
                        className="flex items-center gap-2 text-sm text-foreground"
                    >
                        <Icon aria-hidden className="size-4 text-brand-text" />
                        {text}
                    </li>
                ))}
            </ul>
            <div className="text-center">
                <p className="text-sm text-muted-foreground">
                    Payez par Mobile Money depuis {countries} pays
                </p>
                <ul
                    aria-label="Opérateurs Mobile Money"
                    className="mt-3 flex flex-wrap justify-center gap-2"
                >
                    {operators.map((name) => (
                        <li
                            key={name}
                            className="rounded-full border border-border bg-card px-4 py-2 text-sm font-bold text-foreground"
                        >
                            {name}
                        </li>
                    ))}
                </ul>
            </div>
        </div>
    );
}
