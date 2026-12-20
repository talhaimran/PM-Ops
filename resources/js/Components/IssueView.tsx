import AgentLabel from '@/Components/AgentLabel';
import AiBox from '@/Components/AiBox';
import Attachments from '@/Components/Attachments';
import DevelopmentPanel from '@/Components/DevelopmentPanel';
import Avatar from '@/Components/Avatar';
import ChildIssues from '@/Components/ChildIssues';
import CloneModal from '@/Components/CloneModal';
import CustomFields from '@/Components/CustomFields';
import DateShiftDialog from '@/Components/DateShiftDialog';
import Dropdown from '@/Components/Dropdown';
import EmptyState from '@/Components/EmptyState';
import InputError from '@/Components/InputError';
import IssueFormModal, { selectClass } from '@/Components/IssueFormModal';
import IssueLinks from '@/Components/IssueLinks';
import IssueTypeIcon from '@/Components/IssueTypeIcon';
import MentionInput from '@/Components/MentionInput';
import MentionInvite from '@/Components/MentionInvite';
import ParentPicker from '@/Components/ParentPicker';
import PriorityIcon from '@/Components/PriorityIcon';
import PrimaryButton from '@/Components/PrimaryButton';
import Reactions from '@/Components/Reactions';
import VersionPicker from '@/Components/VersionPicker';
import ResolutionChip, { DuplicateOfModal, resolutionLabels, resolutions } from '@/Components/ResolutionChip';
import SecondaryButton from '@/Components/SecondaryButton';
import StatusLozenge from '@/Components/StatusLozenge';
import StatusMenu from '@/Components/StatusMenu';
import TextInput from '@/Components/TextInput';
import Watchers from '@/Components/Watchers';
import { useWarningConfirm } from '@/Components/WarningConfirm';
import { advanceBase, CONFLICT_SETTLED, ConflictFlash } from '@/conflict';
import { issueUrl } from '@/issueUrl';
import { ActivityEntry, Comment, Issue, IssueOptions } from '@/types';
import { moveQuestions } from '@/board';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { Ban, BarChart3, Ellipsis, TriangleAlert } from 'lucide-react';
import { ElementType, ReactNode, useEffect, useState } from 'react';

// Minimal Markdown styling without @tailwindcss/typography.
export const proseClass =
    'break-words text-text [&_a]:text-primary [&_a]:underline [&_blockquote]:border-l-4 [&_blockquote]:border-line [&_blockquote]:pl-3 [&_.mention]:rounded-ctl [&_.mention]:px-1 [&_.mention]:tint-cobalt [&_a.issue-key]:no-underline [&_a.issue-key]:font-medium [&_code]:rounded-ctl [&_code]:bg-card-2 [&_code]:px-1 [&_h1]:text-lg [&_h1]:font-semibold [&_h2]:font-semibold [&_h3]:font-semibold [&_ol]:list-decimal [&_ol]:pl-5 [&_p]:my-2 [&_pre]:overflow-x-auto [&_pre]:rounded-ctl [&_pre]:bg-card-2 [&_pre]:p-2 [&_ul]:list-disc [&_ul]:pl-5';

// Inline field: looks like text until hovered or focused.
const inlineField = `${selectClass} w-full !border-transparent !bg-transparent hover:!bg-card-2 focus:!border-primary focus:!bg-bg disabled:hover:!bg-transparent`;

/** What the server sends for one issue, to the full page and to the peek drawer alike (PresentsIssue). */
export interface IssueViewData {
    issue: Issue;
    options: IssueOptions;
    can: { contribute: boolean; manage: boolean };
}

/**
 * One issue: title, status, fields and description. `full` (the issue page) adds child issues, comments and history;
 * without it this is the peek drawer's body. Order in the DOM is title, fields, the rest, so under 760px the fields sit
 * above the description; from `lg` up the full page puts the fields in a 320px side column.
 */
export default function IssueView({
    issue,
    options,
    can,
    activity = [],
    historyLimited = false,
    full = false,
    heading: Heading = 'h1',
}: IssueViewData & { activity?: ActivityEntry[]; historyLimited?: boolean; full?: boolean; heading?: ElementType }) {
    const page = usePage();
    const issueTypes = page.props.issue_types;
    const level = issueTypes.find((t) => t.name === issue.type)?.level ?? 0;
    const errors = page.props.errors as Record<string, string>;
    const me = page.props.auth.user;
    const [editingTitle, setEditingTitle] = useState(false);
    const [title, setTitle] = useState(issue.title);
    const [editingDescription, setEditingDescription] = useState(false);
    const [description, setDescription] = useState(issue.description ?? '');
    const [addingChild, setAddingChild] = useState(false);
    const [duplicating, setDuplicating] = useState(false);
    const [cloning, setCloning] = useState(false);
    const [tab, setTab] = useState<'comments' | 'history'>('comments');
    const comment = useForm({ body: '' });

    // Every edit sends the version it read (spec 7.11); a stale one opens the conflict dialog (ConflictDialog). The text
    // editors read it when they open, so a change that arrives while someone types is caught, not overwritten.
    // One per editor; the page's own saves move them on (advanceBase).
    const [bases, setBases] = useState({ title: issue.version, description: issue.version });
    // 2-D4: a move into In Progress while blocked comes back as `confirm`, 10-R10: a column at its WIP limit as `wip_limit`; asked first, then sent again with confirm.
    const [ask, warning] = useWarningConfirm();
    const save = (data: Record<string, unknown>, onSuccess?: () => void, version = issue.version): void =>
        router.patch(route('issues.update', issue.key), { ...data, version } as never, {
            preserveScroll: true,
            // The page stays mounted on a refusal, so the confirm below can open.
            preserveState: 'errors',
            onError: (failed) => {
                // 11-R12: a retype that drops custom field values names them first.
                if (failed.custom_fields_dropped) {
                    ask({
                        title: `Change ${issue.key} to ${String(data.type)}?`,
                        warnings: [{ text: failed.custom_fields_dropped }],
                        confirmLabel: `Change to ${String(data.type)}`,
                        run: () => save({ ...data, confirm: true }, onSuccess, version),
                    });
                } else if (moveQuestions(failed).length > 0) {
                    ask({
                        title: `Move ${issue.key} to ${String(data.status)}?`,
                        warnings: moveQuestions(failed).map((text) => ({ text })),
                        confirmLabel: `Move to ${String(data.status)}`,
                        run: () => save({ ...data, confirm: true }, onSuccess, version),
                    });
                }
            },
            onSuccess: (next) => {
                const props = next.props as { issue?: Issue; peek?: IssueViewData | null };
                const saved = (props.issue?.key === issue.key ? props.issue : props.peek?.issue)?.version;
                setBases((b) => ({ title: advanceBase(b.title, version, saved), description: advanceBase(b.description, version, saved) }));
                onSuccess?.();
            },
        });
    const editTitle = () => {
        setTitle(issue.title);
        setBases((b) => ({ ...b, title: issue.version }));
        setEditingTitle(true);
    };
    const editDescription = () => {
        setDescription(issue.description ?? '');
        setBases((b) => ({ ...b, description: issue.version }));
        setEditingDescription(true);
    };
    // The conflict dialog settled this issue (kept theirs, or saved mine): close the editors it was about, and remount the
    // blur-saved inputs, which keep the typed value otherwise when theirs equals what the page already had.
    const [settled, setSettled] = useState(0);
    useEffect(() => {
        const settle = (e: Event) => {
            const conflict = (e as CustomEvent<ConflictFlash>).detail;
            if (conflict.key !== issue.key) return;
            if ('title' in conflict.yours) setEditingTitle(false);
            if ('description' in conflict.yours) setEditingDescription(false);
            setSettled((n) => n + 1);
        };
        window.addEventListener(CONFLICT_SETTLED, settle);
        return () => window.removeEventListener(CONFLICT_SETTLED, settle);
    }, [issue.key]);

    // "Close as…" (1-R8): the project's first Done status in board order, unless the issue is already Done. With none, the server explains.
    const closeAs = (data: Record<string, unknown>, onSuccess?: () => void) => {
        const done = options.statuses.find((s) => s.category === 'done');
        save({ ...(issue.category !== 'done' && done ? { status: done.name } : {}), ...data }, onSuccess);
    };

    const field = (label: string, children: ReactNode, error?: string) => (
        <div className="grid grid-cols-[7.5rem_minmax(0,1fr)] items-start gap-2 py-1">
            <dt className="pt-2 text-xs font-semibold text-muted">{label}</dt>
            <dd className="min-h-8">
                {children}
                <InputError className="mt-1" message={error} />
            </dd>
        </div>
    );

    const picker = (name: string, value: string, choices: { value: string; label: string }[], className = inlineField) => (
        <select
            aria-label={name}
            className={className}
            value={value}
            disabled={!can.contribute}
            onChange={(e) => save({ [name]: e.target.value === '' ? null : e.target.value })}
        >
            {choices.map((c) => (
                <option key={c.value} value={c.value}>
                    {c.label}
                </option>
            ))}
        </select>
    );

    const plain = (values: string[]) => values.map((v) => ({ value: v, label: v }));

    return (
        <div className={full ? 'grid gap-x-8 gap-y-6 lg:grid-cols-[minmax(0,1fr)_320px]' : 'flex flex-col gap-6'}>
            <div className="min-w-0 lg:col-start-1">
                        {editingTitle ? (
                            <form
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    save({ title }, () => setEditingTitle(false), bases.title);
                                }}
                                className="flex gap-2"
                            >
                                <TextInput
                                    aria-label="Summary"
                                    className="flex-1 text-heading-2xl"
                                    value={title}
                                    onChange={(e) => setTitle(e.target.value)}
                                    onKeyDown={(e) => e.key === 'Escape' && setEditingTitle(false)}
                                    isFocused
                                    required
                                />
                                <PrimaryButton>Save</PrimaryButton>
                                <SecondaryButton onClick={() => setEditingTitle(false)}>Cancel</SecondaryButton>
                            </form>
                        ) : (
                            <Heading className="break-words text-heading-3xl text-text">
                                {can.contribute ? (
                                    <button type="button" className="-mx-1 min-h-control-h-sm w-full rounded-sm px-1 py-0.5 text-start hover:bg-card-2" onClick={editTitle} title="Edit summary">
                                        {issue.title}
                                    </button>
                                ) : (
                                    issue.title
                                )}
                            </Heading>
                        )}
                        <InputError message={errors.title} />
            </div>

            <aside className={`space-y-4 ${full ? 'lg:col-start-2 lg:row-span-2 lg:row-start-1' : ''}`}>
                    <div className="flex items-center gap-2">
                        <StatusMenu
                            value={issue.status}
                            category={issue.category}
                            color={options.statuses.find((s) => s.name === issue.status)?.color}
                            statuses={options.statuses}
                            disabled={!can.contribute}
                            onChange={(status) => save({ status })}
                        />
                        {issue.resolution && <ResolutionChip issueKey={issue.key} version={issue.version} resolution={issue.resolution} editable={can.contribute} />}
                        {issue.blocked && (
                            <span className="inline-flex h-control-h-sm items-center gap-1 rounded-pill tint-bad px-2.5 text-xs">
                                <Ban className="h-3.5 w-3.5" aria-hidden="true" />
                                Blocked
                            </span>
                        )}
                        {can.contribute && (
                            <div className="ms-auto">
                                <Dropdown>
                                    <Dropdown.Trigger>
                                        <button type="button" aria-label="More actions" className="flex h-8 w-8 items-center justify-center rounded-ctl text-muted hover:bg-card-2">
                                            <Ellipsis className="h-4 w-4" aria-hidden="true" />
                                        </button>
                                    </Dropdown.Trigger>
                                    <Dropdown.Content>
                                        <button type="button" className="block w-full px-4 py-2 text-start hover:bg-card-2" onClick={() => setCloning(true)}>
                                            Clone…
                                        </button>
                                        <div className="my-1 border-t border-line" />
                                        <p className="px-4 pt-2 text-xs font-semibold text-muted">Close as…</p>
                                        {resolutions.map((r) => (
                                            <button
                                                key={r}
                                                type="button"
                                                className="block w-full px-4 py-2 text-start hover:bg-card-2"
                                                onClick={() => (r === 'duplicate' ? setDuplicating(true) : closeAs({ resolution: r }))}
                                            >
                                                {resolutionLabels[r]}
                                                {r === 'duplicate' && '…'}
                                            </button>
                                        ))}
                                        <div className="my-1 border-t border-line" />
                                        <button
                                            type="button"
                                            className="block w-full border-l-2 border-transparent px-4 py-2 text-start text-t-bad hover:border-c-bad hover:bg-card-2"
                                            onClick={() => router.delete(route('issues.destroy', issue.key), { data: { confirm: true } })}
                                        >
                                            Delete
                                        </button>
                                    </Dropdown.Content>
                                </Dropdown>
                            </div>
                        )}
                    </div>
                    <InputError message={errors.status} />
                    <InputError message={errors.resolution} />
                    <CloneModal show={cloning} issueKey={issue.key} onClose={() => setCloning(false)} />
                    <DuplicateOfModal show={duplicating} projectKey={issue.project} onClose={() => setDuplicating(false)} onSubmit={(original) => closeAs({ resolution: 'duplicate', duplicate_of: original }, () => setDuplicating(false))} />

                    {issue.watchers && <Watchers issue={issue} options={options} canAdd={can.contribute} canRemove={can.manage} />}

                    <AiBox issue={issue} full={full} />

                    <section className="rounded-card bg-card-2">
                        <h2 className="px-4 pt-3 text-lg text-text">Details</h2>
                        <dl className="px-4 py-2">
                            {field(
                                'Assignee',
                                <div className="flex items-center gap-1">
                                    {issue.assignee && <Avatar name={issue.assignee.name} email={issue.assignee.email} />}
                                    {picker('assignee', issue.assignee?.email ?? '', [
                                        { value: '', label: 'Unassigned' },
                                        ...options.members.map((m) => ({ value: m.email, label: m.name })),
                                    ])}
                                </div>,
                                errors.assignee,
                            )}
                            {field(
                                'Team',
                                // A team no longer on the project still shows until it is changed.
                                picker('group', issue.group?.handle ?? '', [
                                    { value: '', label: 'No team' },
                                    ...options.groups.filter((g) => g.team || g.handle === issue.group?.handle).map((g) => ({ value: g.handle, label: g.name })),
                                ]),
                                errors.group,
                            )}
                            {field(
                                'Reporter',
                                issue.reporter ? (
                                    <span className="flex items-center gap-2 pt-1">
                                        <Avatar name={issue.reporter.name} email={issue.reporter.email} />
                                        {issue.reporter.name}
                                    </span>
                                ) : (
                                    <span className="block pt-2 text-muted">None</span>
                                ),
                            )}
                            {field(
                                'Labels',
                                <div className="flex flex-wrap gap-1 pt-1.5">
                                    {options.labels.length === 0 && <span className="text-muted">None</span>}
                                    {options.labels.map((l) => {
                                        const on = issue.labels.includes(l.name);
                                        return (
                                            <button
                                                key={l.id}
                                                type="button"
                                                disabled={!can.contribute}
                                                onClick={() => save({ labels: on ? issue.labels.filter((n) => n !== l.name) : [...issue.labels, l.name] })}
                                                className={`inline-flex h-control-h-sm max-w-full items-center truncate rounded-pill border px-2.5 text-xs ${on ? 'border-transparent bg-well text-text' : 'border-dashed border-line-2 text-muted hover:text-text'}`}
                                                aria-pressed={on}
                                                title={on ? `Remove ${l.name}` : `Add ${l.name}`}
                                            >
                                                <span className="me-1 inline-block h-2 w-2 rounded-pill" style={{ backgroundColor: l.color }} />
                                                {l.name}
                                            </button>
                                        );
                                    })}
                                </div>,
                                errors.labels,
                            )}
                            {(options.versions.length > 0 || issue.fix_versions.length > 0) &&
                                field('Fix versions', <VersionPicker label="Fix versions" options={options.versions} value={issue.fix_versions} disabled={!can.contribute} onChange={(next) => save({ fix_versions: next })} />, errors.fix_versions)}
                            {(options.versions.length > 0 || issue.affects_versions.length > 0) &&
                                field('Affects versions', <VersionPicker label="Affects versions" options={options.versions} value={issue.affects_versions} disabled={!can.contribute} onChange={(next) => save({ affects_versions: next })} />, errors.affects_versions)}
                            {/* 10-R8: with sprints off the field hides; the stored sprint stays. */}
                            {options.sprints_enabled &&
                                field(
                                    'Sprint',
                                    picker('sprint', issue.sprint?.state === 'completed' ? '' : (issue.sprint?.name ?? ''), [
                                        { value: '', label: issue.sprint?.state === 'completed' ? `${issue.sprint.name} (completed)` : 'None' },
                                        ...plain(options.sprints),
                                    ]),
                                    errors.sprint,
                                )}
                            {field(
                                issue.estimate_unit === 'hours' ? 'Estimate (hours)' : 'Story points',
                                <TextInput
                                    type="number"
                                    min={0}
                                    step={issue.estimate_unit === 'hours' ? 0.5 : 1}
                                    aria-label={issue.estimate_unit === 'hours' ? 'Estimate in hours' : 'Story points'}
                                    className={`${inlineField} py-1.5`}
                                    placeholder="None"
                                    key={`${settled}-${issue.estimate ?? ''}`}
                                    defaultValue={issue.estimate ?? ''}
                                    disabled={!can.contribute}
                                    onBlur={(e) => {
                                        const v = e.target.value === '' ? null : Number(e.target.value);
                                        if (v !== issue.estimate) save({ estimate: v });
                                    }}
                                />,
                                errors.estimate,
                            )}
                            {field(
                                'Priority',
                                <div className="flex items-center gap-1">
                                    <PriorityIcon priority={issue.priority} className="ms-1" />
                                    {picker('priority', issue.priority, plain(options.priorities))}
                                </div>,
                                errors.priority,
                            )}
                            {field(
                                'Start date',
                                <TextInput
                                    type="date"
                                    aria-label="Start date"
                                    className={`${inlineField} py-1.5`}
                                    key={`${settled}-${issue.start_date ?? ''}`}
                                    defaultValue={issue.start_date ?? ''}
                                    disabled={!can.contribute}
                                    onBlur={(e) => {
                                        const v = e.target.value || null;
                                        if (v !== (issue.start_date ?? null)) save({ start_date: v });
                                    }}
                                />,
                                errors.start_date,
                            )}
                            {field(
                                'Due date',
                                <TextInput
                                    type="date"
                                    aria-label="Due date"
                                    className={`${inlineField} py-1.5`}
                                    key={`${settled}-${issue.due_date ?? ''}`}
                                    defaultValue={issue.due_date ?? ''}
                                    disabled={!can.contribute}
                                    onBlur={(e) => {
                                        const v = e.target.value || null;
                                        if (v !== (issue.due_date ?? null)) save({ due_date: v });
                                    }}
                                />,
                                errors.due_date,
                            )}
                            {/* 9-R6: one parent, one level up. The full page picks it (undo flows through save); the drawer links to it. */}
                            {level < 2 &&
                                field(
                                    'Parent',
                                    full ? (
                                        <ParentPicker
                                            issueKey={issue.key}
                                            value={issue.parent}
                                            disabled={!can.contribute}
                                            clearable={level >= 0}
                                            className={`${inlineField} py-1.5`}
                                            onChange={(parent) => save({ parent })}
                                        />
                                    ) : issue.parent ? (
                                        <Link href={issueUrl(issue.parent.key)} className="block truncate pt-2 text-primary hover:underline">
                                            {issue.parent.key} {issue.parent.title}
                                        </Link>
                                    ) : (
                                        <span className="block pt-2 text-muted">None</span>
                                    ),
                                    errors.parent,
                                )}
                            {field(
                                'Type',
                                <div className="flex items-center gap-1">
                                    <IssueTypeIcon type={issue.type} className="ms-1" />
                                    {/* 9-R6: under a parent, or with children, the level stays; otherwise any level that needs no parent. */}
                                    {picker('type', issue.type, plain(issueTypes.filter((t) => (issue.parent || (issue.rollup?.children ?? 0) > 0 ? t.level === level : t.level >= 0)).map((t) => t.name)))}
                                </div>,
                                errors.type,
                            )}
                            {/* 11-R20: the type's fields; empty ones behind "Show N more fields" (the drawer shows the filled ones only). */}
                            <CustomFields issue={issue} defs={page.props.field_defs?.[issue.type]?.fields ?? []} members={options.members} full={full} canEdit={can.contribute} row={field} errors={errors} save={save} settled={settled} proseClass={proseClass} />
                        </dl>
                        {issue.schedule_warning && (
                            <p role="status" className="mx-4 mb-3 flex items-start gap-2 rounded-ctl tint-warn px-3 py-2 text-sm">
                                <TriangleAlert className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
                                {issue.schedule_warning}
                            </p>
                        )}
                    </section>
                    <DateShiftDialog issue={issue} />

                    <p className="text-xs text-muted">
                        Created {new Date(issue.created_at).toLocaleString()}
                        <br />
                        Updated {new Date(issue.updated_at).toLocaleString()}
                    </p>
            </aside>

            <div className="min-w-0 space-y-6 lg:col-start-1">
                    <section>
                        <h2 className="mb-1 font-semibold">Description</h2>
                        {editingDescription ? (
                            <div className="space-y-2">
                                <MentionInput
                                    rows={8}
                                    aria-label="Description"
                                    className={`${selectClass} w-full font-mono`}
                                    value={description}
                                    members={options.members}
                                    groups={options.groups}
                                    onChange={setDescription}
                                    uploadTo={{ issueKey: issue.key }}
                                />
                                <div className="flex gap-2">
                                    <PrimaryButton onClick={() => save({ description: description || null }, () => setEditingDescription(false), bases.description)}>Save</PrimaryButton>
                                    <SecondaryButton onClick={() => setEditingDescription(false)}>Cancel</SecondaryButton>
                                </div>
                            </div>
                        ) : (
                            <div
                                className={`-mx-2 rounded-ctl px-2 py-1 ${can.contribute ? 'cursor-text hover:bg-card-2' : ''}`}
                                onClick={() => can.contribute && editDescription()}
                            >
                                {/* description_html is rendered server-side with html_input=strip and no unsafe links. */}
                                {issue.description_html ? (
                                    <div className={proseClass} dangerouslySetInnerHTML={{ __html: issue.description_html }} />
                                ) : (
                                    <p className="text-muted">{can.contribute ? 'Add a description…' : 'No description.'}</p>
                                )}
                            </div>
                        )}
                    </section>


                {issue.links && <IssueLinks issue={issue} canEdit={can.contribute} />}

                {/* Spec 5.1: the full page holds the attachments panel, not the drawer. */}
                {full && issue.attachments && <Attachments issueKey={issue.key} files={issue.attachments} canUpload={can.contribute} />}

                {/* Spec 5.1: Development follows Attachments on the full page only. */}
                {full && issue.dev_links && <DevelopmentPanel issueKey={issue.key} links={issue.dev_links} canConnect={can.manage} />}

                {/* 9-R12: the children the reader can see, at every level; nothing below a Sub-task, so no panel there. */}
                {full && level >= 0 && <ChildIssues issue={issue} onAdd={can.contribute ? () => setAddingChild(true) : undefined} />}
                {/* 10-R6: the burnup of an epic's or Initiative's children. */}
                {full && level >= 1 && (
                    <Link href={route('projects.reports.show', { project: issue.project, report: 'burnup', epic: issue.key })} className="inline-flex items-center gap-1.5 text-primary hover:underline">
                        <BarChart3 className="h-4 w-4" aria-hidden="true" />
                        Burnup
                    </Link>
                )}

                {full && (
                    <section>
                        <h2 className="mb-2 font-semibold">Activity</h2>
                        <div className="mb-4 flex items-center gap-1" role="tablist" aria-label="Activity">
                            <span className="me-1 text-muted">Show:</span>
                            {(['comments', 'history'] as const).map((t) => (
                                <button
                                    key={t}
                                    role="tab"
                                    aria-selected={tab === t}
                                    onClick={() => setTab(t)}
                                    className={`h-control-h-sm rounded-sm px-3 text-md ${tab === t ? 'bg-well text-primary' : 'text-muted hover:bg-card-2 hover:text-text'}`}
                                >
                                    {t === 'comments' ? 'Comments' : 'History'}
                                </button>
                            ))}
                        </div>

                        {tab === 'comments' ? (
                            <div className="space-y-5">
                                {can.contribute && (
                                    <form
                                        onSubmit={(e) => {
                                            e.preventDefault();
                                            comment.post(route('issues.comments.store', issue.key), {
                                                preserveScroll: true,
                                                onSuccess: () => comment.reset(),
                                            });
                                        }}
                                        className="flex gap-3"
                                    >
                                        <Avatar name={me.name} email={me.email} size="md" />
                                        <div className="flex-1 space-y-2">
                                            <MentionInput
                                                rows={comment.data.body ? 4 : 1}
                                                aria-label="Add a comment"
                                                placeholder="Add a comment… (Markdown, @ to mention)"
                                                className={`${selectClass} w-full`}
                                                value={comment.data.body}
                                                members={options.members}
                                                groups={options.groups}
                                                onChange={(body) => comment.setData('body', body)}
                                                uploadTo={{ issueKey: issue.key }}
                                            />
                                            <InputError message={comment.errors.body} />
                                            {comment.data.body && (
                                                <div className="flex gap-2">
                                                    <PrimaryButton disabled={comment.processing || !comment.data.body.trim()}>Save</PrimaryButton>
                                                    <SecondaryButton onClick={() => comment.reset()}>Cancel</SecondaryButton>
                                                </div>
                                            )}
                                        </div>
                                    </form>
                                )}
                                {issue.comments?.length === 0 && <EmptyState compact title="No comments yet." hint={can.contribute ? 'Write the first one above.' : undefined} />}
                                {issue.comments?.map((c) => <CommentItem key={c.id} issueKey={issue.key} comment={c} canDelete={!!c.can_edit || can.manage} canReact={can.contribute} members={options.members} groups={options.groups} />)}
                            </div>
                        ) : (
                            <ActivityList entries={activity} limited={historyLimited} />
                        )}
                    </section>
                )}
            </div>

            {warning}
            <MentionInvite project={issue.project} />
            {can.contribute && level >= 0 && (
                <IssueFormModal show={addingChild} onClose={() => setAddingChild(false)} projectKey={issue.project} options={options} parent={issue.key} parentLevel={level} />
            )}
        </div>
    );
}

function CommentItem({
    issueKey,
    comment,
    canDelete,
    canReact,
    members,
    groups,
}: {
    issueKey: string;
    comment: Comment;
    canDelete: boolean;
    canReact: boolean;
    members: IssueOptions['members'];
    groups: IssueOptions['groups'];
}) {
    const [editing, setEditing] = useState(false);
    // The version it read (spec 7.11), taken when editing starts.
    const form = useForm({ body: comment.body, version: comment.version });
    // The conflict dialog settled this comment: close the editor, which then shows the comment as it is now.
    useEffect(() => {
        const settle = (e: Event) => (e as CustomEvent<ConflictFlash>).detail.url.endsWith(`/comments/${comment.id}`) && setEditing(false);
        window.addEventListener(CONFLICT_SETTLED, settle);
        return () => window.removeEventListener(CONFLICT_SETTLED, settle);
    }, [comment.id]);

    return (
        <div className="flex gap-3">
            {comment.agent ? <Avatar agent name={comment.agent.name} size="md" /> : comment.author ? <Avatar name={comment.author.name} email={comment.author.email} size="md" /> : <span className="h-8 w-8 shrink-0 rounded-pill bg-card-2" />}
            <div className="min-w-0 flex-1">
                <div className="text-muted">
                    {comment.agent ? <AgentLabel agent={comment.agent} avatar={false} /> : <strong className="font-semibold text-text">{comment.author?.name ?? 'Deleted user'}</strong>}{' '}
                    <span className="text-xs">{new Date(comment.created_at).toLocaleString()}</span>
                </div>
                {editing ? (
                    <form
                        className="mt-1 space-y-2"
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.patch(route('comments.update', comment.id), { preserveScroll: true, onSuccess: () => setEditing(false) });
                        }}
                    >
                        <MentionInput rows={3} aria-label="Edit comment" className={`${selectClass} w-full`} value={form.data.body} members={members} groups={groups} onChange={(body) => form.setData('body', body)} uploadTo={{ issueKey, commentId: comment.id }} />
                        <div className="flex gap-2">
                            <PrimaryButton disabled={form.processing}>Save</PrimaryButton>
                            <SecondaryButton onClick={() => setEditing(false)}>Cancel</SecondaryButton>
                        </div>
                    </form>
                ) : (
                    // body_html is rendered server-side with html_input=strip and no unsafe links.
                    <div className={proseClass} dangerouslySetInnerHTML={{ __html: comment.body_html ?? '' }} />
                )}
                {!editing && <Reactions comment={comment} canReact={canReact} />}
                {!editing && (comment.can_edit || canDelete) && (
                    <div className="-ms-2 flex gap-1 text-sm text-muted">
                        {comment.can_edit && (
                            <button type="button" className="inline-flex h-control-h-sm items-center rounded-sm px-2 hover:bg-card-2 hover:text-text" onClick={() => {
                                    form.setData({ body: comment.body, version: comment.version });
                                    setEditing(true);
                                }}
                            >
                                Edit
                            </button>
                        )}
                        {canDelete && (
                            <button type="button" className="inline-flex h-control-h-sm items-center rounded-sm px-2 hover:bg-card-2 hover:text-text" onClick={() => router.delete(route('comments.destroy', comment.id), { preserveScroll: true })}>
                                Delete
                            </button>
                        )}
                    </div>
                )}
            </div>
        </div>
    );
}

// Actions whose stored word doesn't read as a verb (spec 7.8); the rest show as stored ("commented", "linked").
const ACTION_TEXT: Record<string, string> = {
    attached: 'attached a file',
    attachment_deleted: 'deleted a file',
    attachment_restored: 'restored a file',
    // Spec 7.14: GitHub's rows, shown as "GitHub" with no avatar.
    pr_opened: 'opened pull request',
    pr_merged: 'merged pull request',
    pr_closed: 'closed pull request',
};

/** 10-R7: the list ends with this when the plan hides older activity; Owners get the Billing link (shared only with them). */
function OlderActivityHidden() {
    const link = usePage().props.billing?.link;
    return (
        <p className="text-sm text-muted">
            Older activity is hidden on the Free plan.{' '}
            {link && (
                // A plain link: the redirect leaves the app.
                <a href={link} className="underline">
                    Upgrade
                </a>
            )}
        </p>
    );
}

/** 11-R13: a `field:key` change is labelled by the field's current name (any type's, else the key). */
const activityLabel = (name: string, names: Record<string, string>) => (name.startsWith('field:') ? (names[name.slice(6)] ?? name.slice(6).replaceAll('_', ' ')) : name.replaceAll('_', ' '));

function ActivityList({ entries, limited }: { entries: ActivityEntry[]; limited: boolean }) {
    const defs = usePage().props.field_defs ?? {};
    const fieldNames = Object.fromEntries(Object.values(defs).flatMap((t) => t.fields.map((f) => [f.key, f.name])));
    const show = (v: unknown) => (v === null || v === undefined || v === '' ? 'None' : String(v));

    if (entries.length === 0) return limited ? <OlderActivityHidden /> : <EmptyState compact title="No history yet." hint="Changes to this issue show up here." />;

    return (
        <ul className="space-y-4">
            {entries.map((a) => {
                // A person decided an agent's request: the person acted, the agent is named with its avatar (A2).
                const agentActed = a.agent && !a.approval_request;
                return (
                    <li key={a.id} className="flex gap-3">
                        {agentActed ? <Avatar agent name={a.agent!.name} size="md" /> : a.user ? <Avatar name={a.user.name} email={a.user.email} size="md" /> : <span className="h-8 w-8 shrink-0 rounded-pill bg-card-2" />}
                        <div className="min-w-0 flex-1">
                            <div className="text-muted">
                                {agentActed ? <AgentLabel agent={a.agent!} avatar={false} /> : <strong className="font-semibold text-text">{a.via === 'github' ? 'GitHub' : (a.user?.name ?? 'Someone')}</strong>} {ACTION_TEXT[a.action] ?? a.action}{' '}
                                {a.approval_request && a.agent && (
                                    <>
                                        <Avatar agent name={a.agent.name} className="align-middle" />{' '}
                                        <strong className="font-semibold text-text">{a.agent.name}</strong>’s move to {a.approval_request.to}{' '}
                                    </>
                                )}
                                <span className="text-xs">{new Date(a.created_at).toLocaleString()}</span>
                                {a.via !== 'web' && a.via !== 'github' && (
                                    <span className="ms-2 inline-block rounded-ctl tint-amber px-1 text-2xs font-bold uppercase ">
                                        via {a.via === 'agent_run' ? 'run' : a.via}
                                    </span>
                                )}
                                {a.token_name && <span className="ms-1 text-xs">token “{a.token_name}”</span>}
                            </div>
                            {a.changes && (
                                <ul className="mt-1 space-y-0.5">
                                    {Object.entries(a.changes).map(([name, c]) => (
                                        <li key={name} className="break-words">
                                            {name === 'shifted_by' ? (
                                                <>Dates shifted because {show(c.to)} moved</>
                                            ) : name === 'pr' ? (
                                                // "#12 Title" from GitHub, rendered as text.
                                                <>{show(c.to)}</>
                                            ) : (
                                                <>
                                                    <span className={`font-medium ${name.startsWith('field:') ? '' : 'capitalize'}`}>{name === 'group' ? 'Team' : activityLabel(name, fieldNames)}</span>: {show(c.from)} → {show(c.to)}
                                                </>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    </li>
                );
            })}
            {limited && (
                <li>
                    <OlderActivityHidden />
                </li>
            )}
        </ul>
    );
}
