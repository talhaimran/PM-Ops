import ChartTable from '@/Components/Charts/ChartTable';
import EmptyState from '@/Components/EmptyState';
import { ReactNode, useState } from 'react';

/** A chart with its "Table" alternative (10-R14): the same numbers, one toggle. */
export default function ChartOrTable({ chart, rows, columns, empty = 'No issues in this range.' }: { chart: ReactNode; rows: Record<string, string | number | boolean | null>[]; columns: [string, string][]; empty?: string }) {
    const [table, setTable] = useState(false);
    if (rows.length === 0) return <EmptyState compact title={empty} />;

    return (
        <div>
            <div className="mb-2 flex justify-end">
                <button type="button" aria-pressed={table} onClick={() => setTable(!table)} className="rounded-ctl border border-line-2 px-2 py-0.5 text-xs text-text hover:bg-card-2">
                    {table ? 'Chart' : 'Table'}
                </button>
            </div>
            {table ? <ChartTable rows={rows} columns={columns} /> : chart}
        </div>
    );
}
