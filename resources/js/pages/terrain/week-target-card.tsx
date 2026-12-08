import { Coffee, Flame, PartyPopper, Target } from 'lucide-react';
import { cn } from '@/lib/utils';
import { formatAmount } from '@/lib/format';
import { localDay } from '@/lib/outbox';

export type WeekTarget = {
    target: number;
    actual: number;
    day: number;
    days_left: number;
    week_end: string;
    /** Aujourd'hui est un de ses jours de repos. */
    rest_day?: boolean;
    /** Repos en début de semaine : ce qu'elle vend aujourd'hui compte pour la semaine qui s'achève. */
    catch_up?: boolean;
    /** Jours de repos du début de la semaine suivante, qui compteraient encore pour celle-ci. */
    catch_up_days?: number;
    /** Jours de repos en tête de semaine (lundi, lundi + mardi…), 0 sans repos en début de semaine. */
    leading_rest?: number;
};

/**
 * Recalcule la position dans la semaine avec la date du téléphone. Hors ligne, l'accueil gardé en
 * mémoire peut dater de la veille : ouvert dimanche, il doit montrer lundi le rattrapage du jour
 * de repos. Renvoie null quand la semaine affichée est finie pour de bon (nouvelle semaine, pas
 * encore chargée) : mieux vaut ne rien montrer qu'un objectif dépassé.
 */
export function onDate(target: WeekTarget, today: string): WeekTarget | null {
    const end = new Date(`${target.week_end}T00:00:00`);
    const now = new Date(`${today}T00:00:00`);
    // Jours écoulés depuis le dimanche de fin (négatif : la semaine est en cours)
    const afterEnd = Math.round((now.getTime() - end.getTime()) / 86_400_000);
    const leading = target.leading_rest ?? 0;

    if (afterEnd <= 0) {
        return {
            ...target,
            day: 7 + afterEnd,
            days_left: Math.abs(afterEnd),
            catch_up: false,
            catch_up_days: leading,
        };
    }

    if (afterEnd <= leading) {
        return {
            ...target,
            day: 7,
            days_left: leading - afterEnd,
            rest_day: true,
            catch_up: true,
            catch_up_days: 0,
        };
    }

    return null;
}

const LONG_DAYS = ['lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];

function weekEndLabel(iso: string) {
    return new Date(`${iso}T00:00:00`).toLocaleDateString('fr-FR', {
        day: 'numeric',
        month: 'long',
    });
}

/**
 * Objectif de la semaine fixé par le responsable : jauge, jours de la semaine
 * et montant à réaliser par jour restant pour l'atteindre.
 */
export function WeekTargetCard({ target: kept }: { target: WeekTarget }) {
    const target = onDate(kept, localDay());
    if (!target) return null;

    const pct = Math.min(100, (target.actual / target.target) * 100);
    const reached = target.actual >= target.target;
    const remaining = Math.max(0, target.target - target.actual);
    // Jours restants en comptant aujourd'hui
    const daysToGo = target.days_left + 1;
    const perDay = remaining / daysToGo;
    // À ce stade de la semaine, la part attendue de l'objectif
    const expectedPct = (target.day / 7) * 100;
    const ahead = pct >= expectedPct;

    return (
        <section className="relative overflow-hidden rounded-2xl bg-[#04281a] p-5 text-white shadow-lg shadow-green-950/15">
            <div
                aria-hidden
                className="pointer-events-none absolute -top-16 -right-12 size-48 rounded-full bg-motriks/40 blur-3xl"
            />

            <div className="relative flex items-start justify-between gap-3">
                <div>
                    <p className="flex items-center gap-1.5 text-[11px] font-semibold tracking-[0.12em] text-green-300 uppercase">
                        <Target className="size-3.5" />
                        Objectif de la semaine
                    </p>
                    <p className="mt-2 text-2xl font-bold tracking-tight tabular-nums">
                        {formatAmount(target.actual)}
                        <span className="text-base font-medium text-green-200/60">
                            {' '}
                            / {formatAmount(target.target)} FCFA
                        </span>
                    </p>
                </div>
                <span
                    className={cn(
                        'rounded-full px-2.5 py-1 text-[11px] font-semibold tabular-nums',
                        reached
                            ? 'bg-green-400 text-[#04281a]'
                            : 'bg-white/10 text-green-100',
                    )}
                >
                    {Math.round(pct)} %
                </span>
            </div>

            <div className="relative mt-4 h-2 overflow-hidden rounded-full bg-white/10">
                <div
                    className="h-full rounded-full bg-gradient-to-r from-green-400 to-emerald-300 transition-[width] duration-700"
                    style={{ width: `${Math.max(pct, 2)}%` }}
                />
            </div>

            {/* Lundi → dimanche */}
            <div className="relative mt-3 grid grid-cols-7 gap-1" aria-hidden>
                {['L', 'M', 'M', 'J', 'V', 'S', 'D'].map((d, i) => (
                    <span
                        key={i}
                        className={cn(
                            'flex h-6 items-center justify-center rounded-md text-[10px] font-semibold',
                            i + 1 < target.day || target.catch_up
                                ? 'bg-white/10 text-green-100/70'
                                : i + 1 === target.day
                                  ? 'bg-green-400 text-[#04281a]'
                                  : 'text-green-100/40 ring-1 ring-white/10 ring-inset',
                        )}
                    >
                        {d}
                    </span>
                ))}
            </div>

            {target.catch_up && (
                <p className="relative mt-4 flex items-start gap-2 rounded-xl bg-amber-300/15 px-3 py-2.5 text-[13px] leading-relaxed text-amber-50">
                    <Coffee className="mt-0.5 size-4 shrink-0 text-amber-300" />
                    <span>
                        <strong className="font-semibold text-white">
                            Jour de repos.
                        </strong>{' '}
                        Si vous travaillez aujourd’hui, vos ventes comptent pour
                        la semaine qui s’est terminée dimanche{' '}
                        {weekEndLabel(target.week_end)}.
                    </span>
                </p>
            )}

            <p className="relative mt-4 flex items-start gap-2 text-sm leading-relaxed text-green-50/90">
                {reached ? (
                    <>
                        <PartyPopper className="mt-0.5 size-4 shrink-0 text-green-300" />
                        Objectif atteint, bravo ! Chaque vente en plus compte
                        pour l’équipe.
                    </>
                ) : (
                    <>
                        <Flame
                            className={cn(
                                'mt-0.5 size-4 shrink-0',
                                ahead ? 'text-green-300' : 'text-amber-300',
                            )}
                        />
                        <span>
                            Encore{' '}
                            <strong className="font-semibold text-white tabular-nums">
                                {formatAmount(remaining)} FCFA
                            </strong>
                            {daysToGo > 1 ? (
                                <>
                                    {' '}
                                    en {daysToGo} jours, soit environ{' '}
                                    <strong className="font-semibold text-white tabular-nums">
                                        {formatAmount(perDay)} FCFA
                                    </strong>{' '}
                                    par jour.
                                </>
                            ) : target.catch_up ? (
                                ' aujourd’hui pour atteindre l’objectif.'
                            ) : (
                                ' aujourd’hui, dernier jour de la semaine.'
                            )}
                            {!target.catch_up &&
                                (target.catch_up_days ?? 0) > 0 &&
                                target.days_left <= 1 &&
                                ` Vous pouvez aussi rattraper ${
                                    target.catch_up_days === 1
                                        ? 'lundi, votre jour de repos'
                                        : `de lundi à ${LONG_DAYS[(target.catch_up_days ?? 1) - 1]}, vos jours de repos`
                                } : vos ventes compteront pour cette semaine.`}
                            {ahead && daysToGo > 1 && ' Vous êtes en avance.'}
                        </span>
                    </>
                )}
            </p>
        </section>
    );
}
