import { ChartSeries, Frame, H, maxY, pad, plot, W, XLabels, yTicks } from './shared';

/** Burndown and burnup: lines over time (x are ISO instants, spaced by time). */
export default function LineChart({ series, summary }: { series: ChartSeries[]; unit: string; summary: string }) {
    const times = series.flatMap((s) => s.points.map((p) => Date.parse(p.x)));
    const [lo, hi] = [Math.min(...times), Math.max(...times)];
    const ticks = yTicks(maxY(series));
    const top = ticks[ticks.length - 1] || 1;
    const px = (t: number) => pad.l + (hi === lo ? plot.w / 2 : ((t - lo) / (hi - lo)) * plot.w);
    const py = (y: number) => pad.t + plot.h - (y / top) * plot.h;
    const spread = Array.from({ length: 5 }, (_, i) => lo + ((hi - lo) * i) / 4);

    return (
        <Frame summary={summary} ticks={ticks} legend={series}>
            {series.map((s) => (
                <g key={s.name}>
                    <polyline
                        fill="none"
                        stroke={s.color}
                        strokeWidth="2"
                        strokeLinejoin="round"
                        strokeDasharray={s.dashed ? '5 4' : undefined}
                        points={s.points.map((p) => `${px(Date.parse(p.x))},${py(p.y)}`).join(' ')}
                    />
                    {s.points.length <= 40 &&
                        s.points.map((p) => (
                            <circle key={p.x} cx={px(Date.parse(p.x))} cy={py(p.y)} r="3" fill={s.color}>
                                <title>{`${s.name}: ${p.y} (${new Date(p.x).toLocaleString('en-GB', { timeZone: 'UTC', dateStyle: 'medium', timeStyle: 'short' })} UTC)`}</title>
                            </circle>
                        ))}
                </g>
            ))}
            <XLabels labels={spread.map((t) => new Date(t).toISOString())} at={(i) => pad.l + (plot.w * i) / 4} />
            <line x1={pad.l} x2={W - pad.r} y1={H - pad.b} y2={H - pad.b} className="stroke-line-2" />
        </Frame>
    );
}
