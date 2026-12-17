import WidgetBody, { subtitle, titles, WidgetData } from '@/Components/Dashboard/WidgetBody';
import WarningConfirm from '@/Components/WarningConfirm';
import WidgetFrame from '@/Components/Dashboard/WidgetFrame';
import { byPlace, Cell, changed, dropAt, place, step, Step } from '@/dashboardGrid';
import { DndContext, DragEndEvent, PointerSensor, useDraggable, useSensor, useSensors } from '@dnd-kit/core';
import { CSS } from '@dnd-kit/utilities';
import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

const cellOf = (w: WidgetData): Cell => ({ id: w.id, x: w.x, y: w.y, w: w.w, h: w.h });

function Item({ widget, cell, edit, onStep, onRemove, can }: { widget: WidgetData; cell: Cell; edit: boolean; onStep: (s: Step) => void; onRemove: () => void; can: (s: Step) => boolean }) {
    const move = useDraggable({ id: `m:${widget.id}`, disabled: !edit });
    const size = useDraggable({ id: `r:${widget.id}`, disabled: !edit });
    // Three columns from 760px, one below it (in DOM order, top to bottom): the grid lines come from CSS variables.
    const style = { '--gx': cell.x + 1, '--gy': cell.y + 1, '--gw': cell.w, '--gh': cell.h, transform: CSS.Translate.toString(move.transform) } as React.CSSProperties;

    return (
        <WidgetFrame
            title={titles[widget.type] ?? widget.type}
            subtitle={subtitle(widget)}
            edit={edit}
            can={can}
            onStep={onStep}
            onRemove={onRemove}
            frameRef={move.setNodeRef}
            frameProps={{ style, className: `md:[grid-column:var(--gx)/span_var(--gw)] md:[grid-row:var(--gy)/span_var(--gh)] ${move.isDragging ? 'z-20 opacity-90 shadow-lg' : ''}` }}
            gripProps={{ ref: move.setActivatorNodeRef, ...move.listeners, ...move.attributes }}
            resizeProps={{ ref: size.setNodeRef, ...size.listeners, ...size.attributes }}
        >
            <WidgetBody widget={widget} />
        </WidgetFrame>
    );
}

/**
 * The 3-column widget grid (10-R13). Drag the grip to move, the corner to resize, or use each widget's menu (the
 * keyboard path); the layout saves as one PUT. Under 760px it is one column in reading order and nothing drags.
 */
export default function DashboardGrid({ dashboardId, widgets, edit, onDragging }: { dashboardId: number; widgets: WidgetData[]; edit: boolean; onDragging: (on: boolean) => void }) {
    const [layout, setLayout] = useState<Cell[]>(() => widgets.map(cellOf));
    const grid = useRef<HTMLDivElement>(null);
    const sensors = useSensors(useSensor(PointerSensor, { activationConstraint: { distance: 6 } }));
    // The server's layout wins whenever it arrives (a reload, a save, another tab's change).
    const server = JSON.stringify(widgets.map(cellOf));
    useEffect(() => setLayout(JSON.parse(server)), [server]);
    // What is on screen now: the state lags the props by a render (a widget just added or removed), so every handler works from this.
    const known = new Map(layout.map((c) => [c.id, c]));
    const current = widgets.map((w) => known.get(w.id) ?? cellOf(w));

    const save = (next: Cell[]) => {
        const body = changed(widgets.map(cellOf), next);
        setLayout(next);
        if (body) {
            router.put(route('dashboards.layout', dashboardId), { widgets: body } as never, { preserveScroll: true, preserveState: true, only: ['widgets', 'flash', 'errors'], onError: () => setLayout(JSON.parse(server)) });
        }
    };
    const onStep = (id: number, how: Step) => {
        const next = step(current, id, how);
        if (next) save(next);
    };
    const [removing, setRemoving] = useState<WidgetData | null>(null);
    const remove = (id: number) => router.delete(route('dashboards.widgets.destroy', [dashboardId, id]), { preserveScroll: true, only: ['widgets', 'flash', 'errors'], onFinish: () => setRemoving(null) });

    const end = ({ active, delta }: DragEndEvent) => {
        onDragging(false);
        const el = grid.current;
        const [kind, raw] = String(active.id).split(':');
        const cell = current.find((c) => c.id === Number(raw));
        if (!el || !cell) return;
        const css = getComputedStyle(el);
        const gap = parseFloat(css.columnGap) || 0;
        const colPx = (el.clientWidth + gap) / 3;
        const rowPx = parseFloat(css.gridAutoRows) + (parseFloat(css.rowGap) || 0);
        const to = dropAt(cell, delta.x, delta.y, colPx, rowPx);
        save(place(current, cell.id, kind === 'm' ? to : { w: cell.w + (to.x! - cell.x), h: cell.h + (to.y! - cell.y) }));
    };

    const cells = new Map(current.map((c) => [c.id, c]));
    const shown = [...widgets].sort((a, b) => byPlace(cells.get(a.id)!, cells.get(b.id)!));

    return (
        <DndContext sensors={sensors} onDragStart={() => onDragging(true)} onDragEnd={end} onDragCancel={() => onDragging(false)}>
            <div ref={grid} className="grid grid-cols-1 gap-4 md:grid-cols-3 md:auto-rows-[11rem]">
                {shown.map((w) => (
                    <Item key={w.id} widget={w} cell={cells.get(w.id)!} edit={edit} onStep={(s) => onStep(w.id, s)} onRemove={() => setRemoving(w)} can={(s) => step(current, w.id, s) !== null} />
                ))}
            </div>
            <WarningConfirm
                open={removing !== null}
                title={`Remove ${removing ? (titles[removing.type] ?? removing.type) : ''}?`}
                warnings={[{ text: 'Its settings are lost; you can add the widget again.' }]}
                confirmLabel="Remove widget"
                onConfirm={() => removing && remove(removing.id)}
                onCancel={() => setRemoving(null)}
            />
        </DndContext>
    );
}
