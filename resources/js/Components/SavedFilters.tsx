import Checkbox from '@/Components/Checkbox';
import InputError from '@/Components/InputError';
import { selectClass } from '@/Components/IssueFormModal';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import { useWarningConfirm } from '@/Components/WarningConfirm';
import { activeFields, type Filter, type SavedFilterItem } from '@/filters';
import { Popover, PopoverButton, PopoverPanel } from '@headlessui/react';
import { router } from '@inertiajs/react';
import { Bookmark, Pencil, Star, Trash2 } from 'lucide-react';
import { FormEvent, useState } from 'react';

const panel = 'z-30 rounded-ctl border border-line bg-card shadow-pop [--anchor-gap:4px]';
const iconButton = 'flex h-control-h-sm w-control-h-sm shrink-0 items-center justify-center rounded-ctl text-muted hover:bg-card-2 hover:text-text';

/** "Save view": names the current filter and keeps it private or shares it with one project (4-R11). */
function SaveModal({ show, filter, saveTo, editing, onClose }: { show: boolean; filter: Filter; saveTo: string[]; editing: SavedFilterItem | null; onClose: () => void }) {
    const [name, setName] = useState(editing?.name ?? '');
    const [share, setShare] = useState(editing?.visibility === 'project');
    const [project, setProject] = useState(editing?.project ?? saveTo[0] ?? '');
    const [replace, setReplace] = useState(false);
    const projects = [...new Set([...(editing?.project ? [editing.project] : []), ...saveTo])];
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const submit = (e: FormEvent) => {
        e.preventDefault();
        const data = { name, visibility: share ? 'project' : 'private', project: share ? project : null };
        router[editing ? 'patch' : 'post'](
            editing ? route('saved-filters.update', editing.id) : route('saved-filters.store'),
            editing ? { ...data, ...(replace ? { filter } : {}) } : { ...data, filter },
            {
                preserveState: true,
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onSuccess: () => {
                    if (!editing) setName('');
                    onClose();
                },
                // The plan-limit dialog takes over from here.
                onError: (errs) => (errs.plan_limit ? onClose() : setErrors(errs)),
            },
        );
    };

    return (
        <Modal show={show} onClose={onClose} maxWidth="md">
            <form onSubmit={submit} className="space-y-4 p-6">
                <h2 className="text-heading-xl text-text">{editing ? 'Edit saved filter' : 'Save view'}</h2>
                <div>
                    <label htmlFor="saved-filter-name" className="block text-xs text-muted">
                        Name
                    </label>
                    <TextInput id="saved-filter-name" className="mt-1 w-full" value={name} maxLength={60} isFocused required onChange={(e) => setName(e.target.value)} />
                    <InputError className="mt-1" message={errors.name ?? errors.filter} />
                </div>
                {projects.length > 0 && (
                    <fieldset className="space-y-2">
                        <legend className="text-xs text-muted">Who can use it</legend>
                        <label className="flex items-center gap-2 text-md text-text">
                            <input type="radio" name="visibility" className="h-4 w-4 border-line-2 bg-card text-primary focus:ring-0 focus:ring-offset-0" checked={!share} onChange={() => setShare(false)} />
                            Only me
                        </label>
                        <label className="flex flex-wrap items-center gap-2 text-md text-text">
                            <input type="radio" name="visibility" className="h-4 w-4 border-line-2 bg-card text-primary focus:ring-0 focus:ring-offset-0" checked={share} onChange={() => setShare(true)} />
                            Everyone in
                            <select aria-label="Project to share with" className={`${selectClass} w-32`} value={project} disabled={!share} onChange={(e) => setProject(e.target.value)}>
                                {projects.map((key) => (
                                    <option key={key} value={key}>
                                        {key}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <InputError className="mt-1" message={errors.project} />
                    </fieldset>
                )}
                {editing && (
                    <label className="flex items-center gap-2 text-md text-text">
                        <Checkbox checked={replace} onChange={(e) => setReplace(e.target.checked)} />
                        Replace its filters with the current ones
                    </label>
                )}
                <div className="flex justify-end gap-2">
                    <SecondaryButton onClick={onClose}>Cancel</SecondaryButton>
                    <PrimaryButton disabled={busy || name.trim() === ''}>Save</PrimaryButton>
                </div>
            </form>
        </Modal>
    );
}

/** The "Saved filters" menu (own private filters, shared ones; star and delete) and "Save view". `onApply` replaces the chips. */
export default function SavedFilters({ filter, items, saveTo, onApply }: { filter: Filter; items: SavedFilterItem[]; saveTo: string[]; onApply: (item: SavedFilterItem) => void }) {
    const [saving, setSaving] = useState(false);
    const [editing, setEditing] = useState<SavedFilterItem | null>(null);
    const [ask, dialog] = useWarningConfirm();
    const visit = (method: 'post' | 'delete', name: string, id: number) => router[method](route(name, id), {}, { preserveState: true, preserveScroll: true });

    return (
        <>
            <Popover className="relative">
                <PopoverButton className="inline-flex h-control-h-sm whitespace-nowrap items-center gap-1.5 rounded-ctl px-2.5 text-sm font-semibold text-muted hover:bg-card-2 hover:text-text">
                    <Bookmark className="h-4 w-4" aria-hidden="true" />
                    Saved filters
                </PopoverButton>
                <PopoverPanel anchor="bottom end" className={`${panel} max-h-80 w-80 max-w-[calc(100vw-2rem)] overflow-auto py-1`}>
                    {({ close }) =>
                        items.length === 0 ? (
                            <p className="px-3 py-2 text-muted">No saved filters yet. Set some filters, then choose Save view.</p>
                        ) : (
                            <ul>
                                {items.map((item) => (
                                    <li key={item.id} className="flex items-center gap-1 px-1.5 hover:bg-card-2">
                                        <button
                                            type="button"
                                            className="min-w-0 flex-1 px-1.5 py-1.5 text-start"
                                            onClick={() => {
                                                onApply(item);
                                                close();
                                            }}
                                        >
                                            <span className="block truncate">{item.name}</span>
                                            <span className="block truncate text-xs text-muted">{item.project ? `Shared with ${item.project}${item.owner ? ` by ${item.owner}` : ''}` : 'Only you'}</span>
                                        </button>
                                        <button
                                            type="button"
                                            aria-pressed={item.starred}
                                            aria-label={`${item.starred ? 'Unstar' : 'Star'} ${item.name}`}
                                            className={iconButton}
                                            onClick={() => visit(item.starred ? 'delete' : 'post', item.starred ? 'saved-filters.unstar' : 'saved-filters.star', item.id)}
                                        >
                                            <Star className={`h-4 w-4 ${item.starred ? 'fill-current text-t-warn' : ''}`} aria-hidden="true" />
                                        </button>
                                        {item.can_manage && (
                                            <>
                                            <button
                                                type="button"
                                                aria-label={`Edit ${item.name}`}
                                                className={iconButton}
                                                onClick={() => {
                                                    close();
                                                    setEditing(item);
                                                }}
                                            >
                                                <Pencil className="h-4 w-4" aria-hidden="true" />
                                            </button>
                                            <button
                                                type="button"
                                                aria-label={`Delete ${item.name}`}
                                                className={iconButton}
                                                onClick={() => {
                                                    close();
                                                    ask({
                                                        title: `Delete “${item.name}”?`,
                                                        warnings: [{ text: item.project ? `Everyone in ${item.project} loses this filter.` : 'This saved filter is deleted.', reason: 'Stars on it go too. This can’t be undone.' }],
                                                        confirmLabel: 'Delete filter',
                                                        run: () => visit('delete', 'saved-filters.destroy', item.id),
                                                    });
                                                }}
                                            >
                                                <Trash2 className="h-4 w-4" aria-hidden="true" />
                                            </button>
                                            </>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )
                    }
                </PopoverPanel>
            </Popover>
            <SecondaryButton onClick={() => setSaving(true)} disabled={activeFields(filter).length === 0 && !filter.q} className="!h-control-h-sm whitespace-nowrap">
                Save view
            </SecondaryButton>
            <SaveModal key={editing?.id ?? 'new'} show={saving || editing !== null} filter={filter} saveTo={saveTo} editing={editing} onClose={() => (setSaving(false), setEditing(null))} />
            {dialog}
        </>
    );
}
