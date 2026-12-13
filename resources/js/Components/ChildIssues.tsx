import EmptyState from '@/Components/EmptyState';
import IssueTypeIcon from '@/Components/IssueTypeIcon';
import SecondaryButton from '@/Components/SecondaryButton';
import StatusLozenge from '@/Components/StatusLozenge';
import { issueUrl } from '@/issueUrl';
import { rollupText } from '@/rollup';
import { Issue } from '@/types';
import { Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';

/**
 * Spec 7.1 / 5.1: the Child issues panel at every level: the rollup line with a token-coloured bar carrying the same text,
 * then the children the reader can see (the server leaves hidden ones out of the list and the counts). `onAdd` is absent for
 * viewers and for a level with nothing below it.
 */
export default function ChildIssues({ issue, onAdd }: { issue: Issue; onAdd?: () => void }) {
    const children = issue.children ?? [];
    const rollup = issue.rollup;
    const text = rollup && rollup.children > 0 ? rollupText(rollup) : '';

    return (
        <section aria-labelledby="child-issues">
            <div className="mb-2 flex items-center justify-between gap-2">
                <h2 id="child-issues" className="font-semibold">
                    Child issues
                </h2>
                {onAdd && children.length > 0 && (
                    <SecondaryButton onClick={onAdd}>
                        <Plus className="me-1 h-4 w-4" aria-hidden="true" />
                        Add child issue
                    </SecondaryButton>
                )}
            </div>
            {children.length === 0 ? (
                <EmptyState title="No child issues." hint="Add one to break this down." action={onAdd && { label: 'Add child issue', onClick: onAdd }} />
            ) : (
                <>
                    {rollup && (
                        <div className="mb-2">
                            <div role="progressbar" aria-label="Child issues done" aria-valuemin={0} aria-valuemax={100} aria-valuenow={rollup.percent} aria-valuetext={text} className="h-2 overflow-hidden rounded-pill bg-card-2">
                                <div className="h-full rounded-pill bg-c-good" style={{ width: `${rollup.percent}%` }} />
                            </div>
                            <p className="mt-1 text-sm text-muted">{text}</p>
                        </div>
                    )}
                    <ul className="divide-y divide-line rounded-ctl border border-line">
                        {children.map((c) => (
                            <li key={c.key}>
                                <Link href={issueUrl(c.key)} className="flex flex-wrap items-center gap-x-2 gap-y-1 px-3 py-2 hover:bg-card-2">
                                    <IssueTypeIcon type={c.type} />
                                    <span className="font-medium">{c.key}</span>
                                    <span className="min-w-0 flex-1 basis-40 truncate">{c.title}</span>
                                    <StatusLozenge status={c.status} category={c.category} color={c.status_color} />
                                </Link>
                            </li>
                        ))}
                    </ul>
                    {issue.children_truncated && <p className="mt-1 text-sm text-muted">Showing the first {children.length}. Search with the parent filter for the rest.</p>}
                </>
            )}
        </section>
    );
}
