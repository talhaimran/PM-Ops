import BulkEditBar from '@/Components/BulkEditBar';
import ColumnPicker from '@/Components/ColumnPicker';
import ExportCsv from '@/Components/ExportCsv';
import FilterBar from '@/Components/FilterBar';
import EmptyState from '@/Components/EmptyState';
import IssueFormModal from '@/Components/IssueFormModal';
import IssueTable from '@/Components/IssueTable';
import Pagination, { Paginated } from '@/Components/Pagination';
import PrimaryButton from '@/Components/PrimaryButton';
import { ProjectHeader } from '@/Components/ProjectNav';
import SecondaryButton from '@/Components/SecondaryButton';
import { useCreateShortcut } from '@/Components/useCreateShortcut';
import IssueDrawer from '@/Components/IssueDrawer';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Filter, FilterOptions, queryFor, SavedFilterItem } from '@/filters';
import type { FieldChoice } from '@/fieldColumns';
import { Issue, IssueOptions, Project } from '@/types';
import { useLiveReload, useProjectChannel } from '@/useLiveReload';
import { Head, router, usePage } from '@inertiajs/react';
import { Inbox } from 'lucide-react';
import { useCallback, useState } from 'react';

export default function Issues({
    project,
    issues,
    filter,
    sort,
    filter_options,
    columns,
    options,
    can,
    saved_filters,
    save_to,
}: {
    project: Project;
    issues: Paginated<Issue>;
    filter: Filter;
    sort: string | null;
    filter_options: FilterOptions;
    /** 11-R15: the chosen custom field columns, in the URL's order. */
    columns: FieldChoice[];
    options: IssueOptions;
    can: { contribute: boolean };
    saved_filters: SavedFilterItem[];
    save_to: string[];
}) {
    const limit = usePage().props.bulkLimit;
    const [creating, setCreating] = useState(false);
    const openCreate = useCallback(() => setCreating(true), []);
    useCreateShortcut(openCreate, can.contribute);
    // 3-R15: others' changes reload the list and an open peek.
    useLiveReload(useProjectChannel(project.id), ['issues', 'peek']);

    const [selected, setSelected] = useState<string[]>([]);
    // "All N matching" the current filter (4-R16).
    const [all, setAll] = useState(false);
    const unselect = () => (setSelected([]), setAll(false));
    // Changing filters or sort always returns to page 1; a new filter is a new set, so the selection doesn't carry over.
    const keys = columns.map((c) => c.key);
    const visit = (next: Filter, nextSort = sort, nextKeys = keys) => {
        if (next !== filter) unselect();
        router.get(route('projects.issues.index', project.key), queryFor(next, nextSort, nextKeys), { preserveState: true, preserveScroll: true, replace: true });
    };
    const clear = () => visit({});
    const filtered = Object.keys(filter).length > 0;

    return (
        <AuthenticatedLayout
            project={project}
            header={
                <ProjectHeader project={project} title="Issues">
                    {can.contribute && <SecondaryButton onClick={() => router.get(route('projects.import', project.key))}>Import CSV</SecondaryButton>}
                    {can.contribute && <PrimaryButton onClick={openCreate}>Create issue</PrimaryButton>}
                </ProjectHeader>
            }
        >
            <Head title={`${project.key} issues`} />

            <div className="space-y-4 px-4 pb-10 md:px-8">
                <FilterBar
                    filter={filter}
                    options={filter_options}
                    onChange={visit}
                    onClear={clear}
                    count={issues.meta.total}
                    saved={{ items: saved_filters, saveTo: save_to }}
                    actions={
                        <>
                            <ColumnPicker page={`issues:${project.key}`} columns={columns} onChange={(next) => visit(filter, sort, next)} />
                            <ExportCsv filter={filter} sort={sort} project={project.key} columns={keys} />
                        </>
                    }
                />
                {can.contribute && <BulkEditBar selected={selected} all={all} total={issues.meta.total} filter={filter} project={project.key} sprints={project.sprints_enabled !== false} options={filter_options} onClear={unselect} />}
                {issues.data.length === 0 ? (
                    filtered ? (
                        <EmptyState icon={Inbox} title="No issues match these filters." hint="Try removing a filter." action={{ label: 'Clear filters', onClick: clear }} />
                    ) : (
                        <EmptyState icon={Inbox} title="No issues yet." hint={can.contribute ? 'Create your first issue.' : undefined} action={can.contribute ? { label: 'Create issue', onClick: openCreate, shortcut: 'C' } : undefined} />
                    )
                ) : (
                    <>
                        <IssueTable
                            peek
                            issues={issues.data}
                            fields={columns}
                            sort={sort ?? undefined}
                            onSort={(next) => visit(filter, next)}
                            selection={can.contribute ? { keys: selected, max: limit, onChange: (keys) => (setSelected(keys), setAll(false)) } : undefined}
                            matching={can.contribute && issues.meta.total <= limit ? { total: issues.meta.total, all, onChange: setAll } : undefined}
                        />
                        <Pagination page={issues} />
                    </>
                )}
            </div>

            {can.contribute && <IssueFormModal show={creating} onClose={() => setCreating(false)} projectKey={project.key} options={options} />}
            <IssueDrawer />
        </AuthenticatedLayout>
    );
}
