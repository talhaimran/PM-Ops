// List columns, sorts and card pills for custom fields (11-R15). Pure, so it runs under `node --test`.
import { displayValue } from './customFields.ts';
import type { FieldDef, FieldKind } from '@/types';

export const MAX_COLUMNS = 8;

/** What the list needs of a field: the shared `field_defs` (per type) as one list, unique by key. */
export type FieldChoice = Pick<FieldDef, 'key' | 'name' | 'type'>;

export function fieldChoices(defs: Record<string, { fields: FieldChoice[] }>): FieldChoice[] {
    const seen = new Map<string, FieldChoice>();
    for (const { fields } of Object.values(defs ?? {})) for (const f of fields) if (!seen.has(f.key)) seen.set(f.key, { key: f.key, name: f.name, type: f.type });
    return [...seen.values()];
}

/** localStorage key: the chosen columns are remembered per page ("search", "issues:WEB"). */
export const columnsKey = (page: string) => `pm.columns.${page}`;

/** What was stored, back to keys the person can still pick; junk or an old field gives []. */
export function parseSaved(raw: string | null, valid: string[]): string[] {
    try {
        const list = JSON.parse(raw ?? '');
        return Array.isArray(list) ? list.filter((k): k is string => typeof k === 'string' && valid.includes(k)).slice(0, MAX_COLUMNS) : [];
    } catch {
        return [];
    }
}

/** FilterService's sortable kinds: multi-select and text-like fields can't be sorted. */
export const sortable = (type: FieldKind) => ['select', 'user', 'date', 'number', 'checkbox'].includes(type);

/** A list cell: option names joined, a person by name, "Yes", a date as the reader's locale writes it. */
export function cellText(def: FieldChoice, value: unknown): string {
    if (def.type === 'date' && typeof value === 'string' && value) return new Date(`${value}T00:00:00`).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' });
    return displayValue(def, value);
}

/** A card pill: the value, except a ticked checkbox, which names the field ("Approved"). */
export function pillText(def: FieldChoice, value: unknown): string {
    const text = cellText(def, value);
    return text && def.type === 'checkbox' ? def.name : text;
}
