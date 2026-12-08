import { Coffee } from 'lucide-react';
import { cn } from '@/lib/utils';

function dayMonth(iso: string) {
    return new Date(`${iso}T00:00:00`).toLocaleDateString('fr-FR', {
        day: 'numeric',
        month: 'long',
    });
}

/** Dimanche de la semaine qui commence ce lundi. */
function sundayOf(mondayIso: string) {
    const d = new Date(`${mondayIso}T00:00:00`);
    d.setDate(d.getDate() + 6);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

/**
 * Rapport fait un jour de repos de l'hôtesse. Quand il compte pour la semaine d'avant
 * (repos du lundi : elle rattrape l'objectif de la semaine qui s'achève), on le précise.
 */
export function RestDayBadge({
    countsForWeek,
    className,
    long = false,
}: {
    countsForWeek: string | null;
    className?: string;
    /** Précise dans le badge la semaine pour laquelle les ventes comptent. */
    long?: boolean;
}) {
    const note = countsForWeek
        ? `Ses ventes comptent pour la semaine du ${dayMonth(countsForWeek)} au ${dayMonth(sundayOf(countsForWeek))}`
        : 'Ses ventes comptent pour cette semaine';

    return (
        <span
            title={`Travaillé un jour de repos. ${note}.`}
            className={cn(
                'inline-flex items-center gap-1 rounded-full bg-sky-50 px-2 py-0.5 text-[11px] font-semibold text-sky-800 ring-1 ring-sky-200',
                className,
            )}
        >
            <Coffee className="size-3" />
            Repos travaillé
            {long && countsForWeek && (
                <span className="font-medium text-sky-700">
                    {' '}
                    · compte pour la sem. du {dayMonth(countsForWeek)}
                </span>
            )}
        </span>
    );
}
