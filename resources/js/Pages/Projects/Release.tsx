import ChartTable from '@/Components/Charts/ChartTable';
import { chartFor, Data } from '@/Components/Charts/ReportChart';
import { summaryOf } from '@/Components/Charts/shared';
import EmptyState from '@/Components/EmptyState';
import InputError from '@/Components/InputError';
import IssueDrawer from '@/Components/IssueDrawer';
import IssueTable from '@/Components/IssueTable';
import { selectClass } from '@/Components/IssueFormModal';
import { proseClass } from '@/Components/IssueView';
import Pagination, { Paginated } from '@/Components/Pagination';
import PrimaryButton from '@/Components/PrimaryButton';
import { ProjectHeader } from '@/Components/ProjectNav';
import ReleaseModal, { ReleasePreview } from '@/Components/ReleaseModal';
import SecondaryButton from '@/Components/SecondaryButton';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { EstimateUnit, Issue, Project } from '@/types';
import { unitLabel } from '@/rollup';
import { Head, Link, useForm } from '@inertiajs/react';
import { BarChart3, Inbox, Sparkles, Table2 } from 'lucide-react';
import { FormEvent, ReactNode, useState } from 'react';
import { Progress, VersionItem } from './Versions';

type Summary = ReleasePreview & {
    categories: { todo: number; in_progress: number; done: number };
    resolved: number;
    points: { total: number; done: number };
    /** 10-R2: in the project's unit. */
    estimate: { unit: EstimateUnit; total: number; done: number };
};

const tile = (label: string, value: ReactNode) => (
    <div className="rounded-card bg-card p-4 shadow-xs">
        <p className="text-sm text-muted">{label}</p>
        <p className="mt-1 text-display text-text">{value}</p>
    </div>
);

type Notes = { html: string | null; published_by: string | null };
type Can = { contribute: boolean; draft_notes: boolean };

const xsrf = () => decodeURIComponent(document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/)?.[1] ?? '');

/** 8-D1, 8-R13: published notes (server-rendered, safe HTML); people who may contribute edit, draft with AI (when on) and publish. */
function ReleaseNotes({ project, version, notes, can }: { project: Project; version: VersionItem; notes: Notes; can: Can }) {
    const [editing, setEditing] = useState(false);
    const [drafting, setDrafting] = useState(false);
    const [draftError, setDraftError] = useState<string | null>(null);
    const form = useForm({ notes: version.release_notes ?? '' });
    // Edit and Cancel both go back to what is published, so an abandoned draft or edit is never reopened (and published) by mistake.
    const startOver = (open: boolean) => {
        form.setData('notes', version.release_notes ?? '');
        form.clearErrors();
        setDraftError(null);
        setEditing(open);
    };

    const draft = async () => {
        setDrafting(true);
        setDraftError(null);
        try {
            const response = await fetch(route('projects.versions.notes.draft', [project.key, version.id]), {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
            });
            const body = await response.json().catch(() => ({}));
            if (response.ok) {
                form.setData('notes', body.notes ?? '');
                setEditing(true);
            } else setDraftError(response.status === 429 ? 'Too many drafts. Wait a minute and try again.' : (body.errors?.notes?.[0] ?? body.message ?? 'The draft didn’t come back. Try again.'));
        } catch {
            setDraftError('The draft didn’t come back. Try again.');
        } finally {
            setDrafting(false);
        }
    };
    const publish = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('projects.versions.notes.publish', [project.key, version.id]), { preserveScroll: true, onSuccess: () => setEditing(false) });
    };
    const published = version.release_notes_published_at && `Published ${new Date(version.release_notes_published_at).toLocaleDateString()}${notes.published_by ? ` by ${notes.published_by}` : ''}`;

    return (
        <section className="rounded-card bg-card p-4 shadow-xs" aria-labelledby="release-notes">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 id="release-notes" className="text-lg text-text">
                        Release notes
                    </h2>
                    {published && <p className="text-sm text-muted">{published}</p>}
                </div>
                {can.contribute && !editing && (
                    <div className="flex flex-wrap gap-2">
                        {can.draft_notes && (
                            <SecondaryButton onClick={draft} disabled={drafting}>
                                <Sparkles className="h-4 w-4" aria-hidden="true" />
                                {drafting ? 'Drafting…' : 'Draft with AI'}
                            </SecondaryButton>
                        )}
                        <SecondaryButton onClick={() => startOver(true)}>{notes.html ? 'Edit' : 'Write notes'}</SecondaryButton>
                    </div>
                )}
            </div>
            <InputError message={draftError ?? undefined} className="mt-2" />
            {editing ? (
                <form onSubmit={publish} className="mt-3 space-y-2">
                    <textarea
                        aria-label="Release notes (Markdown)"
                        rows={12}
                        maxLength={20000}
                        className={`${selectClass} h-auto w-full py-2 font-mono`}
                        value={form.data.notes}
                        onChange={(e) => form.setData('notes', e.target.value)}
                    />
                    <InputError message={form.errors.notes} />
                    <div className="flex justify-end gap-2">
                        <SecondaryButton onClick={() => startOver(false)}>Cancel</SecondaryButton>
                        <PrimaryButton disabled={form.processing || !form.data.notes.trim()}>Publish</PrimaryButton>
                    </div>
                </form>
            ) : notes.html ? (
                // notes.html is rendered server-side (RenderedText) with html_input=strip and no unsafe links.
                <div className={`mt-3 ${proseClass}`} dangerouslySetInnerHTML={{ __html: notes.html }} />
            ) : (
                <p className="mt-2 text-sm text-muted">No release notes yet.</p>
            )}
        </section>
    );
}

/** 10-R6: the version's burnup (the Reports page's numbers), with its table alternative. */
function Burnup({ project, version, data }: { project: Project; version: VersionItem; data: Data }) {
    const [table, setTable] = useState(false);
    const unit = data.measure === 'count' ? 'issues' : data.unit;
    return (
        <section className="rounded-card bg-card p-4 shadow-xs" aria-labelledby="release-burnup">
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <h2 id="release-burnup" className="text-lg text-text">
                    Burnup <span className="text-sm text-muted">{unit}</span>
                </h2>
                <div className="flex flex-wrap gap-2">
                    <SecondaryButton onClick={() => setTable(!table)} aria-pressed={table} className="!h-control-h-sm">
                        {table ? <BarChart3 className="h-4 w-4" aria-hidden="true" /> : <Table2 className="h-4 w-4" aria-hidden="true" />}
                        {table ? 'Chart' : 'Table'}
                    </SecondaryButton>
                    <Link href={route('projects.reports.show', { project: project.key, report: 'burnup', version: version.name })} className="inline-flex h-control-h-sm items-center rounded-ctl border border-line-2 bg-card px-4 text-md text-text hover:bg-card-2">
                        Full report
                    </Link>
                </div>
            </div>
            {table ? <ChartTable rows={data.rows} columns={[['at', 'At'], ['scope', 'Scope'], ['completed', 'Completed']]} /> : chartFor(data, (series) => summaryOf('Burnup', unit, series))}
            <ul className="mt-3 space-y-1 text-sm text-muted">
                {data.meta.history_limited && <li>Older history is hidden on the Free plan.</li>}
                {data.meta.approximate_before && <li>Scope before {new Date(data.meta.approximate_before).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' })} is approximate.</li>}
            </ul>
        </section>
    );
}

export default function Release({ project, version, summary, burnup, issues, notes, can }: { project: Project; version: VersionItem; summary: Summary; burnup: Data; issues: Paginated<Issue>; notes: Notes; can: Can }) {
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
                    {tile('Estimate', `${summary.estimate.done} of ${unitLabel(summary.estimate.total, summary.estimate.unit)}`)}
                </div>
                <div className="rounded-card bg-card p-4 shadow-xs">
                    <Progress done={version.issues.done} total={version.issues.total} />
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
                <Burnup project={project} version={version} data={burnup} />
                <ReleaseNotes project={project} version={version} notes={notes} can={can} />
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
