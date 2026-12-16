import { formatCells } from '@/chartFormat';

/** 10-R14: the same numbers as the chart, as a table (also what the CSV holds). */
export default function ChartTable({ rows, columns }: { rows: Record<string, string | number | boolean | null>[]; columns: [key: string, label: string][] }) {
    // Dates read as the axis does; the CSV keeps the ISO values.
    const shown = Object.fromEntries(columns.map(([key]) => [key, formatCells(rows.map((r) => r[key]))]));
    return (
        <div className="max-h-96 overflow-auto rounded-card border border-line">
            <table className="w-full text-sm">
                <thead className="sticky top-0 bg-card-2 text-start text-muted">
                    <tr>
                        {columns.map(([key, label]) => (
                            <th key={key} scope="col" className="px-3 py-2 text-start font-medium">
                                {label}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {rows.map((row, i) => (
                        <tr key={i} className="border-t border-line">
                            {columns.map(([key]) => (
                                <td key={key} className="px-3 py-1.5 text-text">
                                    {typeof shown[key][i] === 'boolean' ? (shown[key][i] ? 'Yes' : '') : (shown[key][i] ?? '')}
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
