import { SignupForm } from '@/components/auth/kit/signup-form';
import { Seo } from '@/components/seo';
import { login } from '@/routes';

export default function Register({
    passwordRules,
    turnstileSiteKey = null,
}: {
    passwordRules: string;
    turnstileSiteKey?: string | null;
}) {
    return (
        <>
            <Seo />
            <SignupForm
                passwordRules={passwordRules}
                turnstileSiteKey={turnstileSiteKey}
            />
        </>
    );
}

Register.layout = {
    title: 'Créer un compte',
    description: 'Créez l’espace de votre entreprise sur Motriks.',
    headerLink: {
        text: 'Déjà un compte ?',
        label: 'Se connecter',
        href: login().url,
    },
};
