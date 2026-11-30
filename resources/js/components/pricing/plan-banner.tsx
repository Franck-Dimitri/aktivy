import { X } from 'lucide-react';
import { useEffect, useState } from 'react';
import type { SubscriptionState } from './types';

/** Jalons de rappel avant l'échéance (mêmes jours que les notifications). */
const MILESTONES = [1, 3, 7];

/** Rappel d'échéance à J-7, J-3 et J-1 ; fermé, il revient au jalon suivant. */
export function PlanBanner({
    plan,
    onChoose,
}: {
    plan: SubscriptionState;
    onChoose: () => void;
}) {
    const [visible, setVisible] = useState(false);
    const days = plan.days_left;
    const milestone =
        (plan.status === 'trial' || plan.status === 'expiring') &&
        !plan.next &&
        days !== null
            ? MILESTONES.find((m) => days <= m)
            : undefined;
    const key = `motriks.echeance.${plan.ends_on_iso}.${plan.grace_until ? 'tolerance' : milestone}`;

    useEffect(() => {
        let closed = false;
        try {
            closed = window.localStorage.getItem(key) === '1';
        } catch {
            // préférence illisible : le rappel s'affiche
        }
        setVisible(milestone !== undefined && !closed);
    }, [key, milestone]);

    if (!visible) return null;

    const close = () => {
        setVisible(false);
        try {
            window.localStorage.setItem(key, '1');
        } catch {
            // préférence non gardée : le rappel reviendra au prochain chargement
        }
    };
    const what = plan.status === 'trial' ? 'Votre essai' : 'Votre forfait';
    const when = plan.grace_until
        ? 'a dépassé son échéance'
        : days === 0
          ? 'se termine aujourd’hui'
          : `se termine dans ${days} jour${days === 1 ? '' : 's'}`;

    return (
        <div
            role="status"
            className="mb-6 flex items-center gap-2 rounded-2xl border border-amber-300 bg-amber-50 py-1 pr-1 pl-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200"
        >
            <p className="flex-1 py-2">
                <b>
                    {what} {when}
                </b>
                {plan.grace_until
                    ? ` : accès ouvert jusqu’au ${plan.grace_until}.`
                    : `, le ${plan.ends_on}.`}{' '}
                <button
                    type="button"
                    onClick={onChoose}
                    className="inline-flex min-h-11 items-center font-bold underline underline-offset-4"
                >
                    {plan.status === 'trial'
                        ? 'Choisir mon forfait'
                        : 'Renouveler'}
                </button>
            </p>
            <button
                type="button"
                onClick={close}
                aria-label="Fermer le rappel"
                className="flex size-11 shrink-0 items-center justify-center rounded-xl hover:bg-amber-100 dark:hover:bg-amber-900"
            >
                <X aria-hidden className="size-4" />
            </button>
        </div>
    );
}
