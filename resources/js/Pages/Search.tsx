import AskAgent from '@/Components/AskAgent';
import IssueTable from '@/Components/IssueTable';
import Pagination, { Paginated } from '@/Components/Pagination';
import IssueDrawer from '@/Components/IssueDrawer';
import SecondaryButton from '@/Components/SecondaryButton';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { AskAgentData, Issue } from '@/types';
import { Head, router } from '@inertiajs/react';
import { Bot } from 'lucide-react';
import { useState } from 'react';

// B-R10: one run per issue, at most this many at once (the server checks too).
const MAX_SELECTED = 25;

export default function Search({ issues, filters, ask }: { issues: Paginated<Issue>; filters: { q?: string; sort?: string }; ask: AskAgentData | null }) {
    const [selected, setSelected] = useState<string[]>([]);
    const [asking, setAsking] = useState(false);

    return (
        <AuthenticatedLayout
            header={
                <h1 className="break-words text-display text-text">{filters.q ? <>Search results for “{filters.q}”</> : 'All issues'}</h1>
            }
        >
            <Head title={filters.q ? `Search: ${filters.q}` : 'Search'} />

            <div className="space-y-4 px-4 pb-10 md:px-8">
                {ask && selected.length > 0 && (
                    <div className="space-y-2" role="region" aria-label="Ask an agent about the selection">
                        <div className="flex flex-wrap items-center gap-3 text-sm text-muted">
                            <span>
                                {selected.length} selected{selected.length >= MAX_SELECTED ? ` (the most at once)` : ''}
                            </span>
                            {!asking && (
                                <SecondaryButton onClick={() => setAsking(true)}>
                                    <Bot className="mr-1.5 h-4 w-4" aria-hidden="true" />
                                    Ask agent
                                </SecondaryButton>
                            )}
                            <button type="button" className="text-primary hover:underline" onClick={() => (setSelected([]), setAsking(false))}>
                                Clear selection
                            </button>
                        </div>
                        {asking && (
                            <AskAgent
                                issues={selected}
                                ask={ask}
                                onClose={() => {
                                    setAsking(false);
                                    setSelected([]);
                                }}
                            />
                        )}
                    </div>
                )}
                <IssueTable
                    peek
                    issues={issues.data}
                    sort={filters.sort}
                    onSort={(sort) => router.get(route('search'), { ...filters, sort }, { preserveState: true, replace: true })}
                    selection={ask ? { keys: selected, max: MAX_SELECTED, onChange: setSelected } : undefined}
                />
                <Pagination page={issues} />
            </div>
            <IssueDrawer />
        </AuthenticatedLayout>
    );
}
