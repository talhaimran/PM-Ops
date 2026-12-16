import { ChartSeries, Frame, H, maxY, pad, plot, W, XLabels, yTicks } from './shared';

/** Cycle time: one dot per issue over its completion time; a series marked `dashed` (the outliers) draws as diamonds, so shape says it too. */
export default function ScatterChart({ series, summary, guide }: { series: ChartSeries[]; unit: string; summary: string; guide?: { label: string; y: number } }) {
    const times = series.flatMap((s) => s.points.map((p) => Date.parse(p.x)));
    const [lo, hi] = [Math.min(...times), Math.max(...times)];
    const ticks = yTicks(Math.max(maxY(series), guide?.y ?? 0));
    const top = ticks[ticks.length - 1] || 1;
    const px = (t: number) => pad.l + (hi === lo ? plot.w / 2 : ((t - lo) / (hi - lo)) * plot.w);
    const py = (y: number) => pad.t + plot.h - (y / top) * plot.h;
    const legend = [...series, ...(guide ? [{ name: guide.label, color: 'var(--muted)', dashed: true }] : [])];

    return (
        <Frame summary={summary} ticks={ticks} legend={legend}>
            {guide && <line x1={pad.l} x2={W - pad.r} y1={py(guide.y)} y2={py(guide.y)} stroke="var(--muted)" strokeDasharray="5 4" />}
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
            <XLabels labels={[0, 1, 2, 3, 4].map((i) => new Date(lo + ((hi - lo) * i) / 4).toISOString())} at={(i) => pad.l + (plot.w * i) / 4} />
            <line x1={pad.l} x2={W - pad.r} y1={H - pad.b} y2={H - pad.b} className="stroke-line-2" />
        </Frame>
    );
}
