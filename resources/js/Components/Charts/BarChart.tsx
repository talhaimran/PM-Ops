import { ChartSeries, Frame, H, layout, maxY, useChartWidth, XLabels, yTicks } from './shared';

/** Velocity and the sprint report: grouped bars per category (a series only draws where it has that x). */
export default function BarChart({ series, summary }: { series: ChartSeries[]; unit: string; summary: string }) {
    const [ref, width] = useChartWidth();
    const L = layout(width, series);
    const categories = [...new Set(series.flatMap((s) => s.points.map((p) => p.x)))];
    const ticks = yTicks(maxY(series));
    const top = ticks[ticks.length - 1] || 1;
    const slot = L.w / Math.max(1, categories.length);
    const py = (y: number) => L.t + L.h - (y / top) * L.h;

    return (
        <div ref={ref}>
            <Frame summary={summary} ticks={ticks} legend={series} L={L}>
                {categories.map((c, ci) => {
                    const present = series.filter((s) => s.points.some((p) => p.x === c));
                    const bar = Math.min(28, (slot * 0.7) / present.length);
                    return present.map((s, si) => {
                        const y = s.points.find((p) => p.x === c)!.y;
                        return (
                            <rect key={`${c}${s.name}`} x={L.l + slot * ci + slot / 2 - (bar * present.length) / 2 + bar * si} y={py(y)} width={bar - 2} height={H - L.b - py(y)} rx="2" fill={s.color}>
                                <title>{`${s.name}, ${c}: ${y}`}</title>
                            </rect>
                        );
                    });
                })}
                <XLabels labels={categories} at={(i) => L.l + slot * i + slot / 2} L={L} />
            </Frame>
        </div>
    );
}
