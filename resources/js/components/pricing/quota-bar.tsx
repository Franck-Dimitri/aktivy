import { cn } from '@/lib/utils';

/** Au-delà de ce taux, un forfait supérieur ou un pack est suggéré. */
export const QUOTA_ALERT = 0.8;

export const isQuotaHigh = (used: number, limit: number | null) =>
    limit !== null && limit > 0 && used / limit > QUOTA_ALERT;

/** Une barre fine : utilisé sur limite. */
export function QuotaBar({
    label,
    used,
    limit,
}: {
    label: string;
    used: number;
    limit: number | null;
}) {
    const high = isQuotaHigh(used, limit) || (limit === 0 && used > 0);
    const percent = limit ? Math.min(100, (used / limit) * 100) : 0;

    return (
        <div>
            <div className="flex items-baseline justify-between gap-3 text-sm">
                <span className="text-muted-foreground">{label}</span>
                <span className="text-foreground tabular-nums">
                    <b
                        className={cn(
                            high && 'text-amber-700 dark:text-amber-400',
                        )}
                    >
                        {used}
                    </b>{' '}
                    /{' '}
                    {limit === null
                        ? 'illimité'
                        : limit === 0
                          ? 'non compris'
                          : limit}
                </span>
            </div>
            <div
                role="progressbar"
                aria-label={label}
                aria-valuenow={used}
                aria-valuemin={0}
                aria-valuemax={limit ?? undefined}
                className="mt-1.5 h-1 overflow-hidden rounded-full bg-muted"
            >
                <div
                    className={cn(
                        'h-full rounded-full transition-[width] duration-200',
                        high ? 'bg-amber-500' : 'bg-brand',
                    )}
                    style={{ width: `${percent}%` }}
                />
            </div>
        </div>
    );
}
