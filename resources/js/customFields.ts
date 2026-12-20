import type { FieldDef } from '@/types';

/** Mirrors FieldType::NUMBER_RULE; the server stays the authority (spec 7.6, 11-R1). */
export const NUMBER_RULE = 'at most 15 digits, up to 4 after the point';

export const isEmpty = (v: unknown) => v === null || v === undefined || v === '' || v === false || (Array.isArray(v) && v.length === 0);

/**
 * The server's number rule (CustomFieldService::number) on what was typed: a plain decimal, at most 15 digits, at most 4
 * after the point, not counting leading zeros or trailing zeros after the point. Returns the refusal, or null when fine or blank.
 */
export function numberProblem(name: string, text: string): string | null {
    const s = text.trim();
    if (s === '') return null;
    const m = /^-?(\d+)(?:\.(\d+))?$/.exec(s);
    const int = m ? m[1].replace(/^0+/, '') : '';
    const fraction = m ? (m[2] ?? '').replace(/0+$/, '') : '';
    return m && fraction.length <= 4 && int.length + fraction.length <= 15 ? null : `${name} takes a number with ${NUMBER_RULE}.`;
}

/** One value as the page reads it: option names joined, a person by name, "Yes" for a ticked box; '' when empty. */
export function displayValue(def: Pick<FieldDef, 'type'>, value: unknown): string {
    if (isEmpty(value)) return '';
    if (Array.isArray(value)) return value.join(', ');
    if (def.type === 'checkbox') return 'Yes';
    if (def.type === 'user' && typeof value === 'object') return String((value as { name?: string }).name ?? '');
    return String(value);
}

/**
 * 11-R19: picking a type fills the description with its template when the description is empty or still another
 * type's template (what the form filled itself); anything the person wrote stays.
 */
export function templateFor(description: string, templates: (string | null)[], next: string | null): string {
    const blank = description.trim() === '';
    return blank || templates.some((t) => t !== null && t.trim() === description.trim()) ? (next ?? '') : description;
}

/** The form's starting values for a type: each field's default (11-R9), by key. */
export function defaultsFor(fields: FieldDef[]): Record<string, unknown> {
    return Object.fromEntries(fields.filter((f) => !isEmpty(f.default)).map((f) => [f.key, f.default]));
}

/** Fields of the type that have a value, then the rest ("Show N more fields", 5.1). */
export function splitByValue(fields: FieldDef[], values: Record<string, unknown>): { filled: FieldDef[]; empty: FieldDef[] } {
    return { filled: fields.filter((f) => !isEmpty(values[f.key])), empty: fields.filter((f) => isEmpty(values[f.key])) };
}

/** 11-R9: what removing a field from a type does to the values the person can see: they stay, hidden. */
export function removalText(type: string, field: string, count: number): string {
    return count === 0 ? `No ${type} issue you can see has a ${field} yet.` : `${count} ${type} ${count === 1 ? 'issue has' : 'issues have'} a ${field}; it is kept and comes back if you add the field again.`;
}
