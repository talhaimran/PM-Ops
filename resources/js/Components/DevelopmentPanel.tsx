import EmptyState from '@/Components/EmptyState';
import { DevLinkItem, DevLinks } from '@/types';
import { Link } from '@inertiajs/react';
import { CircleCheck, CircleX, Clock, GitBranch, GitCommitHorizontal, GitPullRequest } from 'lucide-react';
import { ReactNode, useState } from 'react';

const states = { open: ['Open', 'tint-cobalt'], draft: ['Draft', 'bg-card-2 text-muted'], merged: ['Merged', 'tint-good'], closed: ['Closed', 'tint-bad'] } as const;
const checks = {
    passing: { Icon: CircleCheck, label: 'Checks passing', className: 'text-t-good' },
    failing: { Icon: CircleX, label: 'Checks failing', className: 'text-t-bad' },
    pending: { Icon: Clock, label: 'Checks running', className: 'text-muted' },
} as const;

function Row({ item, children }: { item: DevLinkItem; children?: ReactNode }) {
    return (
        <li className="flex flex-wrap items-center gap-x-2 gap-y-1 py-1.5 text-md">
            {children}
            <a href={item.url} target="_blank" rel="noopener noreferrer" className="min-w-0 break-words text-primary hover:underline">
                {item.title}
            </a>
            <span className="text-sm text-muted">{item.repo}</span>
        </li>
    );
}

/**
 * Spec 7.14 (7-R19): the issue page's Development panel: branches, pull requests (state pill, checks with a text label) and
 * commits (latest 5, "Show all N" expands in place), each row a link out. Titles are plain text. Built from Card, Pill and
 * EmptyState: the design system has no Development panel.
 */
export default function DevelopmentPanel({ issueKey, links, canConnect }: { issueKey: string; links: DevLinks; canConnect: boolean }) {
    const [all, setAll] = useState(false);
    const { branches, pull_requests: prs, commits, commits_total: total } = links;
    const empty = !branches.length && !prs.length && !total;
    const shown = all ? commits : commits.slice(0, 5);

    return (
        <section aria-label="Development">
            <h2 className="mb-2 font-semibold">Development</h2>
            {empty ? (
                <>
                    <EmptyState icon={GitBranch} title={`No development yet. Put ${issueKey} in a branch name, commit message or PR title.`} />
                    {canConnect && !links.connected && (
                        <p className="mt-2 text-sm text-muted">
                            <Link href={route('projects.github.index', issueKey.split('-')[0])} className="text-primary hover:underline">
                                Connect a GitHub repository
                            </Link>{' '}
                            to link them automatically.
                        </p>
                    )}
                </>
            ) : (
                <div className="space-y-4 rounded-card bg-card p-4 shadow">
                    {branches.length > 0 && (
                        <div>
                            <h3 className="text-sm text-muted">Branches</h3>
                            <ul>
                                {branches.map((b) => (
                                    <Row key={b.url} item={b}>
                                        <GitBranch className="h-4 w-4 shrink-0 text-muted" aria-hidden="true" />
                                    </Row>
                                ))}
                            </ul>
                        </div>
                    )}
                    {prs.length > 0 && (
                        <div>
                            <h3 className="text-sm text-muted">Pull requests</h3>
                            <ul>
                                {prs.map((p) => {
                                    const [label, tint] = states[p.state ?? 'open'];
                                    const check = p.check_status ? checks[p.check_status] : null;
                                    return (
                                        <Row key={p.url} item={p}>
                                            <GitPullRequest className="h-4 w-4 shrink-0 text-muted" aria-hidden="true" />
                                            <span className={`rounded-pill px-2.5 text-xs ${tint}`}>{label}</span>
                                            {check && (
                                                <span className={`flex items-center gap-1 text-sm ${check.className}`}>
                                                    <check.Icon className="h-3.5 w-3.5" aria-hidden="true" />
                                                    {check.label}
                                                </span>
                                            )}
                                        </Row>
                                    );
                                })}
                            </ul>
                        </div>
                    )}
                    {total > 0 && (
                        <div>
                            <h3 className="text-sm text-muted">Commits ({total})</h3>
                            <ul>
                                {shown.map((c) => (
                                    <Row key={c.url} item={c}>
                                        <GitCommitHorizontal className="h-4 w-4 shrink-0 text-muted" aria-hidden="true" />
                                    </Row>
                                ))}
                            </ul>
                            {!all && total > 5 && (
                                <button type="button" onClick={() => setAll(true)} className="text-sm text-primary hover:underline">
                                    Show all {total}
                                </button>
                            )}
                            {all && total > commits.length && <p className="text-sm text-muted">Showing the latest {commits.length}.</p>}
                        </div>
                    )}
                </div>
            )}
        </section>
    );
}
