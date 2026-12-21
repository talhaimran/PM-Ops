import ChartOrTable from '@/Components/Dashboard/ChartOrTable';
import PieChart from '@/Components/Charts/PieChart';
import EmptyState from '@/Components/EmptyState';

interface Row {
    label: string;
    count: number;
    color?: string | null;
    category?: string;
}

// The palette's category colours (spec 7.4): a status takes its own colour, else its category's; the rest take the next in turn.
const order = ['cobalt', 'teal', 'amber', 'coral', 'sky', 'sand', 'slate', 'good'];
const categoryHue: Record<string, string> = { to_do: 'sky', in_progress: 'amber', done: 'good' };
const colorOf = (r: Row, i: number, by: string) => `var(--c-${by === 'status' ? (r.color ?? categoryHue[r.category ?? ''] ?? 'slate') : order[i % order.length]})`;

/** Breakdown widget: issues by status, priority, assignee or type as a pie or labelled bars; every row names its count (colour is never the only signal). */
export default function Breakdown({ by, label, chart, rows }: { by: string; label: string; chart: 'pie' | 'bar'; rows: Row[] }) {
    if (rows.length === 0) return <EmptyState compact title="No issues to break down." />;
    const total = rows.reduce((n, r) => n + r.count, 0);
    const max = Math.max(1, ...rows.map((r) => r.count));
    const summary = `Issues by ${label}: ${rows.map((r) => `${r.label} ${r.count}`).join(', ')}.`;

    const chartBody = (
        <div className="flex flex-wrap items-center gap-4">
            {chart === 'pie' && <PieChart slices={rows.map((r, i) => ({ ...r, color: colorOf(r, i, by) }))} summary={summary} />}
            <ul role={chart === 'bar' ? 'img' : undefined} aria-label={chart === 'bar' ? summary : undefined} className="grid min-w-40 flex-1 gap-1.5 text-sm">
                {rows.map((r, i) => (
                    <li key={i} className="grid grid-cols-[6rem_minmax(0,1fr)_auto] items-center gap-2">
                        <span className="flex items-center gap-1.5 truncate text-muted">
                            <span aria-hidden="true" className="h-2 w-2 shrink-0 rounded-pill" style={{ background: colorOf(r, i, by) }} />
                            {r.label}
                        </span>
                        {chart === 'bar' ? (
                            <span className="h-2 overflow-hidden rounded-pill bg-card-2">
                                <span className="block h-full" style={{ width: `${(r.count / max) * 100}%`, background: colorOf(r, i, by) }} />
                            </span>
                        ) : (
                            <span />
                        )}
                        <span className="text-text">
                            {r.count}
                            {chart === 'pie' && <span className="text-muted"> ({Math.round((r.count / total) * 100)}%)</span>}
                        </span>
                    </li>
                ))}
            </ul>
        </div>
    );

    return <ChartOrTable chart={chartBody} rows={rows.map((r) => ({ label: r.label, count: r.count }))} columns={[['label', 'Name'], ['count', 'Issues']]} />;
}
