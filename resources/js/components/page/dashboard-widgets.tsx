import { useId, useState, type MouseEvent } from 'react';
import { compactAmount, formatNumber } from '@/lib/format';
import { cn } from '@/lib/utils';

/**
 * Éléments des tableaux de bord (gérant, superviseur, commercial) : point « en direct », jauge
 * circulaire, comparaison du jour à la moyenne et courbe sur quelques jours.
 */

/** Optionnel : série journalière (ex. 7 derniers jours). Sans elle, la courbe n'est pas affichée. */
export type TrendPoint = { label: string; visits: number; revenue?: number };

export function LiveDot({ className }: { className?: string }) {
    return (
        <span className={cn('relative flex size-2 shrink-0', className)}>
            <span className="absolute inline-flex size-full animate-ping rounded-full bg-green-500 opacity-60 motion-reduce:animate-none" />
            <span className="relative inline-flex size-2 rounded-full bg-green-500" />
        </span>
    );
}

/* ───────────────────── Jauge circulaire ───────────────────── */

export function RingGauge({
    value,
    label,
    caption,
    live,
}: {
    value: number;
    label: string;
    caption: string;
    live?: boolean;
}) {
    const pct = Math.min(100, Math.max(0, value));
    const radius = 42;
    const circumference = 2 * Math.PI * radius;

    return (
        <div className="flex flex-col items-center text-center">
            <div className="relative size-24 sm:size-28">
                <svg
                    viewBox="0 0 100 100"
                    className="size-full -rotate-90"
                    aria-hidden="true"
                >
                    <circle
                        cx="50"
                        cy="50"
                        r={radius}
                        fill="none"
                        strokeWidth="9"
                        className="stroke-slate-100"
                    />
                    <circle
                        cx="50"
                        cy="50"
                        r={radius}
                        fill="none"
                        strokeWidth="9"
                        strokeLinecap="round"
                        strokeDasharray={circumference}
                        strokeDashoffset={circumference * (1 - pct / 100)}
                        className="stroke-motriks transition-[stroke-dashoffset] duration-700 motion-reduce:transition-none"
                    />
                </svg>
                <span className="absolute inset-0 flex items-center justify-center text-xl font-semibold tracking-tight text-ink tabular-nums sm:text-2xl">
                    {Math.round(pct)}%
                </span>
            </div>
            <p className="mt-3 flex items-center gap-2 text-sm font-medium text-ink">
                {live && <LiveDot />}
                {label}
            </p>
            <p className="mt-0.5 text-xs text-slate-500">{caption}</p>
        </div>
    );
}

/* ───────────────── Comparaison aujourd'hui / moyenne ───────────────── */

export function Compare({
    label,
    today,
    average,
    format,
    unit,
}: {
    label: string;
    today: number;
    average: number;
    format: (n: number) => string;
    unit?: string;
}) {
    const max = Math.max(today, average, 1);
    const delta =
        average > 0 ? Math.round(((today - average) / average) * 100) : null;

    return (
        <div className="rounded-2xl bg-slate-50/70 p-4 ring-1 ring-slate-100">
            <div className="flex items-center justify-between gap-3">
                <p className="text-xs font-medium text-slate-500">{label}</p>
                {delta !== null && (
                    <span
                        className={cn(
                            'rounded-full px-2 py-0.5 text-[11px] font-semibold tabular-nums',
                            delta >= 0
                                ? 'bg-green-100 text-motriks-deep'
                                : 'bg-slate-200/70 text-slate-600',
                        )}
                    >
                        {delta > 0 ? '+' : ''}
                        {delta} %
                    </span>
                )}
            </div>

            <p className="mt-2 text-2xl font-semibold tracking-tight text-ink tabular-nums">
                {format(today)}
                {unit && (
                    <span className="ml-1 text-sm font-medium text-slate-500">
                        {unit}
                    </span>
                )}
            </p>

            <div
                className="relative mt-4 h-1.5 rounded-full bg-slate-200/70"
                role="img"
                aria-label={`${label} : ${format(today)} aujourd'hui, moyenne ${format(average)}`}
            >
                <div
                    className="h-full rounded-full bg-motriks transition-[width] duration-700 motion-reduce:transition-none"
                    style={{ width: `${(today / max) * 100}%` }}
                />
                <span
                    className="absolute top-1/2 h-3.5 w-0.5 -translate-y-1/2 rounded bg-slate-500"
                    style={{ left: `${(average / max) * 100}%` }}
                />
            </div>

            <p className="mt-2 text-xs text-slate-500">
                Moyenne{' '}
                <span className="font-medium text-slate-700 tabular-nums">
                    {format(average)}
                </span>{' '}
                / jour
            </p>
        </div>
    );
}

/* ───────────────────────── Courbe (optionnelle) ───────────────────────── */

export function TrendChart({ data }: { data: TrendPoint[] }) {
    const gradientId = useId();
    const hasRevenue = data.some((d) => d.revenue !== undefined);
    const [metric, setMetric] = useState<'visits' | 'revenue'>('visits');
    const [active, setActive] = useState<number | null>(null);

    const values = data.map((d) =>
        metric === 'revenue' ? (d.revenue ?? 0) : d.visits,
    );
    const max = Math.max(...values, 1);
    const points = values.map((v, i) => ({
        x: (i / (data.length - 1)) * 100,
        y: 90 - (v / max) * 76,
    }));

    const line = points
        .map((p, i) => {
            if (i === 0) return `M ${p.x} ${p.y}`;
            const prev = points[i - 1];
            const mx = (prev.x + p.x) / 2;
            return `C ${mx} ${prev.y}, ${mx} ${p.y}, ${p.x} ${p.y}`;
        })
        .join(' ');
    const area = `${line} L 100 90 L 0 90 Z`;

    const fmt = (v: number) =>
        metric === 'revenue'
            ? `${compactAmount(v)} FCFA`
            : `${formatNumber(v)} visite${v > 1 ? 's' : ''}`;

    const onMove = (e: MouseEvent<HTMLDivElement>) => {
        const r = e.currentTarget.getBoundingClientRect();
        const ratio = (e.clientX - r.left) / r.width;
        setActive(
            Math.min(
                data.length - 1,
                Math.max(0, Math.round(ratio * (data.length - 1))),
            ),
        );
    };

    const activePoint = active !== null ? points[active] : null;

    return (
        <div className="mt-6">
            {hasRevenue && (
                <div className="mb-3 flex justify-end">
                    <div
                        role="group"
                        aria-label="Indicateur"
                        className="inline-flex rounded-xl bg-slate-100 p-1"
                    >
                        {(['visits', 'revenue'] as const).map((m) => (
                            <button
                                key={m}
                                type="button"
                                onClick={() => setMetric(m)}
                                aria-pressed={metric === m}
                                className={cn(
                                    'h-7 rounded-lg px-3 text-xs font-semibold transition-all focus-visible:ring-2 focus-visible:ring-motriks focus-visible:outline-none',
                                    metric === m
                                        ? 'bg-white text-ink shadow-sm'
                                        : 'text-slate-500 hover:text-slate-800',
                                )}
                            >
                                {m === 'visits'
                                    ? 'Visites'
                                    : "Chiffre d'affaires"}
                            </button>
                        ))}
                    </div>
                </div>
            )}

            <div
                className="relative h-44"
                onMouseMove={onMove}
                onMouseLeave={() => setActive(null)}
            >
                <svg
                    className="absolute inset-0 size-full overflow-visible"
                    viewBox="0 0 100 100"
                    preserveAspectRatio="none"
                    aria-hidden="true"
                >
                    <defs>
                        <linearGradient
                            id={gradientId}
                            x1="0"
                            y1="0"
                            x2="0"
                            y2="1"
                        >
                            <stop
                                offset="0%"
                                stopColor="#12b76a"
                                stopOpacity="0.22"
                            />
                            <stop
                                offset="100%"
                                stopColor="#12b76a"
                                stopOpacity="0"
                            />
                        </linearGradient>
                    </defs>
                    {[14, 52, 90].map((y) => (
                        <line
                            key={y}
                            x1="0"
                            x2="100"
                            y1={y}
                            y2={y}
                            stroke="#e2e8f0"
                            strokeWidth="1"
                            strokeDasharray="3 4"
                            vectorEffect="non-scaling-stroke"
                        />
                    ))}
                    <path d={area} fill={`url(#${gradientId})`} />
                    <path
                        d={line}
                        fill="none"
                        stroke="#039855"
                        strokeWidth="2"
                        strokeLinecap="round"
                        vectorEffect="non-scaling-stroke"
                    />
                </svg>

                {activePoint && active !== null && (
                    <>
                        <span
                            className="absolute size-3 -translate-x-1/2 -translate-y-1/2 rounded-full bg-white ring-2 ring-motriks"
                            style={{
                                left: `${activePoint.x}%`,
                                top: `${activePoint.y}%`,
                            }}
                        />
                        <div
                            className="pointer-events-none absolute -translate-x-1/2 -translate-y-full rounded-xl bg-slate-900 px-3 py-2 text-center shadow-lg"
                            style={{
                                left: `clamp(14%, ${activePoint.x}%, 86%)`,
                                top: `calc(${activePoint.y}% - 14px)`,
                            }}
                        >
                            <p className="text-[11px] text-slate-500">
                                {data[active].label}
                            </p>
                            <p className="text-xs font-semibold whitespace-nowrap text-white tabular-nums">
                                {fmt(values[active])}
                            </p>
                        </div>
                    </>
                )}
            </div>

            <div className="mt-3 flex justify-between text-xs text-slate-500">
                {data.map((d) => (
                    <span key={d.label}>{d.label}</span>
                ))}
            </div>
        </div>
    );
}
