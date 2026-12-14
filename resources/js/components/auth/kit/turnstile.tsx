import { useEffect, useRef } from 'react';

type TurnstileApi = {
    render: (
        el: HTMLElement,
        options: Record<string, unknown>,
    ) => string | undefined;
    reset: (id?: string) => void;
    remove: (id?: string) => void;
};

declare global {
    interface Window {
        turnstile?: TurnstileApi;
    }
}

const SCRIPT_URL =
    'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';

let loading: Promise<void> | null = null;

/** Charge le script de Cloudflare une seule fois, dans le navigateur. */
function loadScript(): Promise<void> {
    if (window.turnstile) return Promise.resolve();
    loading ??= new Promise<void>((resolve, reject) => {
        const script = document.createElement('script');
        script.src = SCRIPT_URL;
        script.async = true;
        script.defer = true;
        script.onload = () => resolve();
        script.onerror = () => {
            loading = null;
            reject(new Error('Turnstile indisponible'));
        };
        document.head.appendChild(script);
    });
    return loading;
}

/**
 * Case Cloudflare Turnstile (« pas un robot »). Le jeton obtenu est transmis par onToken ;
 * il expire au bout de quelques minutes, d'où la remise à zéro (token vide) à l'expiration.
 * Changer `resetKey` relance une vérification (ex. après une erreur du formulaire : un jeton ne sert qu'une fois).
 */
export function Turnstile({
    siteKey,
    onToken,
    resetKey,
}: {
    siteKey: string;
    onToken: (token: string) => void;
    resetKey?: unknown;
}) {
    const box = useRef<HTMLDivElement>(null);
    const widget = useRef<string | undefined>(undefined);
    const tokenRef = useRef(onToken);
    tokenRef.current = onToken;

    useEffect(() => {
        let cancelled = false;
        loadScript()
            .then(() => {
                if (cancelled || !box.current || !window.turnstile) return;
                widget.current = window.turnstile.render(box.current, {
                    sitekey: siteKey,
                    language: 'fr',
                    theme: 'light',
                    callback: (token: string) => tokenRef.current(token),
                    'expired-callback': () => tokenRef.current(''),
                    'error-callback': () => tokenRef.current(''),
                });
            })
            .catch(() => {
                /* Script bloqué : le serveur refusera l'envoi avec un message clair */
            });
        return () => {
            cancelled = true;
            if (widget.current) window.turnstile?.remove(widget.current);
            widget.current = undefined;
        };
    }, [siteKey]);

    useEffect(() => {
        if (resetKey === undefined || !widget.current) return;
        window.turnstile?.reset(widget.current);
        tokenRef.current('');
    }, [resetKey]);

    return <div ref={box} className="flex min-h-[65px] justify-center" />;
}
