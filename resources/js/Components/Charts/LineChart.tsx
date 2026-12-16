import { ChartSeries, Frame, layout, maxY, useChartWidth, XLabels, yTicks } from './shared';

/** Burndown and burnup: lines over time (x are ISO instants, spaced by time). */
export default function LineChart({ series, summary }: { series: ChartSeries[]; unit: string; summary: string }) {
    const [ref, width] = useChartWidth();
    const L = layout(width, series);
    const times = series.flatMap((s) => s.points.map((p) => Date.parse(p.x)));
    const [lo, hi] = [Math.min(...times), Math.max(...times)];
    const ticks = yTicks(maxY(series));
    const top = ticks[ticks.length - 1] || 1;
    const px = (t: number) => L.l + (hi === lo ? L.w / 2 : ((t - lo) / (hi - lo)) * L.w);
    const py = (y: number) => L.t + L.h - (y / top) * L.h;
    const spread = Array.from({ length: 5 }, (_, i) => lo + ((hi - lo) * i) / 4);

    return (
        <div ref={ref}>
            <Frame summary={summary} ticks={ticks} legend={series} L={L}>
                {series.map((s) => (
                    <g key={s.name}>
                        <polyline fill="none" stroke={s.color} strokeWidth="2" strokeLinejoin="round" strokeDasharray={s.dashed ? '5 4' : undefined} points={s.points.map((p) => `${px(Date.parse(p.x))},${py(p.y)}`).join(' ')} />
                        {s.points.length <= 40 &&
                            s.points.map((p) => (
                                <circle key={p.x} cx={px(Date.parse(p.x))} cy={py(p.y)} r="3" fill={s.color}>
                                    <title>{`${s.name}: ${p.y} (${new Date(p.x).toLocaleString('en-GB', { timeZone: 'UTC', dateStyle: 'medium', timeStyle: 'short' })} UTC)`}</title>
                                </circle>
                            ))}
                    </g>
                ))}
                <XLabels labels={spread.map((t) => new Date(t).toISOString())} at={(i) => L.l + (L.w * i) / 4} L={L} />
            </Frame>
        </div>
    );
}
