import EmptyState from '@/Components/EmptyState';
import InputError from '@/Components/InputError';
import { selectClass } from '@/Components/IssueFormModal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import WarningConfirm from '@/Components/WarningConfirm';
import WorkspaceSettingsHeader from '@/Components/WorkspaceSettingsHeader';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, router, useForm } from '@inertiajs/react';
import { ArrowDown, ArrowUp, Pencil, Tags, Trash2 } from 'lucide-react';
import { FormEvent, useState } from 'react';

interface Category {
    id: number;
    name: string;
    projects: number;
}

const iconButton = 'flex h-control-h-sm w-control-h-sm items-center justify-center rounded-ctl text-muted hover:bg-card-2 hover:text-text disabled:opacity-40';

/** Spec 7.15 (5-R6): project categories (the sidebar's groups) and which project is in which. */
export default function Projects({ categories, projects }: { categories: Category[]; projects: { key: string; name: string; category_id: number | null }[] }) {
    const add = useForm({ name: '' });
    const [renaming, setRenaming] = useState<Category | null>(null);
    const [name, setName] = useState('');
    const [renameError, setRenameError] = useState<string | undefined>();
    const [deleting, setDeleting] = useState<Category | null>(null);
    const visit = { preserveScroll: true, preserveState: true } as const;

    const create = (e: FormEvent) => {
        e.preventDefault();
        add.post(route('categories.store'), { ...visit, onSuccess: () => add.reset() });
    };
    const rename = (e: FormEvent) => {
        e.preventDefault();
        if (renaming) {
            router.patch(route('categories.update', renaming.id), { name }, { ...visit, onSuccess: () => setRenaming(null), onError: (er) => setRenameError(er.name) });
        }
    };

    return (
        <AuthenticatedLayout header={<WorkspaceSettingsHeader />}>
            <Head title="Projects settings" />

            <div className="max-w-4xl space-y-6 px-4 pb-10 md:px-8">
                <section className="rounded-card bg-card p-5 shadow sm:p-6">
                    <h2 className="text-lg text-text">Categories</h2>
                    <p className="mt-1 text-sm text-muted">The sidebar groups people&apos;s projects by category, in this order. Projects without one come last, under Other.</p>

                    <form onSubmit={create} className="mt-4 flex flex-wrap items-start gap-2">
                        <div className="min-w-0 flex-1 sm:max-w-xs">
                            <label htmlFor="category-name" className="sr-only">
                                New category
                            </label>
                            <TextInput id="category-name" className="block w-full" value={add.data.name} maxLength={40} placeholder="New category" onChange={(e) => add.setData('name', e.target.value)} />
                            <InputError className="mt-2" message={add.errors.name} />
                        </div>
                        <PrimaryButton disabled={add.processing || !add.data.name.trim()}>Add</PrimaryButton>
                    </form>

                    {categories.length === 0 ? (
                        <div className="mt-4">
                            <EmptyState icon={Tags} title="No categories yet." hint="Add one above, then put projects in it below." />
                        </div>
                    ) : (
                        <ul className="mt-4 divide-y divide-line">
                            {categories.map((c, i) => (
                                <li key={c.id} className="flex items-center gap-2 py-2">
                                    <span className="min-w-0 flex-1 truncate text-md text-text">{c.name}</span>
                                    <span className="text-sm text-muted">{c.projects === 1 ? '1 project' : `${c.projects} projects`}</span>
                                    <button type="button" aria-label={`Move ${c.name} up`} disabled={i === 0} className={iconButton} onClick={() => router.post(route('categories.move', c.id), { direction: 'up' }, visit)}>
                                        <ArrowUp className="h-4 w-4" aria-hidden="true" />
                                    </button>
                                    <button type="button" aria-label={`Move ${c.name} down`} disabled={i === categories.length - 1} className={iconButton} onClick={() => router.post(route('categories.move', c.id), { direction: 'down' }, visit)}>
                                        <ArrowDown className="h-4 w-4" aria-hidden="true" />
                                    </button>
                                    <button
                                        type="button"
                                        aria-label={`Rename ${c.name}`}
                                        className={iconButton}
                                        onClick={() => {
                                            setName(c.name);
                                            setRenameError(undefined);
                                            setRenaming(c);
                                        }}
                                    >
                                        <Pencil className="h-4 w-4" aria-hidden="true" />
                                    </button>
                                    <button type="button" aria-label={`Delete ${c.name}`} className={iconButton} onClick={() => setDeleting(c)}>
                                        <Trash2 className="h-4 w-4" aria-hidden="true" />
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}

                    {renaming && (
                        <form onSubmit={rename} className="mt-4 flex flex-wrap items-start gap-2 border-t border-line pt-4">
                            <div className="min-w-0 flex-1 sm:max-w-xs">
                                <label htmlFor="rename-category" className="sr-only">
                                    Rename {renaming.name}
                                </label>
                                <TextInput id="rename-category" className="block w-full" value={name} maxLength={40} autoFocus onChange={(e) => setName(e.target.value)} />
                                <InputError className="mt-2" message={renameError} />
                            </div>
                            <PrimaryButton disabled={!name.trim()}>Save</PrimaryButton>
                            <SecondaryButton onClick={() => setRenaming(null)}>Cancel</SecondaryButton>
                        </form>
                    )}
                </section>

                <section className="overflow-hidden rounded-card bg-card shadow">
                    <h2 className="px-5 pt-5 text-lg text-text sm:px-6 sm:pt-6">Projects</h2>
                    <ul className="mt-3 divide-y divide-line">
                        {projects.map((p) => (
                            <li key={p.key} className="flex flex-wrap items-center gap-2 px-5 py-2 sm:px-6">
                                <span className="min-w-0 flex-1 truncate text-md text-text">
                                    {p.name} <span className="text-muted">{p.key}</span>
                                </span>
                                <label htmlFor={`category-${p.key}`} className="sr-only">
                                    Category of {p.key}
                                </label>
                                <select
                                    id={`category-${p.key}`}
                                    className={`${selectClass} w-full sm:w-56`}
                                    value={p.category_id ?? ''}
                                    onChange={(e) => router.patch(route('projects.category', p.key), { category_id: e.target.value === '' ? null : Number(e.target.value) }, visit)}
                                >
                                    <option value="">Other (none)</option>
                                    {categories.map((c) => (
                                        <option key={c.id} value={c.id}>
                                            {c.name}
                                        </option>
                                    ))}
                                </select>
                            </li>
                        ))}
                    </ul>
                </section>
            </div>

            <WarningConfirm
                open={deleting !== null}
                title={`Delete ${deleting?.name}?`}
                warnings={[{ text: deleting?.projects ? `${deleting.projects} project${deleting.projects === 1 ? '' : 's'} will have no category.` : 'No project uses it.', reason: 'The projects themselves are not changed.' }]}
                confirmLabel="Delete category"
                onCancel={() => setDeleting(null)}
                onConfirm={() => {
                    if (deleting) router.delete(route('categories.destroy', deleting.id), { ...visit, onSuccess: () => setDeleting(null) });
                }}
            />
        </AuthenticatedLayout>
    );
}
