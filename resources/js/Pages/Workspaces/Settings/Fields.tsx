import Dropdown from '@/Components/Dropdown';
import EmptyState from '@/Components/EmptyState';
import InputError from '@/Components/InputError';
import { selectClass } from '@/Components/IssueFormModal';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import WarningConfirm from '@/Components/WarningConfirm';
import WorkspaceSettingsHeader from '@/Components/WorkspaceSettingsHeader';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import type { FieldKind } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { ArrowDown, ArrowUp, Ellipsis, ListPlus, Plus, X } from 'lucide-react';
import { FormEvent, useState } from 'react';

interface FieldRow {
    id: number;
    key: string;
    name: string;
    type: FieldKind;
    options: { id: number; name: string }[] | null;
    help: string | null;
    catalog: boolean;
    group: string | null;
    archived: boolean;
    usage: { issues: number; projects: number; hidden: boolean };
    types: string[];
    can_edit: boolean;
}
interface Limits {
    own: number;
    cap: number;
    catalog_only: boolean;
    enabled: number;
    enabled_max: number | null;
}
type Option = { id?: number; name: string };
type Dialog = { kind: 'form'; field: FieldRow | null } | { kind: 'delete'; field: FieldRow } | { kind: 'similar'; message: string; back: Dialog; run: () => void } | null;

// Mirrors App\Enums\FieldType (the kinds, in the order the form offers them).
const kinds: [FieldKind, string][] = [
    ['short_text', 'Short text'],
    ['long_text', 'Long text (Markdown)'],
    ['number', 'Number'],
    ['date', 'Date'],
    ['select', 'Select (one of a list)'],
    ['multi_select', 'Multi-select (several of a list)'],
    ['user', 'Person'],
    ['checkbox', 'Checkbox'],
    ['url', 'Link'],
];
const kindLabel = (t: FieldKind) => kinds.find(([k]) => k === t)?.[1].replace(/ \(.*\)/, '') ?? t;
const plural = (n: number, word: string) => `${n} ${word}${n === 1 ? '' : 's'}`;
const firstError = (e: Record<string, string>) => ['name', 'type', 'options', 'help', 'field'].map((k) => e[k]).find(Boolean);

/** "Used by 412 issues in 3 projects": only what the viewer can see; `hidden` says there is more, never where. */
const usageText = ({ issues, projects, hidden }: FieldRow['usage']) =>
    issues === 0 && !hidden ? 'Not used yet' : issues === 0 ? "Used in projects you can't see" : `Used by ${plural(issues, 'issue')} in ${plural(projects, 'project')}${hidden ? ", and others in projects you can't see" : ''}`;

/** Spec 7.6, 11-R5: the workspace's field library. Types bundle these on Settings → Issue types. */
export default function Fields({ fields, limits, read_only }: { fields: FieldRow[]; limits: Limits; read_only: boolean }) {
    const [dialog, setDialog] = useState<Dialog>(null);
    const [form, setForm] = useState({ name: '', type: 'short_text' as FieldKind, help: '', options: [] as Option[] });
    const [processing, setProcessing] = useState(false);
    const [error, setError] = useState<string | undefined>();
    // 11-R8: an option still in use is refused with a link to the issues holding it.
    const [link, setLink] = useState<string | undefined>();

    const open = (d: NonNullable<Dialog>) => {
        setError(undefined);
        setLink(undefined);
        if (d.kind === 'form') {
            const f = d.field;
            setForm(f ? { name: f.name, type: f.type, help: f.help ?? '', options: (f.options ?? []).map((o) => ({ ...o })) } : { name: '', type: 'short_text', help: '', options: [] });
        }
        setDialog(d);
    };
    const close = () => {
        setError(undefined);
        setLink(undefined);
        setDialog(null);
    };
    // A refusal keeps the dialog open (preserveState), where it shows; field_similar becomes its own confirm.
    const send = (method: 'post' | 'patch' | 'delete', url: string, data: Record<string, unknown> = {}) =>
        router.visit(url, {
            method,
            data: data as never,
            preserveState: true,
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => setProcessing(false),
            onSuccess: close,
            onError: (e) => {
                if (e.field_similar) {
                    const back = dialog;
                    // Back to the form first, so a later refusal shows there.
                    setDialog({ kind: 'similar', message: e.field_similar, back, run: () => { setDialog(back); send(method, url, { ...data, confirm: true }); } });
                }
                else if (!e.plan_limit) (setError(firstError(e)), setLink(e.options && e.options_link ? e.options_link : undefined));
                else close();
            },
        });

    const editing = dialog?.kind === 'form' ? dialog.field : null;
    const hasOptions = form.type === 'select' || form.type === 'multi_select';
    const submit = (e: FormEvent) => {
        e.preventDefault();
        const options = hasOptions ? form.options.filter((o) => o.name.trim() !== '').map((o) => (o.id ? { id: o.id, name: o.name } : o.name)) : undefined;
        const data = { name: form.name, help: form.help, ...(hasOptions ? { options } : {}), ...(editing ? {} : { type: form.type }) };
        send(editing ? 'patch' : 'post', editing ? route('fields.update', editing.id) : route('fields.store'), data);
    };
    const setOption = (i: number, patch: Partial<Option>) => setForm({ ...form, options: form.options.map((o, j) => (j === i ? { ...o, ...patch } : o)) });
    const moveOption = (i: number, by: number) => {
        const next = [...form.options];
        [next[i], next[i + by]] = [next[i + by], next[i]];
        setForm({ ...form, options: next });
    };

    const live = fields.filter((f) => !f.archived);
    const own = live.filter((f) => !f.catalog);
    const groups = [...new Set(live.filter((f) => f.catalog).map((f) => f.group ?? 'Other'))];
    const archived = fields.filter((f) => f.archived);

    const rowFor = (f: FieldRow) => (
        <li key={f.id} className="flex items-start gap-x-4 py-3">
            <div className="min-w-0 flex-1">
                <div className="flex flex-wrap items-baseline gap-x-2">
                    <span className="text-text">{f.name}</span>
                    <span className="text-sm text-muted">{kindLabel(f.type)}</span>
                </div>
                <p className="text-sm text-muted">
                    {usageText(f.usage)}
                    {f.types.length > 0 ? ` · On ${f.types.join(', ')}` : f.archived ? '' : ' · Not on any type yet'}
                </p>
                {f.help && <p className="mt-0.5 text-sm text-muted">{f.help}</p>}
            </div>
            {f.can_edit ? (
                <Dropdown>
                    <Dropdown.Trigger>
                        <button type="button" aria-label={`Actions for ${f.name}`} className="flex h-8 w-8 items-center justify-center rounded-ctl text-muted hover:bg-card-2">
                            <Ellipsis className="h-4 w-4" aria-hidden="true" />
                        </button>
                    </Dropdown.Trigger>
                    <Dropdown.Content>
                        {!f.archived && (
                            <button type="button" className="block w-full px-4 py-2 text-start hover:bg-card-2" onClick={() => open({ kind: 'form', field: f })}>
                                Edit
                            </button>
                        )}
                        <button type="button" className="block w-full px-4 py-2 text-start hover:bg-card-2" onClick={() => send('post', route(f.archived ? 'fields.restore' : 'fields.archive', f.id))}>
                            {f.archived ? 'Restore' : 'Archive'}
                        </button>
                        {!f.catalog && (
                            <button type="button" className="block w-full border-l-2 border-transparent px-4 py-2 text-start text-t-bad hover:border-c-bad hover:bg-card-2" onClick={() => open({ kind: 'delete', field: f })}>
                                Delete
                            </button>
                        )}
                    </Dropdown.Content>
                </Dropdown>
            ) : (
                <span className="text-sm text-muted" title={read_only ? undefined : 'Ask a workspace Admin to change it'}>
                    {read_only ? 'Read-only' : 'Admins only'}
                </span>
            )}
        </li>
    );

    return (
        <AuthenticatedLayout header={<WorkspaceSettingsHeader />}>
            <Head title="Fields" />

            <div className="max-w-4xl space-y-6 px-4 pb-10 md:px-8">
                <section className="rounded-card bg-card p-5 shadow sm:p-6">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div className="min-w-0 flex-1 basis-64">
                            <h2 className="text-lg text-text">Fields</h2>
                            <p className="mt-1 text-sm text-muted">
                                Fields are shared by the whole workspace. A field shows on an issue only after an issue type includes it (Settings → Issue types). Archive hides a field and keeps its values.
                            </p>
                            {read_only && <p className="mt-1 text-sm text-text">This workspace is read-only. Fields can be read, not changed.</p>}
                            <p className="mt-1 text-sm text-muted">
                                {limits.catalog_only
                                    ? 'Your plan includes the predefined catalog only.'
                                    : `${plural(limits.own, 'own field')} of ${limits.cap}.`}
                                {limits.enabled_max !== null && ` ${limits.enabled} of ${limits.enabled_max} catalog fields on.`}
                            </p>
                        </div>
                        {!read_only && (
                            <PrimaryButton onClick={() => open({ kind: 'form', field: null })}>
                                <Plus className="me-1 h-4 w-4" aria-hidden="true" />
                                Add field
                            </PrimaryButton>
                        )}
                    </div>
                    {!dialog && <InputError className="mt-3" message={error} />}

                    <div className="mt-6">
                        <h3 className="text-md text-text">Your fields</h3>
                        {own.length === 0 ? (
                            <div className="mt-2">
                                <EmptyState compact title="No fields of your own yet." hint="Add one, or turn on a catalog field below." />
                            </div>
                        ) : (
                            <ul className="mt-2 divide-y divide-line">{own.map(rowFor)}</ul>
                        )}
                    </div>

                    {groups.map((g) => (
                        <div key={g} className="mt-6">
                            <h3 className="text-md text-text">{g} catalog</h3>
                            <ul className="mt-2 divide-y divide-line">{live.filter((f) => f.catalog && (f.group ?? 'Other') === g).map(rowFor)}</ul>
                        </div>
                    ))}

                    {archived.length > 0 && (
                        <div className="mt-6">
                            <h3 className="text-md text-text">Archived</h3>
                            <ul className="mt-2 divide-y divide-line">{archived.map(rowFor)}</ul>
                        </div>
                    )}
                </section>
            </div>

            <Modal show={dialog?.kind === 'form'} onClose={close} maxWidth="lg">
                <form onSubmit={submit} className="space-y-4 p-6">
                    <h2 className="text-heading-2xl text-text">{editing ? `Edit ${editing.name}` : 'Add a field'}</h2>
                    <div>
                        <label htmlFor="field-name" className="text-sm text-muted">
                            Name
                        </label>
                        <TextInput id="field-name" className="mt-1 block w-full" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} isFocused required maxLength={40} />
                    </div>
                    <div>
                        <label htmlFor="field-type" className="text-sm text-muted">
                            Kind
                        </label>
                        <select id="field-type" className={`${selectClass} mt-1 block w-full`} value={form.type} disabled={!!editing} aria-describedby={editing ? 'field-type-why' : undefined} onChange={(e) => setForm({ ...form, type: e.target.value as FieldKind })}>
                            {kinds.map(([k, label]) => (
                                <option key={k} value={k}>
                                    {label}
                                </option>
                            ))}
                        </select>
                        {editing && (
                            <p id="field-type-why" className="mt-1 text-sm text-muted">
                                A field's kind can't change. Make a new field instead.
                            </p>
                        )}
                    </div>
                    {hasOptions && (
                        <fieldset>
                            <legend className="text-sm text-muted">Options, in the order they are listed</legend>
                            <ul className="mt-1 space-y-2">
                                {form.options.map((o, i) => (
                                    <li key={o.id ?? `new-${i}`} className="flex items-center gap-1">
                                        <TextInput aria-label={`Option ${i + 1}`} autoFocus={o.id === undefined && o.name === ''} className="min-w-0 flex-1" value={o.name} maxLength={60} onChange={(e) => setOption(i, { name: e.target.value })} />
                                        <button type="button" aria-label={`Move ${o.name || 'option'} up`} disabled={i === 0} className="flex h-8 w-8 items-center justify-center rounded-ctl text-muted enabled:hover:bg-card-2 disabled:opacity-40" onClick={() => moveOption(i, -1)}>
                                            <ArrowUp className="h-4 w-4" aria-hidden="true" />
                                        </button>
                                        <button type="button" aria-label={`Move ${o.name || 'option'} down`} disabled={i === form.options.length - 1} className="flex h-8 w-8 items-center justify-center rounded-ctl text-muted enabled:hover:bg-card-2 disabled:opacity-40" onClick={() => moveOption(i, 1)}>
                                            <ArrowDown className="h-4 w-4" aria-hidden="true" />
                                        </button>
                                        <button type="button" aria-label={`Remove ${o.name || 'option'}`} className="flex h-8 w-8 items-center justify-center rounded-ctl text-muted hover:bg-card-2" onClick={() => setForm({ ...form, options: form.options.filter((_, j) => j !== i) })}>
                                            <X className="h-4 w-4" aria-hidden="true" />
                                        </button>
                                    </li>
                                ))}
                            </ul>
                            <SecondaryButton className="mt-2" onClick={() => setForm({ ...form, options: [...form.options, { name: '' }] })}>
                                <ListPlus className="me-1 h-4 w-4" aria-hidden="true" />
                                Add option
                            </SecondaryButton>
                            <p className="mt-1 text-sm text-muted">Renaming an option keeps every value. An option still in use can't be removed.</p>
                        </fieldset>
                    )}
                    <div>
                        <label htmlFor="field-help" className="text-sm text-muted">
                            Help (shown to people and agents, optional)
                        </label>
                        <TextInput id="field-help" className="mt-1 block w-full" value={form.help} onChange={(e) => setForm({ ...form, help: e.target.value })} maxLength={500} />
                    </div>
                    <InputError message={error} />
                    {link && (
                        <Link href={link} className="block text-sm text-primary hover:underline">
                            See the issues
                        </Link>
                    )}
                    <div className="flex justify-end gap-2">
                        <SecondaryButton onClick={close}>Cancel</SecondaryButton>
                        <PrimaryButton disabled={processing}>{editing ? 'Save' : 'Add field'}</PrimaryButton>
                    </div>
                </form>
            </Modal>

            <WarningConfirm
                open={dialog?.kind === 'similar'}
                title="Similar field"
                warnings={[{ text: dialog?.kind === 'similar' ? dialog.message : '' }]}
                confirmLabel="Continue"
                processing={processing}
                onCancel={() => setDialog(dialog?.kind === 'similar' ? dialog.back : null)}
                onConfirm={() => dialog?.kind === 'similar' && dialog.run()}
            />

            <WarningConfirm
                open={dialog?.kind === 'delete'}
                title={`Delete ${dialog?.kind === 'delete' ? dialog.field.name : ''}?`}
                warnings={[
                    dialog?.kind === 'delete' && dialog.field.usage.issues + (dialog.field.usage.hidden ? 1 : 0) > 0
                        ? { text: usageText(dialog.field.usage) + '.', reason: "A field with values can't be deleted. Archive it instead, or clear the values first." }
                        : { text: 'No issue has a value for it.' },
                    { text: "A deleted field can't be brought back, and it comes off every type." },
                ]}
                confirmLabel="Delete field"
                processing={processing}
                onCancel={close}
                onConfirm={() => dialog?.kind === 'delete' && send('delete', route('fields.destroy', dialog.field.id))}
            >
                <InputError message={error} />
            </WarningConfirm>
        </AuthenticatedLayout>
    );
}
