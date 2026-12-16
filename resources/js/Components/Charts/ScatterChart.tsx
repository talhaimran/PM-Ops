import { ChartSeries, Frame, layout, maxY, useChartWidth, XLabels, yTicks } from './shared';

/** Cycle time: one dot per issue over its completion time; a series marked `dashed` (the outliers) draws as diamonds, so shape says it too. */
export default function ScatterChart({ series, summary, guide }: { series: ChartSeries[]; unit: string; summary: string; guide?: { label: string; y: number } }) {
    const [ref, width] = useChartWidth();
    const legend = [...series, ...(guide ? [{ name: guide.label, color: 'var(--muted)', dashed: true }] : [])];
    const L = layout(width, legend);
    const times = series.flatMap((s) => s.points.map((p) => Date.parse(p.x)));
    const [lo, hi] = [Math.min(...times), Math.max(...times)];
    const ticks = yTicks(Math.max(maxY(series), guide?.y ?? 0));
    const top = ticks[ticks.length - 1] || 1;
    const px = (t: number) => L.l + (hi === lo ? L.w / 2 : ((t - lo) / (hi - lo)) * L.w);
    const py = (y: number) => L.t + L.h - (y / top) * L.h;

    // shortcut: cycle time draws a point and a table row per completed issue in range (≤731 days); cap or bucket if a project completes thousands in a range
    return (
        <div ref={ref}>
            <Frame summary={summary} ticks={ticks} legend={legend} L={L}>
                {guide && <line x1={L.l} x2={L.width - L.r} y1={py(guide.y)} y2={py(guide.y)} stroke="var(--muted)" strokeDasharray="5 4" />}
                {series.map((s) =>
                    s.points.map((p) => {
                        const [x, y] = [px(Date.parse(p.x)), py(p.y)];
                        return s.dashed ? (
                            <path key={p.key} d={`M${x},${y - 5} L${x + 5},${y} L${x},${y + 5} L${x - 5},${y} Z`} fill={s.color}>
                                <title>{`${p.key}: ${p.y} days (outlier)`}</title>
                            </path>
                        ) : (
                            <circle key={p.key} cx={x} cy={y} r="4" fill={s.color}>
                                <title>{`${p.key}: ${p.y} days`}</title>
                            </circle>
                        );
                    }),
                )}
                <XLabels labels={[0, 1, 2, 3, 4].map((i) => new Date(lo + ((hi - lo) * i) / 4).toISOString())} at={(i) => L.l + (L.w * i) / 4} L={L} />
            </Frame>
        </div>
    );
}
