import { Star } from 'lucide-react';
import { cn } from '@/lib/utils';

/** Note sur 5. */
export function Stars({ value }: { value: number }) {
    return (
        <span
            role="img"
            aria-label={`${value} sur 5`}
            className="inline-flex gap-0.5"
        >
            {[1, 2, 3, 4, 5].map((n) => (
                <Star
                    key={n}
                    aria-hidden
                    className={cn(
                        'size-4',
                        n <= value
                            ? 'fill-amber-400 text-amber-400'
                            : 'text-slate-300',
                    )}
                />
            ))}
        </span>
    );
}
