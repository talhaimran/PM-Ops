import { ReactNode } from 'react';

/** 10-R14: what every chart takes. `color` is a CSS colour from the palette (`var(--c-cobalt)`); `x` is an ISO time or a label. */
export interface ChartSeries {
    name: string;
    color: string;
    dashed?: boolean;
    points: { x: string; y: number; key?: string }[];
}

export const W = 480;
export const H = 300;
export const pad = { l: 40, r: 12, t: 34, b: 28 };
export const plot = { w: W - pad.l - pad.r, h: H - pad.t - pad.b };

/** A round upper bound and about five ticks from 0. */
export function yTicks(max: number): number[] {
    if (max <= 0) return [0, 1];
    const raw = max / 4;
    const mag = 10 ** Math.floor(Math.log10(raw));
    const step = ([1, 2, 2.5, 5, 10].find((m) => m * mag >= raw) ?? 10) * mag;
    return Array.from({ length: Math.ceil(max / step) + 1 }, (_, i) => Math.round(i * step * 10) / 10);
}

export const day = (iso: string) => new Date(iso).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', timeZone: 'UTC' });
const label = (x: string) => (/^\d{4}-\d{2}-\d{2}/.test(x) ? day(x) : x);
export const short = (x: string) => (label(x).length > 12 ? `${label(x).slice(0, 11)}…` : label(x));

/** The frame: axes and grid in token colours, the legend as text beside swatches (never colour alone), a one-line summary for screen readers. */
export function Frame({ summary, ticks, legend, children }: { summary: string; ticks: number[]; legend: { name: string; color: string; dashed?: boolean }[]; children: ReactNode }) {
    const top = ticks[ticks.length - 1] || 1;
    let lx = pad.l;
    let ly = 12;
    return (
        <svg viewBox={`0 0 ${W} ${H}`} role="img" aria-label={summary} className="h-auto w-full" fontSize="11">
            {legend.map((s) => {
                const w = 28 + s.name.length * 6.2;
                if (lx + w > W - pad.r) [lx, ly] = [pad.l, ly + 14];
                const at = lx;
                lx += w;
                return (
                    <g key={s.name} transform={`translate(${at} ${ly})`}>
                        <rect y="-8" width="12" height="4" rx="1" fill={s.color} />
                        {s.dashed && <rect x="4" y="-8" width="2" height="4" className="fill-card" />}
                        <text x="16" y="-3" className="fill-text">
                            {s.name}
                        </text>
                    </g>
                );
            })}
            {ticks.map((t) => (
                <g key={t} transform={`translate(0 ${pad.t + plot.h - (t / top) * plot.h})`}>
                    <line x1={pad.l} x2={W - pad.r} className="stroke-line" strokeWidth="1" />
                    <text x={pad.l - 6} dy="4" textAnchor="end" className="fill-muted">
                        {t}
                    </text>
                </g>
            ))}
            {children}
        </svg>
    );
}

/** x labels along the bottom: at most about six, evenly spread. `at(i)` is the pixel x of label i. */
export function XLabels({ labels, at }: { labels: string[]; at: (i: number) => number }) {
    const stride = Math.max(1, Math.ceil(labels.length / 6));
    return (
        <>
            {labels.map(
                (l, i) =>
                    i % stride === 0 && (
                        <text key={i} x={at(i)} y={H - 8} textAnchor="middle" className="fill-muted">
                            {short(l)}
                        </text>
                    ),
            )}
        </>
    );
}

export const maxY = (series: ChartSeries[]) => Math.max(0, ...series.flatMap((s) => s.points.map((p) => p.y)));

export const summaryOf = (what: string, unit: string, series: ChartSeries[]) =>
    `${what}: ${series.map((s) => `${s.name} ${s.points.length ? `ends at ${s.points[s.points.length - 1].y}` : 'has no points'}`).join('; ')}${unit ? ` (${unit})` : ''}.`;
