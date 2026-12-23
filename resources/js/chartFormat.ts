const ISO = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/;

/** Table cells: an ISO instant reads "16 Dec 2026", plus the UTC time ("16 Dec 2026, 08:55") only when another value in the column falls on the same day. */
export function formatCells(values: unknown[]): (string | number | boolean | null)[] {
    const isInstant = (v: unknown): v is string => typeof v === 'string' && ISO.test(v);
    const days = new Map<string, number>();
    values.filter(isInstant).forEach((v) => days.set(v.slice(0, 10), (days.get(v.slice(0, 10)) ?? 0) + 1));
    return values.map((v) => {
        if (!isInstant(v)) return v as string | number | boolean | null;
        const date = new Date(v).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' });
        return (days.get(v.slice(0, 10)) ?? 0) > 1 ? `${date}, ${new Date(v).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', timeZone: 'UTC' })}` : date;
    });
}

/** A report row's columns. JavaScript lists whole-number keys (a status called "7") first, so put `date` back in front. */
export const rowKeys = (row: object) => Object.keys(row).sort((a, b) => Number(b === 'date') - Number(a === 'date'));
