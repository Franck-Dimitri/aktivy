import { Download } from 'lucide-react';
import type { InvoiceItem } from '@/components/invoices/invoice-preview';
import { currencyLabel, formatNumber } from '@/lib/format';
import { download } from '@/routes/company/invoices';

/** Derniers paiements : date, montant, statut, facture PDF. Seuls les paiements reçus sont enregistrés. */
export function PaymentHistory({ payments }: { payments: InvoiceItem[] }) {
    if (payments.length === 0) {
        return (
            <p className="text-sm text-muted-foreground">
                Aucun paiement pour le moment.
            </p>
        );
    }

    return (
        <ul className="divide-y divide-border">
            {payments.map((p) => (
                <li
                    key={p.uuid}
                    className="flex items-center gap-3 py-2 text-sm tabular-nums"
                >
                    <div className="min-w-0 flex-1">
                        <p className="font-bold text-foreground">
                            {formatNumber(p.amount)} {currencyLabel(p.currency)}
                        </p>
                        <p className="text-muted-foreground">{p.paid_at}</p>
                    </div>
                    <span className="rounded-full bg-brand-soft px-2.5 py-1 text-xs font-bold text-brand-text">
                        Payé
                    </span>
                    <a
                        href={download(p.uuid).url}
                        download
                        aria-label={`Télécharger la facture ${p.invoice_number}`}
                        className="flex size-11 items-center justify-center rounded-xl text-muted-foreground transition-colors duration-150 hover:bg-muted hover:text-foreground focus-visible:ring-2 focus-visible:ring-brand focus-visible:outline-none"
                    >
                        <Download aria-hidden className="size-4" />
                    </a>
                </li>
            ))}
        </ul>
    );
}
