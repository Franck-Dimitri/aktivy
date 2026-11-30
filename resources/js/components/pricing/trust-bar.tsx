import { CalendarX2, CreditCard, ShieldCheck } from 'lucide-react';

const ITEMS = [
    { icon: ShieldCheck, text: 'Paiement sécurisé' },
    { icon: CalendarX2, text: 'Sans engagement' },
    { icon: CreditCard, text: 'Essai sans carte bancaire' },
];

/** Réassurance sous les forfaits : des faits, aucun chiffre inventé. */
export function TrustBar({
    logos = [],
}: {
    logos?: { name: string; url: string }[];
}) {
    return (
        <div className="flex flex-col items-center gap-5">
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
            {logos.length > 0 && (
                <ul
                    aria-label="Moyens de paiement"
                    className="flex flex-wrap justify-center gap-3"
                >
                    {logos.map((l) => (
                        <li
                            key={l.url}
                            className="flex h-10 w-16 items-center justify-center rounded-xl border border-border bg-white p-2"
                        >
                            <img
                                src={l.url}
                                alt={l.name}
                                loading="lazy"
                                className="max-h-full max-w-full object-contain"
                            />
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}
