import EmptyState from '@/Components/EmptyState';
import InputError from '@/Components/InputError';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import WarningConfirm from '@/Components/WarningConfirm';
import WorkspaceSettingsHeader from '@/Components/WorkspaceSettingsHeader';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { ProjectRole } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { Pencil, Trash2, Users, X } from 'lucide-react';
import { FormEvent, useState } from 'react';

interface Group {
    id: number;
    name: string;
    handle: string;
    members: { id: number; name: string; email: string; deactivated: boolean }[];
    projects: { key: string; role: ProjectRole }[];
}

const iconButton = 'flex h-control-h-sm w-control-h-sm shrink-0 items-center justify-center rounded-ctl text-muted hover:bg-card-2 hover:text-text';
const visit = { preserveScroll: true, preserveState: true } as const;

/** Spec 7.15 (5-R9): user groups. A group added to a project gives its people that role there. */
export default function Groups({ groups }: { groups: Group[] }) {
    const { errors } = usePage().props as { errors: Record<string, string> };
    const add = useForm({ name: '', handle: '' });
    const [deleting, setDeleting] = useState<Group | null>(null);

    const create = (e: FormEvent) => {
        e.preventDefault();
        add.post(route('groups.store'), { ...visit, onSuccess: () => add.reset() });
    };

    return (
        <AuthenticatedLayout header={<WorkspaceSettingsHeader />}>
            <Head title="Groups settings" />

            <div className="max-w-4xl space-y-6 px-4 pb-10 md:px-8">
                <section className="rounded-card bg-card p-5 shadow sm:p-6">
                    <h2 className="text-lg text-text">Groups</h2>
                    <p className="mt-1 text-sm text-muted">Add a group to a project in its settings to give everyone in it one role there. A person keeps their highest role.</p>

                    <form onSubmit={create} className="mt-4 flex flex-wrap items-start gap-2">
                        <div className="min-w-0 flex-1 sm:max-w-xs">
                            <label htmlFor="group-name" className="sr-only">
                                Group name
                            </label>
                            <TextInput id="group-name" className="block w-full" value={add.data.name} maxLength={40} placeholder="Name, like Design" onChange={(e) => add.setData('name', e.target.value)} />
                            <InputError className="mt-2" message={add.errors.name} />
                        </div>
                        <div className="min-w-0 flex-1 sm:max-w-xs">
                            <label htmlFor="group-handle" className="sr-only">
                                Handle
                            </label>
                            <TextInput id="group-handle" className="block w-full" value={add.data.handle} maxLength={30} placeholder="handle, like design" onChange={(e) => add.setData('handle', e.target.value.toLowerCase())} />
                            <InputError className="mt-2" message={add.errors.handle} />
                        </div>
                        <PrimaryButton disabled={add.processing || !add.data.name.trim() || !add.data.handle.trim()}>Add group</PrimaryButton>
                    </form>
                    <InputError className="mt-2" message={errors.group ?? errors.member ?? errors.plan_limit} />
                </section>

                {groups.length === 0 ? (
                    <section className="rounded-card bg-card p-5 shadow sm:p-6">
                        <EmptyState icon={Users} title="No groups yet." hint="Add one above, then add people and put it on a project." />
                    </section>
                ) : (
                    groups.map((g) => <GroupCard key={g.id} group={g} onDelete={() => setDeleting(g)} />)
                )}
            </div>

            <WarningConfirm
                open={deleting !== null}
                title={`Delete @${deleting?.handle}?`}
                warnings={[
                    deleting?.projects.length
                        ? { text: `Its people lose the roles it gives them in ${deleting.projects.map((p) => p.key).join(', ')}.`, reason: 'A direct role or another group’s role stays.' }
                        : { text: 'It isn’t on any project.', reason: 'Nobody’s access changes.' },
                ]}
                confirmLabel="Delete group"
                onCancel={() => setDeleting(null)}
                onConfirm={() => {
                    if (deleting) router.delete(route('groups.destroy', deleting.id), { ...visit, onSuccess: () => setDeleting(null), onError: () => setDeleting(null) });
                }}
            />
        </AuthenticatedLayout>
    );
}

function GroupCard({ group, onDelete }: { group: Group; onDelete: () => void }) {
    const people = useForm({ emails: '' });
    const rename = useForm({ name: group.name, handle: group.handle });
    const [renaming, setRenaming] = useState(false);
    const emailError = (people.errors as Record<string, string | undefined>);

    const addPeople = (e: FormEvent) => {
        e.preventDefault();
        people.transform((d) => ({ emails: d.emails.split(/[\s,;]+/).filter(Boolean) }));
        people.post(route('groups.members.store', group.id), { ...visit, onSuccess: () => people.reset() });
    };
    const saveRename = (e: FormEvent) => {
        e.preventDefault();
        rename.patch(route('groups.update', group.id), { ...visit, onSuccess: () => setRenaming(false) });
    };

    return (
        <section className="rounded-card bg-card p-5 shadow sm:p-6" aria-labelledby={`group-${group.id}`}>
            <div className="flex items-start gap-2">
                <div className="min-w-0 flex-1">
                    <h3 id={`group-${group.id}`} className="truncate text-lg text-text">
                        {group.name} <span className="text-muted">@{group.handle}</span>
                    </h3>
                    <p className="mt-1 text-sm text-muted">{group.projects.length ? group.projects.map((p) => `${p.key} · ${p.role}`).join(', ') : 'Not on any project yet.'}</p>
                </div>
                <button
                    type="button"
                    aria-label={`Rename ${group.name}`}
                    className={iconButton}
                    onClick={() => {
                        rename.setData({ name: group.name, handle: group.handle });
                        rename.clearErrors();
                        setRenaming(true);
                    }}
                >
                    <Pencil className="h-4 w-4" aria-hidden="true" />
                </button>
                <button type="button" aria-label={`Delete ${group.name}`} className={iconButton} onClick={onDelete}>
                    <Trash2 className="h-4 w-4" aria-hidden="true" />
                </button>
            </div>

            {renaming && (
                <form onSubmit={saveRename} className="mt-4 flex flex-wrap items-start gap-2 border-t border-line pt-4">
                    <div className="min-w-0 flex-1 sm:max-w-xs">
                        <label htmlFor={`rename-${group.id}`} className="sr-only">
                            Name of {group.name}
                        </label>
                        <TextInput id={`rename-${group.id}`} className="block w-full" value={rename.data.name} maxLength={40} autoFocus onChange={(e) => rename.setData('name', e.target.value)} />
                        <InputError className="mt-2" message={rename.errors.name} />
                    </div>
                    <div className="min-w-0 flex-1 sm:max-w-xs">
                        <label htmlFor={`rehandle-${group.id}`} className="sr-only">
                            Handle of {group.name}
                        </label>
                        <TextInput id={`rehandle-${group.id}`} className="block w-full" value={rename.data.handle} maxLength={30} onChange={(e) => rename.setData('handle', e.target.value.toLowerCase())} />
                        <InputError className="mt-2" message={rename.errors.handle} />
                    </div>
                    <PrimaryButton disabled={rename.processing || !rename.data.name.trim() || !rename.data.handle.trim()}>Save</PrimaryButton>
                    <SecondaryButton onClick={() => setRenaming(false)}>Cancel</SecondaryButton>
                </form>
            )}

            {group.members.length === 0 ? (
                <div className="mt-4">
                    <EmptyState compact title="No one in this group yet." hint="Add people by email below." />
                </div>
            ) : (
                <ul className="mt-4 divide-y divide-line">
                    {group.members.map((m) => (
                        <li key={m.id} className="flex items-center gap-2 py-2 text-sm">
                            <div className="min-w-0 flex-1">
                                <div className="truncate text-text">
                                    {m.name}
                                    {m.deactivated && <span className="ml-2 inline-flex h-pill-h items-center rounded-pill px-2.5 text-xs tint-amber">Deactivated</span>}
                                </div>
                                <div className="truncate text-muted">{m.email}</div>
                            </div>
                            <button type="button" aria-label={`Remove ${m.name} from @${group.handle}`} className={iconButton} onClick={() => router.delete(route('groups.members.destroy', [group.id, m.id]), visit)}>
                                <X className="h-4 w-4" aria-hidden="true" />
                            </button>
                        </li>
                    ))}
                </ul>
            )}

            <form onSubmit={addPeople} className="mt-4 flex flex-wrap items-start gap-2">
                <div className="min-w-0 flex-1">
                    <label htmlFor={`people-${group.id}`} className="sr-only">
                        Add people to @{group.handle}
                    </label>
                    <TextInput id={`people-${group.id}`} className="block w-full" value={people.data.emails} placeholder="Emails, separated by commas" onChange={(e) => people.setData('emails', e.target.value)} />
                    <InputError className="mt-2" message={emailError.emails ?? emailError['emails.0'] ?? emailError.plan_limit} />
                </div>
                <PrimaryButton disabled={people.processing || !people.data.emails.trim()}>Add people</PrimaryButton>
            </form>
        </section>
    );
}
