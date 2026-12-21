import { titles } from '@/Components/Dashboard/WidgetBody';
import InputError from '@/Components/InputError';
import { selectClass } from '@/Components/IssueFormModal';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import { DialogTitle } from '@headlessui/react';
import { fieldChoices } from '@/fieldColumns';
import type { PageProps } from '@/types';
import { router, usePage } from '@inertiajs/react';
import { FormEvent, useState } from 'react';

const projectTypes = ['sprint_progress', 'burndown', 'velocity', 'cumulative_flow', 'cycle_time', 'breakdown', 'created_vs_resolved', 'version_progress', 'recent_activity'];
const label = 'mb-1 block text-sm text-muted';

/** "Add widget": a type, then the settings that type needs (a project, a saved filter, a version); the server checks them again. */
export default function WidgetPicker({ open, onClose, dashboardId, types, projects, savedFilters }: { open: boolean; onClose: () => void; dashboardId: number; types: string[]; projects: { key: string; name: string }[]; savedFilters: { id: number; name: string }[] }) {
    const [type, setType] = useState(types[0]);
    const [s, setS] = useState<Record<string, string>>({});
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const set = (k: string, v: string) => setS((p) => ({ ...p, [k]: v }));
    const needsProject = projectTypes.includes(type);
    // 10-R14 / 11-R15: a breakdown can also count by a select, multi-select, person or checkbox field.
    const byFields = fieldChoices(usePage<PageProps>().props.field_defs).filter((f) => ['select', 'multi_select', 'user', 'checkbox'].includes(f.type));

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const settings: Record<string, unknown> = needsProject ? { project: s.project || projects[0]?.key } : {};
        if (type === 'breakdown') Object.assign(settings, { by: s.by || 'status', chart: s.chart || 'pie' });
        if (type === 'created_vs_resolved' && s.days) settings.days = Number(s.days);
        if (type === 'version_progress') settings.version = s.version ?? '';
        if (type === 'saved_filter') Object.assign(settings, { saved_filter: Number(s.saved_filter || savedFilters[0]?.id || 0), display: s.display || 'list' });
        router.post(route('dashboards.widgets.store', dashboardId), { type, settings } as never, {
            preserveScroll: true,
            preserveState: true,
            only: ['widgets', 'flash', 'errors'],
            onStart: () => (setBusy(true), setError(null)),
            onFinish: () => setBusy(false),
            onError: (errors) => setError(Object.values(errors)[0] ?? 'This widget could not be added.'),
            onSuccess: onClose,
        });
    };

    return (
        <Modal show={open} onClose={onClose} maxWidth="md">
            <form onSubmit={submit} className="space-y-4 p-6">
                <DialogTitle className="text-heading-2xl text-text">Add widget</DialogTitle>
                <div>
                    <label htmlFor="widget-type" className={label}>Widget</label>
                    <select id="widget-type" className={`${selectClass} w-full`} value={type} onChange={(e) => setType(e.target.value)}>
                        {types.map((t) => (
                            <option key={t} value={t}>{titles[t] ?? t}</option>
                        ))}
                    </select>
                </div>
                {needsProject && (
                    <div>
                        <label htmlFor="widget-project" className={label}>Project</label>
                        <select id="widget-project" className={`${selectClass} w-full`} value={s.project ?? projects[0]?.key ?? ''} onChange={(e) => set('project', e.target.value)}>
                            {projects.map((p) => (
                                <option key={p.key} value={p.key}>{p.key} · {p.name}</option>
                            ))}
                        </select>
                    </div>
                )}
                {type === 'breakdown' && (
                    <div className="grid grid-cols-2 gap-3">
                        <div>
                            <label htmlFor="widget-by" className={label}>Break down by</label>
                            <select id="widget-by" className={`${selectClass} w-full`} value={s.by ?? 'status'} onChange={(e) => set('by', e.target.value)}>
                                {['status', 'priority', 'assignee', 'type'].map((b) => (
                                    <option key={b} value={b}>{b.charAt(0).toUpperCase() + b.slice(1)}</option>
                                ))}
                                {byFields.length > 0 && (
                                    <optgroup label="Custom fields">
                                        {byFields.map((f) => (
                                            <option key={f.key} value={`field:${f.key}`}>{f.name}</option>
                                        ))}
                                    </optgroup>
                                )}
                            </select>
                        </div>
                        <div>
                            <label htmlFor="widget-chart" className={label}>Shown as</label>
                            <select id="widget-chart" className={`${selectClass} w-full`} value={s.chart ?? 'pie'} onChange={(e) => set('chart', e.target.value)}>
                                <option value="pie">Pie</option>
                                <option value="bar">Bars</option>
                            </select>
                        </div>
                    </div>
                )}
                {type === 'created_vs_resolved' && (
                    <div>
                        <label htmlFor="widget-days" className={label}>Days (7 to 90)</label>
                        <TextInput id="widget-days" type="number" min={7} max={90} className="w-full" placeholder="30" value={s.days ?? ''} onChange={(e) => set('days', e.target.value)} />
                    </div>
                )}
                {type === 'version_progress' && (
                    <div>
                        <label htmlFor="widget-version" className={label}>Version name</label>
                        <TextInput id="widget-version" className="w-full" value={s.version ?? ''} onChange={(e) => set('version', e.target.value)} />
                    </div>
                )}
                {type === 'saved_filter' && (
                    <div className="grid grid-cols-2 gap-3">
                        <div>
                            <label htmlFor="widget-filter" className={label}>Saved filter</label>
                            <select id="widget-filter" className={`${selectClass} w-full`} value={s.saved_filter ?? savedFilters[0]?.id ?? ''} onChange={(e) => set('saved_filter', e.target.value)}>
                                {savedFilters.map((f) => (
                                    <option key={f.id} value={f.id}>{f.name}</option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <label htmlFor="widget-display" className={label}>Shown as</label>
                            <select id="widget-display" className={`${selectClass} w-full`} value={s.display ?? 'list'} onChange={(e) => set('display', e.target.value)}>
                                <option value="list">List</option>
                                <option value="count">Count</option>
                            </select>
                        </div>
                    </div>
                )}
                <InputError message={error ?? undefined} />
                <div className="flex justify-end gap-2">
                    <SecondaryButton onClick={onClose}>Cancel</SecondaryButton>
                    <PrimaryButton disabled={busy}>Add widget</PrimaryButton>
                </div>
            </form>
        </Modal>
    );
}
