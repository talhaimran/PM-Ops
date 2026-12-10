import EmptyState from '@/Components/EmptyState';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import { selectClass } from '@/Components/IssueFormModal';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import { ProjectHeader } from '@/Components/ProjectNav';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Project } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { Tag } from 'lucide-react';
import { FormEvent, useState } from 'react';

export interface VersionItem {
    id: number;
    name: string;
    description: string | null;
    status: 'unreleased' | 'released' | 'archived';
    start_date: string | null;
    release_date: string | null;
    released_at: string | null;
    release_notes: string | null;
    release_notes_published_at: string | null;
    issues: { total: number; open: number; resolved: number; done: number };
}

/** "7 of 12 done" with a bar: the share of its issues resolved as Done. Text carries the numbers; the bar is the glance. */
export function Progress({ done, total }: { done: number; total: number }) {
    return (
        <div className="min-w-32">
            <div role="progressbar" aria-valuemin={0} aria-valuemax={total} aria-valuenow={done} aria-label="Done" className="h-2 overflow-hidden rounded-pill bg-card-2">
                <div className="h-full rounded-pill bg-c-good" style={{ width: total ? `${(done / total) * 100}%` : '0%' }} />
            </div>
            <p className="mt-1 text-sm text-muted">{total ? `${done} of ${total} done` : 'No issues'}</p>
        </div>
    );
}

const dates = (v: VersionItem) => [v.start_date && `Starts ${v.start_date}`, v.release_date && `${v.status === 'released' ? 'Released' : 'Due'} ${v.release_date}`].filter(Boolean).join(' · ');

export default function Versions({ project, versions, can }: { project: Project; versions: VersionItem[]; can: { contribute: boolean } }) {
    const [editing, setEditing] = useState<VersionItem | 'new' | null>(null);
    const groups = [
        ['Unreleased', versions.filter((v) => v.status === 'unreleased')],
        ['Released', versions.filter((v) => v.status === 'released')],
    ] as const;
    const archived = versions.filter((v) => v.status === 'archived');
    // Archive and restore are a status edit, as in the API; a restore goes back to what it was.
    const setStatus = (v: VersionItem, status: string) => router.patch(route('projects.versions.update', [project.key, v.id]), { status }, { preserveScroll: true });

    const row = (v: VersionItem) => (
        <li key={v.id} className="flex flex-wrap items-center gap-x-6 gap-y-2 rounded-card bg-card px-4 py-3 shadow-xs">
            <div className="min-w-40 flex-1">
                <Link href={route('projects.versions.show', [project.key, v.id])} className="text-md text-text hover:text-primary hover:underline">
                    {v.name}
                </Link>
                {dates(v) && <p className="text-sm text-muted">{dates(v)}</p>}
            </div>
            <Progress done={v.issues.done} total={v.issues.total} />
            {can.contribute && (
                <div className="flex gap-2">
                    {v.status !== 'archived' && <SecondaryButton onClick={() => setEditing(v)}>Edit</SecondaryButton>}
                    <SecondaryButton onClick={() => setStatus(v, v.status === 'archived' ? (v.released_at ? 'released' : 'unreleased') : 'archived')}>{v.status === 'archived' ? 'Restore' : 'Archive'}</SecondaryButton>
                </div>
            )}
        </li>
    );

    return (
        <AuthenticatedLayout
            project={project}
            header={
                <ProjectHeader project={project} title="Versions">
                    {can.contribute && <PrimaryButton onClick={() => setEditing('new')}>Create version</PrimaryButton>}
                </ProjectHeader>
            }
        >
            <Head title={`${project.key} versions`} />

            <div className="space-y-6 px-4 pb-10 md:px-8">
                {versions.length === 0 ? (
                    <EmptyState icon={Tag} title="No versions yet." hint="Create one to plan a release." action={can.contribute ? { label: 'Create version', onClick: () => setEditing('new') } : undefined} />
                ) : (
                    <>
                        {groups.map(([title, items]) => (
                            <section key={title} aria-label={title} className="space-y-2">
                                <h2 className="text-heading-lg text-text">{title}</h2>
                                {items.length ? <ul className="space-y-2">{items.map(row)}</ul> : <p className="text-muted">None.</p>}
                            </section>
                        ))}
                        {archived.length > 0 && (
                            <details>
                                <summary className="cursor-pointer text-heading-lg text-text">Archived ({archived.length})</summary>
                                <ul className="mt-2 space-y-2">{archived.map(row)}</ul>
                            </details>
                        )}
                    </>
                )}
            </div>

            <VersionForm project={project.key} version={editing} onClose={() => setEditing(null)} />
        </AuthenticatedLayout>
    );
}

function VersionForm({ project, version, onClose }: { project: string; version: VersionItem | 'new' | null; onClose: () => void }) {
    const current = version && version !== 'new' ? version : null;
    // Keyed by the version, so the fields start from the one being edited.
    return (
        <Modal show={version !== null} onClose={onClose} maxWidth="md">
            {version !== null && <Fields key={current?.id ?? 'new'} project={project} version={current} onClose={onClose} />}
        </Modal>
    );
}

function Fields({ project, version, onClose }: { project: string; version: VersionItem | null; onClose: () => void }) {
    const form = useForm({ name: version?.name ?? '', description: version?.description ?? '', start_date: version?.start_date ?? '', release_date: version?.release_date ?? '' });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({ ...d, description: d.description || null, start_date: d.start_date || null, release_date: d.release_date || null }));
        const options = { preserveScroll: true, onSuccess: () => (form.reset(), onClose()) };
        if (version) form.patch(route('projects.versions.update', [project, version.id]), options);
        else form.post(route('projects.versions.store', project), options);
    };

    return (
        <form onSubmit={submit} className="space-y-4 p-6">
            <h2 className="text-heading-2xl text-text">{version ? `Edit ${version.name}` : 'Create version'}</h2>
            <div>
                <InputLabel htmlFor="version-name" value="Name" />
                <TextInput id="version-name" className="mt-1 block w-full" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} maxLength={60} required autoFocus />
                <InputError className="mt-1" message={form.errors.name} />
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
                <div>
                    <InputLabel htmlFor="version-start" value="Start date" />
                    <TextInput id="version-start" type="date" className="mt-1 block w-full" value={form.data.start_date} onChange={(e) => form.setData('start_date', e.target.value)} />
                    <InputError className="mt-1" message={form.errors.start_date} />
                </div>
                <div>
                    <InputLabel htmlFor="version-release" value="Release date" />
                    <TextInput id="version-release" type="date" className="mt-1 block w-full" value={form.data.release_date} onChange={(e) => form.setData('release_date', e.target.value)} />
                    <InputError className="mt-1" message={form.errors.release_date} />
                </div>
            </div>
            <div>
                <InputLabel htmlFor="version-description" value="Description" />
                <textarea id="version-description" rows={3} className={`${selectClass} mt-1 h-auto w-full py-2`} value={form.data.description} onChange={(e) => form.setData('description', e.target.value)} />
                <InputError className="mt-1" message={form.errors.description} />
            </div>
            <div className="flex justify-end gap-2">
                <SecondaryButton onClick={onClose}>Cancel</SecondaryButton>
                <PrimaryButton disabled={form.processing}>{version ? 'Save' : 'Create version'}</PrimaryButton>
            </div>
        </form>
    );
}
