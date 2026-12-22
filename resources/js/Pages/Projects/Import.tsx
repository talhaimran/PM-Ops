import EmptyState from '@/Components/EmptyState';
import InputError from '@/Components/InputError';
import { selectClass } from '@/Components/IssueFormModal';
import PrimaryButton from '@/Components/PrimaryButton';
import { ProjectHeader } from '@/Components/ProjectNav';
import SecondaryButton from '@/Components/SecondaryButton';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Project } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import { FileUp } from 'lucide-react';
import { FormEvent, useState } from 'react';

type Mapping = Record<string, number | null>;
type Item = Record<string, string | string[] | Record<string, unknown>>;

/** 5-R17's mappable fields, in the issue input shape, with what the page calls them. */
const FIELDS: [string, string][] = [
    ['title', 'Title'],
    ['description', 'Description'],
    ['type', 'Type'],
    ['status', 'Status'],
    ['priority', 'Priority'],
    ['assignee', 'Assignee (email)'],
    ['group', 'Team'],
    ['labels', 'Labels'],
    ['fix_versions', 'Fix versions'],
    ['affects_versions', 'Affects versions'],
    ['estimate', 'Estimate (project unit)'],
    ['story_points', 'Story points'],
    ['due_date', 'Due'],
    ['start_date', 'Start'],
    ['epic', 'Epic (key, the old name for Parent)'],
    ['parent', 'Parent (key)'],
];

const plural = (n: number, one: string) => `${n.toLocaleString()} ${one}${n === 1 ? '' : 's'}`;

/** Spec 7.15 CSV import: upload, map columns, preview every row, then import all of them or none (5-D7). */
export default function Import({
    project,
    upload,
    preview,
    limits,
}: {
    project: Project;
    upload: { name: string; headers: string[]; sample: string[][]; rows: number; delimiter: string; mapping: Mapping; fields: { key: string; name: string }[] } | null;
    preview: { items: Item[]; numbers: number[]; total: number; errors: { row: number; message: string }[]; labels: string[]; upload: string; mapping: Mapping } | null;
    limits: { rows: number; mb: number };
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [file, setFile] = useState<File | null>(null);
    const [choosing, setChoosing] = useState(!upload);
    const [mapping, setMapping] = useState<Mapping>(preview?.mapping ?? upload?.mapping ?? {});
    const [busy, setBusy] = useState(false);
    // A preview is for the mapping it was made with; changing a column asks for a new one.
    const [previewed, setPreviewed] = useState<Mapping | null>(preview?.mapping ?? null);
    // 11-R17: every live custom field after the built-ins, as `field:{key}` entries of the same mapping.
    const all: [string, string][] = [...FIELDS, ...(upload?.fields ?? []).map((f): [string, string] => [`field:${f.key}`, f.name])];
    const current = preview && previewed && all.every(([f]) => (previewed[f] ?? null) === (mapping[f] ?? null)) ? preview : null;
    const visit = { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false) };

    const send = (e: FormEvent) => {
        e.preventDefault();
        if (file)
            router.post(route('projects.import.upload', project.key), { file }, {
                ...visit,
                // The visit keeps this component's state, so each new upload starts from its own suggested mapping here.
                onSuccess: (page) => {
                    const next = page.props.upload as typeof upload;
                    if (next) setMapping(next.mapping);
                    setChoosing(false);
                    setPreviewed(null);
                },
            });
    };
    const check = () => router.post(route('projects.import.preview', project.key), { mapping }, { ...visit, preserveState: true, onSuccess: () => setPreviewed(mapping) });
    const run = () => current && router.post(route('projects.import.store', project.key), { mapping, upload: current.upload }, { ...visit, preserveState: true });

    const mapped = all.filter(([f]) => mapping[f] !== null && mapping[f] !== undefined);
    const others = Object.entries(errors).filter(([k]) => k !== 'file');
    const bad = new Set(current?.errors.map((e) => e.row));

    return (
        <AuthenticatedLayout project={project} header={<ProjectHeader project={project} title="Import CSV" crumbs={[{ label: 'Issues', href: route('projects.issues.index', project.key) }]} />}>
            <Head title={`Import into ${project.key}`} />

            <div className="max-w-5xl space-y-4 px-4 pb-10 md:px-8">
                {choosing || !upload ? (
                    <form onSubmit={send} className="space-y-3 rounded-card bg-card p-5 shadow sm:p-6">
                        <h2 className="text-lg text-text">Upload a file</h2>
                        <p className="text-muted">
                            CSV UTF-8, up to {limits.mb} MB and {limits.rows.toLocaleString()} rows. The first row names the columns. Every row becomes an issue you
                            reported; keys are assigned.
                        </p>
                        <label htmlFor="import-file" className="sr-only">
                            CSV file
                        </label>
                        <input
                            id="import-file"
                            type="file"
                            accept=".csv,text/csv"
                            onChange={(e) => setFile(e.target.files?.[0] ?? null)}
                            className="block w-full text-md text-text file:me-3 file:h-control-h file:rounded-ctl file:border file:border-line-2 file:bg-card file:px-4 file:text-text hover:file:bg-card-2"
                        />
                        <InputError message={errors.file} />
                        <div className="flex flex-wrap gap-2">
                            <PrimaryButton type="submit" disabled={!file || busy}>
                                Upload
                            </PrimaryButton>
                            {upload && <SecondaryButton onClick={() => setChoosing(false)}>Keep {upload.name}</SecondaryButton>}
                        </div>
                    </form>
                ) : (
                    <>
                        <section className="space-y-4 rounded-card bg-card p-5 shadow sm:p-6">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <h2 className="min-w-0 break-words text-lg text-text">
                                    Map the columns of {upload.name} <span className="text-muted">
                                        · {plural(upload.rows, 'row')}
                                        {upload.delimiter !== ',' && ` · ${upload.delimiter === ';' ? 'semicolon' : 'tab'}-separated`}
                                    </span>
                                </h2>
                                <SecondaryButton onClick={() => setChoosing(true)}>Choose another file</SecondaryButton>
                            </div>
                            <InputError message={errors.file} />
                            <div className="grid gap-3 sm:grid-cols-2">
                                {all.map(([field, label]) => {
                                    const column = mapping[field] ?? null;
                                    const twice = column !== null && all.some(([f]) => f !== field && mapping[f] === column);
                                    const example = column === null ? '' : upload.sample.map((r) => r[column] ?? '').find((v) => v.trim() !== '');
                                    return (
                                        <div key={field}>
                                            <label htmlFor={`map-${field}`} className="block text-sm text-muted">
                                                {label}
                                                {field === 'title' && ' (required)'}
                                            </label>
                                            <select
                                                id={`map-${field}`}
                                                className={`${selectClass} mt-1 w-full`}
                                                value={column ?? ''}
                                                onChange={(e) => setMapping({ ...mapping, [field]: e.target.value === '' ? null : Number(e.target.value) })}
                                            >
                                                <option value="">Don't import</option>
                                                {upload.headers.map((h, i) => (
                                                    <option key={i} value={i}>
                                                        {h || `Column ${i + 1}`}
                                                    </option>
                                                ))}
                                            </select>
                                            {example && <p className="mt-1 truncate text-xs text-faint">e.g. {example}</p>}
                                            <InputError message={errors[`mapping.${field}`] ?? (twice ? 'This column is already used for another field.' : undefined)} className="mt-1" />
                                        </div>
                                    );
                                })}
                            </div>
                            <InputError message={errors.mapping} />
                            <SecondaryButton onClick={check} disabled={busy || mapping.title === null || mapping.title === undefined || all.some(([f]) => mapping[f] != null && all.some(([g]) => g !== f && mapping[g] === mapping[f]))}>
                                Preview
                            </SecondaryButton>
                        </section>

                        {current && (
                            <section className="space-y-3 rounded-card bg-card p-5 shadow sm:p-6">
                                {current.errors.length > 0 ? (
                                    <>
                                        <h2 className="text-lg text-t-bad">
                                            {plural(bad.size, 'row')} of {current.total.toLocaleString()} can't be imported. Fix them in the file and upload it again.
                                        </h2>
                                        <ul className="max-h-60 space-y-1 overflow-auto text-md text-text">
                                            {current.errors.map((e, i) => (
                                                <li key={i}>
                                                    <strong className="font-semibold">Row {e.row}:</strong> {e.message}
                                                </li>
                                            ))}
                                        </ul>
                                    </>
                                ) : (
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <div>
                                            <h2 className="text-lg text-text">{plural(current.total, 'issue')} ready to import</h2>
                                            {current.labels.length > 0 && <p className="text-muted">New labels will be created: {current.labels.join(', ')}</p>}
                                        </div>
                                        <PrimaryButton onClick={run} disabled={busy}>
                                            Import {plural(current.total, 'issue')}
                                        </PrimaryButton>
                                    </div>
                                )}
                                {others.map(([k, m]) => (
                                    <InputError key={k} message={m} />
                                ))}
                                {current.total > current.items.length && (
                                    <p className="text-sm text-muted">
                                        Showing {current.items.length.toLocaleString()} of {plural(current.total, 'row')}.
                                    </p>
                                )}
                                <div className="overflow-x-auto">
                                    <table className="min-w-full text-left text-md">
                                        <thead className="border-b border-line text-xs text-muted">
                                            <tr>
                                                <th scope="col" className="px-3 py-2 font-normal">
                                                    Row
                                                </th>
                                                {mapped.map(([f, label]) => (
                                                    <th key={f} scope="col" className="whitespace-nowrap px-3 py-2 font-normal">
                                                        {label}
                                                    </th>
                                                ))}
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-line">
                                            {current.items.map((item, i) => (
                                                <tr key={i} className={bad.has(current.numbers[i]) ? 'tint-bad' : undefined}>
                                                    <td className="px-3 py-2 text-muted">{current.numbers[i]}</td>
                                                    {mapped.map(([f]) => {
                                                        const v = f.startsWith('field:') ? (item.custom_fields as Record<string, unknown> | undefined)?.[f.slice(6)] : item[f];
                                                        return (
                                                            <td key={f} className={`px-3 py-2 text-text ${f === 'title' ? 'min-w-[14rem]' : 'whitespace-nowrap'}`}>
                                                                {Array.isArray(v) ? v.join(', ') : f === 'title' ? String(v ?? '').slice(0, 300) : typeof v === 'boolean' ? 'Yes' : (v as string | undefined)}
                                                            </td>
                                                        );
                                                    })}
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </section>
                        )}
                        {!current && others.map(([k, m]) => <InputError key={k} message={m} />)}
                        {!current && others.length === 0 && (
                            <EmptyState icon={FileUp} title="Nothing previewed yet." hint="Map the columns, then preview every row before you import." />
                        )}
                    </>
                )}
            </div>
        </AuthenticatedLayout>
    );
}
