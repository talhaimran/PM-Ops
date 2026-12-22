// The board's live region (design system Accessibility page). Pure, so it runs under `node --test`.

/** What a drop says: a move only once the server took it; a blocked drop waiting for its confirm (2-D4) says so. */
export function dropAnnouncement(key: string, lane: string, index: number, total: number, state: 'moved' | 'confirm' | 'kept'): string {
    if (state === 'confirm') return `${key} not moved yet: confirm the move to ${lane}.`;
    if (state === 'kept') return `${key} not moved.`;
    return `${key} moved to ${lane}, position ${index + 1} of ${total}`;
}

/** 10-R11: a board cell is a swimlane's part of a column; lane keys ("epic:12", "none") never hold a slash. */
export const cellKey = (lane: string, column: string) => `${lane}/${column}`;

export function splitCell(key: string): [lane: string, column: string] {
    const at = key.indexOf('/');
    return [key.slice(0, at), key.slice(at + 1)];
}

/** Spec 5.1: above 12 cards a column goes compact, unless the person chose a density. */
export const isCompact = (density: 'comfortable' | 'compact' | null, cards: number) => (density ? density === 'compact' : cards > 12);

/** Spec 5.1: a column (or swimlane cell) shows this many cards, then "Show N more". */
export const SHOW_FIRST = 20;

/** 10-R10: the column header's "4 / 3", in the warning colour when over; null without a limit. */
export const wipNote = (count: number, limit: number | null) => (limit === null ? null : { text: `${count} / ${limit}`, over: count > limit });

/** What a refused web move asks about: 2-D4 under `confirm`, a WIP limit (10-R10) under `wip_limit`. Empty: not a question. */
export const moveQuestions = (errors: Record<string, string | undefined>) => [errors.confirm, errors.wip_limit].filter((t): t is string => !!t);

/** A skipped issue's line: its key first, unless the reason already names it ("WEB is archived…" doesn't). */
export const skipReason = ({ key, reason }: { key: string; reason: string }) => (new RegExp(`\\b${key}\\b`).test(reason) ? reason : `${key}: ${reason}`);

/** 10-R9: the list query behind "N cleared · Show": the board's filters, the column's statuses and only cleared issues. */
export const clearedQuery = (filter: Record<string, unknown>, statuses: string[]) => ({ ...filter, status: statuses, cleared: true });
