import Avatar from '@/Components/Avatar';
import { alreadySet, Bulk, issues, Preview, Skipped } from '@/Components/BulkEditBar';
import EmptyState from '@/Components/EmptyState';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import { selectClass } from '@/Components/IssueFormModal';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import WarningConfirm from '@/Components/WarningConfirm';
import WorkspaceSettingsHeader from '@/Components/WorkspaceSettingsHeader';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { ProjectRole, WorkspaceRole } from '@/types';
import { DialogTitle } from '@headlessui/react';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { MailPlus } from 'lucide-react';
import { FormEventHandler, useState } from 'react';

type Member = {
    id: number;
    name: string;
    email: string;
    role: WorkspaceRole;
    billed: boolean;
    projects: { key: string; role: ProjectRole }[];
    last_active_at: string | null;
    two_factor: boolean;
    deactivated: boolean;
    /** Deactivated people only: their open issues in projects you can edit (5-R16). */
    open_issues: number | null;
};
type PendingInvitation = {
    id: number;
    email: string;
    role: WorkspaceRole;
    project: string | null;
    project_role: ProjectRole | null;
    invited_by: string | null;
    expires_at: string;
};

const card = 'rounded-card bg-card p-5 shadow sm:p-6';
const pill = 'inline-flex h-pill-h items-center rounded-pill px-2.5 text-xs';
const roleLabel = { owner: 'Owner', admin: 'Admin', member: 'Member' } as const;
const date = (iso: string) => new Date(iso).toLocaleDateString();

export default function Members({
    members,
    invitations,
    projects,
    soleAdminOf,
    can,
}: {
    members: Member[];
    invitations: PendingInvitation[];
    projects: string[];
    soleAdminOf: Record<number, string[]>;
    can: { manageOwners: boolean };
}) {
    const me = usePage().props.auth.user;
    const errors = usePage().props.errors as Record<string, string>;
    const invite = useForm({ email: '', role: 'member', project: '', project_role: 'member' });
    const [removing, setRemoving] = useState<Member | null>(null);
    // Deactivate shares the remove dialog's new-admin picker.
    const [deactivating, setDeactivating] = useState(false);
    const [reassigning, setReassigning] = useState<number | null>(null);
    const [newAdmins, setNewAdmins] = useState<Record<string, string>>({});
    const [processing, setProcessing] = useState(false);

    const sendInvite: FormEventHandler = (e) => {
        e.preventDefault();
        invite.post(route('settings.invitations.store'), { preserveScroll: true, onSuccess: () => invite.reset('email', 'project') });
    };
    const changeRole = (m: Member, role: string) => router.patch(route('settings.members.update', m.id), { role }, { preserveScroll: true });
    const options = {
        preserveScroll: true,
        // The dialog stays open to show a refusal (sole admin, plan limit).
        preserveState: true,
        onStart: () => setProcessing(true),
        onFinish: () => setProcessing(false),
    };
    const remove = () =>
        removing &&
        (deactivating
            ? router.post(
                  route('settings.members.deactivate', removing.id),
                  { new_admins: newAdmins },
                  {
                      ...options,
                      onSuccess: () => {
                          // 5-R16: then offer to reassign their open issues (shown when they have some).
                          setReassigning(removing.id);
                          setRemoving(null);
                      },
                  },
              )
            : router.delete(route('settings.members.destroy', removing.id), { ...options, data: { new_admins: newAdmins }, onSuccess: () => setRemoving(null) }));
    const ask = (m: Member, deactivate: boolean) => {
        setNewAdmins({});
        setDeactivating(deactivate);
        setRemoving(m);
    };
    const roleOptions = (m: Member): WorkspaceRole[] => (can.manageOwners ? ['owner', 'admin', 'member'] : m.role === 'owner' ? ['owner'] : ['admin', 'member']);
    const handover = removing ? (soleAdminOf[removing.id] ?? []) : [];

    return (
        <AuthenticatedLayout header={<WorkspaceSettingsHeader />}>
            <Head title="Members" />

            <div className="max-w-5xl space-y-6 px-4 pb-10 md:px-8">
                <section className={card}>
                    <h2 className="text-lg text-text">Invite people</h2>
                    <form onSubmit={sendInvite} className="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-[2fr_1fr_1fr_1fr_auto] lg:items-end">
                        <div>
                            <InputLabel htmlFor="invite-email" value="Email" />
                            <TextInput id="invite-email" type="email" value={invite.data.email} className="mt-1 block w-full" onChange={(e) => invite.setData('email', e.target.value)} required />
                        </div>
                        <div>
                            <InputLabel htmlFor="invite-role" value="Workspace role" />
                            <select id="invite-role" value={invite.data.role} className={`${selectClass} mt-1 block w-full`} onChange={(e) => invite.setData('role', e.target.value)}>
                                <option value="member">Member</option>
                                <option value="admin">Admin</option>
                            </select>
                        </div>
                        <div>
                            <InputLabel htmlFor="invite-project" value="Project (optional)" />
                            <select id="invite-project" value={invite.data.project} className={`${selectClass} mt-1 block w-full`} onChange={(e) => invite.setData('project', e.target.value)}>
                                <option value="">None</option>
                                {projects.map((key) => (
                                    <option key={key}>{key}</option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <InputLabel htmlFor="invite-project-role" value="Project role" />
                            <select
                                id="invite-project-role"
                                value={invite.data.project_role}
                                disabled={!invite.data.project}
                                className={`${selectClass} mt-1 block w-full disabled:opacity-60`}
                                onChange={(e) => invite.setData('project_role', e.target.value)}
                            >
                                <option value="member">Member</option>
                                <option value="admin">Admin</option>
                                <option value="viewer">Viewer</option>
                            </select>
                        </div>
                        <PrimaryButton disabled={invite.processing} className="justify-center">
                            Send invite
                        </PrimaryButton>
                    </form>
                    {['email', 'role', 'project', 'project_role'].map((f) => (
                        <InputError key={f} message={invite.errors[f as keyof typeof invite.errors]} className="mt-2" />
                    ))}
                </section>

                <section className={card}>
                    <h2 className="text-lg text-text">
                        Members <span className="text-muted">· {members.length}</span>
                    </h2>
                    <InputError message={errors.role ?? errors.member} className="mt-2" />
                    <ul className="mt-3 divide-y divide-line">
                        {members.map((m) => (
                            <li key={m.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 py-3">
                                <div className="flex min-w-0 flex-1 basis-56 items-center gap-3">
                                    <Avatar name={m.name} email={m.email} size="sm" />
                                    <div className="min-w-0">
                                        <div className="truncate text-md text-text">
                                            {m.name}
                                            {m.id === me.id && <span className="text-muted"> (you)</span>}
                                        </div>
                                        <div className="truncate text-sm text-muted">{m.email}</div>
                                    </div>
                                </div>
                                <span className="w-24">
                                    {m.deactivated ? (
                                        <span className={`${pill} tint-amber`}>Deactivated</span>
                                    ) : (
                                        <span className={`${pill} ${m.billed ? 'tint-cobalt' : 'tint-slate'}`}>{m.billed ? 'Billed' : 'Viewer'}</span>
                                    )}
                                </span>
                                <span className="w-16">
                                    <span className={`${pill} ${m.two_factor ? 'tint-good' : 'tint-slate'}`}>{m.two_factor ? '2FA' : 'No 2FA'}</span>
                                </span>
                                <div className="w-40 truncate text-sm text-muted" title={m.projects.map((p) => `${p.key} (${p.role})`).join(', ')}>
                                    {m.projects.length ? m.projects.map((p) => p.key).join(', ') : 'No projects'}
                                </div>
                                <div className="w-28 text-sm text-muted">{m.last_active_at ? `Active ${date(m.last_active_at)}` : 'Not active yet'}</div>
                                <select
                                    aria-label={`Role of ${m.name}`}
                                    value={m.role}
                                    disabled={m.deactivated || (m.role === 'owner' && !can.manageOwners)}
                                    className={`${selectClass} w-28 disabled:opacity-60`}
                                    onChange={(e) => changeRole(m, e.target.value)}
                                >
                                    {roleOptions(m).map((r) => (
                                        <option key={r} value={r}>
                                            {roleLabel[r]}
                                        </option>
                                    ))}
                                </select>
                                {m.deactivated ? (
                                    <>
                                        {!!m.open_issues && <SecondaryButton onClick={() => setReassigning(m.id)}>Reassign issues</SecondaryButton>}
                                        <SecondaryButton
                                            className="w-28 justify-center"
                                            disabled={m.role === 'owner' && !can.manageOwners}
                                            onClick={() => router.post(route('settings.members.reactivate', m.id), {}, { preserveScroll: true })}
                                        >
                                            Reactivate
                                        </SecondaryButton>
                                        <SecondaryButton className="w-24 justify-center" disabled={m.role === 'owner' && !can.manageOwners} onClick={() => ask(m, false)}>
                                            Remove
                                        </SecondaryButton>
                                    </>
                                ) : (
                                    <>
                                        {m.id !== me.id && (
                                            <SecondaryButton className="w-28 justify-center" disabled={m.role === 'owner' && !can.manageOwners} onClick={() => ask(m, true)}>
                                                Deactivate
                                            </SecondaryButton>
                                        )}
                                        <SecondaryButton className="w-24 justify-center" disabled={m.role === 'owner' && !can.manageOwners} onClick={() => ask(m, false)}>
                                            {m.id === me.id ? 'Leave' : 'Remove'}
                                        </SecondaryButton>
                                    </>
                                )}
                            </li>
                        ))}
                    </ul>
                </section>

                <section className={card}>
                    <h2 className="text-lg text-text">Pending invitations</h2>
                    {invitations.length === 0 ? (
                        <div className="mt-3">
                            <EmptyState icon={MailPlus} title="No pending invitations." hint="Invite someone with the form above." />
                        </div>
                    ) : (
                        <ul className="mt-3 divide-y divide-line">
                            {invitations.map((i) => (
                                <li key={i.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 py-3 text-sm">
                                    <div className="min-w-0 flex-1 basis-56">
                                        <div className="truncate text-md text-text">{i.email}</div>
                                        <div className="text-muted">
                                            {roleLabel[i.role]}
                                            {i.project && ` · ${i.project} ${i.project_role}`}
                                            {i.invited_by && ` · invited by ${i.invited_by}`}
                                        </div>
                                    </div>
                                    <span className="text-muted">Expires {date(i.expires_at)}</span>
                                    <SecondaryButton onClick={() => router.post(route('settings.invitations.resend', i.id), {}, { preserveScroll: true })}>Resend</SecondaryButton>
                                    <SecondaryButton onClick={() => router.delete(route('settings.invitations.destroy', i.id), { preserveScroll: true })}>Revoke</SecondaryButton>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>

            <WarningConfirm
                open={removing !== null}
                title={deactivating ? `Deactivate ${removing?.name ?? ''}?` : removing?.id === me.id ? 'Leave this workspace?' : `Remove ${removing?.name ?? ''}?`}
                warnings={
                    deactivating
                        ? [
                              { text: 'They are signed out everywhere and can’t reach this workspace.', reason: 'Their roles and groups are kept for Reactivate.' },
                              { text: 'Their agents and tokens in this workspace are revoked.' },
                              { text: 'Their seat is freed.', reason: 'Their issues and comments stay; you can reassign their open issues next.' },
                          ]
                        : [
                              { text: 'They leave every project in this workspace.', reason: 'Their issues and comments stay.' },
                              { text: 'Their agents in this workspace are revoked.' },
                          ]
                }
                confirmLabel={deactivating ? 'Deactivate member' : removing?.id === me.id ? 'Leave workspace' : 'Remove member'}
                processing={processing}
                onCancel={() => setRemoving(null)}
                onConfirm={remove}
            >
                {handover.length > 0 && (
                    <div className="space-y-3">
                        <p className="text-sm text-text">Pick a new admin for each project they are the only admin of.</p>
                        {handover.map((key) => (
                            <div key={key}>
                                <InputLabel htmlFor={`new-admin-${key}`} value={`New admin of ${key}`} />
                                <select
                                    id={`new-admin-${key}`}
                                    required
                                    value={newAdmins[key] ?? ''}
                                    className={`${selectClass} mt-1 block w-full`}
                                    onChange={(e) => setNewAdmins((a) => ({ ...a, [key]: e.target.value }))}
                                >
                                    <option value="" disabled>
                                        Choose a member
                                    </option>
                                    {members
                                        .filter((m) => m.id !== removing?.id && !m.deactivated)
                                        .map((m) => (
                                            <option key={m.id} value={m.email}>
                                                {m.name} ({m.email})
                                            </option>
                                        ))}
                                </select>
                                <InputError message={errors[`new_admins.${key}`]} className="mt-1" />
                            </div>
                        ))}
                        <InputError message={errors.new_admins} />
                    </div>
                )}
                <InputError message={removing ? errors.member : undefined} />
            </WarningConfirm>

            <ReassignDialog
                member={members.find((m) => m.id === reassigning && !!m.open_issues) ?? null}
                people={members.filter((m) => !m.deactivated)}
                onClose={() => setReassigning(null)}
            />
        </AuthenticatedLayout>
    );
}

/**
 * 5-R16: moves a deactivated person's open issues to someone, through bulk edit's preview and apply (skips, versions and the
 * one Undo come from there). "Leave assigned" closes it; it is offered again on their row.
 */
function ReassignDialog({ member, people, onClose }: { member: Member | null; people: Member[]; onClose: () => void }) {
    const [to, setTo] = useState('');
    const [preview, setPreview] = useState<Preview | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    const close = () => {
        setTo('');
        setPreview(null);
        setError(null);
        onClose();
    };
    const send = (url: string, data: Record<string, unknown>, done: (bulk: Bulk) => void) =>
        router.post(url, data as never, {
            preserveState: true,
            preserveScroll: true,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
            onSuccess: (page) => done(((page.props.flash as { bulk?: Bulk } | undefined)?.bulk ?? {}) as Bulk),
            onError: (errors) => setError(Object.values(errors)[0] ?? 'Something went wrong. Try again.'),
        });
    const runPreview = () => {
        if (!member) return;
        setError(null);
        send(route('settings.members.reassign.preview', member.id), { to }, (bulk) => setPreview(bulk.preview ?? null));
    };
    const apply = () => {
        if (!member || !preview) return;
        setError(null);
        send(route('settings.members.reassign', member.id), { to, items: preview.items }, close);
    };
    const name = people.find((p) => p.email === to)?.name ?? to;

    return (
        <Modal show={member !== null} onClose={close} maxWidth="lg">
            <div className="space-y-4 p-6">
                <DialogTitle className="text-heading-xl text-text">
                    {preview ? `Reassign ${issues(preview.items.length)} to ${name}` : `Reassign ${member?.name ?? ''}’s open issues?`}
                </DialogTitle>
                {preview ? (
                    <>
                        {preview.items.length === 0 && <p className="text-md text-muted">Nothing to move: every issue is skipped or already set.</p>}
                        <Skipped items={preview.skipped} heading="Skipped" />
                        <Skipped items={alreadySet(preview.unchanged)} heading="Already set" />
                    </>
                ) : (
                    <>
                        <p className="text-md text-text">
                            {member?.name} has {issues(member?.open_issues ?? 0)} open in projects you can edit.
                        </p>
                        <div>
                            <InputLabel htmlFor="reassign-to" value="Assign them to" />
                            <select id="reassign-to" value={to} className={`${selectClass} mt-1 block w-full`} onChange={(e) => setTo(e.target.value)}>
                                <option value="" disabled>
                                    Choose a member
                                </option>
                                {people.map((p) => (
                                    <option key={p.id} value={p.email}>
                                        {p.name} ({p.email})
                                    </option>
                                ))}
                            </select>
                        </div>
                    </>
                )}
                {error && (
                    <p role="alert" className="text-sm text-t-bad">
                        {error}
                    </p>
                )}
                <div className="flex flex-wrap justify-end gap-2">
                    <SecondaryButton onClick={close}>{preview ? 'Cancel' : 'Leave assigned'}</SecondaryButton>
                    {preview ? (
                        preview.items.length > 0 && (
                            <PrimaryButton disabled={busy} onClick={apply}>
                                Reassign
                            </PrimaryButton>
                        )
                    ) : (
                        <PrimaryButton disabled={busy || !to} onClick={runPreview}>
                            Preview
                        </PrimaryButton>
                    )}
                </div>
            </div>
        </Modal>
    );
}
