import CustomFieldInput from '@/Components/CustomFieldInput';
import VersionPicker from '@/Components/VersionPicker';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import { defaultsFor, isEmpty, keepValues, numberProblem, templateFor } from '@/customFields';
import { defaultType } from '@/issueTypes';
import { IssueOptions, PageProps } from '@/types';
import { useForm, usePage } from '@inertiajs/react';
import { FormEventHandler, useState } from 'react';

export const selectClass =
    'h-input-h rounded-ctl border-line-2 bg-card px-3 text-body text-text placeholder:text-faint hover:border-muted focus:border-primary focus:ring-0 pe-8';

// Inline field: looks like text until hovered or focused (the issue page's Details list).
export const inlineField = `${selectClass} w-full !border-transparent !bg-transparent hover:!bg-card-2 focus:!border-primary focus:!bg-bg disabled:hover:!bg-transparent`;

export default function IssueFormModal({
    show,
    onClose,
    projectKey,
    options,
    parent,
    parentLevel,
}: {
    show: boolean;
    onClose: () => void;
    projectKey: string;
    options: IssueOptions;
    parent?: string;
    /** The parent's level: a child takes the types one level below it. */
    parentLevel?: number;
}) {
    // A child takes the types one level below its parent; a new issue level 0 and up. The default is the server's (9-R3).
    const { issue_types, field_defs } = usePage<PageProps>().props;
    const types = issue_types.filter((t) => (parent ? t.level === (parentLevel ?? 0) - 1 : t.level >= 0));
    const startType = defaultType(types)?.name ?? '';
    const templates = Object.values(field_defs).map((d) => d.template);
    // 11-R19: the type's template fills the description; 11-R9: its fields start at their defaults.
    const [customFields, setCustomFields] = useState<Record<string, unknown>>(() => defaultsFor(field_defs[startType]?.fields ?? []));
    const [fieldError, setFieldError] = useState<string | null>(null);
    const form = useForm({
        title: '',
        description: templateFor('', templates, field_defs[startType]?.template ?? null),
        type: startType,
        priority: 'medium',
        status: options.statuses[0]?.name ?? '',
        assignee: '',
        group: '',
        labels: [] as string[],
        fix_versions: [] as string[],
        affects_versions: [] as string[],
        estimate: '',
        due_date: '',
        parent: parent ?? '',
    });

    const defs = field_defs[form.data.type]?.fields ?? [];
    const pickType = (name: string) => {
        form.setData((d) => ({ ...d, type: name, description: templateFor(d.description, templates, field_defs[name]?.template ?? null) }));
        setCustomFields((typed) => keepValues(typed, field_defs[name]?.fields ?? []));
        setFieldError(null);
    };

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        // The server's number rule, checked here too so the refusal comes before the request.
        const bad = defs.map((f) => (f.type === 'number' ? numberProblem(f.name, String(customFields[f.key] ?? '')) : null)).find(Boolean);
        setFieldError(bad ?? null);
        if (bad) return;
        form.transform((d) => ({
            ...d,
            assignee: d.assignee || null,
            group: d.group || null,
            estimate: d.estimate === '' ? null : Number(d.estimate),
            due_date: d.due_date || null,
            parent: d.parent || null,
            custom_fields: Object.fromEntries(defs.filter((f) => !isEmpty(customFields[f.key])).map((f) => [f.key, customFields[f.key]])),
        }));
        form.post(route('projects.issues.store', projectKey), {
            onSuccess: () => {
                form.reset();
                setCustomFields(defaultsFor(field_defs[startType]?.fields ?? []));
                onClose();
            },
        });
    };

    const toggleLabel = (name: string) =>
        form.setData(
            'labels',
            form.data.labels.includes(name)
                ? form.data.labels.filter((l) => l !== name)
                : [...form.data.labels, name],
        );

    const field = (label: string, name: string, input: React.ReactNode, error?: string) => (
        <div>
            <InputLabel htmlFor={name} value={label} />
            <div className="mt-1">{input}</div>
            <InputError className="mt-1" message={error} />
        </div>
    );

    return (
        <Modal show={show} onClose={onClose} maxWidth="2xl">
            <form onSubmit={submit} className="space-y-4 p-6">
                <h2 className="text-heading-2xl text-text">
                    {parent ?`New child issue of ${parent}` :`New issue in ${projectKey}`}
                </h2>

                {field(
                    'Title',
                    'title',
                    <TextInput
                        id="title"
                        className="block w-full"
                        value={form.data.title}
                        onChange={(e) => form.setData('title', e.target.value)}
                        isFocused
                        required
                    />,
                    form.errors.title,
                )}

                <div className="grid grid-cols-2 gap-4 sm:grid-cols-4">
                    {field(
                        'Type',
                        'type',
                        <select id="type" className={`${selectClass} w-full`} value={form.data.type} onChange={(e) => pickType(e.target.value)}>
                            {types.map((t) => (
                                <option key={t.name}>{t.name}</option>
                            ))}
                        </select>,
                        form.errors.type,
                    )}
                    {field(
                        'Priority',
                        'priority',
                        <select id="priority" className={`${selectClass} w-full`} value={form.data.priority} onChange={(e) => form.setData('priority', e.target.value)}>
                            {options.priorities.map((p) => (
                                <option key={p}>{p}</option>
                            ))}
                        </select>,
                        form.errors.priority,
                    )}
                    {field(
                        'Status',
                        'status',
                        <select id="status" className={`${selectClass} w-full`} value={form.data.status} onChange={(e) => form.setData('status', e.target.value)}>
                            {options.statuses.map((s) => (
                                <option key={s.name}>{s.name}</option>
                            ))}
                        </select>,
                        form.errors.status,
                    )}
                    {field(
                        'Assignee',
                        'assignee',
                        <select id="assignee" className={`${selectClass} w-full`} value={form.data.assignee} onChange={(e) => form.setData('assignee', e.target.value)}>
                            <option value="">Unassigned</option>
                            {options.members.map((m) => (
                                <option key={m.email} value={m.email}>
                                    {m.name}
                                </option>
                            ))}
                        </select>,
                        form.errors.assignee,
                    )}
                    {field(
                        'Team',
                        'group',
                        <select id="group" className={`${selectClass} w-full`} value={form.data.group} onChange={(e) => form.setData('group', e.target.value)}>
                            <option value="">No team</option>
                            {options.groups
                                .filter((g) => g.team)
                                .map((g) => (
                                    <option key={g.handle} value={g.handle}>
                                        {g.name}
                                    </option>
                                ))}
                        </select>,
                        form.errors.group,
                    )}
                </div>

                <div className="grid grid-cols-2 gap-4">
                    {field(
                        options.estimate_unit === 'hours' ? 'Estimate (hours)' : 'Story points',
                        'estimate',
                        <TextInput id="estimate" type="number" min={0} step={options.estimate_unit === 'hours' ? 0.5 : 1} className="block w-full" value={form.data.estimate} onChange={(e) => form.setData('estimate', e.target.value)} />,
                        form.errors.estimate,
                    )}
                    {field(
                        'Due date',
                        'due_date',
                        <TextInput id="due_date" type="date" className="block w-full" value={form.data.due_date} onChange={(e) => form.setData('due_date', e.target.value)} />,
                        form.errors.due_date,
                    )}
                </div>

                {options.labels.length > 0 && (
                    <fieldset>
                        <legend className="text-sm font-medium text-text">Labels</legend>
                        <div className="mt-1 flex flex-wrap gap-2">
                            {options.labels.map((l) => (
                                <label key={l.id} className="flex items-center gap-1 text-sm text-text">
                                    <input type="checkbox" className="rounded-ctl" checked={form.data.labels.includes(l.name)} onChange={() => toggleLabel(l.name)} />
                                    {l.name}
                                </label>
                            ))}
                        </div>
                        <InputError className="mt-1" message={form.errors.labels} />
                    </fieldset>
                )}

                {options.versions.length > 0 && (
                    <div className="grid gap-4 sm:grid-cols-2">
                        {(['fix_versions', 'affects_versions'] as const).map((k) => (
                            <fieldset key={k}>
                                <legend className="text-sm font-medium text-text">{k === 'fix_versions' ? 'Fix versions' : 'Affects versions'}</legend>
                                <VersionPicker label={k === 'fix_versions' ? 'Fix versions' : 'Affects versions'} options={options.versions} value={form.data[k]} onChange={(next) => form.setData(k, next)} />
                                <InputError className="mt-1" message={form.errors[k]} />
                            </fieldset>
                        ))}
                    </div>
                )}

                {defs.length > 0 && (
                    <fieldset className="grid gap-4 sm:grid-cols-2">
                        <legend className="sr-only">{form.data.type} fields</legend>
                        {defs.map((def) => (
                            <div key={`${form.data.type}-${def.key}`} className={def.type === 'long_text' || def.type === 'multi_select' ? 'sm:col-span-2' : undefined}>
                                <InputLabel htmlFor={`cf-${def.key}`} value={def.required ? `${def.name} (required)` : def.name} />
                                <div className="mt-1">
                                    <CustomFieldInput def={def} value={customFields[def.key]} members={options.members} id={`cf-${def.key}`} required={def.required && !['checkbox', 'multi_select'].includes(def.type)} onChange={(v) => setCustomFields((c) => ({ ...c, [def.key]: v }))} />
                                </div>
                                {def.help && <p className="mt-1 text-xs text-muted">{def.help}</p>}
                                <InputError className="mt-1" message={(form.errors as Record<string, string>)[`custom_fields.${def.key}`]} />
                            </div>
                        ))}
                    </fieldset>
                )}
                <InputError message={fieldError ?? (form.errors as Record<string, string>).custom_fields} />

                {field(
                    'Description (Markdown)',
                    'description',
                    <textarea id="description" rows={5} className={`${selectClass} w-full`} value={form.data.description} onChange={(e) => form.setData('description', e.target.value)} />,
                    form.errors.description,
                )}
                <InputError message={form.errors.parent} />

                <div className="flex justify-end gap-3">
                    <SecondaryButton onClick={onClose}>Cancel</SecondaryButton>
                    <PrimaryButton disabled={form.processing}>Create</PrimaryButton>
                </div>
            </form>
        </Modal>
    );
}
