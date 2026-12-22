// The filter bar's model on the client (spec 7.12, 4-R1): which fields exist, how a chip reads, and how a change becomes the query.
// The server's FilterService is the rule; this only shapes what it was given. Pure, so it runs under `node --test`.

import type { FieldKind } from '@/types';

/** A plain decimal; refuses 0x1A, 1e3, Infinity that Number() accepts. */
export const isNumber = (v: string) => /^-?\d+(\.\d+)?$/.test(v.trim());

export type Range = { from?: string; to?: string };
export type Estimate = { min?: number; max?: number };
export type FilterValue = string[] | Range | Estimate | boolean | string | { [field: string]: FilterValue };
export type Filter = Record<string, FilterValue | undefined>;

/** FilterService::options(): only what the viewer can see. */
export interface FilterOptions {
    projects: string[];
    types: string[];
    priorities: string[];
    categories: string[];
    resolutions: string[];
    via: string[];
    statuses: string[];
    labels: string[];
    versions: string[];
    archived_versions: string[];
    sprints: string[];
    members: { name: string; email: string }[];
    groups: string[];
    agents: { value: string; label: string }[];
    /** 11-R14: live, filterable custom fields (definitions only; people come from `members`). */
    custom_fields?: { key: string; name: string; type: FieldKind; options: string[] }[];
}

/** A saved filter in the menu (SavedFilterResource); `project` is the key it is shared with. */
export interface SavedFilterItem {
    id: number;
    name: string;
    filter: Filter;
    visibility: 'private' | 'project';
    project: string | null;
    owner: string | null;
    starred: boolean;
    /** The owner, or an Admin of the project it is shared with. */
    can_manage: boolean;
}

export type Choice = { value: string; label: string };
/** list: pick from choices; keys: type issue keys; date, estimate and number (a custom field, negatives allowed): ranges; bool: yes or no. */
export type Kind = 'list' | 'keys' | 'date' | 'estimate' | 'number' | 'bool' | 'gone';
export interface FieldDef {
    name: string;
    label: string;
    /** "3 assignees" */
    plural: string;
    kind: Kind;
    choices?: (o: FilterOptions) => Choice[];
    /** An old name the server still reads (9-D2): its chip shows when set, but Add filter doesn't offer it. */
    legacy?: boolean;
}

const human = (value: string) => (value === 'wont_do' ? 'Won’t do' : value.charAt(0).toUpperCase() + value.slice(1).replace(/_/g, ' '));
const plain = (values: string[]) => values.map((value) => ({ value, label: human(value) }));
const raw = (values: string[]) => values.map((value) => ({ value, label: value }));
const people = (extra: Choice[] = []) => (o: FilterOptions) => [{ value: 'me', label: 'Me' }, ...extra, ...o.members.map((m) => ({ value: m.email, label: m.name }))];
const list = (name: string, label: string, plural: string, choices: FieldDef['choices']): FieldDef => ({ name, label, plural, kind: 'list', choices });
const keys = (name: string, label: string): FieldDef => ({ name, label, plural: 'issues', kind: 'keys' });
const date = (name: string, label: string): FieldDef => ({ name, label, plural: '', kind: 'date' });
const bool = (name: string, label: string): FieldDef => ({ name, label, plural: '', kind: 'bool' });

/** Every field but `q` (the search box), in FilterService::FIELDS order. */
export const FIELD_DEFS: FieldDef[] = [
    list('project', 'Project', 'projects', (o) => raw(o.projects)),
    list('type', 'Type', 'types', (o) => plain(o.types)),
    list('status', 'Status', 'statuses', (o) => raw(o.statuses)),
    list('category', 'Status category', 'categories', (o) => plain(o.categories)),
    list('resolution', 'Resolution', 'resolutions', (o) => plain(o.resolutions)),
    list('priority', 'Priority', 'priorities', (o) => plain(o.priorities)),
    list('label', 'Label', 'labels', (o) => raw(o.labels)),
    list('fix_version', 'Fix version', 'fix versions', (o) => [{ value: 'none', label: 'No fix version' }, { value: 'unreleased', label: 'Unreleased' }, ...raw(o.versions)]),
    list('affects_version', 'Affects version', 'affects versions', (o) => [{ value: 'none', label: 'No affects version' }, { value: 'unreleased', label: 'Unreleased' }, ...raw(o.versions)]),
    list('assignee', 'Assignee', 'assignees', people([{ value: 'unassigned', label: 'Unassigned' }])),
    list('reporter', 'Reporter', 'reporters', people()),
    list('watcher', 'Watcher', 'watchers', people()),
    list('mentioned', 'Mentioned', 'people', people()),
    list('group', 'Team', 'teams', (o) => raw(o.groups)),
    date('created', 'Created'),
    date('updated', 'Updated'),
    date('resolved', 'Resolved'),
    date('due', 'Due'),
    date('start', 'Start'),
    bool('overdue', 'Overdue'),
    list('sprint', 'Sprint', 'sprints', (o) => [{ value: 'current', label: 'Current sprint' }, { value: 'open', label: 'Open sprints' }, { value: 'backlog', label: 'Backlog' }, ...raw(o.sprints)]),
    keys('parent', 'Parent'),
    { ...keys('epic', 'Epic (old name for Parent)'), legacy: true },
    { name: 'estimate', label: 'Estimate', plural: '', kind: 'estimate' },
    bool('blocked', 'Blocked'),
    keys('blocked_by', 'Blocked by'),
    bool('predecessors_open', 'Predecessors open'),
    keys('linked_to', 'Linked to'),
    bool('changed_by_agent', 'Changed by an agent'),
    list('via', 'Changed via', 'channels', (o) => raw(o.via)),
    list('by_agent', 'By agent', 'agents', (o) => o.agents),
    bool('has_attachments', 'Has attachments'),
    bool('has_open_pr', 'Has open PR'),
    bool('pr_merged', 'PR merged'),
    bool('has_branch', 'Has branch'),
    bool('cleared', 'Cleared from board'),
];

export const def = (name: string) => FIELD_DEFS.find((d) => d.name === name);

export const isEmpty = (value: unknown) =>
    value === undefined || value === null || value === '' || (Array.isArray(value) && value.length === 0) || (typeof value === 'object' && !Array.isArray(value) && Object.keys(value as object).length === 0);

/** The chips in use, in field order. */
export const activeFields = (filter: Filter, extra: FieldDef[] = []) => {
    const known = [...FIELD_DEFS, ...extra];
    // A custom field key with no definition (archived or unknown) stays active: it gets a remove-only chip (goneDefs).
    const unknown = Object.keys(filter).filter((name) => name.startsWith('custom_fields.') && !known.some((d) => d.name === name) && !isEmpty(filter[name]));
    return [...known.filter((d) => !isEmpty(filter[d.name])).map((d) => d.name), ...unknown];
};

/**
 * What "Add filter" offers: fields not in use; Project only where the page spans projects. `exclude` names fields a page
 * can't use (and `q`, the search box, and `me`, a value, which the bar also reads from it).
 */
export const addable = (filter: Filter, options: FilterOptions, exclude: string[] = [], extra: FieldDef[] = []) =>
    [...FIELD_DEFS, ...extra].filter((d) => !d.legacy && isEmpty(filter[d.name]) && !exclude.includes(d.name) && (d.name !== 'project' || options.projects.length > 0));

/** The filter with one field set, or dropped when the value is empty (false is a value). */
export function withField(filter: Filter, name: string, value: FilterValue | undefined): Filter {
    const { [name]: _gone, ...rest } = filter;
    return isEmpty(value) ? rest : { ...rest, [name]: value };
}

/** The query string's data: the filter, the sort and the field columns (Inertia writes nested values as `created[from]=-7d`). */
export const queryFor = (filter: Filter, sort?: string | null, columns: string[] = []) => ({ ...filter, ...(sort ? { sort } : {}), ...(columns.length ? { columns: columns.join(',') } : {}) });

const CF = 'custom_fields.';

/** 11-R14: one chip definition per live custom field, named `custom_fields.<key>` (the bar works on a flat filter, see flattenFilter). */
export function customDefs(options: FilterOptions): FieldDef[] {
    return (options.custom_fields ?? []).map(({ key, name, type, options: names }) => {
        const d = { name: CF + key, label: name, plural: 'values' };
        if (type === 'select' || type === 'multi_select') return { ...d, kind: 'list' as const, choices: () => [{ value: 'none', label: 'Empty' }, ...raw(names)] };
        if (type === 'user') return { ...d, kind: 'list' as const, choices: people([{ value: 'none', label: 'Empty' }]) };
        if (type === 'date') return { ...d, kind: 'date' as const };
        if (type === 'number') return { ...d, kind: 'number' as const };
        return { ...d, kind: 'bool' as const };
    });
}

/**
 * A filter the server kept on a field that was archived or doesn't exist matches nothing (4-R4): give it a remove-only chip
 * so the person can see why the list is empty and drop it.
 */
export const goneDefs = (flat: Filter, known: FieldDef[]): FieldDef[] =>
    Object.keys(flat)
        .filter((name) => name.startsWith(CF) && !known.some((d) => d.name === name))
        .map((name) => ({ name, label: `${name.slice(CF.length)} (field removed)`, plural: '', kind: 'gone' as const }));

/** `{custom_fields: {severity: …}}` as `{'custom_fields.severity': …}`, so the bar treats a field like any other. */
export function flattenFilter(filter: Filter): Filter {
    const { custom_fields, ...rest } = filter;
    if (!custom_fields || typeof custom_fields !== 'object' || Array.isArray(custom_fields)) return filter;
    return { ...rest, ...Object.fromEntries(Object.entries(custom_fields).map(([key, v]) => [CF + key, v as FilterValue])) };
}

export function nestFilter(flat: Filter): Filter {
    const out: Filter = {};
    const fields: Record<string, FilterValue> = {};
    for (const [name, v] of Object.entries(flat)) {
        if (v === undefined) continue;
        if (name.startsWith(CF)) fields[name.slice(CF.length)] = v;
        else out[name] = v;
    }
    return Object.keys(fields).length ? { ...out, custom_fields: fields } : out;
}

export const presetRanges: { label: string; value: Range }[] = [
    { label: 'Today', value: { from: 'today', to: 'today' } },
    { label: 'Last 7 days', value: { from: '-7d', to: 'today' } },
    { label: 'Last 30 days', value: { from: '-30d', to: 'today' } },
    { label: 'Next 7 days', value: { from: 'today', to: '+7d' } },
];

/** "-7d" as "7 days ago"; today and YYYY-MM-DD stay. */
function dateText(token: string): string {
    const m = /^([+-])(\d+)([dw])$/.exec(token);
    if (!m) return token;
    const n = Number(m[2]);
    const unit = `${m[3] === 'w' ? 'week' : 'day'}${n === 1 ? '' : 's'}`;
    return m[1] === '-' ? `${n} ${unit} ago` : `in ${n} ${unit}`;
}

/** A chip's value: up to two names, then a count ("3 assignees"). */
export function chipValue(d: FieldDef, value: FilterValue, options: FilterOptions): string {
    if (d.kind === 'gone') return '';
    if (d.kind === 'bool') return value ? 'Yes' : 'No';
    if (d.kind === 'date') {
        const { from, to } = value as Range;
        const preset = presetRanges.find((p) => p.value.from === from && p.value.to === to);
        if (preset) return preset.label;
        return from && to ? `${dateText(from)} to ${dateText(to)}` : from ? `from ${dateText(from)}` : `until ${dateText(to!)}`;
    }
    if (d.kind === 'estimate' || d.kind === 'number') {
        const { min, max } = value as Estimate;
        return min !== undefined && max !== undefined ? `${min} to ${max}` : min !== undefined ? `at least ${min}` : `at most ${max}`;
    }
    const values = value as string[];
    const known = d.choices?.(options) ?? [];
    if (values.length > 2) return `${values.length} ${d.plural}`;
    return values.map((v) => known.find((c) => c.value === v)?.label ?? v).join(', ');
}

/** The query string for a request that isn't an Inertia visit (the export): arrays as `key[]=`, objects as `key[part]=`, to any depth. */
export function queryString(data: Record<string, unknown>): string {
    const params = new URLSearchParams();
    const add = (key: string, value: unknown) => {
        if (Array.isArray(value)) value.forEach((v) => params.append(`${key}[]`, String(v)));
        else if (value && typeof value === 'object') Object.entries(value).forEach(([part, v]) => add(`${key}[${part}]`, v));
        else if (value !== undefined && value !== null && value !== '') params.append(key, String(value));
    };
    Object.entries(data).forEach(([key, value]) => add(key, value));
    return params.toString();
}
