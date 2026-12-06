import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

type Props = {
    title: string;
    description?: ReactNode;
    actions?: ReactNode;
    children?: ReactNode;
    className?: string;
};

/** Cadre de chaque page du back-office : titre, description, actions principales, puis contenu. */
export function Page({
    title,
    description,
    actions,
    children,
    className,
}: Props) {
    return (
        <div
            className={cn(
                'mx-auto flex w-full flex-1 flex-col gap-6 px-4 py-6 sm:px-6 lg:px-8 lg:py-8',
                className,
            )}
        >
            <header className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                <div className="min-w-0">
                    <h1 className="text-[1.375rem] leading-tight font-bold tracking-tight [overflow-wrap:anywhere] text-ink sm:text-[1.65rem]">
                        {title}
                    </h1>
                    {description && (
                        <p className="mt-1.5 max-w-2xl text-sm leading-relaxed text-slate-500">
                            {description}
                        </p>
                    )}
                </div>
                {actions && (
                    // Téléphone : les boutons se partagent la largeur, à parts égales (un par ligne s'ils ne tiennent pas)
                    <div className="flex flex-wrap items-center gap-2 sm:shrink-0 max-sm:[&>a]:flex-1 max-sm:[&>button]:flex-1 max-sm:[&>div]:w-full max-sm:[&>div>a]:flex-1 max-sm:[&>div>button]:flex-1">
                        {actions}
                    </div>
                )}
            </header>

            {children}
        </div>
    );
}

export function Panel({
    title,
    description,
    actions,
    children,
    className,
}: {
    title?: string;
    description?: string;
    actions?: ReactNode;
    children: ReactNode;
    className?: string;
}) {
    return (
        <section
            className={cn(
                'overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm shadow-slate-900/[0.03]',
                className,
            )}
        >
            {title && (
                <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-3 border-b border-slate-100 px-5 py-4">
                    {/* Titre long : il passe à la ligne et les actions vont dessous, jamais hors de la carte */}
                    <div className="min-w-0 flex-[1_1_12rem]">
                        <h2 className="text-[15px] font-semibold [overflow-wrap:anywhere] text-ink">
                            {title}
                        </h2>
                        {description && (
                            <p className="mt-0.5 text-sm text-slate-500">
                                {description}
                            </p>
                        )}
                    </div>
                    {actions}
                </div>
            )}
            {children}
        </section>
    );
}
