import DangerButton from '@/Components/DangerButton';
import CustomFieldInput from '@/Components/CustomFieldInput';
import { selectClass } from '@/Components/IssueFormModal';
import { isEmpty } from '@/customFields';
import type { PageProps } from '@/types';
import { moveQuestions } from '@/board';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import WarningConfirm from '@/Components/WarningConfirm';
import { Filter, FilterOptions } from '@/filters';
import { DialogTitle } from '@headlessui/react';
import { router, usePage } from '@inertiajs/react';
import { X } from 'lucide-react';
import { PropsWithChildren, useState } from 'react';

/** `cf:<key>` is one custom field (11-R16): Set a value or Clear it. */
type Field = `cf:${string}` | 'status' | 'assignee' | 'group' | 'priority' | 'labels_add' | 'labels_remove' | 'fix_versions_add' | 'fix_versions_remove' | 'affects_versions_add' | 'affects_versions_remove' | 'sprint' | 'estimate' | 'delete';
type Skip = { key: string; reason: string };
export type Preview = { items: { key: string; version: number }[]; skipped: Skip[]; unchanged: string[]; warned: { key: string; code: 'confirm' | 'wip_limit'; message: string }[] };
export type Bulk = { preview?: Preview; result?: { applied: string[]; skipped: Skip[]; unchanged: string[] } };

const FIELDS: { value: Field; label: string; noun: string }[] = [
    { value: 'status', label: 'Status', noun: 'status' },
    { value: 'assignee', label: 'Assignee', noun: 'assignee' },
    { value: 'group', label: 'Team', noun: 'team' },
    { value: 'priority', label: 'Priority', noun: 'priority' },
    { value: 'labels_add', label: 'Add label', noun: 'labels' },
    { value: 'labels_remove', label: 'Remove label', noun: 'labels' },
    { value: 'fix_versions_add', label: 'Add fix version', noun: 'fix versions' },
    { value: 'fix_versions_remove', label: 'Remove fix version', noun: 'fix versions' },
    { value: 'affects_versions_add', label: 'Add affects version', noun: 'affects versions' },
    { value: 'affects_versions_remove', label: 'Remove affects version', noun: 'affects versions' },
    { value: 'sprint', label: 'Sprint', noun: 'sprint' },
    { value: 'estimate', label: 'Estimate', noun: 'estimate' },
    { value: 'delete', label: 'Delete', noun: '' },
];

// The "Choose…" placeholder's value; never sent.
const NONE = '__none';

export const issues = (n: number) => `${n} ${n === 1 ? 'issue' : 'issues'}`;

/** Issues that already have the chosen value, listed like skipped ones. */
export const alreadySet = (keys: string[]): Skip[] => keys.map((key) => ({ key, reason: `${key} already has this value.` }));

/** Spec 5.1: "Change priority on 34 issues", "Delete 12 issues". */
const title = (field: Field, n: number, name = '') => (field === 'delete' ? `Delete ${issues(n)}` : `Change ${FIELDS.find((f) => f.value === field)?.noun ?? name} on ${issues(n)}`);

/**
 * 4-R15/R16: the bar over a selection (or "all N matching" the current filter). Preview lists what will be skipped and
 * why; warned issues (2-D4) get the warning confirm; the result lists what was skipped, and the toast carries one Undo
 * for the batch. One field per edit. `children` adds actions (Search's "Ask agent"). Stays mounted so the result shows
 * (inline, so the Undo toast stays reachable) after the selection clears.
 */
/** The confirm's title, by what the warnings are: 2-D4 (`confirm`), WIP limits (`wip_limit`) or both. */
function confirmTitle(warned: Preview['warned']): string {
    const n = new Set(warned.map((w) => w.key).filter(Boolean)).size;
    if (warned.every((w) => w.code === 'wip_limit')) return 'Go over a WIP limit?';
    if (!n) return 'Apply anyway?';
    return warned.every((w) => w.code === 'confirm') ? `${issues(n)} not ready to start` : `${issues(n)} with warnings`;
}

export default function BulkEditBar({
    selected,
    all,
    total,
    filter,
    project,
    options,
    onClear,
    children,
    sprints = true,
}: PropsWithChildren<{ selected: string[]; all: boolean; total: number; filter: Filter; project?: string; options: FilterOptions; onClear: () => void; /** 10-R8: false hides the Sprint field (the project has sprints off). */ sprints?: boolean }>) {
    const [field, setField] = useState<Field>('status');
    // null: nothing chosen yet; '' is Unassigned or Backlog.
    const [value, setValue] = useState<string | null>(null);
    // 11-R16: a custom field is Set to a value (shaped as the field's input gives it) or Cleared.
    const [mode, setMode] = useState<'set' | 'clear'>('set');
    const [fieldValue, setFieldValue] = useState<unknown>(null);
    const defs = Object.values(usePage<PageProps>().props.field_defs ?? {}).flatMap((d) => d.fields);
    const live = defs.filter((f, i) => defs.findIndex((g) => g.key === f.key) === i);
    const custom = field.startsWith('cf:') ? live.find((f) => f.key === field.slice(3)) : undefined;
    const [preview, setPreview] = useState<Preview | null>(null);
    const [result, setResult] = useState<{ applied: number; skipped: Skip[]; unchanged: string[] } | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [confirming, setConfirming] = useState(false);
    const [busy, setBusy] = useState(false);
    const count = all ? total : selected.length;

    const choices: Partial<Record<Field, { value: string; label: string }[]>> = {
        status: options.statuses.map((s) => ({ value: s, label: s })),
        assignee: [{ value: '', label: 'Unassigned' }, ...options.members.map((m) => ({ value: m.email, label: m.name }))],
        group: [{ value: '', label: 'No team' }, ...options.groups.map((g) => ({ value: g, label: g }))],
        priority: options.priorities.map((p) => ({ value: p, label: p[0].toUpperCase() + p.slice(1) })),
        labels_add: options.labels.map((l) => ({ value: l, label: l })),
        labels_remove: options.labels.map((l) => ({ value: l, label: l })),
        ...Object.fromEntries(['fix_versions_add', 'fix_versions_remove', 'affects_versions_add', 'affects_versions_remove'].map((f) => [
            f,
            // Remove also offers archived versions (issues keep them); a name can be both across projects.
            (f.endsWith('_remove') ? [...new Set([...options.versions, ...options.archived_versions])] : options.versions).map((v) => ({ value: v, label: v })),
        ])),
        sprint: [{ value: '', label: 'Backlog' }, ...options.sprints.map((s) => ({ value: s, label: s }))],
    };
    const ready = custom ? mode === 'clear' || !isEmpty(fieldValue) : field === 'delete' || field === 'estimate' || value !== null;

    const changes = () => {
        if (custom) return { custom_fields: { [custom.key]: mode === 'clear' ? null : fieldValue } };
        if (field === 'delete') return { delete: true };
        if (field.endsWith('_add') || field.endsWith('_remove')) return { [field]: [value] };
        if (field === 'estimate') return { estimate: value === null || value === '' ? null : Number(value) };
        return { [field]: value === '' ? null : value };
    };

    const send = (url: string, data: Record<string, unknown>, done: (bulk: Bulk) => void, refused?: (errors: Record<string, string>) => boolean) =>
        router.post(url, data as never, {
            // The page reloads its list; this bar keeps its state (and the dialog stays open).
            preserveState: true,
            preserveScroll: true,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
            onSuccess: (page) => done(((page.props.flash as { bulk?: Bulk } | undefined)?.bulk ?? {}) as Bulk),
            onError: (errors) => refused?.(errors) || setError(Object.values(errors)[0] ?? 'Something went wrong. Try again.'),
        });

    const runPreview = () => {
        setError(null);
        const selection = all ? { all: true, filter: project ? { ...filter, project: [project] } : filter } : { keys: selected };
        send(route('bulk-edit.preview'), { ...selection, changes: changes() }, (bulk) => {
            setResult(null);
            setPreview(bulk.preview ?? null);
        });
    };

    const apply = (confirm: boolean) => {
        if (!preview) return;
        setError(null);
        setConfirming(false);
        send(route('bulk-edit.apply'), { items: preview.items, changes: changes(), confirm }, (bulk) => {
            setResult({
                applied: bulk.result?.applied.length ?? 0,
                skipped: [...preview.skipped, ...(bulk.result?.skipped ?? [])],
                unchanged: [...preview.unchanged, ...(bulk.result?.unchanged ?? [])],
            });
            setPreview(null);
            onClear();
        }, (errors) => {
            // A warning that appeared after the preview (2-D4 `confirm`, 10-R10 `wip_limit`): ask with it, then apply with confirm.
            const questions = moveQuestions(errors);
            if (!questions.length) return false;
            setPreview({ ...preview, warned: questions.map((message) => ({ key: '', code: errors.wip_limit === message ? 'wip_limit' : 'confirm', message })) });
            setConfirming(true);
            return true;
        });
    };

    const close = () => {
        setPreview(null);
        setResult(null);
        setError(null);
    };

    return (
        <>
            {count > 0 && (
                <div role="region" aria-label="Bulk edit" className="flex flex-wrap items-center gap-2 rounded-card border border-line bg-card px-3 py-2 shadow-xs">
                    <span className="text-sm text-text" aria-live="polite">
                        {all ? `All ${total} matching selected` : `${selected.length} selected`}
                    </span>
                    <select
                        aria-label="Field to change"
                        className={selectClass}
                        value={field}
                        onChange={(e) => {
                            setField(e.target.value as Field);
                            setValue(null);
                            setFieldValue(null);
                            setMode('set');
                        }}
                    >
                        {FIELDS.filter((f) => sprints || f.value !== 'sprint').map((f) => (
                            <option key={f.value} value={f.value}>
                                {f.label}
                            </option>
                        ))}
                        {live.length > 0 && (
                            <optgroup label="Custom fields">
                                {live.map((f) => (
                                    <option key={f.key} value={`cf:${f.key}`}>
                                        {f.name}
                                    </option>
                                ))}
                            </optgroup>
                        )}
                    </select>
                    {custom && (
                        <>
                            <select aria-label="Set or clear" className={selectClass} value={mode} onChange={(e) => setMode(e.target.value as 'set' | 'clear')}>
                                <option value="set">Set to</option>
                                <option value="clear">Clear</option>
                            </select>
                            {mode === 'set' && (
                                <span className="min-w-40">
                                    <CustomFieldInput key={custom.key} id="bulk-field-value" def={custom} value={fieldValue} members={options.members} onChange={setFieldValue} />
                                </span>
                            )}
                        </>
                    )}
                    {choices[field] && (
                        <select aria-label="New value" className={selectClass} value={value ?? NONE} onChange={(e) => setValue(e.target.value)}>
                            <option value={NONE} disabled>
                                Choose…
                            </option>
                            {choices[field]!.map((c) => (
                                <option key={c.value} value={c.value}>
                                    {c.label}
                                </option>
                            ))}
                        </select>
                    )}
                    {field === 'estimate' && (
                        <input
                            type="number"
                            min={0}
                            max={1000}
                            aria-label="Estimate (empty clears it)"
                            placeholder="None"
                            className={`${selectClass} w-24`}
                            value={value ?? ''}
                            onChange={(e) => setValue(e.target.value)}
                        />
                    )}
                    <PrimaryButton onClick={runPreview} disabled={!ready || busy} className="!h-control-h-sm">
                        Preview
                    </PrimaryButton>
                    {children}
                    <button type="button" className="text-sm text-primary hover:underline" onClick={onClear}>
                        Clear selection
                    </button>
                    {error && !preview && (
                        <p role="alert" className="basis-full text-sm text-t-bad">
                            {error}
                        </p>
                    )}
                </div>
            )}

            {/* Inline, not a dialog: the batch Undo toast must stay clickable while this is read. Mounted while empty (hidden) so it is a live region before the result arrives. */}
            <div aria-live="polite" className="empty:hidden">
                {result && (
                    <div role="region" aria-label="Bulk edit result" className="space-y-2 rounded-card border border-line bg-card px-3 py-2 shadow-xs">
                        <div className="flex items-start gap-2">
                            <p className="min-w-0 flex-1 text-md text-text">
                                {result.applied ? `Changed ${issues(result.applied)}.` : 'Nothing was changed.'}
                                {result.unchanged.length > 0 && ` ${result.unchanged.length} already set.`}
                                {result.skipped.length > 0 && ` ${issues(result.skipped.length)} skipped.`}
                            </p>
                            <button type="button" onClick={close} aria-label="Dismiss" className="flex h-control-h-sm w-control-h-sm shrink-0 items-center justify-center rounded-sm text-muted hover:text-text">
                                <X className="h-4 w-4" aria-hidden="true" />
                            </button>
                        </div>
                        <Skipped items={result.skipped} heading="Skipped" />
                        <Skipped items={alreadySet(result.unchanged)} heading="Already set" />
                    </div>
                )}
            </div>

            <Modal show={!!preview && !confirming} onClose={close} maxWidth="lg">
                <div className="space-y-4 p-6">
                    {preview && (
                        <>
                            <DialogTitle className="text-heading-xl text-text">{title(field, preview.items.length, custom?.name)}</DialogTitle>
                            {preview.items.length === 0 && <p className="text-md text-muted">Nothing to change: every selected issue is skipped or already set.</p>}
                            <Skipped items={preview.skipped} heading="Skipped" />
                            <Skipped items={alreadySet(preview.unchanged)} heading="Already set" />
                            {error && (
                                <p role="alert" className="text-sm text-t-bad">
                                    {error}
                                </p>
                            )}
                            <div className="flex justify-end gap-2">
                                <SecondaryButton onClick={close}>Cancel</SecondaryButton>
                                {preview.items.length > 0 &&
                                    (field === 'delete' ? (
                                        <DangerButton disabled={busy} onClick={() => (preview.warned.length ? setConfirming(true) : apply(false))}>
                                            {title(field, preview.items.length)}
                                        </DangerButton>
                                    ) : (
                                        <PrimaryButton disabled={busy} onClick={() => (preview.warned.length ? setConfirming(true) : apply(false))}>
                                            Apply
                                        </PrimaryButton>
                                    ))}
                            </div>
                        </>
                    )}
                </div>
            </Modal>

            {/* 2-D4: issues moving into In Progress while blocked or before a predecessor resolves; 10-R10: columns going over their WIP limit. */}
            <WarningConfirm
                open={confirming && !!preview}
                title={confirmTitle(preview?.warned ?? [])}
                warnings={(preview?.warned ?? []).map((w) => ({ text: w.message }))}
                confirmLabel="Apply anyway"
                processing={busy}
                onConfirm={() => apply(true)}
                onCancel={() => setConfirming(false)}
            />
        </>
    );
}

export function Skipped({ items, heading }: { items: Skip[]; heading: string }) {
    if (!items.length) return null;

    return (
        <div className="space-y-1.5">
            <h3 className="text-sm font-semibold text-text">
                {heading} ({items.length})
            </h3>
            <ul className="max-h-60 space-y-1 overflow-y-auto">
                {items.map((s) => (
                    <li key={s.key} className="rounded-ctl bg-card-2 px-3 py-1.5 text-sm text-muted">
                        {s.reason}
                    </li>
                ))}
            </ul>
        </div>
    );
}
