import ExportCsv from '@/Components/ExportCsv';
import FilterBar from '@/Components/FilterBar';
import EmptyState from '@/Components/EmptyState';
import IssueFormModal from '@/Components/IssueFormModal';
import IssueTable from '@/Components/IssueTable';
import Pagination, { Paginated } from '@/Components/Pagination';
import PrimaryButton from '@/Components/PrimaryButton';
import { ProjectHeader } from '@/Components/ProjectNav';
import { useCreateShortcut } from '@/Components/useCreateShortcut';
import IssueDrawer from '@/Components/IssueDrawer';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Filter, FilterOptions, queryFor, SavedFilterItem } from '@/filters';
import { Issue, IssueOptions, Project } from '@/types';
import { useLiveReload, useProjectChannel } from '@/useLiveReload';
import { Head, router } from '@inertiajs/react';
import { Inbox } from 'lucide-react';
import { useCallback, useState } from 'react';

export default function Issues({
    project,
    issues,
    filter,
    sort,
    filter_options,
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
    options: IssueOptions;
    can: { contribute: boolean };
    saved_filters: SavedFilterItem[];
    save_to: string[];
}) {
    const [creating, setCreating] = useState(false);
    const openCreate = useCallback(() => setCreating(true), []);
    useCreateShortcut(openCreate, can.contribute);
    // 3-R15: others' changes reload the list and an open peek.
    useLiveReload(useProjectChannel(project.id), ['issues', 'peek']);

    // Changing filters or sort always returns to page 1.
    const visit = (next: Filter, nextSort = sort) =>
        router.get(route('projects.issues.index', project.key), queryFor(next, nextSort), { preserveState: true, preserveScroll: true, replace: true });
    const clear = () => visit({});
    const filtered = Object.keys(filter).length > 0;

    return (
        <AuthenticatedLayout
            project={project}
            header={
                <ProjectHeader project={project} title="Issues">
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
                    actions={<ExportCsv filter={filter} sort={sort} project={project.key} />}
                />
                {issues.data.length === 0 ? (
                    filtered ? (
                        <EmptyState icon={Inbox} title="No issues match these filters." hint="Try removing a filter." action={{ label: 'Clear filters', onClick: clear }} />
                    ) : (
                        <EmptyState icon={Inbox} title="No issues yet." hint={can.contribute ? 'Create your first issue.' : undefined} action={can.contribute ? { label: 'Create issue', onClick: openCreate, shortcut: 'C' } : undefined} />
                    )
                ) : (
                    <>
                        <IssueTable peek issues={issues.data} sort={sort ?? undefined} onSort={(next) => visit(filter, next)} />
                        <Pagination page={issues} />
                    </>
                )}
            </div>

            {can.contribute && <IssueFormModal show={creating} onClose={() => setCreating(false)} projectKey={project.key} options={options} />}
            <IssueDrawer />
        </AuthenticatedLayout>
    );
}
