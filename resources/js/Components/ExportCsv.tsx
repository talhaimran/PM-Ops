import SecondaryButton from '@/Components/SecondaryButton';
import { Filter, queryFor, queryString } from '@/filters';
import { Download } from 'lucide-react';
import { useState } from 'react';

/** 4-R19: downloads the current results as CSV; a cut-off export says so. `project` narrows a project's list to it. */
export default function ExportCsv({ filter, sort, project, columns = [] }: { filter: Filter; sort?: string | null; project?: string; /** The chosen custom field columns (11-R15): the CSV carries them. */ columns?: string[] }) {
    const [note, setNote] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    // Fetched, not linked, so the page can read X-Truncated.
    const run = async () => {
        setBusy(true);
        setNote(null);
        try {
            const query = queryString(queryFor(project ? { ...filter, project: [project] } : filter, sort, columns));
            const response = await fetch(`${route('issues.export')}?${query}`, { headers: { Accept: 'text/csv' }, credentials: 'same-origin' });
            if (!response.ok) throw new Error(String(response.status));
            const link = document.createElement('a');
            link.href = URL.createObjectURL(await response.blob());
            link.download = /filename="?([^";]+)/.exec(response.headers.get('Content-Disposition') ?? '')?.[1] ?? 'pmops-issues.csv';
            link.click();
            URL.revokeObjectURL(link.href);
            const total = response.headers.get('X-Truncated');
            if (total) setNote(`Exported the first ${Number(response.headers.get('X-Export-Limit')).toLocaleString()} of ${Number(total).toLocaleString()}. Narrow the filters to export the rest.`);
        } catch {
            setNote('The export failed. Try again.');
        } finally {
            setBusy(false);
        }
    };

    return (
        <>
            <SecondaryButton onClick={run} disabled={busy} className="!h-control-h-sm whitespace-nowrap">
                <Download className="h-4 w-4" aria-hidden="true" />
                Export CSV
            </SecondaryButton>
            <p role="status" className={`basis-full text-end text-sm text-muted ${note ? '' : 'hidden'}`}>
                {note}
            </p>
        </>
    );
}
