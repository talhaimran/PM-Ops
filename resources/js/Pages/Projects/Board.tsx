import Avatar from '@/Components/Avatar';
import PrBadge from '@/Components/PrBadge';
import CompleteSprintModal from '@/Components/CompleteSprintModal';
import FilterBar from '@/Components/FilterBar';
import IssueFormModal from '@/Components/IssueFormModal';
import IssueTypeIcon from '@/Components/IssueTypeIcon';
import PriorityIcon from '@/Components/PriorityIcon';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import { ProjectHeader } from '@/Components/ProjectNav';
import { useCreateShortcut } from '@/Components/useCreateShortcut';
import { placement, useLaneDroppable, useSortableLanes } from '@/Components/useSortableLanes';
import { issueUrl, onPeekClick } from '@/issueUrl';
import EmptyState from '@/Components/EmptyState';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import { selectClass } from '@/Components/IssueFormModal';
import Modal from '@/Components/Modal';
import TextInput from '@/Components/TextInput';
import IssueDrawer from '@/Components/IssueDrawer';
import ResolutionChip, { resolutionLabels } from '@/Components/ResolutionChip';
import { categoryDot } from '@/Components/StatusLozenge';
import { useWarningConfirm } from '@/Components/WarningConfirm';
import { transition } from '@/motion';
import { Ban, Calendar, CircleAlert, Gauge, Inbox } from 'lucide-react';
import { DialogTitle } from '@headlessui/react';
import { motion } from 'motion/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { UNDO_LIFETIME } from '@/undo';
import { cellKey, clearedQuery, dropAnnouncement, isCompact, moveQuestions, SHOW_FIRST, splitCell, wipNote } from '@/board';
import { useLiveReload, useProjectChannel } from '@/useLiveReload';
import { Filter, FilterOptions, queryFor, SavedFilterItem } from '@/filters';
import { cellText, pillText } from '@/fieldColumns';
import { EstimateUnit, FieldKind, IssueOptions, PageProps, Project, Resolution, StatusCategory } from '@/types';
import { unitLabel } from '@/rollup';
import { closestCorners, DndContext, DragOverlay } from '@dnd-kit/core';
import { SortableContext, useSortable, verticalListSortingStrategy } from '@dnd-kit/sortable';
import { CSS } from '@dnd-kit/utilities';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ReactNode, useCallback, useEffect, useMemo, useRef, useState } from 'react';

export interface Card {
    key: string;
    title: string;
    type: string;
    priority: string;
    status: string;
    category: StatusCategory;
    status_color: string | null;
    resolution: Resolution | null;
    assignee: { name: string; email: string } | null;
    labels: string[];
    /** 10-R2: in the project's unit. */
    estimate: number | null;
    estimate_unit: EstimateUnit;
    due_date: string | null;
    parent: string | null;
    /** Spec 7.11: what an edit from the card (the resolution chip) sends back. */
    version: number;
    /** Spec 7.5: an unresolved blocker you can see. */
    blocked?: boolean;
    /** 7-R19: the most relevant GitHub PR. */
    pr?: 'open' | 'merged' | null;
    /** 10-R11: the swimlane key, when the board has swimlanes. */
    lane?: string;
    /** 11-R15: the type's on-card fields that have a value (at most 3), in type order. */
    card_fields?: { key: string; name: string; type: FieldKind; value: unknown }[];
}

interface BoardColumn {
    id: number;
    name: string;
    position: number;
    statuses: { name: string; category: StatusCategory; color: string | null }[];
    /** 10-R10: null when the column has none; wip_count is its board issues, unfiltered. */
    wip_limit: number | null;
    wip_count: number | null;
    /** 10-R9: Done issues left off the board (matching the filters). */
    cleared: number;
    issues: Card[];
}

interface BoardData {
    columns: BoardColumn[];
    truncated: boolean;
    lanes: { key: string; name: string }[] | null;
}

type Density = 'comfortable' | 'compact' | null;
type Swimlanes = 'none' | 'assignee' | 'epic' | 'priority';

const NO_LANES = [{ key: 'none', name: '' }];

/** One drag-and-drop lane per swimlane and column (cellKey); without swimlanes, one per column. */
const toCells = (board: BoardData) =>
    Object.fromEntries(
        board.columns.flatMap((c) => (board.lanes ?? NO_LANES).map((l) => [cellKey(l.key, c.name), c.issues.filter((i) => (i.lane ?? 'none') === l.key)])),
    ) as Record<string, Card[]>;

export default function Board({
    project,
    board,
    active_sprint: sprint,
    filter,
    filter_options,
    options,
    can,
    saved_filters,
    save_to,
    preferences,
}: {
    project: Project;
    board: BoardData;
    active_sprint: { id: number; name: string; goal: string | null; start_date: string | null; end_date: string | null } | null;
    filter: Filter;
    filter_options: FilterOptions;
    options: IssueOptions;
    can: { contribute: boolean; manage: boolean };
    saved_filters: SavedFilterItem[];
    save_to: string[];
    preferences: { swimlanes: Swimlanes; density: Density };
}) {
    const source = useMemo(() => toCells(board), [board]);
    const swimlanes = board.lanes ?? NO_LANES;
    const [limiting, setLimiting] = useState<BoardColumn | null>(null);
    const savePreference = (data: Partial<typeof preferences>) =>
        router.put(route('projects.board.preferences', project.key), data, { preserveScroll: true, preserveState: true });
    const [moved, setMoved] = useState('');
    // The card just resolved by a drop shows its "Resolved" chip for as long as the Undo toast.
    const [fresh, setFresh] = useState<string | null>(null);
    const [busy, setBusy] = useState<string | null>(null);
    const timer = useRef<ReturnType<typeof setTimeout>>(undefined);
    useEffect(() => () => clearTimeout(timer.current), []);
    // 2-D4 and 10-R10: a blocked card entering In Progress, or a column at its WIP limit, comes back as `confirm`; the card waits there until answered.
    const [ask, warning] = useWarningConfirm();
    const { lanes, active, sensors, reset, handlers } = useSortableLanes(source, (key, cell, _cellChanged, index, cards) => {
        const [swimlane, lane] = splitCell(cell);
        const [fromSwimlane, fromLane] = splitCell(Object.keys(source).find((k) => source[k].some((c) => c.key === key))!);
        // 10-R11: a swimlane is the card's assignee, epic or priority; a drag changes only its column.
        if (swimlane !== fromSwimlane) {
            reset();
            return setMoved(`${key} not moved: drag it between columns within its swimlane.`);
        }
        const laneChanged = lane !== fromLane;
        const say = (state: Parameters<typeof dropAnnouncement>[4]) => setMoved(dropAnnouncement(key, lane, index, cards.length, state));
        if (laneChanged && board.columns.find((c) => c.name === lane)!.statuses[0].category === 'done') {
            setFresh(key);
            clearTimeout(timer.current);
            timer.current = setTimeout(() => setFresh((now) => (now === key ? null : now)), UNDO_LIFETIME);
        }
        // Spec 7.4: a drop takes the column's first status (lanes are keyed by column name).
        const status = laneChanged ? board.columns.find((c) => c.name === lane)!.statuses[0].name : undefined;
        const move = (confirm: boolean) =>
            router.post(
                route('issues.move', key),
                { ...(status ? { status } : {}), ...placement(index, cards), ...(confirm ? { confirm } : {}) },
                {
                    preserveScroll: true,
                    preserveState: true,
                    onSuccess: () => say('moved'),
                    onError: (failed) => {
                        const questions = moveQuestions(failed);
                        if (!questions.length) return reset();
                        say('confirm');
                        ask({
                            title: `Move ${key} to ${status}?`,
                            warnings: questions.map((text) => ({ text })),
                            confirmLabel: `Move to ${status}`,
                            run: () => move(true),
                            cancel: () => {
                                reset();
                                say('kept');
                            },
                        });
                    },
                },
            );
        move(false);
    });
    // 3-R15: others' changes reload the board (and an open peek), never under a card being dragged.
    useLiveReload(useProjectChannel(project.id), ['board', 'active_sprint', 'peek'], { paused: () => active !== null });
    // Cards slide to where the server puts them; measuring stops while dragging, where dnd-kit moves them.
    const layoutDep = active ? 'drag' : lanes;
    const [creating, setCreating] = useState(false);
    const [completing, setCompleting] = useState(false);
    const openCreate = useCallback(() => setCreating(true), []);
    useCreateShortcut(openCreate, can.contribute);
    const total = board.columns.reduce((n, c) => n + c.issues.length, 0);
    const hasFilters = Object.keys(filter).length > 0;
    const visit = (next: Filter) => router.get(route('projects.show', project.key), queryFor(next), { preserveState: true, preserveScroll: true, replace: true });
    const clearFilters = () => visit({});
    const sprintValue = filter.sprint as string[] | undefined;
    const sprintOnly = !!sprint && sprintValue?.length === 1 && (sprintValue[0] === 'current' || sprintValue[0] === sprint.name);
    // 9-D1: epics and initiatives (levels 1 and up) aren't on the board.
    const { issue_types } = usePage<PageProps>().props;
    const barOptions = useMemo(
        () => ({ ...filter_options, types: filter_options.types.filter((t) => (issue_types.find((x) => x.name === t)?.level ?? 0) < 1) }),
        [filter_options, issue_types],
    );

    return (
        <AuthenticatedLayout
            project={project}
            header={
                // The board shows every issue unless filtered, so the sprint is the title only when the board is scoped to it.
                <ProjectHeader project={project} title={sprintOnly ? sprint!.name : `${project.key} board`}>
                    {sprint && (
                        <span className="text-muted" title={sprint.end_date ? `${sprint.start_date} to ${sprint.end_date}` : undefined}>
                            {!sprintOnly && (
                                <Link href={route('projects.show', [project.key, { sprint: 'active' }])} className="font-medium text-primary hover:underline">
                                    {sprint.name}
                                </Link>
                            )}
                            {!sprintOnly && sprint.end_date && ' · '}
                            {sprint.end_date && daysLeft(sprint.end_date)}
                        </span>
                    )}
                    {sprint && can.contribute && <SecondaryButton onClick={() => setCompleting(true)}>Complete sprint</SecondaryButton>}
                    {can.contribute && <PrimaryButton onClick={openCreate}>Create issue</PrimaryButton>}
                </ProjectHeader>
            }
        >
            <Head title={`${project.key} board`} />

            <div className="px-4 pb-4 md:px-8">
                {sprintOnly && sprint?.goal && <p className="-mt-1 mb-3 text-muted">{sprint.goal}</p>}
                <div className="mb-4 space-y-2">
                    <FilterBar filter={filter} options={barOptions} onChange={visit} onClear={clearFilters} count={total} saved={{ items: saved_filters, saveTo: save_to }} />
                    {/* 10-R11: remembered per person for this board. */}
                    <div className="flex flex-wrap items-center gap-3 text-sm text-muted">
                        <label className="flex items-center gap-2">
                            Swimlanes
                            <select className={selectClass} value={preferences.swimlanes} onChange={(e) => savePreference({ swimlanes: e.target.value as Swimlanes })}>
                                <option value="none">None</option>
                                <option value="assignee">Assignee</option>
                                <option value="epic">Epic</option>
                                <option value="priority">Priority</option>
                            </select>
                        </label>
                        <label className="flex items-center gap-2">
                            Density
                            <select className={selectClass} value={preferences.density ?? ''} onChange={(e) => savePreference({ density: (e.target.value || null) as Density })}>
                                <option value="">Automatic</option>
                                <option value="comfortable">Comfortable</option>
                                <option value="compact">Compact</option>
                            </select>
                        </label>
                    </div>
                </div>

                {board.truncated && (
                    <p className="mb-3 rounded-ctl tint-warn px-3 py-2">
                        Showing the first 500 issues. Use filters to narrow the board.
                    </p>
                )}

                {total === 0 && !hasFilters ? (
                    <EmptyState
                        icon={Inbox}
                        title="No issues yet."
                        hint={can.contribute ? 'Create your first issue.' : undefined}
                        action={can.contribute ? { label: 'Create issue', onClick: openCreate, shortcut: 'C' } : undefined}
                    />
                ) : total === 0 ? (
                    <EmptyState icon={Inbox} title="No issues match these filters." hint="Try removing a filter." action={{ label: 'Clear filters', onClick: clearFilters }} />
                ) : (
                    <DndContext sensors={sensors} collisionDetection={closestCorners} {...handlers}>
                        {(() => {
                            const cardsOf = (column: string) => swimlanes.flatMap((l) => lanes[cellKey(l.key, column)] ?? []);
                            const head = (column: BoardColumn) => (
                                <ColumnHead
                                    column={column}
                                    cards={cardsOf(column.name)}
                                    unit={project.estimate_unit ?? 'points'}
                                    clearedUrl={route('projects.issues.index', [project.key, clearedQuery(filter, column.statuses.map((st) => st.name))])}
                                    onLimit={can.manage ? () => setLimiting(column) : undefined}
                                />
                            );
                            const lane = (column: BoardColumn, swimlane: string, tall: boolean, top?: ReactNode) => (
                                <Lane
                                    key={cellKey(swimlane, column.name)}
                                    id={cellKey(swimlane, column.name)}
                                    name={column.name}
                                    head={top}
                                    tall={tall}
                                    compact={isCompact(preferences.density, cardsOf(column.name).length)}
                                    cards={lanes[cellKey(swimlane, column.name)] ?? []}
                                    draggable={can.contribute}
                                    fresh={fresh}
                                    busy={busy}
                                    onBusy={setBusy}
                                    layoutDep={layoutDep}
                                />
                            );
                            return board.lanes === null ? (
                                <div className="flex snap-x items-start gap-2.5 overflow-x-auto pb-4">{board.columns.map((c) => lane(c, 'none', true, head(c)))}</div>
                            ) : (
                                <div className="overflow-x-auto pb-4">
                                    <div className="w-max space-y-2.5">
                                        <div className="flex gap-2.5">
                                            {board.columns.map((c) => (
                                                <div key={c.name} className="w-[280px] min-w-column-min-w shrink-0 rounded-col bg-card-2 p-2.5">
                                                    {head(c)}
                                                </div>
                                            ))}
                                        </div>
                                        {board.lanes.map((l) => (
                                            <section key={l.key} aria-label={`${l.name} swimlane`}>
                                                <h3 className="sticky left-0 inline-block px-1.5 pb-1.5 text-md text-text">
                                                    {l.name} <span className="text-sm text-muted">{board.columns.reduce((n, c) => n + (lanes[cellKey(l.key, c.name)]?.length ?? 0), 0)}</span>
                                                </h3>
                                                <div className="flex items-start gap-2.5">{board.columns.map((c) => lane(c, l.key, false))}</div>
                                            </section>
                                        ))}
                                    </div>
                                </div>
                            );
                        })()}
                        <DragOverlay dropAnimation={css('drop')}>
                            {active ? (
                                <motion.div initial={{ scale: 1, rotate: 0 }} animate={{ scale: 1.04, rotate: 1.5, transition: transition('lift') }}>
                                    <CardView card={active} dragging />
                                </motion.div>
                            ) : null}
                        </DragOverlay>
                    </DndContext>
                )}
                {/* Accessibility page: each move is announced politely, whether made with the mouse or the keyboard. */}
                <p role="status" aria-live="polite" className="sr-only">
                    {moved}
                </p>
            </div>

            {sprint && (
                <CompleteSprintModal
                    project={project}
                    sprint={completing ? sprint : null}
                    planned={options.sprints.filter((n) => n !== sprint.name)}
                    onClose={() => setCompleting(false)}
                />
            )}
            {can.contribute && (
                <IssueFormModal show={creating} onClose={() => setCreating(false)} projectKey={project.key} options={options} />
            )}
            {warning}
            <WipLimitModal project={project.key} column={limiting} onClose={() => setLimiting(null)} />
            <IssueDrawer />
        </AuthenticatedLayout>
    );
}

const daysLeft = (end: string) => {
    const days = Math.ceil((new Date(`${end}T23:59:59`).getTime() - Date.now()) / 86_400_000);
    return days < 0 ? 'Sprint ended' : `${days} day${days === 1 ? '' : 's'} left`;
};

// Sortable and drop timings come from motion.ts, so reduced motion turns them off with everything else.
const css = (moment: 'lift' | 'drop') => {
    const t = transition(moment);
    return { duration: t.duration * 1000, easing: `cubic-bezier(${t.ease.join(',')})` };
};

/** Design system BoardColumn header: status square, name, count (or "4 / 3" against a WIP limit), the estimate total in the project's unit, cleared Done issues. */
function ColumnHead({ column, cards, unit, clearedUrl, onLimit }: { column: BoardColumn; cards: Card[]; unit: EstimateUnit; clearedUrl: string; onLimit?: () => void }) {
    const { name, statuses } = column;
    // Totals and counts follow a drop at once (the cards on screen), and the server's count once it reloads.
    const total = cards.reduce((sum, c) => sum + (c.estimate ?? 0), 0);
    const shown = column.issues.length;
    const wip = wipNote((column.wip_count ?? 0) + cards.length - shown, column.wip_limit);

    return (
        <>
            <h3 className="flex items-center gap-2 px-1.5 pt-1 text-md text-text">
                <span aria-hidden="true" className={`h-[9px] w-[9px] shrink-0 rounded-[3px] ${categoryDot(statuses[0].category, statuses[0].color)}`} />
                <span className="truncate">{name}</span>
                {wip ? (
                    <span className={`rounded-pill px-2 text-xs ${wip.over ? 'tint-warn' : 'bg-well text-muted'}`} title={`WIP limit ${column.wip_limit}${wip.over ? ': over the limit' : ''}`}>
                        {wip.text}
                        {wip.over && <span className="sr-only"> (over the WIP limit)</span>}
                    </span>
                ) : (
                    <span className="rounded-pill bg-well px-2 text-xs text-muted">{cards.length}</span>
                )}
                {onLimit && (
                    <button type="button" onClick={onLimit} className="ms-auto rounded-ctl p-1 text-muted hover:bg-well hover:text-text" aria-label={`WIP limit for ${name}`} title="WIP limit">
                        <Gauge className="h-4 w-4" aria-hidden="true" />
                    </button>
                )}
            </h3>
            <p className="px-1.5 pb-2.5 pt-1 text-sm text-muted">
                <span className="text-xl text-text">{unitLabel(total, unit)}</span> · {cards.length} {cards.length === 1 ? 'issue' : 'issues'}
                {column.cleared > 0 && (
                    <>
                        {' · '}
                        <Link href={clearedUrl} className="hover:underline" title="Done issues cleared from the board; they stay in the list and in reports">
                            {column.cleared} cleared · Show
                        </Link>
                    </>
                )}
            </p>
        </>
    );
}

/** Design system BoardColumn body: one column (or one swimlane's part of it) as a drop target; compact cards and "Show N more" per 5.1. */
function Lane({ id, name, head, tall, compact, cards, draggable, fresh, busy, onBusy, layoutDep }: { id: string; name: string; head?: ReactNode; tall: boolean; compact: boolean; cards: Card[]; draggable: boolean; fresh: string | null; busy: string | null; onBusy: (key: string | null) => void; layoutDep: unknown }) {
    const { setNodeRef, isOver } = useLaneDroppable(id);
    const [all, setAll] = useState(false);
    const shown = all ? cards : cards.slice(0, SHOW_FIRST);

    return (
        <section
            ref={setNodeRef}
            aria-label={`${name} column`}
            className={`flex w-[280px] min-w-column-min-w shrink-0 snap-start flex-col rounded-col border p-2.5 transition-colors duration-instant ${tall ? 'min-h-[calc(100vh-17rem)]' : 'min-h-24'} ${
                isOver ? 'border-c-cobalt tint-cobalt' : 'border-transparent bg-card-2'
            }`}
        >
            {head}
            <SortableContext items={shown.map((c) => c.key)} strategy={verticalListSortingStrategy}>
                <ul className="flex min-h-16 flex-1 flex-col gap-2">
                    {shown.map((card) => (
                        <SortableCard key={card.key} card={card} compact={compact} disabled={!draggable} chip={fresh === card.key || busy === card.key} onBusy={(b) => onBusy(b ? card.key : null)} layoutDep={layoutDep} />
                    ))}
                    {cards.length === 0 && (
                        <li>
                            <EmptyState compact title={`Nothing in ${name}.`} hint={draggable ? 'Drag an issue here.' : undefined} />
                        </li>
                    )}
                </ul>
            </SortableContext>
            {shown.length < cards.length && (
                <button type="button" onClick={() => setAll(true)} className="mt-2 rounded-ctl px-2 py-1 text-sm text-primary hover:bg-well">
                    Show {cards.length - shown.length} more
                </button>
            )}
        </section>
    );
}

/** 10-R10: a project Admin sets or clears a column's WIP limit (warn, don't block). */
function WipLimitModal({ project, column, onClose }: { project: string; column: BoardColumn | null; onClose: () => void }) {
    const form = useForm<{ limit: string }>({ limit: '' });
    useEffect(() => form.setData('limit', column?.wip_limit ? String(column.wip_limit) : ''), [column]); // eslint-disable-line react-hooks/exhaustive-deps
    const save = (limit: string) => {
        if (!column) return;
        form.transform(() => ({ limit: limit === '' ? null : Number(limit) }));
        form.put(route('projects.columns.wip-limit', [project, column.id]), { preserveScroll: true, preserveState: true, onSuccess: onClose });
    };

    return (
        <Modal show={column !== null} onClose={onClose} maxWidth="sm">
            <form
                className="space-y-4 p-6"
                onSubmit={(e) => {
                    e.preventDefault();
                    save(form.data.limit);
                }}
            >
                <DialogTitle className="text-heading-2xl text-text">WIP limit for {column?.name}</DialogTitle>
                <p className="text-sm text-muted">Moving a card in past the limit asks first; nothing is blocked.</p>
                <div>
                    <InputLabel htmlFor="wip-limit" value="Most issues in this column" />
                    <TextInput id="wip-limit" type="number" min={1} max={999} className="mt-1 w-full" value={form.data.limit} onChange={(e) => form.setData('limit', e.target.value)} placeholder="No limit" />
                    <InputError message={form.errors.limit} className="mt-1" />
                </div>
                <div className="flex justify-end gap-2">
                    {column?.wip_limit && (
                        <SecondaryButton disabled={form.processing} onClick={() => save('')}>
                            Remove limit
                        </SecondaryButton>
                    )}
                    <SecondaryButton onClick={onClose}>Cancel</SecondaryButton>
                    <PrimaryButton disabled={form.processing}>Save</PrimaryButton>
                </div>
            </form>
        </Modal>
    );
}

function SortableCard({ card, compact, disabled, chip, onBusy, layoutDep }: { card: Card; compact: boolean; disabled: boolean; chip: boolean; onBusy: (busy: boolean) => void; layoutDep: unknown }) {
    const { attributes, listeners, setNodeRef, transform, transition: sliding, isDragging } = useSortable({ id: card.key, disabled, transition: css('drop') });

    return (
        <li ref={setNodeRef} style={{ transform: CSS.Transform.toString(transform), transition: sliding }} {...attributes} {...listeners} className="rounded-item">
            {/* layoutId: a card another person moves to another column slides there. Position only, so the ghost doesn't stretch. */}
            <motion.div layout="position" layoutId={card.key} layoutDependency={layoutDep} transition={transition('drop')}>
                {/* The dashed ghost marks where the card will land. */}
                {isDragging ? <div className={`${compact ? 'h-14' : 'h-[88px]'} rounded-item border border-dashed border-line-2`} /> : <CardView card={card} compact={compact} chip={chip ? { editable: !disabled, onBusy } : undefined} />}
            </motion.div>
        </li>
    );
}

const dueState = (date: string) => {
    const days = Math.ceil((new Date(`${date}T23:59:59`).getTime() - Date.now()) / 86_400_000);
    return days < 0 ? 'overdue' : days <= 2 ? 'soon' : 'later';
};

/** Design system IssueCard: type chip and key, two-line title, labels, then estimate, priority, due date and assignee. */
function CardView({ card, dragging = false, compact = false, chip }: { card: Card; dragging?: boolean; compact?: boolean; chip?: { editable: boolean; onBusy: (busy: boolean) => void } }) {
    const due = card.due_date ? dueState(card.due_date) : null;
    // Closed without being done (Won't do, Duplicate…): stays on the board dimmed, with the resolution named in text.
    const dimmed = !!card.resolution && card.resolution !== 'done';
    if (compact) {
        // Spec 5.1 compact density: key and title only.
        return (
            <div className={`rounded-item border bg-card px-3 py-2 text-text ${dimmed ? 'opacity-60' : ''} ${dragging ? 'border-line-2 shadow-lift' : 'border-transparent shadow-xs hover:border-line-2'}`}>
                <div className="flex items-center gap-2">
                    <IssueTypeIcon type={card.type} />
                    <span className="text-2xs text-muted">{card.key}</span>
                    {card.blocked && <Ban className="h-3.5 w-3.5 text-t-bad" aria-label="Blocked" />}
                </div>
                <Link href={issueUrl(card.key)} onClick={onPeekClick(card.key)} title={card.title} className="mt-1 line-clamp-1 break-words text-md text-text hover:underline">
                    {card.title}
                </Link>
                {dimmed && <p className="text-sm text-muted">{resolutionLabels[card.resolution!]}</p>}
            </div>
        );
    }

    return (
        <div className={`rounded-item border bg-card p-3 text-text ${dimmed ? 'opacity-60' : ''} ${dragging ? 'border-line-2 shadow-lift' : 'border-transparent shadow-xs hover:border-line-2'}`}>
            <div className="flex items-center gap-2">
                <IssueTypeIcon type={card.type} />
                <span className="text-2xs text-muted" title={card.parent ? `Parent: ${card.parent}` : undefined}>
                    {card.key}
                </span>
            </div>
            <Link href={issueUrl(card.key)} onClick={onPeekClick(card.key)} title={card.title} className="mt-1.5 line-clamp-2 break-words text-md text-text hover:underline">
                {card.title}
            </Link>
            {dimmed && <p className="mt-1 text-sm text-muted">{resolutionLabels[card.resolution!]}</p>}
            {chip && card.resolution && (
                <div className="mt-2">
                    <ResolutionChip issueKey={card.key} version={card.version} resolution={card.resolution} editable={chip.editable} onBusy={chip.onBusy} />
                </div>
            )}
            {card.labels.length > 0 && <p className="mt-1 truncate text-sm text-muted">{card.labels.join(' · ')}</p>}
            {card.card_fields && card.card_fields.length > 0 && (
                <ul className="mt-2 flex flex-wrap gap-1">
                    {card.card_fields.map((f) => (
                        <li key={f.key} title={`${f.name}: ${cellText(f, f.value)}`} className="inline-flex max-w-full items-center gap-1 rounded-pill bg-well px-2 text-xs text-muted">
                            {f.type === 'user' && <Avatar name={cellText(f, f.value)} email={(f.value as { email?: string }).email} />}
                            <span className="truncate">{pillText(f, f.value)}</span>
                        </li>
                    ))}
                </ul>
            )}
            <div className="mt-2 flex items-center gap-2 text-sm text-muted">
                {card.estimate !== null && <span>{unitLabel(card.estimate, card.estimate_unit)}</span>}
                <PriorityIcon priority={card.priority} />
                {card.due_date && (
                    <span className={`flex items-center gap-1 ${due === 'overdue' ? 'text-t-bad' : due === 'soon' ? 'text-t-warn' : ''}`}>
                        {due === 'overdue' ? <CircleAlert className="h-3.5 w-3.5" aria-hidden="true" /> : <Calendar className="h-3.5 w-3.5" aria-hidden="true" />}
                        {due === 'overdue' ? 'Overdue ' : 'Due '}
                        {new Date(`${card.due_date}T00:00:00`).toLocaleDateString(undefined, { month: 'short', day: 'numeric' })}
                    </span>
                )}
                {card.blocked && (
                    <span className="flex items-center gap-1 text-t-bad">
                        <Ban className="h-3.5 w-3.5" aria-hidden="true" />
                        Blocked
                    </span>
                )}
                <PrBadge pr={card.pr} />
                {card.assignee && <Avatar name={card.assignee.name} email={card.assignee.email} className="ms-auto" />}
            </div>
        </div>
    );
}
