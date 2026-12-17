// Spec 5.1: My issues are grouped by Focus unless the person chose status, priority, project or sprint (remembered on their profile).

export const focusGroups: [string, string][] = [
    ['waiting_on_you', 'Waiting on you'],
    ['blocking_others', 'Blocking others'],
    ['urgent_or_overdue', 'Urgent or overdue'],
    ['due_soon', 'Due in the next 3 days'],
    ['in_progress', 'In progress'],
    ['to_do', 'To do'],
];
export const groupings = [
    { value: 'focus', label: 'Focus' },
    { value: 'status', label: 'Status' },
    { value: 'priority', label: 'Priority' },
    { value: 'project', label: 'Project' },
    { value: 'sprint', label: 'Sprint' },
];
const priorities = ['highest', 'high', 'medium', 'low', 'lowest'];

export interface Groupable {
    key: string;
    status: string;
    priority: string;
    sprint?: string | null;
    focus?: string;
}

/** Sections with a heading, in a fixed order for focus and priority, else as the rows come; empty ones never appear. */
export function sections<T extends Groupable>(issues: T[], group: string): { name: string; issues: T[] }[] {
    const keyOf = (i: T) =>
        group === 'status' ? i.status : group === 'priority' ? i.priority : group === 'project' ? i.key.replace(/-\d+$/, '') : group === 'sprint' ? (i.sprint ?? 'No sprint') : (i.focus ?? 'to_do');
    const by = new Map<string, T[]>();
    issues.forEach((i) => by.set(keyOf(i), [...(by.get(keyOf(i)) ?? []), i]));
    const order = group === 'focus' ? focusGroups.map(([k]) => k) : group === 'priority' ? priorities : [...by.keys()].sort((a, b) => (a === 'No sprint' ? 1 : b === 'No sprint' ? -1 : 0));
    const labels = Object.fromEntries(focusGroups);

    return order.filter((k) => by.has(k)).map((k) => ({ name: group === 'focus' ? labels[k] : group === 'priority' ? k.charAt(0).toUpperCase() + k.slice(1) : k, issues: by.get(k)! }));
}
