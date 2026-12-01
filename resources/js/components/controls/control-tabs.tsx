import { Link, usePage } from '@inertiajs/react';
import { cn } from '@/lib/utils';
import { index, inventories } from '@/routes/controls';

/** Contrôles des hôtesses / inventaires des commerciaux. */
export function ControlTabs() {
    const { url, props } = usePage();
    const path = url.split('?')[0];
    const tabs = [
        { label: 'Hôtesses', href: index().url },
        { label: 'Inventaires', href: inventories().url },
    ];

    // Sans le suivi des stocks, il n'y a pas d'inventaire
    if (!props.auth.modules.includes('stocks')) return null;

    return (
        <nav aria-label="Contrôles" className="flex gap-2">
            {tabs.map((t) => (
                <Link
                    key={t.href}
                    href={t.href}
                    aria-current={path === t.href ? 'page' : undefined}
                    className={cn(
                        'flex min-h-11 items-center rounded-xl border px-4 text-sm font-semibold transition-colors',
                        path === t.href
                            ? 'border-motriks bg-motriks-soft text-motriks-deep'
                            : 'border-slate-200 bg-white text-slate-600 hover:text-ink',
                    )}
                >
                    {t.label}
                </Link>
            ))}
        </nav>
    );
}
