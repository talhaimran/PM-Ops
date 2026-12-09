import EmptyState from '@/Components/EmptyState';
import IssueDrawer from '@/Components/IssueDrawer';
import IssueTable from '@/Components/IssueTable';
import Pagination, { Paginated } from '@/Components/Pagination';
import PrimaryButton from '@/Components/PrimaryButton';
import { ProjectHeader } from '@/Components/ProjectNav';
import ReleaseModal, { ReleasePreview } from '@/Components/ReleaseModal';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Issue, Project } from '@/types';
import { Head } from '@inertiajs/react';
import { Inbox } from 'lucide-react';
import { ReactNode, useState } from 'react';
import { Progress, VersionItem } from './Versions';

type Summary = ReleasePreview & {
    categories: { todo: number; in_progress: number; done: number };
    resolved: number;
    points: { total: number; done: number };
};

const tile = (label: string, value: ReactNode) => (
    <div className="rounded-card bg-card p-4 shadow-xs">
        <p className="text-sm text-muted">{label}</p>
        <p className="mt-1 text-display text-text">{value}</p>
    </div>
);

export default function Release({ project, version, summary, issues, can }: { project: Project; version: VersionItem; summary: Summary; issues: Paginated<Issue>; can: { contribute: boolean } }) {
    const [releasing, setReleasing] = useState(false);
    const c = summary.categories;
    const total = c.todo + c.in_progress + c.done;
    const parts = [
        ['To do', c.todo, 'bg-c-sky'],
        ['In progress', c.in_progress, 'bg-c-amber'],
        ['Done', c.done, 'bg-c-good'],
    ] as const;

    return (
        <AuthenticatedLayout
            project={project}
            header={
                <ProjectHeader project={project} title={version.name} crumbs={[{ label: 'Versions', href: route('projects.versions.index', project.key) }]}>
                    <span className="inline-flex h-pill-h items-center rounded-pill bg-card-2 px-2.5 text-xs text-text">{version.status}</span>
                    {can.contribute && version.status === 'unreleased' && <PrimaryButton onClick={() => setReleasing(true)}>Release {version.name}</PrimaryButton>}
                </ProjectHeader>
            }
        >
            <Head title={`${project.key} ${version.name}`} />

            <div className="space-y-4 px-4 pb-10 md:px-8">
                {version.description && <p className="text-md text-text">{version.description}</p>}
                <div className="grid gap-3 sm:grid-cols-3">
                    {tile('Open', summary.open)}
                    {tile('Resolved', summary.resolved)}
                    {tile('Points', `${summary.points.done} of ${summary.points.total}`)}
                </div>
                <div className="rounded-card bg-card p-4 shadow-xs">
                    <Progress done={version.issues.resolved} total={version.issues.total} />
                    <div className="mt-3 flex h-2 overflow-hidden rounded-pill bg-card-2" aria-hidden="true">
                        {parts.map(([label, n, color]) => n > 0 && <div key={label} className={color} style={{ width: `${(n / total) * 100}%` }} />)}
                    </div>
                    <p className="mt-1 text-sm text-muted">{parts.map(([label, n]) => `${label} ${n}`).join(' · ')}</p>
                </div>
                {summary.warnings.length > 0 && (
                    <ul className="flex flex-wrap gap-2" aria-label="Warnings">
                        {summary.warnings.map((w) => (
                            <li key={w.code} className="inline-flex h-pill-h items-center rounded-pill px-2.5 text-xs tint-warn">
                                {w.message}
                            </li>
                        ))}
                    </ul>
                )}
                {issues.data.length === 0 ? (
                    <EmptyState icon={Inbox} title="No issues have this fix version." hint="Add it from an issue or with bulk edit." />
                ) : (
                    <>
                        <IssueTable peek issues={issues.data} />
                        <Pagination page={issues} />
                    </>
                )}
            </div>

            {can.contribute && version.status === 'unreleased' && <ReleaseModal project={project} version={version} preview={summary} open={releasing} onClose={() => setReleasing(false)} />}
            <IssueDrawer />
        </AuthenticatedLayout>
    );
}
