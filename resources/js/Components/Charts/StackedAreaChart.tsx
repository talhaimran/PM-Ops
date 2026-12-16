import { ChartSeries, Frame, layout, useChartWidth, XLabels, yTicks } from './shared';

/** Cumulative flow: one band per status, stacked in series order (the first series sits on top of the axis). */
export default function StackedAreaChart({ series, summary }: { series: ChartSeries[]; unit: string; summary: string }) {
    const [ref, width] = useChartWidth();
    const L = layout(width, series);
    const n = series[0]?.points.length ?? 0;
    const totals = Array.from({ length: n }, (_, i) => series.reduce((sum, s) => sum + (s.points[i]?.y ?? 0), 0));
    const ticks = yTicks(Math.max(0, ...totals));
    const top = ticks[ticks.length - 1] || 1;
    const px = (i: number) => L.l + (n <= 1 ? L.w / 2 : (i / (n - 1)) * L.w);
    const py = (y: number) => L.t + L.h - (y / top) * L.h;
    const base = new Array<number>(n).fill(0);
    const bands = series.map((s) => {
        const lower = [...base];
        s.points.forEach((p, i) => (base[i] += p.y));
        const upper = [...base];
        const path = [...upper.map((y, i) => `${i ? 'L' : 'M'}${px(i)},${py(y)}`), ...lower.map((_, i) => `L${px(n - 1 - i)},${py(lower[n - 1 - i])}`), 'Z'].join(' ');
        return { s, path, upper };
    });

    return (
        <div ref={ref}>
            <Frame summary={summary} ticks={ticks} legend={series} L={L}>
                {bands.map(({ s, path }) => (
                    <path key={s.name} d={path} fill={s.color} fillOpacity="0.85" stroke="none">
                        <title>{s.name}</title>
                    </path>
                ))}
                {bands.map(({ s, upper }) => (
                    <polyline key={s.name} fill="none" className="stroke-card" strokeWidth="1" points={upper.map((y, i) => `${px(i)},${py(y)}`).join(' ')} />
                ))}
                <XLabels labels={series[0]?.points.map((p) => p.x) ?? []} at={px} L={L} />
            </Frame>
        </div>
    );
}
