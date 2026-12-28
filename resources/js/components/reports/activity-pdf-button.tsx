import { usePage } from '@inertiajs/react';
import { CalendarRange, FileDown } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { buttonClass } from '@/components/page/buttons';
import { Modal } from '@/components/page/modal';
import { ModalFooter } from '@/components/sites/show/ui';
import { cn } from '@/lib/utils';

/*
 * Rapport d'activité en PDF : le bouton, puis le choix de la période (semaine du mardi au lundi, mois,
 * ou dates libres). Le serveur calcule les dates exactes dans le fuseau de l'entreprise.
 */

export type ActivityQuery = {
    period: 'week' | 'month' | 'custom';
    date?: string;
    from?: string;
    to?: string;
};

type Choice = 'week' | 'last-week' | 'month' | 'last-month' | 'custom';

const CHOICES: { value: Choice; label: string; hint: string }[] = [
    { value: 'week', label: 'Cette semaine', hint: 'du mardi au lundi' },
    {
        value: 'last-week',
        label: 'Semaine dernière',
        hint: 'du mardi au lundi',
    },
    { value: 'month', label: 'Ce mois-ci', hint: 'depuis le 1er' },
    { value: 'last-month', label: 'Mois dernier', hint: 'mois complet' },
    { value: 'custom', label: 'Autres dates', hint: 'du … au …' },
];

const iso = (d: Date) =>
    `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;

/** Période demandée au serveur pour ce choix. */
export function activityQuery(
    choice: Choice,
    from: string,
    to: string,
    today = new Date(),
): ActivityQuery {
    switch (choice) {
        case 'last-week': {
            const d = new Date(today);
            d.setDate(d.getDate() - 7);

            return { period: 'week', date: iso(d) };
        }
        case 'month':
            return { period: 'month', date: iso(today) };
        case 'last-month':
            return {
                period: 'month',
                date: iso(new Date(today.getFullYear(), today.getMonth(), 0)),
            };
        case 'custom':
            return { period: 'custom', from, to };
        default:
            return { period: 'week', date: iso(today) };
    }
}

const fieldClass =
    'h-11 w-full rounded-xl border border-slate-200 bg-white px-3 text-base tabular-nums focus-visible:ring-2 focus-visible:ring-motriks/40 focus-visible:outline-none sm:text-sm';

/**
 * Bouton « Rapport d'activité » ; caché si le forfait n'a pas le module « Reporting & documents ».
 * `url` construit l'adresse du PDF (route de l'équipe, de l'hôtesse ou du commercial).
 */
export function ActivityPdfButton({
    url,
    description,
    className,
}: {
    url: (query: ActivityQuery) => string;
    description: string;
    className?: string;
}) {
    const { auth } = usePage().props;
    const [open, setOpen] = useState(false);
    const [choice, setChoice] = useState<Choice>('week');
    const today = iso(new Date());
    const [from, setFrom] = useState(() => today.slice(0, 8) + '01');
    const [to, setTo] = useState(today);

    if (!auth.modules.includes('reporting')) {
        return null;
    }

    const invalid = choice === 'custom' && (!from || !to || from > to);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (invalid) return;
        // Téléchargement direct : la page reste en place
        window.location.href = url(activityQuery(choice, from, to));
        setOpen(false);
    };

    return (
        <>
            <button
                type="button"
                onClick={() => setOpen(true)}
                className={cn(buttonClass('secondary', 'md'), className)}
            >
                <FileDown className="size-4" />
                Rapport d’activité
            </button>
            {open && (
                <Modal
                    onClose={() => setOpen(false)}
                    title="Rapport d’activité"
                    description={description}
                    icon={<CalendarRange />}
                >
                    <form
                        onSubmit={submit}
                        className="flex min-h-0 flex-1 flex-col"
                    >
                        <div className="flex flex-1 flex-col gap-4 overflow-y-auto px-6 py-5">
                            <fieldset className="grid gap-2">
                                <legend className="mb-2 text-sm font-semibold text-ink">
                                    Période
                                </legend>
                                {CHOICES.map((c) => (
                                    <label
                                        key={c.value}
                                        className={cn(
                                            'flex min-h-11 cursor-pointer items-center gap-3 rounded-xl border px-3.5 py-2 text-sm transition-colors',
                                            choice === c.value
                                                ? 'border-motriks bg-motriks-soft/50'
                                                : 'border-slate-200 hover:bg-slate-50',
                                        )}
                                    >
                                        <input
                                            type="radio"
                                            name="period"
                                            value={c.value}
                                            checked={choice === c.value}
                                            onChange={() => setChoice(c.value)}
                                            className="size-4 accent-motriks"
                                        />
                                        <span className="font-medium text-ink">
                                            {c.label}
                                        </span>
                                        <span className="ml-auto text-xs text-slate-500">
                                            {c.hint}
                                        </span>
                                    </label>
                                ))}
                            </fieldset>
                            {choice === 'custom' && (
                                <div className="grid grid-cols-2 gap-3">
                                    <label className="grid gap-1.5 text-sm font-medium text-ink">
                                        Du
                                        <input
                                            type="date"
                                            value={from}
                                            max={to || undefined}
                                            onChange={(e) =>
                                                setFrom(e.target.value)
                                            }
                                            className={fieldClass}
                                            required
                                        />
                                    </label>
                                    <label className="grid gap-1.5 text-sm font-medium text-ink">
                                        Au
                                        <input
                                            type="date"
                                            value={to}
                                            min={from || undefined}
                                            onChange={(e) =>
                                                setTo(e.target.value)
                                            }
                                            className={fieldClass}
                                            required
                                        />
                                    </label>
                                </div>
                            )}
                        </div>
                        <ModalFooter
                            onCancel={() => setOpen(false)}
                            saving={false}
                            submitLabel="Télécharger le PDF"
                            savingLabel="Préparation…"
                            disabled={invalid}
                        />
                    </form>
                </Modal>
            )}
        </>
    );
}
