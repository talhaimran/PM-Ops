import Checkbox from '@/Components/Checkbox';
import DangerButton from '@/Components/DangerButton';
import EmptyState from '@/Components/EmptyState';
import FilterBar from '@/Components/FilterBar';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import { selectClass } from '@/Components/IssueFormModal';
import PrimaryButton from '@/Components/PrimaryButton';
import { ProjectHeader } from '@/Components/ProjectNav';
import SecondaryButton from '@/Components/SecondaryButton';
import SecretOnce from '@/Components/SecretOnce';
import TextInput from '@/Components/TextInput';
import { useWarningConfirm } from '@/Components/WarningConfirm';
import { type Filter, type FilterOptions, type SavedFilterItem } from '@/filters';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Project } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { Plus, Webhook } from 'lucide-react';
import { FormEvent, useEffect, useRef, useState } from 'react';

interface Hook {
    id: number;
    url: string;
    shown_url: string;
    events: string[];
    filter: Filter;
    filter_name: string | null;
    active: boolean;
    disabled_reason: 'failures' | 'filter_owner_left' | null;
    failure_count: number;
    rotated_at: string | null;
}

interface TestResult {
    webhook: number;
    status: string;
    code: number | null;
    error: string | null;
    duration_ms: number | null;
}

/** 7-R4's events, in the groups the form shows. */
const groups: [string, string][] = [
    ['Issues', 'issue.'],
    ['Comments', 'comment.'],
    ['Links', 'link.'],
    ['Attachments', 'attachment.'],
    ['Sprints', 'sprint.'],
    ['Versions', 'version.'],
];

const day = (iso: string) => new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short' });
const reasons = { failures: 'Off after repeated failures', filter_owner_left: 'Off: the filter’s owner can no longer see the project' };

/** Spec 7.14 (7-R20): a project's outgoing webhooks. Project Admins only; the secret is shown once, in a dialog. */
export default function Webhooks({
    project,
    webhooks,
    events,
    paused,
    limit,
    filter_options,
    saved_filters,
    excluded,
}: {
    project: Project;
    webhooks: Hook[];
    events: string[];
    paused: boolean;
    limit: number;
    filter_options: FilterOptions;
    saved_filters: SavedFilterItem[];
    excluded: string[];
}) {
    const { flash, billing, workspace } = usePage().props as unknown as {
        flash?: { secret?: { value: string; url: string } | null; webhookTest?: TestResult | null };
        billing?: { link: string | null } | null;
        workspace?: { role: string | null } | null;
    };
    const [editing, setEditing] = useState<Hook | 'new' | null>(null);
    const [secret, setSecret] = useState(flash?.secret ?? null);
    const [ask, confirmDialog] = useWarningConfirm();
    const form = useRef<HTMLElement>(null);

    useEffect(() => {
        if (flash?.secret) setSecret(flash.secret);
    }, [flash?.secret]);
    useEffect(() => {
        if (editing) form.current?.scrollIntoView({ block: 'nearest' });
    }, [editing]);

    const post = (name: string, hook: Hook) => router.post(route(name, [project.key, hook.id]), {}, { preserveScroll: true });
    const toggle = (hook: Hook) => router.patch(route('projects.webhooks.update', [project.key, hook.id]), { active: !hook.active }, { preserveScroll: true });

    return (
        <AuthenticatedLayout project={project} header={<ProjectHeader project={project} title="Webhooks" crumbs={[{ label: 'Project settings', href: route('projects.settings', project.key) }]} />}>
            <Head title={`${project.key} webhooks`} />

            <div className="max-w-4xl space-y-6 px-4 pb-10 md:px-8">
                <p className="text-md text-muted">
                    Send changes in {project.key} to another app. Each webhook gets a signed POST for the events you choose, retried for a day when the receiver is down, with a 30-day log.
                </p>

                {paused && (
                    <p role="status" className="rounded-card tint-warn p-4 text-sm">
                        Webhooks aren’t included in your plan. The ones below are paused and send nothing.{' '}
                        {workspace?.role === 'owner' && billing?.link && (
                            <a href={billing.link} target="_blank" rel="noopener noreferrer" className="underline">
                                Billing
                            </a>
                        )}
                    </p>
                )}

                {editing && (
                    <section ref={form} className="rounded-card bg-card p-5 shadow sm:p-6" aria-label={editing === 'new' ? 'New webhook' : 'Edit webhook'}>
                        <WebhookForm key={editing === 'new' ? 'new' : editing.id} project={project} hook={editing === 'new' ? null : editing} events={events} options={filter_options} saved={saved_filters} excluded={excluded} onClose={() => setEditing(null)} />
                    </section>
                )}

                <section className="rounded-card bg-card p-5 shadow sm:p-6">
                    <div className="flex items-center gap-3">
                        <h2 className="flex-1 text-lg text-text">Webhooks</h2>
                        <PrimaryButton onClick={() => setEditing('new')} disabled={webhooks.length >= limit}>
                            <Plus className="h-4 w-4" aria-hidden="true" />
                            Add webhook
                        </PrimaryButton>
                    </div>
                    {webhooks.length >= limit && <p className="mt-2 text-sm text-muted">{project.key} has {limit} webhooks, the most a project can have.</p>}
                    {webhooks.length === 0 ? (
                        <div className="mt-4">
                            <EmptyState icon={Webhook} title="No webhooks yet. Add one to send changes to another app." />
                        </div>
                    ) : (
                        <ul className="mt-3 divide-y divide-line">
                            {webhooks.map((hook) => (
                                <HookRow
                                    key={hook.id}
                                    project={project}
                                    hook={hook}
                                    paused={paused}
                                    onEdit={() => setEditing(hook)}
                                    onToggle={() => toggle(hook)}
                                    onTest={() => post('projects.webhooks.test', hook)}
                                    onRotate={() =>
                                        ask({
                                            title: `Make a new secret for ${hook.shown_url}?`,
                                            warnings: [{ text: 'The old secret stops working at once.', reason: 'Give the new one to the receiver, or it will reject the signatures.' }],
                                            confirmLabel: 'Make new secret',
                                            run: () => post('projects.webhooks.rotate', hook),
                                        })
                                    }
                                    onDelete={() =>
                                        ask({
                                            title: `Delete the webhook to ${hook.shown_url}?`,
                                            warnings: [{ text: 'Its delivery log is deleted with it.', reason: 'Sends still waiting to be retried are dropped. This cannot be undone.' }],
                                            confirmLabel: 'Delete webhook',
                                            run: () => router.delete(route('projects.webhooks.destroy', [project.key, hook.id]), { preserveScroll: true }),
                                        })
                                    }
                                    test={flash?.webhookTest?.webhook === hook.id ? (flash.webhookTest ?? null) : null}
                                />
                            ))}
                        </ul>
                    )}
                </section>
            </div>

            {confirmDialog}
            {secret && (
                <SecretOnce
                    title="Signing secret"
                    value={secret.value}
                    onClose={() => {
                        setSecret(null);
                        // Drop it from this history entry too, so Back doesn't show it again (PR 3 scan F1).
                        router.replace({ props: (props) => ({ ...props, flash: { ...(props.flash as object), secret: null } }), preserveScroll: true, preserveState: true });
                    }}
                    help={
                        <>
                            For {secret.url}. Each send carries <code className="rounded-ctl bg-card-2 px-1">X-Pm-Signature: sha256=…</code>, the HMAC-SHA256 of <code className="rounded-ctl bg-card-2 px-1">timestamp.body</code> with this secret.
                        </>
                    }
                />
            )}
        </AuthenticatedLayout>
    );
}

function HookRow({
    project,
    hook,
    paused,
    test,
    onEdit,
    onToggle,
    onTest,
    onRotate,
    onDelete,
}: {
    project: Project;
    hook: Hook;
    paused: boolean;
    test: TestResult | null;
    onEdit: () => void;
    onToggle: () => void;
    onTest: () => void;
    onRotate: () => void;
    onDelete: () => void;
}) {
    const { errors } = usePage().props as { errors: Record<string, string> };

    return (
        <li className="space-y-2 py-3">
            <div className="flex flex-wrap items-center gap-2">
                <span className="min-w-0 break-all text-md text-text">{hook.shown_url}</span>
                {paused ? <span className="rounded-pill px-2.5 text-xs tint-warn">Paused by plan</span> : hook.active ? <span className="rounded-pill px-2.5 text-xs tint-good">On</span> : <span className="rounded-pill bg-card-2 px-2.5 text-xs text-muted">Off</span>}
                {hook.filter_name ? <span className="rounded-pill bg-card-2 px-2.5 text-xs text-muted">Filter: {hook.filter_name}</span> : Object.keys(hook.filter).length > 0 && <span className="rounded-pill bg-card-2 px-2.5 text-xs text-muted">Filtered</span>}
            </div>
            <p className="text-sm text-muted">{hook.events.join(', ')}</p>
            <p className="text-sm text-muted">
                Secret set{hook.rotated_at && ` · rotated ${day(hook.rotated_at)}`}
                {!hook.active && hook.disabled_reason && ` · ${reasons[hook.disabled_reason]}`}
                {hook.active && hook.failure_count > 0 && ` · ${hook.failure_count} failed ${hook.failure_count === 1 ? 'send' : 'sends'} in a row`}
            </p>
            {test && (
                <p role="status" className={`rounded-ctl px-3 py-2 text-sm ${test.status === 'delivered' ? 'tint-good' : 'tint-bad'}`}>
                    Test event {test.status === 'delivered' ? 'delivered' : 'failed'}
                    {test.code !== null && ` (HTTP ${test.code})`}
                    {test.duration_ms !== null && ` in ${test.duration_ms} ms`}
                    {test.error && `: ${test.error}`}
                </p>
            )}
            <div className="flex flex-wrap gap-2">
                <SecondaryButton onClick={onEdit}>
                    Edit<span className="sr-only"> {hook.shown_url}</span>
                </SecondaryButton>
                <SecondaryButton onClick={onTest}>
                    Send test event<span className="sr-only"> to {hook.shown_url}</span>
                </SecondaryButton>
                <Link href={route('projects.webhooks.deliveries', [project.key, hook.id])} className="inline-flex h-control-h items-center rounded-ctl border border-line-2 bg-card px-4 text-md text-text hover:bg-card-2">
                    Delivery log<span className="sr-only"> for {hook.shown_url}</span>
                </Link>
                <SecondaryButton onClick={onToggle}>
                    {hook.active ? 'Turn off' : 'Turn on'}
                    <span className="sr-only"> {hook.shown_url}</span>
                </SecondaryButton>
                <SecondaryButton onClick={onRotate}>
                    Rotate secret<span className="sr-only"> for {hook.shown_url}</span>
                </SecondaryButton>
                <DangerButton onClick={onDelete}>
                    Delete<span className="sr-only"> {hook.shown_url}</span>
                </DangerButton>
            </div>
            <InputError message={errors.webhook} />
        </li>
    );
}

function WebhookForm({
    project,
    hook,
    events,
    options,
    saved,
    excluded,
    onClose,
}: {
    project: Project;
    hook: Hook | null;
    events: string[];
    options: FilterOptions;
    saved: SavedFilterItem[];
    excluded: string[];
    onClose: () => void;
}) {
    const form = useForm({
        url: hook?.url ?? '',
        events: hook?.events ?? events.filter((e) => e.startsWith('issue.')),
        filter: (hook?.filter ?? {}) as Filter,
        filter_name: hook?.filter_name ?? (null as string | null),
    });
    const { errors } = form;

    const toggle = (event: string) => form.setData('events', form.data.events.includes(event) ? form.data.events.filter((e) => e !== event) : [...form.data.events, event]);
    const submit = (e: FormEvent) => {
        e.preventDefault();
        // preserveState keeps this form (and any plan-limit or error message) in place; it closes only when the save went through.
        const visit = { preserveScroll: true, preserveState: true, onSuccess: onClose } as const;
        if (hook) form.patch(route('projects.webhooks.update', [project.key, hook.id]), visit);
        else form.post(route('projects.webhooks.store', project.key), visit);
    };

    return (
        <form onSubmit={submit} className="space-y-5">
            <h2 className="text-lg text-text">{hook ? 'Edit webhook' : 'New webhook'}</h2>
            <div>
                <InputLabel htmlFor="webhook-url" value="URL" />
                <TextInput id="webhook-url" type="url" className="mt-1 block w-full" value={form.data.url} onChange={(e) => form.setData('url', e.target.value)} placeholder="https://hooks.example.com/pm" autoComplete="off" isFocused />
                <InputError className="mt-1" message={errors.url} />
            </div>

            <fieldset>
                <legend className="text-md text-text">Events</legend>
                <div className="mt-2 grid gap-4 sm:grid-cols-2">
                    {groups.map(([label, prefix]) => (
                        <div key={label}>
                            <p className="text-sm text-muted">{label}</p>
                            {events
                                .filter((e) => e.startsWith(prefix))
                                .map((e) => (
                                    <label key={e} className="mt-1 flex items-center gap-2 text-md text-text">
                                        <Checkbox checked={form.data.events.includes(e)} onChange={() => toggle(e)} />
                                        {e}
                                    </label>
                                ))}
                        </div>
                    ))}
                </div>
                <InputError className="mt-1" message={errors.events} />
            </fieldset>

            <fieldset className="space-y-2">
                <legend className="text-md text-text">Only send for issues that match (optional)</legend>
                <FilterBar
                    filter={form.data.filter}
                    options={options}
                    exclude={excluded}
                    // Changing it by hand makes it no longer "the saved filter".
                    onChange={(next) => form.setData((d) => ({ ...d, filter: next, filter_name: null }))}
                    onClear={() => form.setData((d) => ({ ...d, filter: {}, filter_name: null }))}
                />
                {saved.length > 0 && (
                    <div className="flex flex-wrap items-center gap-2">
                        <label htmlFor="webhook-saved" className="text-sm text-muted">
                            Use a saved filter
                        </label>
                        <select
                            id="webhook-saved"
                            className={selectClass}
                            value=""
                            onChange={(e) => {
                                const item = saved.find((s) => s.id === Number(e.target.value));
                                if (item) form.setData((d) => ({ ...d, filter: item.filter, filter_name: item.name }));
                            }}
                        >
                            <option value="">Choose one</option>
                            {saved.map((s) => (
                                <option key={s.id} value={s.id}>
                                    {s.name}
                                </option>
                            ))}
                        </select>
                    </div>
                )}
                {form.data.filter_name && <p className="text-sm text-muted">From the saved filter “{form.data.filter_name}”, copied now; later changes to it don’t change this webhook.</p>}
                <p className="text-sm text-muted">Filters that depend on who is looking (me, watching, mentioned, text search) can’t be used here.</p>
                <InputError message={errors.filter} />
            </fieldset>

            <div className="flex flex-wrap items-center gap-2">
                <PrimaryButton disabled={form.processing}>{hook ? 'Save webhook' : 'Add webhook'}</PrimaryButton>
                <SecondaryButton onClick={onClose}>Cancel</SecondaryButton>
            </div>
        </form>
    );
}
