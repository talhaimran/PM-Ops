import DashboardGrid from '@/Components/Dashboard/DashboardGrid';
import { WidgetData } from '@/Components/Dashboard/WidgetBody';
import WidgetPicker from '@/Components/Dashboard/WidgetPicker';
import EmptyState from '@/Components/EmptyState';
import InputError from '@/Components/InputError';
import { selectClass } from '@/Components/IssueFormModal';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import WarningConfirm from '@/Components/WarningConfirm';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { PageProps } from '@/types';
import { useLiveReload } from '@/useLiveReload';
import { DialogTitle } from '@headlessui/react';
import { Head, router, usePage } from '@inertiajs/react';
import { Copy, LayoutDashboard, Pencil, Plus, Trash2 } from 'lucide-react';
import { FormEvent, useRef, useState } from 'react';

interface Props {
    dashboard: { id: number | null; name: string; visibility: 'private' | 'project'; project: string | null; owner: string | null; mine: boolean; can_edit: boolean };
    dashboards: { id: number; name: string; project: string | null; mine: boolean }[];
    widgets: WidgetData[];
    types: string[];
    max_widgets: number;
    projects: { key: string; name: string }[];
    saved_filters: { id: number; name: string }[];
}

const button = 'inline-flex h-control-h-sm items-center justify-center gap-1.5 rounded-ctl border border-line-2 bg-card px-3 text-sm text-text transition-colors duration-instant hover:bg-card-2 disabled:cursor-not-allowed disabled:opacity-50';

/** New dashboard, or a dashboard's name and sharing (10-R13). Re-sharing needs only Admin of the project it is in. */
function DashboardDialog({ show, editing, projects, onClose }: { show: boolean; editing: Props['dashboard'] | null; projects: Props['projects']; onClose: () => void }) {
    const [name, setName] = useState(editing?.name ?? '');
    const [share, setShare] = useState(editing?.visibility === 'project');
    const [project, setProject] = useState(editing?.project ?? projects[0]?.key ?? '');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const submit = (e: FormEvent) => {
        e.preventDefault();
        const data = { name, visibility: share ? 'project' : 'private', project: share ? project : null };
        router[editing ? 'patch' : 'post'](editing ? route('dashboards.update', editing.id ?? 0) : route('dashboards.store'), data, {
            preserveScroll: true,
            onStart: () => (setBusy(true), setErrors({})),
            onFinish: () => setBusy(false),
            onSuccess: onClose,
            // The plan-limit dialog takes over from here.
            onError: (errs) => (errs.plan_limit ? onClose() : setErrors(errs)),
        });
    };

    return (
        <Modal show={show} onClose={onClose} maxWidth="md">
            <form onSubmit={submit} className="space-y-4 p-6">
                <DialogTitle className="text-heading-xl text-text">{editing ? 'Edit dashboard' : 'New dashboard'}</DialogTitle>
                <div>
                    <label htmlFor="dashboard-name" className="block text-xs text-muted">Name</label>
                    <TextInput id="dashboard-name" className="mt-1 w-full" value={name} maxLength={60} isFocused required onChange={(e) => setName(e.target.value)} />
                    <InputError className="mt-1" message={errors.name} />
                </div>
                {projects.length > 0 && (
                    <fieldset className="space-y-2">
                        <legend className="text-xs text-muted">Who can see it</legend>
                        <label className="flex items-center gap-2 text-md text-text">
                            <input type="radio" name="visibility" className="h-4 w-4 border-line-2 bg-card text-primary focus:ring-0 focus:ring-offset-0" checked={!share} onChange={() => setShare(false)} />
                            Only me
                        </label>
                        <label className="flex flex-wrap items-center gap-2 text-md text-text">
                            <input type="radio" name="visibility" className="h-4 w-4 border-line-2 bg-card text-primary focus:ring-0 focus:ring-offset-0" checked={share} onChange={() => setShare(true)} />
                            Everyone in
                            <select aria-label="Project to share with" className={`${selectClass} w-32`} value={project} disabled={!share} onChange={(e) => setProject(e.target.value)}>
                                {projects.map((p) => (
                                    <option key={p.key} value={p.key}>{p.key}</option>
                                ))}
                            </select>
                        </label>
                        <p className="text-sm text-muted">Members and Admins of a project can share a dashboard with it. Its owner and the project's Admins can change it, and an Admin can also share it into another project.</p>
                        <InputError className="mt-1" message={errors.project} />
                    </fieldset>
                )}
                <div className="flex justify-end gap-2">
                    <SecondaryButton onClick={onClose}>Cancel</SecondaryButton>
                    <PrimaryButton disabled={busy || name.trim() === ''}>Save</PrimaryButton>
                </div>
            </form>
        </Modal>
    );
}

export default function Show({ dashboard, dashboards, widgets, types, max_widgets, projects, saved_filters }: Props) {
    const { workspace, auth } = usePage<PageProps>().props;
    const [adding, setAdding] = useState(false);
    const [dialog, setDialog] = useState<'new' | 'edit' | null>(null);
    const [deleting, setDeleting] = useState(false);
    const dragging = useRef(false);
    // 10-R14: events from every project a widget reads, one reload of the widgets only (no server cache).
    const channels = [...new Set(widgets.map((w) => (w.settings as { project_id?: number } | null)?.project_id).filter((id): id is number => !!id))].map((id) => `workspace.${workspace?.id}.project.${id}`);
    // Personal and saved-filter widgets have no project to announce them: the user channel (mentions) covers part, the poll the rest.
    const personal = widgets.some((w) => !w.unavailable && !(w.settings as { project_id?: number } | null)?.project_id);
    useLiveReload(workspace ? [...channels, `user.${auth.user.id}`] : null, ['widgets'], { paused: () => dragging.current, alwaysPoll: personal });

    return (
        <AuthenticatedLayout
            header={
                <div className="flex flex-wrap items-center gap-3">
                    <h1 className="text-display text-text">{dashboard.name}</h1>
                    <select aria-label="Dashboard" className={`${selectClass} !h-control-h w-auto max-w-56`} value={dashboard.id ?? ''} onChange={(e) => router.get(route('dashboards.show', e.target.value))}>
                        {!dashboards.some((d) => d.id === dashboard.id) && <option value={dashboard.id ?? ''}>{dashboard.name}</option>}
                        {dashboards.map((d) => (
                            <option key={d.id} value={d.id}>
                                {d.name}{d.project ? ` · ${d.project}` : ''}
                            </option>
                        ))}
                    </select>
                </div>
            }
        >
            <Head title={dashboard.name} />

            <div className="space-y-4 px-4 pb-10 md:px-8">
                <div className="flex flex-wrap items-center gap-2">
                    {dashboard.id === null && <p className="me-auto text-sm text-muted">This is the default layout. It is saved when you can make changes.</p>}
                    {dashboard.id !== null && !dashboard.can_edit && <p className="me-auto text-sm text-muted">Shared by {dashboard.owner} in {dashboard.project}. You can copy it to make your own.</p>}
                    {dashboard.can_edit && (
                        <>
                            <PrimaryButton type="button" onClick={() => setAdding(true)} disabled={widgets.length >= max_widgets} className="!h-control-h-sm">
                                <Plus className="h-4 w-4" aria-hidden="true" />
                                Add widget
                            </PrimaryButton>
                            <button type="button" className={button} onClick={() => setDialog('edit')}>
                                <Pencil className="h-4 w-4" aria-hidden="true" />
                                Edit
                            </button>
                        </>
                    )}
                    {dashboard.id !== null && (
                        <button type="button" className={button} onClick={() => router.post(route('dashboards.copy', dashboard.id ?? 0), {}, { preserveScroll: true })}>
                            <Copy className="h-4 w-4" aria-hidden="true" />
                            Copy
                        </button>
                    )}
                    <button type="button" className={button} onClick={() => setDialog('new')}>
                        <LayoutDashboard className="h-4 w-4" aria-hidden="true" />
                        New dashboard
                    </button>
                    {dashboard.can_edit && (
                        <button type="button" className={`${button} text-t-bad`} onClick={() => setDeleting(true)}>
                            <Trash2 className="h-4 w-4" aria-hidden="true" />
                            Delete
                        </button>
                    )}
                </div>

                {widgets.length === 0 ? (
                    <EmptyState
                        icon={LayoutDashboard}
                        title="No widgets yet."
                        hint={dashboard.can_edit ? 'Add a widget to start.' : 'The owner hasn’t added any.'}
                        action={dashboard.can_edit ? { label: 'Add widget', onClick: () => setAdding(true) } : undefined}
                    />
                ) : (
                    <DashboardGrid dashboardId={dashboard.id ?? 0} widgets={widgets} edit={dashboard.can_edit} onDragging={(on) => (dragging.current = on)} />
                )}
            </div>

            {adding && <WidgetPicker open dashboardId={dashboard.id ?? 0} types={types} projects={projects} savedFilters={saved_filters} onClose={() => setAdding(false)} />}
            {dialog && <DashboardDialog show editing={dialog === 'edit' ? dashboard : null} projects={projects} onClose={() => setDialog(null)} />}
            <WarningConfirm
                open={deleting}
                title={`Delete ${dashboard.name}?`}
                warnings={[{ text: 'Its widgets go with it.', reason: dashboard.project ? `Everyone in ${dashboard.project} loses it.` : undefined }]}
                confirmLabel="Delete dashboard"
                onConfirm={() => router.delete(route('dashboards.destroy', dashboard.id ?? 0), { onFinish: () => setDeleting(false) })}
                onCancel={() => setDeleting(false)}
            />
        </AuthenticatedLayout>
    );
}
