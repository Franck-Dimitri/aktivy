import { useForm } from '@inertiajs/react';
import { BellRing } from 'lucide-react';
import { ActionButton } from '@/components/page/buttons';
import {
    Field,
    SelectInput,
    TextArea,
    TextInput,
} from '@/components/page/form-fields';
import { Modal } from '@/components/page/modal';
import { toastFormError } from '@/lib/form-toast';
import { cn } from '@/lib/utils';
import { reminder } from '@/routes/admin/companies';

type Template = {
    label: string;
    subject: string;
    message: string;
    link: 'abonnement' | 'accueil';
};

const TEMPLATES: Template[] = [
    {
        label: 'Abonnement',
        subject: 'Votre abonnement Motriks',
        message:
            'Bonjour,\n\nPensez à renouveler votre forfait Motriks pour garder toutes vos hôtesses et vos points de vente. Vous pouvez payer en ligne depuis votre page Abonnement.\n\nL’équipe Motriks reste disponible pour toute question.',
        link: 'abonnement',
    },
    {
        label: 'Reprendre l’application',
        subject: 'Votre équipe sur Motriks',
        message:
            'Bonjour,\n\nNous avons remarqué peu d’activité ces derniers jours. Vos hôtesses peuvent pointer et envoyer leurs rapports depuis leur téléphone : n’hésitez pas à nous appeler si vous avez besoin d’aide pour les lancer.\n\nL’équipe Motriks',
        link: 'accueil',
    },
    {
        label: 'Message libre',
        subject: '',
        message: '',
        link: 'accueil',
    },
];

/** Rappeler une entreprise : message aux gérants, dans l'application et par e-mail. */
export function CompanyReminderModal({
    company,
    onClose,
}: {
    company: { uuid: string; name: string };
    onClose: () => void;
}) {
    const { data, setData, post, processing, errors } = useForm({
        subject: TEMPLATES[0].subject,
        message: TEMPLATES[0].message,
        link: TEMPLATES[0].link as string,
    });

    const apply = (t: Template) =>
        setData({ subject: t.subject, message: t.message, link: t.link });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        post(reminder(company.uuid).url, {
            preserveScroll: true,
            onSuccess: onClose,
            onError: toastFormError,
        });
    };

    return (
        <Modal
            onClose={onClose}
            icon={<BellRing />}
            title={`Rappeler « ${company.name} »`}
            description="Le gérant reçoit le message dans l’application et par e-mail."
        >
            <form onSubmit={submit} className="flex min-h-0 flex-1 flex-col">
                <div className="flex flex-1 flex-col gap-4 overflow-y-auto px-6 py-5">
                    <div className="flex flex-wrap gap-2">
                        {TEMPLATES.map((t) => (
                            <button
                                key={t.label}
                                type="button"
                                onClick={() => apply(t)}
                                className={cn(
                                    'rounded-full border px-3 py-1.5 text-xs font-medium transition-colors',
                                    data.subject === t.subject &&
                                        data.message === t.message
                                        ? 'border-green-600/30 bg-green-50 text-motriks-deep'
                                        : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50',
                                )}
                            >
                                {t.label}
                            </button>
                        ))}
                    </div>
                    <Field
                        label="Objet"
                        htmlFor="r-subject"
                        required
                        error={errors.subject}
                    >
                        <TextInput
                            id="r-subject"
                            value={data.subject}
                            maxLength={120}
                            onChange={(e) => setData('subject', e.target.value)}
                            error={errors.subject}
                        />
                    </Field>
                    <Field
                        label="Message"
                        htmlFor="r-message"
                        required
                        error={errors.message}
                    >
                        <TextArea
                            id="r-message"
                            rows={7}
                            value={data.message}
                            maxLength={2000}
                            onChange={(e) => setData('message', e.target.value)}
                            error={errors.message}
                        />
                    </Field>
                    <Field
                        label="Bouton du message"
                        htmlFor="r-link"
                        error={errors.link}
                    >
                        <SelectInput
                            id="r-link"
                            value={data.link}
                            onChange={(e) => setData('link', e.target.value)}
                        >
                            <option value="abonnement">
                                Ouvrir la page Abonnement
                            </option>
                            <option value="accueil">
                                Ouvrir le tableau de bord
                            </option>
                        </SelectInput>
                    </Field>
                </div>
                <footer className="flex items-center justify-end gap-2 border-t border-slate-100 bg-slate-50/60 px-6 py-4">
                    <ActionButton
                        type="button"
                        variant="secondary"
                        onClick={onClose}
                    >
                        Annuler
                    </ActionButton>
                    <ActionButton
                        type="submit"
                        icon={<BellRing />}
                        loading={processing}
                    >
                        Envoyer le rappel
                    </ActionButton>
                </footer>
            </form>
        </Modal>
    );
}
