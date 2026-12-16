import BarChart from './BarChart';
import LineChart from './LineChart';
import ScatterChart from './ScatterChart';
import { ChartSeries } from './shared';
import StackedAreaChart from './StackedAreaChart';

export type Row = Record<string, string | number | boolean | null>;
export interface Data {
    report: string;
    unit: string;
    measure: 'estimate' | 'count';
    from: string | null;
    to: string;
    series: { key: string; name: string; color: string | null; category?: string; points: ChartSeries['points'] }[];
    rows: Row[];
    meta: { unestimated: number; approximate: number; approximate_before?: string | null; skipped?: string[]; history_limited: boolean; average_days?: number | null; median_days?: number | null; p85_days?: number | null; sprint?: string; version?: string; epic?: string };
}
const hue = (name: string) => `var(--c-${name})`;
// Spec 7.4: a status takes its custom colour, else its category's.
const categoryHue: Record<string, string> = { to_do: 'sky', in_progress: 'amber', done: 'good' };
const sprintHue: Record<string, string> = { completed: 'good', not_completed: 'amber', added: 'sky', removed: 'coral' };
/** The chart for a report, built from the server's series (colours from the palette only). */
export function chartFor(data: Data, summary: (series: ChartSeries[]) => string) {
    const unit = data.measure === 'count' ? 'issues' : data.unit;
    const paint = (colors: (s: Data['series'][number], i: number) => string, dashed?: (k: string) => boolean): ChartSeries[] =>
        data.series.map((s, i) => ({ name: s.name, color: colors(s, i), dashed: dashed?.(s.key), points: s.points }));
    switch (data.report) {
        case 'burndown': {
            const series = paint((s) => hue(s.key === 'ideal' ? 'slate' : 'cobalt'), (k) => k === 'ideal');
            return <LineChart series={series} unit={unit} summary={summary(series)} />;
        }
        case 'burnup': {
            const series = paint((s) => hue(s.key === 'scope' ? 'slate' : 'good'));
            return <LineChart series={series} unit={unit} summary={summary(series)} />;
        }
        case 'sprint': {
            const series = paint((s) => hue(sprintHue[s.key] ?? 'slate'));
            return <BarChart series={series} unit={unit} summary={summary(series)} />;
        }
        case 'velocity': {
            const series = paint((s) => hue(s.key === 'committed' ? 'slate' : 'good'));
            return <BarChart series={series} unit={unit} summary={summary(series)} />;
        }
        case 'cumulative_flow': {
            const series = paint((s) => hue(s.color ?? categoryHue[s.category ?? ''] ?? 'slate'));
            return <StackedAreaChart series={series} unit={unit} summary={summary(series)} />;
        }
        default: {
            // Cycle time: outliers are their own series (a different shape and colour, named in the legend).
            const out = new Set(data.rows.filter((r) => r.outlier).map((r) => r.key as string));
            const points = data.series[0]?.points ?? [];
            const series: ChartSeries[] = [
                { name: 'Issue', color: hue('cobalt'), points: points.filter((p) => !out.has(p.key!)) },
                ...(out.size ? [{ name: 'Outlier (above the 85th percentile)', color: hue('coral'), dashed: true, points: points.filter((p) => out.has(p.key!)) }] : []),
            ];
            return <ScatterChart series={series} unit="days" summary={summary(series)} guide={data.meta.p85_days != null ? { label: `85th percentile ${data.meta.p85_days} days`, y: data.meta.p85_days } : undefined} />;
        }
    }
}

