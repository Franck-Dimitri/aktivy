import { Form, Head } from '@inertiajs/react';
import { Mail, Phone } from 'lucide-react';
import { useState } from 'react';
import { AuthField, AuthPrimaryButton } from '@/components/auth/auth-field';
import AuthStatus from '@/components/auth/auth-status';
import { CsrfField } from '@/components/auth/csrf-field';
import { Spinner } from '@/components/ui/spinner';
import { cn } from '@/lib/utils';
import { login } from '@/routes';
import { email, phone } from '@/routes/password';

/** Mot de passe oublié : par numéro (le responsable le remet par défaut) ou par e-mail (lien). */
export default function ForgotPassword({ status }: { status?: string }) {
    const [by, setBy] = useState<'phone' | 'email'>('phone');

    return (
        <>
            <Head title="Mot de passe oublié" />

            {status && <AuthStatus>{status}</AuthStatus>}

            <div
                role="tablist"
                aria-label="Retrouver mon mot de passe"
                className="mb-5 grid grid-cols-2 gap-1 rounded-xl bg-slate-100 p-1"
            >
                {(
                    [
                        ['phone', 'Par numéro'],
                        ['email', 'Par e-mail'],
                    ] as const
                ).map(([value, label]) => (
                    <button
                        key={value}
                        type="button"
                        role="tab"
                        aria-selected={by === value}
                        onClick={() => setBy(value)}
                        className={cn(
                            'min-h-10 rounded-lg text-sm font-semibold transition-colors',
                            by === value
                                ? 'bg-white text-ink shadow-xs'
                                : 'text-slate-500',
                        )}
                    >
                        {label}
                    </button>
                ))}
            </div>

            {by === 'phone' ? (
                <Form {...phone.form()} className="flex flex-col gap-5">
                    {({ processing, errors }) => (
                        <>
                            <CsrfField />
                            <AuthField
                                id="phone"
                                name="phone"
                                type="tel"
                                label="Numéro de téléphone"
                                icon={Phone}
                                required
                                autoFocus
                                autoComplete="tel"
                                inputMode="tel"
                                placeholder="6XX XX XX XX"
                                error={errors.phone}
                            />
                            <AuthPrimaryButton
                                className="mt-1"
                                disabled={processing}
                            >
                                {processing && <Spinner />}
                                Prévenir mon responsable
                            </AuthPrimaryButton>
                            <p className="rounded-xl bg-slate-50 px-4 py-3 text-[13px] leading-relaxed text-slate-600">
                                Votre responsable remet votre mot de passe par
                                défaut : les 6 derniers chiffres de votre
                                numéro. Connectez-vous avec, puis choisissez-en
                                un nouveau.
                            </p>
                        </>
                    )}
                </Form>
            ) : (
                <Form {...email.form()} className="flex flex-col gap-5">
                    {({ processing, errors }) => (
                        <>
                            <CsrfField />
                            <AuthField
                                id="email"
                                name="email"
                                type="email"
                                label="Adresse e-mail"
                                icon={Mail}
                                required
                                autoFocus
                                autoComplete="email"
                                placeholder="vous@entreprise.com"
                                error={errors.email}
                            />
                            <AuthPrimaryButton
                                className="mt-1"
                                disabled={processing}
                                data-test="email-password-reset-link-button"
                            >
                                {processing && <Spinner />}
                                Recevoir le lien
                            </AuthPrimaryButton>
                            <p className="rounded-xl bg-slate-50 px-4 py-3 text-[13px] leading-relaxed text-slate-600">
                                Gérant : utilisez l’adresse e-mail de votre
                                compte.
                            </p>
                        </>
                    )}
                </Form>
            )}
        </>
    );
}

ForgotPassword.layout = {
    title: 'Mot de passe oublié ?',
    description:
        'Avec votre numéro, votre responsable est prévenu. Avec votre e-mail, vous recevez un lien.',
    headerLink: {
        text: 'Vous l’avez retrouvé ?',
        label: 'Se connecter',
        href: login().url,
    },
};
