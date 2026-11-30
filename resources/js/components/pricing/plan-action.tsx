import { Link } from '@inertiajs/react';
import { register } from '@/routes';
import {
    checkoutUrl,
    outlineButton,
    solidButton,
    whatsappLink,
    type Billing,
    type PricingPlan,
} from './types';

/** Bouton d'un forfait : paiement si le gérant connecté peut payer, sinon inscription ou WhatsApp. */
export function PlanAction({
    plan,
    solid,
    payable,
    billing,
}: {
    plan: PricingPlan;
    solid: boolean;
    payable: boolean;
    billing: Billing;
}) {
    const className = solid ? solidButton : outlineButton;

    if (payable && plan.price > 0) {
        return (
            <Link href={checkoutUrl(plan.key, billing)} className={className}>
                Choisir {plan.short}
            </Link>
        );
    }

    if (plan.key === 'entreprise') {
        return (
            <a
                href={whatsappLink(
                    'Bonjour Motriks, je souhaite parler du forfait Entreprise.',
                )}
                target="_blank"
                rel="noreferrer"
                className={className}
            >
                Parler à l’équipe
            </a>
        );
    }

    return (
        <Link href={register()} className={className}>
            {plan.key === 'starter'
                ? 'Créer mon compte'
                : 'Essayer 1 mois gratuit'}
        </Link>
    );
}
