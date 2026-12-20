import AskAgent from '@/Components/AskAgent';
import BulkEditBar from '@/Components/BulkEditBar';
import EmptyState from '@/Components/EmptyState';
import ColumnPicker from '@/Components/ColumnPicker';
import ExportCsv from '@/Components/ExportCsv';
import FilterBar from '@/Components/FilterBar';
import IssueTable from '@/Components/IssueTable';
import Pagination, { Paginated } from '@/Components/Pagination';
import IssueDrawer from '@/Components/IssueDrawer';
import SecondaryButton from '@/Components/SecondaryButton';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Filter, FilterOptions, queryFor, SavedFilterItem } from '@/filters';
import type { FieldChoice } from '@/fieldColumns';
import { AskAgentData, Issue } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import { Bot, Inbox } from 'lucide-react';
import { useState } from 'react';

// B-R10: one run per issue, at most this many at once (the server checks too).
const MAX_ASK = 25;

export default function Search({
    issues,
    filter,
    sort,
    filter_options,
    columns,
    ask,
    saved_filters,
    save_to,
    can,
}: {
    issues: Paginated<Issue>;
    filter: Filter;
    sort: string | null;
    filter_options: FilterOptions;
    /** 11-R15: the chosen custom field columns, in the URL's order. */
    columns: FieldChoice[];
    ask: AskAgentData | null;
    saved_filters: SavedFilterItem[];
    save_to: string[];
    can: { bulk: boolean };
}) {
    const limit = usePage().props.bulkLimit;
    const q = filter.q as string | undefined;
    // Spec 7.12: plain-English search is hidden without an AI provider.
    const ai = usePage().props.ai.enabled;
    const [selected, setSelected] = useState<string[]>([]);
    // "All N matching" the current filter (4-R16).
    const [all, setAll] = useState(false);
    const [asking, setAsking] = useState(false);
    const clear = () => (setSelected([]), setAll(false), setAsking(false));
    // A new filter is a new set: the selection doesn't carry over.
    const keys = columns.map((c) => c.key);
    const visit = (next: Filter, nextSort = sort, nextKeys = keys) => {
        if (next !== filter) clear();
        router.get(route('search'), queryFor(next, nextSort, nextKeys), { preserveState: true, replace: true });
    };
    // Said once after starting, so the person knows where the runs went.
    const [started, setStarted] = useState<string | null>(null);

    return (
        <AuthenticatedLayout
            header={
                <h1 className="break-words text-display text-text">{q ? <>Search results for “{q}”</> : 'All issues'}</h1>
            }
        >
            <Head title={q ? `Search: ${q}` : 'Search'} />

            <div className="space-y-4 px-4 pb-10 md:px-8">
                <FilterBar filter={filter} options={filter_options} onChange={visit} onClear={() => visit({})} count={issues.meta.total} saved={{ items: saved_filters, saveTo: save_to }} ai={ai} actions={
                        <>
                            <ColumnPicker page="search" columns={columns} onChange={(next) => visit(filter, sort, next)} />
                            <ExportCsv filter={filter} sort={sort} columns={keys} />
                        </>
                    } />
                {started && selected.length === 0 && (
                    <p role="status" className="text-sm text-muted">
                        {started}
                    </p>
                )}
                {can.bulk && <BulkEditBar selected={selected} all={all} total={issues.meta.total} filter={filter} options={filter_options} onClear={clear}>
                    {/* "Ask agent" still needs a provider and Mode C (B-R10); selecting doesn't. */}
                    {ask && !asking && (
                        <>
                            <SecondaryButton onClick={() => setAsking(true)} disabled={all || selected.length > MAX_ASK} aria-describedby="ask-limit" className="!h-control-h-sm">
                                <Bot className="mr-1.5 h-4 w-4" aria-hidden="true" />
                                Ask agent
                            </SecondaryButton>
                            {(all || selected.length > MAX_ASK) && (
                                <span id="ask-limit" className="text-sm text-muted">
                                    Ask agent works on up to {MAX_ASK} issues
                                </span>
                            )}
                        </>
                    )}
                </BulkEditBar>}
                {ask && asking && selected.length > 0 && (
                    <div role="region" aria-label="Ask an agent about the selection">
                        <AskAgent
                            issues={selected}
                            ask={ask}
                            onClose={(ok) => {
                                setAsking(false);
                                if (!ok) return;
                                setStarted(`Started ${selected.length} ${selected.length === 1 ? 'run' : 'runs'}. Open an issue to see its run in the AI box.`);
                                setSelected([]);
                            }}
                        />
                    </div>
                )}
                {issues.data.length === 0 ? (
                    <EmptyState icon={Inbox} title="No issues match these filters." hint="Try removing a filter." action={{ label: 'Clear filters', onClick: () => visit({}) }} />
                ) : (
                    <>
                        <IssueTable
                            peek
                            issues={issues.data}
                            fields={columns}
                            sort={sort ?? undefined}
                            onSort={(next) => visit(filter, next)}
                            selection={can.bulk ? { keys: selected, max: limit, onChange: (keys) => (setSelected(keys), setAll(false)) } : undefined}
                            matching={can.bulk && issues.meta.total <= limit ? { total: issues.meta.total, all, onChange: setAll } : undefined}
                        />
                        <Pagination page={issues} />
                    </>
                )}
            </div>
            <IssueDrawer />
        </AuthenticatedLayout>
    );
}
