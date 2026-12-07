import type { PlanState } from '@/components/plans/plan-usage';
import { CONTACT } from '@/lib/contact';
import { formatNumber } from '@/lib/format';

export type Billing = 'monthly' | 'annual';
export type PlanKey = 'starter' | 'pro' | 'business' | 'entreprise';

/** Forfait tel que défini dans config/plans.php (PlanPresenter::catalog). */
export type PricingPlan = {
    key: PlanKey;
    label: string;
    short: string;
    price: number;
    audience: string;
    limits: Record<string, number | null>;
    highlights: string[];
    summary: string[];
    accepts_packs: boolean;
};

export type FeatureValue = number | boolean | null;

export type PricingFeature = {
    key: string;
    label: string;
    unit: 'count' | 'days' | 'bool';
    values: Record<PlanKey, FeatureValue>;
};

export type Pricing = {
    plans: PricingPlan[];
    packs: {
        hostesses: { price: number; hostesses: number; sites: number };
        supervisors: { price: number; supervisors: number };
        commercials: { price: number; commercials: number };
    };
    features: PricingFeature[];
    annual_months: number;
    trial_days: number;
    recommended: PlanKey;
    /** Opérateurs Mobile Money acceptés. */
    operators: { name: string; url: string }[];
    countries: number;
};

export type SubscriptionStatus = 'trial' | 'active' | 'expiring' | 'expired';

export type SubscriptionState = PlanState & {
    status: SubscriptionStatus;
    period: { day: number; total: number } | null;
    over: { keys: string[]; fit: PlanKey } | null;
};

/** Prix affichés, calculés depuis le prix mensuel et le nombre de mois facturés à l'année. */
export function priceOf(price: number, billing: Billing, annualMonths: number) {
    const yearly = price * annualMonths;

    return {
        monthly: billing === 'annual' ? Math.round(yearly / 12) : price,
        yearly,
        savings: price * 12 - yearly,
    };
}

/** « 35 », « Illimité », « 30 jours », « 24 mois » ; null pour une fonction non comprise. */
export function featureText(
    value: FeatureValue,
    unit: PricingFeature['unit'],
): string | null {
    if (typeof value === 'boolean') return value ? 'Compris' : null;
    if (value === null) return 'Illimité';
    if (value === 0) return null;
    if (unit === 'days') {
        return value >= 365
            ? `${Math.round(value / 30.4)} mois`
            : `${value} jours`;
    }

    return formatNumber(value);
}

const weight = (v: FeatureValue) =>
    v === null ? Number.POSITIVE_INFINITY : Number(v);

/** Forfait le plus généreux sur une ligne ; null s'ils se valent. */
export function bestOf(a: FeatureValue, b: FeatureValue): 'a' | 'b' | null {
    if (weight(a) === weight(b)) return null;

    return weight(a) > weight(b) ? 'a' : 'b';
}

export const whatsappLink = (message: string) =>
    `${CONTACT.whatsappUrl}?text=${encodeURIComponent(message)}`;

export const checkoutUrl = (plan: PlanKey, billing: Billing = 'monthly') =>
    `/abonnement/payer?forfait=${plan}${billing === 'annual' ? '&periode=annuel' : ''}`;

const FOCUS =
    'focus-visible:ring-2 focus-visible:ring-brand focus-visible:ring-offset-2 focus-visible:ring-offset-background focus-visible:outline-none';

const BUTTON = `inline-flex min-h-11 items-center justify-center gap-2 rounded-xl px-5 text-center text-sm font-bold transition-colors duration-150 ${FOCUS}`;

export const solidButton = `${BUTTON} bg-brand text-white hover:bg-brand-hover`;
export const outlineButton = `${BUTTON} border border-border bg-card text-foreground hover:bg-muted`;
