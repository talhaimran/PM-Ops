import CustomFieldInput from '@/Components/CustomFieldInput';
import InputError from '@/Components/InputError';
import { selectClass } from '@/Components/IssueFormModal';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import { useWarningConfirm } from '@/Components/WarningConfirm';
import { isEmpty, numberProblem, removalText } from '@/customFields';
import type { FieldDef, FieldKind } from '@/types';
import { closestCenter, DndContext, DragEndEvent, KeyboardSensor, PointerSensor, useSensor, useSensors } from '@dnd-kit/core';
import { arrayMove, SortableContext, sortableKeyboardCoordinates, useSortable, verticalListSortingStrategy } from '@dnd-kit/sortable';
import { CSS } from '@dnd-kit/utilities';
import { router } from '@inertiajs/react';
import { ArrowDown, ArrowUp, GripVertical, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

export interface LibraryField {
    key: string;
    name: string;
    type: FieldKind;
    catalog: boolean;
    group: string | null;
    options: string[];
    fits_on_card: boolean;
    takes_default: boolean;
}
export interface TypeWithFields {
    id: number;
    name: string;
    fields: FieldDef[];
    description_template: string | null;
}

// Mirrors the `> 3` check in IssueTypeService::setFields; which kinds fit a card or take a default come from the server (fits_on_card, takes_default).
const MAX_CARD = 3;
const asDef = (f: LibraryField): FieldDef => ({ key: f.key, name: f.name, type: f.type, help: null, options: f.options, catalog: f.catalog, required: false, default: null, on_card: false, fits_on_card: f.fits_on_card, takes_default: f.takes_default });

/** The fields tab of one issue type (spec 7.6, 11-R9, 11-R19): order, required on create, defaults, up to 3 on cards, and the description template. */
export default function TypeFieldsEditor({ type, library, onClose }: { type: TypeWithFields | null; library: LibraryField[]; onClose: () => void }) {
    return (
        <Modal show={type !== null} onClose={onClose} maxWidth="2xl">
            {type && <Editor key={type.id} type={type} library={library} onClose={onClose} />}
        </Modal>
    );
}

function Editor({ type, library, onClose }: { type: TypeWithFields; library: LibraryField[]; onClose: () => void }) {
    const [rows, setRows] = useState<FieldDef[]>(type.fields);
    const [template, setTemplate] = useState(type.description_template ?? '');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [processing, setProcessing] = useState(false);
    const [ask, warning] = useWarningConfirm();
    const sensors = useSensors(useSensor(PointerSensor, { activationConstraint: { distance: 5 } }), useSensor(KeyboardSensor, { coordinateGetter: sortableKeyboardCoordinates }));
    const onCard = rows.filter((r) => r.on_card).length;
    const set = (key: string, patch: Partial<FieldDef>) => setRows(rows.map((r) => (r.key === key ? { ...r, ...patch } : r)));
    const moved = useRef<string | null>(null);
    const move = (i: number, by: number) => {
        moved.current = `${rows[i].key}:${by > 0 ? 'down' : 'up'}`;
        setRows(arrayMove(rows, i, i + by));
    };
    // React re-inserts the moved row's node and the button loses focus: put it back (the other arrow when this one is now disabled).
    useEffect(() => {
        const [key, dir] = (moved.current ?? '').split(':');
        moved.current = null;
        if (!key) return;
        const at = (d: string) => document.querySelector<HTMLButtonElement>(`[data-move="${window.CSS.escape(`${key}:${d}`)}"]`);
        const same = at(dir);
        (same && !same.disabled ? same : at(dir === 'up' ? 'down' : 'up'))?.focus();
    }, [rows]);
    const onDragEnd = ({ active, over }: DragEndEvent) => {
        if (over && active.id !== over.id) setRows(arrayMove(rows, rows.findIndex((r) => r.key === active.id), rows.findIndex((r) => r.key === over.id)));
    };
    const addable = library.filter((f) => !rows.some((r) => r.key === f.key));
    const groups = [...new Set(addable.map((f) => (f.catalog ? `${f.group ?? 'Other'} catalog` : 'Your fields')))];

    const visit = (method: 'put', url: string, data: Record<string, unknown>, done?: () => void) =>
        router.visit(url, {
            method,
            data: data as never,
            preserveState: true,
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => setProcessing(false),
            onSuccess: () => (setErrors({}), done?.()),
            // A plan limit has its own dialog; nothing changed, so the editor stays as it is.
            onError: (e) => setErrors(e),
        });
    const send = () =>
        visit('put', route('issue-types.fields', type.id), {
            fields: rows.map((r) => ({ field: r.key, required: r.required, on_card: r.on_card, default: isEmpty(r.default) ? null : r.default })),
        }, onClose);
    const save = () => {
        // The server's number rule, here too: a default it would refuse never leaves the page.
        const bad = rows.map((r, i) => (r.type === 'number' ? [i, numberProblem(r.name, String(r.default ?? ''))] : null)).find((x) => x && x[1]);
        if (bad) return setErrors({ [`fields.${bad[0]}.default`]: String(bad[1]) });
        const removed = type.fields.filter((f) => !rows.some((r) => r.key === f.key));
        if (removed.length === 0) return send();
        ask({
            title: `Save the fields of ${type.name}?`,
            warnings: removed.map((f) => ({ text: `${f.name} comes off ${type.name}.`, reason: removalText(type.name, f.name, f.values ?? 0) })),
            confirmLabel: 'Save fields',
            run: send,
        });
    };

    return (
        <div className="space-y-5 p-6">
            <h2 className="text-heading-2xl text-text">Fields of {type.name}</h2>

            <section aria-labelledby="type-fields">
                <h3 id="type-fields" className="text-md text-text">
                    Fields
                </h3>
                <p className="text-sm text-muted">Order here is the order on the issue. Required means required when an issue is created. Up to {MAX_CARD} fields can show on board cards.</p>
                {rows.length === 0 ? (
                    <p className="mt-2 rounded-item border border-dashed border-line-2 px-3 py-4 text-center text-sm text-muted">No fields yet. Add one below.</p>
                ) : (
                    <DndContext sensors={sensors} collisionDetection={closestCenter} onDragEnd={onDragEnd}>
                        <SortableContext items={rows.map((r) => r.key)} strategy={verticalListSortingStrategy}>
                            <ul className="mt-2 divide-y divide-line">
                                {rows.map((r, i) => (
                                    <Row key={r.key} row={r} index={i} last={i === rows.length - 1} cardFull={onCard >= MAX_CARD} errors={errors} set={set} move={move} remove={() => setRows(rows.filter((x) => x.key !== r.key))} />
                                ))}
                            </ul>
                        </SortableContext>
                    </DndContext>
                )}
                <InputError className="mt-1" message={errors.fields} />
                <div className="mt-3">
                    <label htmlFor="type-field-add" className="text-sm text-muted">
                        Add a field
                    </label>
                    <select
                        id="type-field-add"
                        className={`${selectClass} mt-1 block w-full`}
                        value=""
                        disabled={addable.length === 0}
                        onChange={(e) => {
                            const f = library.find((l) => l.key === e.target.value);
                            if (f) setRows([...rows, asDef(f)]);
                        }}
                    >
                        <option value="">{addable.length === 0 ? 'Every field is on this type' : 'Choose a field…'}</option>
                        {groups.map((g) => (
                            <optgroup key={g} label={g}>
                                {addable.filter((f) => (f.catalog ? `${f.group ?? 'Other'} catalog` : 'Your fields') === g).map((f) => (
                                    <option key={f.key} value={f.key}>
                                        {f.name}
                                    </option>
                                ))}
                            </optgroup>
                        ))}
                    </select>
                </div>
                <div className="mt-3 flex justify-end">
                    <PrimaryButton disabled={processing} onClick={save}>
                        Save fields
                    </PrimaryButton>
                </div>
            </section>

            <section aria-labelledby="type-template" className="border-t border-line pt-4">
                <h3 id="type-template" className="text-md text-text">
                    Description template
                </h3>
                <p className="text-sm text-muted">Fills the description of a new {type.name} when it is picked on the create form and the description is empty. Markdown.</p>
                <textarea aria-labelledby="type-template" rows={6} maxLength={5000} className={`${selectClass} mt-2 w-full font-mono`} value={template} onChange={(e) => setTemplate(e.target.value)} />
                <InputError className="mt-1" message={errors.description_template} />
                <div className="mt-2 flex justify-end">
                    <SecondaryButton disabled={processing} onClick={() => visit('put', route('issue-types.template', type.id), { description_template: template })}>
                        Save template
                    </SecondaryButton>
                </div>
            </section>

            <div className="flex justify-end">
                <SecondaryButton onClick={onClose}>Close</SecondaryButton>
            </div>
            {warning}
        </div>
    );
}

function Row({ row, index, last, cardFull, errors, set, move, remove }: { row: FieldDef; index: number; last: boolean; cardFull: boolean; errors: Record<string, string>; set: (key: string, patch: Partial<FieldDef>) => void; move: (i: number, by: number) => void; remove: () => void }) {
    const { attributes, listeners, setNodeRef, transform, transition } = useSortable({ id: row.key });
    const cardOk = row.fits_on_card && (row.on_card || !cardFull);
    const err = (k: string) => errors[`fields.${index}.${k}`];
    const icon = 'flex h-8 w-8 items-center justify-center rounded-ctl text-muted enabled:hover:bg-card-2 disabled:opacity-40';

    return (
        <li ref={setNodeRef} style={{ transform: CSS.Transform.toString(transform), transition }} className="space-y-2 bg-card py-3">
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                <button type="button" aria-label={`Drag ${row.name} to reorder`} className={`${icon} cursor-grab`} {...attributes} {...listeners}>
                    <GripVertical className="h-4 w-4" aria-hidden="true" />
                </button>
                <span className="min-w-0 flex-1 basis-40 truncate text-text">{row.name}</span>
                <label className="flex items-center gap-2 text-sm text-text">
                    <input type="checkbox" className="h-4 w-4 rounded-xs border-line-2 bg-card text-primary focus:ring-0 focus:ring-offset-0" checked={row.required} onChange={(e) => set(row.key, { required: e.target.checked })} />
                    Required
                </label>
                <label className={`flex items-center gap-2 text-sm ${cardOk ? 'text-text' : 'text-muted'}`} title={row.fits_on_card ? undefined : 'Text and link fields stay off cards'}>
                    <input type="checkbox" className="h-4 w-4 rounded-xs border-line-2 bg-card text-primary focus:ring-0 focus:ring-offset-0" checked={row.on_card} disabled={!cardOk} onChange={(e) => set(row.key, { on_card: e.target.checked })} />
                    On card
                </label>
                <button type="button" data-move={`${row.key}:up`} aria-label={`Move ${row.name} up`} disabled={index === 0} className={icon} onClick={() => move(index, -1)}>
                    <ArrowUp className="h-4 w-4" aria-hidden="true" />
                </button>
                <button type="button" data-move={`${row.key}:down`} aria-label={`Move ${row.name} down`} disabled={last} className={icon} onClick={() => move(index, 1)}>
                    <ArrowDown className="h-4 w-4" aria-hidden="true" />
                </button>
                <button type="button" aria-label={`Remove ${row.name} from this type`} className={icon} onClick={remove}>
                    <X className="h-4 w-4" aria-hidden="true" />
                </button>
            </div>
            {row.takes_default && (
                <div className="ps-10">
                    <label htmlFor={`default-${row.key}`} className="text-sm text-muted">
                        Default
                    </label>
                    <CustomFieldInput def={row} value={row.default} members={[]} id={`default-${row.key}`} onChange={(v) => set(row.key, { default: v })} />
                </div>
            )}
            {['field', 'required', 'on_card', 'default'].map((k) => (
                <InputError key={k} className="ps-10" message={err(k)} />
            ))}
        </li>
    );
}
