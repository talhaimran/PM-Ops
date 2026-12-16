import { ChartSeries, Frame, H, maxY, pad, plot, W, XLabels, yTicks } from './shared';

/** Velocity and the sprint report: grouped bars per category (a series only draws where it has that x). */
export default function BarChart({ series, summary }: { series: ChartSeries[]; unit: string; summary: string }) {
    const categories = [...new Set(series.flatMap((s) => s.points.map((p) => p.x)))];
    const ticks = yTicks(maxY(series));
    const top = ticks[ticks.length - 1] || 1;
    const slot = plot.w / Math.max(1, categories.length);
    const py = (y: number) => pad.t + plot.h - (y / top) * plot.h;

    return (
        <Frame summary={summary} ticks={ticks} legend={series}>
            {categories.map((c, ci) => {
                const present = series.filter((s) => s.points.some((p) => p.x === c));
                const bar = Math.min(28, (slot * 0.7) / present.length);
                return present.map((s, si) => {
                    const y = s.points.find((p) => p.x === c)!.y;
                    return (
                        <rect key={`${c}${s.name}`} x={pad.l + slot * ci + slot / 2 - (bar * present.length) / 2 + bar * si} y={py(y)} width={bar - 2} height={H - pad.b - py(y)} rx="2" fill={s.color}>
                            <title>{`${s.name}, ${c}: ${y}`}</title>
                        </rect>
                    );
                });
            })}
            <XLabels labels={categories} at={(i) => pad.l + slot * i + slot / 2} />
            <line x1={pad.l} x2={W - pad.r} y1={H - pad.b} y2={H - pad.b} className="stroke-line-2" />
        </Frame>
    );
}
