import type { EstimateUnit, Rollup } from '@/types';

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

const parts = (iso: string) => {
    const [y, m, d] = iso.split('-').map(Number);
    return { y, m: m - 1, d };
};

/** "4–19 Mar", "4 Mar–19 Apr", "4 Dec 2026–19 Jan 2027"; one date when only one is known or both match. */
export function dueRange(earliest: string | null, latest: string | null): string {
    const a = parts((earliest ?? latest)!);
    const b = parts((latest ?? earliest)!);
    if (a.y === b.y && a.m === b.m && a.d === b.d) return `${a.d} ${MONTHS[a.m]}`;
    if (a.y !== b.y) return `${a.d} ${MONTHS[a.m]} ${a.y}–${b.d} ${MONTHS[b.m]} ${b.y}`;
    return a.m === b.m ? `${a.d}–${b.d} ${MONTHS[b.m]}` : `${a.d} ${MONTHS[a.m]}–${b.d} ${MONTHS[b.m]}`;
}

const num = (n: number) => String(Math.round(n * 10) / 10);

/** 10-R2: "13 pts", "1 pt", "6.5 h" (Project::unitLabel). */
export function unitLabel(n: number, unit: EstimateUnit): string {
    if (unit === 'hours') return `${num(n)} h`;
    return n === 1 ? '1 pt' : `${num(n)} pts`;
}

/** "3 of 8 done · 13 of 21 pts · due 4–19 Mar" (9-R11); the estimate (in the project's unit, 10-R2) and dates only when there are some. */
export function rollupText(r: Rollup): string {
    return [
        `${r.done} of ${r.children} done`,
        r.estimate.total > 0 && `${num(r.estimate.done)} of ${unitLabel(r.estimate.total, r.estimate.unit)}`,
        (r.due.earliest || r.due.latest) && `due ${dueRange(r.due.earliest, r.due.latest)}`,
    ]
        .filter(Boolean)
        .join(' · ');
}
