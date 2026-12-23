import Checkbox from '@/Components/Checkbox';
import EmptyState from '@/Components/EmptyState';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import { selectClass } from '@/Components/IssueFormModal';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import WarningConfirm from '@/Components/WarningConfirm';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { Plus, UserCog } from 'lucide-react';
import { FormEvent, useState } from 'react';

interface Role {
    id: number;
    name: string;
    instructions: string;
    allowed_tools: string[];
    apply_mode: 'propose' | 'apply';
    builtin: boolean;
}

const small = 'inline-flex h-control-h-sm items-center rounded-ctl px-2.5 text-sm text-text hover:bg-card-2 disabled:opacity-50';
const toolHints: Record<string, string> = {
    read_issue: 'Read an issue, its links and comments',
    search_issues: 'Search issues by title or key',
    propose_fields: 'Propose new field values',
    propose_child_issue: 'Propose a child issue',
    propose_link: 'Propose a link to another issue',
    read_version: 'Read a version’s Done issues, for release notes',
};

/** Settings → Agents → Roles (B-R16): what an in-app run is told and which tools it may use. Built-in roles only have the apply switch. */
export default function AgentRoles({ roles, tools }: { roles: Role[]; tools: string[] }) {
    const [editing, setEditing] = useState<Role | 'new' | null>(null);
    const [deleting, setDeleting] = useState<Role | null>(null);
    const apply = (r: Role, on: boolean) => router.patch(route('agents.roles.apply', r.id), { apply_mode: on ? 'apply' : 'propose' }, { preserveScroll: true });

    return (
        <AuthenticatedLayout header={<h1 className="text-display text-text">Agent roles</h1>}>
            <Head title="Agent roles" />

            <div className="max-w-5xl space-y-6 px-4 pb-10 md:px-8">
                <section className="rounded-card bg-card p-5 shadow sm:p-6">
                    <div className="flex flex-wrap items-center gap-3">
                        <div className="min-w-0 flex-1">
                            <h2 className="text-lg text-text">Roles</h2>
                            <p className="mt-1 text-sm text-muted">
                                A role gives an in-app run its instructions and the tools it may use. A run only proposes changes for a person to review, unless its role applies them directly.{' '}
                                <Link href={route('agents.index')} className="text-primary underline">
                                    Back to agents
                                </Link>
                            </p>
                        </div>
                        <PrimaryButton onClick={() => setEditing('new')}>
                            <Plus className="h-4 w-4" aria-hidden="true" />
                            New role
                        </PrimaryButton>
                    </div>

                    {roles.every((r) => r.builtin) && (
                        <div className="mt-4">
                            <EmptyState icon={UserCog} title="No custom roles yet. Add one to give runs your own instructions and a narrower set of tools." />
                        </div>
                    )}

                    {/* relative: see AgentTable in Pages/Agents/Index.tsx. */}
                    <div className="relative mt-4 overflow-x-auto">
                        <table className="min-w-full text-left text-md">
                            <thead className="border-b border-line text-xs text-muted">
                                <tr>
                                    {['Role', 'Tools', 'Apply directly', ''].map((h, i) => (
                                        <th key={i} scope="col" className={`px-3 py-2 font-normal ${h === 'Tools' ? 'hidden sm:table-cell' : ''}`}>
                                            {h || <span className="sr-only">Actions</span>}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-line">
                                {roles.map((r) => (
                                    <tr key={r.id} className="align-top">
                                        <td className="min-w-[12rem] px-3 py-2">
                                            <span className="text-text">{r.name}</span>
                                            {r.builtin && <span className="ml-2 inline-flex h-pill-h items-center rounded-pill px-2.5 text-xs font-semibold tint-slate">Built in</span>}
                                            <div className="mt-0.5 line-clamp-2 text-sm text-muted">{r.instructions}</div>
                                            {/* On phones the Tools column is hidden so the switch stays in view; the tools show here. */}
                                            <div className="mt-1 break-words text-xs text-muted sm:hidden">{r.allowed_tools.join(', ')}</div>
                                        </td>
                                        <td className="hidden px-3 py-2 text-sm text-text sm:table-cell">{r.allowed_tools.join(', ')}</td>
                                        <td className="px-3 py-2">
                                            <label className="flex min-h-control-h-sm items-center gap-2 text-sm text-text">
                                                <Checkbox checked={r.apply_mode === 'apply'} onChange={(e) => apply(r, e.target.checked)} aria-label={`Apply changes directly for ${r.name}`} />
                                                {r.apply_mode === 'apply' ? 'Applies' : 'Proposes'}
                                            </label>
                                        </td>
                                        <td className="px-3 py-2">
                                            {!r.builtin && (
                                                <div className="flex justify-end gap-1">
                                                    <button type="button" className={small} onClick={() => setEditing(r)}>
                                                        Edit<span className="sr-only"> {r.name}</span>
                                                    </button>
                                                    <button type="button" className={`${small} text-t-bad`} onClick={() => setDeleting(r)}>
                                                        Delete<span className="sr-only"> {r.name}</span>
                                                    </button>
                                                </div>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <p className="mt-3 text-sm text-muted">
                        Applying directly lets a run change issues as its agent, as it proposes each one, when the agent has write access.
                    </p>
                </section>
            </div>

            <RoleForm key={editing === null ? 'closed' : editing === 'new' ? 'new' : editing.id} role={editing} tools={tools} onClose={() => setEditing(null)} />

            <WarningConfirm
                open={deleting !== null}
                title={`Delete ${deleting?.name ?? ''}?`}
                warnings={[{ text: 'Runs already made in this role stay, with its name.' }, { text: 'A run in this role that has not started yet stops with an error.' }]}
                confirmLabel="Delete role"
                onCancel={() => setDeleting(null)}
                onConfirm={() => deleting && router.delete(route('agents.roles.destroy', deleting.id), { preserveScroll: true, onFinish: () => setDeleting(null) })}
            />
        </AuthenticatedLayout>
    );
}

function RoleForm({ role, tools, onClose }: { role: Role | 'new' | null; tools: string[]; onClose: () => void }) {
    const existing = role && role !== 'new' ? role : null;
    const form = useForm({
        name: existing?.name ?? '',
        instructions: existing?.instructions ?? '',
        allowed_tools: existing?.allowed_tools ?? ([...tools] as string[]),
        apply_mode: 'propose',
    });
    const toggle = (t: string) => form.setData('allowed_tools', form.data.allowed_tools.includes(t) ? form.data.allowed_tools.filter((x) => x !== t) : [...form.data.allowed_tools, t]);
    const submit = (e: FormEvent) => {
        e.preventDefault();
        const options = { preserveScroll: true, onSuccess: onClose };
        existing ? form.patch(route('agents.roles.update', existing.id), options) : form.post(route('agents.roles.store'), options);
    };
    const toolError = Object.entries(form.errors).find(([k]) => k.startsWith('allowed_tools'))?.[1];

    return (
        <Modal show={role !== null} onClose={onClose} maxWidth="lg">
            <form onSubmit={submit} className="space-y-4 p-6">
                <h2 className="text-lg text-text">{existing ? `Edit ${existing.name}` : 'New role'}</h2>
                <div>
                    <InputLabel htmlFor="role-name" value="Name" />
                    <TextInput id="role-name" className="mt-1 block w-full" maxLength={60} value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} required isFocused />
                    <InputError className="mt-1" message={form.errors.name} />
                </div>
                <div>
                    <InputLabel htmlFor="role-instructions" value="Instructions" />
                    <textarea
                        id="role-instructions"
                        rows={6}
                        maxLength={4000}
                        required
                        className={`${selectClass} mt-1 block h-auto w-full py-2`}
                        value={form.data.instructions}
                        onChange={(e) => form.setData('instructions', e.target.value)}
                    />
                    <p className="mt-1 text-sm text-muted">{form.data.instructions.length.toLocaleString()} of 4,000 characters. Sent to the AI provider with the issue.</p>
                    <InputError className="mt-1" message={form.errors.instructions} />
                </div>
                <fieldset>
                    <legend className="text-sm font-medium text-text">Tools</legend>
                    <div className="mt-1 space-y-1">
                        {tools.map((t) => (
                            <label key={t} className="flex min-h-control-h-sm items-start gap-2 text-sm text-text">
                                <Checkbox className="mt-0.5" checked={form.data.allowed_tools.includes(t)} onChange={() => toggle(t)} />
                                <span>
                                    <span className="font-mono">{t}</span>
                                    <span className="block text-muted">{toolHints[t]}</span>
                                </span>
                            </label>
                        ))}
                    </div>
                    <InputError className="mt-1" message={toolError} />
                </fieldset>
                {!existing && (
                    <label className="flex min-h-control-h-sm items-start gap-2 text-sm text-text">
                        <Checkbox className="mt-0.5" checked={form.data.apply_mode === 'apply'} onChange={(e) => form.setData('apply_mode', e.target.checked ? 'apply' : 'propose')} />
                        <span>
                            Apply changes directly
                            <span className="block text-muted">Off: runs in this role only propose, and a person reviews.</span>
                        </span>
                    </label>
                )}
                <div className="flex justify-end gap-2">
                    <SecondaryButton onClick={onClose}>Cancel</SecondaryButton>
                    <PrimaryButton disabled={form.processing}>{existing ? 'Save changes' : 'Create role'}</PrimaryButton>
                </div>
            </form>
        </Modal>
    );
}
