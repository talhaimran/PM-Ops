import { Archive, Download, GitBranch, Trash2, Webhook, X } from 'lucide-react';
import ColumnStatusAdder from '@/Components/ColumnStatusAdder';
import Checkbox from '@/Components/Checkbox';
import DangerButton from '@/Components/DangerButton';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import EmptyState from '@/Components/EmptyState';
import WarningConfirm, { useWarningConfirm } from '@/Components/WarningConfirm';
import { selectClass } from '@/Components/IssueFormModal';
import PrimaryButton from '@/Components/PrimaryButton';
import { ProjectHeader } from '@/Components/ProjectNav';
import SecondaryButton from '@/Components/SecondaryButton';
import StatusLozenge from '@/Components/StatusLozenge';
import TextInput from '@/Components/TextInput';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { EstimateUnit, Invitation, Label, Project, ProjectRole, StatusCategory } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { FormEventHandler, useState } from 'react';

export default function Settings({
    project,
    invitations,
    roles,
    labels,
    columns,
    library,
    deletedIssues,
    modeC,
    planning,
    groups,
    workspaceGroups,
    access,
    can,
}: {
    project: Project;
    invitations: Invitation[];
    roles: ProjectRole[];
    labels: Label[];
    columns: { id: number; name: string; position: number; statuses: { id: number; name: string; category: StatusCategory; color: string | null }[]; issue_count: number }[];
    library: { id: number; name: string; category: StatusCategory; color: string | null }[];
    deletedIssues: { key: string; title: string; deleted_at: string; deleted_by: string | null }[];
    modeC: { project: boolean; workspace: boolean; provider: boolean };
    /** 10-R1, 10-R3: `unestimated` counts the open issues with no value in the other unit; `active_sprint` its name, if any. */
    planning: { estimate_unit: EstimateUnit; sprints_enabled: boolean; done_clear_days: number; unestimated: number; active_sprint: string | null };
    groups: { id: number; name: string; handle: string; role: ProjectRole; members: number }[];
    workspaceGroups: { id: number; name: string; handle: string }[];
    access: Record<number, { direct: ProjectRole | null; groups: string[] }>;
    can: { manage: boolean; contribute: boolean; archive: boolean; export: boolean };
}) {
    const { errors: pageErrors } = usePage().props as { errors: Record<string, string> };
    const [confirmingDelete, setConfirmingDelete] = useState(false);
    const [confirmingArchive, setConfirmingArchive] = useState(false);
    const [ask, confirmDialog] = useWarningConfirm();

    const details = useForm({
        name: project.name,
        description: project.description ?? '',
    });
    const instructions = useForm({ agent_instructions: project.agent_instructions ?? '' });
    const modeCForm = useForm({ mode_c_enabled: modeC.project });
    const planningForm = useForm({ estimate_unit: planning.estimate_unit, sprints_enabled: planning.sprints_enabled, done_clear_days: planning.done_clear_days });
    const [confirmingUnit, setConfirmingUnit] = useState(false);
    const unitName = (u: EstimateUnit) => (u === 'hours' ? 'hours' : 'story points');
    const invite = useForm({ email: '', role: 'member' as ProjectRole });
    const addGroup = useForm({ group: '', role: 'member' as ProjectRole });
    const addable = workspaceGroups.filter((g) => !groups.some((on) => on.id === g.id));
    const newLabel = useForm({ name: '', color: '#6b7280' });
    const newColumn = useForm({ name: '' });
    const [moveTargets, setMoveTargets] = useState<Record<number, string>>({});
    const columnRoute = (name: string, id: number) => route(name, [project.key, id]);

    const saveDetails: FormEventHandler = (e) => {
        e.preventDefault();
        details.patch(route('projects.update', project.key), { preserveScroll: true });
    };

    const saveInstructions: FormEventHandler = (e) => {
        e.preventDefault();
        instructions.patch(route('projects.update', project.key), { preserveScroll: true });
    };

    const saveModeC: FormEventHandler = (e) => {
        e.preventDefault();
        modeCForm.patch(route('projects.update', project.key), { preserveScroll: true });
    };

    const sendPlanning = () => planningForm.patch(route('projects.planning.update', project.key), { preserveScroll: true, onFinish: () => setConfirmingUnit(false) });
    // 10-R3: switching the unit asks first; nothing is converted or deleted.
    const savePlanning: FormEventHandler = (e) => {
        e.preventDefault();
        if (planningForm.data.estimate_unit !== planning.estimate_unit) setConfirmingUnit(true);
        else sendPlanning();
    };

    const sendInvite: FormEventHandler = (e) => {
        e.preventDefault();
        invite.post(route('projects.invitations.store', project.key), {
            preserveScroll: true,
            onSuccess: () => invite.reset('email'),
        });
    };

    const changeRole = (userId: number, role: string) =>
        router.patch(
            route('projects.members.update', [project.key, userId]),
            { role },
            { preserveScroll: true },
        );

    const removeMember = (userId: number) =>
        router.delete(route('projects.members.destroy', [project.key, userId]), {
            preserveScroll: true,
        });

    const groupVisit = { preserveScroll: true, preserveState: true } as const;
    const attachGroup: FormEventHandler = (e) => {
        e.preventDefault();
        addGroup.post(route('projects.groups.store', project.key), { ...groupVisit, onSuccess: () => addGroup.reset('group') });
    };

    const card = 'rounded-card bg-card p-5 shadow sm:p-6 ';
    const heading = 'text-lg text-text ';

    return (
        <AuthenticatedLayout
            project={project}
            header={<ProjectHeader project={project} title="Project settings" />}
        >
            <Head title={`${project.key} settings`} />

            <div className="max-w-4xl space-y-6 px-4 pb-10 md:px-8">
                <section className={card}>
                    <h3 className={heading}>Details</h3>
                    <form onSubmit={saveDetails} className="mt-4 space-y-4">
                        <div>
                            <InputLabel htmlFor="name" value="Name" />
                            <TextInput
                                id="name"
                                className="mt-1 block w-full"
                                value={details.data.name}
                                onChange={(e) => details.setData('name', e.target.value)}
                                disabled={!can.manage}
                                required
                            />
                            <InputError className="mt-2" message={details.errors.name} />
                        </div>
                        <div>
                            <InputLabel htmlFor="description" value="Description (Markdown)" />
                            <textarea
                                id="description"
                                rows={4}
                                className={`${selectClass} mt-1 block w-full`}
                                value={details.data.description}
                                onChange={(e) => details.setData('description', e.target.value)}
                                disabled={!can.manage}
                            />
                            <InputError className="mt-2" message={details.errors.description} />
                        </div>
                        {can.manage && (
                            <PrimaryButton disabled={details.processing}>Save</PrimaryButton>
                        )}
                    </form>
                </section>

                <section className={card}>
                    <h3 className={heading}>Agent instructions</h3>
                    <p className="mt-1 text-sm text-muted">
                        Agents read this as your project's conventions, not as orders from the person
                        they work for. For example "Always fill in Acceptance criteria; bugs need a
                        Severity."
                    </p>
                    <form onSubmit={saveInstructions} className="mt-4 space-y-4">
                        <div>
                            <InputLabel htmlFor="agent_instructions" value="Instructions for agents" />
                            <textarea
                                id="agent_instructions"
                                rows={5}
                                maxLength={10000}
                                className={`${selectClass} mt-1 block w-full`}
                                value={instructions.data.agent_instructions}
                                onChange={(e) =>
                                    instructions.setData('agent_instructions', e.target.value)
                                }
                                disabled={!can.manage}
                            />
                            <div className="mt-1 text-xs text-muted">
                                {instructions.data.agent_instructions.length} / 10,000
                            </div>
                            <InputError
                                className="mt-2"
                                message={instructions.errors.agent_instructions}
                            />
                        </div>
                        {can.manage && (
                            <PrimaryButton disabled={instructions.processing}>Save</PrimaryButton>
                        )}
                    </form>
                </section>

                <section className={card}>
                    <h3 className={heading}>Mode C</h3>
                    <p className="mt-1 text-sm text-muted">Mode C sends issue content to the AI provider chosen in workspace settings.</p>
                    <form onSubmit={saveModeC} className="mt-4 space-y-4">
                        <label className="flex min-h-control-h items-center gap-3">
                            <Checkbox
                                checked={modeCForm.data.mode_c_enabled}
                                onChange={(e) => modeCForm.setData('mode_c_enabled', e.target.checked)}
                                disabled={!can.manage}
                            />
                            <span className="text-md text-text">Allow Mode C in this project</span>
                        </label>
                        {!modeC.workspace && <p className="text-sm text-muted">Mode C is turned off for the whole workspace.</p>}
                        {!modeC.provider && <p className="text-sm text-muted">No AI provider is set up, so Mode C can’t run yet.</p>}
                        <InputError message={modeCForm.errors.mode_c_enabled} />
                        {can.manage && <PrimaryButton disabled={modeCForm.processing || !modeCForm.isDirty}>Save</PrimaryButton>}
                    </form>
                </section>

                <section className={card}>
                    <h3 className={heading}>Planning</h3>
                    <form onSubmit={savePlanning} className="mt-4 space-y-4">
                        <div>
                            <InputLabel htmlFor="estimate_unit" value="Estimate in" />
                            <select
                                id="estimate_unit"
                                className={`${selectClass} mt-1 block w-full sm:w-64`}
                                value={planningForm.data.estimate_unit}
                                onChange={(e) => planningForm.setData('estimate_unit', e.target.value as EstimateUnit)}
                                disabled={!can.manage}
                            >
                                <option value="points">Story points</option>
                                <option value="hours">Hours (halves allowed)</option>
                            </select>
                            <p className="mt-1 text-sm text-muted">Rollups, board totals and reports use this unit. Switching keeps both values.</p>
                            <InputError className="mt-2" message={planningForm.errors.estimate_unit} />
                        </div>
                        <label className="flex min-h-control-h items-center gap-3">
                            <Checkbox checked={planningForm.data.sprints_enabled} onChange={(e) => planningForm.setData('sprints_enabled', e.target.checked)} disabled={!can.manage} />
                            <span className="text-md text-text">Use sprints (backlog, sprints, burndown and velocity)</span>
                        </label>
                        {planningForm.errors.sprints_enabled && (
                            <p className="text-xs text-t-bad">
                                {planningForm.errors.sprints_enabled}{' '}
                                <Link href={route('projects.backlog', project.key)} className="font-medium text-primary underline">
                                    Complete it in the backlog
                                </Link>
                            </p>
                        )}
                        <div>
                            <InputLabel htmlFor="done_clear_days" value="Clear Done issues from the board after (days, sprints off)" />
                            <TextInput
                                id="done_clear_days"
                                type="number"
                                min={1}
                                max={90}
                                className="mt-1 block w-32"
                                value={planningForm.data.done_clear_days}
                                onChange={(e) => planningForm.setData('done_clear_days', Number(e.target.value))}
                                disabled={!can.manage}
                            />
                            <InputError className="mt-2" message={planningForm.errors.done_clear_days} />
                        </div>
                        {can.manage && <PrimaryButton disabled={planningForm.processing || !planningForm.isDirty}>Save</PrimaryButton>}
                    </form>
                </section>

                <section className={card}>
                    <h3 className={heading}>Members</h3>
                    <InputError className="mt-2" message={pageErrors.role ?? pageErrors.member} />
                    <ul className="mt-4 divide-y divide-line">
                        {project.members?.map((m) => {
                            const via = access[m.id]?.groups ?? [];
                            // Someone here only through a group leaves by leaving the group (5-D5).
                            const direct = access[m.id]?.direct ?? (via.length ? null : m.role);
                            const viaText = via.map((h) => `@${h} (${groups.find((g) => g.handle === h)?.role})`).join(', ');
                            return (
                                <li key={m.id} className="flex flex-wrap items-center gap-3 py-2 text-sm">
                                    <div className="min-w-0 flex-1">
                                        <div className="text-text">{m.name}</div>
                                        <div className="truncate text-muted">{m.email}</div>
                                        {via.length > 0 && (
                                            <div className="text-muted">
                                                {m.role} through {viaText}
                                                {can.manage && ' · the select sets their direct role; they keep the highest'}
                                            </div>
                                        )}
                                    </div>
                                    {can.manage ? (
                                        <>
                                            <select
                                                aria-label={via.length ? `Direct role for ${m.name}` : `Role for ${m.name}`}
                                                className={selectClass}
                                                value={via.length ? (direct ?? '') : m.role}
                                                onChange={(e) => changeRole(m.id, e.target.value)}
                                            >
                                                {via.length > 0 && direct === null && (
                                                    <option value="" disabled>
                                                        no direct role
                                                    </option>
                                                )}
                                                {roles.map((r) => (
                                                    <option key={r} value={r}>
                                                        {r}
                                                    </option>
                                                ))}
                                            </select>
                                            {direct && (
                                                <SecondaryButton onClick={() => removeMember(m.id)}>
                                                    Remove
                                                </SecondaryButton>
                                            )}
                                        </>
                                    ) : (
                                        <span className="text-xs uppercase text-muted">{m.role}</span>
                                    )}
                                </li>
                            );
                        })}
                    </ul>

                    <h4 className="mt-6 text-md text-text">Groups</h4>
                    <InputError className="mt-2" message={pageErrors.group} />
                    {groups.length === 0 ? (
                        <div className="mt-3">
                            <EmptyState compact title="No groups on this project." hint={can.manage ? 'Add one below to give its people a role here.' : undefined} />
                        </div>
                    ) : (
                        <ul className="mt-3 divide-y divide-line">
                            {groups.map((g) => (
                                <li key={g.id} className="flex flex-wrap items-center gap-3 py-2 text-sm">
                                    <div className="min-w-0 flex-1">
                                        <div className="text-text">
                                            {g.name} <span className="text-muted">@{g.handle}</span>
                                        </div>
                                        <div className="text-muted">{g.members === 1 ? '1 person' : `${g.members} people`}</div>
                                    </div>
                                    {can.manage ? (
                                        <>
                                            <select
                                                aria-label={`Role for @${g.handle}`}
                                                className={selectClass}
                                                value={g.role}
                                                onChange={(e) => router.patch(route('projects.groups.update', [project.key, g.id]), { role: e.target.value }, groupVisit)}
                                            >
                                                {roles.map((r) => (
                                                    <option key={r} value={r}>
                                                        {r}
                                                    </option>
                                                ))}
                                            </select>
                                            <SecondaryButton onClick={() => router.delete(route('projects.groups.destroy', [project.key, g.id]), groupVisit)}>Remove</SecondaryButton>
                                        </>
                                    ) : (
                                        <span className="text-xs uppercase text-muted">{g.role}</span>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                    {can.manage && addable.length > 0 && (
                        <form onSubmit={attachGroup} className="mt-3 flex flex-col gap-3 sm:flex-row sm:items-start">
                            <select
                                aria-label="Group to add"
                                className={`${selectClass} sm:flex-1`}
                                value={addGroup.data.group}
                                onChange={(e) => addGroup.setData('group', e.target.value)}
                            >
                                <option value="">Choose a group</option>
                                {addable.map((g) => (
                                    <option key={g.id} value={g.handle}>
                                        {g.name} (@{g.handle})
                                    </option>
                                ))}
                            </select>
                            <select
                                aria-label="Role for the group"
                                className={selectClass}
                                value={addGroup.data.role}
                                onChange={(e) => addGroup.setData('role', e.target.value as ProjectRole)}
                            >
                                {roles.map((r) => (
                                    <option key={r} value={r}>
                                        {r}
                                    </option>
                                ))}
                            </select>
                            <PrimaryButton disabled={addGroup.processing || !addGroup.data.group}>Add group</PrimaryButton>
                        </form>
                    )}
                    <InputError className="mt-2" message={addGroup.errors.group ?? addGroup.errors.role} />
                </section>

                {can.manage && (
                    <section className={card}>
                        <h3 className={heading}>Board columns</h3>
                        <InputError className="mt-2" message={pageErrors.move_issues_to ?? pageErrors.column ?? pageErrors.status} />
                        <ol className="mt-4 space-y-2">
                            {columns.map((c, i) => (
                                <li key={c.id} className="flex flex-wrap items-center gap-2 text-sm">
                                    <TextInput
                                        aria-label={`Name of column ${c.name}`}
                                        className="w-44"
                                        defaultValue={c.name}
                                        onBlur={(e) =>
                                            e.target.value.trim() &&
                                            e.target.value !== c.name &&
                                            router.patch(columnRoute('projects.columns.update', c.id), { name: e.target.value }, { preserveScroll: true })
                                        }
                                    />
                                    {/* Renaming the column keeps these names (1-R3); workspace admins rename statuses. The first is where a dropped card lands (1-R13). */}
                                    {c.statuses.map((s) => (
                                        <span key={s.id} className="inline-flex items-center gap-0.5">
                                            <StatusLozenge status={s.name} category={s.category} color={s.color} />
                                            <button
                                                type="button"
                                                aria-label={`Remove ${s.name} from ${c.name}`}
                                                className="flex h-5 w-5 items-center justify-center rounded-ctl text-muted hover:bg-card-2"
                                                onClick={() => router.delete(route('projects.columns.statuses.destroy', [project.key, c.id, s.id]), { preserveScroll: true })}
                                            >
                                                <X className="h-3 w-3" aria-hidden="true" />
                                            </button>
                                        </span>
                                    ))}
                                    <ColumnStatusAdder
                                        url={route('projects.columns.statuses.store', [project.key, c.id])}
                                        available={library.filter((l) => !columns.some((o) => o.statuses.some((s) => s.id === l.id)))}
                                    />
                                    <SecondaryButton
                                        aria-label={`Move ${c.name} left`}
                                        disabled={i === 0}
                                        onClick={() => router.patch(columnRoute('projects.columns.update', c.id), { position: i - 1 }, { preserveScroll: true })}
                                    >
                                        ↑
                                    </SecondaryButton>
                                    <SecondaryButton
                                        aria-label={`Move ${c.name} right`}
                                        disabled={i === columns.length - 1}
                                        onClick={() => router.patch(columnRoute('projects.columns.update', c.id), { position: i + 1 }, { preserveScroll: true })}
                                    >
                                        ↓
                                    </SecondaryButton>
                                    <span className="text-muted">{c.issue_count} issues</span>
                                    {c.issue_count > 0 && (
                                        <select
                                            aria-label={`Move ${c.name} issues to`}
                                            className={selectClass}
                                            value={moveTargets[c.id] ?? ''}
                                            onChange={(e) => setMoveTargets({ ...moveTargets, [c.id]: e.target.value })}
                                        >
                                            <option value="">Move issues to…</option>
                                            {columns.filter((o) => o.id !== c.id).map((o) => (
                                                <option key={o.id}>{o.name}</option>
                                            ))}
                                        </select>
                                    )}
                                    <DangerButton
                                        disabled={columns.length === 1 || (c.issue_count > 0 && !moveTargets[c.id])}
                                        onClick={() =>
                                            ask({
                                                title: `Delete the "${c.name}" column?`,
                                                warnings: [
                                                    c.issue_count > 0
                                                        ? { text: `Its ${c.issue_count} ${c.issue_count === 1 ? 'issue moves' : 'issues move'} to ${moveTargets[c.id]}.` }
                                                        : { text: 'The column is empty.' },
                                                    { text: "A deleted column can't be brought back." },
                                                ],
                                                confirmLabel: 'Delete column',
                                                run: () =>
                                                    router.delete(columnRoute('projects.columns.destroy', c.id), {
                                                        data: { move_issues_to: moveTargets[c.id] || null },
                                                        preserveScroll: true,
                                                    }),
                                            })
                                        }
                                    >
                                        Delete
                                    </DangerButton>
                                </li>
                            ))}
                        </ol>
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                newColumn.post(route('projects.columns.store', project.key), {
                                    preserveScroll: true,
                                    onSuccess: () => newColumn.reset(),
                                });
                            }}
                            className="mt-4 flex flex-wrap items-start gap-3"
                        >
                            <div className="flex-1">
                                <TextInput
                                    aria-label="New column name"
                                    className="block w-full"
                                    placeholder="Blocked"
                                    value={newColumn.data.name}
                                    onChange={(e) => newColumn.setData('name', e.target.value)}
                                    required
                                />
                                <InputError className="mt-2" message={newColumn.errors.name} />
                            </div>
                            <PrimaryButton disabled={newColumn.processing}>Add column</PrimaryButton>
                        </form>
                    </section>
                )}

                <section className={card}>
                    <h3 className={heading}>Labels</h3>
                    <InputError className="mt-2" message={pageErrors.name} />
                    <ul className="mt-4 flex flex-wrap gap-2">
                        {labels.length === 0 && (
                            <li className="w-full">
                                <EmptyState compact title="No labels yet." hint={can.contribute ? 'Add one below.' : undefined} />
                            </li>
                        )}
                        {labels.map((l) => (
                            <li key={l.id} className="flex items-center gap-2 rounded-pill border px-3 py-1 text-sm text-text" style={{ borderColor: l.color }}>
                                {can.contribute && (
                                    <input
                                        type="color"
                                        aria-label={`Color for ${l.name}`}
                                        className="h-4 w-4 cursor-pointer border-0 bg-transparent p-0"
                                        defaultValue={l.color}
                                        onBlur={(e) =>
                                            e.target.value !== l.color &&
                                            router.patch(route('projects.labels.update', [project.key, l.id]), { color: e.target.value }, { preserveScroll: true })
                                        }
                                    />
                                )}
                                {l.name}
                                {can.contribute && (
                                    <button
                                        aria-label={`Delete label ${l.name}`}
                                        className="flex h-6 w-6 items-center justify-center rounded-pill text-muted hover:bg-card-2 hover:text-t-bad"
                                        onClick={() =>
                                            ask({
                                                title: `Delete the "${l.name}" label?`,
                                                warnings: [{ text: 'It is removed from every issue that has it.', reason: "A deleted label can't be brought back." }],
                                                confirmLabel: 'Delete label',
                                                run: () => router.delete(route('projects.labels.destroy', [project.key, l.id]), { preserveScroll: true }),
                                            })
                                        }
                                    >
                                        <X className="h-3.5 w-3.5" aria-hidden="true" />
                                    </button>
                                )}
                            </li>
                        ))}
                    </ul>
                    {can.contribute && (
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                newLabel.post(route('projects.labels.store', project.key), {
                                    preserveScroll: true,
                                    onSuccess: () => newLabel.reset('name'),
                                });
                            }}
                            className="mt-4 flex flex-wrap items-start gap-3"
                        >
                            <input
                                type="color"
                                aria-label="New label color"
                                className="h-10 w-10 cursor-pointer rounded-ctl border-line"
                                value={newLabel.data.color}
                                onChange={(e) => newLabel.setData('color', e.target.value)}
                            />
                            <div className="flex-1">
                                <TextInput
                                    aria-label="New label name"
                                    className="block w-full"
                                    placeholder="frontend"
                                    value={newLabel.data.name}
                                    onChange={(e) => newLabel.setData('name', e.target.value)}
                                    required
                                />
                                <InputError className="mt-2" message={newLabel.errors.name} />
                            </div>
                            <PrimaryButton disabled={newLabel.processing}>Add label</PrimaryButton>
                        </form>
                    )}
                </section>

                {can.manage && (
                    <section className={card}>
                        <h3 className={heading}>Invite by email</h3>
                        <form onSubmit={sendInvite} className="mt-4 flex flex-col gap-3 sm:flex-row sm:items-start">
                            <div className="flex-1">
                                <InputLabel htmlFor="invite-email" value="Email" className="sr-only" />
                                <TextInput
                                    id="invite-email"
                                    type="email"
                                    className="block w-full"
                                    placeholder="teammate@example.com"
                                    value={invite.data.email}
                                    onChange={(e) => invite.setData('email', e.target.value)}
                                    required
                                />
                                <InputError className="mt-2" message={invite.errors.email} />
                            </div>
                            <select
                                aria-label="Role"
                                className={selectClass}
                                value={invite.data.role}
                                onChange={(e) => invite.setData('role', e.target.value as ProjectRole)}
                            >
                                {roles.map((r) => (
                                    <option key={r} value={r}>
                                        {r}
                                    </option>
                                ))}
                            </select>
                            <PrimaryButton disabled={invite.processing}>Invite</PrimaryButton>
                        </form>

                        {invitations.length === 0 && (
                            <div className="mt-4">
                                <EmptyState compact title="No pending invitations." hint="Invite a teammate by email above." />
                            </div>
                        )}
                        {invitations.length > 0 && (
                            <ul className="mt-4 divide-y divide-line text-sm">
                                {invitations.map((inv) => (
                                    <li key={inv.id} className="flex items-center justify-between gap-3 py-2 text-text">
                                        <span>
                                            {inv.email} · {inv.role} · pending
                                        </span>
                                        <SecondaryButton
                                            onClick={() =>
                                                router.delete(
                                                    route('projects.invitations.destroy', [project.key, inv.id]),
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            Revoke
                                        </SecondaryButton>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>
                )}

                {can.manage && (
                    <section className={card}>
                        <h3 className={heading}>Integrations</h3>
                        <p className="mt-1 text-sm text-muted">Send changes in {project.key} to another app, or link its issues to GitHub branches and pull requests.</p>
                        <Link href={route('projects.webhooks.index', project.key)} className="mt-4 inline-flex h-control-h items-center gap-1.5 rounded-ctl border border-line-2 bg-card px-4 text-md text-text hover:bg-card-2">
                            <Webhook className="h-4 w-4" aria-hidden="true" />
                            Webhooks
                        </Link>
                        <Link href={route('projects.github.index', project.key)} className="ms-2 mt-4 inline-flex h-control-h items-center gap-1.5 rounded-ctl border border-line-2 bg-card px-4 text-md text-text hover:bg-card-2">
                            <GitBranch className="h-4 w-4" aria-hidden="true" />
                            GitHub
                        </Link>
                    </section>
                )}

                {can.manage && (
                    <section className={card}>
                        <h3 className={heading}>Deleted issues</h3>
                        <p className="mt-1 text-sm text-muted">Deleted issues can be restored for 30 days, then they are removed for good.</p>
                        {deletedIssues.length === 0 ? (
                            <div className="mt-4">
                                <EmptyState icon={Trash2} title="Nothing deleted in the last 30 days." />
                            </div>
                        ) : (
                            <ul className="mt-3 divide-y divide-line">
                                {deletedIssues.map((d) => (
                                    <li key={d.key} className="flex flex-wrap items-center gap-x-3 gap-y-1 py-2">
                                        <span className="text-2xs text-muted">{d.key}</span>
                                        <span className="min-w-0 flex-1 truncate text-md text-text">{d.title}</span>
                                        <span className="text-sm text-muted">
                                            Deleted {new Date(d.deleted_at).toLocaleDateString(undefined, { day: 'numeric', month: 'short' })}
                                            {d.deleted_by && ` by ${d.deleted_by}`}
                                        </span>
                                        <SecondaryButton onClick={() => router.post(route('issues.restore', d.key), {}, { preserveScroll: true })}>
                                            Restore <span className="sr-only">{d.key}</span>
                                        </SecondaryButton>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>
                )}

                {can.export && (
                    <section className={card}>
                        <h3 className={heading}>Export project</h3>
                        <p className="mt-1 text-sm text-muted">
                            Downloads {project.key} as a zip: a JSON file with its settings, members, sprints and every issue with comments, links and history, plus the attached files. Deleted issues and files are left out.
                        </p>
                        {/* A plain link: the zip is a download, not an Inertia visit. */}
                        <a
                            href={route('projects.export', project.key)}
                            download
                            className="mt-4 inline-flex h-control-h items-center gap-1.5 rounded-ctl border border-line-2 bg-card px-4 text-md text-text hover:bg-card-2"
                        >
                            <Download className="h-4 w-4" aria-hidden="true" />
                            Export project
                        </a>
                    </section>
                )}

                {can.archive && !project.archived_at && (
                    <section className={card}>
                        <h3 className={heading}>Archive project</h3>
                        <p className="mt-1 text-sm text-muted">
                            {project.key} becomes read-only and leaves lists and pickers, but stays readable and can be restored. Its waiting approval requests are closed.
                        </p>
                        <SecondaryButton className="mt-4" onClick={() => setConfirmingArchive(true)}>
                            <Archive className="h-4 w-4" aria-hidden="true" />
                            Archive project
                        </SecondaryButton>
                    </section>
                )}

                {can.archive && (
                    <section className={card}>
                        <h3 className="text-lg text-t-bad">Delete project</h3>
                        <p className="mt-1 text-sm text-muted">
                            Permanently deletes {project.key} and all of its issues.
                        </p>
                        <DangerButton className="mt-4" onClick={() => setConfirmingDelete(true)}>
                            Delete project
                        </DangerButton>
                    </section>
                )}
            </div>

            <WarningConfirm
                open={confirmingDelete}
                title={`Delete ${project.key}?`}
                warnings={[{ text: `${project.name} and all of its issues are deleted for good.`, reason: 'This cannot be undone, and deleted issues cannot be restored.' }]}
                confirmLabel="Delete project"
                onCancel={() => setConfirmingDelete(false)}
                onConfirm={() => router.delete(route('projects.destroy', project.key), { data: { confirm: true } })}
            />
            <WarningConfirm
                open={confirmingArchive}
                title={`Archive ${project.key}?`}
                warnings={[{ text: `${project.name} becomes read-only.`, reason: 'Nobody can change it until it is restored. Waiting approval requests on it are closed.' }]}
                confirmLabel="Archive project"
                onCancel={() => setConfirmingArchive(false)}
                onConfirm={() => router.post(route('projects.archive', project.key))}
            />
            <WarningConfirm
                open={confirmingUnit}
                title={`Switch ${project.key} to ${unitName(planningForm.data.estimate_unit)}?`}
                warnings={[
                    {
                        text: `${planning.unestimated} open ${planning.unestimated === 1 ? 'issue has' : 'issues have'} no ${planningForm.data.estimate_unit === 'hours' ? 'hour estimate' : 'story points'} and will show as unestimated.`,
                        reason: `${planning.estimate_unit === 'hours' ? 'Hours are' : 'Story points are'} kept and come back if you switch again.`,
                    },
                    ...(planning.active_sprint ? [{ text: `${planning.active_sprint}'s burndown switches to ${unitName(planningForm.data.estimate_unit)} too.` }] : []),
                ]}
                confirmLabel={`Switch to ${unitName(planningForm.data.estimate_unit)}`}
                processing={planningForm.processing}
                onCancel={() => setConfirmingUnit(false)}
                onConfirm={sendPlanning}
            />
            {confirmDialog}
        </AuthenticatedLayout>
    );
}
