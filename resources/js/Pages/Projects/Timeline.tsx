import TimelineArrows from '@/Components/Charts/TimelineArrows';
import DateShiftDialog from '@/Components/DateShiftDialog';
import EmptyState from '@/Components/EmptyState';
import IssueDrawer from '@/Components/IssueDrawer';
import IssueTypeIcon, { typeTints } from '@/Components/IssueTypeIcon';
import { ProjectHeader } from '@/Components/ProjectNav';
import WarningConfirm from '@/Components/WarningConfirm';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { peek } from '@/issueUrl';
import { barBox, DAY_PX, datesToSave, DragMode, dragDates, dragGuard, isEmpty, Own, range, spoken, ticks, xOf, Zoom, ZOOMS } from '@/timeline';
import { Issue, PageProps, Project } from '@/types';
import { useLiveReload, useProjectChannel } from '@/useLiveReload';
import { Head, router, usePage } from '@inertiajs/react';
import { CalendarRange, ChevronDown, ChevronRight } from 'lucide-react';
import { PointerEvent, useLayoutEffect, useRef, useState } from 'react';

interface Row {
    key: string;
    title: string;
    type: string;
    level: number;
    start: string | null;
    due: string | null;
    derived: boolean;
    own_dates: Own;
    progress: number | null;
    parent: string | null;
    has_children: boolean;
    version: number;
}

interface TimelineData {
    rows: Row[];
    arrows: { from: string; to: string }[];
    releases: { name: string; date: string; status: string }[];
    unscheduled: Row[];
    today: string;
    unit: string;
    truncated: boolean;
    limits: { roots: number; children: number };
}

interface Drag {
    row: Row;
    mode: DragMode;
    x: number;
    dx: number;
}

const ROW = 44;
const HEAD = 40;

/**
 * Spec 7.13, 10-R12 (design system Timeline): Initiatives and Epics as bars with progress, today's line, release markers
 * and precedes arrows. Dragging a bar or its ends is an ordinary issue update (date shift, conflict, Undo as on the issue
 * page); each bar is also a button that opens the drawer, where the dates can be edited without dragging.
 */
export default function Timeline({ project, timeline, expand, can }: { project: Project; timeline: TimelineData; expand: string[]; can: { edit: boolean } }) {
    const { flash, peek: peeked, issue_types } = usePage<PageProps & { flash?: { dateShift?: { key: string } | null }; peek?: { key: string } | null }>().props;
    const [zoom, setZoom] = useState<Zoom>('months');
    const [drag, setDrag] = useState<Drag | null>(null);
    const [ownDates, setOwnDates] = useState<{ row: Row; start: string; due: string } | null>(null);
    const scroller = useRef<HTMLDivElement>(null);
    const labels = useRef<HTMLDivElement>(null);
    const [guard] = useState(dragGuard);
    useLiveReload(useProjectChannel(project.id), ['timeline', 'peek'], { paused: () => drag !== null || ownDates !== null });

    const { rows, unscheduled } = timeline;
    const { from, to } = range([...rows.flatMap((r) => [r.start, r.due]), ...timeline.releases.map((r) => r.date)], timeline.today, zoom);
    const width = xOf(to, from, zoom);
    const clip = (x: number) => Math.min(Math.max(x, 0), width);
    const units = ticks(from, to, zoom);
    const index = new Map(rows.map((r, i) => [r.key, i]));
    const byKey = new Map(rows.map((r) => [r.key, r]));

    // While dragging, the dragged bar shows where it would land.
    const datesOf = (r: Row) => (drag?.row.key === r.key ? dragDates(r.start!, r.due!, drag.dx, drag.mode, zoom, r.own_dates) : { start: r.start!, due: r.due! });
    const editable = (r: Row) => can.edit && r.key.startsWith(`${project.key}-`);

    const toggle = (key: string) => {
        const next = expand.includes(key) ? expand.filter((k) => k !== key) : [...expand, key];
        router.get(route('projects.timeline', project.key), { expand: next }, { preserveState: true, preserveScroll: true, only: ['timeline', 'expand'] });
    };
    // Only the bar's own dates and the edge that was dragged are saved (a due-only bar stays due-only).
    const save = (r: Row, mode: DragMode, dates: { start: string; due: string }) =>
        router.patch(route('issues.update', r.key), { version: r.version, ...datesToSave(r.own_dates, mode, dates) }, { preserveScroll: true, preserveState: true });

    const down = (e: PointerEvent<HTMLElement>, row: Row, mode: DragMode) => {
        // Every press starts clean, so an earlier drag never swallows a click (or Enter) that opens the drawer.
        guard.press();
        if (!editable(row) || e.button !== 0) return;
        e.stopPropagation();
        e.currentTarget.setPointerCapture(e.pointerId);
        setDrag({ row, mode, x: e.clientX, dx: 0 });
    };
    const move = (e: PointerEvent) => {
        if (!drag) return;
        const dx = e.clientX - drag.x;
        guard.move(dx);
        setDrag({ ...drag, dx });
    };
    const up = () => {
        if (!drag) return;
        const { row, mode } = drag;
        const dates = datesOf(row);
        setDrag(null);
        if (!guard.moved() || (dates.start === row.start && dates.due === row.due)) return;
        // 10-R12: a bar spanning its children gets dates of its own only once the person says so.
        if (row.derived) setOwnDates({ row, ...dates });
        else save(row, mode, dates);
    };

    const tint = (type: string) => typeTints[issue_types?.find((t) => t.name === type)?.color ?? 'slate'] ?? typeTints.slate;
    const label = (r: Row, dates: { start: string; due: string }) =>
        `${r.key} ${r.title}, ${spoken(dates.start, dates.due)}${r.derived ? ' (from its children)' : ''}, ${r.progress === null ? 'no estimates' : `${r.progress}% done`}`;
    // A child outside its parent's dates gets a warn dot (design system rule).
    const outside = (r: Row) => {
        const p = r.parent ? byKey.get(r.parent) : undefined;
        return !!(p?.start && p.due && r.start && r.due && (r.start < p.start || r.due > p.due));
    };
    const shiftRow = flash?.dateShift ? byKey.get(flash.dateShift.key) : undefined;

    const arrows = timeline.arrows.flatMap((a) => {
        const s = byKey.get(a.from)!;
        const t = byKey.get(a.to)!;
        const [sd, td] = [datesOf(s), datesOf(t)];
        return [{ ...a, x1: clip(xOf(sd.due, from, zoom) + DAY_PX[zoom]), y1: HEAD + index.get(a.from)! * ROW + ROW / 2, x2: clip(xOf(td.start, from, zoom)), y2: HEAD + index.get(a.to)! * ROW + ROW / 2 }];
    });

    // On load and on each zoom, today sits a third of the way into the visible lanes (range() always holds today).
    useLayoutEffect(() => {
        const el = scroller.current;
        if (!el) return;
        const lanes = el.clientWidth - (labels.current?.offsetWidth ?? 0);
        el.scrollLeft = Math.max(xOf(timeline.today, from, zoom) - lanes / 3, 0);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [zoom]);

    return (
        <AuthenticatedLayout project={project} header={<ProjectHeader project={project} title="Timeline" crumbs={[{ label: 'Timeline', href: route('projects.timeline', project.key) }]} />}>
            <Head title={`${project.key} Timeline`} />
            <div className="space-y-4 px-4 pb-10 md:px-8">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div role="group" aria-label="Zoom" className="inline-flex rounded-ctl bg-well p-0.5">
                        {ZOOMS.map((z) => (
                            <button
                                key={z}
                                type="button"
                                aria-pressed={zoom === z}
                                onClick={() => setZoom(z)}
                                className={`inline-flex h-control-h-sm items-center rounded-ctl px-3 text-md capitalize ${zoom === z ? 'bg-card text-text shadow-xs' : 'text-muted hover:text-text'}`}
                            >
                                {z}
                            </button>
                        ))}
                    </div>
                    {timeline.truncated && <p className="text-sm text-muted">Showing the first {timeline.limits.roots} epics and {timeline.limits.children} children. Open fewer to see the rest.</p>}
                </div>

                {isEmpty({ rows, unscheduled, releases: timeline.releases }) ? (
                    <EmptyState icon={CalendarRange} title="No epics or initiatives yet" hint="Epics and initiatives show here as bars once they have start or due dates, or children with dates." />
                ) : (
                    <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_16rem]">
                        <div ref={scroller} className="overflow-x-auto rounded-card border border-line bg-card">
                            {/* w-max: the row is as wide as its content, so the sticky labels stay put across the whole scroll. */}
                            <div className="flex w-max min-w-full">
                                {/* Labels stay put while the lanes scroll; on a phone they shrink to keys. */}
                                <div ref={labels} className="sticky left-0 z-10 w-24 shrink-0 border-r border-line bg-card sm:w-52">
                                    <div className="flex items-center border-b border-line px-3 text-sm text-muted" style={{ height: HEAD }}>
                                        Epics
                                    </div>
                                    {rows.map((r) => (
                                        <div key={r.key} className={`flex items-center gap-1.5 border-b border-line pr-2 text-md ${r.parent ? 'pl-5 sm:pl-8' : 'pl-2'}`} style={{ height: ROW }}>
                                            {r.has_children ? (
                                                <button type="button" onClick={() => toggle(r.key)} aria-expanded={expand.includes(r.key)} aria-label={`${expand.includes(r.key) ? 'Hide' : 'Show'} ${r.key}'s children`} className="rounded-xs text-muted hover:text-text">
                                                    {expand.includes(r.key) ? <ChevronDown className="h-4 w-4" aria-hidden="true" /> : <ChevronRight className="h-4 w-4" aria-hidden="true" />}
                                                </button>
                                            ) : (
                                                <span className="w-4 shrink-0" />
                                            )}
                                            <IssueTypeIcon type={r.type} className="hidden sm:inline-flex" />
                                            <span className="shrink-0 text-sm text-muted">{r.key}</span>
                                            <span className={`hidden truncate sm:inline ${r.parent ? 'text-muted' : 'text-text'}`}>{r.title}</span>
                                        </div>
                                    ))}
                                </div>

                                <div className="relative shrink-0" style={{ width, height: HEAD + rows.length * ROW }}>
                                    <div className="absolute inset-x-0 top-0 border-b border-line" style={{ height: HEAD }}>
                                        {units.map((u) => (
                                            <span key={u.label} className="absolute top-0 truncate border-l border-line px-2 text-sm leading-10 text-muted" style={{ left: u.x, width: u.width, height: HEAD }}>
                                                {u.label}
                                            </span>
                                        ))}
                                        {timeline.releases.map((v) => (
                                            <span
                                                key={v.name}
                                                title={`Release ${v.name}, ${spoken(v.date, v.date)}${v.status === 'released' ? ' (released)' : ''}`}
                                                className={`absolute bottom-1 h-3 w-3 -translate-x-1/2 rotate-45 rounded-xs ${v.status === 'released' ? 'bg-c-good' : 'border-2 border-c-good bg-card'}`}
                                                style={{ left: clip(xOf(v.date, from, zoom) + DAY_PX[zoom] / 2) }}
                                            >
                                                <span className="sr-only">
                                                    Release {v.name}, {spoken(v.date, v.date)}
                                                </span>
                                            </span>
                                        ))}
                                    </div>
                                    {units.map((u) => (
                                        <span key={u.label} aria-hidden="true" className="absolute bottom-0 border-l border-line" style={{ left: u.x, top: HEAD }} />
                                    ))}
                                    <span aria-hidden="true" title={`Today, ${spoken(timeline.today, timeline.today)}`} className="absolute bottom-0 top-0 z-[1] w-0.5 bg-c-bad" style={{ left: xOf(timeline.today, from, zoom) + DAY_PX[zoom] / 2 }} />
                                    <TimelineArrows arrows={arrows} width={width} height={HEAD + rows.length * ROW} />

                                    {rows.map((r, i) => {
                                        const dates = datesOf(r);
                                        const canDrag = editable(r);
                                        const box = barBox(dates.start, dates.due, from, width, zoom);
                                        return (
                                            <div key={r.key} className="absolute inset-x-0 border-b border-line" style={{ top: HEAD + i * ROW, height: ROW }}>
                                                {/* The button is at least MIN_HIT wide so a one-day bar has a middle to grab; the tinted span is the exact dates. */}
                                                <button
                                                    type="button"
                                                    aria-label={label(r, dates)}
                                                    onClick={() => guard.click() || peek(r.key)}
                                                    onPointerDown={(e) => down(e, r, 'move')}
                                                    onPointerMove={move}
                                                    onPointerUp={up}
                                                    onPointerCancel={() => setDrag(null)}
                                                    className={`absolute top-2.5 h-6 rounded-item ${canDrag ? 'cursor-grab touch-none active:cursor-grabbing' : ''}`}
                                                    style={{ left: box.left, width: box.width }}
                                                >
                                                    <span className={`absolute inset-y-0 flex items-center overflow-hidden rounded-item border text-sm ${r.derived ? 'border-dashed' : ''} border-line-2 ${tint(r.type)}`} style={{ left: box.inner, width: box.span }}>
                                                        {r.progress !== null && <span aria-hidden="true" className="absolute inset-y-0 left-0 bg-current opacity-20" style={{ width: `${r.progress}%` }} />}
                                                        <span className="relative truncate px-2">
                                                            {r.title}
                                                            {r.progress !== null && ` · ${r.progress}%`}
                                                        </span>
                                                        {canDrag && box.handles && (
                                                            <>
                                                                <span aria-hidden="true" onPointerDown={(e) => down(e, r, 'start')} className="absolute inset-y-0 left-0 w-2 cursor-ew-resize" />
                                                                <span aria-hidden="true" onPointerDown={(e) => down(e, r, 'end')} className="absolute inset-y-0 right-0 w-2 cursor-ew-resize" />
                                                            </>
                                                        )}
                                                    </span>
                                                </button>
                                                {outside(r) && (
                                                    <span title={`Outside ${r.parent}'s dates`} className="absolute top-1 h-2 w-2 rounded-full bg-c-warn" style={{ left: box.left + box.inner - 4 }}>
                                                        <span className="sr-only">Outside {r.parent}'s dates</span>
                                                    </span>
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>
                            </div>
                        </div>

                        <section aria-labelledby="unscheduled" className="rounded-card border border-line bg-card p-4">
                            <h2 id="unscheduled" className="text-lg text-text">
                                Unscheduled
                            </h2>
                            {unscheduled.length === 0 ? (
                                <p className="mt-2 text-sm text-muted">Everything here has dates.</p>
                            ) : (
                                <ul className="mt-2 space-y-1">
                                    {unscheduled.map((r) => (
                                        <li key={r.key}>
                                            <button type="button" onClick={() => peek(r.key)} className={`flex w-full items-center gap-2 rounded-item px-2 py-1.5 text-left text-md hover:bg-card-2 ${r.parent ? 'pl-6' : ''}`}>
                                                <IssueTypeIcon type={r.type} />
                                                <span className="shrink-0 text-sm text-muted">{r.key}</span>
                                                <span className="truncate text-text">{r.title}</span>
                                            </button>
                                        </li>
                                    ))}
                                </ul>
                            )}
                            <p className="mt-3 text-sm text-muted">Open one to give it dates.</p>
                        </section>
                    </div>
                )}
            </div>

            {shiftRow && peeked?.key !== shiftRow.key && <DateShiftDialog issue={{ key: shiftRow.key, version: shiftRow.version } as Issue} />}
            <WarningConfirm
                open={ownDates !== null}
                title={`Give ${ownDates?.row.key} its own dates?`}
                warnings={ownDates ? [{ text: `${ownDates.row.key} spans its children's dates now. It would run ${spoken(ownDates.start, ownDates.due)} whatever its children do.` }] : []}
                confirmLabel="Set its dates"
                onConfirm={() => {
                    if (ownDates) save(ownDates.row, 'move', ownDates);
                    setOwnDates(null);
                }}
                onCancel={() => setOwnDates(null)}
            />
            <IssueDrawer />
        </AuthenticatedLayout>
    );
}
