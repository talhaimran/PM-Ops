// 10-R13: the dashboard's three-column grid. Widgets sit at x (0-2), y (rows from 0), w (1-3 wide), h (1-4 tall); the server
// checks the same bounds on save. Everything here is pure, so a drag, a resize and the widget menu all use one packing rule.

export const COLUMNS = 3;
export const MAX_H = 4;

export interface Cell {
    id: number;
    x: number;
    y: number;
    w: number;
    h: number;
}

const clamp = (n: number, lo: number, hi: number) => Math.min(hi, Math.max(lo, n));
const overlaps = (a: Cell, b: Cell) => a.x < b.x + b.w && b.x < a.x + a.w && a.y < b.y + b.h && b.y < a.y + a.h;
export const byPlace = (a: Cell, b: Cell) => a.y - b.y || a.x - b.x || a.id - b.id;

/** Every cell inside the grid, none overlapping: each one (top to bottom, left to right) rises to the first free row. `fixed` keeps its row. */
export function pack(cells: Cell[], fixed?: number): Cell[] {
    const inside = cells.map((c) => {
        const w = clamp(c.w, 1, COLUMNS);
        return { ...c, w, h: clamp(c.h, 1, MAX_H), x: clamp(c.x, 0, COLUMNS - w), y: Math.max(0, c.y) };
    });
    const placed: Cell[] = inside.filter((c) => c.id === fixed);
    for (const cell of inside.filter((c) => c.id !== fixed).sort(byPlace)) {
        let y = 0;
        while (placed.some((p) => overlaps({ ...cell, y }, p))) y++;
        placed.push({ ...cell, y });
    }
    // The fixed cell took its place first; others around it settle above or below it.
    return cells.map((c) => placed.find((p) => p.id === c.id)!);
}

/** Put `id` at the given place (clamped to the grid), the others make room. */
export function place(cells: Cell[], id: number, to: Partial<Omit<Cell, 'id'>>): Cell[] {
    return pack(cells.map((c) => (c.id === id ? { ...c, ...to } : c)), id);
}

export type Step = 'left' | 'right' | 'up' | 'down' | 'wider' | 'narrower' | 'taller' | 'shorter';

/** The widget menu's moves; null when the step would leave the grid (the item is disabled). */
export function step(cells: Cell[], id: number, how: Step): Cell[] | null {
    const c = cells.find((x) => x.id === id);
    if (!c) return null;
    const to = {
        left: { x: c.x - 1 }, right: { x: c.x + 1 }, up: { y: c.y - 1 }, down: { y: c.y + 1 },
        wider: { w: c.w + 1 }, narrower: { w: c.w - 1 }, taller: { h: c.h + 1 }, shorter: { h: c.h - 1 },
    }[how];
    const next = { ...c, ...to };
    if (next.x < 0 || next.y < 0 || next.w < 1 || next.w > COLUMNS || next.x + next.w > COLUMNS || next.h < 1 || next.h > MAX_H) return null;

    return place(cells, id, to);
}

/** The cell a drag ended on: its pointer offset in pixels, rounded to whole columns and rows. */
export function dropAt(cell: Cell, dx: number, dy: number, colPx: number, rowPx: number): Partial<Cell> {
    return { x: cell.x + Math.round(dx / colPx), y: cell.y + Math.round(dy / rowPx) };
}

/** What to send to the layout route (every widget, as the server expects), or null when nothing moved. */
export function changed(before: Cell[], after: Cell[]): Cell[] | null {
    const same = before.length === after.length && before.every((b) => {
        const a = after.find((c) => c.id === b.id);
        return a && a.x === b.x && a.y === b.y && a.w === b.w && a.h === b.h;
    });

    return same ? null : after.map(({ id, x, y, w, h }) => ({ id, x, y, w, h }));
}
