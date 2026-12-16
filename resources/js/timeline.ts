// Spec 7.13, 10-R12: the timeline's date ↔ x maths. Dates are ISO days (2026-12-16), counted in UTC days.
// shortcut: UTC days, switch to the viewer's timezone when users get one.

export type Zoom = 'weeks' | 'months' | 'quarters';
export type DragMode = 'move' | 'start' | 'end';

export const ZOOMS: Zoom[] = ['weeks', 'months', 'quarters'];
/** Pixels per day at each zoom. */
export const DAY_PX: Record<Zoom, number> = { weeks: 28, months: 8, quarters: 3 };

const DAY = 86_400_000;
const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

/** Days since 1970-01-01 (UTC). */
export const toDay = (iso: string) => Date.UTC(+iso.slice(0, 4), +iso.slice(5, 7) - 1, +iso.slice(8, 10)) / DAY;
export const fromDay = (n: number) => new Date(n * DAY).toISOString().slice(0, 10);
export const addDays = (iso: string, n: number) => fromDay(toDay(iso) + n);

/** The first day of the week (Monday), month or quarter holding `iso`. */
export function unitStart(iso: string, zoom: Zoom): string {
    if (zoom === 'weeks') return addDays(iso, -((new Date(toDay(iso) * DAY).getUTCDay() + 6) % 7));
    const month = +iso.slice(5, 7) - 1;
    return `${iso.slice(0, 4)}-${String((zoom === 'quarters' ? month - (month % 3) : month) + 1).padStart(2, '0')}-01`;
}

/** The first day of the next unit after the one holding `iso`. */
export function nextUnit(iso: string, zoom: Zoom): string {
    const start = unitStart(iso, zoom);
    if (zoom === 'weeks') return addDays(start, 7);
    const d = new Date(toDay(start) * DAY);
    d.setUTCMonth(d.getUTCMonth() + (zoom === 'quarters' ? 3 : 1));
    return d.toISOString().slice(0, 10);
}

/** The drawn range: every date and today, padded by a unit each side, whole units. `to` is exclusive. */
export function range(dates: (string | null)[], today: string, zoom: Zoom): { from: string; to: string } {
    const days = [today, ...dates.filter((d): d is string => !!d)].map(toDay);
    const first = unitStart(fromDay(Math.min(...days)), zoom);
    return { from: unitStart(addDays(first, -1), zoom), to: nextUnit(nextUnit(fromDay(Math.max(...days)), zoom), zoom) };
}

export const xOf = (iso: string, from: string, zoom: Zoom) => (toDay(iso) - toDay(from)) * DAY_PX[zoom];

/** A bar runs from the start of its first day to the end of its due day. */
export const widthOf = (start: string, due: string, zoom: Zoom) => (toDay(due) - toDay(start) + 1) * DAY_PX[zoom];

/** The header's units between from and to: label, x and width. */
export function ticks(from: string, to: string, zoom: Zoom): { label: string; x: number; width: number }[] {
    const out = [];
    for (let at = unitStart(from, zoom); toDay(at) < toDay(to); at = nextUnit(at, zoom)) {
        const month = +at.slice(5, 7) - 1;
        const label =
            zoom === 'weeks' ? `${+at.slice(8, 10)} ${MONTHS[month]}` : zoom === 'months' ? `${MONTHS[month]} ${at.slice(0, 4)}` : `Q${month / 3 + 1} ${at.slice(0, 4)}`;
        out.push({ label, x: xOf(at, from, zoom), width: widthOf(at, addDays(nextUnit(at, zoom), -1), zoom) });
    }
    return out;
}

/** The dates a drag of `dx` pixels gives, snapped to whole days. A resize never crosses the other end. */
export function dragDates(start: string, due: string, dx: number, mode: DragMode, zoom: Zoom): { start: string; due: string } {
    const days = Math.round(dx / DAY_PX[zoom]) || 0;
    if (mode === 'move') return { start: addDays(start, days), due: addDays(due, days) };
    if (mode === 'start') return { start: fromDay(Math.min(toDay(start) + days, toDay(due))), due };
    return { start, due: fromDay(Math.max(toDay(due) + days, toDay(start))) };
}

/** "3 Nov to 12 Dec": the bar's accessible dates. */
export const spoken = (start: string, due: string) => {
    const day = (iso: string) => `${+iso.slice(8, 10)} ${MONTHS[+iso.slice(5, 7) - 1]}`;
    return start === due ? day(due) : `${day(start)} to ${day(due)}`;
};

/**
 * Tells a bar's click from the end of a drag. Every press starts clean, and a click swallows the drag at most once, so
 * after a drag a click on any bar (or Enter) still opens the drawer.
 */
export function dragGuard() {
    let moved = false;
    return {
        press: () => void (moved = false),
        move: (dx: number) => void (Math.abs(dx) > 3 && (moved = true)),
        moved: () => moved,
        /** true when this click ends a drag (and should do nothing). */
        click: () => {
            const swallow = moved;
            moved = false;
            return swallow;
        },
    };
}
