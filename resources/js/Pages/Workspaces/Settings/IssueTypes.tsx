import Dropdown from '@/Components/Dropdown';
import InputError from '@/Components/InputError';
import { selectClass } from '@/Components/IssueFormModal';
import IssueTypeIcon, { typeIcons, typeTints } from '@/Components/IssueTypeIcon';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TypeFieldsEditor, { LibraryField } from '@/Components/TypeFieldsEditor';
import TextInput from '@/Components/TextInput';
import WarningConfirm from '@/Components/WarningConfirm';
import WorkspaceSettingsHeader from '@/Components/WorkspaceSettingsHeader';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, router } from '@inertiajs/react';
import { Ellipsis, Plus, SquareCheck } from 'lucide-react';
import type { FieldDef } from '@/types';
import { FormEvent, useState } from 'react';

interface TypeRow {
    id: number;
    name: string;
    key: string | null;
    level: number;
    icon: string;
    color: string;
    issues_count: number;
    fields: FieldDef[];
    description_template: string | null;
}

type Dialog = { kind: 'form'; type: TypeRow | null } | { kind: 'delete'; type: TypeRow } | null;

const levels = [
    { level: 2, label: 'Initiative level (2)', hint: 'Above epics. May sit in another project than the epics under it.' },
    { level: 1, label: 'Epic level (1)', hint: 'Groups stories, tasks and bugs.' },
    { level: 0, label: 'Standard level (0)', hint: 'The work itself. Shown on boards and sprints.' },
    { level: -1, label: 'Sub-task level (−1)', hint: 'Always under a parent one level up.' },
];
const plural = (n: number, word: string) => `${n} ${word}${n === 1 ? '' : 's'}`;
/** The first refusal among the fields these actions can fail on. */
const firstError = (e: Record<string, string>) => ['name', 'type', 'icon', 'color', 'level', 'preset'].map((k) => e[k]).find(Boolean);

/** Spec 7.6, 9-R5: the workspace's issue types. Name, icon and colour change freely; a level changes or a type goes only while no issue uses it. */
export default function IssueTypes({ types, icons, colors, library, presets }: { types: TypeRow[]; icons: string[]; colors: string[]; library: LibraryField[]; presets: { key: string; name: string; icon: string; added: boolean }[] }) {
    // 11-R9: the type whose fields tab is open.
    const [fieldsOf, setFieldsOf] = useState<number | null>(null);
    const [dialog, setDialog] = useState<Dialog>(null);
    const [form, setForm] = useState({ name: '', level: 0, icon: icons[0], color: colors[0] });
    const [processing, setProcessing] = useState(false);
    // The last refusal, cleared whenever a dialog opens or closes so it never shows in another one.
    const [error, setError] = useState<string | undefined>();

    const open = (d: NonNullable<Dialog>) => {
        setError(undefined);
        if (d.kind === 'form') setForm(d.type ? { name: d.type.name, level: d.type.level, icon: d.type.icon, color: d.type.color } : { name: '', level: 0, icon: 'FlaskConical', color: 'teal' });
        setDialog(d);
    };
    const close = () => {
        setError(undefined);
        setDialog(null);
    };
    const send = (method: 'post' | 'patch' | 'delete', url: string, data: Record<string, unknown> = {}) =>
        router.visit(url, {
            method,
            data: data as never,
            // A non-GET visit remounts the page by default, which drops the open dialog before a refusal can show in it.
            preserveState: true,
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => setProcessing(false),
            onSuccess: close,
            onError: (e) => setError(firstError(e)),
        });

    const editing = dialog?.kind === 'form' ? dialog.type : null;
    const locked = !!editing && editing.issues_count > 0;
    const submit = (e: FormEvent) => {
        e.preventDefault();
        send(editing ? 'patch' : 'post', editing ? route('issue-types.update', editing.id) : route('issue-types.store'), form);
    };

    return (
        <AuthenticatedLayout header={<WorkspaceSettingsHeader />}>
            <Head title="Issue types" />

            <div className="max-w-4xl space-y-6 px-4 pb-10 md:px-8">
                <section className="rounded-card bg-card p-5 shadow sm:p-6">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div className="min-w-0 flex-1 basis-64">
                            <h2 className="text-lg text-text">Issue types</h2>
                            <p className="mt-1 text-sm text-muted">
                                A type's level sets where it sits in the hierarchy: a parent is always one level above its child. Rename, re-icon and recolour any type; a level changes, or a type is deleted, only while no issue uses it.
                            </p>
                        </div>
                        <div className="flex flex-wrap gap-2">
                            {/* 11-R4: ready-made types with their catalog fields; gone once added. */}
                            {presets.filter((p) => !p.added).map((p) => {
                                const Icon = typeIcons[p.icon] ?? SquareCheck;
                                return (
                                    <SecondaryButton key={p.key} disabled={processing} onClick={() => send('post', route('issue-types.presets'), { preset: p.key })}>
                                        <Icon className="h-4 w-4" aria-hidden="true" />
                                        Add {p.name}
                                    </SecondaryButton>
                                );
                            })}
                            <PrimaryButton onClick={() => open({ kind: 'form', type: null })}>
                                <Plus className="me-1 h-4 w-4" aria-hidden="true" />
                                Add type
                            </PrimaryButton>
                        </div>
                    </div>
                    {!dialog && <InputError className="mt-3" message={error} />}

                    {levels.map(({ level, label, hint }) => {
                        const rows = types.filter((t) => t.level === level);
                        return (
                            <div key={level} className="mt-6">
                                <h3 className="text-md text-text">{label}</h3>
                                <p className="text-sm text-muted">{hint}</p>
                                {rows.length === 0 ? (
                                    <p className="mt-2 text-sm text-muted">No types at this level.</p>
                                ) : (
                                    <ul className="mt-2 divide-y divide-line">
                                        {rows.map((t) => (
                                            <li key={t.id} className="flex items-start gap-x-4 py-3">
                                                <div className="flex min-w-0 flex-1 flex-wrap items-center gap-x-4 gap-y-1">
                                                    <div className="flex min-w-0 flex-1 basis-48 items-center gap-2">
                                                        <IssueTypeIcon type={t.name} />
                                                        <span className="truncate text-text">{t.name}</span>
                                                    </div>
                                                    <span className="w-40 text-sm text-muted">Used by {plural(t.issues_count, 'issue')}</span>
                                                    <span className="w-24 text-sm text-muted">{plural(t.fields.length, 'field')}</span>
                                                </div>
                                                {/* Outside the wrapping group, so the right-aligned menu always opens on screen. */}
                                                <Dropdown>
                                                    <Dropdown.Trigger>
                                                        <button type="button" aria-label={`Actions for ${t.name}`} className="flex h-8 w-8 items-center justify-center rounded-ctl text-muted hover:bg-card-2">
                                                            <Ellipsis className="h-4 w-4" aria-hidden="true" />
                                                        </button>
                                                    </Dropdown.Trigger>
                                                    <Dropdown.Content>
                                                        <button type="button" className="block w-full px-4 py-2 text-start hover:bg-card-2" onClick={() => open({ kind: 'form', type: t })}>
                                                            Edit
                                                        </button>
                                                        <button type="button" className="block w-full px-4 py-2 text-start hover:bg-card-2" onClick={() => setFieldsOf(t.id)}>
                                                            Fields and template…
                                                        </button>
                                                        <button type="button" className="block w-full border-l-2 border-transparent px-4 py-2 text-start text-t-bad hover:border-c-bad hover:bg-card-2" onClick={() => open({ kind: 'delete', type: t })}>
                                                            Delete
                                                        </button>
                                                    </Dropdown.Content>
                                                </Dropdown>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </div>
                        );
                    })}
                </section>
            </div>

            <Modal show={dialog?.kind === 'form'} onClose={close} maxWidth="lg">
                <form onSubmit={submit} className="space-y-4 p-6">
                    <h2 className="text-heading-2xl text-text">{editing ? `Edit ${editing.name}` : 'Add an issue type'}</h2>
                    <div>
                        <label htmlFor="type-name" className="text-sm text-muted">
                            Name
                        </label>
                        <TextInput id="type-name" className="mt-1 block w-full" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} isFocused required maxLength={40} />
                    </div>
                    <div>
                        <label htmlFor="type-level" className="text-sm text-muted">
                            Level
                        </label>
                        <select id="type-level" className={`${selectClass} mt-1 block w-full`} value={form.level} disabled={locked} aria-describedby={locked ? 'type-level-why' : undefined} onChange={(e) => setForm({ ...form, level: Number(e.target.value) })}>
                            {levels.map((l) => (
                                <option key={l.level} value={l.level}>
                                    {l.label}
                                </option>
                            ))}
                        </select>
                        {locked && (
                            <p id="type-level-why" className="mt-1 text-sm text-muted">
                                {plural(editing.issues_count, 'issue')} use{editing.issues_count === 1 ? 's' : ''} this type, so its level can't change. Move them to another type first.
                            </p>
                        )}
                    </div>
                    <fieldset>
                        <legend className="text-sm text-muted">Icon</legend>
                        <div role="radiogroup" aria-label="Icon" className="mt-1 grid grid-cols-4 gap-2 sm:grid-cols-8">
                            {icons.map((name) => {
                                const Icon = typeIcons[name] ?? SquareCheck;
                                return (
                                    <label key={name} title={name} className={`flex h-control-h cursor-pointer items-center justify-center rounded-ctl border ${form.icon === name ? 'border-primary bg-card-2' : 'border-line-2'}`}>
                                        <input type="radio" name="icon" className="sr-only" aria-label={name} checked={form.icon === name} onChange={() => setForm({ ...form, icon: name })} />
                                        <Icon className="h-4 w-4" aria-hidden="true" />
                                    </label>
                                );
                            })}
                        </div>
                    </fieldset>
                    <fieldset>
                        <legend className="text-sm text-muted">Colour</legend>
                        <div role="radiogroup" aria-label="Colour" className="mt-1 flex flex-wrap gap-2">
                            {colors.map((c) => (
                                <label key={c} className={`flex h-control-h cursor-pointer items-center gap-2 rounded-ctl border px-3 text-sm ${form.color === c ? 'border-primary' : 'border-line-2'}`}>
                                    <input type="radio" name="color" className="sr-only" checked={form.color === c} onChange={() => setForm({ ...form, color: c })} />
                                    <span aria-hidden="true" className={`h-3 w-3 rounded-pill ${typeTints[c]}`} />
                                    {c}
                                </label>
                            ))}
                        </div>
                    </fieldset>
                    <div className="flex items-center gap-2 text-sm text-muted">
                        Preview
                        <span className={`inline-flex h-5 w-5 items-center justify-center rounded-xs ${typeTints[form.color]}`}>
                            {(() => {
                                const Icon = typeIcons[form.icon] ?? SquareCheck;
                                return <Icon className="h-3.5 w-3.5" aria-hidden="true" />;
                            })()}
                        </span>
                        <span className="text-text">{form.name.trim() || 'New type'}</span>
                    </div>
                    <InputError message={error} />
                    <div className="flex justify-end gap-2">
                        <SecondaryButton onClick={close}>Cancel</SecondaryButton>
                        <PrimaryButton disabled={processing}>{editing ? 'Save' : 'Add type'}</PrimaryButton>
                    </div>
                </form>
            </Modal>

            <TypeFieldsEditor type={types.find((t) => t.id === fieldsOf) ?? null} library={library} onClose={() => setFieldsOf(null)} />

            <WarningConfirm
                open={dialog?.kind === 'delete'}
                title={`Delete ${dialog?.kind === 'delete' ? dialog.type.name : ''}?`}
                warnings={[
                    dialog?.kind === 'delete' && dialog.type.issues_count > 0
                        ? { text: `Used by ${plural(dialog.type.issues_count, 'issue')}.`, reason: 'Rename it instead, or move those issues to another type first.' }
                        : { text: 'No issue uses it.' },
                    { text: "A deleted type can't be brought back." },
                ]}
                confirmLabel="Delete type"
                processing={processing}
                onCancel={close}
                onConfirm={() => dialog?.kind === 'delete' && send('delete', route('issue-types.destroy', dialog.type.id))}
            >
                <InputError message={error} />
            </WarningConfirm>
        </AuthenticatedLayout>
    );
}
