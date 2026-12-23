import ChartTable from '@/Components/Charts/ChartTable';
import { chartFor, Data } from '@/Components/Charts/ReportChart';
import { summaryOf } from '@/Components/Charts/shared';
import EmptyState from '@/Components/EmptyState';
import { selectClass } from '@/Components/IssueFormModal';
import { ProjectHeader } from '@/Components/ProjectNav';
import SecondaryButton from '@/Components/SecondaryButton';
import { downloadPng, exportName } from '@/chartExport';
import { rowKeys } from '@/chartFormat';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Project } from '@/types';
import InputError from '@/Components/InputError';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { BarChart3, Download, Image, Table2 } from 'lucide-react';
import { useRef, useState } from 'react';

type Params = { sprint?: string; version?: string; epic?: string; from?: string; to?: string; measure?: string; assignee?: string; type?: string; priority?: string; labels?: string[] };
type Options = { members: { name: string; email: string }[]; types: string[]; priorities: string[]; labels: string[] };

/** The query string for a report's params; a list repeats its key (labels[]=a&labels[]=b). */
export function queryOf(params: Params): string {
    const q = new URLSearchParams();
    Object.entries(params).forEach(([k, v]) => (Array.isArray(v) ? v.forEach((x) => q.append(`${k}[]`, x)) : v && q.append(k, v)));
    return q.toString();
}

const titles: Record<string, string> = { burndown: 'Burndown', sprint: 'Sprint report', velocity: 'Velocity', burnup: 'Burnup', cumulative_flow: 'Cumulative flow', cycle_time: 'Cycle time' };
const humanize = (key: string) => key.replace(/_/g, ' ').replace(/^./, (c) => c.toUpperCase());
const dateOnly = (iso: string | null) => (iso ? iso.slice(0, 10) : '');

export default function Reports({
    project,
    report,
    available,
    data,
    error,
    params,
    sprints,
    versions,
    filter_options: options,
}: {
    project: Project;
    report: string;
    available: string[];
    data: Data | null;
    error: string | null;
    params: Params;
    sprints: string[];
    versions: string[];
    filter_options: Options;
}) {
    // A refused range (too long, to before from, before the plan's window) is shown by the dates, not swallowed.
    const errors = usePage().props.errors as Record<string, string>;
    const [table, setTable] = useState(false);
    const [note, setNote] = useState<string | null>(null);
    const chart = useRef<HTMLDivElement>(null);
    const apply = (patch: Params) => {
        const next = Object.fromEntries(Object.entries({ ...params, ...patch }).filter(([, v]) => (Array.isArray(v) ? v.length : v)));
        router.get(route('projects.reports.show', [project.key, report]), next, { preserveState: true, preserveScroll: true });
    };
    const query = queryOf(params);
    const withSprint = report === 'burndown' || report === 'sprint';
    const unitName = data ? (data.measure === 'count' ? 'issues' : data.unit) : '';
    const empty =
        report === 'velocity' ? { title: 'No completed sprints yet.', hint: 'Complete a sprint to see velocity.' }
        : report === 'burnup' && !params.version && !params.epic ? { title: 'Pick a version to see its burnup.', hint: 'Or open Burnup from an epic.' }
        : { title: error ?? 'Nothing to show yet.', hint: undefined };
    const noData = !data || (report === 'velocity' ? data.rows.length === 0 : false);

    const png = async () => {
        const svg = chart.current?.querySelector('svg');
        if (!svg) return;
        setNote(null);
        try {
            await downloadPng(svg, exportName(project.key, report, 'png'));
        } catch (e) {
            setNote(e instanceof Error ? e.message : 'The image export failed.');
        }
    };

    return (
        <AuthenticatedLayout project={project} header={<ProjectHeader project={project} title="Reports" crumbs={[{ label: 'Reports', href: route('projects.reports.show', project.key) }]} />}>
            <Head title={`${project.key} ${titles[report] ?? 'Reports'}`} />
            <div className="space-y-4 px-4 pb-10 md:px-8">
                <nav aria-label="Reports" className="flex flex-wrap gap-1">
                    {available.map((r) => (
                        <Link key={r} href={route('projects.reports.show', [project.key, r])} aria-current={r === report ? 'page' : undefined} className={`inline-flex h-control-h-sm items-center rounded-ctl px-3 text-md ${r === report ? 'bg-well text-text' : 'text-muted hover:bg-card-2 hover:text-text'}`}>
                            {titles[r]}
                        </Link>
                    ))}
                </nav>

                <div className="flex flex-wrap items-end gap-3">
                    {withSprint && (
                        <label className="text-sm text-muted">
                            Sprint
                            <select className={`${selectClass} mt-1 block`} value={params.sprint ?? data?.meta.sprint ?? ''} onChange={(e) => apply({ sprint: e.target.value })}>
                                {sprints.map((s) => (
                                    <option key={s}>{s}</option>
                                ))}
                            </select>
                        </label>
                    )}
                    {report === 'burnup' &&
                        (params.epic ? (
                            <p className="text-md text-text">Epic {params.epic}</p>
                        ) : (
                            <label className="text-sm text-muted">
                                Version
                                <select className={`${selectClass} mt-1 block`} value={params.version ?? ''} onChange={(e) => apply({ version: e.target.value, epic: undefined })}>
                                    <option value="">Pick a version</option>
                                    {versions.map((v) => (
                                        <option key={v}>{v}</option>
                                    ))}
                                </select>
                            </label>
                        ))}
                    <label className="text-sm text-muted">
                        From
                        <input type="date" className={`${selectClass} mt-1 block`} value={params.from ?? dateOnly(data?.from ?? null)} onChange={(e) => apply({ from: e.target.value })} />
                    </label>
                    <label className="text-sm text-muted">
                        To
                        <input type="date" className={`${selectClass} mt-1 block`} value={params.to ?? dateOnly(data?.to ?? null)} onChange={(e) => apply({ to: e.target.value })} />
                    </label>
                    {report !== 'cycle_time' && (
                        <label className="text-sm text-muted">
                            Measure
                            <select className={`${selectClass} mt-1 block`} value={data?.measure ?? params.measure ?? 'estimate'} onChange={(e) => apply({ measure: e.target.value })}>
                                <option value="estimate">Estimate ({project.estimate_unit})</option>
                                <option value="count">Issue count</option>
                            </select>
                        </label>
                    )}
                </div>

                <InputError message={errors.from ?? errors.to} />

                <div className="flex flex-wrap items-end gap-3" role="group" aria-label="Filters">
                    {(
                        [
                            ['assignee', 'Assignee', options.members.map((m) => [m.email, m.name])],
                            ['type', 'Type', options.types.map((t) => [t, t])],
                            ['priority', 'Priority', options.priorities.map((p) => [p, p])],
                        ] as const
                    ).map(([key, label, choices]) => (
                        <label key={key} className="text-sm text-muted">
                            {label}
                            <select className={`${selectClass} mt-1 block`} value={params[key] ?? ''} onChange={(e) => apply({ [key]: e.target.value })}>
                                <option value="">Any</option>
                                {choices.map(([value, text]) => (
                                    <option key={value} value={value}>
                                        {text}
                                    </option>
                                ))}
                            </select>
                        </label>
                    ))}
                    <label className="text-sm text-muted">
                        Label
                        <select className={`${selectClass} mt-1 block`} value={params.labels?.[0] ?? ''} onChange={(e) => apply({ labels: e.target.value ? [e.target.value] : undefined })}>
                            <option value="">Any</option>
                            {options.labels.map((l) => (
                                <option key={l}>{l}</option>
                            ))}
                        </select>
                    </label>
                </div>

                {noData ? (
                    <EmptyState icon={BarChart3} title={empty.title} hint={empty.hint} />
                ) : (
                    <section className="rounded-card bg-card p-4 shadow-xs" aria-label={titles[report]}>
                        <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                            <h2 className="text-lg text-text">
                                {titles[report]}
                                {data.meta.sprint && ` · ${data.meta.sprint}`}
                                {data.meta.version && ` · ${data.meta.version}`}
                                {data.meta.epic && ` · ${data.meta.epic}`}
                                <span className="ml-2 text-sm text-muted">{unitName}</span>
                            </h2>
                            <div className="flex flex-wrap gap-2">
                                <SecondaryButton onClick={() => setTable(!table)} aria-pressed={table} className="!h-control-h-sm">
                                    {table ? <BarChart3 className="h-4 w-4" aria-hidden="true" /> : <Table2 className="h-4 w-4" aria-hidden="true" />}
                                    {table ? 'Chart' : 'Table'}
                                </SecondaryButton>
                                {!table && (
                                    <SecondaryButton onClick={png} className="!h-control-h-sm">
                                        <Image className="h-4 w-4" aria-hidden="true" />
                                        Export image
                                    </SecondaryButton>
                                )}
                                <a href={`${route('projects.reports.csv', [project.key, report])}${query ? `?${query}` : ''}`} className="inline-flex h-control-h-sm items-center justify-center gap-1.5 rounded-ctl border border-line-2 bg-card px-4 text-md text-text transition-colors duration-instant hover:bg-card-2">
                                    <Download className="h-4 w-4" aria-hidden="true" />
                                    Export CSV
                                </a>
                            </div>
                        </div>
                        {table || data.rows.length === 0 ? (
                            data.rows.length === 0 ? (
                                <p className="text-muted">No issues in this range.</p>
                            ) : (
                                <ChartTable rows={data.rows} columns={rowKeys(data.rows[0]).map((k) => [k, humanize(k)])} />
                            )
                        ) : (
                            <div ref={chart}>{chartFor(data, (series) => summaryOf(titles[report], unitName, series))}</div>
                        )}
                        <p role="status" className={`mt-2 text-sm text-t-bad ${note ? '' : 'hidden'}`}>
                            {note}
                        </p>
                        <ul className="mt-3 space-y-1 text-sm text-muted">
                            {report === 'cycle_time' && data.meta.average_days != null && <li>Average {data.meta.average_days} days · median {data.meta.median_days} · 85th percentile {data.meta.p85_days}</li>}
                            {data.meta.history_limited && <li>Older history is hidden on the Free plan.</li>}
                            {data.meta.unestimated > 0 && data.measure === 'estimate' && <li>{data.meta.unestimated} unestimated issues count as 0.</li>}
                            {data.meta.approximate > 0 && <li>{data.meta.approximate} issues have no status history and use their current status.</li>}
                            {data.meta.approximate_before && <li>Scope before {new Date(data.meta.approximate_before).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' })} is approximate.</li>}
                            {!!data.meta.skipped?.length && <li>Skipped, never in progress: {data.meta.skipped.join(', ')}.</li>}
                        </ul>
                    </section>
                )}
            </div>
        </AuthenticatedLayout>
    );
}
