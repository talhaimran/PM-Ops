import Avatar from '@/Components/Avatar';
import PrBadge from '@/Components/PrBadge';
import IssueTypeIcon from '@/Components/IssueTypeIcon';
import PriorityIcon from '@/Components/PriorityIcon';
import { resolutionLabels } from '@/Components/ResolutionChip';
import StatusLozenge from '@/Components/StatusLozenge';
import { issueUrl, onPeekClick } from '@/issueUrl';
import { linkable } from '@/customFields';
import { cellText, type FieldChoice, sortable } from '@/fieldColumns';
import { Issue } from '@/types';
import { unitLabel } from '@/rollup';
import Checkbox from '@/Components/Checkbox';
import { Link } from '@inertiajs/react';
import { ArrowDown, ArrowUp, Ban } from 'lucide-react';

type Column = { sort?: string; label: string; className?: string; cell: (i: Issue, peek?: boolean) => React.ReactNode };

const builtIn: Column[] = [
    { sort: 'type', label: 'Type', className: 'w-12', cell: (i) => <IssueTypeIcon type={i.type} /> },
    {
        sort: 'key',
        label: 'Key',
        className: 'w-24 whitespace-nowrap',
        cell: (i) => (
            <Link href={issueUrl(i.key)} className="text-primary hover:underline">
                {i.key}
            </Link>
        ),
    },
    {
        sort: 'title',
        label: 'Summary',
        className: 'min-w-48',
        // The summary peeks where the page has a drawer; the key always goes to the full page.
        cell: (i, peek) => (
            <Link href={issueUrl(i.key)} onClick={peek ? onPeekClick(i.key) : undefined} className="line-clamp-1 hover:text-primary hover:underline">
                {i.title}
            </Link>
        ),
    },
    {
        sort: 'status',
        label: 'Status',
        className: 'w-36',
        cell: (i) => (
            <span className="flex flex-col items-start gap-0.5">
                <StatusLozenge status={i.status} category={i.category} color={i.status_color} />
                {i.resolution && i.resolution !== 'done' && <span className="text-xs text-muted">{resolutionLabels[i.resolution]}</span>}
                <span className="text-xs">
                    <PrBadge pr={i.pr} />
                </span>
                {i.blocked && (
                    <span className="flex items-center gap-1 text-xs text-t-bad">
                        <Ban className="h-3 w-3" aria-hidden="true" />
                        Blocked
                    </span>
                )}
            </span>
        ),
    },
    {
        sort: 'assignee',
        label: 'Assignee',
        className: 'hidden md:table-cell w-44',
        cell: (i) =>
            i.assignee ? (
                <span className="flex items-center gap-2">
                    <Avatar name={i.assignee.name} email={i.assignee.email} />
                    <span className="truncate">{i.assignee.name}</span>
                </span>
            ) : (
                <span className="text-muted">Unassigned</span>
            ),
    },
    {
        sort: 'priority',
        label: 'Priority',
        className: 'hidden md:table-cell w-28',
        cell: (i) => (
            <span className="flex items-center gap-1.5 capitalize">
                <PriorityIcon priority={i.priority} />
                {i.priority}
            </span>
        ),
    },
    { sort: 'estimate', label: 'Estimate', className: 'hidden lg:table-cell w-16 text-right', cell: (i) => (i.estimate === null ? '' : unitLabel(i.estimate, i.estimate_unit)) },
    {
        sort: 'updated',
        label: 'Updated',
        className: 'hidden xl:table-cell w-28 whitespace-nowrap',
        cell: (i) => new Date(i.updated_at).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }),
    },
];

/** 11-R15: a chosen custom field as a column; sorts where the server can (select, person, date, number, checkbox). */
const fieldColumn = (f: FieldChoice): Column => ({
    sort: sortable(f.type) ? `field.${f.key}` : undefined,
    label: f.name,
    className: 'min-w-28 max-w-56',
    cell: (i) => {
        const value = i.custom_fields?.[f.key];
        const text = cellText(f, value);
        if (f.type === 'user' && text) return <span className="flex items-center gap-2"><Avatar name={text} email={(value as { email?: string }).email} /><span className="truncate">{text}</span></span>;
        if (linkable(f, value)) return <a href={value} target="_blank" rel="noopener noreferrer" className="line-clamp-1 break-words text-primary hover:underline" title={text} onClick={(e) => e.stopPropagation()}>{text}</a>;
        return <span className="line-clamp-1 break-words" title={text}>{text}</span>;
    },
});

/**
 * Compact issue list as a real table (th scope, aria-sort) with clickable sortable headers. `sort` is the current value ("-" prefix = descending).
 */
export default function IssueTable({
    issues,
    sort,
    onSort,
    peek = false,
    empty = 'No issues match these filters.',
    selection,
    matching,
    fields = [],
}: {
    issues: Issue[];
    /** The chosen custom field columns, after the built-in ones. */
    fields?: FieldChoice[];
    sort?: string;
    onSort?: (sort: string) => void;
    peek?: boolean;
    empty?: string;
    /** Row checkboxes (the list view only): the selected keys, at most `max`. */
    selection?: { keys: string[]; max: number; onChange: (keys: string[]) => void };
    /** "Select all N matching" (4-R16), offered once the whole page is selected: `total` is the filter's count. */
    matching?: { total: number; all: boolean; onChange: (all: boolean) => void };
}) {
    const columns = [...builtIn, ...fields.map(fieldColumn)];
    const current = sort ?? '-key';
    const chosen = selection?.keys ?? [];
    const toggle = (key: string) => selection?.onChange(chosen.includes(key) ? chosen.filter((k) => k !== key) : [...chosen, key]);
    const allOnPage = issues.length > 0 && issues.every((i) => chosen.includes(i.key));

    return (
        <div className="overflow-x-auto rounded-card border border-line bg-card shadow-xs">
            {matching && allOnPage && matching.total > issues.length && (
                <p aria-live="polite" className="border-b border-line bg-card-2 px-3 py-2 text-sm text-text">
                    {matching.all ? `All ${matching.total} matching issues are selected. ` : `All ${issues.length} on this page are selected. `}
                    <button type="button" className="text-primary hover:underline" onClick={() => matching.onChange(!matching.all)}>
                        {matching.all ? 'Select this page only' : `Select all ${matching.total} matching`}
                    </button>
                </p>
            )}
            <table className="min-w-full text-left">
                <thead className="border-b border-line text-xs text-muted">
                    <tr>
                        {selection && (
                            <th scope="col" className="w-10 px-3 py-2.5">
                                <Checkbox
                                    aria-label="Select all issues on this page"
                                    checked={allOnPage}
                                    onChange={() => selection.onChange(allOnPage ? chosen.filter((k) => !issues.some((i) => i.key === k)) : [...new Set([...chosen, ...issues.map((i) => i.key)])].slice(0, selection.max))}
                                />
                            </th>
                        )}
                        {columns.map((c) => {
                            const active = current.replace('-', '') === c.sort;
                            const desc = current.startsWith('-');
                            return (
                                <th
                                    key={`${c.sort}-${c.label}`}
                                    scope="col"
                                    className={`px-3 py-2.5 ${c.className ?? ''}`}
                                    aria-sort={active ? (desc ? 'descending' : 'ascending') : 'none'}
                                >
                                    {onSort && c.sort ? (
                                        <button
                                            className={`-mx-1.5 inline-flex h-control-h-sm items-center gap-1 rounded-sm px-1.5 hover:bg-card-2 hover:text-text ${active ? 'text-text' : ''}`}
                                            onClick={() => onSort(active && !desc ? `-${c.sort}` : c.sort!)}
                                        >
                                            {c.label}
                                            {active && (desc ? <ArrowDown className="h-3.5 w-3.5" aria-hidden="true" /> : <ArrowUp className="h-3.5 w-3.5" aria-hidden="true" />)}
                                        </button>
                                    ) : (
                                        c.label
                                    )}
                                </th>
                            );
                        })}
                    </tr>
                </thead>
                <tbody className="divide-y divide-line">
                    {issues.length === 0 && (
                        <tr>
                            <td colSpan={columns.length + (selection ? 1 : 0)} className="px-3 py-10 text-center text-muted">
                                {empty}
                            </td>
                        </tr>
                    )}
                    {issues.map((i) => (
                        <tr key={i.id} className="h-11 hover:bg-card-2">
                            {selection && (
                                <td className="w-10 px-3 py-1.5">
                                    <Checkbox
                                        aria-label={`Select ${i.key}`}
                                        checked={chosen.includes(i.key)}
                                        disabled={!chosen.includes(i.key) && chosen.length >= selection.max}
                                        onChange={() => toggle(i.key)}
                                    />
                                </td>
                            )}
                            {columns.map((c) => (
                                <td key={`${c.sort}-${c.label}`} className={`px-3 py-1.5 ${c.className ?? ''}`}>
                                    {c.cell(i, peek)}
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
