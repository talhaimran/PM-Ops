import { ReactNode, useLayoutEffect, useRef, useState } from 'react';

/** 10-R14: what every chart takes. `color` is a CSS colour from the palette (`var(--c-cobalt)`); `x` is an ISO time or a label. */
export interface ChartSeries {
    name: string;
    color: string;
    dashed?: boolean;
    points: { x: string; y: number; key?: string }[];
}

export const H = 300;
const pad = { l: 40, r: 14, b: 28 };
const LEGEND_ROW = 16;

/** Where the plot sits in a chart `width` wide: the legend wraps into rows above it, so the top depends on the width. */
export function layout(width: number, legend: { name: string }[]) {
    const rows = legendRows(width, legend);
    const t = 12 + rows.length * LEGEND_ROW + 8;
    return { width, l: pad.l, r: pad.r, t, b: pad.b, w: width - pad.l - pad.r, h: H - t - pad.b, rows };
}
export type Layout = ReturnType<typeof layout>;

/** Legend items wrapped into rows (about 6.6px a character at 11px text, 28px for the swatch). */
function legendRows(width: number, legend: { name: string }[]) {
    const rows: { name: string; x: number }[][] = [[]];
    let x = pad.l;
    legend.forEach((s) => {
        const w = 28 + s.name.length * 6.6;
        if (x + w > width - pad.r && rows[rows.length - 1].length) {
            rows.push([]);
            x = pad.l;
        }
        rows[rows.length - 1].push({ name: s.name, x });
        x += w;
    });
    return rows;
}

/** The container's width, tracked, so the SVG draws 1:1 with CSS pixels and 11px text stays 11px on a phone. */
export function useChartWidth(): [React.RefObject<HTMLDivElement>, number] {
    const ref = useRef<HTMLDivElement>(null);
    const [width, setWidth] = useState(480);
    useLayoutEffect(() => {
        const el = ref.current;
        if (!el) return;
        const measure = () => setWidth(Math.max(260, Math.floor(el.clientWidth)));
        measure();
        const observer = new ResizeObserver(measure);
        observer.observe(el);
        return () => observer.disconnect();
    }, []);
    return [ref, width];
}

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
export function Frame({ summary, ticks, legend, L, children }: { summary: string; ticks: number[]; legend: { name: string; color: string; dashed?: boolean }[]; L: Layout; children: ReactNode }) {
    const top = ticks[ticks.length - 1] || 1;
    const items = legend.map((s) => [s, L.rows.flat().find((r) => r.name === s.name)!.x, L.rows.findIndex((row) => row.some((r) => r.name === s.name))] as const);
    return (
        <svg viewBox={`0 0 ${L.width} ${H}`} role="img" aria-label={summary} className="block h-auto w-full" fontSize="11">
            {items.map(([s, x, row]) => (
                <g key={s.name} transform={`translate(${x} ${12 + row * LEGEND_ROW})`}>
                    <rect y="-8" width="12" height="4" rx="1" fill={s.color} />
                    {s.dashed && <rect x="4" y="-8" width="2" height="4" className="fill-card" />}
                    <text x="16" y="-3" className="fill-text">
                        {s.name}
                    </text>
                </g>
            ))}
            {ticks.map((t) => (
                <g key={t} transform={`translate(0 ${L.t + L.h - (t / top) * L.h})`}>
                    <line x1={L.l} x2={L.width - L.r} className="stroke-line" strokeWidth="1" />
                    <text x={L.l - 6} dy="4" textAnchor="end" className="fill-muted">
                        {t}
                    </text>
                </g>
            ))}
            {children}
            <line x1={L.l} x2={L.width - L.r} y1={H - L.b} y2={H - L.b} className="stroke-line-2" />
        </svg>
    );
}

/** x labels along the bottom: as many as fit (about 70px each), evenly spread; the ends are anchored inward so they never clip. */
export function XLabels({ labels, at, L }: { labels: string[]; at: (i: number) => number; L: Layout }) {
    const stride = Math.max(1, Math.ceil(labels.length / Math.max(2, Math.floor(L.w / 70))));
    return (
        <>
            {labels.map((l, i) => {
                const x = at(i);
                return (
                    i % stride === 0 && (
                        <text key={i} x={x} y={H - 8} textAnchor={x < L.l + 24 ? 'start' : x > L.width - 30 ? 'end' : 'middle'} className="fill-muted">
                            {short(l)}
                        </text>
                    )
                );
            })}
        </>
    );
}

export const maxY = (series: ChartSeries[]) => Math.max(0, ...series.flatMap((s) => s.points.map((p) => p.y)));

export const summaryOf = (what: string, unit: string, series: ChartSeries[]) =>
    `${what}: ${series.map((s) => `${s.name} ${s.points.length ? `ends at ${s.points[s.points.length - 1].y}` : 'has no points'}`).join('; ')}${unit ? ` (${unit})` : ''}.`;
